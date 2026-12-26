<?php

declare(strict_types=1);

namespace Modules\Invoices\Infrastructure\Queue;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Modules\Invoices\Application\Services\InvoiceService;
use Modules\Invoices\Domain\ValueObjects\DeliveryId;
use Throwable;

final class SendInvoiceNotificationJob implements ShouldQueue
{
    use Queueable {
        __unserialize as private restoreProperties;
    }

    public int $tries = 3;

    public array $backoff = [10, 30];

    public function __construct(
        public readonly string $deliveryId,
    ) {}

    public function __unserialize(array $values): void
    {
        if (isset($values['invoiceId'])) {
            $values['deliveryId'] ??= $values['invoiceId'];
        }

        $this->restoreProperties($values);
    }

    public function handle(InvoiceService $invoiceService): void
    {
        $invoiceService->notifyCustomer(DeliveryId::fromString($this->deliveryId));
    }

    public function failed(?Throwable $exception): void
    {
        app(InvoiceService::class)->abandonSending(DeliveryId::fromString($this->deliveryId), $exception);
    }
}
