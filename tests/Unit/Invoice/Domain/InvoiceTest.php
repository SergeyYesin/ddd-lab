<?php

declare(strict_types=1);

namespace Tests\Unit\Invoice\Domain;

use DateTimeImmutable;
use Modules\Invoices\Domain\Entities\Invoice;
use Modules\Invoices\Domain\Enums\StatusEnum;
use Modules\Invoices\Domain\Events\InvoiceSendingStarted;
use Modules\Invoices\Domain\Exceptions\InvalidInvoiceException;
use Modules\Invoices\Domain\Exceptions\InvalidStatusTransitionException;
use Modules\Invoices\Domain\Exceptions\InvoiceNotSendingException;
use Modules\Invoices\Domain\Exceptions\StaleDeliveryException;
use Modules\Invoices\Domain\ValueObjects\DeliveryId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Invoices\InvoiceMother;

final class InvoiceTest extends TestCase
{
    public function test_create_starts_in_draft_without_events(): void
    {
        $invoice = InvoiceMother::invoice();

        self::assertSame(StatusEnum::Draft, $invoice->status);
        self::assertSame([], $invoice->recordedEvents());
    }

    public function test_create_allows_empty_product_lines(): void
    {
        $invoice = InvoiceMother::withoutLines();

        self::assertSame([], $invoice->productLines);
        self::assertSame(0, $invoice->totalPrice->amount);
    }

    public function test_total_price_sums_line_totals(): void
    {
        $invoice = InvoiceMother::invoice(
            StatusEnum::Draft,
            InvoiceMother::line(2, 100),
            InvoiceMother::line(3, 50),
            InvoiceMother::line(0, 999),
        );

        self::assertSame(350, $invoice->totalPrice->amount);
    }

    public function test_rejects_total_price_overflowing_integer(): void
    {
        $this->expectException(InvalidInvoiceException::class);

        InvoiceMother::invoice(StatusEnum::Draft, InvoiceMother::line(1, PHP_INT_MAX), InvoiceMother::line(1, 1));
    }

    public function test_send_moves_draft_to_sending_and_records_event(): void
    {
        $invoice = InvoiceMother::invoice();

        $deliveryId = DeliveryId::generate();
        $startedAt = new DateTimeImmutable('2026-01-01 12:00:00');

        $invoice->send($deliveryId, $startedAt);

        self::assertSame(StatusEnum::Sending, $invoice->status);
        self::assertSame($deliveryId, $invoice->sendingAttempt?->deliveryId);
        self::assertSame($startedAt, $invoice->sendingAttempt->startedAt);
        self::assertEquals([new InvoiceSendingStarted($invoice->id, $deliveryId)], $invoice->recordedEvents());
    }

    public function test_clear_recorded_events_empties_them(): void
    {
        $invoice = InvoiceMother::invoice();
        $this->send($invoice);

        $invoice->clearRecordedEvents();

        self::assertSame([], $invoice->recordedEvents());
    }

    public function test_send_rejects_invoice_without_product_lines(): void
    {
        $invoice = InvoiceMother::withoutLines();

        $this->expectException(InvalidInvoiceException::class);

        $this->send($invoice);
    }

    #[DataProvider('nonBillableLines')]
    public function test_send_rejects_non_billable_line(int $quantity, int $unitPrice): void
    {
        $invoice = InvoiceMother::invoice(StatusEnum::Draft, InvoiceMother::line(), InvoiceMother::line($quantity, $unitPrice));

        try {
            $this->send($invoice);
            self::fail('Expected InvalidInvoiceException');
        } catch (InvalidInvoiceException) {
            self::assertSame(StatusEnum::Draft, $invoice->status);
            self::assertSame([], $invoice->recordedEvents());
        }
    }

    public static function nonBillableLines(): iterable
    {
        yield 'zero quantity' => [0, 100];
        yield 'zero unit price' => [1, 0];
    }

    #[DataProvider('nonDraftStatuses')]
    public function test_send_rejects_non_draft_invoice(StatusEnum $status): void
    {
        $invoice = InvoiceMother::invoice($status);

        $this->expectException(InvalidStatusTransitionException::class);

        $this->send($invoice);
    }

    public static function nonDraftStatuses(): iterable
    {
        yield 'sending' => [StatusEnum::Sending];
        yield 'sent to client' => [StatusEnum::SentToClient];
    }

    public function test_mark_delivered_moves_sending_to_sent_to_client(): void
    {
        $invoice = InvoiceMother::invoice(StatusEnum::Sending);

        $invoice->markDelivered($invoice->sendingAttempt->deliveryId ?? DeliveryId::generate());

        self::assertSame(StatusEnum::SentToClient, $invoice->status);
    }

    #[DataProvider('nonSendingStatuses')]
    public function test_mark_delivered_rejects_invoice_not_in_sending(StatusEnum $status): void
    {
        $invoice = InvoiceMother::invoice($status);

        $this->expectException(InvalidStatusTransitionException::class);

        $invoice->markDelivered($invoice->sendingAttempt->deliveryId ?? DeliveryId::generate());
    }

    public static function nonSendingStatuses(): iterable
    {
        yield 'draft' => [StatusEnum::Draft];
        yield 'sent to client' => [StatusEnum::SentToClient];
    }

    public function test_cancel_sending_returns_to_draft(): void
    {
        $invoice = InvoiceMother::invoice(StatusEnum::Sending);

        $invoice->cancelSending($invoice->sendingAttempt->deliveryId);

        self::assertSame(StatusEnum::Draft, $invoice->status);
        self::assertNull($invoice->sendingAttempt);
    }

    #[DataProvider('nonSendingStatuses')]
    public function test_cancel_sending_rejects_invoice_not_in_sending(StatusEnum $status): void
    {
        $invoice = InvoiceMother::invoice($status);

        $this->expectException(InvalidStatusTransitionException::class);

        $invoice->cancelSending($invoice->sendingAttempt->deliveryId ?? DeliveryId::generate());
    }

    public function test_start_handover_records_moment_and_keeps_sending(): void
    {
        $invoice = InvoiceMother::invoice(StatusEnum::Sending);
        $moment = new DateTimeImmutable('2026-01-01 12:00:00');

        $invoice->startHandover($invoice->sendingAttempt->deliveryId, $moment);

        self::assertSame(StatusEnum::Sending, $invoice->status);
        self::assertSame($moment, $invoice->sendingAttempt->handoverStartedAt);
    }

    #[DataProvider('nonSendingStatuses')]
    public function test_start_handover_rejects_invoice_not_in_sending(StatusEnum $status): void
    {
        $invoice = InvoiceMother::invoice($status);

        $this->expectException(InvoiceNotSendingException::class);

        $invoice->startHandover($invoice->sendingAttempt->deliveryId ?? DeliveryId::generate(), new DateTimeImmutable);
    }

    public function test_earlier_delivery_cannot_change_a_new_attempt(): void
    {
        $invoice = InvoiceMother::invoice(StatusEnum::Sending);
        $earlier = $invoice->sendingAttempt->deliveryId;
        $invoice->cancelSending($earlier);
        $this->send($invoice);

        $startHandover = static fn (DeliveryId $deliveryId) => $invoice->startHandover($deliveryId, new DateTimeImmutable);

        foreach ([$invoice->markDelivered(...), $invoice->cancelSending(...), $startHandover] as $change) {
            try {
                $change($earlier);
                self::fail('Expected StaleDeliveryException');
            } catch (StaleDeliveryException) {
                self::assertSame(StatusEnum::Sending, $invoice->status);
            }
        }
    }

    private function send(Invoice $invoice): void
    {
        $invoice->send(DeliveryId::generate(), new DateTimeImmutable);
    }

    public function test_notification_addresses_customer_with_total(): void
    {
        $invoice = InvoiceMother::invoice(StatusEnum::Sending, InvoiceMother::line(2, 100), InvoiceMother::line(3, 50));

        $notification = $invoice->notification();

        self::assertTrue($notification->invoiceId->equals($invoice->id));
        self::assertSame($invoice->sendingAttempt?->deliveryId, $notification->deliveryId);
        self::assertSame('jane@example.com', $notification->recipient->value);
        self::assertSame("Invoice {$invoice->id->toString()}", $notification->subject);
        self::assertSame('Hello Jane Doe, your invoice total is 350.', $notification->message);
    }

    #[DataProvider('nonSendingStatuses')]
    public function test_notification_is_only_available_while_sending(StatusEnum $status): void
    {
        $invoice = InvoiceMother::invoice($status);

        $this->expectException(InvoiceNotSendingException::class);

        $invoice->notification();
    }
}
