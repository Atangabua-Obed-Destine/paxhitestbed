<?php

namespace App\Services\Accounting;

use App\Models\Expense;
use App\Models\FiscalYear;
use App\Models\Income;
use Carbon\Carbon;
use Illuminate\Support\Str;

/**
 * What to point out before an income or an expense is recorded: a date in a
 * year the books do not cover or are no longer keeping, and money that looks
 * as if it was recorded already.
 *
 * Both happened. One expense was typed for 2005 instead of 2025, and four
 * were entered a second time weeks later under slightly different titles;
 * nothing on the form said so, and 4,267,000 sat in the books twice.
 *
 * It only points out. Two payments of the same amount are often two payments.
 */
class EntryCheck
{
    public const KINDS = ['income' => Income::class, 'expense' => Expense::class];

    /** How many look-alikes to show, the nearest in date first. */
    private const SHOWN = 4;

    /** @return array{date: ?string, similar: array<int, array{date: string, title: string, amount: string}>} */
    public function look(string $kind, ?string $date, float $amount, string $title, ?int $category, ?int $ignore = null): array
    {
        $model = self::KINDS[$kind];
        $stored = $ignore ? $model::find($ignore) : null;

        // On a correction, only what is being changed is worth a word.
        $sameDate = $stored && $date && Carbon::parse($stored->date)->toDateString() === Carbon::parse($date)->toDateString();
        $sameAmount = $stored && abs((float) $stored->amount - $amount) < 0.005;

        return [
            'date' => $date && !$sameDate ? $this->date($date) : null,
            'similar' => $amount > 0 && !$sameAmount ? $this->similar($model, $date, $amount, $title, $category, $ignore) : [],
        ];
    }

    protected function date(string $date): ?string
    {
        $day = Carbon::parse($date)->format('d/m/Y');
        $year = FiscalYear::forDate($date);
        $current = FiscalYear::getActiveFiscalYear();

        if (!$year) {
            $first = FiscalYear::min('start_date');

            return $first && Carbon::parse($date)->lt(Carbon::parse($first))
                ? __('The date is :date, but the books start on :first. Is the year right?', ['date' => $day, 'first' => Carbon::parse($first)->format('d/m/Y')])
                : __('The date is :date. No financial year in the books covers it. Is the year right?', ['date' => $day]);
        }

        if ($current && $year->id !== $current->id) {
            return __('The date is :date. That is in the financial year :year, not the current one (:current). Is the year right?', ['date' => $day, 'year' => $year->name, 'current' => $current->name]);
        }

        return null;
    }

    protected function similar(string $model, ?string $date, float $amount, string $title, ?int $category, ?int $ignore): array
    {
        $near = $date ? Carbon::parse($date) : now();
        $words = $this->words($title);

        return $model::whereBetween('amount', [$amount - 0.005, $amount + 0.005])
            ->when($ignore, fn ($q) => $q->where('id', '!=', $ignore))
            ->get(['id', 'date', 'title', 'amount', 'category_id'])
            ->filter(fn ($r) => ($category && (int) $r->category_id === $category)
                || Carbon::parse($r->date)->isSameDay($near)
                || array_intersect($words, $this->words((string) $r->title)))
            ->sortBy(fn ($r) => abs(Carbon::parse($r->date)->diffInDays($near)))
            ->take(self::SHOWN)
            ->map(fn ($r) => [
                'date' => Carbon::parse($r->date)->format('d/m/Y'),
                'title' => (string) $r->title,
                'amount' => format_amount($r->amount),
            ])
            ->values()
            ->all();
    }

    /**
     * The words that say what the money was for, cut to five letters so
     * "Transport" and "Transportation" are the same word.
     */
    protected function words(string $title): array
    {
        $common = ['payme', 'purch', 'fees', 'insta', 'insto', 'from', 'with', 'month', 'the', 'and', 'for'];

        return collect(preg_split('/[^a-z0-9]+/', Str::lower(Str::ascii($title))))
            ->filter(fn ($w) => strlen($w) >= 4 && !ctype_digit($w))
            ->map(fn ($w) => substr($w, 0, 5))
            ->diff($common)->unique()->values()->all();
    }
}
