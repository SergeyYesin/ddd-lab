<?php

declare(strict_types=1);

namespace Modules\Invoices\Domain\Repositories;

use DateTimeImmutable;
use Modules\Invoices\Domain\Entities\Invoice;
use Modules\Invoices\Domain\ValueObjects\DeliveryId;
use Ramsey\Uuid\UuidInterface;

interface InvoiceRepositoryInterface
{
    public function find(UuidInterface $id): ?Invoice;

    public function findByDeliveryId(DeliveryId $deliveryId): ?Invoice;

    /** @return list<Invoice> */
    public function findOverdueSending(DateTimeImmutable $handoverStartedBefore, DateTimeImmutable $waitingSinceBefore, int $limit): array;

    public function save(Invoice $invoice): void;
}
