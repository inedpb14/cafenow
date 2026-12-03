<?php

declare(strict_types=1);

use App\Models\Booking;
use Illuminate\Database\Migrations\Migration;

/**
 * Legacy rows (created before the overlap fix) may have `end_time` that is
 * NULL or not after `start_time`, which breaks overlap and slot checks.
 * Recompute them from `start_time` + `duration_minutes`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Booking::whereNull('end_time')
            ->orWhereColumn('end_time', '<=', 'start_time')
            ->each(function (Booking $booking): void {
                $booking->end_time = $booking->start_time->copy()->addMinutes((int) $booking->duration_minutes);
                $booking->saveQuietly();
            });
    }

    public function down(): void
    {
        // Data backfill cannot be safely reversed.
    }
};
