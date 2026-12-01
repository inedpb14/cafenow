<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Exceptions\PaymentFailedException;
use Illuminate\Support\Facades\Log;
use Midtrans\Config;
use Midtrans\Snap;
use Midtrans\Transaction;

readonly class MidtransService implements PaymentGateway
{
    public function isDummyMode(): bool
    {
        return app()->environment(['local', 'testing']) && $this->serverKey() === '';
    }

    public function assertConfigured(): void
    {
        if ($this->isDummyMode() || $this->serverKey() !== '') {
            return;
        }

        Log::critical('Midtrans server key missing outside dummy mode');

        throw new PaymentFailedException('Payment gateway belum dikonfigurasi');
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function createTransaction(array $params): array
    {
        $this->assertConfigured();

        if ($this->isDummyMode()) {
            $orderId = (string) ($params['order_id'] ?? '');

            return [
                'token' => 'dummy-'.$orderId,
                'redirect_url' => route('payments.simulate', $orderId),
            ];
        }

        $this->configureSdk();

        try {
            $response = Snap::createTransaction($this->snapPayload($params));
        } catch (\Exception $exception) {
            Log::error('Midtrans Snap create failed', [
                'order_id' => $params['order_id'] ?? null,
                'error' => $exception->getMessage(),
            ]);

            throw new PaymentFailedException('Gagal membuat transaksi pembayaran');
        }

        $result = (array) $response;

        if (! isset($result['token'], $result['redirect_url'])) {
            Log::error('Midtrans Snap response invalid', [
                'order_id' => $params['order_id'] ?? null,
            ]);

            throw new PaymentFailedException('Respons payment gateway tidak valid');
        }

        return $result;
    }

    public function verifySignature(
        string $orderId,
        string $statusCode,
        string $grossAmount,
        string $signatureKey,
    ): bool {
        if ($this->isDummyMode()) {
            $expected = hash('sha512', $orderId.$statusCode.$grossAmount.$this->serverKey());

            return hash_equals($expected, $signatureKey);
        }

        foreach ($this->signatureKeys() as $keyName => $key) {
            if ($key === '') {
                continue;
            }

            $expected = hash('sha512', $orderId.$statusCode.$grossAmount.$key);

            if (hash_equals($expected, $signatureKey)) {
                if ($keyName !== 'signature_secret_key') {
                    Log::info('Midtrans webhook signature matched fallback key', ['key' => $keyName]);
                }

                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    public function refund(string $orderId, float $amount, ?string $refundKey = null): array
    {
        $this->assertConfigured();
        $this->configureSdk();

        try {
            $response = $this->requestRefund($orderId, (int) round($amount), $refundKey);
        } catch (\Exception $exception) {
            Log::error('Midtrans refund failed', [
                'order_id' => $orderId,
                'error' => $exception->getMessage(),
            ]);

            $code = (int) $exception->getCode();
            $gatewayStatus = $code >= 400 && $code < 600 ? $code : null;
            // shortcut: 4xx "not supported" dideteksi dari pesan SDK; upgrade ke peta error gateway bila wording berubah.
            $manualRefundAllowed = $gatewayStatus !== null
                && $gatewayStatus < 500
                && preg_match('/not\s+support|unsupported|not\s+allowed|not\s+available|not\s+enabled|not\s+eligible|not\s+permitted|tidak\s+mendukung/i', $exception->getMessage()) === 1;

            throw new PaymentFailedException(
                'Gagal memproses refund',
                $gatewayStatus,
                $manualRefundAllowed,
            );
        }

        return (array) $response;
    }

    /**
     * @return array<string, mixed>
     */
    public function status(string $orderId): array
    {
        $this->assertConfigured();
        $this->configureSdk();

        try {
            $response = $this->requestStatus($orderId);
        } catch (\Exception $exception) {
            Log::error('Midtrans status failed', [
                'order_id' => $orderId,
                'error' => $exception->getMessage(),
            ]);

            throw new PaymentFailedException('Gagal mengambil status pembayaran');
        }

        return (array) $response;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    protected function snapPayload(array $params): array
    {
        $amount = (int) round((float) ($params['amount'] ?? 0));
        $expiryMinutes = max(1, (int) ($params['expiry_minutes'] ?? 15));
        $payload = [
            'transaction_details' => [
                'order_id' => (string) ($params['order_id'] ?? ''),
                'gross_amount' => $amount,
            ],
            'expiry' => [
                'duration' => $expiryMinutes,
                'unit' => 'minutes',
            ],
            'callbacks' => [
                'finish' => route('payments.finish'),
                'error' => route('payments.finish'),
                'unfinish' => route('payments.finish'),
            ],
        ];

        $customer = $params['customer'] ?? null;

        if (is_array($customer) && $customer !== []) {
            $payload['customer_details'] = $customer;
        }

        $items = $params['items'] ?? null;

        if (is_array($items) && $items !== [] && $this->itemsMatchAmount($items, $amount)) {
            $payload['item_details'] = $items;
        }

        return $payload;
    }

    protected function requestRefund(string $orderId, int $amount, ?string $refundKey = null): mixed
    {
        $params = ['amount' => $amount];

        if ($refundKey !== null) {
            $params['refund_key'] = $refundKey;
        }

        return Transaction::refund($orderId, $params);
    }

    protected function requestStatus(string $orderId): mixed
    {
        return Transaction::status($orderId);
    }

    private function configureSdk(): void
    {
        Config::$serverKey = $this->serverKey();
        Config::$clientKey = trim((string) config('services.midtrans.client_key'));
        Config::$isProduction = (bool) config('services.midtrans.is_production');
        Config::$isSanitized = true;
        Config::$is3ds = true;
        Config::$curlOptions = [
            CURLOPT_TIMEOUT => 10,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_HTTPHEADER => ['Expect:'],
        ];
    }

    private function serverKey(): string
    {
        return trim((string) config('services.midtrans.server_key'));
    }

    /**
     * @return array<string, string>
     */
    private function signatureKeys(): array
    {
        return [
            'signature_secret_key' => trim((string) config('services.midtrans.signature_secret_key')),
            'signature_secret_key_previous' => trim((string) config('services.midtrans.signature_secret_key_previous')),
            'server_key' => $this->serverKey(),
        ];
    }

    /**
     * @param  array<int|string, mixed>  $items
     */
    private function itemsMatchAmount(array $items, int $amount): bool
    {
        $total = 0;

        foreach ($items as $item) {
            if (! is_array($item)) {
                return false;
            }

            $price = $item['price'] ?? null;
            $quantity = $item['quantity'] ?? null;

            if (! is_numeric($price) || ! is_numeric($quantity)) {
                return false;
            }

            $total += (int) round((float) $price) * (int) $quantity;
        }

        return $total === $amount;
    }
}
