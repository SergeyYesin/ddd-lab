<?php

declare(strict_types=1);

namespace Modules\Invoices\Infrastructure\Console;

use Illuminate\Console\Command;
use Modules\Invoices\Application\Services\InvoiceService;

final class ExpireInvoiceSendingCommand extends Command
{
    protected $signature = 'invoices:expire-sending {--minutes=60 : Minutes to wait for a delivery confirmation after handover} {--handover-minutes=1440 : Minutes to wait for the handover itself}';

    protected $description = 'Return invoices without a delivery confirmation to draft';

    public function handle(InvoiceService $invoiceService): int
    {
        $minutes = $this->positiveOption('minutes');
        $handoverMinutes = $this->positiveOption('handover-minutes');

        if ($minutes === null || $handoverMinutes === null) {
            $this->components->error('Both minutes options must be positive integers.');

            return self::INVALID;
        }

        $this->components->info("Returned {$invoiceService->expireSending($minutes, $handoverMinutes)} invoices to draft.");

        return self::SUCCESS;
    }

    private function positiveOption(string $name): ?int
    {
        $value = filter_var($this->option($name), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $value === false ? null : $value;
    }
}
