<?php

declare(strict_types=1);

namespace App\Http\Controllers\Payment;

use App\Enums\NotificationType;
use App\Exceptions\PaymentFailedException;
use App\Exceptions\PaymentWindowExpiringException;
use App\Http\Controllers\Controller;
use App\Http\Resources\PaymentResource;
use App\Models\Booking;
use App\Models\MenuOrder;
use App\Models\Notification;
use App\Models\Payment;
use App\Models\User;
use App\Services\Booking\BookingService;
use App\Services\Booking\BookingWizardService;
use App\Services\Payment\PaymentGateway;
use App\Services\Payment\RefundService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Throwable;

class PaymentController extends Controller
{
    public function __construct(
        private readonly PaymentGateway $paymentGateway,
        private readonly BookingService $bookingService,
        private readonly BookingWizardService $bookingWizardService,
        private readonly RefundService $refundService,
    ) {}

    public function status(Request $request, Payment $payment): JsonResponse
    {
        $user = $request->user();
        $payable = $payment->payable;

        if (! $payable instanceof Booking && ! $payable instanceof MenuOrder) {
            abort(403);
        }

        if ($payable->customer_id !== $user->id) {
            abort(403);
        }

        return response()->json([
            'success' => true,
            'data' => new PaymentResource($payment),
        ]);
    }

    public function webhook(Request $request): JsonResponse
    {
        $this->ensureGatewayConfigured();

        if ($this->paymentGateway->isDummyMode()) {
            abort(404);
        }

        /** @var array<string, mixed> $payload */
        $payload = $request->all();

        return $this->handleNotification($payload);
    }

    /**
     * Dummy-mode payment page: mock payment methods before Midtrans keys are configured.
     */
    public function simulatePage(Request $request, string $orderId): Response|RedirectResponse
    {
        $this->ensureGatewayConfigured();

        if (! $this->paymentGateway->isDummyMode()) {
            abort(404);
        }

        $payment = Payment::where('midtrans_order_id', $orderId)->firstOrFail();

        $this->authorizePayable($request, $payment);

        if ($payment->status === 'success') {
            return $this->redirectToPayable($payment);
        }

        if (! $this->isPayableOpen($payment)) {
            return $this->redirectToPayable($payment, 'Pembayaran tidak dapat dilanjutkan karena reservasi sudah tidak aktif atau waktu habis.');
        }

        $payable = $payment->payable;

        return Inertia::render('payments/simulate', [
            'payment' => [
                'order_id' => $payment->midtrans_order_id,
                'amount' => (float) $payment->amount,
                'status' => $payment->status,
                'booking_reference' => $payable instanceof Booking ? $payable->booking_reference : null,
                'expires_at' => $payable instanceof Booking ? $payable->lock_expires_at?->toIso8601String() : null,
            ],
        ]);
    }

    /**
     * Dummy-mode payment submit: build a settlement notification and run
     * it through the same verified path as the real Midtrans webhook.
     */
    public function simulatePay(Request $request, string $orderId): RedirectResponse
    {
        $this->ensureGatewayConfigured();

        if (! $this->paymentGateway->isDummyMode()) {
            abort(404);
        }

        $method = $request->string('method')->toString();

        $channels = match ($method) {
            'va' => ['bca', 'bni', 'bri', 'mandiri'],
            'ewallet' => ['gopay', 'ovo', 'dana', 'shopeepay'],
            default => [],
        };

        $request->validate([
            'method' => ['required', 'string', 'in:qris,va,ewallet'],
            'channel' => [
                'nullable',
                'string',
                Rule::requiredIf(in_array($method, ['va', 'ewallet'], true)),
                Rule::in($channels),
            ],
        ]);

        $payment = Payment::where('midtrans_order_id', $orderId)->firstOrFail();

        $this->authorizePayable($request, $payment);

        if ($payment->status === 'success') {
            return $this->redirectToPayable($payment);
        }

        if (! $this->isPayableOpen($payment)) {
            return $this->redirectToPayable($payment, 'Pembayaran tidak dapat dilanjutkan karena reservasi sudah tidak aktif atau waktu habis.');
        }

        $channel = $request->filled('channel') ? $request->string('channel')->toString() : null;

        $payload = [
            'order_id' => $payment->midtrans_order_id,
            'status_code' => '200',
            'gross_amount' => (string) $payment->amount,
            'transaction_status' => 'settlement',
            'transaction_id' => 'dummy-tx-'.$payment->midtrans_order_id,
            'payment_type' => $method,
            'merchant_id' => 'dummy-merchant',
        ];

        if ($method === 'va' && $channel !== null) {
            $payload['va_numbers'] = [['bank' => $channel, 'va_number' => 'dummy-va-'.$payment->midtrans_order_id]];
        }

        if ($method === 'ewallet' && $channel !== null) {
            $payload['bank'] = $channel;
        }

        $payload['signature_key'] = hash(
            'sha512',
            $payload['order_id'].$payload['status_code'].$payload['gross_amount'].trim((string) config('services.midtrans.server_key'))
        );

        $this->handleNotification($payload);

        return $this->redirectToPayable($payment)
            ->with('success', 'Pembayaran berhasil. Reservasi Anda terkunci.');
    }

    /**
     * Redirect after Snap and reconcile the local status with the gateway.
     */
    public function finish(Request $request): RedirectResponse
    {
        $orderId = $request->query('order_id');

        if (! is_string($orderId) || $orderId === '') {
            return redirect('/');
        }

        $payment = Payment::where('midtrans_order_id', $orderId)->first();

        if ($payment === null) {
            return redirect('/');
        }

        $this->authorizePayable($request, $payment);
        $this->ensureGatewayConfigured();

        if (! $this->paymentGateway->isDummyMode()) {
            try {
                $this->processStatus($payment, $this->paymentGateway->status($orderId));
            } catch (PaymentFailedException) {
                Log::warning('Midtrans finish status sync failed', ['order_id' => $orderId]);

                return $this->redirectToPayable($payment, 'Terjadi kendala. Silakan coba lagi.');
            }
        }

        return $this->redirectToPayable($payment);
    }

    /**
     * Resume payment for an unpaid booking (reuses pending payment/redirect).
     */
    public function resume(Request $request, Booking $booking): SymfonyResponse
    {
        if ($booking->customer_id !== $request->user()->id) {
            abort(403);
        }

        if ($booking->payment_status === 'paid') {
            return redirect()->route('customer.bookings.detail', $booking);
        }

        if (! $this->isBookingOpen($booking)) {
            if ($booking->status === 'pending' && $booking->lock_expires_at?->isPast()) {
                $this->bookingService->cancel($booking, 'system', 'Pembayaran tidak diselesaikan dalam 15 menit');
            }

            return redirect()->route('customer.bookings.detail', $booking)
                ->with('error', 'Pembayaran tidak dapat dilanjutkan karena reservasi sudah tidak aktif atau waktu habis.');
        }

        try {
            $url = $this->bookingWizardService->resumePayment($request->user(), $booking);
        } catch (PaymentWindowExpiringException) {
            return redirect()->route('customer.bookings.detail', $booking)
                ->with('error', 'Waktu pembayaran hampir habis (< 2 menit). Silakan tunggu hingga kedaluwarsa untuk membuat booking baru.');
        }

        if ($url === null) {
            if ($booking->refresh()->payment_status === 'paid') {
                return redirect()->route('customer.bookings.detail', $booking);
            }

            return redirect()->route('customer.bookings.detail', $booking)
                ->with('error', 'Gagal membuat pembayaran. Silakan coba lagi.');
        }

        return Inertia::location($url);
    }

    private function isBookingOpen(Booking $booking): bool
    {
        if (! in_array($booking->status, ['pending', 'confirmed'], true)) {
            return false;
        }

        return $booking->lock_expires_at === null || ! $booking->lock_expires_at->isPast();
    }

    private function isPayableOpen(Payment $payment): bool
    {
        $payable = $payment->payable;

        if (! $payable instanceof Booking) {
            return true;
        }

        return $this->isBookingOpen($payable);
    }

    private function redirectToPayable(Payment $payment, ?string $error = null): RedirectResponse
    {
        $payable = $payment->payable;

        $response = match (true) {
            $payable instanceof Booking => redirect()->route('customer.bookings.detail', $payable),
            $payable instanceof MenuOrder => redirect()->route('customer.orders.detail', $payable),
            default => redirect('/'),
        };

        return $error === null ? $response : $response->with('error', $error);
    }

    private function authorizePayable(Request $request, Payment $payment): void
    {
        $payable = $payment->payable;

        if ($payable === null || ! ($payable instanceof Booking || $payable instanceof MenuOrder) || $payable->customer_id !== $request->user()->id) {
            abort(403);
        }
    }

    private function ensureGatewayConfigured(): void
    {
        try {
            $this->paymentGateway->assertConfigured();
        } catch (PaymentFailedException) {
            abort(503);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function handleNotification(array $payload): JsonResponse
    {
        $orderId = $payload['order_id'] ?? null;

        if (! is_string($orderId) || $orderId === '') {
            return response()->json([
                'success' => false,
                'data' => null,
                'error' => ['code' => 'MISSING_ORDER_ID', 'message' => 'order_id wajib diisi'],
            ], 400);
        }

        $statusCode = $this->stringValue($payload['status_code'] ?? '');
        $grossAmount = $this->stringValue($payload['gross_amount'] ?? '0');
        $signatureKey = $this->stringValue($payload['signature_key'] ?? '');
        $transactionStatus = $this->stringValue($payload['transaction_status'] ?? '');
        $fraudStatus = $this->stringValue($payload['fraud_status'] ?? '');
        $transactionId = $this->stringValue($payload['transaction_id'] ?? '');
        $refundKey = $this->stringValue($payload['refund_key'] ?? '');
        $refundAmount = $this->stringValue($payload['refund_amount'] ?? '');

        if (! $this->paymentGateway->verifySignature($orderId, $statusCode, $grossAmount, $signatureKey)) {
            Log::warning('Midtrans webhook signature invalid', ['order_id' => $orderId]);

            return response()->json([
                'success' => false,
                'data' => null,
                'error' => ['code' => 'INVALID_SIGNATURE', 'message' => 'Invalid signature'],
            ], 401);
        }

        $response = DB::transaction(function () use ($orderId, $grossAmount, $statusCode, $transactionStatus, $fraudStatus, $transactionId, $refundKey, $refundAmount, $payload): JsonResponse {
            $inserted = DB::table('processed_webhook_events')->insertOrIgnore([
                'order_id' => $orderId,
                'transaction_id' => $transactionId,
                'transaction_status' => $transactionStatus,
                'fraud_status' => $fraudStatus,
                'refund_key' => $refundKey,
                'refund_amount' => $refundAmount,
                'processed_at' => now(),
            ]);

            if ($inserted === 0) {
                return $this->successResponse();
            }

            $payment = Payment::where('midtrans_order_id', $orderId)->lockForUpdate()->first();

            if ($payment === null) {
                return $this->successResponse();
            }

            if (! $this->amountsMatch($payment, $grossAmount)) {
                Log::critical('Midtrans webhook amount mismatch', [
                    'order_id' => $orderId,
                    'payment_id' => $payment->id,
                    'expected' => (string) $payment->amount,
                    'received' => $grossAmount,
                ]);

                return $this->successResponse();
            }

            return $this->processNotification($payment, $payload, $statusCode, $transactionStatus, $fraudStatus);
        });

        $payment = Payment::where('midtrans_order_id', $orderId)->first();

        if ($payment !== null) {
            $this->refundService->processPendingSystemRefund($payment);
        }

        return $response;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function processStatus(Payment $payment, array $payload): void
    {
        $statusOrderId = $this->stringValue($payload['order_id'] ?? '');

        if ($statusOrderId !== '' && $statusOrderId !== $payment->midtrans_order_id) {
            Log::critical('Midtrans status order mismatch', [
                'payment_id' => $payment->id,
                'expected' => $payment->midtrans_order_id,
                'received' => $statusOrderId,
            ]);

            return;
        }

        $statusCode = $this->stringValue($payload['status_code'] ?? '');
        $grossAmount = $this->stringValue($payload['gross_amount'] ?? '0');
        $transactionStatus = $this->stringValue($payload['transaction_status'] ?? '');
        $fraudStatus = $this->stringValue($payload['fraud_status'] ?? '');

        DB::transaction(function () use ($payment, $payload, $statusCode, $grossAmount, $transactionStatus, $fraudStatus): void {
            $locked = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if (! $this->amountsMatch($locked, $grossAmount)) {
                Log::critical('Midtrans status amount mismatch', [
                    'order_id' => $locked->midtrans_order_id,
                    'payment_id' => $locked->id,
                    'expected' => (string) $locked->amount,
                    'received' => $grossAmount,
                ]);

                return;
            }

            $this->processNotification($locked, $payload, $statusCode, $transactionStatus, $fraudStatus);
        });

        $freshPayment = Payment::find($payment->id);

        if ($freshPayment !== null) {
            $this->refundService->processPendingSystemRefund($freshPayment);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function processNotification(
        Payment $payment,
        array $payload,
        string $statusCode,
        string $transactionStatus,
        string $fraudStatus,
    ): JsonResponse {
        $metadata = $this->metadataFor($payload);
        $paidAt = $this->paymentTime($payload);
        $grossAmount = $this->stringValue($payload['gross_amount'] ?? '0');

        if ($payment->status === 'refunded') {
            return $this->successResponse();
        }

        if ($payment->status === 'success') {
            if ($transactionStatus === 'refund') {
                if (! $this->isFullRefund($payload, $grossAmount)) {
                    return $this->successResponse();
                }

                $this->refundService->markPaymentRefunded($payment, $metadata);
                $this->refundService->markProcessedByWebhook($payment, $this->gatewayRefundId($payload));

                return $this->successResponse();
            }

            if ($this->isSuccessNotification($statusCode, $transactionStatus, $fraudStatus)) {
                $payment->update($metadata);
                $this->recoverSuccess($payment, $paidAt);
            }

            return $this->successResponse();
        }

        if ($transactionStatus === 'refund') {
            if (! $this->isFullRefund($payload, $grossAmount)) {
                return $this->successResponse();
            }

            $this->refundService->deferWebhookRefund($payment, $this->gatewayRefundId($payload));

            return $this->successResponse();
        }

        if ($this->isSuccessNotification($statusCode, $transactionStatus, $fraudStatus)) {
            $payment->update([
                ...$metadata,
                'status' => 'success',
                'paid_at' => $payment->paid_at ?? now(),
            ]);

            if ($this->refundService->applyDeferredRefund($payment)) {
                return $this->successResponse();
            }

            $this->applySuccess($payment, $paidAt);

            return $this->successResponse();
        }

        if (in_array($transactionStatus, ['deny', 'cancel', 'expire'], true)) {
            $payment->update([...$metadata, 'status' => 'failed']);
            $this->cancelIfNoActivePayment($payment);

            return $this->successResponse();
        }

        $payment->update($metadata);

        return $this->successResponse();
    }

    private function cancelIfNoActivePayment(Payment $payment): void
    {
        $payable = $payment->payable;

        if (! $payable instanceof Booking) {
            return;
        }

        if (! in_array($payable->status, ['pending', 'confirmed'], true) || $payable->payment_status === 'paid') {
            return;
        }

        $hasAnotherPayment = Payment::where('payable_type', 'booking')
            ->where('payable_id', $payable->id)
            ->where('id', '!=', $payment->id)
            ->whereIn('status', ['pending', 'success'])
            ->exists();

        if ($hasAnotherPayment) {
            return;
        }

        $this->bookingService->cancel($payable, 'system', 'Pembayaran gagal atau kedaluwarsa');
    }

    private function applySuccess(Payment $payment, CarbonImmutable $paidAt): void
    {
        $payable = $payment->payable;

        if ($payable instanceof Booking) {
            $this->settleBooking($payment, $payable, $paidAt);

            return;
        }

        if ($payable instanceof MenuOrder) {
            $payable->update([
                'payment_status' => 'paid',
                'status' => 'confirmed',
            ]);
        }
    }

    private function recoverSuccess(Payment $payment, CarbonImmutable $paidAt): void
    {
        $payable = $payment->payable;

        if (! $payable instanceof Booking) {
            return;
        }

        $this->settleBooking($payment, $payable, $paidAt);
    }

    private function settleBooking(Payment $payment, Booking $booking, CarbonImmutable $paidAt): void
    {
        $booking = $this->lockBooking($booking);

        if (in_array($booking->status, ['cancelled', 'completed'], true)) {
            $this->ensureRefund($payment, $booking, 'Pembayaran diterima setelah booking tidak aktif');
            $this->logLateSettlement($payment, $booking);

            return;
        }

        if (! in_array($booking->status, ['pending', 'confirmed'], true)) {
            return;
        }

        if ($booking->payment_status === 'paid') {
            if ($booking->payment_id !== null && $booking->payment_id !== $payment->id) {
                $this->ensureRefund($payment, $booking, 'Pembayaran duplikat untuk booking yang sudah lunas');
                $this->logDuplicateSettlement($payment, $booking);
            }

            return;
        }

        if ($this->isPaymentLate($booking, $paidAt)) {
            $this->ensureRefund($payment, $booking, 'Pembayaran diterima setelah booking tidak aktif');
            $this->logLateSettlement($payment, $booking);

            return;
        }

        if ($booking->payment_id === null && $booking->payment_status === 'unpaid') {
            $booking->update(['payment_id' => $payment->id]);
        }

        $this->bookingService->confirmPayment($booking);
    }

    private function isPaymentLate(Booking $booking, CarbonImmutable $paidAt): bool
    {
        return $booking->lock_expires_at !== null && $paidAt->greaterThan($booking->lock_expires_at);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function paymentTime(array $payload): CarbonImmutable
    {
        foreach (['settlement_time', 'transaction_time'] as $key) {
            $value = $payload[$key] ?? null;

            if (! is_string($value) || $value === '') {
                continue;
            }

            try {
                // Midtrans sends settlement_time/transaction_time in GMT+7.
                return CarbonImmutable::parse($value, 'Asia/Jakarta');
            } catch (Throwable) {
                // Try the next field.
            }
        }

        // shortcut: fallback to now() when Midtrans omits both time fields; add a clock-drift tolerance only if proven necessary.
        return CarbonImmutable::now();
    }

    private function lockBooking(Booking $booking): Booking
    {
        return Booking::whereKey($booking->id)->lockForUpdate()->firstOrFail();
    }

    private function ensureRefund(Payment $payment, Booking $booking, string $reason): void
    {
        $refund = $this->refundService->ensureSystemRequest($payment, $booking, $reason);

        Log::info('Midtrans refund request ensured', [
            'booking_id' => $booking->id,
            'refund_id' => $refund->id,
            'payment_id' => $payment->id,
            'reason' => $reason,
        ]);
    }

    private function logLateSettlement(Payment $payment, Booking $booking): void
    {
        Log::critical('Midtrans late settlement', [
            'order_id' => $payment->midtrans_order_id,
            'payment_id' => $payment->id,
            'booking_id' => $booking->id,
        ]);

        foreach (User::where('role', 'admin')->pluck('id') as $adminId) {
            Notification::create([
                'recipient_id' => (int) $adminId,
                'recipient_type' => 'admin',
                'subject' => 'Pembayaran Terlambat',
                'message' => "Pembayaran untuk booking {$booking->booking_reference} masuk setelah batas waktu dan perlu direfund.",
                'notification_type' => NotificationType::LateWebhookRefund->value,
                'related_entity_type' => 'booking',
                'related_entity_id' => $booking->id,
                'sent_at' => now(),
                'delivery_status' => 'sent',
            ]);
        }
    }

    private function logDuplicateSettlement(Payment $payment, Booking $booking): void
    {
        Log::critical('Midtrans duplicate settlement', [
            'order_id' => $payment->midtrans_order_id,
            'payment_id' => $payment->id,
            'booking_id' => $booking->id,
            'primary_payment_id' => $booking->payment_id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function metadataFor(array $payload): array
    {
        $metadata = [];

        $transactionId = $payload['transaction_id'] ?? null;

        if (is_scalar($transactionId) && (string) $transactionId !== '') {
            $metadata['midtrans_transaction_id'] = (string) $transactionId;
            $metadata['gateway_reference'] = (string) $transactionId;
        }

        $paymentType = $payload['payment_type'] ?? null;

        if (is_scalar($paymentType) && (string) $paymentType !== '') {
            $metadata['payment_method'] = (string) $paymentType;
        }

        $channel = $this->paymentChannel($payload);

        if ($channel !== null) {
            $metadata['payment_channel'] = $channel;
        }

        return $metadata;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function paymentChannel(array $payload): ?string
    {
        $vaNumbers = $payload['va_numbers'] ?? null;

        if (is_array($vaNumbers) && isset($vaNumbers[0]) && is_array($vaNumbers[0])) {
            $bank = $vaNumbers[0]['bank'] ?? null;

            if (is_scalar($bank) && (string) $bank !== '') {
                return (string) $bank;
            }
        }

        foreach (['bank', 'store'] as $key) {
            $value = $payload[$key] ?? null;

            if (is_scalar($value) && (string) $value !== '') {
                return (string) $value;
            }
        }

        return null;
    }

    private function amountsMatch(Payment $payment, string $grossAmount): bool
    {
        if (! is_numeric($grossAmount)) {
            return false;
        }

        return (int) round((float) $payment->amount * 100) === (int) round((float) $grossAmount * 100);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function isFullRefund(array $payload, string $grossAmount): bool
    {
        $refundAmount = $payload['refund_amount'] ?? null;

        if (! is_scalar($refundAmount) || (string) $refundAmount === '') {
            return true;
        }

        if (! is_numeric($refundAmount) || ! is_numeric($grossAmount)) {
            return false;
        }

        if ((int) round((float) $refundAmount * 100) === (int) round((float) $grossAmount * 100)) {
            return true;
        }

        Log::critical('Midtrans partial refund rejected', [
            'order_id' => $payload['order_id'] ?? null,
            'gross_amount' => $grossAmount,
            'refund_amount' => $refundAmount,
        ]);

        return false;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function gatewayRefundId(array $payload): ?string
    {
        $gatewayRefundId = $payload['refund_chargeback_id'] ?? $payload['transaction_id'] ?? null;

        return is_scalar($gatewayRefundId) && (string) $gatewayRefundId !== '' ? (string) $gatewayRefundId : null;
    }

    private function isSuccessNotification(string $statusCode, string $transactionStatus, string $fraudStatus): bool
    {
        return $statusCode === '200'
            && $fraudStatus !== 'challenge'
            && ($transactionStatus === 'settlement' || ($transactionStatus === 'capture' && $fraudStatus === 'accept'));
    }

    private function stringValue(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    private function successResponse(): JsonResponse
    {
        return response()->json(['success' => true]);
    }
}
