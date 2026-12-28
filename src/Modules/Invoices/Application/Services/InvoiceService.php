<?php

declare(strict_types=1);

namespace Modules\Invoices\Application\Services;

use Closure;
use DateInterval;
use Modules\Invoices\Application\Contracts\InvoiceNotifierInterface;
use Modules\Invoices\Application\Data\CreateInvoiceData;
use Modules\Invoices\Application\Data\ProductLineData;
use Modules\Invoices\Domain\Entities\Invoice;
use Modules\Invoices\Domain\Entities\ProductLine;
use Modules\Invoices\Domain\Exceptions\ConcurrentModificationException;
use Modules\Invoices\Domain\Exceptions\InvalidStatusTransitionException;
use Modules\Invoices\Domain\Exceptions\InvoiceNotFoundException;
use Modules\Invoices\Domain\Exceptions\InvoiceNotSendingException;
use Modules\Invoices\Domain\Exceptions\StaleDeliveryException;
use Modules\Invoices\Domain\Repositories\InvoiceRepositoryInterface;
use Modules\Invoices\Domain\ValueObjects\CustomerName;
use Modules\Invoices\Domain\ValueObjects\DeliveryId;
use Modules\Invoices\Domain\ValueObjects\Email;
use Modules\Invoices\Domain\ValueObjects\Money;
use Modules\Invoices\Domain\ValueObjects\ProductName;
use Modules\Invoices\Domain\ValueObjects\Quantity;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use Throwable;

final readonly class InvoiceService
{
    public function __construct(
        private InvoiceRepositoryInterface $invoices,
        private InvoiceNotifierInterface $notifier,
        private LoggerInterface $logger,
        private ClockInterface $clock,
    ) {}

    public function create(CreateInvoiceData $data): UuidInterface
    {
        $invoice = Invoice::create(
            Uuid::uuid4(),
            new CustomerName($data->customerName),
            new Email($data->customerEmail),
            ...array_map(
                static fn (ProductLineData $line): ProductLine => new ProductLine(
                    id: Uuid::uuid7(),
                    name: new ProductName($line->name),
                    quantity: new Quantity($line->quantity),
                    unitPrice: new Money($line->unitPrice),
                ),
                $data->productLines,
            ),
        );

        $this->invoices->save($invoice);

        return $invoice->id;
    }

    public function send(UuidInterface $id): void
    {
        $invoice = $this->invoices->find($id) ?? throw new InvoiceNotFoundException($id);

        $invoice->send(DeliveryId::generate(), $this->clock->now());

        $this->invoices->save($invoice);
    }

    public function notifyCustomer(DeliveryId $deliveryId): void
    {
        $invoice = $this->findDelivery($deliveryId);

        if ($invoice === null) {
            return;
        }

        $handoverStarted = $this->change(
            $invoice,
            $deliveryId,
            fn (DeliveryId $deliveryId) => $invoice->startHandover($deliveryId, $this->clock->now()),
        );

        if (! $handoverStarted) {
            return;
        }

        $this->notifier->notify($invoice->notification());

        $this->logger->info('Invoice notification handed over', [
            'invoice_id' => $invoice->id->toString(),
            'delivery_id' => $deliveryId->toString(),
        ]);
    }

    public function abandonSending(DeliveryId $deliveryId, ?Throwable $reason): void
    {
        $this->logger->error('Invoice notification failed, returning invoice to draft', [
            'delivery_id' => $deliveryId->toString(),
            'exception' => $reason,
        ]);

        $invoice = $this->findDelivery($deliveryId);

        if ($invoice !== null) {
            $this->change($invoice, $deliveryId, $invoice->cancelSending(...));
        }
    }

    public function markDelivered(DeliveryId $deliveryId): void
    {
        $invoice = $this->findDelivery($deliveryId);

        if ($invoice !== null) {
            $this->change($invoice, $deliveryId, $invoice->markDelivered(...));
        }
    }

    public function expireSending(int $confirmationMinutes, int $handoverMinutes, int $limit = 100): int
    {
        $now = $this->clock->now();
        $overdue = $this->invoices->findOverdueSending(
            $now->sub(new DateInterval("PT{$confirmationMinutes}M")),
            $now->sub(new DateInterval("PT{$handoverMinutes}M")),
            $limit,
        );
        $expired = 0;

        foreach ($overdue as $invoice) {
            $deliveryId = $invoice->sendingAttempt?->deliveryId;

            if ($deliveryId === null || ! $this->change($invoice, $deliveryId, $invoice->cancelSending(...))) {
                continue;
            }

            $this->logger->warning('Invoice delivery was not confirmed in time, invoice returned to draft', [
                'invoice_id' => $invoice->id->toString(),
                'delivery_id' => $deliveryId->toString(),
            ]);
            $expired++;
        }

        return $expired;
    }

    private function findDelivery(DeliveryId $deliveryId): ?Invoice
    {
        $invoice = $this->invoices->findByDeliveryId($deliveryId);

        if ($invoice === null) {
            $this->logger->warning('No invoice is waiting for this delivery', [
                'delivery_id' => $deliveryId->toString(),
            ]);
        }

        return $invoice;
    }

    private function change(Invoice $invoice, DeliveryId $deliveryId, Closure $change): bool
    {
        try {
            $change($deliveryId);
            $this->invoices->save($invoice);

            return true;
        } catch (InvalidStatusTransitionException|InvoiceNotSendingException|StaleDeliveryException|ConcurrentModificationException $exception) {
            $this->logger->info('Invoice change skipped', [
                'invoice_id' => $invoice->id->toString(),
                'delivery_id' => $deliveryId->toString(),
                'reason' => $exception->getMessage(),
            ]);

            return false;
        }
    }
}
