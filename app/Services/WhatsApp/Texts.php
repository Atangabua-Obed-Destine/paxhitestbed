<?php

namespace App\Services\WhatsApp;

use App\Models\WhatsAppAccount;

/**
 * The automatic messages, word for word.
 *
 * Meta only lets a school write first with a text it has approved beforehand,
 * so these are fixed: {{1}}, {{2}}... are the only parts that change. To change
 * the words, change the number at the end of the name too: Meta approves a name
 * once, and the old one stays in use until then.
 *
 * Never a mark, never a decision, never a password: a phone is shared more
 * often than a student page is.
 */
class Texts
{
    public const FOOTER = 'Reply STOP to end these messages.';

    private const ALL = [
        'fee_due' => [
            'name' => 'school_fee_due_1',
            'list' => true,
            'text' => 'Hello {{1}}, this is a reminder from {{2}}. Your {{3}} of {{4}} is due on {{5}}. If you have already paid, please send your receipt from your student page or bring it to the bursary.',
            'example' => ['Mary Tabe', 'Our School', 'First Instalment 2026/2027', '150 000 FCFA', '15 Jan 2027'],
        ],
        'fee_late' => [
            'name' => 'school_fee_late_1',
            'list' => true,
            'text' => 'Hello {{1}}, this is a message from {{2}}. Your {{3}} of {{4}} was due on {{5}} and has not reached us yet. If you have already paid, please send your receipt from your student page or bring it to the bursary.',
            'example' => ['Mary Tabe', 'Our School', 'First Instalment 2026/2027', '150 000 FCFA', '15 Jan 2027'],
        ],
        'paid' => [
            'name' => 'school_payment_received_1',
            'list' => false,
            'text' => 'Hello {{1}}, {{2}} has received your payment of {{3}} made on {{4}} for {{5}}. Receipt number: {{6}}. Left to pay: {{7}}. Thank you.',
            'example' => ['Mary Tabe', 'Our School', '75 000 FCFA', '10 Jan 2027', 'First Instalment 2026/2027', 'MM-2027-0118', '75 000 FCFA'],
        ],
        'refused' => [
            'name' => 'school_receipt_refused_1',
            'list' => false,
            'text' => 'Hello {{1}}, {{2}} could not accept the payment receipt of {{3}} you sent on {{4}}. Reason given: {{5}}. Please send the right receipt from your student page or come to the bursary.',
            'example' => ['Mary Tabe', 'Our School', '75 000 FCFA', '10 Jan 2027', 'the picture cannot be read'],
        ],
        'results' => [
            'name' => 'school_results_ready_1',
            'list' => true,
            'text' => 'Hello {{1}}, your {{2}} results are ready at {{3}}. Sign in to your student page to see them: {{4}}. We never ask for your password on WhatsApp.',
            'example' => ['Mary Tabe', 'Final Exam', 'Our School', 'student.example.org'],
        ],
        'application' => [
            'name' => 'school_application_news_1',
            'list' => false,
            'text' => 'Hello {{1}}, there is news about your application {{2}} to {{3}}. Sign in to your application page to read it: {{4}}. For any question, please contact the admissions office.',
            'example' => ['Mary Tabe', 'APP-2027-0042', 'Our School', 'www.example.org'],
        ],
        'deadline' => [
            'name' => 'school_marks_deadline_1',
            'list' => true,
            'text' => 'Hello {{1}}, this is a reminder from {{2}}. {{3}} marks close on {{4}} and you still have {{5}} to submit. A draft does not count: please press Submit marks before then.',
            'example' => ['John Fon', 'Our School', 'First Semester CA', '20 Jan 2027 at 17:00', '2 courses (NUR101, NUR105)'],
        ],
        // Not a choice of its own: goes with the two fee reminders when the
        // school writes to parents.
        'fee_parent' => [
            'name' => 'school_fee_parent_1',
            'list' => true,
            'text' => 'Hello, this is a message from {{1}} about the school fees of {{2}}. Amount to pay for {{3}}: {{4}}. Due date: {{5}}. If it has already been paid, please bring the receipt to the bursary.',
            'example' => ['Our School', 'Mary Tabe', 'First Instalment 2026/2027', '150 000 FCFA', '15 Jan 2027'],
        ],
    ];

    /** The kinds a school chooses one by one. */
    public static function kinds(): array
    {
        return array_values(array_diff(array_keys(self::ALL), ['fee_parent']));
    }

    public static function all(): array
    {
        return array_keys(self::ALL);
    }

    public static function exists(string $kind): bool
    {
        return isset(self::ALL[$kind]);
    }

    public static function name(string $kind): string
    {
        return self::ALL[$kind]['name'];
    }

    public static function text(string $kind): string
    {
        return self::ALL[$kind]['text'];
    }

    public static function example(string $kind): array
    {
        return self::ALL[$kind]['example'];
    }

    /** Goes to many people at once, so it can be a list an office checks. */
    public static function isList(string $kind): bool
    {
        return self::ALL[$kind]['list'];
    }

    public static function modes(string $kind): array
    {
        return self::isList($kind)
            ? [WhatsAppAccount::OFF, WhatsAppAccount::CHECK, WhatsAppAccount::AUTO]
            : [WhatsAppAccount::OFF, WhatsAppAccount::AUTO];
    }

    public static function label(string $kind): string
    {
        return [
            'fee_due' => __('A fee is due soon'),
            'fee_late' => __('A fee is late'),
            'paid' => __('A payment was received'),
            'receipt' => __('Receipt'),
            'refused' => __('A payment receipt was refused'),
            'results' => __('Results are out'),
            'application' => __('News about an application'),
            'deadline' => __('Marks deadline is near'),
            'fee_parent' => __('Fees, to the parent'),
            'text' => __('Message'),
            'test' => __('Test message'),
            'reminder' => __('Fee reminder'),
            'answer-fee' => __('Answer to a receipt'),
            'answer-installment' => __('Answer to a receipt'),
            'answer-multi' => __('Answer to a receipt'),
            'reply' => __('Reply'),
            'stop' => __('Asked to stop'),
        ][$kind] ?? $kind;
    }

    public static function who(string $kind): string
    {
        return match ($kind) {
            'application' => __('The applicant'),
            'deadline' => __('Lecturers with marks still to submit'),
            'results' => __('Students whose results were published. Never the marks.'),
            'fee_parent' => __('The parent or guardian'),
            default => __('The student'),
        };
    }

    /** The message as it will be read. */
    public static function fill(string $kind, array $values): string
    {
        $text = self::text($kind);
        foreach (array_values($values) as $i => $value) {
            $text = str_replace('{{' . ($i + 1) . '}}', $value, $text);
        }

        return $text . "\n\n" . self::FOOTER;
    }

    /** One value of a message: one line, never empty, not endless. */
    public static function clean($value): string
    {
        $value = trim(preg_replace('/\s+/u', ' ', (string) $value));

        return $value === '' ? '-' : \Illuminate\Support\Str::limit($value, 180, '…');
    }

    /** What is sent to Meta for approval. */
    public static function forApproval(string $kind): array
    {
        return [
            'name' => self::name($kind),
            'language' => 'en',
            'category' => 'UTILITY',
            'parameter_format' => 'positional',
            'components' => [
                ['type' => 'BODY', 'text' => self::text($kind), 'example' => ['body_text' => [self::example($kind)]]],
                ['type' => 'FOOTER', 'text' => self::FOOTER],
            ],
        ];
    }
}
