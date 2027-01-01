<?php

namespace App\Services\Shop;

use App\Models\DefaultAccountMapping;
use App\Models\Equipment\Loan;
use App\Models\FiscalYear;
use App\Models\Income;
use App\Models\PaymentAccount;
use App\Models\PaymentAccountTransaction;
use App\Models\Shop\Giveback;
use App\Models\Shop\Sale;
use App\Models\Shop\SaleLine;
use App\Models\Shop\Setting;
use App\Models\Shop\Sheet;
use App\Models\Shop\Till;
use App\Models\Student;
use App\Models\Supply\Supply;
use App\Models\TransactionMapping;
use App\Services\Accounting\BudgetLineChoices;
use App\Services\Accounting\CashAccounts;
use App\Services\Equipment\DeskRefusal;
use App\Services\Mailbox\Members;
use App\Services\Supply\SupplyStore;
use App\Support\PaymentMethod;
use App\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Selling at the school shop, and the money it brings.
 *
 * A seller opens a till, sells, and closes it by counting the drawer without
 * being told what should be in it. Somebody else then receives the money, and
 * that is the one moment it enters the accounts: one income for each way of
 * paying, for what was really received. Until then nothing here is income.
 *
 * Locks are always taken in the same order (till, sale, settings, supplies),
 * so two sellers never wait for each other. Refusals are DeskRefusals, in
 * words for the person at the screen.
 */
class Shop
{
    public const MOST_EACH = 500;

    public function __construct(protected SupplyStore $store)
    {
    }

    // ── The till ──────────────────────────────────────────────────────────

    public function open(User $seller, $placeId, $change): Till
    {
        $place = $this->store->place($placeId);
        $change = self::money($change, true);
        if ($change === null) {
            throw new DeskRefusal(__('Write the change you start with, or 0 if the drawer is empty.'));
        }

        return DB::transaction(function () use ($seller, $place, $change) {
            User::whereKey($seller->id)->lockForUpdate()->first();
            if (Till::where('open_for', $seller->id)->exists()) {
                throw new DeskRefusal(__('Your till is already open.'));
            }

            return Till::create(['seller_id' => $seller->id, 'open_for' => $seller->id, 'place_id' => $place->id, 'state' => Till::OPEN, 'opened_at' => now(), 'opening_change' => $change]);
        });
    }

    /** The seller's own open till, locked, and opened today. */
    protected function till(User $seller): Till
    {
        $till = Till::where('open_for', $seller->id)->lockForUpdate()->first();
        if (!$till) {
            throw new DeskRefusal(__('Open your till first.'));
        }
        if ($till->isStale()) {
            throw new DeskRefusal(__('Your till is still open from :day. Count it and close it first.', ['day' => $till->opened_at->format('d/m/Y')]));
        }

        return $till;
    }

    /**
     * @param array<int, mixed> $notes  note or coin => how many; used when any is filled
     * @param mixed             $counted the total, when the notes were not listed
     */
    public function close(User $seller, array $notes, $counted, ?string $note): Till
    {
        $listed = [];
        foreach (Till::NOTES as $n) {
            $v = trim((string) ($notes[$n] ?? ''));
            if ($v === '') {
                continue;
            }
            if (!ctype_digit($v) || (int) $v > 100000) {
                throw new DeskRefusal(__('How many of :n? Write a whole number.', ['n' => number_format($n)]));
            }
            $listed[$n] = (int) $v;
        }
        $total = $listed ? (float) collect($listed)->map(fn ($k, $n) => $k * $n)->sum() : self::money($counted, true);
        if ($total === null) {
            throw new DeskRefusal(__('Count the money in the drawer and write it, even if it is 0.'));
        }

        return DB::transaction(function () use ($seller, $listed, $total, $note) {
            $till = Till::where('open_for', $seller->id)->lockForUpdate()->first();
            if (!$till) {
                throw new DeskRefusal(__('This till is already closed.'));
            }
            foreach (Till::METHODS as $m) {
                if ($m === PaymentMethod::CASH || $till->sales()->where('method', $m)->exists() || $till->returns()->where('method', $m)->exists()) {
                    $till->money()->create(['method' => $m, 'expected' => $till->taken($m)]);
                }
            }
            $till->update(['state' => Till::CLOSED, 'open_for' => null, 'closed_at' => now(), 'counted_cash' => $total, 'notes_counted' => $listed ?: null, 'close_note' => $note]);

            return $till->load('money');
        });
    }

    // ── Selling ───────────────────────────────────────────────────────────

    /**
     * @param array{rows?: array, charges?: array, buyer_type?: string, buyer_id?: mixed, buyer_name?: ?string, method?: mixed, reference?: ?string, given?: mixed, total?: mixed, once?: string} $d
     */
    public function sell(User $seller, array $d): Sale
    {
        $once = SupplyStore::slip($d['once'] ?? null);
        $rows = array_filter((array) ($d['rows'] ?? []), fn ($r) => (int) ($r['item'] ?? 0) > 0);
        $charges = collect((array) ($d['charges'] ?? []))->map(fn ($i) => (int) $i)->filter()->unique()->values();
        if (!$rows && $charges->isEmpty()) {
            throw new DeskRefusal(__('Choose at least one item.'));
        }
        $lines = $rows ? $this->store->lines($rows) : [];
        foreach ($lines as $n) {
            if ($n != (int) $n || $n > self::MOST_EACH) {
                throw new DeskRefusal(__('Sell whole numbers, :most at most of one item.', ['most' => self::MOST_EACH]));
            }
        }
        $method = self::method($d['method'] ?? null);
        [$type, $id, $name] = $this->buyer($d['buyer_type'] ?? null, $d['buyer_id'] ?? null, $d['buyer_name'] ?? null);

        return DB::transaction(function () use ($seller, $d, $once, $lines, $charges, $method, $type, $id, $name) {
            $till = $this->till($seller);
            // Pressed twice, or sent again after the connection dropped: the first one counts.
            if ($done = Sale::where('once', $once)->first()) {
                return $done;
            }
            $setting = Setting::whereKey(Setting::current()->id)->lockForUpdate()->first();

            $items = Supply::with('product')->whereIn('id', array_keys($lines))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $write = [];
            foreach ($lines as $supplyId => $n) {
                $s = $items[$supplyId];
                if (!$s->for_sale || !$s->sale_price || !$s->product?->status) {
                    throw new DeskRefusal(__('The shop does not sell :item.', ['item' => $s->name]));
                }
                $write[] = ['supply_item_id' => $s->id, 'name' => self::label($s), 'quantity' => (int) $n, 'price' => $s->sale_price];
            }
            foreach ($charges as $loanId) {
                $loan = Loan::with('item')->lockForUpdate()->find($loanId);
                if (!$loan || $loan->charge_amount === null || $loan->charge_sale_id) {
                    throw new DeskRefusal(__('The lost or damaged item was already settled. Choose the person again.'));
                }
                if ($loan->borrower() !== [$type, $id]) {
                    throw new DeskRefusal(__(':item was borrowed by somebody else.', ['item' => $loan->item?->code]));
                }
                $write[] = ['loan_id' => $loan->id, 'quantity' => 1, 'price' => $loan->charge_amount, 'name' => Str::limit(($loan->status === Loan::LOST ? __('Lost item') : __('Damaged item')) . ': ' . $loan->item?->code . ' ' . $loan->item?->name, 195)];
            }
            $total = round(collect($write)->sum(fn ($w) => $w['quantity'] * $w['price']), 2);
            if (abs($total - (float) (self::money($d['total'] ?? null, true) ?? -1)) > 0.001) {
                throw new DeskRefusal(__('A price has just changed: the total is now :total FCFA. Check it with the buyer, then try again.', ['total' => number_format($total)]));
            }

            [$reference, $given] = $this->payment($d, $method, $total);
            $sale = Sale::create(['number' => $this->number($setting), 'once' => $once, 'till_id' => $till->id, 'buyer_type' => $type, 'buyer_id' => $id, 'buyer_name' => $name,
                'total' => $total, 'method' => $method, 'reference' => $reference, 'given' => $given, 'sold_by' => $seller->id]);
            $sale->lines()->createMany($write);
            if ($lines) {
                $this->store->sold($till->place, $lines, $once, $sale->id, $type === 'other' ? null : $type, $id);
            }
            foreach ($charges as $loanId) {
                $loan = Loan::find($loanId);
                $loan->update(['charge_sale_id' => $sale->id] + ($loan->follow_up && !$loan->follow_up_cleared_at
                    ? ['follow_up_cleared_at' => now(), 'follow_up_cleared_by' => $seller->id, 'follow_up_note' => __('Paid at the shop, receipt :n', ['n' => $sale->number])] : []));
            }

            return $sale;
        });
    }

    protected static function method($v): int
    {
        if (!in_array((int) $v, Till::METHODS, true)) {
            throw new DeskRefusal(__('Say how it is paid: cash, MTN or Orange Money.'));
        }

        return (int) $v;
    }

    /** What the buyer gave, or the number of the mobile money message. @return array{0:?string, 1:?float} */
    protected function payment(array $d, int $method, float $total): array
    {
        $reference = null;
        $given = null;
        if ($method === PaymentMethod::CASH) {
            if (trim((string) ($d['given'] ?? '')) !== '') {
                $given = self::money($d['given']);
                if ($given === null || $given < $total) {
                    throw new DeskRefusal(__('The buyer gave less than :total FCFA.', ['total' => number_format($total)]));
                }
            }
        } else {
            $reference = strtoupper(trim(preg_replace('/\s+/', '', (string) ($d['reference'] ?? ''))));
            if (strlen($reference) < 4 || strlen($reference) > 80) {
                throw new DeskRefusal(__('Write the transaction number from the mobile money message.'));
            }
            if ($used = Sale::where('method', $method)->where('reference', $reference)->lockForUpdate()->value('number')) {
                throw new DeskRefusal(__('This transaction number was already used on receipt :n.', ['n' => $used]));
            }
        }

        return [$reference, $given];
    }

    /** The next receipt number. Only with the settings row locked. */
    protected function number(Setting $setting): string
    {
        $setting->update(['last_number' => $setting->last_number + 1]);

        return sprintf('SH-%s-%05d', now()->format('Y'), $setting->last_number);
    }

    /**
     * Money handed in by somebody who sold at an event, all of it or a part.
     * An ordinary receipt of this till, so it reaches the accounts like any sale.
     */
    public function payForSheet(User $seller, Sheet $sheet, array $d): Sale
    {
        $once = SupplyStore::slip($d['once'] ?? null);
        $amount = self::money($d['amount'] ?? null);
        if ($amount === null) {
            throw new DeskRefusal(__('Write how much is handed in.'));
        }
        $method = self::method($d['method'] ?? null);

        return DB::transaction(function () use ($seller, $sheet, $d, $once, $amount, $method) {
            $till = $this->till($seller);
            if ($done = Sale::where('once', $once)->first()) {
                return $done;
            }
            $sheet = Sheet::with('event')->lockForUpdate()->findOrFail($sheet->id);
            if (EventSales::isOwn($seller, $sheet)) {
                throw new DeskRefusal(__('Somebody else has to take the money of items you sold yourself.'));
            }
            if ($sheet->owed <= 0) {
                throw new DeskRefusal(__('Nothing is left to pay on this sheet.'));
            }
            if ($amount > $sheet->owed) {
                throw new DeskRefusal(__('Only :n FCFA is left to pay on this sheet.', ['n' => number_format($sheet->owed)]));
            }
            $setting = Setting::whereKey(Setting::current()->id)->lockForUpdate()->first();
            [$reference] = $this->payment(['reference' => $d['reference'] ?? null], $method, $amount);
            $sale = Sale::create(['number' => $this->number($setting), 'once' => $once, 'till_id' => $till->id, 'buyer_type' => $sheet->holder_type, 'buyer_id' => $sheet->holder_id, 'buyer_name' => $sheet->holder(),
                'total' => $amount, 'method' => $method, 'reference' => $reference, 'sold_by' => $seller->id]);
            $sale->lines()->create(['sheet_id' => $sheet->id, 'quantity' => 1, 'price' => $amount, 'name' => Str::limit(__('Sold at :event, sheet :n', ['event' => $sheet->event?->name, 'n' => $sheet->number()]), 195)]);
            $sheet->settle($seller->id);

            return $sale;
        });
    }

    /** @return array{0:string, 1:?int, 2:?string} */
    public function buyer(?string $type, $id, ?string $name, ?string $refusal = null): array
    {
        $id = (int) $id;
        if ($type === Members::STUDENT && Student::whereKey($id)->exists() || $type === Members::STAFF && User::whereKey($id)->exists()) {
            return [$type, $id, Str::limit(app(Members::class)->name([$type, $id]), 145)];
        }
        if ($type === 'other') {
            return ['other', null, trim((string) $name) !== '' ? Str::limit(trim($name), 145) : null];
        }
        throw new DeskRefusal($refusal ?? __('Say who is buying.'));
    }

    /** "School T-shirt, L" */
    public static function label(Supply $s): string
    {
        return ($s->product?->name ?? $s->name) . ($s->size ? ', ' . $s->size : '');
    }

    /** A whole amount in FCFA, or null. "10 000" and "10,000" are ten thousand. */
    public static function money($v, bool $zero = false): ?float
    {
        $v = preg_replace('/\.0+$/', '', str_replace([' ', ',', "\u{00A0}", "\u{202F}"], '', trim((string) $v)));
        if (!ctype_digit($v) || strlen($v) > 11 || (!$zero && (int) $v === 0)) {
            return null;
        }

        return (float) $v;
    }

    // ── Brought back ──────────────────────────────────────────────────────

    /** May this person still take it back? Days counted from the sale; whoever manages the shop may later. */
    public static function mayReturn(Sale $sale, User $user): bool
    {
        return $user->can('shop-manage') || ($user->can('shop-sell') && $sale->created_at->copy()->addDays(Setting::current()->return_days)->endOfDay()->isFuture());
    }

    /**
     * Give the money back, or another size for the same price.
     *
     * @param ?int $newId the supply it is exchanged for; null pays the money back
     */
    public function takeBack(User $by, SaleLine $line, $quantity, ?int $newId, bool $restock, ?string $reason, ?string $once = null): Giveback
    {
        $once = SupplyStore::slip($once);
        $reason = trim((string) $reason);
        if ($reason === '') {
            throw new DeskRefusal(__('Say why it came back.'));
        }

        return DB::transaction(function () use ($by, $line, $quantity, $newId, $restock, $reason, $once) {
            $till = $this->till($by);
            $sale = Sale::lockForUpdate()->findOrFail($line->sale_id);
            if (Giveback::where('once', $once)->exists()) {
                throw new DeskRefusal(__('This was already saved. Look at the receipt.'));
            }
            $line = SaleLine::with('supply')->lockForUpdate()->findOrFail($line->id);
            if (!self::mayReturn($sale, $by)) {
                throw new DeskRefusal(__('This was sold more than :n days ago. Ask the person who manages the shop.', ['n' => Setting::current()->return_days]));
            }
            if (($line->loan_id || $line->sheet_id) && ($newId || !$by->can('shop-manage'))) {
                throw new DeskRefusal($line->sheet_id ? __('Only the person who manages the shop can give back money handed in for an event.') : __('Only the person who manages the shop can pay back a lost or damaged item.'));
            }
            $sheet = $line->sheet_id ? Sheet::lockForUpdate()->find($line->sheet_id) : null;
            $n = (string) $quantity;
            if (!ctype_digit($n) || (int) $n < 1 || (int) $n > $line->kept()) {
                throw new DeskRefusal($line->kept() > 0 ? __('At most :n can come back.', ['n' => $line->kept()]) : __('Everything on this line already came back.'));
            }
            $n = (int) $n;

            $amount = 0.0;
            $newLine = null;
            if ($newId) {
                $new = Supply::with('product')->lockForUpdate()->find($newId);
                if (!$new || !$new->for_sale || $new->shop_product_id !== $line->supply?->shop_product_id || $new->id === $line->supply_item_id) {
                    throw new DeskRefusal(__('Choose another size of the same item.'));
                }
                if (abs($new->sale_price - $line->price) > 0.001) {
                    throw new DeskRefusal(__('That size has another price. Pay the money back, then sell the new one.'));
                }
                $newLine = $sale->lines()->create(['supply_item_id' => $new->id, 'name' => self::label($new), 'quantity' => $n, 'price' => $line->price]);
                $this->store->sold($till->place, [$new->id => (float) $n], $once, $sale->id, $sale->buyer_type === 'other' ? null : $sale->buyer_type, $sale->buyer_id);
            } else {
                $amount = round($n * $line->price, 2);
                // So what is handed over at closing time is never less than nothing.
                if ($amount > $till->taken($sale->method)) {
                    throw new DeskRefusal(__('You have only taken :n FCFA in :method today. Sell first, or ask the accountant to pay it back.', ['n' => number_format($till->taken($sale->method)), 'method' => $sale->methodLabel()]));
                }
            }
            if ($line->supply_item_id && $restock) {
                $this->store->soldBack($line->supply_item_id, $till->place_id, $n, $once, $sale->id, $reason);
            }
            if ($line->loan_id) {
                Loan::whereKey($line->loan_id)->update(['charge_sale_id' => null, 'charge_amount' => null]);
            }
            $line->update(['returned' => $line->returned + $n]);
            $sheet?->settle($by->id);

            return Giveback::create([
                'once' => $once, 'sale_id' => $sale->id, 'sale_line_id' => $line->id, 'till_id' => $till->id, 'quantity' => $n, 'amount' => $amount, 'method' => $sale->method,
                'new_line_id' => $newLine?->id, 'restocked' => $line->supply_item_id ? $restock : false, 'reason' => $reason, 'done_by' => $by->id,
            ]);
        });
    }

    // ── Receiving the money ───────────────────────────────────────────────

    /** Nobody receives their own till, so two people always know. A Super Admin may, in a school where nobody else can. */
    public static function mayReceive(User $user, Till $till): bool
    {
        return $user->can('shop-cash') && ((int) $till->seller_id !== (int) $user->id || $user->hasRole('Super Admin'));
    }

    /** Why the accounts cannot take the money yet, or null. */
    public static function notReady(?int $categoryId = null): ?string
    {
        $categoryId ??= Setting::current()->income_category_id;
        if (!$categoryId) {
            return __('The accounts do not know where to file shop money yet. Choose the income category in the shop settings.');
        }
        if (!(new BudgetLineChoices())->isUsable(BudgetLineChoices::INCOME, $categoryId)) {
            return __('The income category of the shop is not filed under a budget line. Choose another one in the shop settings.');
        }

        return self::mapping($categoryId) ? null : __('The income category of the shop is not linked to an account. Link it under Accounting, or choose another one in the shop settings.');
    }

    protected static function mapping(int $categoryId): ?DefaultAccountMapping
    {
        return DefaultAccountMapping::where('mapping_type', BudgetLineChoices::INCOME)->where('category_id', $categoryId)->where('status', 'active')->first();
    }

    /** The day it was sold, or today when those books are closed. */
    public static function incomeDate(Till $till): string
    {
        $day = $till->opened_at->toDateString();
        $period = FiscalYear::periodForDate($day);

        return $period && !$period->is_closed && !FiscalYear::forDate($day)->is_closed ? $day : today()->toDateString();
    }

    /**
     * What receiving would write, for the review before it is confirmed.
     *
     * @param array<int, mixed> $received method => amount
     * @param array<int, mixed> $accounts method => payment account id
     * @return array{date: string, lines: array<int, array>, received: float, expected: float, missing: float}
     */
    public function plan(Till $till, array $received, array $accounts): array
    {
        if ($why = self::notReady()) {
            throw new DeskRefusal($why);
        }
        $setting = Setting::current();
        $mapping = self::mapping($setting->income_category_id);
        $cash = app(CashAccounts::class);
        $lines = [];
        foreach ($till->money as $m) {
            $amount = self::money($received[$m->method] ?? null, true);
            if ($amount === null) {
                throw new DeskRefusal(__('Write how much you received in :method, even if it is 0.', ['method' => PaymentMethod::label($m->method)]));
            }
            $account = !empty($accounts[$m->method]) ? PaymentAccount::where('status', 1)->find((int) $accounts[$m->method]) : null;
            if (!empty($accounts[$m->method]) && !$account) {
                throw new DeskRefusal(__('This cash box or bank account is no longer used.'));
            }
            $ledger = $cash->forPaymentAccount($account?->id) ?? $cash->forCurrentMethod($m->method) ?? $mapping->debit_account_id;
            $lines[$m->method] = [
                'method' => PaymentMethod::label($m->method), 'expected' => $m->expected, 'received' => $amount, 'account' => $account,
                'into' => \App\Models\ChartOfAccount::find($ledger), 'from' => \App\Models\ChartOfAccount::find($mapping->credit_account_id),
            ];
        }
        $in = round(collect($lines)->sum('received'), 2);
        $expected = round(collect($lines)->sum('expected'), 2);

        return ['date' => self::incomeDate($till), 'category' => $setting->category, 'lines' => $lines, 'received' => $in, 'expected' => $expected, 'missing' => round($in - $expected, 2)];
    }

    public function receive(Till $till, User $by, array $received, array $accounts, ?string $note): Till
    {
        return DB::transaction(function () use ($till, $by, $received, $accounts, $note) {
            $till = Till::with('money', 'seller')->lockForUpdate()->findOrFail($till->id);
            if ($till->state !== Till::CLOSED) {
                throw new DeskRefusal($till->state === Till::OPEN ? __('The seller has not closed this till yet.') : __('This money was already received.'));
            }
            if (!self::mayReceive($by, $till)) {
                throw new DeskRefusal(__('Somebody else has to receive the money of your own till.'));
            }
            $plan = $this->plan($till, $received, $accounts);
            $note = trim((string) $note);
            if ($note === '' && collect($plan['lines'])->contains(fn ($l) => abs($l['received'] - $l['expected']) > 0.001)) {
                throw new DeskRefusal(__('What you received is not what was sold. Write what the seller says about it.'));
            }
            foreach ($till->money as $m) {
                $l = $plan['lines'][$m->method];
                $income = $l['received'] > 0 ? $this->income($till, $plan, $m->method, $l, $by) : null;
                $m->update(['received' => $l['received'], 'income_id' => $income?->id, 'payment_account_id' => $l['account']?->id]);
            }
            $till->update(['state' => Till::RECEIVED, 'received_by' => $by->id, 'received_at' => now(), 'receive_note' => $note ?: null]);

            return $till;
        });
    }

    protected function income(Till $till, array $plan, int $method, array $l, User $by): Income
    {
        $title = __('School shop, till no. :n', ['n' => $till->id]) . ' (' . $till->seller?->name . ')';
        $income = Income::create([
            'category_id' => $plan['category']->id, 'title' => Str::limit($title, 185), 'amount' => $l['received'], 'date' => $plan['date'], 'reference' => 'SHOP-' . $till->id,
            'payment_method' => $method, 'payment_account_id' => $l['account']?->id, 'note' => __('From the school shop. It is changed from the till, not here.'), 'status' => 1, 'created_by' => $by->id,
        ]);
        // The observer posts it. If it could not, nothing is received: money must not sit outside the ledger.
        if (!TransactionMapping::where('transaction_type', 'income')->where('transaction_id', $income->id)->where('status', 'active')->whereNotNull('journal_entry_id')->exists()) {
            throw new DeskRefusal(__('The accounts refused this money. Nothing was saved. Ask the accountant to look at the income category of the shop.'));
        }
        $l['account'] && $this->book($l['account']->id, $income, $l['received'], 'credit', $by);

        return $income;
    }

    /** The cash box's own book, kept as the income page keeps it. */
    protected function book(int $accountId, Income $income, float $amount, string $way, User $by): void
    {
        $account = PaymentAccount::lockForUpdate()->findOrFail($accountId);
        $balance = round($account->current_balance + ($way === 'credit' ? $amount : -$amount), 2);
        PaymentAccountTransaction::create([
            'payment_account_id' => $account->id, 'transaction_type' => $way, 'amount' => $amount, 'transaction_date' => $income->date,
            'title' => ($way === 'credit' ? 'Income - ' : 'Cancelled: Income - ') . $income->title, 'payment_method' => $income->payment_method,
            'reference_type' => 'income', 'reference_id' => $income->id, 'balance_after' => $balance, 'created_by' => $by->id,
        ]);
        $account->update(['current_balance' => $balance]);
    }

    /** A mistake in receiving: the income is cancelled, and the till waits to be received again. */
    public function undoReceive(Till $till, User $by): void
    {
        DB::transaction(function () use ($till, $by) {
            $till = Till::with('money.income')->lockForUpdate()->findOrFail($till->id);
            if ($till->state !== Till::RECEIVED) {
                throw new DeskRefusal(__('This money was not received yet.'));
            }
            if (!self::mayReceive($by, $till)) {
                throw new DeskRefusal(__('Somebody else has to do this for your own till.'));
            }
            foreach ($till->money as $m) {
                if ($m->income) {
                    $period = FiscalYear::periodForDate($m->income->date);
                    if ($period?->is_closed) {
                        throw new DeskRefusal(__('The books of :month are closed, so this can no longer be cancelled.', ['month' => Carbon::parse($m->income->date)->format('m/Y')]));
                    }
                    $m->payment_account_id && $this->book($m->payment_account_id, $m->income, (float) $m->income->amount, 'debit', $by);
                    $income = $m->income;
                    $income->delete();
                    if (TransactionMapping::where('transaction_type', 'income')->where('transaction_id', $income->id)->where('status', 'active')->exists()) {
                        throw new DeskRefusal(__('The accounts could not cancel this money. Nothing was changed.'));
                    }
                }
                $m->update(['received' => null, 'income_id' => null, 'payment_account_id' => null]);
            }
            $till->update(['state' => Till::CLOSED, 'received_by' => null, 'received_at' => null, 'receive_note' => null]);
        });
    }

    /** The till an income came from, so it is not changed behind the till's back. */
    public static function tillOfIncome(int $incomeId): ?int
    {
        return DB::table('shop_till_money')->where('income_id', $incomeId)->value('till_id');
    }

    // ── The items ─────────────────────────────────────────────────────────

    /**
     * Save an item with its sizes: [['id' =>, 'size' =>, 'price' =>, 'quantity' =>, 'sell' =>], ...].
     * An item without sizes is one row with an empty size.
     */
    public function saveProduct(?\App\Models\Shop\Product $product, string $name, bool $status, array $rows, $least, $placeId, User $by): \App\Models\Shop\Product
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name));
        $rows = array_values(array_filter($rows, fn ($r) => !empty($r['id']) || trim(($r['size'] ?? '') . ($r['price'] ?? '') . ($r['quantity'] ?? '')) !== ''));
        $sizes = array_map(fn ($r) => mb_strtoupper(trim(preg_replace('/\s+/u', ' ', (string) ($r['size'] ?? '')))), $rows);
        if (!$rows) {
            throw new DeskRefusal(__('Write the price.'));
        }
        if (count($rows) > 1 && in_array('', $sizes, true)) {
            throw new DeskRefusal(__('Write the size on every line, or keep only one line if it has no sizes.'));
        }
        if (count(array_unique($sizes)) < count($sizes)) {
            throw new DeskRefusal(__('The same size is written twice.'));
        }

        return DB::transaction(function () use ($product, $name, $status, $rows, $sizes, $least, $placeId, $by) {
            $product ??= new \App\Models\Shop\Product(['created_by' => $by->id]);
            $product->fill(['name' => $name, 'status' => $status])->save();
            foreach ($rows as $i => $r) {
                $full = $name . ($sizes[$i] !== '' ? ', ' . $sizes[$i] : '');
                $price = self::money($r['price'] ?? null);
                if ($price === null || $price > 10000000) {
                    throw new DeskRefusal(__('Write the price of :item in FCFA, as a whole number.', ['item' => $full]));
                }
                $supply = !empty($r['id']) ? Supply::where('shop_product_id', $product->id)->findOrFail((int) $r['id']) : null;
                $same = Supply::where('name', $full)->when($supply, fn ($q) => $q->where('id', '<>', $supply->id))->first();
                if ($same && ($supply || $same->shop_product_id)) {
                    throw new DeskRefusal(__(':item is already in the list.', ['item' => $full]));
                }
                // The store already keeps it: it is sold from the same stock.
                $supply ??= $same ?? new Supply(['unit' => __('piece'), 'kind' => __('School shop'), 'status' => true, 'created_by' => $by->id]);
                $had = $supply->exists && $supply->movements()->exists();
                $supply->fill([
                    'name' => $full, 'shop_product_id' => $product->id, 'size' => $sizes[$i] ?: null, 'size_order' => $i, 'sale_price' => $price,
                    'for_sale' => $supply->exists && !empty($r['id']) ? !empty($r['sell']) : true,
                ]);
                if (trim((string) $least) !== '') {
                    $supply->least = (float) $least;
                }
                $supply->save();
                $q = trim((string) ($r['quantity'] ?? ''));
                if ($q !== '' && $q !== '0') {
                    if ($had) {
                        throw new DeskRefusal(__(':item is already in the store. New ones are added with "Receive a delivery".', ['item' => $full]));
                    }
                    if (!ctype_digit($q) || (int) $q > 100000) {
                        throw new DeskRefusal(__('How many :item are there? Write a whole number.', ['item' => $full]));
                    }
                    $this->store->opening($supply, $this->store->place($placeId), (float) $q, $this->store->lot($supply, null));
                }
            }

            return $product;
        });
    }
}
