<?php

namespace App\Mail;

use App\Models\DonationFormula;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class FormulaCreatedMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public DonationFormula $formula) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Your donation formula is ready - Wiki Donate',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.formula-created',
            with: ['formula' => $this->formula],
        );
    }
}
