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

final class BookingOverlapEdgeTest extends TestCase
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

    private function booking(string $startTime, string $endTime, int $duration = 60): Booking
    {
        return Booking::factory()->create([
            'customer_id' => $this->customer->id,
            'cafe_id' => $this->cafe->id,
            'table_id' => $this->table->id,
            'booking_date' => today()->addWeek()->format('Y-m-d'),
            'start_time' => $startTime,
            'end_time' => $endTime,
            'duration_minutes' => $duration,
            'status' => 'confirmed',
        ]);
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

    public function test_extend_into_next_booking_is_rejected(): void
    {
        $booking = $this->booking('10:00', '12:00', 120);
        $this->booking('12:30', '13:30');
        $this->actingAs($this->customer);

        $this->postJson("/api/bookings/{$booking->id}/extend", ['additional_minutes' => 60])
            ->assertStatus(409);

        $this->assertSame('12:00', $booking->fresh()->end_time->format('H:i'));
        $this->assertSame(0, $booking->fresh()->extend_count);
    }

    public function test_booking_crossing_midnight_is_rejected(): void
    {
        $this->expectException(SlotNotAvailableException::class);

        $this->service->create($this->payload('23:00', 120), $this->customer->id);
    }

    public function test_extend_rejected_when_limit_reached(): void
    {
        $booking = $this->booking('10:00', '12:00', 60);
        $booking->forceFill(['extend_count' => 3])->save();

        $this->actingAs($this->customer)
            ->postJson("/api/bookings/{$booking->id}/extend", ['additional_minutes' => 30])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'EXTEND_LIMIT');

        $this->assertSame(3, $booking->fresh()->extend_count);
    }

    public function test_extend_rejected_when_doubling_duration(): void
    {
        $booking = $this->booking('10:00', '12:00', 60);

        $this->actingAs($this->customer)
            ->postJson("/api/bookings/{$booking->id}/extend", ['additional_minutes' => 120])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'EXTEND_LIMIT');

        $this->assertSame('12:00', $booking->fresh()->end_time->format('H:i'));
        $this->assertSame(60, $booking->fresh()->duration_minutes);
        $this->assertSame(0, $booking->fresh()->extend_count);
    }

    public function test_extend_updates_end_time_and_blocks_overlap(): void
    {
        $booking = $this->booking('10:00', '12:00', 120);
        $this->actingAs($this->customer);

        $this->postJson("/api/bookings/{$booking->id}/extend", ['additional_minutes' => 60])
            ->assertOk();

        $this->assertSame('13:00', $booking->fresh()->end_time->format('H:i'));
        $this->assertSame(180, $booking->fresh()->duration_minutes);
        $this->assertSame(1, $booking->fresh()->extend_count);

        $this->expectException(SlotNotAvailableException::class);

        $this->service->create($this->payload('12:30', 60), $this->customer->id);
    }

    public function test_operational_hours_reject_wrapped_end_time(): void
    {
        $date = today()->addWeek()->format('Y-m-d');
        $day = strtolower(Carbon::parse($date)->format('D'));
        $this->cafe->update([
            'operational_hours' => [$day => [['open' => '08:00', 'close' => '22:00']]],
        ]);

        $this->assertFalse(
            $this->app->make(AvailabilityService::class)
                ->isWithinOperationalHours($this->cafe, $date, '22:00', 120),
        );
    }

    public function test_wrapped_interval_is_rejected_without_operational_hours(): void
    {
        $this->cafe->update(['operational_hours' => []]);
        $date = today()->addWeek()->format('Y-m-d');

        $this->assertFalse(
            $this->app->make(AvailabilityService::class)
                ->isAvailable($this->table->id, $date, '23:00', '01:00'),
        );
    }
}
