<?php

namespace App\Mail;

use App\Models\Donation;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class DonationRefundedAdminMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public Donation $donation,
        public float $refundAmount,
        public string $refundReason,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Donation refunded - Wiki Donate',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.donation-refunded-admin',
            with: [
                'donation' => $this->donation,
                'refundAmount' => $this->refundAmount,
                'refundReason' => $this->refundReason,
            ],
        );
    }
}
