<?php

namespace App\Mail;

use App\Models\Donation;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class DonationDistributedMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public Donation $donation) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Your donation has been distributed - Wiki Donate',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.donation-distributed',
            with: ['donation' => $this->donation],
        );
    }
}
