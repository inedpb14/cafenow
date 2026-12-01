<?php

declare(strict_types=1);

namespace Tests\Feature\Payment;

use App\Models\Booking;
use App\Models\BookingRule;
use App\Models\Cafe;
use App\Models\Payment;
use App\Models\Table;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class SimulatePaymentStagesTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;

    private Booking $booking;

    private Payment $payment;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.midtrans.server_key' => '',
            'services.midtrans.merchant_id' => '',
            'services.midtrans.client_key' => '',
        ]);

        $owner = User::factory()->create(['role' => 'owner']);
        $this->customer = User::factory()->create(['role' => 'customer']);
        $cafe = Cafe::factory()->create([
            'owner_id' => $owner->id,
            'approval_status' => 'active',
        ]);
        $table = Table::factory()->create(['cafe_id' => $cafe->id]);
        BookingRule::factory()->create([
            'table_id' => $table->id,
            'rule_type' => 'fixed',
            'duration_minutes' => 120,
            'price' => 50000,
        ]);

        $this->booking = Booking::factory()->create([
            'customer_id' => $this->customer->id,
            'cafe_id' => $cafe->id,
            'table_id' => $table->id,
            'status' => 'pending',
            'payment_status' => 'unpaid',
            'lock_expires_at' => now()->addMinutes(15),
        ]);

        $this->payment = Payment::create([
            'payable_type' => 'booking',
            'payable_id' => $this->booking->id,
            'amount' => $this->booking->total_price,
            'status' => 'pending',
            'midtrans_order_id' => 'ORDER-STAGE-1',
        ]);
    }

    public function test_simulate_page_exposes_booking_reference_and_expiry(): void
    {
        $this->actingAs($this->customer)
            ->get(route('payments.simulate', $this->payment->midtrans_order_id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('payments/simulate')
                ->where('payment.order_id', 'ORDER-STAGE-1')
                ->where('payment.amount', 50000)
                ->where('payment.booking_reference', $this->booking->booking_reference)
                ->where('payment.expires_at', $this->booking->lock_expires_at?->toIso8601String()));
    }

    /**
     * @return array<string, array{string, string|null, string|null}>
     */
    public static function methodProvider(): array
    {
        return [
            'qris' => ['qris', null, null],
            'virtual account' => ['va', 'bca', 'bca'],
            'e-wallet' => ['ewallet', 'gopay', 'gopay'],
        ];
    }

    #[DataProvider('methodProvider')]
    public function test_each_simulated_method_settles_the_booking_and_stores_the_channel(
        string $method,
        ?string $channel,
        ?string $expectedChannel,
    ): void {
        $payload = ['method' => $method];

        if ($channel !== null) {
            $payload['channel'] = $channel;
        }

        $this->actingAs($this->customer)
            ->post(route('payments.simulate.pay', $this->payment->midtrans_order_id), $payload)
            ->assertRedirect(route('customer.bookings.detail', $this->booking->id))
            ->assertSessionHas('success');

        $this->booking->refresh();
        $this->payment->refresh();

        $this->assertSame('confirmed', $this->booking->status);
        $this->assertSame('paid', $this->booking->payment_status);
        $this->assertSame('success', $this->payment->status);
        $this->assertSame($method, $this->payment->payment_method);
        $this->assertSame($expectedChannel, $this->payment->payment_channel);
    }

    public function test_invalid_method_is_rejected_without_settling(): void
    {
        $this->actingAs($this->customer)
            ->post(route('payments.simulate.pay', $this->payment->midtrans_order_id), ['method' => 'bitcoin'])
            ->assertSessionHasErrors('method');

        $this->assertSame('pending', $this->payment->fresh()->status);
        $this->assertSame('pending', $this->booking->fresh()->status);
    }

    public function test_virtual_account_requires_a_channel(): void
    {
        $this->actingAs($this->customer)
            ->post(route('payments.simulate.pay', $this->payment->midtrans_order_id), ['method' => 'va'])
            ->assertSessionHasErrors('channel');

        $this->assertSame('pending', $this->payment->fresh()->status);
    }

    public function test_channel_must_match_the_selected_method(): void
    {
        $this->actingAs($this->customer)
            ->post(route('payments.simulate.pay', $this->payment->midtrans_order_id), [
                'method' => 'va',
                'channel' => 'gopay',
            ])
            ->assertSessionHasErrors('channel');

        $this->assertSame('pending', $this->payment->fresh()->status);
    }

    public function test_cancelled_booking_cannot_be_paid_or_reopened(): void
    {
        $this->booking->update(['status' => 'cancelled']);

        $this->actingAs($this->customer)
            ->get(route('payments.simulate', $this->payment->midtrans_order_id))
            ->assertRedirect(route('customer.bookings.detail', $this->booking->id))
            ->assertSessionHas('error');

        $this->actingAs($this->customer)
            ->post(route('payments.simulate.pay', $this->payment->midtrans_order_id), ['method' => 'qris'])
            ->assertRedirect(route('customer.bookings.detail', $this->booking->id))
            ->assertSessionHas('error');

        $this->assertSame('cancelled', $this->booking->fresh()->status);
        $this->assertSame('failed', $this->payment->fresh()->status);
        $this->assertNull($this->payment->fresh()->paid_at);
    }

    public function test_expired_booking_cannot_be_paid(): void
    {
        $this->booking->update(['lock_expires_at' => now()->subMinute()]);

        $this->actingAs($this->customer)
            ->post(route('payments.simulate.pay', $this->payment->midtrans_order_id), ['method' => 'qris'])
            ->assertRedirect(route('customer.bookings.detail', $this->booking->id))
            ->assertSessionHas('error');

        $this->assertSame('pending', $this->booking->fresh()->status);
        $this->assertSame('pending', $this->payment->fresh()->status);
    }

    public function test_production_with_empty_server_key_returns_503_instead_of_dummy_simulation(): void
    {
        $this->app['env'] = 'production';
        config(['services.midtrans.server_key' => '']);

        $this->actingAs($this->customer)
            ->get(route('payments.simulate', $this->payment->midtrans_order_id))
            ->assertStatus(503);

        $this->assertSame('pending', $this->payment->fresh()->status);
    }

    public function test_simulation_routes_are_not_available_when_server_key_is_set(): void
    {
        config(['services.midtrans.server_key' => 'SB-Mid-server-testkey']);

        $this->actingAs($this->customer)
            ->get(route('payments.simulate', $this->payment->midtrans_order_id))
            ->assertNotFound();

        $this->actingAs($this->customer)
            ->post(route('payments.simulate.pay', $this->payment->midtrans_order_id), ['method' => 'qris'])
            ->assertNotFound();

        $this->assertSame('pending', $this->payment->fresh()->status);
    }
}
