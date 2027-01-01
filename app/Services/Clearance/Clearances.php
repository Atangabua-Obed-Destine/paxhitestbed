<?php

namespace App\Services\Clearance;

use App\Models\Clearance;
use App\Models\Equipment\Item;
use App\Models\Equipment\Loan;
use App\Models\Equipment\Place;
use App\Models\HostelMember;
use App\Models\IssueReturn;
use App\Models\LibraryMember;
use App\Models\Shop\Sheet;
use App\Models\Shop\Till;
use App\Models\StaffLoan;
use App\Models\Student;
use App\Services\Equipment\DeskRefusal;
use App\Services\Mailbox\Members;
use App\Services\WhatsApp\MessageWriter;
use App\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What a person who leaves still has of the school, and letting them go.
 *
 * Every line is read from where it is managed, and disappears by itself once
 * it is settled there. Nothing is settled from here.
 */
class Clearances
{
    /** Any one of these shows how much is owed; without them only that something is. */
    public const FEE_RIGHTS = ['fees-student-due', 'fees-student-report', 'fees-student-quick-received', 'fees-student-action'];

    public function __construct(protected Members $members)
    {
    }

    /**
     * @return Collection<int, array{key: string, what: string, detail: string, amount: ?float, rights: ?array, plain: string, where: string, url: ?string, url_rights: array}>
     *         rights: who may read the detail and the amount; the others read "plain"
     */
    public function open(array $m): Collection
    {
        $rows = collect();
        $add = function (string $key, string $what, string $detail, string $where, ?string $url, array $urlRights, ?float $amount = null, ?array $rights = null, string $plain = '') use ($rows) {
            $rows->push(['key' => $key, 'what' => $what, 'detail' => $detail, 'amount' => $amount, 'rights' => $rights, 'plain' => $plain ?: $detail, 'where' => $where, 'url' => $url, 'url_rights' => $urlRights]);
        };
        $student = $m[0] === Members::STUDENT;

        foreach (Loan::with('item', 'desk')->of($m)->open()->orderBy('due_at')->get() as $l) {
            $add('loan', __('Borrowed item'), $l->item->code . ', ' . $l->item->name . ' (' . __('due :date', ['date' => $l->due_at->format('d/m/Y')]) . ')',
                optional($l->desk)->name ?: __('Lending desk'), route('admin.equipment.desk'), ['equipment-desk']);
        }
        $board = route('admin.equipment.board');
        foreach (Loan::with('item')->of($m)->where('follow_up', true)->whereNull('follow_up_cleared_at')->get() as $l) {
            $missing = $l->missingAccessories();
            $add('follow', __('Came back damaged or incomplete'), $l->item->code . ', ' . $l->item->name . ($missing ? ' (' . __('missing: :list', ['list' => implode(', ', $missing)]) . ')' : ''), __('Lending desk'), $board, ['equipment-desk']);
        }
        foreach (Loan::with('item')->of($m)->where('status', Loan::LOST)->whereNull('charge_amount')->whereNull('follow_up_note')->get() as $l) {
            $add('lost', __('Lost item, nobody has decided yet'), $l->item->code . ', ' . $l->item->name, __('Lending desk'), $board, ['equipment-desk']);
        }
        foreach (Loan::with('item')->of($m)->unpaid()->get() as $l) {
            $add('charge', __('Lost or damaged item to pay for'), $l->item->code . ', ' . $l->item->name, __('School shop'), route('admin.equipment.shop.sell'), ['shop-sell'], (float) $l->charge_amount);
        }

        $member = LibraryMember::where('memberable_type', $student ? Student::class : User::class)->where('memberable_id', $m[1])->pluck('id');
        foreach (IssueReturn::with('book:id,title')->whereIn('member_id', $member)->where('status', 1)->get() as $b) {
            $add('book', __('Library book'), (optional($b->book)->title ?? __('a book')) . ' (' . __('due :date', ['date' => Carbon::parse($b->due_date)->format('d/m/Y')]) . ')', __('Library'), route('admin.library.scan-desk'), ['book-issue-action']);
        }

        foreach (Sheet::with('event')->of($m)->open()->get() as $s) {
            $add('sheet', __('Items taken to sell'), $s->number() . ', ' . optional($s->event)->name, __('School shop'), route('admin.equipment.shop.given.show', $s->id), ['shop-sell', 'shop-manage'], (float) $s->owed);
        }

        $room = HostelMember::where('hostelable_type', $student ? Student::class : User::class)->where('hostelable_id', $m[1])->where('status', '1')->with('room.hostel')->first();
        if ($room) {
            $add('hostel', __('Hostel room'), trim(optional(optional($room->room)->hostel)->name . ' ' . optional($room->room)->name) ?: __('A bed in the hostel'), __('Hostel office'),
                route($student ? 'admin.hostel-student.index' : 'admin.hostel-staff.index'), ['hostel-member-view', 'hostel-member-create']);
        }

        if ($student) {
            $this->fees($m, $add);
        } else {
            $this->staff($m, $add);
        }

        return $rows;
    }

    protected function fees(array $m, callable $add): void
    {
        $student = Student::find($m[1]);
        $owed = $student ? app(MessageWriter::class)->owed($student) : collect();
        if ($owed->isNotEmpty()) {
            $add('fees', __('School fees'), $owed->take(4)->pluck('name')->implode(', ') . ($owed->count() > 4 ? '…' : ''), __('Bursary'),
                route('admin.fees-student.quick.received'), ['fees-student-quick-received'], (float) $owed->sum('amount'), self::FEE_RIGHTS, __('Something is left to pay'));
        }
    }

    protected function staff(array $m, callable $add): void
    {
        foreach (Place::where('keeper_id', $m[1])->where('status', true)->orderBy('name')->get() as $p) {
            $add('room', __('Looks after a room'), $p->name, __('Give the room to somebody else'), route('admin.equipment.places.edit', $p->id), ['equipment-manage']);
        }
        $n = Item::held()->where('keeper_id', $m[1])->count();
        if ($n) {
            $codes = Item::held()->where('keeper_id', $m[1])->orderBy('code')->limit(5)->pluck('code')->implode(', ');
            $add('keeps', trans_choice('Answers for :count item|Answers for :count items', $n, ['count' => $n]), $codes . ($n > 5 ? '…' : ''), __('Give them to somebody else'),
                route('admin.equipment.items.index', ['keeper' => $m[1]]), ['equipment-manage']);
        }
        foreach (Till::where('seller_id', $m[1])->where('state', '<>', Till::RECEIVED)->orderBy('id')->get() as $t) {
            $add('till', $t->state === Till::OPEN ? __('Shop till still open') : __('Shop money not received yet'), __('Opened on :date', ['date' => $t->opened_at->format('d/m/Y')]), __('Accountant'),
                route('admin.equipment.shop.tills.show', $t->id), ['shop-cash', 'shop-manage']);
        }
        $left = StaffLoan::where('user_id', $m[1])->where('status', 'active')->get()->sum(fn (StaffLoan $l) => $l->balance());
        if ($left > 0.004) {
            $add('advance', __('Loan or salary advance'), __('Not fully paid back'), __('Accountant'), route('admin.staff-loan.index'), ['staff-loan-view'], (float) $left, ['staff-loan-view'], __('Not fully paid back'));
        }
    }

    /** The lines as this member of staff may read them. */
    public function readableBy(User $user, Collection|array $rows): Collection
    {
        return collect($rows)->map(function (array $r) use ($user) {
            $may = empty($r['rights']) || $user->canAny($r['rights']);
            $r['shown'] = $may ? $r['detail'] : ($r['plain'] ?? '');
            $r['shown_amount'] = $may ? ($r['amount'] ?? null) : null;
            $r['link'] = !empty($r['url']) && $user->canAny($r['url_rights']) ? $r['url'] : null;

            return $r;
        });
    }

    /** The last clearance that stands. */
    public function last(array $m): ?Clearance
    {
        return Clearance::with('giver')->of($m)->standing()->latest('id')->first();
    }

    /** One from the last weeks is still good: a second paper would only confuse. */
    public static function fresh(?Clearance $c): bool
    {
        return $c !== null && $c->created_at->gt(now()->subDays(30));
    }

    public function give(array $m, string $reason, ?string $note, ?string $because, User $by): Clearance
    {
        return DB::transaction(function () use ($m, $reason, $note, $because, $by) {
            // The person's own row is the lock: two desks cannot clear them at once.
            $person = DB::table($m[0] === Members::STUDENT ? 'students' : 'users')->where('id', $m[1])->lockForUpdate()->first();
            if (!$person) {
                throw new DeskRefusal(__('This person is no longer in the system.'));
            }
            if ($m[0] === Members::STAFF && (int) $m[1] === (int) $by->id) {
                throw new DeskRefusal(__('Somebody else has to give you your clearance.'));
            }
            $last = Clearance::of($m)->standing()->latest('id')->lockForUpdate()->first();
            if (self::fresh($last)) {
                throw new DeskRefusal(__('Already cleared on :date, number :no.', ['date' => $last->created_at->format('d/m/Y'), 'no' => $last->number()]));
            }
            $open = $this->open($m);
            $because = trim((string) $because);
            if ($open->isNotEmpty()) {
                if (!$by->can('clearance-manage')) {
                    throw new DeskRefusal(trans_choice('There is still :count thing to settle. Look at the list again.|There are still :count things to settle. Look at the list again.', $open->count(), ['count' => $open->count()]));
                }
                if (mb_strlen($because) < 5) {
                    throw new DeskRefusal(__('Some things are still open. Say why this person may go all the same.'));
                }
            }

            return Clearance::create([
                'person_type' => $m[0], 'person_id' => $m[1], 'reason' => $reason, 'note' => trim((string) $note) ?: null,
                'left_open' => $open->isEmpty() ? null : $open->map(fn ($r) => collect($r)->only(['key', 'what', 'detail', 'amount', 'rights', 'plain', 'where'])->all())->values()->all(),
                'allowed_because' => $open->isEmpty() ? null : mb_substr($because, 0, 250),
                'given_by' => $by->id,
            ]);
        });
    }

    public function undo(Clearance $clearance, string $why, User $by): void
    {
        DB::transaction(function () use ($clearance, $why, $by) {
            $c = Clearance::whereKey($clearance->id)->lockForUpdate()->firstOrFail();
            if ($c->undone_at) {
                throw new DeskRefusal(__('This clearance was already cancelled.'));
            }
            $c->update(['undone_at' => now(), 'undone_by' => $by->id, 'undo_reason' => $why]);
        });
    }

    /**
     * People who are gone (or were cleared) and still have something of the
     * school. School fees are not looked at here: the bursary has its own lists.
     *
     * @return array<int, array{member: array, things: string[], cleared: bool}>
     */
    public function goneWithThings(): array
    {
        $found = ['student' => [], 'staff' => []];
        $put = function (string $type, $ids, string $what) use (&$found) {
            foreach ($ids as $id => $n) {
                $found[$type][$id][] = $what . ($n > 1 ? ' × ' . $n : '');
            }
        };
        foreach (['student' => Student::class, 'staff' => User::class] as $type => $class) {
            $loans = fn () => Loan::where('borrower_type', $type)->groupBy('borrower_id')->selectRaw('borrower_id, count(*) n');
            $put($type, $loans()->open()->pluck('n', 'borrower_id'), __('Borrowed item'));
            $put($type, $loans()->unpaid()->pluck('n', 'borrower_id'), __('Lost or damaged item to pay for'));
            $put($type, Sheet::open()->where('holder_type', $type)->groupBy('holder_id')->selectRaw('holder_id, count(*) n')->pluck('n', 'holder_id'), __('Items taken to sell'));
            $put($type, DB::table('issue_returns')->join('library_members', 'library_members.id', '=', 'issue_returns.member_id')->where('library_members.memberable_type', $class)
                ->where('issue_returns.status', 1)->groupBy('library_members.memberable_id')->selectRaw('library_members.memberable_id pid, count(*) n')->pluck('n', 'pid'), __('Library book'));
        }
        $put('staff', Place::where('status', true)->whereNotNull('keeper_id')->groupBy('keeper_id')->selectRaw('keeper_id, count(*) n')->pluck('n', 'keeper_id'), __('Room to look after'));
        $put('staff', Item::held()->whereNotNull('keeper_id')->groupBy('keeper_id')->selectRaw('keeper_id, count(*) n')->pluck('n', 'keeper_id'), __('Item to answer for'));
        $put('staff', Till::where('state', '<>', Till::RECEIVED)->groupBy('seller_id')->selectRaw('seller_id, count(*) n')->pluck('n', 'seller_id'), __('Shop till'));

        $out = [];
        foreach ($found as $type => $people) {
            $gone = ($type === 'student' ? Student::query() : User::query())->whereIn('id', array_keys($people))->where('status', '<>', '1')->pluck('id')->flip();
            $cleared = Clearance::standing()->where('person_type', $type)->whereIn('person_id', array_keys($people))->pluck('person_id')->flip();
            foreach ($people as $id => $things) {
                if ($gone->has($id) || $cleared->has($id)) {
                    $out[] = ['member' => [$type, (int) $id], 'things' => $things, 'cleared' => $cleared->has($id)];
                }
            }
        }

        return $out;
    }
}
