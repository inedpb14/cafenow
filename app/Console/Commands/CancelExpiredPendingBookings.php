<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Events\BookingCancelled;
use App\Models\Booking;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class CancelExpiredPendingBookings extends Command
{
    protected $signature = 'bookings:cancel-expired-pending';

    protected $description = 'Cancel pending bookings where lock_expires_at has passed';

    public function handle(): int
    {
        $expiredIds = Booking::where('status', 'pending')
            ->where('payment_status', 'unpaid')
            ->where('lock_expires_at', '<', now())
            ->pluck('id');

        $cancelled = 0;

        foreach ($expiredIds as $id) {
            $booking = DB::transaction(function () use ($id): ?Booking {
                $booking = Booking::whereKey($id)->lockForUpdate()->first();

                if (
                    $booking === null
                    || $booking->status !== 'pending'
                    || $booking->payment_status !== 'unpaid'
                    || $booking->lock_expires_at === null
                    || ! $booking->lock_expires_at->isPast()
                ) {
                    return null;
                }

                $booking->update([
                    'status' => 'cancelled',
                    'cancelled_by' => 'system',
                    'cancellation_reason' => 'Pembayaran tidak diselesaikan dalam 15 menit',
                ]);

                return $booking;
            });

            if ($booking === null) {
                continue;
            }

            $cancelled++;
            BookingCancelled::dispatch($booking->id, 'system', 'Payment timeout');
        }

        $this->info("Cancelled {$cancelled} expired pending bookings.");

        return self::SUCCESS;
    }
}
