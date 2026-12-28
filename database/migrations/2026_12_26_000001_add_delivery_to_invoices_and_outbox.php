<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', static function (Blueprint $table): void {
            $table->uuid('delivery_id')->nullable()->unique();
            $table->timestamp('sending_started_at')->nullable();
            $table->timestamp('handover_started_at')->nullable();
            $table->index(['status', 'sending_started_at']);
        });

        Schema::table('invoice_outbox', static function (Blueprint $table): void {
            $table->uuid('delivery_id')->nullable();
        });

        DB::table('invoices')->where('status', 'sending')->update([
            'delivery_id' => DB::raw('id'),
            'sending_started_at' => DB::raw('COALESCE(updated_at, CURRENT_TIMESTAMP)'),
        ]);
        DB::table('invoice_outbox')->update(['delivery_id' => DB::raw('invoice_id')]);

        Schema::table('invoice_outbox', static function (Blueprint $table): void {
            $table->uuid('delivery_id')->nullable(false)->change();
        });
    }

    public function down(): void
    {
        Schema::table('invoice_outbox', static function (Blueprint $table): void {
            $table->dropColumn('delivery_id');
        });

        Schema::table('invoices', static function (Blueprint $table): void {
            $table->dropIndex(['status', 'sending_started_at']);
            $table->dropUnique(['delivery_id']);
            $table->dropColumn(['delivery_id', 'sending_started_at', 'handover_started_at']);
        });
    }
};
