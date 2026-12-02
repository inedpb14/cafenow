<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('processed_webhook_events', function (Blueprint $table): void {
            $table->id();
            $table->string('order_id', 100);
            $table->string('transaction_id', 100)->default('');
            $table->string('transaction_status', 50)->default('');
            $table->string('fraud_status', 50)->default('');
            $table->string('refund_key', 100)->default('');
            $table->string('refund_amount', 50)->default('');
            $table->timestamp('processed_at');
            $table->index('processed_at');
            $table->unique(
                ['order_id', 'transaction_id', 'transaction_status', 'fraud_status', 'refund_key', 'refund_amount'],
                'processed_webhook_events_unique',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('processed_webhook_events');
    }
};
