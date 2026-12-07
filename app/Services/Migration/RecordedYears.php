<?php

namespace App\Services\Migration;

use App\Models\Program;
use App\Models\Session;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Academic years from before the system, set up by the school itself.
 *
 * A recorded year holds the enrolments and results copied in from the
 * school's records. It is never the current year - the ordinary "new session"
 * screen makes every new year current, which is why recorded years are made
 * here - and it opens no applications, course registration or progression.
 * Fees are never raised on it: the migration raises fees only on the current
 * year's enrolment.
 *
 * A school sets up as many as it needs, as far back as it wants.
 */
class RecordedYears
{
    public function create(string $title, string $start, string $end): Session
    {
        $title = trim(preg_replace('/\s+/', ' ', $title));
        if ($title === '') {
            throw new RuntimeException(__('Give the year a name, such as 2023/2024.'));
        }
        if (Session::where('title', $title)->exists()) {
            throw new RuntimeException(__('There is already an academic year called :title.', ['title' => $title]));
        }

        $startsOn = Carbon::parse($start)->startOfDay();
        $endsOn = Carbon::parse($end)->startOfDay();
        if ($endsOn->lte($startsOn)) {
            throw new RuntimeException(__('The year must end after it starts.'));
        }

        // A recorded year is in the past: it must end before the current year begins.
        $current = Session::where('current', 1)->where('status', 1)->first();
        if ($current && $current->start_date && $endsOn->gte(Carbon::parse($current->start_date))) {
            throw new RuntimeException(__(':title must end before the current year (:current) begins on :date.', [
                'title' => $title,
                'current' => $current->title,
                'date' => Carbon::parse($current->start_date)->format('j M Y'),
            ]));
        }

        $overlap = Session::where('is_recorded', true)
            ->whereDate('start_date', '<', $endsOn)
            ->whereDate('end_date', '>', $startsOn)
            ->first();
        if ($overlap) {
            throw new RuntimeException(__('It overlaps the recorded year :title.', ['title' => $overlap->title]));
        }

        return DB::transaction(function () use ($title, $startsOn, $endsOn) {
            $session = new Session();
            $session->title = $title;
            $session->start_date = $startsOn->toDateString();
            $session->end_date = $endsOn->toDateString();
            $session->current = 0;
            $session->status = 1;
            $session->applications_open = false;
            $session->progression_open = false;
            $session->is_recorded = true;
            $session->save();

            // Every programme, so the year can be chosen wherever a programme's
            // years are listed (transcripts, results filters).
            $session->programs()->sync(Program::pluck('id')->all());

            return $session;
        });
    }

    /** The recorded years, oldest first, with how many enrolments each holds. */
    public function all()
    {
        return Session::where('is_recorded', true)
            ->withCount(['studentEnrolls as enrolments_count'])
            ->orderBy('start_date')
            ->get();
    }
}
