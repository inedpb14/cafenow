<?php

declare(strict_types=1);

namespace Tests\Feature\Analytics;

use App\Models\Booking;
use App\Models\Cafe;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class OwnerAnalyticsRefundTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_revenue_excludes_refunded_bookings(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $cafe = Cafe::factory()->create(['owner_id' => $owner->id]);

        Booking::factory()->create([
            'cafe_id' => $cafe->id,
            'booking_date' => today()->format('Y-m-d'),
            'status' => 'completed',
            'payment_status' => 'paid',
            'total_price' => 100000,
            'commission' => 10000,
            'cafe_receives' => 90000,
        ]);

        Booking::factory()->create([
            'cafe_id' => $cafe->id,
            'booking_date' => today()->format('Y-m-d'),
            'status' => 'completed',
            'payment_status' => 'refunded',
            'total_price' => 999000,
            'commission' => 99900,
            'cafe_receives' => 899100,
        ]);

        $this->actingAs($owner)
            ->getJson('/api/owner/analytics/dashboard')
            ->assertOk()
            ->assertJsonPath('data.today_revenue', 90000);

        $this->actingAs($owner)
            ->getJson('/api/owner/analytics/revenue?period=monthly&from='.today()->format('Y-m-d').'&to='.today()->addDay()->format('Y-m-d'))
            ->assertOk()
            ->assertJsonPath('data.'.today()->format('Y-m').'.total_price', 100000)
            ->assertJsonPath('data.'.today()->format('Y-m').'.commission', 10000)
            ->assertJsonPath('data.'.today()->format('Y-m').'.cafe_receives', 90000)
            ->assertJsonPath('data.'.today()->format('Y-m').'.count', 1);
    }
}
