<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Refund;
use BackedEnum;
use Mollie\Laravel\Facades\Mollie;
use RuntimeException;

class MollieRefundService
{
    /**
     * Retrieve the original Mollie payment.
     */
    public function getPayment(Order $order)
    {
        if (!$order->mollie_payment_id) {
            throw new RuntimeException(
                'No Mollie payment is associated with this order.'
            );
        }

        return Mollie::api()->payments->get(
            $order->mollie_payment_id
        );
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
     * Prevent live refunds during development.
     */
    private function ensureTestMode($payment): void
    {
        if ($this->normalizeValue($payment->mode) !== 'test') {
            throw new RuntimeException(
                'Live refunds are disabled during development.'
            );
        }
    }

    /**
     * Verify the original payment before issuing a refund.
     */
    public function validatePayment(Order $order)
    {
        $payment = $this->getPayment($order);

        $this->ensureTestMode($payment);

        if ($payment->id !== $order->mollie_payment_id) {
            throw new RuntimeException(
                'The Mollie payment ID does not match the order.'
            );
        }

        if (!$payment->isPaid()) {
            throw new RuntimeException(
                'The original payment has not been completed.'
            );
        }

        if (
            $payment->amount->currency !== 'EUR'
            || $payment->amount->value !== (string) $order->total_price
        ) {
            throw new RuntimeException(
                'The original payment amount does not match the order.'
            );
        }

        return $payment;
    }

    /**
     * Create a full refund through Mollie.
     */
    public function createRefund(Refund $refund)
    {
        $refund->refresh();

        // Never submit an uncertain, completed or failed refund again.
        if ($refund->status !== 'submitting') {
            throw new RuntimeException(
                'This refund is not available for submission.'
            );
        }

        if ($refund->mollie_refund_id) {
            throw new RuntimeException(
                'A Mollie refund is already associated with this record.'
            );
        }

        if (!$refund->reference) {
            throw new RuntimeException(
                'The refund does not have an idempotency reference.'
            );
        }

        $order = $refund->order;

        if (!$order) {
            throw new RuntimeException(
                'The refund does not have an associated order.'
            );
        }

        $payment = $this->validatePayment($order);

        // Only full-order refunds are currently supported.
        if (
            $refund->currency !== 'EUR'
            || (string) $refund->amount !== $payment->amount->value
        ) {
            throw new RuntimeException(
                'The refund amount does not match the original payment.'
            );
        }

        // Check all existing refunds, including additional pages.
        $matchingRefund = null;

        $conflictingRefund = false;

        foreach (
            $payment->refunds()->getAutoIterator()
            as $existingRefund
        ) {
            $metadata = (array) (
                $existingRefund->metadata ?? []
            );

            // Recover an already-created refund using its
            // persistent local reference.
            if (
                ($metadata['refund_reference'] ?? null)
                === $refund->reference
            ) {
                if ($matchingRefund !== null) {
                    throw new RuntimeException(
                        'Multiple Mollie refunds share the same reference.'
                    );
                }

                $matchingRefund = $existingRefund;

                continue;
            }

            $existingStatus = $this->normalizeValue(
                $existingRefund->status
            );

            // A different active or completed refund must
            // be reviewed before another refund is created.
            if (!in_array(
                $existingStatus,
                ['failed', 'canceled'],
                true
            )) {
                $conflictingRefund = true;
            }
        }

        if ($conflictingRefund) {
            throw new RuntimeException(
                'An existing Mollie refund requires review.'
            );
        }

        if ($matchingRefund !== null) {
            return $matchingRefund;
        }

        // Check the remaining refundable amount.
        if (
            !$payment->amountRemaining
            || $payment->amountRemaining->currency !== 'EUR'
            || $this->toCents(
                $payment->amountRemaining->value
            ) < $this->toCents(
                (string) $refund->amount
            )
        ) {
            throw new RuntimeException(
                'The remaining refundable amount is insufficient.'
            );
        }

        // Use the existing persistent UUID as the
        // Mollie API idempotency key.
        //
        // Set the key immediately before the POST request.
        $client = $payment->getConnector();

        $client->setIdempotencyKey(
            $refund->reference
        );

        try {
            return $payment->refund([
                'amount' => [
                    'currency' => $refund->currency,
                    'value' => (string) $refund->amount,
                ],

                'description' => $refund->description,

                'metadata' => [
                    'refund_reference' => $refund->reference,
                    'order_id' => $refund->order_id,
                    'withdrawal_id' => $refund->withdrawal_id,
                ],
            ]);

        } finally {
            // Prevent the custom key from being reused by
            // another operation on the same API client.
            $client->setIdempotencyKey(null);
        }
    }

    /**
     * Find an existing refund in Mollie.
     *
     * This method never creates a refund.
     */
    public function findRefund(Refund $refund)
    {
        $order = $refund->order;

        if (!$order) {
            throw new RuntimeException(
                'The refund does not have an associated order.'
            );
        }

        $payment = $this->getPayment($order);

        $this->ensureTestMode($payment);

        if ($payment->id !== $order->mollie_payment_id) {
            throw new RuntimeException(
                'The Mollie payment ID does not match.'
            );
        }

        // Retrieve a known Mollie refund directly.
        if ($refund->mollie_refund_id) {
            return $payment->getRefund(
                $refund->mollie_refund_id
            );
        }

        // Recover an uncertain refund using its metadata.
        // Search all result pages.
        $matchingRefund = null;

        foreach (
            $payment->refunds()->getAutoIterator()
            as $remoteRefund
        ) {
            $metadata = (array) (
                $remoteRefund->metadata ?? []
            );

            if (
                ($metadata['refund_reference'] ?? null)
                !== $refund->reference
            ) {
                continue;
            }

            if ($matchingRefund !== null) {
                throw new RuntimeException(
                    'Multiple Mollie refunds share the same reference.'
                );
            }

            $matchingRefund = $remoteRefund;
        }

        return $matchingRefund;
    }

    /**
     * Convert a two-decimal EUR amount to integer cents.
     */
    private function toCents(string $amount): int
    {
        if (!preg_match('/^\d+\.\d{2}$/D', $amount)) {
            throw new RuntimeException(
                'Invalid monetary amount.'
            );
        }

        return (int) str_replace('.', '', $amount);
    }
}
