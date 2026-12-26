<?php

declare(strict_types=1);

namespace Tests\Feature\Invoice;

use Illuminate\Testing\TestResponse;
use Modules\Invoices\Application\Services\InvoiceService;
use Modules\Invoices\Domain\ValueObjects\DeliveryId;
use Modules\Invoices\Infrastructure\Persistence\Models\InvoiceModel;
use Ramsey\Uuid\Uuid;
use Tests\TestCase;

final class DeliveryFlowTest extends TestCase
{
    public function test_invoice_goes_from_creation_to_sent_to_client_through_real_modules(): void
    {
        $id = $this->postJson(route('invoices.store'), [
            'customer_name' => 'Jane Doe',
            'customer_email' => 'jane@example.com',
            'product_lines' => [['name' => 'Widget', 'quantity' => 2, 'unit_price' => 100]],
        ])->assertCreated()->json('data.id');

        $this->postJson(route('invoices.send', $id))->assertAccepted();
        $this->artisan('invoices:relay-outbox')->expectsOutputToContain('Relayed 1')->assertSuccessful();
        $this->deliver($this->deliveryOf($id))->assertNoContent();

        $this->getJson(route('invoices.show', $id))
            ->assertJsonPath('data.status', 'sent-to-client')
            ->assertJsonPath('data.total_price', 200);
        $this->assertDatabaseMissing('invoice_outbox', ['dispatched_at' => null]);
    }

    public function test_repeated_delivered_webhook_keeps_sent_to_client(): void
    {
        $id = $this->createInvoice();
        $this->postJson(route('invoices.send', $id))
            ->assertAccepted();

        $this->deliver($this->deliveryOf($id))->assertNoContent();
        $this->deliver($this->deliveryOf($id))->assertNoContent();

        $this->getJson(route('invoices.show', $id))
            ->assertJsonPath('data.status', 'sent-to-client');
    }

    public function test_delivered_webhook_for_unknown_resource_is_ignored(): void
    {
        $this->deliver(Uuid::uuid4()->toString())
            ->assertNoContent();

        $this->assertDatabaseCount('invoices', 0);
    }

    public function test_late_webhook_of_earlier_attempt_does_not_complete_new_attempt(): void
    {
        $id = $this->createInvoice();
        $this->postJson(route('invoices.send', $id))->assertAccepted();
        $earlier = $this->deliveryOf($id);
        $this->app->make(InvoiceService::class)->abandonSending(DeliveryId::fromString($earlier), null);
        $this->postJson(route('invoices.send', $id))->assertAccepted();

        $this->deliver($earlier)->assertNoContent();
        $this->assertDatabaseHas('invoices', ['id' => $id, 'status' => 'sending']);

        $this->deliver($this->deliveryOf($id))->assertNoContent();
        $this->assertDatabaseHas('invoices', ['id' => $id, 'status' => 'sent-to-client']);
    }

    private function deliveryOf(string $id): string
    {
        return InvoiceModel::query()->findOrFail($id)->delivery_id;
    }

    private function deliver(string $id): TestResponse
    {
        return $this->getJson(route('notification.hook', ['action' => 'delivered', 'reference' => $id]));
    }

    private function createInvoice(): string
    {
        return InvoiceModel::factory()->withProductLines()->create()->id;
    }
}
