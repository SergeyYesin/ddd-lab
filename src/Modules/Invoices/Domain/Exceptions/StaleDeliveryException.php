<?php

declare(strict_types=1);

namespace Modules\Invoices\Domain\Exceptions;

use Modules\Invoices\Domain\ValueObjects\DeliveryId;
use Ramsey\Uuid\UuidInterface;

final class StaleDeliveryException extends InvoiceException
{
    public function __construct(UuidInterface $invoiceId, DeliveryId $deliveryId)
    {
        parent::__construct("Delivery {$deliveryId->toString()} is not the current delivery of invoice {$invoiceId->toString()}.");
    }
}
