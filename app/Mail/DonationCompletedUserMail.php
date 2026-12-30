<?php

namespace App\Mail;

use App\Models\Donation;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class DonationCompletedUserMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public Donation $donation) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Thank you for your donation - Wiki Donate',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.donation-completed-user',
            with: ['donation' => $this->donation],
        );
    }
}
