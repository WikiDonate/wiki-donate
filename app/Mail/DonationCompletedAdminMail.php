<?php

namespace App\Mail;

use App\Models\Donation;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class DonationCompletedAdminMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public Donation $donation) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'New donation received - Wiki Donate',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.donation-completed-admin',
            with: ['donation' => $this->donation],
        );
    }
}
