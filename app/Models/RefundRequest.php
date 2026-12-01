<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $booking_id
 * @property int|null $payment_id
 * @property int $customer_id
 * @property string $amount
 * @property string $bank_name
 * @property string $account_number
 * @property string $account_holder_name
 * @property string $status
 * @property string|null $gateway_refund_id
 * @property Carbon|null $refund_requested_at
 * @property string $initiated_by
 * @property string|null $form_token
 * @property string|null $admin_notes
 * @property string|null $reason
 * @property string|null $transfer_proof
 * @property int|null $processed_by
 * @property Carbon|null $processed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Booking $booking
 * @property-read Payment|null $payment
 * @property-read User $customer
 */
class RefundRequest extends Model
{
    protected $fillable = [
        'booking_id', 'payment_id', 'customer_id', 'amount', 'bank_name',
        'account_number', 'account_holder_name', 'status',
        'gateway_refund_id', 'refund_requested_at',
        'initiated_by', 'form_token', 'admin_notes', 'reason', 'transfer_proof',
        'processed_by', 'processed_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'payment_id' => 'integer',
            'processed_by' => 'integer',
            'refund_requested_at' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Booking, $this>
     */
    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    /**
     * @return BelongsTo<Payment, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_id');
    }
}
