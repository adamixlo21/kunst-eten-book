<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Refund;
use App\Models\Withdrawal;
use BackedEnum;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class RefundSynchronizationService
{
    private const TERMINAL_STATUSES = [
        'refunded',
        'failed',
        'canceled',
    ];

    private const REMOTE_STATUSES = [
        'queued',
        'pending',
        'processing',
        'refunded',
        'failed',
        'canceled',
    ];

    private const ACTIVE_STATUS_RANK = [
        'queued' => 1,
        'pending' => 2,
        'processing' => 3,
    ];

    public function __construct(
        private readonly MollieRefundService $mollie
    ) {
    }

    /**
     * Retrieve and synchronize an existing Mollie refund.
     */
    public function synchronize(Refund $refund): bool
    {
        $refund->refresh();

        $remoteRefund = $this->mollie->findRefund(
            $refund
        );

        if (!$remoteRefund) {
            return false;
        }

        $this->applyRemoteRefund(
            $refund,
            $remoteRefund
        );

        return true;
    }

    /**
     * Normalize a Mollie enum or string.
     */
    private function normalizeValue($value): string
    {
        return $value instanceof BackedEnum
            ? (string) $value->value
            : (string) $value;
    }

    /**
     * Apply verified Mollie refund information.
     */
    public function applyRemoteRefund(
        Refund $refund,
               $remoteRefund
    ): void {
        $order = $refund->order;

        $remoteStatus = $this->normalizeValue(
            $remoteRefund->status
        );

        $remoteMode = $this->normalizeValue(
            $remoteRefund->mode
        );

        // Verify the refund belongs to the original payment.
        if (
            !$order
            || empty($remoteRefund->id)
            || $remoteRefund->paymentId !== $order->mollie_payment_id
            || $remoteRefund->amount->currency !== $refund->currency
            || $remoteRefund->amount->value !== (string) $refund->amount
            || $remoteMode !== 'test'
        ) {
            throw new RuntimeException(
                'Mollie refund information does not match.'
            );
        }

        if (!in_array(
            $remoteStatus,
            self::REMOTE_STATUSES,
            true
        )) {
            throw new RuntimeException(
                'Unknown Mollie refund status.'
            );
        }

        DB::transaction(function () use (
            $refund,
            $remoteRefund,
            $remoteStatus
        ) {
            // Always lock records in the same order:
            // Order -> Withdrawal -> Refund.
            $lockedOrder = Order::query()
                ->whereKey($refund->order_id)
                ->lockForUpdate()
                ->firstOrFail();

            $notice = Withdrawal::query()
                ->whereKey($refund->withdrawal_id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedRefund = Refund::query()
                ->whereKey($refund->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Verify relationships after acquiring the locks.
            if (
                (int) $notice->order_id !== (int) $lockedOrder->id

                || (int) $lockedRefund->order_id
                !== (int) $lockedOrder->id

                || (int) $lockedRefund->withdrawal_id
                !== (int) $notice->id

                || $remoteRefund->paymentId
                !== $lockedOrder->mollie_payment_id

                || $remoteRefund->amount->currency
                !== $lockedRefund->currency

                || $remoteRefund->amount->value
                !== (string) $lockedRefund->amount
            ) {
                throw new RuntimeException(
                    'Refund relationships do not match.'
                );
            }

            // Resolved invalid and duplicate withdrawals
            // should never have an associated refund.
            if (in_array(
                $notice->status,
                Withdrawal::RESOLVED_STATUSES,
                true
            )) {
                throw new RuntimeException(
                    'A refund is associated with a resolved withdrawal.'
                );
            }

            if (!$notice->verified_at) {
                throw new RuntimeException(
                    'The withdrawal has not been verified.'
                );
            }

            $metadata = (array) (
                $remoteRefund->metadata ?? []
            );

            // Verify the existing remote ID when available.
            if ($lockedRefund->mollie_refund_id) {
                if (
                    $lockedRefund->mollie_refund_id
                    !== $remoteRefund->id
                ) {
                    throw new RuntimeException(
                        'The Mollie refund ID does not match.'
                    );
                }
            } else {
                // Recover a refund using its original
                // persistent database reference.
                if (
                    ($metadata['refund_reference'] ?? null)
                    !== $lockedRefund->reference
                ) {
                    throw new RuntimeException(
                        'The refund reference does not match.'
                    );
                }
            }

            // Validate metadata whenever it is available.
            if (
                isset($metadata['refund_reference'])
                && $metadata['refund_reference']
                !== $lockedRefund->reference
            ) {
                throw new RuntimeException(
                    'Refund reference metadata does not match.'
                );
            }

            if (
                isset($metadata['order_id'])
                && (string) $metadata['order_id']
                !== (string) $lockedOrder->id
            ) {
                throw new RuntimeException(
                    'Refund order metadata does not match.'
                );
            }

            if (
                isset($metadata['withdrawal_id'])
                && (string) $metadata['withdrawal_id']
                !== (string) $notice->id
            ) {
                throw new RuntimeException(
                    'Refund withdrawal metadata does not match.'
                );
            }

            // Prevent the same Mollie refund from being
            // associated with multiple local records.
            $alreadyAssociated = Refund::query()
                ->where(
                    'mollie_refund_id',
                    $remoteRefund->id
                )
                ->where('id', '!=', $lockedRefund->id)
                ->exists();

            if ($alreadyAssociated) {
                throw new RuntimeException(
                    'The Mollie refund is already associated with another record.'
                );
            }

            // Protect terminal financial statuses.
            if (in_array(
                $lockedRefund->status,
                self::TERMINAL_STATUSES,
                true
            )) {
                // Conflicting terminal results require manual review.
                if (
                    in_array(
                        $remoteStatus,
                        self::TERMINAL_STATUSES,
                        true
                    )
                    && $lockedRefund->status !== $remoteStatus
                ) {
                    throw new RuntimeException(
                        'Conflicting terminal refund statuses require review.'
                    );
                }

                return;
            }

            // Ignore apparent backwards transitions between
            // active statuses.
            $currentRank =
                self::ACTIVE_STATUS_RANK[
                $lockedRefund->status
                ] ?? null;

            $remoteRank =
                self::ACTIVE_STATUS_RANK[
                $remoteStatus
                ] ?? null;

            if (
                $currentRank !== null
                && $remoteRank !== null
                && $remoteRank < $currentRank
            ) {
                return;
            }

            // Associate the verified Mollie refund.
            $lockedRefund->mollie_refund_id =
                $remoteRefund->id;

            $lockedRefund->status = $remoteStatus;

            // Mollie has confirmed the completed refund.
            if ($remoteStatus === 'refunded') {
                $lockedRefund->refunded_at ??= now();

                $notice->update([
                    'status' => 'closed',

                    'closed_at' =>
                        $notice->closed_at ?? now(),
                ]);
            }

            $lockedRefund->save();
        });
    }
}
