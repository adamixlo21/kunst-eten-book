<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Withdrawal extends Model
{
    public const RESOLVED_STATUSES = [
        'duplicate',
        'invalid',
    ];

    protected $fillable = [
        'order_id',
        'reference',
        'order_number',
        'name',
        'email',
        'quantity',
        'reason',
        'status',
        'submitted_at',
        'return_received_at',
        'closed_at',
        'admin_notes',
        'confirmation_email_sent_at',
        'verified_at',
        'verified_by',
        'return_evidence_received_at',

        // Resolution information
        'duplicate_of_id',
        'resolution_reason',
        'resolved_at',
        'resolved_by',
    ];

    protected $casts = [
        'quantity' => 'integer',
        'submitted_at' => 'datetime',
        'return_received_at' => 'datetime',
        'closed_at' => 'datetime',
        'confirmation_email_sent_at' => 'datetime',
        'verified_at' => 'datetime',
        'return_evidence_received_at' => 'datetime',
        'resolved_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class);
    }

    public function duplicateOf(): BelongsTo
    {
        return $this->belongsTo(
            self::class,
            'duplicate_of_id'
        );
    }

    public function duplicates(): HasMany
    {
        return $this->hasMany(
            self::class,
            'duplicate_of_id'
        );
    }

    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'resolved_by'
        );
    }

    public function isResolved(): bool
    {
        return in_array(
            $this->status,
            self::RESOLVED_STATUSES,
            true
        );
    }
}
