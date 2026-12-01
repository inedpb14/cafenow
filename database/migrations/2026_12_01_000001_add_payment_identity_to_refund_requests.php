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
        Schema::table('refund_requests', function (Blueprint $table): void {
            $table->foreignId('payment_id')->nullable()->after('booking_id')->constrained('payments')->nullOnDelete();
            $table->string('gateway_refund_id')->nullable()->after('status');
            $table->timestamp('refund_requested_at')->nullable()->after('gateway_refund_id');
        });

        DB::table('refund_requests')
            ->whereNull('payment_id')
            ->orderBy('id')
            ->chunkById(100, function ($refunds): void {
                foreach ($refunds as $refund) {
                    $paymentId = DB::table('payments')
                        ->where('payable_type', 'booking')
                        ->where('payable_id', (int) $refund->booking_id)
                        ->where('status', 'success')
                        ->orderByDesc('id')
                        ->value('id');

                    if ($paymentId === null) {
                        continue;
                    }

                    $alreadyUsed = DB::table('refund_requests')
                        ->where('payment_id', (int) $paymentId)
                        ->exists();

                    if ($alreadyUsed) {
                        continue;
                    }

                    DB::table('refund_requests')
                        ->where('id', (int) $refund->id)
                        ->update(['payment_id' => (int) $paymentId]);
                }
            });

        Schema::table('refund_requests', function (Blueprint $table): void {
            $table->unique('payment_id');
        });
    }

    public function down(): void
    {
        Schema::table('refund_requests', function (Blueprint $table): void {
            $table->dropUnique(['payment_id']);
            $table->dropConstrainedForeignId('payment_id');
            $table->dropColumn(['gateway_refund_id', 'refund_requested_at']);
        });
    }
};
