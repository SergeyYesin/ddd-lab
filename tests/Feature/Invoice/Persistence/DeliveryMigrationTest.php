<?php

declare(strict_types=1);

namespace Tests\Feature\Invoice\Persistence;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;
use Tests\TestCase;

final class DeliveryMigrationTest extends TestCase
{
    public function test_backfills_invoices_already_sending_and_pending_outbox(): void
    {
        $migration = require database_path('migrations/2026_12_26_000001_add_delivery_to_invoices_and_outbox.php');
        $migration->down();
        $sending = $this->insertInvoice('sending');
        $draft = $this->insertInvoice('draft');
        DB::table('invoice_outbox')->insert([
            'id' => Uuid::uuid7()->toString(),
            'type' => 'invoice.sending_started',
            'invoice_id' => $sending,
            'created_at' => '2026-01-01 12:00:00',
        ]);

        $migration->up();

        $this->assertDatabaseHas('invoices', ['id' => $sending, 'delivery_id' => $sending, 'sending_started_at' => '2026-01-01 12:00:00']);
        $this->assertDatabaseHas('invoices', ['id' => $draft, 'delivery_id' => null, 'sending_started_at' => null]);
        $this->assertDatabaseHas('invoice_outbox', ['invoice_id' => $sending, 'delivery_id' => $sending]);
    }

    public function test_outbox_rejects_message_without_delivery_id(): void
    {
        $invoice = $this->insertInvoice('sending');

        $this->expectException(QueryException::class);

        DB::table('invoice_outbox')->insert([
            'id' => Uuid::uuid7()->toString(),
            'type' => 'invoice.sending_started',
            'invoice_id' => $invoice,
            'created_at' => '2026-01-01 12:00:00',
        ]);
    }

    private function insertInvoice(string $status): string
    {
        $id = Uuid::uuid4()->toString();
        DB::table('invoices')->insert([
            'id' => $id,
            'customer_name' => 'Jane Doe',
            'customer_email' => 'jane@example.com',
            'status' => $status,
            'updated_at' => '2026-01-01 12:00:00',
        ]);

        return $id;
    }
}
