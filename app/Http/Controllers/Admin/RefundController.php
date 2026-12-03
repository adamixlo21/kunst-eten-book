<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Refund;
use App\Models\Withdrawal;
use App\Services\MollieRefundService;
use App\Services\RefundSynchronizationService;
use BackedEnum;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class RefundController extends Controller
{
    public function store(
        Request $request,
        Withdrawal $withdrawal,
        MollieRefundService $service,
        RefundSynchronizationService $synchronization
    ) {
        $redirect = route(
            'admin.withdrawals.show',
            $withdrawal
        );

        try {
            Validator::make($request->all(), [
                'confirmed' => ['required', 'accepted'],
                'retry_confirmed' => ['sometimes', 'boolean'],
            ])->validate();

            if (!$withdrawal->order_id) {
                throw ValidationException::withMessages([
                    'refund' =>
                        'No associated order was found.',
                ]);
            }

            $order = Order::findOrFail(
                $withdrawal->order_id
            );

            if (
                !$withdrawal->verified_at
                || $withdrawal->status !== 'refund_pending'
                || $order->status !== 'paid'
            ) {
                throw ValidationException::withMessages([
                    'refund' =>
                        'The withdrawal is not ready for a refund.',
                ]);
            }

            $previousRefunds = Refund::query()
                ->where('order_id', $order->id)
                ->orderBy('id')
                ->get();

            // Block active, uncertain and completed refunds.
            foreach ($previousRefunds as $previousRefund) {
                if ($previousRefund->blocksNewRefund()) {
                    throw ValidationException::withMessages([
                        'refund' =>
                            'An existing refund blocks another refund attempt. Synchronize it with Mollie first.',
                    ]);
                }
            }

            $isRetry = $previousRefunds->isNotEmpty();

            // Retrying requires separate authorization.
            if (
                $isRetry
                && !$request->boolean('retry_confirmed')
            ) {
                throw ValidationException::withMessages([
                    'retry_confirmed' =>
                        'Confirm that you have reviewed the previous refund attempts.',
                ]);
            }

            // Validate the payment and previous attempts
            // before reserving another refund.
            try {
                $service->validatePayment($order);

                foreach (
                    $previousRefunds as $previousRefund
                ) {
                    $remoteRefund = $service->findRefund(
                        $previousRefund
                    );

                    if (!$remoteRefund) {
                        throw new RuntimeException(
                            'A previous refund could not be located in Mollie.'
                        );
                    }

                    $remoteStatus =
                        $remoteRefund->status instanceof BackedEnum
                            ? $remoteRefund->status->value
                            : $remoteRefund->status;

                    // Never authorize a retry if Mollie
                    // reports a non-retryable status.
                    if (
                        !in_array(
                            $remoteStatus,
                            Refund::RETRYABLE_STATUSES,
                            true
                        )
                        || $remoteStatus
                        !== $previousRefund->status
                    ) {
                        throw new RuntimeException(
                            'A previous refund status requires reconciliation.'
                        );
                    }

                    // Validate ID, payment, amount, mode
                    // and metadata using the shared service.
                    $synchronization->applyRemoteRefund(
                        $previousRefund,
                        $remoteRefund
                    );
                }

            } catch (Throwable $exception) {
                report($exception);

                throw ValidationException::withMessages([
                    'refund' =>
                        'The payment or previous refund attempts could not be verified. Review Mollie before continuing.',
                ]);
            }

            // Remember exactly which previous attempts
            // were checked before the database transaction.
            $verifiedAttempts = $previousRefunds
                ->map(fn (Refund $refund) => [
                    'id' => $refund->id,
                    'status' => $refund->status,
                    'reference' => $refund->reference,
                    'mollie_refund_id' =>
                        $refund->mollie_refund_id,
                ])
                ->all();

            $refund = DB::transaction(function () use (
                $withdrawal,
                $order,
                $verifiedAttempts
            ) {
                $lockedOrder = Order::query()
                    ->whereKey($order->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $notice = Withdrawal::query()
                    ->whereKey($withdrawal->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                // Recheck the withdrawal inside the lock.
                if (
                    (int) $notice->order_id
                    !== (int) $lockedOrder->id
                    || !$notice->verified_at
                    || $notice->status !== 'refund_pending'
                ) {
                    throw ValidationException::withMessages([
                        'refund' =>
                            'The withdrawal is not ready for a refund.',
                    ]);
                }

                // Recheck payment information.
                if (
                    $lockedOrder->status !== 'paid'
                    || !$lockedOrder->mollie_payment_id
                    || $lockedOrder->total_price <= 0
                    || $lockedOrder->mollie_payment_id
                    !== $order->mollie_payment_id
                    || $lockedOrder->total_price
                    !== $order->total_price
                ) {
                    throw ValidationException::withMessages([
                        'refund' =>
                            'The payment information has changed or is invalid.',
                    ]);
                }

                // Only full-order refunds are supported.
                if (
                    (int) $notice->quantity
                    !== (int) $lockedOrder->quantity
                ) {
                    throw ValidationException::withMessages([
                        'refund' =>
                            'Only full-order refunds are currently supported.',
                    ]);
                }

                $requiresReturn =
                    $lockedOrder->shipped_at !== null
                    || in_array(
                        $lockedOrder->fulfillment_status,
                        ['shipped', 'completed'],
                        true
                    );

                if (
                    $requiresReturn
                    && !$notice->return_received_at
                    && !$notice->return_evidence_received_at
                ) {
                    throw ValidationException::withMessages([
                        'refund' =>
                            'Register the return or sufficient evidence first.',
                    ]);
                }

                // Recheck all refund attempts after
                // acquiring the order lock.
                $currentRefunds = Refund::query()
                    ->where('order_id', $lockedOrder->id)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                foreach ($currentRefunds as $existingRefund) {
                    if ($existingRefund->blocksNewRefund()) {
                        throw ValidationException::withMessages([
                            'refund' =>
                                'A refund already exists for this order.',
                        ]);
                    }
                }

                $currentAttempts = $currentRefunds
                    ->map(fn (Refund $refund) => [
                        'id' => $refund->id,
                        'status' => $refund->status,
                        'reference' => $refund->reference,
                        'mollie_refund_id' =>
                            $refund->mollie_refund_id,
                    ])
                    ->all();

                // Reject requests if another administrator
                // changed the refund history during verification.
                if ($currentAttempts !== $verifiedAttempts) {
                    throw ValidationException::withMessages([
                        'refund' =>
                            'The refund history has changed. Refresh the page and review the refund attempts again.',
                    ]);
                }

                // Every authorized attempt receives
                // its own persistent UUID.
                return Refund::create([
                    'order_id' => $lockedOrder->id,

                    'withdrawal_id' => $notice->id,

                    'reference' => (string) Str::uuid(),

                    'amount' => $lockedOrder->total_price,

                    'currency' => 'EUR',

                    'status' => 'submitting',

                    'description' =>
                        'Withdrawal refund - Order #'
                        . $lockedOrder->id,
                ]);
            });

        } catch (ValidationException $exception) {
            throw $exception->redirectTo($redirect);
        }

        // Submit the reserved refund to Mollie.
        try {
            $remoteRefund = $service->createRefund(
                $refund
            );

            $synchronization->applyRemoteRefund(
                $refund,
                $remoteRefund
            );

        } catch (Throwable $exception) {
            // The request may already have reached Mollie.
            // Never automatically submit another refund.
            Refund::query()
                ->whereKey($refund->id)
                ->where('status', 'submitting')
                ->update([
                    'status' => 'uncertain',
                ]);

            Log::error(
                'Mollie refund requires reconciliation',
                [
                    'refund_id' => $refund->id,
                    'order_id' => $refund->order_id,
                    'reference' => $refund->reference,
                    'error' => $exception->getMessage(),
                ]
            );

            return redirect()
                ->route(
                    'admin.withdrawals.show',
                    $withdrawal
                )
                ->with(
                    'error',
                    'The refund result is uncertain. Synchronize with Mollie before attempting another refund.'
                );
        }

        $refund->refresh();

        // Handle immediately failed or canceled results.
        if ($refund->isRetryable()) {
            return redirect()
                ->route(
                    'admin.withdrawals.show',
                    $withdrawal
                )
                ->with(
                    'error',
                    'Mollie reported that the refund '
                    . $refund->status
                    . '. Review the attempt before retrying.'
                );
        }

        return redirect()
            ->route(
                'admin.withdrawals.show',
                $withdrawal
            )
            ->with(
                'success',
                ($isRetry
                    ? 'New refund attempt submitted.'
                    : 'Refund submitted successfully.')
                . ' Current status: '
                . $refund->status
            );
    }

    public function synchronize(
        Withdrawal $withdrawal,
        Refund $refund,
        RefundSynchronizationService $synchronization
    ) {
        // Ensure the refund belongs to this withdrawal.
        abort_unless(
            (int) $refund->withdrawal_id
            === (int) $withdrawal->id
            && (int) $refund->order_id
            === (int) $withdrawal->order_id,
            404
        );

        try {
            $found = $synchronization->synchronize(
                $refund
            );

            if (!$found) {
                return redirect()
                    ->route(
                        'admin.withdrawals.show',
                        $withdrawal
                    )
                    ->with(
                        'error',
                        'No matching Mollie refund was found. Review the Mollie dashboard. Do not retry an uncertain refund.'
                    );
            }

        } catch (Throwable $exception) {
            report($exception);

            return redirect()
                ->route(
                    'admin.withdrawals.show',
                    $withdrawal
                )
                ->with(
                    'error',
                    'The refund could not be synchronized. Manual review may be required.'
                );
        }

        return redirect()
            ->route(
                'admin.withdrawals.show',
                $withdrawal
            )
            ->with(
                'success',
                'Refund status synchronized. Current status: '
                . $refund->fresh()->status
            );
    }
}
