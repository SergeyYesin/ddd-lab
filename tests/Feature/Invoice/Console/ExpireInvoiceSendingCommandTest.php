<?php

declare(strict_types=1);

namespace Tests\Feature\Invoice\Console;

use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Modules\Invoices\Infrastructure\Persistence\Models\InvoiceModel;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class ExpireInvoiceSendingCommandTest extends TestCase
{
    public function test_unconfirmed_invoice_returns_to_draft_and_can_be_sent_again(): void
    {
        $this->freezeSecond();
        $id = InvoiceModel::factory()->withProductLines()->create()->id;
        $this->postJson(route('invoices.send', $id))->assertAccepted();
        $this->artisan('invoices:relay-outbox')->assertSuccessful();

        $this->travel(60)->minutes();
        $this->artisan('invoices:expire-sending')->expectsOutputToContain('Returned 0')->assertSuccessful();
        $this->travel(1)->seconds();
        $this->artisan('invoices:expire-sending')->expectsOutputToContain('Returned 1')->assertSuccessful();

        $this->assertDatabaseHas('invoices', ['id' => $id, 'status' => 'draft', 'delivery_id' => null]);
        $this->postJson(route('invoices.send', $id))->assertAccepted();
    }

    #[DataProvider('invalidMinutes')]
    public function test_rejects_invalid_minutes(string $option, string $minutes): void
    {
        $invoice = InvoiceModel::factory()->sending()->create(['sending_started_at' => now()->subWeek()]);

        $this->artisan('invoices:expire-sending', [$option => $minutes])->assertExitCode(Command::INVALID);

        $this->assertDatabaseHas('invoices', ['id' => $invoice->id, 'status' => 'sending']);
    }

    public static function invalidMinutes(): iterable
    {
        yield 'zero' => ['--minutes', '0'];
        yield 'negative' => ['--minutes', '-5'];
        yield 'text' => ['--minutes', 'soon'];
        yield 'zero handover' => ['--handover-minutes', '0'];
    }

    public function test_command_is_scheduled_every_minute(): void
    {
        $events = collect($this->app->make(Schedule::class)->events())
            ->filter(static fn (Event $event): bool => str_contains((string) $event->command, 'invoices:expire-sending'));

        self::assertCount(1, $events);
        self::assertSame('* * * * *', $events->first()->expression);
    }
}
