<?php

declare(strict_types=1);

namespace App\Services\Booking;

use App\Actions\CalculateSurgePrice;
use App\Actions\CheckBookingEligibility;
use App\Events\BookingCancelled;
use App\Events\BookingConfirmed;
use App\Events\BookingRescheduled;
use App\Exceptions\CafeNotActiveException;
use App\Exceptions\CancellationTimeExpiredException;
use App\Exceptions\ExtendLimitException;
use App\Exceptions\SlotNotAvailableException;
use App\Models\Booking;
use App\Models\Table;
use App\Services\Payment\CommissionService;
use App\Services\Payment\RefundService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

readonly class BookingService
{
    public function __construct(
        private LockService $lockService,
        private AvailabilityService $availabilityService,
        private CommissionService $commissionService,
        private CheckBookingEligibility $checkEligibilityAction,
        private CalculateSurgePrice $calculateSurgePrice,
        private RefundService $refundService,
    ) {}

    private function checkEligibility(string $date, string $startTime): void
    {
        ($this->checkEligibilityAction)($date, $startTime);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, int $customerId): Booking
    {
        $this->checkEligibility($data['booking_date'], $data['start_time']);

        /** @var Table $table */
        $table = Table::findOrFail($data['table_id']);

        if (! $table->cafe->isActive()) {
            throw new CafeNotActiveException('Cafe tidak tersedia untuk pemesanan saat ini');
        }

        if (! $this->availabilityService->isWithinOperationalHours(
            $table->cafe,
            $data['booking_date'],
            $data['start_time'],
            $data['duration_minutes'],
        )) {
            throw new SlotNotAvailableException('Waktu booking di luar jam operasional cafe');
        }

        $duration = $data['duration_minutes'];
        $start = Carbon::parse($data['start_time']);
        $end = $start->copy()->addMinutes($duration);

        $price = $this->calculatePrice($table, $data, $duration);
        $commission = $this->commissionService->calculateBookingCommission($price);

        $booking = DB::transaction(function () use ($data, $customerId, $table, $start, $end, $duration, $price, $commission) {
            Table::whereKey($table->id)->lockForUpdate()->firstOrFail();

            if (! $this->availabilityService->isAvailable(
                $table->id,
                $data['booking_date'],
                $data['start_time'],
                $end->format('H:i'),
            )) {
                throw new SlotNotAvailableException;
            }

            if (! $this->lockService->acquire($table->id, $data['booking_date'], $data['start_time'])) {
                throw new SlotNotAvailableException('Meja sedang dikunci oleh pengguna lain');
            }

            $booking = Booking::create([
                'cafe_id' => $table->cafe_id,
                'table_id' => $table->id,
                'customer_id' => $customerId,
                'booking_rule_id' => $data['booking_rule_id'] ?? null,
                'booking_date' => $data['booking_date'],
                'start_time' => $start,
                'end_time' => $end,
                'duration_minutes' => $duration,
                'guest_count' => $data['guest_count'],
                'status' => 'pending',
                'table_price' => $price,
                'menu_subtotal' => 0,
                'total_price' => $price,
                'commission' => $commission,
                'cafe_receives' => $price - $commission,
                'payment_status' => 'unpaid',
                'booking_reference' => $this->generateReference(),
                'lock_expires_at' => Carbon::now()->addMinutes(15),
                'customer_notes' => $data['customer_notes'] ?? null,
            ]);

            return $booking;
        });

        return $booking;
    }

    public function confirmPayment(Booking $booking): void
    {
        if ($booking->status === 'confirmed' && $booking->payment_status === 'paid') {
            return;
        }

        $booking->update([
            'status' => 'confirmed',
            'payment_status' => 'paid',
        ]);

        $booking->menuOrders()->where('payment_status', 'unpaid')->update([
            'payment_status' => 'paid',
            'status' => 'confirmed',
        ]);

        $this->lockService->releaseForBooking($booking);

        BookingConfirmed::dispatch(
            $booking->id,
            $booking->customer_id,
            $booking->cafe_id,
            $booking->table_id,
            $booking->booking_reference,
        );
    }

    public function cancel(Booking $booking, string $cancelledBy, ?string $reason = null): void
    {
        if ($cancelledBy === 'customer' && $booking->cancellationDeadline()->isPast()) {
            throw new CancellationTimeExpiredException;
        }

        $booking->update([
            'status' => 'cancelled',
            'cancelled_by' => $cancelledBy,
            'cancellation_reason' => $reason,
        ]);

        $this->lockService->releaseForBooking($booking);

        if ($booking->payment_status === 'paid') {
            $this->refundPaidBooking($booking);
        }

        BookingCancelled::dispatch($booking->id, $cancelledBy, $reason);
    }

    private function refundPaidBooking(Booking $booking): void
    {
        $payment = $booking->payment;

        if ($payment === null || $payment->status !== 'success') {
            $payment = $booking->payments()->where('status', 'success')->latest('id')->first();
        }

        if ($payment === null) {
            return;
        }

        try {
            $this->refundService->ensureSystemRequest($payment, $booking, 'Booking dibatalkan');
            $this->refundService->processPendingSystemRefund($payment);
        } catch (Throwable $exception) {
            Log::error('Cancellation refund failed', [
                'booking_id' => $booking->id,
                'payment_id' => $payment->id,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $newSchedule
     */
    public function reschedule(Booking $booking, array $newSchedule): Booking
    {
        $this->checkEligibility($newSchedule['booking_date'], $newSchedule['start_time']);

        if (! $booking->cafe->isActive()) {
            throw new CafeNotActiveException('Cafe tidak tersedia untuk pemesanan saat ini');
        }

        if (! $this->availabilityService->isWithinOperationalHours(
            $booking->cafe,
            $newSchedule['booking_date'],
            $newSchedule['start_time'],
            $newSchedule['duration_minutes'],
        )) {
            throw new SlotNotAvailableException('Waktu booking di luar jam operasional cafe');
        }

        $oldDate = $booking->booking_date->format('Y-m-d');
        $oldStart = $booking->start_time->format('H:i');
        $end = Carbon::parse($newSchedule['start_time'])->addMinutes($newSchedule['duration_minutes']);

        DB::transaction(function () use ($booking, $newSchedule, $end) {
            Table::whereKey($booking->table_id)->lockForUpdate()->firstOrFail();

            if (! $this->availabilityService->isAvailable(
                $booking->table_id,
                $newSchedule['booking_date'],
                $newSchedule['start_time'],
                $end->format('H:i'),
                $booking->id,
            )) {
                throw new SlotNotAvailableException;
            }

            $booking->update([
                'booking_date' => $newSchedule['booking_date'],
                'start_time' => $newSchedule['start_time'],
                'end_time' => $end,
                'duration_minutes' => $newSchedule['duration_minutes'],
            ]);
        });

        BookingRescheduled::dispatch(
            $booking->id,
            $oldDate,
            $newSchedule['booking_date'],
            $oldStart,
            $newSchedule['start_time'],
        );

        return $booking;
    }

    public function extend(Booking $booking, int $additionalMinutes): Booking
    {
        $date = $booking->booking_date->format('Y-m-d');
        $startTime = $booking->start_time->format('H:i');
        $oldEnd = $booking->end_time->format('H:i');
        $newEnd = Carbon::parse($startTime)->addMinutes($booking->duration_minutes + $additionalMinutes);

        if (! $this->availabilityService->isWithinOperationalHours($booking->cafe, $date, $startTime, $booking->duration_minutes + $additionalMinutes)) {
            throw new SlotNotAvailableException('Waktu perpanjangan di luar jam operasional cafe');
        }

        return DB::transaction(function () use ($booking, $date, $oldEnd, $startTime, $newEnd, $additionalMinutes): Booking {
            $lockedBooking = Booking::whereKey($booking->id)->lockForUpdate()->firstOrFail();

            if ($lockedBooking->status !== 'confirmed') {
                throw new ExtendLimitException('Booking harus berstatus confirmed');
            }

            if ($lockedBooking->extend_count >= 3) {
                throw new ExtendLimitException('Batas perpanjangan tercapai (maks 3x)');
            }

            $totalDuration = $lockedBooking->duration_minutes + $additionalMinutes;

            if ($totalDuration > $lockedBooking->duration_minutes * 2) {
                throw new ExtendLimitException('Total durasi tidak boleh melebihi 2x durasi awal');
            }

            $newEnd = Carbon::parse($startTime)->addMinutes($totalDuration);

            if (! $this->availabilityService->isWithinOperationalHours($lockedBooking->cafe, $date, $startTime, $totalDuration)) {
                throw new SlotNotAvailableException('Waktu perpanjangan di luar jam operasional cafe');
            }

            if (! $this->availabilityService->isAvailable(
                $lockedBooking->table_id,
                $date,
                $oldEnd,
                $newEnd->format('H:i'),
                $lockedBooking->id,
            )) {
                throw new SlotNotAvailableException('Slot setelah booking sudah terisi');
            }

            $lockedBooking->update([
                'duration_minutes' => $totalDuration,
                'end_time' => $newEnd,
                'extend_count' => $lockedBooking->extend_count + 1,
            ]);

            return $lockedBooking;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function calculatePrice(Table $table, array $data, int $duration): float
    {
        $rule = $table->bookingRule;

        if (! $rule) {
            return 0;
        }

        return match ($rule->rule_type) {
            'fixed' => round((float) $rule->price),
            'custom' => round(($this->calculateSurgePrice)($rule, $data['booking_date'], $data['start_time'], $duration)),
            default => 0,
        };
    }

    private function generateReference(): string
    {
        return 'BKG-'.now()->format('Ymd').'-'.strtoupper(Str::random(5));
    }
}
