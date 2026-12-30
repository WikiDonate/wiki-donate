<?php

namespace App\Mail;

use App\Models\Donation;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class FormulaCreatorDonationMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public Donation $donation) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Someone donated through your formula - Wiki Donate',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.formula-creator-donation',
            with: ['donation' => $this->donation],
        );
    }
}
