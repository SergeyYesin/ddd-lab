<?php

declare(strict_types=1);

namespace Tests\Feature\Invoice\Persistence;

use DateTimeImmutable;
use Modules\Invoices\Domain\Entities\Invoice;
use Modules\Invoices\Domain\Entities\ProductLine;
use Modules\Invoices\Domain\Enums\StatusEnum;
use Modules\Invoices\Domain\Exceptions\ConcurrentModificationException;
use Modules\Invoices\Domain\ValueObjects\DeliveryId;
use Modules\Invoices\Infrastructure\Outbox\InvoiceOutbox;
use Modules\Invoices\Infrastructure\Persistence\EloquentInvoiceRepository;
use Modules\Invoices\Infrastructure\Persistence\Models\InvoiceModel;
use Ramsey\Uuid\Uuid;
use Tests\Support\Invoices\InvoiceMother;
use Tests\TestCase;

final class EloquentInvoiceRepositoryTest extends TestCase
{
    public function test_saved_invoice_can_be_found(): void
    {
        $line = InvoiceMother::line(2, 150);
        $invoice = InvoiceMother::invoice(StatusEnum::Draft, $line);

        $this->repository()->save($invoice);
        $found = $this->repository()->find($invoice->id);

        self::assertNotNull($found);
        self::assertTrue($found->id->equals($invoice->id));
        self::assertSame('Jane Doe', $found->customerName->value);
        self::assertSame('jane@example.com', $found->customerEmail->value);
        self::assertSame(StatusEnum::Draft, $found->status);
        self::assertCount(1, $found->productLines);
        self::assertTrue($found->productLines[0]->id->equals($line->id));
        self::assertSame(300, $found->totalPrice->amount);
        $this->assertDatabaseHas('invoices', ['id' => $invoice->id->toString(), 'version' => 1]);
    }

    public function test_saved_invoice_without_lines_can_be_found(): void
    {
        $invoice = InvoiceMother::withoutLines();

        $this->repository()->save($invoice);

        self::assertSame([], $this->repository()->find($invoice->id)?->productLines);
    }

    public function test_find_maps_stored_status_and_lines_in_order(): void
    {
        $model = InvoiceModel::factory()->sentToClient()->withProductLines(3)->create();

        $found = $this->repository()->find(Uuid::fromString($model->id));

        self::assertSame(StatusEnum::SentToClient, $found?->status);
        self::assertSame(
            $model->productLines()->pluck('id')->sort()->values()->all(),
            array_map(static fn (ProductLine $line): string => $line->id->toString(), $found->productLines),
        );
    }

    public function test_find_returns_null_for_unknown_invoice(): void
    {
        self::assertNull($this->repository()->find(Uuid::uuid4()));
    }

    public function test_save_persists_changes_and_bumps_version(): void
    {
        $repository = $this->repository();
        $invoice = $this->findDraft($repository);

        $this->send($invoice);
        $repository->save($invoice);
        $invoice->markDelivered($invoice->sendingAttempt->deliveryId);
        $repository->save($invoice);

        self::assertSame(StatusEnum::SentToClient, $this->repository()->find($invoice->id)?->status);
        $this->assertDatabaseHas('invoices', ['id' => $invoice->id->toString(), 'version' => 3]);
    }

    public function test_save_writes_recorded_events_to_outbox_once(): void
    {
        $repository = $this->repository();
        $invoice = $this->findDraft($repository);

        $this->send($invoice);
        $repository->save($invoice);
        $invoice->markDelivered($invoice->sendingAttempt->deliveryId);
        $repository->save($invoice);

        self::assertSame([], $invoice->recordedEvents());
        $this->assertDatabaseCount(InvoiceOutbox::TABLE, 1);
        $this->assertDatabaseHas(InvoiceOutbox::TABLE, [
            'type' => InvoiceOutbox::SENDING_STARTED,
            'invoice_id' => $invoice->id->toString(),
            'delivery_id' => $invoice->sendingAttempt->deliveryId->toString(),
            'dispatched_at' => null,
        ]);
    }

    public function test_save_rejects_stale_invoice_without_writing_outbox(): void
    {
        $firstRepository = $this->repository();
        $invoice = $this->findDraft($firstRepository);
        $staleRepository = $this->repository();
        $stale = $staleRepository->find($invoice->id);

        $this->send($invoice);
        $firstRepository->save($invoice);

        $this->send($stale);

        try {
            $staleRepository->save($stale);
            self::fail('Expected ConcurrentModificationException');
        } catch (ConcurrentModificationException) {
            $this->assertDatabaseCount(InvoiceOutbox::TABLE, 1);
            $this->assertDatabaseHas('invoices', ['id' => $invoice->id->toString(), 'version' => 2]);
        }
    }

    public function test_sending_attempt_is_stored_and_found_by_delivery_id(): void
    {
        $repository = $this->repository();
        $invoice = $this->findDraft($repository);
        $deliveryId = DeliveryId::generate();
        $invoice->send($deliveryId, new DateTimeImmutable('2026-01-01 12:00:00'));
        $repository->save($invoice);

        $found = $this->repository()->findByDeliveryId($deliveryId);

        self::assertTrue($found?->id->equals($invoice->id));
        self::assertTrue($found->sendingAttempt->deliveryId->equals($deliveryId));
        self::assertSame('2026-01-01 12:00:00', $found->sendingAttempt->startedAt->format('Y-m-d H:i:s'));

        $invoice->startHandover($deliveryId, new DateTimeImmutable('2026-01-01 12:00:05'));
        $repository->save($invoice);

        self::assertSame(
            '2026-01-01 12:00:05',
            $this->repository()->findByDeliveryId($deliveryId)?->sendingAttempt->handoverStartedAt?->format('Y-m-d H:i:s'),
        );

        $invoice->cancelSending($deliveryId);
        $repository->save($invoice);

        self::assertNull($this->repository()->findByDeliveryId($deliveryId));
    }

    public function test_finds_only_overdue_sending_invoices(): void
    {
        $limits = ['handover_started_at' => '2026-01-02 11:00:00', 'sending_started_at' => '2026-01-01 12:00:00'];
        $overdue = [
            InvoiceModel::factory()->sending()->create(['sending_started_at' => '2025-12-01 12:00:00', 'handover_started_at' => '2026-01-02 10:59:59']),
            InvoiceModel::factory()->sending()->create(['sending_started_at' => '2026-01-01 11:59:59']),
        ];
        InvoiceModel::factory()->sending()->create(['sending_started_at' => '2025-12-01 12:00:00', 'handover_started_at' => $limits['handover_started_at']]);
        InvoiceModel::factory()->sending()->create(['sending_started_at' => $limits['sending_started_at']]);
        InvoiceModel::factory()->sentToClient()->create(['sending_started_at' => '2025-12-01 12:00:00', 'handover_started_at' => '2025-12-01 12:00:00']);
        InvoiceModel::factory()->create();

        $found = $this->repository()->findOverdueSending(
            new DateTimeImmutable($limits['handover_started_at']),
            new DateTimeImmutable($limits['sending_started_at']),
            10,
        );

        self::assertSame(
            array_map(static fn (InvoiceModel $model): string => $model->id, $overdue),
            array_map(static fn (Invoice $invoice): string => $invoice->id->toString(), $found),
        );
    }

    private function send(Invoice $invoice): void
    {
        $invoice->send(DeliveryId::generate(), new DateTimeImmutable);
    }

    private function repository(): EloquentInvoiceRepository
    {
        return $this->app->make(EloquentInvoiceRepository::class);
    }

    private function findDraft(EloquentInvoiceRepository $repository): Invoice
    {
        $model = InvoiceModel::factory()->withProductLines()->create();

        return $repository->find(Uuid::fromString($model->id));
    }
}
