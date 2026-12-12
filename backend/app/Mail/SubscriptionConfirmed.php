<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class SubscriptionConfirmed extends Mailable
{
    public function __construct(public string $subscriberName) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Welcome to the ChefShop newsletter');
    }

    public function content(): Content
    {
        return new Content(text: 'mail.subscription');
    }
}
