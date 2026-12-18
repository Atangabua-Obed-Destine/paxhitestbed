<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;

/** "Your CA results are on your portal" — which courses and from when, never the marks. */
class ResultsPublished extends Mailable
{
    /** @param array<int, string> $courses "CODE — Title" lines */
    public function __construct(
        public string $examType,
        public array $courses,
        public ?string $when,
        public string $link,
        public string $fromEmail,
        public string $fromName,
    ) {
    }

    public function build()
    {
        return $this->from($this->fromEmail, $this->fromName)
            ->subject(__('Your :type results are published', ['type' => $this->examType]))
            ->view('emails.results-published');
    }
}
