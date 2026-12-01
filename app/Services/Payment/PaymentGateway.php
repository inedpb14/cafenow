<?php

declare(strict_types=1);

namespace App\Services\Payment;

interface PaymentGateway
{
    public function isDummyMode(): bool;

    public function assertConfigured(): void;

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function createTransaction(array $params): array;

    public function verifySignature(
        string $orderId,
        string $statusCode,
        string $grossAmount,
        string $signatureKey,
    ): bool;

    /**
     * @return array<string, mixed>
     */
    public function refund(string $orderId, float $amount, ?string $refundKey = null): array;

    /**
     * @return array<string, mixed>
     */
    public function status(string $orderId): array;
}
