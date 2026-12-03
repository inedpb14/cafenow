<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Enums\InitiatedBy;
use App\Enums\RefundRequestStatus;
use App\Exceptions\PaymentFailedException;
use App\Exceptions\RefundConflictException;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\RefundRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class RefundService
{
    public function __construct(private readonly PaymentGateway $paymentGateway) {}

    /**
     * @param  array{bank_name: string, account_number: string, account_holder_name: string, reason: string}  $details
     */
    public function requestByCustomer(Booking $booking, Payment $payment, int $customerId, array $details): RefundRequest
    {
        return DB::transaction(function () use ($booking, $payment, $customerId, $details): RefundRequest {
            $lockedPayment = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if ($lockedPayment->status !== 'success') {
                throw new RefundConflictException('Pembayaran belum berhasil');
            }

            $refund = RefundRequest::where('payment_id', $lockedPayment->id)->lockForUpdate()->first();

            if ($refund !== null && $refund->status !== RefundRequestStatus::Rejected->value) {
                throw new RefundConflictException('Sudah ada permintaan refund yang aktif untuk pembayaran ini');
            }

            $attributes = [
                'booking_id' => $booking->id,
                'payment_id' => $lockedPayment->id,
                'customer_id' => $customerId,
                'amount' => $lockedPayment->amount,
                'bank_name' => $details['bank_name'],
                'account_number' => $details['account_number'],
                'account_holder_name' => $details['account_holder_name'],
                'reason' => $details['reason'],
                'status' => RefundRequestStatus::Pending->value,
                'initiated_by' => InitiatedBy::Customer->value,
                'admin_notes' => null,
                'processed_by' => null,
                'processed_at' => null,
                'gateway_refund_id' => null,
                'refund_requested_at' => null,
                'transfer_proof' => null,
            ];

            if ($refund !== null) {
                $refund->update($attributes);

                return $refund;
            }

            return RefundRequest::create($attributes);
        });
    }

    public function ensureSystemRequest(Payment $payment, Booking $booking, ?string $reason = null): RefundRequest
    {
        return DB::transaction(function () use ($payment, $booking, $reason): RefundRequest {
            $lockedPayment = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $refund = RefundRequest::where('payment_id', $lockedPayment->id)->lockForUpdate()->first();

            if ($refund === null) {
                $refund = RefundRequest::where('booking_id', $booking->id)
                    ->whereNull('payment_id')
                    ->whereIn('status', [RefundRequestStatus::Pending->value, RefundRequestStatus::Rejected->value])
                    ->orderByDesc('id')
                    ->lockForUpdate()
                    ->first();

                if ($refund !== null) {
                    $refund->update([
                        'payment_id' => $lockedPayment->id,
                        'amount' => $lockedPayment->amount,
                    ]);
                }
            }

            if ($refund !== null && $refund->status !== RefundRequestStatus::Rejected->value) {
                return $refund;
            }

            $attributes = [
                'booking_id' => $booking->id,
                'payment_id' => $lockedPayment->id,
                'customer_id' => $booking->customer_id,
                'amount' => $lockedPayment->amount,
                'reason' => $reason ?? 'Pembayaran diterima setelah booking tidak aktif',
                'status' => RefundRequestStatus::Pending->value,
                'initiated_by' => InitiatedBy::System->value,
                'admin_notes' => null,
                'processed_by' => null,
                'processed_at' => null,
                'gateway_refund_id' => null,
                'refund_requested_at' => null,
                'transfer_proof' => null,
            ];

            if ($refund !== null) {
                $refund->update($attributes);

                return $refund;
            }

            return RefundRequest::create($attributes);
        });
    }

    public function process(
        RefundRequest $refund,
        ?int $adminId,
        ?string $adminNotes = null,
        ?string $transferProof = null,
    ): RefundRequest {
        return DB::transaction(function () use ($refund, $adminId, $adminNotes, $transferProof): RefundRequest {
            $paymentId = $refund->payment_id;

            if ($paymentId === null) {
                throw new RefundConflictException('Refund tidak terhubung ke pembayaran');
            }

            $payment = Payment::whereKey($paymentId)->lockForUpdate()->first();
            $locked = RefundRequest::whereKey($refund->id)->lockForUpdate()->firstOrFail();

            if ($payment === null) {
                throw new RefundConflictException('Pembayaran refund tidak ditemukan');
            }

            if ($locked->status !== RefundRequestStatus::Pending->value) {
                throw new RefundConflictException('Refund sudah diproses');
            }

            if ($locked->payment_id !== $payment->id) {
                throw new RefundConflictException('Refund tidak cocok dengan pembayaran');
            }

            if ($payment->payable_type !== 'booking' || (int) $payment->payable_id !== (int) $locked->booking_id) {
                throw new RefundConflictException('Refund tidak cocok dengan booking');
            }

            if ($payment->status === 'refunded') {
                $locked->update([
                    'status' => RefundRequestStatus::Processed->value,
                    'amount' => $payment->amount,
                    'refund_requested_at' => $locked->refund_requested_at ?? now(),
                    'processed_by' => $adminId,
                    'processed_at' => now(),
                    'admin_notes' => $adminNotes,
                    'transfer_proof' => $transferProof ?? $locked->transfer_proof,
                ]);

                $this->markPaymentRefunded($payment);

                return $locked;
            }

            if ($payment->status !== 'success') {
                throw new RefundConflictException('Pembayaran belum berhasil');
            }

            $amount = (float) $payment->amount;

            if ($transferProof !== null) {
                $locked->update([
                    'status' => RefundRequestStatus::Processed->value,
                    'amount' => $payment->amount,
                    'transfer_proof' => $transferProof,
                    'admin_notes' => $adminNotes,
                    'processed_by' => $adminId,
                    'processed_at' => now(),
                ]);

                $this->markPaymentRefunded($payment);

                Log::info('Refund processed manually', [
                    'refund_id' => $locked->id,
                    'payment_id' => $payment->id,
                ]);

                return $locked;
            }

            $orderId = $payment->midtrans_order_id;

            if (! is_string($orderId) || $orderId === '') {
                throw new RefundConflictException('Order pembayaran tidak tersedia');
            }

            $refundKey = 'refund-'.$locked->id;
            $response = $this->findExistingRefund($orderId, $refundKey, $amount);

            if ($response === null) {
                $response = $this->paymentGateway->refund($orderId, $amount, $refundKey);
            }

            $statusCode = (string) ($response['status_code'] ?? '');

            if (! in_array($statusCode, ['200', '201'], true)) {
                throw new PaymentFailedException('Respons refund tidak valid');
            }

            $gatewayRefundId = $this->gatewayRefundId($response);
            $transactionStatus = (string) ($response['transaction_status'] ?? '');

            if ($transactionStatus === 'partial_refund') {
                Log::critical('Midtrans partial refund is not supported', [
                    'refund_id' => $locked->id,
                    'payment_id' => $payment->id,
                ]);

                $locked->update([
                    'gateway_refund_id' => $gatewayRefundId,
                    'amount' => $payment->amount,
                    'refund_requested_at' => now(),
                    'admin_notes' => $adminNotes,
                ]);

                return $locked;
            }

            if ($transactionStatus === 'refund') {
                $locked->update([
                    'status' => RefundRequestStatus::Processed->value,
                    'gateway_refund_id' => $gatewayRefundId,
                    'amount' => $payment->amount,
                    'refund_requested_at' => now(),
                    'processed_by' => $adminId,
                    'processed_at' => now(),
                    'admin_notes' => $adminNotes,
                ]);

                $this->markPaymentRefunded($payment);

                Log::info('Refund processed', [
                    'refund_id' => $locked->id,
                    'payment_id' => $payment->id,
                ]);

                return $locked;
            }

            $locked->update([
                'gateway_refund_id' => $gatewayRefundId,
                'amount' => $payment->amount,
                'refund_requested_at' => now(),
                'admin_notes' => $adminNotes,
            ]);

            Log::info('Refund requested and waiting for settlement', [
                'refund_id' => $locked->id,
                'payment_id' => $payment->id,
            ]);

            return $locked;
        });
    }

    public function reject(RefundRequest $refund, ?int $adminId, ?string $reason = null): RefundRequest
    {
        return DB::transaction(function () use ($refund, $adminId, $reason): RefundRequest {
            $locked = RefundRequest::whereKey($refund->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== RefundRequestStatus::Pending->value) {
                throw new RefundConflictException('Refund sudah diproses');
            }

            if ($locked->refund_requested_at !== null) {
                throw new RefundConflictException('Refund sudah dikirim ke gateway');
            }

            $locked->update([
                'status' => RefundRequestStatus::Rejected->value,
                'admin_notes' => $reason,
                'processed_by' => $adminId,
                'processed_at' => now(),
            ]);

            return $locked;
        });
    }

    public function processPendingSystemRefund(Payment $payment): void
    {
        $refund = RefundRequest::where('payment_id', $payment->id)
            ->where('status', RefundRequestStatus::Pending->value)
            ->where('initiated_by', InitiatedBy::System->value)
            ->first();

        if ($refund === null) {
            return;
        }

        if ($refund->refund_requested_at !== null) {
            return;
        }

        if ($this->paymentGateway->isDummyMode()) {
            Log::info('Automatic refund skipped in dummy mode', [
                'refund_id' => $refund->id,
                'payment_id' => $payment->id,
            ]);

            return;
        }

        try {
            $this->process($refund, null);
        } catch (RefundConflictException $exception) {
            Log::info('Automatic refund skipped', [
                'refund_id' => $refund->id,
                'payment_id' => $payment->id,
                'reason' => $exception->getMessage(),
            ]);
        } catch (Throwable $exception) {
            Log::error('Automatic refund failed', [
                'refund_id' => $refund->id,
                'payment_id' => $payment->id,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    public function markProcessedByWebhook(Payment $payment, ?string $gatewayRefundId = null): void
    {
        $refund = RefundRequest::where('payment_id', $payment->id)
            ->where('status', RefundRequestStatus::Pending->value)
            ->lockForUpdate()
            ->first();

        if ($refund === null) {
            return;
        }

        $refund->update([
            'status' => RefundRequestStatus::Processed->value,
            'gateway_refund_id' => $gatewayRefundId ?? $refund->gateway_refund_id,
            'refund_requested_at' => $refund->refund_requested_at ?? now(),
            'processed_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function markPaymentRefunded(Payment $payment, array $metadata = []): void
    {
        $payment->update([...$metadata, 'status' => 'refunded']);

        $payable = $payment->payable;

        if (! $payable instanceof Booking) {
            return;
        }

        $booking = Booking::whereKey($payable->id)->lockForUpdate()->first();

        if ($booking !== null && $booking->payment_id === $payment->id) {
            $booking->update(['payment_status' => 'refunded']);
        }
    }

    public function deferWebhookRefund(Payment $payment, ?string $gatewayRefundId = null): void
    {
        $payable = $payment->payable;

        if (! $payable instanceof Booking) {
            return;
        }

        $refund = $this->ensureSystemRequest($payment, $payable, 'Refund diterima sebelum settlement');

        $refund->update([
            'gateway_refund_id' => $gatewayRefundId ?? $refund->gateway_refund_id,
            'refund_requested_at' => $refund->refund_requested_at ?? now(),
        ]);
    }

    public function applyDeferredRefund(Payment $payment): bool
    {
        $refund = RefundRequest::where('payment_id', $payment->id)
            ->where('status', RefundRequestStatus::Pending->value)
            ->whereNotNull('refund_requested_at')
            ->lockForUpdate()
            ->first();

        if ($refund === null) {
            return false;
        }

        $refund->update([
            'status' => RefundRequestStatus::Processed->value,
            'processed_at' => now(),
        ]);

        $this->markPaymentRefunded($payment);

        return true;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findExistingRefund(string $orderId, string $refundKey, float $amount): ?array
    {
        $status = $this->paymentGateway->status($orderId);
        $refunds = $status['refunds'] ?? null;

        if (is_object($refunds)) {
            $refunds = (array) $refunds;
        }

        if (! is_array($refunds)) {
            return null;
        }

        foreach ($refunds as $refund) {
            $refund = is_object($refund) ? (array) $refund : $refund;

            if (! is_array($refund)) {
                continue;
            }

            if (($refund['refund_key'] ?? null) !== $refundKey) {
                continue;
            }

            $refundAmount = $refund['refund_amount'] ?? null;

            if ($refundAmount !== null && (! is_scalar($refundAmount) || (int) round((float) $refundAmount) !== (int) round($amount))) {
                Log::critical('Midtrans refund amount mismatch', [
                    'order_id' => $orderId,
                    'refund_key' => $refundKey,
                    'expected' => $amount,
                    'received' => $refundAmount,
                ]);

                throw new RefundConflictException('Nominal refund dari gateway tidak sesuai');
            }

            return [
                'status_code' => '200',
                'transaction_status' => 'refund',
                'refund_chargeback_id' => $refund['refund_chargeback_id'] ?? null,
                'transaction_id' => $refund['transaction_id'] ?? null,
            ];
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $response
     */
    private function gatewayRefundId(array $response): ?string
    {
        foreach (['refund_chargeback_id', 'transaction_id'] as $key) {
            $value = $response[$key] ?? null;

            if (is_scalar($value) && (string) $value !== '') {
                return (string) $value;
            }
        }

        return null;
    }
}
