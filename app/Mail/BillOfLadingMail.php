<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/** The morning email with a customer's bills of lading for the day. PDFs are passed in as bytes. */
class BillOfLadingMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public $customer, public $date, public array $pdfs)
    {
    }

    public function build()
    {
        $mail = $this->from(env('MAIL_FROM_ADDRESS'), 'Iceberg Dry Ice')
            ->subject('Bill of Lading - ' . $this->date->format('F j, Y'))
            ->view('emails.bill-of-lading-email')
            ->with(['customer' => $this->customer, 'date' => $this->date, 'count' => count($this->pdfs)]);

        foreach ($this->pdfs as $pdf) {
            $mail->attachData($pdf['data'], $pdf['name'], ['mime' => 'application/pdf']);
        }

        return $mail;
    }
}
