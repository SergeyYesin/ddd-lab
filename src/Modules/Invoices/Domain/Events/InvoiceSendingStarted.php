<?php

declare(strict_types=1);

namespace Modules\Invoices\Domain\Events;

use Modules\Invoices\Domain\ValueObjects\DeliveryId;
use Ramsey\Uuid\UuidInterface;

final readonly class InvoiceSendingStarted
{
    public function __construct(
        public UuidInterface $invoiceId,
        public DeliveryId $deliveryId,
    ) {}
}
