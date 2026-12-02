<?php

declare(strict_types=1);

namespace App\Services\Booking;

use App\Models\Booking;
use App\Models\Cafe;
use Carbon\Carbon;
use Illuminate\Support\Collection;

readonly class AvailabilityService
{
    public function __construct(
        private LockService $lockService,
    ) {}

    /**
     * True when start+end time fall within the cafe's operational hours
     * for that date. Cafes without hours defined are unrestricted.
     */
    public function isWithinOperationalHours(Cafe $cafe, string $date, string $startTime, int $durationMinutes): bool
    {
        $hours = $cafe->operational_hours ?? [];

        if (empty($hours)) {
            return true;
        }

        $day = strtolower(Carbon::parse($date)->format('D'));
        $entry = $hours[$day][0] ?? null;

        if (empty($entry)) {
            return false;
        }

        $open = $entry['open'] ?? '08:00';
        $close = $entry['close'] ?? '22:00';

        $start = Carbon::parse($date.' '.$startTime);
        $end = $start->copy()->addMinutes($durationMinutes);
        $openAt = Carbon::parse($date.' '.$open);
        $closeAt = Carbon::parse($date.' '.$close);

        return $start->greaterThanOrEqualTo($openAt) && $end->lessThanOrEqualTo($closeAt);
    }

    public function isAvailable(
        int $tableId,
        string $date,
        string $startTime,
        string $endTime,
        ?int $ignoreBookingId = null,
    ): bool {
        // shortcut: cache lock is only an early-reject hint; the DB overlap check under the table row lock is the truth.
        if ($this->lockService->isLocked($tableId, $date, $startTime)) {
            return false;
        }

        $start = Carbon::parse($startTime);
        $end = Carbon::parse($endTime);

        // Time-only columns cannot represent a booking that crosses midnight.
        if ($end->lessThanOrEqualTo($start)) {
            return false;
        }

        return ! Booking::where('table_id', $tableId)
            ->whereDate('booking_date', $date)
            ->whereIn('status', ['confirmed', 'pending', 'no_show'])
            ->whereTime('start_time', '<', $end->format('H:i:s'))
            ->whereTime('end_time', '>', $start->format('H:i:s'))
            ->when($ignoreBookingId !== null, fn ($query) => $query->whereKeyNot($ignoreBookingId))
            ->exists();
    }

    /**
     * @param  array<string, array<int, array{open: string, close: string}>>|null  $operationalHours
     * @return Collection<int, array{time: string, status: string}>
     */
    public function getSlots(int $tableId, string $date, int $cafeId, ?array $operationalHours = null): Collection
    {
        $day = strtolower(Carbon::parse($date)->format('D'));
        $hours = $operationalHours[$day] ?? null;

        if (empty($hours)) {
            return collect();
        }

        $open = $hours[0]['open'] ?? '08:00';
        $close = $hours[0]['close'] ?? '22:00';

        $bookings = Booking::where('table_id', $tableId)
            ->whereDate('booking_date', $date)
            ->whereIn('status', ['confirmed', 'pending', 'no_show'])
            ->get();

        $slots = collect();
        $start = Carbon::parse($date.' '.$open);
        $end = Carbon::parse($date.' '.$close);

        while ($start < $end) {
            $time = $start->format('H:i');
            $slotStart = $start->hour * 60 + $start->minute;
            $slotEnd = $slotStart + 30;
            $status = match (true) {
                $this->lockService->isLocked($tableId, $date, $time) => 'locked',
                $bookings->contains(function (Booking $booking) use ($slotStart, $slotEnd): bool {
                    $bookingStart = $booking->start_time->hour * 60 + $booking->start_time->minute;
                    $bookingEnd = $booking->end_time->hour * 60 + $booking->end_time->minute;

                    return $bookingStart < $slotEnd && $bookingEnd > $slotStart;
                }) => 'booked',
                $start->isPast() => 'unavailable',
                default => 'available',
            };

            $slots->push(['time' => $time, 'status' => $status]);
            $start->addMinutes(30);
        }

        return $slots;
    }
}
