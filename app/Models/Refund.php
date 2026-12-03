<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Refund extends Model
{
    public const RETRYABLE_STATUSES = [
        'failed',
        'canceled',
    ];

    public const ACTIVE_STATUSES = [
        'created',
        'submitting',
        'uncertain',
        'queued',
        'pending',
        'processing',
    ];

    public const TERMINAL_STATUSES = [
        'refunded',
        'failed',
        'canceled',
    ];

    protected $fillable = [
        'order_id',
        'withdrawal_id',
        'reference',
        'mollie_refund_id',
        'amount',
        'currency',
        'status',
        'description',
        'refunded_at',
        'confirmation_email_sent_at',
        'confirmation_email_status',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'refunded_at' => 'datetime',
        'confirmation_email_sent_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function withdrawal(): BelongsTo
    {
        return $this->belongsTo(Withdrawal::class);
    }

    public function isRetryable(): bool
    {
        return in_array(
            $this->status,
            self::RETRYABLE_STATUSES,
            true
        );
    }

    public function isActive(): bool
    {
        return in_array(
            $this->status,
            self::ACTIVE_STATUSES,
            true
        );
    }

    public function isTerminal(): bool
    {
        return in_array(
            $this->status,
            self::TERMINAL_STATUSES,
            true
        );
    }

    public function isRefunded(): bool
    {
        return $this->status === 'refunded';
    }

    public function blocksNewRefund(): bool
    {
        return !$this->isRetryable();
    }
}
