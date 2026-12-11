<?php

namespace Charchy\Send\Laravel\Tests\Fixtures;

use Charchy\Send\Laravel\Mail\CharchyHeaders;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Attachment;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Support\Carbon;

class OrderShipped extends Mailable
{
    use Queueable;

    public function __construct(public int $orderId = 4821) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address('orders@daringaming.com', 'Darin Game'),
            replyTo: [new Address('support@daringaming.com')],
            subject: "Order #{$this->orderId} has shipped",
            tags: ['shipping'],
            metadata: ['type' => 'order_shipped', 'order_id' => (string) $this->orderId],
        );
    }

    public function headers(): Headers
    {
        return CharchyHeaders::make(
            idempotencyKey: "order-shipped/{$this->orderId}",
            scheduledAt: Carbon::parse('2026-11-20T09:00:00+03:00'),
            expiresAt: '2026-11-21T09:00:00Z',
            text: ['X-Entity-Ref-ID' => "order-{$this->orderId}"],
        );
    }

    public function content(): Content
    {
        return new Content(
            text: 'order-shipped-text',
            htmlString: "<p>Your order #{$this->orderId} has shipped.</p>",
            with: ['orderId' => $this->orderId],
        );
    }

    /** @return list<Attachment> */
    public function attachments(): array
    {
        return [
            Attachment::fromData(fn () => '%PDF-1.4 invoice', 'invoice-4821.pdf')->withMime('application/pdf'),
        ];
    }
}
