<?php

declare(strict_types=1);

namespace App\Http\Controllers\Payment;

use App\Http\Controllers\Controller;
use App\Http\Resources\PaymentResource;
use App\Models\Booking;
use App\Models\MenuOrder;
use App\Models\Payment;
use App\Services\Booking\BookingService;
use App\Services\Booking\BookingWizardService;
use App\Services\Payment\PaymentGateway;
use App\Services\Payment\RefundService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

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

        if ($payable !== null && ($payable instanceof Booking || $payable instanceof MenuOrder) && $payable->customer_id !== $user->id) {
            abort(403);
        }

        return response()->json([
            'success' => true,
            'data' => new PaymentResource($payment),
        ]);
    }

    public function webhook(Request $request): JsonResponse
    {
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
     * Redirect after Snap. This route never changes payment state.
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

        $url = $this->bookingWizardService->resumePayment($request->user(), $booking);

        if ($url === null) {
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

    /**
     * @param  array<string, mixed>  $payload
     */
    private function handleNotification(array $payload): JsonResponse
    {
        $orderId = $payload['order_id'] ?? null;

        if (! is_string($orderId) || $orderId === '') {
            return $this->successResponse();
        }

        $statusCode = $this->stringValue($payload['status_code'] ?? '');
        $grossAmount = $this->stringValue($payload['gross_amount'] ?? '0');
        $signatureKey = $this->stringValue($payload['signature_key'] ?? '');
        $transactionStatus = $this->stringValue($payload['transaction_status'] ?? '');
        $fraudStatus = $this->stringValue($payload['fraud_status'] ?? '');

        if (! $this->paymentGateway->verifySignature($orderId, $statusCode, $grossAmount, $signatureKey)) {
            Log::warning('Midtrans webhook signature invalid', ['order_id' => $orderId]);

            return response()->json([
                'success' => false,
                'data' => null,
                'error' => ['code' => 'INVALID_SIGNATURE', 'message' => 'Invalid signature'],
            ], 401);
        }

        $response = DB::transaction(function () use ($orderId, $grossAmount, $statusCode, $transactionStatus, $fraudStatus, $payload): JsonResponse {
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
    private function processNotification(
        Payment $payment,
        array $payload,
        string $statusCode,
        string $transactionStatus,
        string $fraudStatus,
    ): JsonResponse {
        $metadata = $this->metadataFor($payload);

        if ($payment->status === 'refunded') {
            return $this->successResponse();
        }

        if ($payment->status === 'success') {
            if ($transactionStatus === 'refund') {
                $payment->update([...$metadata, 'status' => 'refunded']);

                $gatewayRefundId = $payload['refund_chargeback_id'] ?? $payload['transaction_id'] ?? null;
                $this->refundService->markProcessedByWebhook(
                    $payment,
                    is_scalar($gatewayRefundId) && (string) $gatewayRefundId !== '' ? (string) $gatewayRefundId : null,
                );

                return $this->successResponse();
            }

            if ($this->isSuccessNotification($statusCode, $transactionStatus, $fraudStatus)) {
                $payment->update($metadata);
                $this->recoverSuccess($payment);
            }

            return $this->successResponse();
        }

        if ($this->isSuccessNotification($statusCode, $transactionStatus, $fraudStatus)) {
            $payment->update([
                ...$metadata,
                'status' => 'success',
                'paid_at' => $payment->paid_at ?? now(),
            ]);

            $this->applySuccess($payment);

            return $this->successResponse();
        }

        if (in_array($transactionStatus, ['deny', 'cancel', 'expire'], true)) {
            $payment->update([...$metadata, 'status' => 'failed']);

            return $this->successResponse();
        }

        $payment->update($metadata);

        return $this->successResponse();
    }

    private function applySuccess(Payment $payment): void
    {
        $payable = $payment->payable;

        if ($payable instanceof Booking) {
            $payable = $this->lockBooking($payable);

            if (in_array($payable->status, ['pending', 'confirmed'], true)) {
                if ($payable->payment_id === null && $payable->payment_status === 'unpaid') {
                    $payable->update(['payment_id' => $payment->id]);
                }

                $this->bookingService->confirmPayment($payable);

                return;
            }

            if (in_array($payable->status, ['cancelled', 'completed'], true)) {
                $this->ensureLateRefund($payment, $payable);
                $this->logLateSettlement($payment, $payable);
            }

            return;
        }

        if ($payable instanceof MenuOrder) {
            $payable->update([
                'payment_status' => 'paid',
                'status' => 'confirmed',
            ]);
        }
    }

    private function recoverSuccess(Payment $payment): void
    {
        $payable = $payment->payable;

        if (! $payable instanceof Booking) {
            return;
        }

        $payable = $this->lockBooking($payable);

        if ($payable->payment_status === 'paid') {
            return;
        }

        if (in_array($payable->status, ['pending', 'confirmed'], true)) {
            if ($payable->payment_id === null && $payable->payment_status === 'unpaid') {
                $payable->update(['payment_id' => $payment->id]);
            }

            $this->bookingService->confirmPayment($payable);

            return;
        }

        if (in_array($payable->status, ['cancelled', 'completed'], true)) {
            $this->ensureLateRefund($payment, $payable);
            $this->logLateSettlement($payment, $payable);
        }
    }

    private function lockBooking(Booking $booking): Booking
    {
        return Booking::whereKey($booking->id)->lockForUpdate()->firstOrFail();
    }

    private function ensureLateRefund(Payment $payment, Booking $booking): void
    {
        $refund = $this->refundService->ensureSystemRequest($payment, $booking);

        Log::info('Midtrans late settlement refund request ensured', [
            'booking_id' => $booking->id,
            'refund_id' => $refund->id,
            'payment_id' => $payment->id,
        ]);
    }

    private function logLateSettlement(Payment $payment, Booking $booking): void
    {
        Log::critical('Midtrans late settlement', [
            'order_id' => $payment->midtrans_order_id,
            'payment_id' => $payment->id,
            'booking_id' => $booking->id,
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
