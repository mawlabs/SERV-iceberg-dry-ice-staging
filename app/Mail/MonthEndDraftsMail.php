<?php

namespace App\Mail;

use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/** To the admin only: the draft invoices built at month end, for review before anything is sent. */
class MonthEndDraftsMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public string $month, public array $drafts, public array $failed = [])
    {
    }

    public function build()
    {
        $label = Carbon::createFromFormat('Y-m', $this->month)->format('F Y');

        return $this->from(env('MAIL_FROM_ADDRESS'), 'Iceberg Dry Ice')
            ->subject('Month-end draft invoices - ' . $label . ' (' . count($this->drafts) . ')')
            ->view('emails.month-end-drafts')
            ->with(['label' => $label, 'drafts' => $this->drafts, 'failed' => $this->failed]);
    }
}
