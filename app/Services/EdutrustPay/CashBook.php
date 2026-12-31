<?php

namespace App\Services\EdutrustPay;

use App\Models\BudgetLine;
use App\Models\Fee;
use App\Support\FeesPaymentMethod;
use App\Support\PaymentMethod;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Every movement of the school's cash, bank and mobile money, one line each.
 *
 * READ FROM THE LEDGER'S CASH ACCOUNTS (class 5), the same lines the monthly
 * report adds up for its change in cash. So money in less money out here equals
 * that change by construction, and nothing that moved money can be forgotten:
 * capital paid in, a loan to a staff member, taxes paid over, a transfer to the
 * bank, an entry the accountant wrote by hand.
 *
 * The school's own daybook screen (DaybookService) answers another question,
 * what counts against each budget line, and takes salaries and supplier bills
 * at their full cost on the day they are recorded. Here a salary is what was
 * paid out, a bill counts on the day it is paid, and the taxes kept back count
 * on the day they are paid over.
 *
 * CORRECTIONS. An entry and its reversal in the same month cancel out and are
 * both left out. A reversal in a later month is a line of its own there: the
 * original's direction with a minus, so a cancelled salary is money out taken
 * back, never money in.
 *
 * HOW IT WAS PAID is never guessed. A fee paid in two ways has a line for each,
 * from its receipts (FeeCash); what no receipt can say is left without one.
 *
 * NOT IN THE LEDGER. Money recorded in the school's books with no entry in the
 * ledger (a category with no account, a date outside every fiscal year) is
 * listed too, and says so. It is the one thing that can make this book differ
 * from the report, and missingIn() says by how much.
 *
 * Amounts are worked in cents.
 */
class CashBook
{
    public const NO_LINE = 'Not on a budget line';

    private const TRANSFER = "Moved between the school's own accounts";

    private const LOANS = 'Loans and advances to staff';

    private const TAXES = 'Taxes and social insurance paid over';

    private const REFUNDS = 'Money given back to students';

    private const CAPITAL = 'Capital and funds put in';

    private const BORROWED = 'Loans received and repaid';

    private const OTHER = 'Other money owed or held';

    /** App\Support\PaymentMethod in the contract's words: incomes, expenses, supplier payments. */
    private const METHODS = [
        PaymentMethod::CASH => 'cash',
        PaymentMethod::BANK => 'bank',
        PaymentMethod::MTN_MOMO => 'mobile_money',
        PaymentMethod::ORANGE_MONEY => 'mobile_money',
        PaymentMethod::OTHER => 'other',
    ];

    /** App\Support\FeesPaymentMethod in the contract's words: fees and their receipts. */
    private const FEE_METHODS = [
        1 => 'cash', 2 => 'cash', 3 => 'mobile_money', 4 => 'bank',
        5 => 'other', 6 => 'mobile_money', 7 => 'mobile_money', 8 => 'other',
    ];

    /** Payroll's own numbering (CashAccounts::forPayrollMethod). */
    private const PAYROLL_METHODS = [1 => 'cash', 2 => 'cash', 3 => 'mobile_money', 4 => 'bank', 5 => 'other'];

    /** How a refund's method is stored on a student's credit. */
    private const REFUND_METHODS = ['cash' => 'cash', 'bank_transfer' => 'bank', 'cheque' => 'cheque', 'mobile_money' => 'mobile_money'];

    /** The mappings that say which budget line a payroll cost account is filed under. */
    private const PAYROLL_MAPPINGS = ['payroll', 'payroll_tax', 'payroll_allowance', 'payroll_deduction', 'payroll_staff_payable'];

    /** @var array<string, list<array<string, mixed>>> the lines last asked for, by first and last day */
    private array $done = [];

    /** @var array<int, string>|null budget line names */
    private ?array $budgetLines = null;

    /** @var array<int, int>|null */
    private ?array $facultyLines = null;

    /** @var array<int, ?string> */
    private array $accountMethods = [];

    /** A fee's payment method as the contract names it; null when none was recorded. */
    public static function feeMethod($stored): ?string
    {
        return $stored === null || $stored === '' ? null : (self::FEE_METHODS[(int) $stored] ?? 'other');
    }

    /** A payment plan's method, which has a numbering of its own. */
    public static function planMethod($stored): ?string
    {
        return self::feeMethod(FeesPaymentMethod::fromPlan($stored));
    }

    /** An income's, expense's or supplier payment's method. */
    public static function method($stored): ?string
    {
        return $stored === null || $stored === '' ? null : (self::METHODS[(int) $stored] ?? 'other');
    }

    /**
     * `group` says how the budget sheet counts the line: 'fee', 'income',
     * 'expense' and 'bank' as they are here, 'payroll', 'remittance' and
     * 'supplier' at full cost on another day, 'by_hand' not at all because it
     * is on no budget line, 'other' because it is neither income nor spending.
     *
     * @return list<array{date: string, ref: string, description: string, party: ?string, heading: string,
     *     line_id: ?int, kind: string, direction: string, cents: int, method: ?string, source_id: string,
     *     group: string, in_ledger: bool}>
     */
    public function lines(string $from, string $to): array
    {
        if (! isset($this->done[$from.'|'.$to])) {
            $ledger = $this->ledgerLines($from, $to);

            $this->done = [$from.'|'.$to => array_merge($ledger, $this->missingLines($from, $to, $ledger))];
        }

        return $this->done[$from.'|'.$to];
    }

    /**
     * Money recorded in the school's books and not in its ledger: how many
     * records, and what they come to (money in less money out, in cents).
     *
     * @return array{count: int, cents: int}
     */
    public function missingIn(string $from, string $to): array
    {
        $missing = array_filter($this->lines($from, $to), fn (array $line) => ! $line['in_ledger']);

        return ['count' => count($missing), 'cents' => self::net($missing)];
    }

    /**
     * Money in less money out, in cents.
     *
     * @param  array<int, array<string, mixed>>  $lines
     */
    public static function net(array $lines): int
    {
        return (int) array_sum(array_map(fn (array $line) => $line['direction'] === 'in' ? $line['cents'] : -$line['cents'], $lines));
    }

    // ---------------------------------------------------------------
    // What the ledger holds
    // ---------------------------------------------------------------

    private function ledgerLines(string $from, string $to): array
    {
        $entries = $this->dropCancelled($this->entries($from, $to));

        if ($entries === []) {
            return [];
        }

        $origins = $this->origins($entries);
        $records = $this->records($origins);
        $lines = [];

        foreach ($entries as $id => $entry) {
            $origin = $origins[$id];
            $sign = $origin['sign'];

            // A correction is read as the entry it corrects, then taken off.
            foreach ($this->pieces($entry, $sign) as $piece) {
                foreach ($this->describe($piece, $origin, $entry, $records) as $line) {
                    $lines[] = $this->line($line, $entry['date'], $sign, $sign < 0
                        ? 'Correction of '.Carbon::parse($origin['date'])->format('j M Y').': '
                        : '');
                }
            }
        }

        return $lines;
    }

    /**
     * Posted entries that moved a cash account, each with what it moved on
     * every account (debits less credits).
     *
     * @return array<int, array<string, mixed>> by entry id
     */
    private function entries(string $from, string $to): array
    {
        $rows = DB::table('journal_entries as e')
            ->join('journal_entry_lines as l', 'l.journal_entry_id', '=', 'e.id')
            ->join('chart_of_accounts as a', 'a.id', '=', 'l.account_id')
            ->where('e.is_posted', 1)
            ->whereNull('e.deleted_at')
            ->whereBetween('e.entry_date', [$from, $to])
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('journal_entry_lines as c')
                ->join('chart_of_accounts as ca', 'ca.id', '=', 'c.account_id')
                ->whereColumn('c.journal_entry_id', 'e.id')
                ->where('ca.class_number', LedgerSummaryService::CLASS_TREASURY))
            ->groupBy('e.id', 'e.entry_number', 'e.entry_date', 'e.created_at', 'e.description', 'e.reference_type', 'e.reference_id',
                'e.reversed_entry_id', 'e.is_reversed', 'a.id', 'a.account_code', 'a.account_name', 'a.class_number')
            ->orderBy('e.entry_date')->orderBy('e.id')->orderBy('a.account_code')
            ->selectRaw('e.id, e.entry_number, e.entry_date, e.created_at, e.description, e.reference_type, e.reference_id, e.reversed_entry_id, e.is_reversed,
                         a.id as account_id, a.account_code, a.account_name, a.class_number, SUM(l.debit) - SUM(l.credit) as net')
            ->get();

        $entries = [];

        foreach ($rows as $row) {
            $entries[$row->id] ??= [
                'id' => (int) $row->id,
                'number' => (string) ($row->entry_number ?: 'JE-'.$row->id),
                'date' => substr((string) $row->entry_date, 0, 10),
                'made' => $row->created_at,
                'description' => trim((string) $row->description),
                'type' => $row->reference_type,
                'reference' => $row->reference_id === null ? null : (int) $row->reference_id,
                'reverses' => $row->reversed_entry_id === null ? null : (int) $row->reversed_entry_id,
                'reversed' => (bool) $row->is_reversed,
                'cash' => [],
                'against' => [],
            ];

            if (($net = Cents::of($row->net)) !== 0) {
                $side = (int) $row->class_number === LedgerSummaryService::CLASS_TREASURY ? 'cash' : 'against';

                $entries[$row->id][$side][] = [
                    'id' => (int) $row->account_id,
                    'code' => (string) $row->account_code,
                    'name' => trim((string) $row->account_name),
                    'cents' => $net,
                ];
            }
        }

        return array_filter($entries, fn (array $entry) => $entry['cash'] !== []);
    }

    /** Leaves out an entry and its reversal when both fall in these dates and cancel each other. */
    private function dropCancelled(array $entries): array
    {
        $cash = function (array $entry, int $sign): array {
            $byAccount = [];

            foreach ($entry['cash'] as $account) {
                $byAccount[$account['id']] = $sign * $account['cents'];
            }

            ksort($byAccount);

            return $byAccount;
        };

        foreach ($entries as $id => $entry) {
            $original = $entry['reverses'];

            if ($original !== null && isset($entries[$original], $entries[$id])
                && $cash($entries[$original], 1) === $cash($entry, -1)) {
                unset($entries[$id], $entries[$original]);
            }
        }

        return $entries;
    }

    /**
     * What each entry is about: the record it was posted for or, for a
     * reversal, the record of the entry it reverses.
     *
     * @return array<int, array{type: ?string, id: ?int, entry: int, date: string, made: ?string, description: string, sign: int, reversed: bool}>
     */
    private function origins(array $entries): array
    {
        $known = [];
        $wanted = array_filter(array_column($entries, 'reverses'));

        while ($wanted !== []) {
            foreach (array_chunk(array_unique($wanted), 1000) as $chunk) {
                $known += DB::table('journal_entries')->whereIn('id', $chunk)
                    ->get(['id', 'reference_type', 'reference_id', 'reversed_entry_id', 'entry_date', 'created_at', 'description'])
                    ->keyBy('id')->all();
            }

            $next = array_filter(array_map(fn ($id) => $known[$id]->reversed_entry_id ?? null, $wanted));
            $wanted = array_diff($next, array_keys($known));
        }

        return array_map(function (array $entry) use ($known) {
            $origin = [
                'type' => $entry['type'], 'id' => $entry['reference'], 'entry' => $entry['id'],
                'date' => $entry['date'], 'made' => $entry['made'], 'description' => $entry['description'], 'sign' => 1, 'reversed' => $entry['reversed'],
            ];

            for ($back = $entry['reverses']; $back !== null && isset($known[$back]); $back = $known[$back]->reversed_entry_id) {
                $origin = [
                    'type' => $known[$back]->reference_type,
                    'id' => $known[$back]->reference_id === null ? null : (int) $known[$back]->reference_id,
                    'entry' => (int) $back,
                    'date' => substr((string) $known[$back]->entry_date, 0, 10),
                    'made' => $known[$back]->created_at,
                    'description' => trim((string) $known[$back]->description),
                    'sign' => -$origin['sign'],
                    'reversed' => true,
                ];
            }

            return $origin;
        }, $entries);
    }

    /**
     * An entry cut into single movements: which account the money moved on, how
     * much, and which account it was for. Money between two cash accounts is
     * two movements, one out and one in, so it adds nothing to the month.
     *
     * @return list<array{cents: int, account: array, against: ?array}>
     */
    private function pieces(array $entry, int $sign): array
    {
        $signed = fn (array $accounts) => array_map(fn (array $a) => ['cents' => $sign * $a['cents']] + $a, $accounts);
        $cash = $signed($entry['cash']);
        $against = $signed($entry['against']);

        $in = array_filter($cash, fn (array $a) => $a['cents'] > 0);
        $out = array_filter($cash, fn (array $a) => $a['cents'] < 0);
        $between = min(array_sum(array_column($in, 'cents')), -array_sum(array_column($out, 'cents')));

        $pieces = [];
        $left = [];

        foreach ([[$in, 1], [$out, -1]] as [$accounts, $way]) {
            $toMove = $between;

            foreach ($accounts as $account) {
                $moved = min($toMove, abs($account['cents']));
                $toMove -= $moved;

                if ($moved > 0) {
                    $pieces[] = ['cents' => $way * $moved, 'account' => $account, 'against' => null];
                }

                if (abs($account['cents']) > $moved) {
                    $left[] = ['cents' => $account['cents'] - $way * $moved] + $account;
                }
            }
        }

        foreach ($left as $account) {
            // The accounts on the other side, largest first, as amounts of this cash.
            $for = array_map(fn (array $a) => ['cents' => -$a['cents']] + $a, $against);
            $way = $account['cents'] > 0 ? 1 : -1;
            usort($for, fn (array $a, array $b) => $way * ($b['cents'] <=> $a['cents']));

            $addsUp = count($left) === 1
                && array_filter($for, fn (array $a) => $way * $a['cents'] < 0) === []
                && array_sum(array_column($for, 'cents')) === $account['cents'];

            // One line for each account the money was for when that adds up,
            // otherwise one line named after the largest.
            foreach ($addsUp ? $for : [['cents' => $account['cents']] + ($for[0] ?? ['id' => 0, 'code' => '', 'name' => ''])] as $a) {
                $pieces[] = ['cents' => $a['cents'], 'account' => $account, 'against' => $a];
            }
        }

        return $pieces;
    }

    // ---------------------------------------------------------------
    // What each movement was for
    // ---------------------------------------------------------------

    /**
     * @return list<array<string, mixed>> usually one; a supplier payment has one for each budget line it pays,
     *     a fee one for each way it was paid
     */
    private function describe(array $piece, array $origin, array $entry, array $records): array
    {
        $line = [
            'ref' => $entry['number'],
            'description' => $origin['description'] ?: 'Entry in the accounts',
            'direction' => $piece['cents'] > 0 ? 'in' : 'out',
            'cents' => abs($piece['cents']),
            'method' => $this->accountMethod($piece['account']['id'], $piece['account']['code']),
            'source_id' => ($origin['type'] ?: 'journal').':'.($origin['id'] ?? $origin['entry']),
            'group' => 'other',
        ];

        if ($piece['against'] === null) {
            return [['kind' => 'other', 'heading' => self::TRANSFER, 'description' => $line['description'].' — '.$piece['account']['name']] + $line];
        }

        // A bank reconciliation has many entries, so its items are kept by entry.
        $record = $records[$origin['type']][$origin['type'] === 'bank_reconciliation' ? $origin['entry'] : $origin['id']] ?? null;

        switch ($origin['type']) {
            case 'fee':
            case 'fee_receipt':
                $record ??= ['paid' => null];

                return array_map(
                    fn (array $part) => $this->feePart($part, $entry['date'], $record) + ['kind' => 'fee', 'group' => 'fee'] + $record + $line,
                    $this->paidBy($line['cents'], $origin, $record['paid'])
                );

            case 'payment_plan_payment':
            case 'student_credit_receipt':
                return [['kind' => 'fee', 'group' => 'fee'] + ($record ?? ['method' => null]) + $line];

            case 'student_credit_refund':
                return [['kind' => 'refund', 'heading' => self::REFUNDS] + ($record ?? ['method' => null]) + $line];

            case 'income':
            case 'expense':
                return [['kind' => $this->bookedKind($origin['type'], $piece), 'group' => $origin['type']] + ($record ?? ['method' => null]) + $line];

            case 'payroll':
                return [['kind' => 'payroll', 'group' => 'payroll'] + ($record ?? []) + $line];

            case 'supplier_payment':
                return array_map(
                    fn (array $share) => $share + ['kind' => 'expense', 'group' => 'supplier'] + ($record['line'] ?? []) + $line,
                    $this->shares($line['cents'], $record['bills'] ?? [])
                );

            case 'tax_remittance':
                return [['kind' => 'remittance', 'group' => 'remittance', 'heading' => self::TAXES] + $line];

            case 'staff_loan':
                return [['kind' => 'other', 'heading' => self::LOANS] + $line];

            case 'bank_reconciliation':
                if ($record !== null) {
                    return [$record + $line];
                }
        }

        // Written by hand, or by a part of the system that names no record: the
        // account on the other side says what it was.
        return [$this->byAccount($piece) + ['description' => trim($line['description'].' — '.$piece['against']['name'], ' —')] + $line];
    }

    /**
     * A fee's entry by how the money in it was paid.
     *
     * An entry that stands is what the fee took, less its plan's instalments and
     * the receipts that have an entry of their own day. An entry of one receipt's
     * day is the receipts of that day. One taken back since is the receipts there
     * were when it was made, and nothing typed later: what the daybook says of a
     * closed month stays as it was. Money in it that no receipt stands for is not
     * known to be paid the way of the receipts beside it.
     *
     * @return list<array{cents: int, method: ?string, day: ?string}>
     */
    private function paidBy(int $cents, array $origin, ?array $paid): array
    {
        if ($paid === null) {
            return [['cents' => $cents, 'method' => null, 'day' => null]];
        }

        if ($origin['type'] === 'fee' && ! $origin['reversed']) {
            return FeeCash::split($cents, array_filter($paid['money'], fn (array $money) => $money['by'] !== 'plan'
                && ! ($money['by'] === 'receipt' && in_array($money['day'], $paid['apart'], true))));
        }

        $day = $paid['day'] ?? $origin['date'];
        $receipts = array_filter($paid['receipts'], fn (array $receipt) => $receipt['day'] === $day && ($receipt['stands'] || $origin['reversed']));

        if (($origin['reversed'] || $receipts === [] || array_sum(array_column($receipts, 'cents')) > $cents) && ($made = $origin['made']) !== null) {
            // A receipt is written just after its entry.
            $soon = Carbon::parse($made)->addSeconds(5)->toDateTimeString();
            $then = fn (array $what) => ($what['typed'] ?? '') <= $soon && ($what['until'] ?? '9') > $made;
            $apart = array_column(array_filter($paid['parts'], $then), 'day');
            $stood = array_filter($paid['receipts'], fn (array $receipt) => $then($receipt)
                && (isset($paid['day']) ? $receipt['day'] === $day : ! in_array($receipt['day'], $apart, true)));

            if ($stood !== [] && array_sum(array_column($stood, 'cents')) <= $cents) {
                return FeeCash::split($cents, $stood);
            }
        }

        return $receipts === [] && $paid['last'] === $day
            ? [['cents' => $cents, 'method' => $paid['method'], 'day' => $day]]
            : FeeCash::split($cents, $receipts);
    }

    /** One part of a fee's entry; it says the day it was received when the entry is of another. */
    private function feePart(array $part, string $date, array $record): array
    {
        $other = $part['day'] !== null && $part['day'] !== $date && isset($record['description']);

        return ['cents' => $part['cents'], 'method' => $part['method']]
            + ($other ? ['description' => $record['description'].' — received '.Carbon::parse($part['day'])->format('j M Y')] : []);
    }

    /**
     * An income or an expense, unless its category holds the money on a capital
     * or third-party account: the owner's capital and fees collected for others
     * are not income, and taxes paid over are not another cost.
     */
    private function bookedKind(string $type, array $piece): string
    {
        $class = $piece['against']['code'][0] ?? '';

        if ($class !== '1' && $class !== '4') {
            return $type;
        }

        $kind = $this->byAccount($piece)['kind'];

        return in_array($kind, ['fee', 'refund'], true) ? $type : $kind;
    }

    /**
     * What a movement is, from the account on its other side (OHADA classes).
     * Money the wrong way for its kind is taken off it: a supplier giving money
     * back is spending with a minus.
     *
     * @return array<string, mixed>
     */
    private function byAccount(array $piece): array
    {
        $code = $piece['against']['code'];
        $class = substr($code, 0, 1);
        $two = substr($code, 0, 2);
        $in = $piece['cents'] > 0;
        $spent = fn (string $kind, array $more) => ['kind' => $kind] + $more + ($in ? ['direction' => 'out', 'cents' => -abs($piece['cents'])] : []);

        return match (true) {
            $class === '7', in_array($two, ['82', '84', '86', '88'], true) => $in
                ? ['kind' => 'income', 'group' => 'by_hand']
                : ['kind' => 'refund', 'heading' => 'Income given back'],
            $class === '3', $class === '6', $class === '8', $two === '40' => $spent('expense', ['group' => 'by_hand']),
            $two === '27' => ['kind' => 'other', 'heading' => self::OTHER],
            $class === '2' => $in
                ? ['kind' => 'other', 'heading' => 'Sale of equipment and buildings']
                : ['kind' => 'expense', 'group' => 'by_hand'],
            in_array($two, ['16', '17', '18'], true) => ['kind' => 'other', 'heading' => self::BORROWED],
            $class === '1' => ['kind' => 'other', 'heading' => self::CAPITAL],
            $two === '41' => $in
                ? ['kind' => 'fee', 'group' => 'by_hand']
                : ['kind' => 'refund', 'heading' => self::REFUNDS],
            str_starts_with($code, '421') => ['kind' => 'other', 'heading' => self::LOANS],
            $two === '42' => $spent('payroll', ['group' => 'payroll']),
            $two === '43', $two === '44' => $spent('remittance', ['group' => 'remittance', 'heading' => self::TAXES]),
            default => ['kind' => 'other', 'heading' => self::OTHER],
        };
    }

    /** One finished line. */
    private function line(array $line, string $date, int $sign = 1, string $before = '', bool $inLedger = true): array
    {
        $this->budgetLines ??= BudgetLine::query()->pluck('name', 'id')->map(fn ($name) => trim((string) $name))->all();

        return [
            'date' => $date,
            'ref' => $line['ref'],
            'description' => $before.$line['description'].($inLedger ? '' : ' (recorded, not yet in the ledger)'),
            'party' => $line['party'] ?? null,
            'heading' => ($line['heading'] ?? '') ?: ($this->budgetLines[$line['line_id'] ?? 0] ?? '') ?: self::NO_LINE,
            'line_id' => $line['line_id'] ?? null,
            'kind' => $line['kind'],
            'direction' => $line['direction'],
            'cents' => $sign * $line['cents'],
            'method' => $line['method'] ?? null,
            'source_id' => $line['source_id'],
            'group' => $line['group'],
            'in_ledger' => $inLedger,
        ];
    }

    // ---------------------------------------------------------------
    // The records behind the entries
    // ---------------------------------------------------------------

    /** @return array<string, array<int, array<string, mixed>>> by reference type, then by record */
    private function records(array $origins): array
    {
        $ids = [];

        foreach ($origins as $origin) {
            if ($origin['type'] !== null && $origin['id'] !== null) {
                $id = $origin['type'] === 'bank_reconciliation' ? $origin['entry'] : $origin['id'];
                $ids[$origin['type']][$id] = $id;
            }
        }

        $records = [];

        foreach ($ids as $type => $list) {
            $records[$type] = match ($type) {
                'fee' => $this->fees($list),
                'fee_receipt' => $this->feeReceipts($list),
                'payment_plan_payment' => $this->planPayments($list),
                'student_credit_receipt' => $this->credits($list, false),
                'student_credit_refund' => $this->credits($list, true),
                'income', 'expense' => $this->booked($type, $list),
                'payroll' => $this->payrolls($list),
                'supplier_payment' => $this->supplierPayments($list),
                'bank_reconciliation' => $this->bankItems($list),
                default => [],
            };
        }

        return $records;
    }

    /**
     * Fees, named and filed under the same budget lines as in the school's own
     * daybook. `paid` is what is known of how their money came in, for paidBy().
     */
    private function fees(array $ids): array
    {
        $this->facultyLines ??= BudgetLine::whereNotNull('faculty_id')->pluck('id', 'faculty_id')->all();
        $money = (new FeeCash())->of($ids);
        $day = fn ($date) => $date === null ? null : substr((string) $date, 0, 10);

        // The receipts the ledger holds, or held, on their own day, and all there have been.
        $parts = DB::table('fee_cash_parts')->whereIn('fee_id', $ids)->get(['fee_id', 'entry_date', 'status', 'created_at', 'updated_at'])->groupBy('fee_id');
        $receipts = DB::table('payment_receipts')->whereIn('fee_id', $ids)->whereIn('verification_status', ['approved', 'reversed'])->where('amount', '>', 0)
            ->orderBy('payment_date')->orderBy('id')->get(['fee_id', 'payment_date', 'amount', 'payment_method', 'verification_status', 'created_at', 'updated_at', FeeCash::typed()])->groupBy('fee_id');

        return DB::table('fees as f')
            ->leftJoin('default_account_mappings as m', fn ($join) => $join->on('m.category_id', '=', 'f.category_id')
                ->where('m.mapping_type', '=', 'fee_category'))
            ->leftJoin('fees_categories as fc', 'fc.id', '=', 'f.category_id')
            ->leftJoin('student_enrolls as se', 'se.id', '=', 'f.student_enroll_id')
            ->leftJoin('programs as p', 'p.id', '=', 'se.program_id')
            ->leftJoin('students as s', 's.id', '=', 'se.student_id')
            ->leftJoin('applications as ap', 'ap.id', '=', 'f.applicant_id')
            ->whereIn('f.id', $ids)
            ->selectRaw("f.id, f.pay_date, f.payment_method, m.budget_line_id as mapped_line, fc.title as category, fc.is_admission, fc.is_resit, p.faculty_id,
                         TRIM(CONCAT(COALESCE(s.first_name, ap.first_name, ''), ' ', COALESCE(s.last_name, ap.last_name, ''))) as payer")
            ->get()
            ->keyBy('id')
            ->map(function ($fee) use ($money, $parts, $receipts, $day) {
                $tuition = ! $fee->is_admission && ! $fee->is_resit;
                $line = ($tuition && $fee->faculty_id ? $this->facultyLines[$fee->faculty_id] ?? null : null) ?? $fee->mapped_line;

                return [
                    'ref' => 'FEE-'.$fee->id,
                    'description' => ($fee->payer ?: 'Student').' — '.(trim((string) $fee->category) ?: 'Fee'),
                    'party' => $fee->payer ?: null,
                    'line_id' => $line ? (int) $line : null,
                    'source_id' => 'fee:'.$fee->id,
                    'paid' => [
                        'money' => $money[$fee->id] ?? [],
                        'apart' => collect($parts[$fee->id] ?? [])->where('status', 'active')->map(fn ($part) => $day($part->entry_date))->all(),
                        'parts' => collect($parts[$fee->id] ?? [])->map(fn ($part) => ['day' => $day($part->entry_date), 'typed' => $part->created_at,
                            'until' => $part->status === 'active' ? null : $part->updated_at])->all(),
                        'receipts' => collect($receipts[$fee->id] ?? [])->map(fn ($receipt) => ['day' => $day($receipt->payment_date), 'cents' => Cents::of($receipt->amount),
                            'method' => self::feeMethod($receipt->payment_method), 'stands' => $receipt->verification_status === 'approved',
                            'typed' => $receipt->typed ?? $receipt->created_at, 'until' => $receipt->verification_status === 'approved' ? null : $receipt->updated_at])->all(),
                        'last' => $day($fee->pay_date),
                        'method' => self::feeMethod($fee->payment_method),
                    ],
                ];
            })
            ->all();
    }

    /** Earlier receipts posted apart: the fee, and the day the receipts are of. */
    private function feeReceipts(array $ids): array
    {
        $parts = DB::table('fee_cash_parts')->whereIn('id', $ids)->get(['id', 'fee_id', 'entry_date']);
        $fees = $this->fees($parts->pluck('fee_id')->unique()->values()->all());

        return $parts->filter(fn ($part) => isset($fees[$part->fee_id]))->keyBy('id')
            ->map(function ($part) use ($fees) {
                $fee = $fees[$part->fee_id];
                $fee['paid']['day'] = substr((string) $part->entry_date, 0, 10);

                return $fee;
            })
            ->all();
    }

    private function planPayments(array $ids): array
    {
        $payments = DB::table('payment_plan_payments as pay')
            ->join('payment_plan_installments as i', 'i.id', '=', 'pay.installment_id')
            ->join('payment_plans as p', 'p.id', '=', 'i.payment_plan_id')
            ->whereIn('pay.id', $ids)
            ->get(['pay.id', 'pay.payment_method', 'p.fee_id']);
        $fees = $this->fees($payments->pluck('fee_id')->filter()->unique()->values()->all());

        return $payments->keyBy('id')
            ->map(fn ($payment) => ['method' => self::planMethod($payment->payment_method)] + ($fees[$payment->fee_id] ?? []))
            ->all();
    }

    private function credits(array $ids, bool $refund): array
    {
        return DB::table('student_credit_postings as p')
            ->join('student_credits as c', 'c.id', '=', 'p.student_credit_id')
            ->leftJoin('students as s', 's.id', '=', 'c.student_id')
            ->whereIn('p.id', $ids)
            ->selectRaw("p.id, c.id as credit_id, c.received_method, c.refund_method,
                         TRIM(CONCAT(COALESCE(s.first_name, ''), ' ', COALESCE(s.last_name, ''))) as student")
            ->get()
            ->keyBy('id')
            ->map(fn ($credit) => [
                'description' => ($credit->student ?: 'Student').' — '.($refund ? 'Money given back' : 'Paid in advance'),
                'party' => $credit->student ?: null,
                'method' => $refund ? (self::REFUND_METHODS[$credit->refund_method] ?? null) : self::feeMethod($credit->received_method),
                'source_id' => 'student_credit:'.$credit->credit_id,
            ])
            ->all();
    }

    /** Incomes and expenses, under the budget line of the record or else of its category. */
    private function booked(string $type, array $ids): array
    {
        [$table, $categories, $prefix] = $type === 'income'
            ? ['incomes', 'income_categories', 'INC-']
            : ['expenses', 'expense_categories', 'EXP-'];

        return DB::table($table.' as t')
            ->leftJoin('default_account_mappings as m', fn ($join) => $join->on('m.category_id', '=', 't.category_id')
                ->where('m.mapping_type', '=', $type.'_category'))
            ->leftJoin($categories.' as c', 'c.id', '=', 't.category_id')
            ->whereIn('t.id', $ids)
            ->selectRaw('t.id, t.title, t.reference, t.payment_method, COALESCE(t.budget_line_id, m.budget_line_id) as line_id, c.title as category')
            ->get()
            ->keyBy('id')
            ->map(fn ($row) => [
                'ref' => trim((string) $row->reference) ?: $prefix.$row->id,
                'description' => implode(' — ', array_unique(array_filter([trim((string) $row->title), trim((string) $row->category)]))) ?: ucfirst($type),
                'line_id' => $row->line_id ? (int) $row->line_id : null,
                'method' => self::method($row->payment_method),
                'source_id' => $type.':'.$row->id,
            ])
            ->all();
    }

    /** Salaries, on the budget line their largest cost account is filed under. */
    private function payrolls(array $ids): array
    {
        $budgetLines = DB::table('journal_entries as e')
            ->join('journal_entry_lines as l', 'l.journal_entry_id', '=', 'e.id')
            ->join('chart_of_accounts as a', 'a.id', '=', 'l.account_id')
            ->join('default_account_mappings as m', fn ($join) => $join->on('m.debit_account_id', '=', 'l.account_id')
                ->whereIn('m.mapping_type', self::PAYROLL_MAPPINGS))
            ->where('e.reference_type', 'payroll')->whereIn('e.reference_id', $ids)->where('e.is_posted', 1)
            ->whereIn('a.class_number', [2, 6])->whereNotNull('m.budget_line_id')
            ->orderByDesc('l.debit')->orderByDesc('e.id')->orderBy('l.id')->orderBy('m.id')
            ->get(['e.reference_id', 'm.budget_line_id'])
            ->unique('reference_id')
            ->pluck('budget_line_id', 'reference_id');

        return DB::table('payrolls')->whereIn('id', $ids)->pluck('payment_method', 'id')
            ->map(fn ($method, $id) => array_filter([
                'line_id' => isset($budgetLines[$id]) ? (int) $budgetLines[$id] : null,
                'method' => $method ? (self::PAYROLL_METHODS[(int) $method] ?? 'other') : null,
            ]))
            ->all();
    }

    /** Payments to suppliers, with what each pays of its bills' lines, by budget line. */
    private function supplierPayments(array $ids): array
    {
        $bills = DB::table('supplier_payment_allocations as a')
            ->join('supplier_bills as b', 'b.id', '=', 'a.supplier_bill_id')
            ->join('supplier_bill_lines as l', 'l.supplier_bill_id', '=', 'b.id')
            ->leftJoin('default_account_mappings as m', fn ($join) => $join->on('m.category_id', '=', 'l.expense_category_id')
                ->where('m.mapping_type', '=', 'expense_category'))
            ->whereIn('a.supplier_payment_id', $ids)
            ->where('b.total', '>', 0)
            ->orderBy('a.id')->orderBy('l.id')
            ->get(['a.supplier_payment_id', 'a.amount as paid', 'b.number', 'b.total', 'l.amount', 'm.budget_line_id'])
            ->groupBy('supplier_payment_id');

        return DB::table('supplier_payments as p')
            ->leftJoin('item_suppliers as s', 's.id', '=', 'p.supplier_id')
            ->whereIn('p.id', $ids)
            ->get(['p.id', 'p.number', 'p.payment_method', 's.title as supplier'])
            ->keyBy('id')
            ->map(function ($payment) use ($bills) {
                $paid = $bills[$payment->id] ?? collect();
                $byLine = [];

                foreach ($paid as $bill) {
                    $line = (int) $bill->budget_line_id;
                    $byLine[$line] = ($byLine[$line] ?? 0) + 100 * $bill->paid * $bill->amount / $bill->total;
                }

                return [
                    'line' => [
                        'ref' => (string) $payment->number,
                        'description' => 'Paid to '.($payment->supplier ?: 'a supplier')
                            .($paid->isEmpty() ? '' : ' — bill '.$paid->pluck('number')->unique()->implode(', ')),
                        'party' => $payment->supplier ?: null,
                        'method' => self::method($payment->payment_method),
                    ],
                    'bills' => $byLine,
                ];
            })
            ->all();
    }

    /**
     * An amount shared over budget lines, adding up to exactly that amount.
     * What was paid beyond the bills goes on no line.
     *
     * @param  array<int, float>  $byLine  cents by budget line id, 0 for no line
     * @return list<array{line_id: ?int, cents: int}>
     */
    private function shares(int $cents, array $byLine): array
    {
        $left = $cents;
        $total = array_sum($byLine);
        $shares = [];

        foreach ($byLine as $line => $part) {
            $share = min($left, (int) round($total > $cents ? $part * $cents / $total : $part));
            $left -= $share;

            if ($share > 0) {
                $shares[] = ['line_id' => $line ?: null, 'cents' => $share];
            }
        }

        // A few cents of rounding stay with the last share.
        if ($left > 0 && $left <= count($shares)) {
            $shares[array_key_last($shares)]['cents'] += $left;
        } elseif ($left > 0) {
            $shares[] = ['line_id' => null, 'cents' => $left];
        }

        return $shares;
    }

    /** Charges and interest posted from a bank reconciliation, by the entry that posted them. */
    private function bankItems(array $entryIds): array
    {
        return DB::table('bank_reconciliation_items as i')
            ->leftJoin('default_account_mappings as m', fn ($join) => $join->on('m.category_id', '=', 'i.category_id')
                ->whereRaw("m.mapping_type = IF(i.item_type = 'bank_charge', 'expense_category', 'income_category')"))
            ->whereIn('i.journal_entry_id', $entryIds)
            ->whereIn('i.item_type', ['bank_charge', 'bank_interest'])
            ->get(['i.journal_entry_id', 'i.item_type', 'i.description', 'm.budget_line_id'])
            ->keyBy('journal_entry_id')
            ->map(fn ($item) => [
                'kind' => $item->item_type === 'bank_charge' ? 'expense' : 'income',
                'group' => 'bank',
                'description' => trim((string) $item->description) ?: ($item->item_type === 'bank_charge' ? 'Bank charges' : 'Bank interest'),
                'line_id' => $item->budget_line_id ? (int) $item->budget_line_id : null,
            ])
            ->all();
    }

    // ---------------------------------------------------------------
    // What the ledger does not hold
    // ---------------------------------------------------------------

    /** Money recorded in the school's books for these dates with no entry in the ledger. */
    private function missingLines(string $from, string $to, array $ledger): array
    {
        $seen = array_flip(array_column($ledger, 'source_id'));
        $lines = [];

        // A fee is in the ledger as its own entry, its earlier receipts and its
        // plan instalments, so what is missing is its cash less all three. When
        // nothing of it is there, each payment is missing on its own day; when
        // only part is, the rest counts on the day of the last payment.
        $fees = DB::table('fees as f')
            ->where('f.paid_amount', '>', 0)
            ->where(fn ($q) => $q->whereBetween('f.pay_date', [$from, $to])
                ->orWhereExists(fn ($r) => $r->selectRaw('1')->from('payment_receipts as r')->whereColumn('r.fee_id', 'f.id')
                    ->where('r.verification_status', 'approved')->whereBetween('r.payment_date', [$from, $to]))
                ->orWhereExists(fn ($p) => $p->selectRaw('1')->from('payment_plan_payments as pay')
                    ->join('payment_plan_installments as i', 'i.id', '=', 'pay.installment_id')->join('payment_plans as p', 'p.id', '=', 'i.payment_plan_id')
                    ->whereColumn('p.fee_id', 'f.id')->where('pay.status', '!=', 'reversed')->whereBetween('pay.payment_date', [$from, $to])))
            ->orderBy('f.id')
            ->get(['f.id', 'f.pay_date', DB::raw(Fee::cashReceivedSql('f').' as cash')]);
        $posted = $this->feesInLedger($fees->pluck('id')->all());
        $missing = $fees->filter(fn ($fee) => Cents::of($fee->cash) > ($posted[$fee->id] ?? 0))->keyBy('id');

        foreach ($this->fees($missing->keys()->all()) as $id => $fee) {
            $last = substr((string) $missing[$id]->pay_date, 0, 10);
            $parts = ($posted[$id] ?? 0) === 0 ? $fee['paid']['money']
                : array_map(fn (array $part) => ['day' => $last] + $part, FeeCash::split(Cents::of($missing[$id]->cash) - $posted[$id], $fee['paid']['money']));

            foreach ($parts as $part) {
                if ($part['day'] >= $from && $part['day'] <= $to) {
                    $lines[] = $this->line(['kind' => 'fee', 'direction' => 'in', 'group' => 'fee', 'cents' => $part['cents'], 'method' => $part['method']] + $fee,
                        $part['day'], 1, '', false);
                }
            }
        }

        foreach (['income' => ['incomes', 'in'], 'expense' => ['expenses', 'out']] as $type => [$table, $direction]) {
            $rows = $this->withoutEntry(DB::table($table.' as t')->whereBetween('t.date', [$from, $to])->where('t.amount', '>', 0), $type)
                ->get(['t.id', 't.date', 't.amount'])->reject(fn ($row) => isset($seen[$type.':'.$row->id]))->keyBy('id');

            foreach ($this->booked($type, $rows->keys()->all()) as $id => $record) {
                $lines[] = $this->line(['kind' => $type, 'direction' => $direction, 'group' => $type, 'cents' => Cents::of($rows[$id]->amount)] + $record,
                    substr((string) $rows[$id]->date, 0, 10), 1, '', false);
            }
        }

        $payrolls = $this->withoutEntry(DB::table('payrolls as t')->whereBetween('t.pay_date', [$from, $to])
            ->where('t.status', 1)->where('t.net_salary', '>', 0), 'payroll')
            ->leftJoin('users as u', 'u.id', '=', 't.user_id')
            ->selectRaw("t.id, t.pay_date, t.net_salary, t.payment_method, TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, ''))) as staff")
            ->get()->reject(fn ($row) => isset($seen['payroll:'.$row->id]));

        foreach ($payrolls as $row) {
            $lines[] = $this->line([
                'ref' => 'PAY-'.$row->id, 'description' => trim('Salary Payment - '.$row->staff, ' -'), 'kind' => 'payroll', 'direction' => 'out',
                'group' => 'payroll', 'cents' => Cents::of($row->net_salary), 'source_id' => 'payroll:'.$row->id,
                'method' => $row->payment_method ? (self::PAYROLL_METHODS[(int) $row->payment_method] ?? 'other') : null,
            ], substr((string) $row->pay_date, 0, 10), 1, '', false);
        }

        $loans = DB::table('staff_loans as t')->leftJoin('users as u', 'u.id', '=', 't.user_id')
            ->whereBetween('t.given_on', [$from, $to])->whereNull('t.journal_entry_id')->where('t.status', '!=', 'cancelled')->where('t.amount', '>', 0)
            ->selectRaw("t.id, t.given_on, t.amount, t.title, TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, ''))) as staff")
            ->orderBy('t.id')->get();

        foreach ($loans as $row) {
            $lines[] = $this->line([
                'ref' => 'LOAN-'.$row->id, 'description' => trim($row->title.' given - '.$row->staff, ' -'), 'kind' => 'other', 'direction' => 'out',
                'group' => 'other', 'heading' => self::LOANS, 'cents' => Cents::of($row->amount), 'source_id' => 'staff_loan:'.$row->id,
            ], substr((string) $row->given_on, 0, 10), 1, '', false);
        }

        return $lines;
    }

    /** What the ledger holds of each fee's cash, in cents. */
    private function feesInLedger(array $feeIds): array
    {
        $held = [];

        $sources = [
            'fee' => fn ($q) => $q->join('fees as s', 's.id', '=', 'e.reference_id')->addSelect('s.id as fee_id'),
            'fee_receipt' => fn ($q) => $q->join('fee_cash_parts as s', 's.id', '=', 'e.reference_id')->addSelect('s.fee_id'),
            'payment_plan_payment' => fn ($q) => $q->join('payment_plan_payments as pay', 'pay.id', '=', 'e.reference_id')
                ->join('payment_plan_installments as i', 'i.id', '=', 'pay.installment_id')
                ->join('payment_plans as s', 's.id', '=', 'i.payment_plan_id')->addSelect('s.fee_id'),
        ];

        foreach ($sources as $type => $fee) {
            foreach (array_chunk($feeIds, 1000) as $chunk) {
                $column = $type === 'fee' ? 's.id' : 's.fee_id';

                $rows = $fee(DB::table('journal_entries as e'))
                    ->join('journal_entry_lines as l', 'l.journal_entry_id', '=', 'e.id')
                    ->join('chart_of_accounts as a', 'a.id', '=', 'l.account_id')
                    ->where('e.reference_type', $type)->where('e.is_posted', 1)->where('e.is_reversed', 0)->whereNull('e.deleted_at')
                    ->where('a.class_number', LedgerSummaryService::CLASS_TREASURY)
                    ->whereIn($column, $chunk)
                    ->groupBy($column)
                    ->selectRaw('SUM(l.debit) - SUM(l.credit) as cash')
                    ->get();

                foreach ($rows as $row) {
                    $held[$row->fee_id] = ($held[$row->fee_id] ?? 0) + Cents::of($row->cash);
                }
            }
        }

        return $held;
    }

    /** Records with no live entry in the ledger. */
    private function withoutEntry($query, string $type)
    {
        return $query->whereNotExists(fn ($q) => $q->selectRaw('1')->from('journal_entries as e')
            ->where('e.reference_type', $type)->whereColumn('e.reference_id', 't.id')
            ->where('e.is_posted', 1)->where('e.is_reversed', 0)->whereNull('e.deleted_at'))
            ->orderBy('t.id');
    }

    // ---------------------------------------------------------------

    /** Cash, bank or mobile money, from the cash account itself. */
    private function accountMethod(int $id, string $code): ?string
    {
        if (! array_key_exists($id, $this->accountMethods)) {
            $set = DB::table('ledger_cash_settings')->first();

            $this->accountMethods[$id] = match (true) {
                $set && (int) $set->cash_account_id === $id => 'cash',
                $set && (int) $set->bank_account_id === $id => 'bank',
                $set && (int) $set->mobile_money_account_id === $id => 'mobile_money',
                str_starts_with($code, '57') => 'cash',
                str_starts_with($code, '52'), str_starts_with($code, '53') => 'bank',
                str_starts_with($code, '55') => 'mobile_money',
                default => null,
            };
        }

        return $this->accountMethods[$id];
    }
}
