<?php

namespace App\Services\Activity\Tasks;

use App\Models\Setting;

/**
 * The quick tasks a person gets in their activity bubble, with what the page
 * needs to run them (public/dashboard/js/activity-tasks.js): addresses and words.
 *
 * Each is offered only to who may do it, by the permission of the screen it
 * saves through. Every one ends on a check screen that is ticked before
 * anything is saved ([[preview-before-posting]]).
 */
class Tasks
{
    /** @return array<string, array> key => {title, sub, icon, color, url: {...}} */
    public static function for(string $portal, $person): array
    {
        $tasks = [];

        try {
            if ($portal === 'staff') {
                if (ReceivePayment::available($person)) {
                    $tasks['payment'] = [
                        'title' => __('Receive a student payment'), 'sub' => __('Who, how much, check, save'),
                        'icon' => 'fa-hand-holding-usd', 'color' => '#0e7490',
                        'url' => [
                            'students' => route('admin.activity.task.payment.students'),
                            'student' => route('admin.activity.task.payment.student', ['student' => '__ID__']),
                            'spread' => route('admin.activity.task.payment.spread'),
                            'save' => route('admin.activity.task.payment.save'),
                        ],
                    ];
                }
                if (CheckReceipts::available($person)) {
                    $tasks['receipts'] = [
                        'title' => __('Check payment receipts'), 'sub' => __('One by one, the receipt beside the figures'),
                        'icon' => 'fa-receipt', 'color' => '#15803d',
                        'url' => [
                            'list' => route('admin.activity.task.receipts'),
                            'one' => route('admin.activity.task.receipt', ['type' => '__TYPE__', 'id' => '__ID__']),
                            'approve' => route('admin.activity.task.receipt.approve', ['type' => '__TYPE__', 'id' => '__ID__']),
                            'reject' => route('admin.activity.task.receipt.reject', ['type' => '__TYPE__', 'id' => '__ID__']),
                        ],
                    ];
                }
            } elseif ($portal === 'student' && SendReceipt::available($person)) {
                $tasks['receipt'] = [
                    'title' => __('Send a payment receipt'), 'sub' => __('Paid at the bank or by Mobile Money'),
                    'icon' => 'fa-camera', 'color' => '#0e7490',
                    'url' => [
                        'setup' => route('student.manual-payment.assist'),
                        'send' => route('student.manual-payment.assist.send'),
                        'fees' => route('student.fees.index'),
                    ],
                ];
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Activity tasks failed', ['portal' => $portal, 'error' => $e->getMessage()]);

            return [];
        }

        return $tasks;
    }

    public static function currency(): string
    {
        try {
            return optional(Setting::where('status', '1')->first())->currency_symbol ?: 'XAF';
        } catch (\Throwable $e) {
            return 'XAF';
        }
    }

    /** The words of every task, in one place. */
    public static function words(): array
    {
        return [
            'tasks' => __('Do it here'),
            'back_activity' => __('Back to your activity'), 'back' => __('Back'), 'next' => __('Next'),
            'step' => __('Step :n of :t'), 'loading' => __('Loading…'), 'network' => __('Could not reach the server. Check your connection and try again.'),
            'tick' => __('Tick to confirm'), 'saving' => __('Saving…'), 'again' => __('Start again'), 'close' => __('Close'),
            'optional' => __('optional'), 'today' => __('today'), 'search' => __('Search'),

            // Receive a student payment
            'p_who' => __('Who is paying?'), 'p_search' => __('Name, matricule or phone'),
            'p_most' => __('Owing the most'), 'p_found' => __('Found'), 'p_none' => __('No student found.'),
            'p_owes' => __('owes :amount'), 'p_since' => __('since :date'), 'p_nothing' => __('owes nothing'),
            'p_pay' => __('The payment'), 'p_for' => __('Which fee is it for?'), 'p_amount' => __('Amount received'),
            'p_all' => __('All of it'), 'p_full_only' => __('Resit fee: paid in full only'),
            'p_overdue' => __('overdue'), 'p_due' => __('due :date'), 'p_owed_total' => __('Owes :amount in all'),
            'p_nothing_owed' => __('This student owes nothing that can be paid here.'), 'p_quick' => __('Record money with no fee (Quick Received)'),
            'p_method' => __('How did they pay?'), 'p_account' => __('Into which account?'), 'p_account_none' => __('No account'),
            'p_date' => __('Date received'), 'p_note' => __('Note'), 'p_ref' => __('Reference (Mobile Money, transfer, cheque)'),
            'p_spread' => __('Where the money goes'), 'p_after' => __('left after'), 'p_settled' => __('settled'),
            'p_leftover' => __(':amount is more than everything this student owes.'),
            'p_leftover_tick' => __('I have checked this with the student. Hold the rest as credit.'),
            'p_check' => __('Check and save'), 'p_check_tick' => __('I have received :amount from :name and the figures above are right.'),
            'p_save' => __('Save the payment'), 'p_done' => __('Payment saved'), 'p_receipt' => __('Print the receipt'), 'p_whatsapp' => __('Send the receipt on WhatsApp'),
            'p_owes_now' => __('Still owes :amount'), 'p_owes_none' => __('Owes nothing more'), 'p_another' => __('Receive another payment'),
            'p_credit' => __(':amount held as credit'), 'p_need_amount' => __('Type the amount received.'), 'p_need_method' => __('Say how they paid.'),
            'p_need_fee' => __('Choose the fee.'), 'p_need_tick' => __('Tick the box to say the money is to be held as credit, or lower the amount.'),

            // Check payment receipts
            'r_none' => __('No receipt is waiting. Well done.'), 'r_of' => __(':n of :t'), 'r_waiting' => __(':n waiting'),
            'r_amount' => __('Amount'), 'r_paid_on' => __('Paid on'), 'r_method' => __('Method'), 'r_ref' => __('Reference'),
            'r_note' => __('Their note'), 'r_sent' => __('Sent'), 'r_file' => __('The receipt'), 'r_open' => __('Open it full size'),
            'r_missing' => __('The receipt file is not on the server.'), 'r_nofile' => __('No receipt file was sent.'),
            'r_effect' => __('If approved'), 'r_owes' => __('owes :amount'), 'r_then' => __('then :amount'),
            'r_approve' => __('Approve'), 'r_refuse' => __('Refuse'), 'r_skip' => __('Skip'), 'r_screen' => __('Open on the Verify screen'),
            'r_account' => __('The money came into'), 'r_account_pick' => __('Choose the account'),
            'r_confirm' => __('Approve this payment'), 'r_tick' => __('I have seen :amount arrive in :account.'), 'r_tick_noacc' => __('I have checked that :amount was paid.'),
            'r_vnote' => __('Note for the record'), 'r_why' => __('Why is it refused? The student sees this.'),
            'r_reasons' => [__('The receipt cannot be read.'), __('The amount does not match the receipt.'), __('This payment is not in our account.'), __('This receipt was already used.')],
            'r_refuse_go' => __('Refuse this receipt'), 'r_next' => __('Next receipt'), 'r_applicant' => __('Applicant'),
            'r_done_all' => __('All the receipts are checked.'), 'r_tell' => __('Tell :name on WhatsApp'),

            // Send a payment receipt
            's_which' => __('What did you pay?'), 's_none' => __('You have no fee that takes a receipt now.'),
            's_balance' => __('still to pay :amount'), 's_pending' => __('waiting for the bursary'), 's_see' => __('See it'),
            's_how' => __('How you paid'), 's_amount' => __('Amount paid'), 's_method' => __('How did you pay?'),
            's_date' => __('Date paid'), 's_ref' => __('Transaction reference'), 's_ref_help' => __('The number on the Mobile Money message or bank slip.'),
            's_photo' => __('Photo of the receipt'), 's_photo_help' => __('Take a clear photo, or choose a PDF (5 MB at most).'),
            's_note' => __('Note for the bursary'), 's_check' => __('Check and send'),
            's_tick' => __('This receipt is mine, and I paid :amount for :fee.'), 's_send' => __('Send to the bursary'),
            's_sent' => __('Receipt sent'), 's_sent_sub' => __('The bursary will check it. You will see the answer here.'),
            's_view' => __('See the receipt'), 's_recent' => __('Your last receipts'),
            's_state' => ['pending' => __('waiting'), 'approved' => __('approved'), 'rejected' => __('refused')],
            's_need_file' => __('Add a photo or PDF of the receipt.'), 's_too_big' => __('This file is over 5 MB. Take a smaller photo.'),
            's_full_only' => __('A resit fee is paid in full.'), 's_max' => __('At most :amount'),
        ];
    }
}
