<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\OrderShipped;
use App\Models\Order;
use App\Models\Withdrawal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class OrderController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('admin/orders/index', [
            'orders' => Order::query()
                ->latest()
                ->get(),
        ]);
    }

    public function show(Order $order): Response
    {
        return Inertia::render('admin/orders/show', [
            'order' => $order,

            'fulfillment_block' =>
                $this->getFulfillmentBlock($order),
        ]);
    }

    /**
     * Determine whether fulfillment is allowed.
     */
    private function getFulfillmentBlock(Order $order): ?array
    {
        // Only paid orders can be fulfilled.
        if ($order->status !== 'paid') {
            return [
                'reason' => 'unpaid',

                'message' =>
                    'Only paid orders can be fulfilled.',

                'withdrawal_id' => null,
            ];
        }

        // Find an existing withdrawal, excluding notices
        // that have been resolved as duplicate or invalid.
        $withdrawal = $order->withdrawals()
            ->whereNotIn(
                'status',
                Withdrawal::RESOLVED_STATUSES
            )
            ->orderByRaw(
                'CASE WHEN verified_at IS NOT NULL THEN 0 ELSE 1 END'
            )
            ->oldest('id')
            ->first();

        // Completed refunds must prevent further fulfillment.
        $refunded = $order->refunds()
            ->where('status', 'refunded')
            ->exists();

        if ($refunded) {
            return [
                'reason' => 'refunded',

                'message' =>
                    'This order has been refunded. '
                    .'Further fulfillment is blocked.',

                'withdrawal_id' => $withdrawal?->id,
            ];
        }

        // Prevent fulfillment while a refund is being processed
        // or requires investigation.
        $activeRefund = $order->refunds()
            ->whereNotIn('status', [
                'failed',
                'canceled',
                'refunded',
            ])
            ->exists();

        if ($activeRefund) {
            return [
                'reason' => 'refund_pending',

                'message' =>
                    'A refund is pending or requires review. '
                    .'Do not ship this order.',

                'withdrawal_id' => $withdrawal?->id,
            ];
        }

        // Prevent shipping while a legitimate or
        // unresolved withdrawal exists.
        if ($withdrawal) {
            return [
                'reason' => $withdrawal->verified_at
                    ? 'withdrawal_verified'
                    : 'withdrawal_unverified',

                'message' => $withdrawal->verified_at
                    ? 'This order has a verified withdrawal. '
                    .'Further fulfillment is blocked.'
                    : 'A withdrawal notice has been received. '
                    .'Review the notice before fulfilling this order.',

                'withdrawal_id' => $withdrawal->id,
            ];
        }

        // No blocking withdrawals or refunds exist.
        return null;
    }

    /**
     * Payment status is managed by Mollie.
     */
    public function updateStatus(
        Request $request,
        Order $order
    ) {
        abort(
            403,
            'Payment status is managed by Mollie.'
        );
    }

    /**
     * Update fulfillment and delivery information.
     */
    public function updateFulfillment(
        Request $request,
        Order $order
    ) {
        $validated = $request->validate([
            'fulfillment_status' => [
                'required',
                Rule::in([
                    'unfulfilled',
                    'processing',
                    'shipped',
                    'completed',
                ]),
            ],

            'shipping_carrier' => [
                'nullable',
                'string',
                'max:100',
            ],

            'tracking_number' => [
                'nullable',
                'string',
                'max:255',
            ],

            'tracking_url' => [
                'nullable',
                'url:https',
                'max:2048',
            ],
        ]);

        $newStatus = $validated['fulfillment_status'];

        $shouldSendEmail = DB::transaction(function () use (
            $order,
            $validated,
            $newStatus
        ) {
            $lockedOrder = Order::query()
                ->whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Check fulfillment restrictions while
            // holding the order lock.
            $fulfillmentBlock = $this->getFulfillmentBlock(
                $lockedOrder
            );

            if ($fulfillmentBlock) {
                throw ValidationException::withMessages([
                    'fulfillment_status' =>
                        $fulfillmentBlock['message'],
                ])->redirectTo(
                    route('admin.orders.show', [
                        'order' => $order->id,
                    ])
                );
            }

            // Prevent backwards status changes.
            $statusOrder = [
                'unfulfilled' => 0,
                'processing' => 1,
                'shipped' => 2,
                'completed' => 3,
            ];

            $currentStatus = $lockedOrder->fulfillment_status
                ?? 'unfulfilled';

            if (
                !isset($statusOrder[$currentStatus])
                || $statusOrder[$newStatus]
                < $statusOrder[$currentStatus]
            ) {
                throw ValidationException::withMessages([
                    'fulfillment_status' =>
                        'Fulfillment cannot be moved backwards.',
                ])->redirectTo(
                    route('admin.orders.show', [
                        'order' => $order->id,
                    ])
                );
            }

            // An order must be shipped before it can
            // be marked as completed.
            if (
                $newStatus === 'completed'
                && !in_array(
                    $currentStatus,
                    ['shipped', 'completed'],
                    true
                )
            ) {
                throw ValidationException::withMessages([
                    'fulfillment_status' =>
                        'The order must be shipped before '
                        .'it can be completed.',
                ])->redirectTo(
                    route('admin.orders.show', [
                        'order' => $order->id,
                    ])
                );
            }

            // Save tracking information.
            foreach ([
                         'shipping_carrier',
                         'tracking_number',
                         'tracking_url',
                     ] as $field) {
                if (array_key_exists($field, $validated)) {
                    $lockedOrder->{$field} =
                        $validated[$field];
                }
            }

            $lockedOrder->fulfillment_status = $newStatus;

            // Record the first shipment date.
            if (
                $newStatus === 'shipped'
                && !$lockedOrder->shipped_at
            ) {
                $lockedOrder->shipped_at = now();
            }

            // Record the delivery date.
            if (
                $newStatus === 'completed'
                && !$lockedOrder->delivered_at
            ) {
                $lockedOrder->delivered_at = now();
            }

            // Claim the shipping email before sending it.
            // This prevents duplicate shipping emails.
            $shouldSend =
                $newStatus === 'shipped'
                && $lockedOrder->shipping_email_status
                === 'pending'
                && $lockedOrder->shipping_email_sent_at
                === null;

            if ($shouldSend) {
                $lockedOrder->shipping_email_status =
                    'sending';
            }

            $lockedOrder->save();

            return $shouldSend;
        });

        if (!$shouldSendEmail) {
            return redirect()
                ->route('admin.orders.show', [
                    'order' => $order->id,
                ])
                ->with(
                    'success',
                    'Fulfillment and tracking information '
                    .'updated successfully.'
                );
        }

        // Send the email outside the database transaction.
        try {
            $order->refresh();

            Mail::to($order->email)->send(
                new OrderShipped($order)
            );

            $order->update([
                'shipping_email_status' => 'sent',
                'shipping_email_sent_at' => now(),
            ]);

        } catch (\Throwable $exception) {
            Order::query()
                ->whereKey($order->id)
                ->where('shipping_email_status', 'sending')
                ->update([
                    'shipping_email_status' => 'uncertain',
                ]);

            Log::error(
                'Shipping email delivery uncertain or failed',
            );

            return redirect()
                ->route('admin.orders.show', [
                    'order' => $order->id,
                ])
                ->with(
                    'warning',
                    'The order and tracking information were saved, '
                    .'but email delivery could not be confirmed. '
                    .'Check Resend before retrying.'
                );
        }

        return redirect()
            ->route('admin.orders.show', [
                'order' => $order->id,
            ])
            ->with(
                'success',
                'Order marked as shipped and confirmation '
                .'email sent.'
            );
    }
}
