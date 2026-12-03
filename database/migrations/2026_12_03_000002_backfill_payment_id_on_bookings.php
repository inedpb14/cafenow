<?php

declare(strict_types=1);

use App\Models\Booking;
use App\Models\Payment;
use Illuminate\Database\Migrations\Migration;

/**
 * 05-P2-1: `bookings.payment_id` must point at the first successful payment so
 * refund rules and duplicate-settlement detection work for bookings paid before
 * that field was populated.
 */
return new class extends Migration
{
    public function up(): void
    {
        Payment::where('payable_type', 'booking')
            ->where('status', 'success')
            ->orderBy('id')
            ->get()
            ->groupBy('payable_id')
            ->each(function ($payments, $payableId): void {
                $first = $payments->sortBy('id')->first();

                Booking::where('id', $payableId)
                    ->whereNull('payment_id')
                    ->where('payment_status', 'paid')
                    ->update(['payment_id' => $first->id]);
            });
    }

    public function down(): void
    {
        // Data backfill cannot be safely reversed.
    }
};
