<?php

namespace App\Services\Activity;

use App\Models\Applicant;
use App\Models\Application;

/**
 * What an applicant has to do next, for the activity bubble in the application
 * portal: finish a draft, pay, send a receipt or documents again, or simply
 * where each application stands. The same facts as the portal's dashboard.
 */
class ApplicantActivity
{
    public function items(Applicant $applicant): array
    {
        $items = [];
        $apps = $applicant->applications()
            ->with(['program:id,title', 'admissionFee.paymentReceipts', 'documents'])
            ->orderByDesc('id')->limit(5)->get();

        foreach ($apps as $app) {
            try {
                $items = array_merge($items, $this->forApplication($app));
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Activity: applicant source failed', ['application' => $app->id, 'error' => $e->getMessage()]);
            }
        }

        return $items;
    }

    public function links(Applicant $applicant): array
    {
        return [
            [route('application.dashboard'), 'fa-folder-open', __('My applications')],
        ];
    }

    protected function forApplication(Application $app): array
    {
        $programme = optional($app->program)->title ?: __('your application');
        $fee = $app->admissionFee;
        $balance = $fee ? max(0, ($fee->fee_amount + $fee->fine_amount - $fee->discount_amount) - $fee->paid_amount) : 0;
        $receipt = $fee ? $fee->paymentReceipts->sortByDesc('id')->first() : null;
        $key = 'app' . $app->id;

        if ($receipt && $receipt->verification_status === 'rejected' && $balance > 0) {
            return [Activity::item($key . '_receipt', 'now', 'fa-receipt', '#d92d20', __('Your payment receipt was not accepted'),
                $programme . ($receipt->verification_note ? ' · ' . $receipt->verification_note : ''),
                __('Send again'), route('application.edit', $app), null, __('Receipt refused'))];
        }

        $documents = $app->documents->filter(fn ($d) => $d->needsAttention());
        if ($documents->count()) {
            return [Activity::item($key . '_docs', 'now', 'fa-file-upload', '#d92d20',
                trans_choice('{1} 1 document to send again|[2,*] :count documents to send again', $documents->count(), ['count' => $documents->count()]),
                $programme, __('Send'), route('application.timeline', $app), $documents->count(), __('Documents needed'))];
        }

        if ($app->stage === 'draft') {
            $paid = $fee && $balance <= 0;

            return [Activity::item($key . '_draft', $paid ? 'now' : 'unfinished', 'fa-edit', $paid ? '#d92d20' : '#b54708',
                $paid ? __('Correct and resubmit your application') : __('Finish your application'),
                $programme . ($paid ? ' · ' . __('sent back to you for a correction') : ' · ' . __(':p% done', ['p' => (int) $app->draft_progress])),
                __('Continue'), route('application.edit', $app))];
        }

        if ($receipt && $receipt->verification_status === 'pending') {
            return [Activity::item($key . '_wait_receipt', 'progress', 'fa-hourglass-half', '#0e7490', __('Your payment is being checked'),
                $programme, __('See'), route('application.timeline', $app))];
        }

        $stage = $app->progress_label;
        if ($app->stage === 'decision_approved') {
            return [Activity::item($key . '_admitted', 'progress', 'fa-check-circle', '#15803d', __('You have been admitted'),
                $programme, __('What next'), route('application.timeline', $app))];
        }
        if ($app->stage === 'decision_rejected') {
            return [];
        }

        return [Activity::item($key . '_stage', 'progress', 'fa-hourglass-half', '#0e7490', $stage, $programme,
            __('Follow'), route('application.timeline', $app))];
    }
}
