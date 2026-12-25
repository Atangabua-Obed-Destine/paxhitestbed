<?php

namespace App\Console\Commands;

use App\Services\EdutrustPay\LastRuns;
use App\Services\EdutrustPay\MonthFiler;
use App\Services\EdutrustPay\MonthlyDocument;
use App\Services\EdutrustPay\OutboxService;
use App\Services\EdutrustPay\ReportingMonths;
use App\Services\EdutrustPay\SettingsResolver;
use App\Services\EdutrustPay\UpdateCheck;
use Illuminate\Console\Command;

/**
 * What the report, the daybook and the budget sheet jobs do alike: build each
 * month, compare it with what the console already has, and queue it if it
 * changed. Each is a job of its own, so one failing cannot hold back the others.
 *
 * Without a month they look at every month already sent and at this school year
 * and the last (ReportingMonths). How it went is kept for the settings page and
 * the check-in (LastRuns).
 */
abstract class EdutrustPayMonths extends Command
{
    /** The outbox kind: 'report', 'daybook' or 'budget_sheet'. */
    abstract protected function kind(): string;

    /** @return list<string> */
    abstract protected function headings(): array;

    /**
     * The document in the columns of headings(), after the month.
     *
     * @param  array<string, mixed>  $document
     * @return list<string|int>
     */
    abstract protected function figures(array $document): array;

    /** Builds one month, when the command has a way of its own. */
    protected function builder(MonthlyDocument $source, string $period): ?\Closure
    {
        return null;
    }

    protected function nothing(): string
    {
        return MonthFiler::NOTHING;
    }

    /**
     * What to know about the figures, in plain words. Printed here, and kept
     * for the settings page.
     *
     * @param  list<string>  $months  the months that could be built
     * @return list<string>
     */
    protected function remarks(MonthlyDocument $source, array $months): array
    {
        return [];
    }

    protected function afterwards(): void
    {
    }

    public function handle(MonthFiler $filer): int
    {
        $asked = (array) $this->argument('period');
        $dry = (bool) $this->option('dry-run');
        $months = [];
        $problems = [];
        $remarks = [];
        $sent = 0;

        try {
            if (! $dry && ! app(SettingsResolver::class)->isReporting()) {
                $this->error('EdutrustPay reporting is switched off, or no credentials are configured. See Settings, EdutrustPay Reporting.');

                return self::FAILURE;
            }

            if ($wrong = preg_grep('/^\d{4}-(0[1-9]|1[0-2])$/', $asked, PREG_GREP_INVERT)) {
                $this->error('A month is written YYYY-MM, for example 2026-11. Not understood: '.implode(', ', $wrong));

                return self::FAILURE;
            }

            foreach (app(UpdateCheck::class)->forgotten() as $line) {
                $this->warn('The last update of this system was not finished. '.$line);
            }

            /** @var MonthlyDocument $source */
            $source = app(OutboxService::SOURCES[$this->kind()]);
            $months = $asked ?: ReportingMonths::toCheck($this->kind(), (int) ($this->option('months') ?: 1), (bool) $this->option('to-date'));
            $rows = [];
            $unchanged = [];

            foreach ($months as $period) {
                try {
                    $result = $filer->file($source, $period, [
                        'dry' => $dry,
                        'send' => (bool) $this->option('send'),
                        'allow_empty' => (bool) $this->option('allow-empty'),
                        'sequence' => $this->hasOption('sequence') && $this->option('sequence') ? (int) $this->option('sequence') : null,
                    ], $this->builder($source, $period));
                } catch (\Throwable $e) {
                    $this->error("  $period could not be built: ".$e->getMessage());
                    $problems[] = ['month' => $period, 'detail' => $e->getMessage()];

                    continue;
                }

                if (in_array($result['outcome'], [MonthFiler::KEPT, MonthFiler::INVALID], true)) {
                    $this->error("  $period {$result['outcome']}: {$result['detail']}");
                    $problems[] = ['month' => $period, 'detail' => $result['detail']];
                } elseif ($result['outcome'] === MonthFiler::UNCHANGED && count($months) > 3) {
                    $unchanged[] = $period;
                } elseif ($result['outcome'] === MonthFiler::NOTHING) {
                    $rows[] = [$period, ...array_fill(0, count($this->headings()), '—'), $this->nothing()];
                } else {
                    $sent += $result['outcome'] === MonthFiler::UNCHANGED ? 0 : 1;
                    $rows[] = [$period, ...$this->figures($result['document']), $result['outcome']];
                }
            }

            if ($rows !== []) {
                $this->table(['Month', ...$this->headings(), 'Outbox'], $rows);
            }

            // Most nights most months are the same: one line for them, not one each.
            if ($unchanged !== []) {
                $this->line(count($unchanged).' month(s) unchanged since they were sent, from '.$unchanged[0].' to '.end($unchanged).'.');
            }

            if ($dry) {
                $this->comment('Nothing was queued.');
            } elseif ($sent > 0 && ! $this->option('send')) {
                $this->comment('Queued. Delivery happens on the next `edutrustpay:flush`, or run it now.');
            }

            $remarks = $this->remarks($source, array_values(array_diff($months, array_column($problems, 'month'))));
            array_map(fn (string $remark) => $this->warn($remark), $remarks);
            $this->afterwards();
        } catch (\Throwable $e) {
            // Not one month: the database does not answer, a table is missing.
            $this->error('Could not run: '.$e->getMessage());
            $problems[] = ['month' => null, 'detail' => $e->getMessage()];
        }

        if (! $dry) {
            LastRuns::record($this->kind(), $months, $sent, $problems, $asked === [] ? array_filter([
                '--months' => $this->option('months'), '--to-date' => (bool) $this->option('to-date')]) : null, $remarks);
        }

        return $problems === [] ? self::SUCCESS : self::FAILURE;
    }
}
