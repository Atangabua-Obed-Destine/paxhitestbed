<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\ClassSession;
use Carbon\Carbon;

class EndExpiredClassSessions extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'class-sessions:end-expired {--date= : The date to process (defaults to today)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'End all class sessions that are still in progress but have passed their scheduled end time. Students who scanned in stay present unless automatic clock-out is switched off; the others are marked absent.';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle()
    {
        $date = $this->option('date') ? Carbon::parse($this->option('date')) : now();
        $dateString = $date->format('Y-m-d');
        
        $this->info("Processing expired class sessions for {$dateString}...");
        
        // Find all sessions that are still in progress for the given date
        // Up to and including the given date, not just that date.
        //
        // An exact match meant a session left open overnight fell out of scope
        // at midnight and was never closed by anything again - it simply stayed
        // in_progress for ever, so its students were never finalised and its
        // lecturer was never credited.
        $expiredSessions = ClassSession::where('status', ClassSession::STATUS_IN_PROGRESS)
            ->where('date', '<=', $dateString)
            ->orderBy('date')
            ->get();
        
        if ($expiredSessions->isEmpty()) {
            $this->info('No expired sessions found.');
            return Command::SUCCESS;
        }
        
        $this->info("Found {$expiredSessions->count()} expired session(s).");
        
        $processed = 0;
        foreach ($expiredSessions as $session) {
            // Ended a moment ago with the other programmes of its joint class.
            if ($session->refresh()->status !== ClassSession::STATUS_IN_PROGRESS) {
                continue;
            }

            // Calculate the scheduled end time
            $scheduledEndTime = $session->scheduled_end_time;
            if ($scheduledEndTime instanceof Carbon) {
                $endDateTime = $scheduledEndTime;
            } else {
                $endDateTime = Carbon::parse($dateString . ' ' . $scheduledEndTime);
            }
            
            // Only end if we're past the scheduled end time
            if (now()->gt($endDateTime)) {
                $subjectName = $session->subject->code ?? 'Unknown';
                $this->line("  - Ending session ID {$session->id}: {$subjectName} ({$session->scheduled_start_time} - {$session->scheduled_end_time})");
                
                // End the session at the scheduled end time
                $session->end($endDateTime);
                $processed++;
            }
        }
        
        $this->info("Processed {$processed} session(s).");
        $this->info('Students who scanned in stay present; the others are absent.');
        
        return Command::SUCCESS;
    }
}
