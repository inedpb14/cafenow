<?php

declare(strict_types=1);

namespace Tests\Feature\Booking;

use App\Exceptions\SlotNotAvailableException;
use App\Models\Booking;
use App\Models\BookingRule;
use App\Models\Cafe;
use App\Models\Table;
use App\Models\User;
use App\Services\Booking\AvailabilityService;
use App\Services\Booking\BookingService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class BookingOverlapTest extends TestCase
{
    use RefreshDatabase;

    private BookingService $service;

    private User $customer;

    private Cafe $cafe;

    private Table $table;

    private BookingRule $rule;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = $this->app->make(BookingService::class);
        $this->customer = User::factory()->create(['role' => 'customer']);
        $owner = User::factory()->create(['role' => 'owner']);
        $this->cafe = Cafe::factory()->create(['owner_id' => $owner->id, 'approval_status' => 'active']);
        $this->table = Table::factory()->create(['cafe_id' => $this->cafe->id]);
        $this->rule = BookingRule::factory()->create(['table_id' => $this->table->id]);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(string $startTime, int $durationMinutes): array
    {
        return [
            'table_id' => $this->table->id,
            'booking_rule_id' => $this->rule->id,
            'booking_date' => today()->addWeek()->format('Y-m-d'),
            'start_time' => $startTime,
            'duration_minutes' => $durationMinutes,
            'guest_count' => 2,
        ];
    }

    public function test_overlap_with_pending_booking_is_rejected(): void
    {
        $this->service->create($this->payload('10:00', 120), $this->customer->id);

        $this->expectException(SlotNotAvailableException::class);

        $this->service->create($this->payload('10:30', 60), $this->customer->id);
    }

    public function test_overlap_with_confirmed_booking_is_rejected(): void
    {
        Booking::factory()->create([
            'customer_id' => $this->customer->id,
            'cafe_id' => $this->cafe->id,
            'table_id' => $this->table->id,
            'booking_date' => today()->addWeek()->format('Y-m-d'),
            'start_time' => '10:00',
            'end_time' => '12:00',
            'status' => 'confirmed',
        ]);

        $this->expectException(SlotNotAvailableException::class);

        $this->service->create($this->payload('10:30', 60), $this->customer->id);
    }

    public function test_adjacent_booking_is_allowed(): void
    {
        Booking::factory()->create([
            'customer_id' => $this->customer->id,
            'cafe_id' => $this->cafe->id,
            'table_id' => $this->table->id,
            'booking_date' => today()->addWeek()->format('Y-m-d'),
            'start_time' => '10:00',
            'end_time' => '12:00',
            'status' => 'confirmed',
        ]);

        $this->service->create($this->payload('12:00', 60), $this->customer->id);

        $this->assertDatabaseCount('bookings', 2);
    }

    public function test_slots_mark_every_overlapping_interval_as_booked(): void
    {
        $date = today()->addWeek()->format('Y-m-d');

        Booking::factory()->create([
            'customer_id' => $this->customer->id,
            'cafe_id' => $this->cafe->id,
            'table_id' => $this->table->id,
            'booking_date' => $date,
            'start_time' => '10:00',
            'end_time' => '11:30',
            'status' => 'confirmed',
        ]);

        $day = strtolower(Carbon::parse($date)->format('D'));
        $slots = $this->app->make(AvailabilityService::class)->getSlots(
            $this->table->id,
            $date,
            $this->cafe->id,
            [$day => [['open' => '08:00', 'close' => '22:00']]],
        )->keyBy('time');

        $this->assertSame('booked', $slots['10:00']['status']);
        $this->assertSame('booked', $slots['10:30']['status']);
        $this->assertSame('booked', $slots['11:00']['status']);
        $this->assertSame('available', $slots['11:30']['status']);
    }

    public function test_reschedule_into_another_booking_is_rejected(): void
    {
        $date = today()->addWeek()->format('Y-m-d');

        Booking::factory()->create([
            'customer_id' => $this->customer->id,
            'cafe_id' => $this->cafe->id,
            'table_id' => $this->table->id,
            'booking_date' => $date,
            'start_time' => '10:00',
            'end_time' => '12:00',
            'status' => 'confirmed',
        ]);

        $booking = Booking::factory()->create([
            'customer_id' => $this->customer->id,
            'cafe_id' => $this->cafe->id,
            'table_id' => $this->table->id,
            'booking_date' => $date,
            'start_time' => '13:00',
            'end_time' => '14:00',
            'status' => 'confirmed',
        ]);

        $this->expectException(SlotNotAvailableException::class);

        $this->service->reschedule($booking, [
            'booking_date' => $date,
            'start_time' => '11:00',
            'duration_minutes' => 60,
        ]);
    }

    public function test_reschedule_overlapping_its_own_old_slot_is_allowed(): void
    {
        $date = today()->addWeek()->format('Y-m-d');

        $booking = Booking::factory()->create([
            'customer_id' => $this->customer->id,
            'cafe_id' => $this->cafe->id,
            'table_id' => $this->table->id,
            'booking_date' => $date,
            'start_time' => '10:00',
            'end_time' => '12:00',
            'status' => 'confirmed',
        ]);

        $this->service->reschedule($booking, [
            'booking_date' => $date,
            'start_time' => '10:30',
            'duration_minutes' => 60,
        ]);

        $this->assertSame('10:30', $booking->fresh()->start_time->format('H:i'));
    }
}
