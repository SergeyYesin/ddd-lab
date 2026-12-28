<?php

declare(strict_types=1);

namespace Modules\Invoices\Domain\ValueObjects;

use DateTimeImmutable;

final readonly class SendingAttempt
{
    public function __construct(
        public DeliveryId $deliveryId,
        public DateTimeImmutable $startedAt,
        public ?DateTimeImmutable $handoverStartedAt = null,
    ) {}

    public function withHandoverStartedAt(DateTimeImmutable $moment): self
    {
        return new self($this->deliveryId, $this->startedAt, $moment);
    }
}
