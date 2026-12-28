<?php

declare(strict_types=1);

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Invoices\Domain\Enums\StatusEnum;
use Modules\Invoices\Infrastructure\Persistence\Models\InvoiceModel;
use Ramsey\Uuid\Uuid;

/** @extends Factory<InvoiceModel> */
final class InvoiceModelFactory extends Factory
{
    protected $model = InvoiceModel::class;

    public function definition(): array
    {
        return [
            'id' => Uuid::uuid4()->toString(),
            'customer_name' => fake()->name(),
            'customer_email' => fake()->safeEmail(),
            'status' => StatusEnum::Draft->value,
        ];
    }

    public function sending(): self
    {
        return $this->attempted(StatusEnum::Sending);
    }

    public function sentToClient(): self
    {
        return $this->attempted(StatusEnum::SentToClient);
    }

    private function attempted(StatusEnum $status): self
    {
        return $this->state(fn (): array => [
            'status' => $status->value,
            'delivery_id' => Uuid::uuid4()->toString(),
            'sending_started_at' => now(),
        ]);
    }

    public function withProductLines(int $count = 1, array $attributes = []): self
    {
        return $this->has(ProductLineModelFactory::new()->count($count)->state($attributes), 'productLines');
    }
}
