<?php

namespace App\Mail;

use App\Models\Donation;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class DonationRefundedUserMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public Donation $donation,
        public float $refundAmount,
        public string $refundReason,
        public ?string $organizationName = null,
        public bool $organizationUnverified = false,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Refund issued for your donation - Wiki Donate',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.donation-refunded-user',
            with: [
                'donation' => $this->donation,
                'refundAmount' => $this->refundAmount,
                'refundReason' => $this->refundReason,
                'organizationName' => $this->organizationName,
                'organizationUnverified' => $this->organizationUnverified,
            ],
        );
    }
}
