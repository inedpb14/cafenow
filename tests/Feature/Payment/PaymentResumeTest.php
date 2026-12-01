<?php

declare(strict_types=1);

namespace Tests\Feature\Payment;

use App\Models\Booking;
use App\Models\BookingRule;
use App\Models\Cafe;
use App\Models\Payment;
use App\Models\Table;
use App\Models\User;
use App\Services\Payment\PaymentGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

final class PaymentResumeTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;

    private User $otherCustomer;

    private Cafe $cafe;

    private Table $table;

    private Booking $booking;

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
        $this->otherCustomer = User::factory()->create(['role' => 'customer']);
        $this->cafe = Cafe::factory()->create([
            'owner_id' => $owner->id,
            'approval_status' => 'active',
        ]);
        $this->table = Table::factory()->create(['cafe_id' => $this->cafe->id]);
        BookingRule::factory()->create([
            'table_id' => $this->table->id,
            'rule_type' => 'fixed',
            'duration_minutes' => 120,
            'price' => 25000,
        ]);

        $this->booking = Booking::factory()->create([
            'customer_id' => $this->customer->id,
            'cafe_id' => $this->cafe->id,
            'table_id' => $this->table->id,
            'status' => 'pending',
            'payment_status' => 'unpaid',
        ]);
    }

    public function test_resume_pending_booking_reuses_pending_payment_and_redirects_to_simulate(): void
    {
        $payment = Payment::create([
            'payable_type' => 'booking',
            'payable_id' => $this->booking->id,
            'amount' => $this->booking->total_price,
            'status' => 'pending',
            'midtrans_order_id' => 'ORDER-ABCDEF',
            'snap_redirect_url' => '/payments/ORDER-ABCDEF/simulate',
        ]);

        $this->actingAs($this->customer);

        $response = $this->post(route('payments.resume', $this->booking));

        $response->assertRedirect('/payments/ORDER-ABCDEF/simulate');
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'status' => 'pending']);
    }

    public function test_resume_free_booking_confirms_without_payment(): void
    {
        $this->booking->update([
            'table_price' => 0,
            'total_price' => 0,
            'lock_expires_at' => now()->addMinutes(10),
        ]);

        Payment::create([
            'payable_type' => 'booking',
            'payable_id' => $this->booking->id,
            'amount' => 0,
            'status' => 'pending',
            'midtrans_order_id' => 'ORDER-FREE',
        ]);

        $this->mock(PaymentGateway::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('createTransaction');
        });

        $this->actingAs($this->customer);

        $response = $this->post(route('payments.resume', $this->booking));

        $response->assertRedirect(route('customer.bookings.detail', $this->booking->id));
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseHas('bookings', [
            'id' => $this->booking->id,
            'status' => 'confirmed',
            'payment_status' => 'paid',
        ]);
    }

    public function test_inertia_resume_hands_external_snap_url_to_client(): void
    {
        $payment = Payment::create([
            'payable_type' => 'booking',
            'payable_id' => $this->booking->id,
            'amount' => $this->booking->total_price,
            'status' => 'pending',
            'midtrans_order_id' => 'ORDER-INERTIA',
            'snap_redirect_url' => 'https://app.snap.midtrans.com/v2/ORDER-INERTIA',
        ]);

        $this->actingAs($this->customer);

        $response = $this->withHeaders(['X-Inertia' => 'true'])
            ->post(route('payments.resume', $this->booking));

        $response->assertHeader('X-Inertia-Location', 'https://app.snap.midtrans.com/v2/ORDER-INERTIA');
    }

    public function test_resume_creates_fresh_payment_when_none_pending_exists(): void
    {
        $this->actingAs($this->customer);

        $response = $this->post(route('payments.resume', $this->booking));

        $response->assertRedirect();
        $this->assertStringContainsString('/payments/', $response->headers->get('Location'));
        $payment = Payment::where('payable_id', $this->booking->id)->firstOrFail();
        $this->assertSame('pending', $payment->status);
    }

    public function test_resume_with_less_than_two_minutes_left_rejects_with_specific_message(): void
    {
        $this->booking->update(['lock_expires_at' => now()->addMinute()]);

        $this->actingAs($this->customer);

        $response = $this->post(route('payments.resume', $this->booking));

        $response->assertRedirect(route('customer.bookings.detail', $this->booking->id));
        $response->assertSessionHas(
            'error',
            'Waktu pembayaran hampir habis (< 2 menit). Silakan tunggu hingga kedaluwarsa untuk membuat booking baru.',
        );
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_resume_with_active_snap_link_ignores_two_minute_window(): void
    {
        $payment = Payment::create([
            'payable_type' => 'booking',
            'payable_id' => $this->booking->id,
            'amount' => $this->booking->total_price,
            'status' => 'pending',
            'midtrans_order_id' => 'ORDER-NEAR-EXPIRY',
            'snap_redirect_url' => '/payments/ORDER-NEAR-EXPIRY/simulate',
        ]);
        $this->booking->update(['lock_expires_at' => now()->addMinute()]);

        $this->actingAs($this->customer);

        $response = $this->post(route('payments.resume', $this->booking));

        $response->assertRedirect('/payments/ORDER-NEAR-EXPIRY/simulate');
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'status' => 'pending']);
    }

    public function test_resume_passes_remaining_lock_minutes_to_snap(): void
    {
        $captured = null;

        $this->mock(PaymentGateway::class, function (MockInterface $mock) use (&$captured): void {
            $mock->shouldReceive('createTransaction')
                ->once()
                ->with(Mockery::on(function (array $params) use (&$captured): bool {
                    $captured = $params;

                    return isset($params['expiry_minutes']) && is_int($params['expiry_minutes']);
                }))
                ->andReturn([
                    'token' => 'test-token',
                    'redirect_url' => 'https://snap.example/redirect',
                ]);
        });

        $this->booking->update(['lock_expires_at' => now()->addMinutes(7)]);

        $this->actingAs($this->customer);

        $response = $this->post(route('payments.resume', $this->booking));

        $response->assertRedirect('https://snap.example/redirect');
        $this->assertIsArray($captured);
        $this->assertSame(7, $captured['expiry_minutes']);
    }

    public function test_resume_paid_booking_redirects_to_detail_without_new_payment(): void
    {
        Payment::create([
            'payable_type' => 'booking',
            'payable_id' => $this->booking->id,
            'amount' => $this->booking->total_price,
            'status' => 'success',
            'midtrans_order_id' => 'ORDER-PAID',
            'paid_at' => now(),
        ]);

        $this->booking->update(['status' => 'confirmed', 'payment_status' => 'paid']);

        $this->actingAs($this->customer);

        $response = $this->post(route('payments.resume', $this->booking));

        $response->assertRedirect(route('customer.bookings.detail', $this->booking->id));
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_resume_cancelled_booking_is_rejected(): void
    {
        $this->booking->update(['status' => 'cancelled']);

        $this->actingAs($this->customer);

        $response = $this->post(route('payments.resume', $this->booking));

        $response->assertRedirect(route('customer.bookings.detail', $this->booking->id));
        $response->assertSessionHas('error');
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_resume_expired_lock_is_rejected_without_creating_payment(): void
    {
        $this->booking->update(['lock_expires_at' => now()->subMinute()]);

        $this->actingAs($this->customer);

        $response = $this->post(route('payments.resume', $this->booking));

        $response->assertRedirect(route('customer.bookings.detail', $this->booking->id));
        $response->assertSessionHas('error');
        $this->assertDatabaseCount('payments', 0);
        $this->assertSame('cancelled', $this->booking->fresh()->status);
    }

    public function test_resume_expired_lock_fails_existing_pending_payment(): void
    {
        $payment = Payment::create([
            'payable_type' => 'booking',
            'payable_id' => $this->booking->id,
            'amount' => $this->booking->total_price,
            'status' => 'pending',
            'midtrans_order_id' => 'ORDER-EXPIRED-RESUME',
        ]);
        $this->booking->update(['lock_expires_at' => now()->subMinute()]);

        $this->actingAs($this->customer);

        $response = $this->post(route('payments.resume', $this->booking));

        $response->assertRedirect(route('customer.bookings.detail', $this->booking->id));
        $response->assertSessionHas('error');
        $this->assertSame('cancelled', $this->booking->fresh()->status);
        $this->assertSame('failed', $payment->fresh()->status);
    }

    public function test_resume_other_customers_booking_is_forbidden(): void
    {
        $this->actingAs($this->otherCustomer);

        $this->post(route('payments.resume', $this->booking))->assertForbidden();
    }
}
