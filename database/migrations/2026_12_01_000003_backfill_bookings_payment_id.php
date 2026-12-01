<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('bookings')
            ->whereNull('payment_id')
            ->whereIn('payment_status', ['paid', 'refunded'])
            ->orderBy('id')
            ->chunkById(100, function ($bookings): void {
                foreach ($bookings as $booking) {
                    $paymentId = DB::table('payments')
                        ->where('payable_type', 'booking')
                        ->where('payable_id', (int) $booking->id)
                        ->where('status', 'success')
                        ->orderBy('id')
                        ->value('id');

                    if ($paymentId === null) {
                        continue;
                    }

                    DB::table('bookings')
                        ->where('id', (int) $booking->id)
                        ->update(['payment_id' => (int) $paymentId]);
                }
            });
    }

    public function down(): void
    {
        // Data backfill is intentionally not reverted.
    }
};
