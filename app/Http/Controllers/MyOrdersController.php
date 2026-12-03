<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\Withdrawal;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;

class MyOrdersController extends Controller
{
    public function index(Request $request)
    {
        $email = $this->verifiedEmail($request);

        if (!$email) {
            return Inertia::render('orders/access')
                ->toResponse($request)
                ->header('Cache-Control', 'no-store, private')
                ->header('Referrer-Policy', 'no-referrer');
        }

        $orders = Order::query()
            ->whereRaw('LOWER(email) = ?', [$email])
            ->whereNotNull('mollie_payment_id')
            ->with($this->customerRelations($email))
            ->latest()
            ->get([
                'id',
                'quantity',
                'total_price',
                'status',
                'fulfillment_status',
                'created_at',
            ])
            ->map(function (Order $order) {
                return [
                    'id' => $order->id,

                    'quantity' => $order->quantity,

                    'total_price' => $order->total_price,

                    'status' => $order->status,

                    'fulfillment_status' =>
                        $order->fulfillment_status,

                    'created_at' => $order->created_at,

                    ...$this->withdrawalInformation($order),
                ];
            });

        return Inertia::render('orders/index', [
            'email' => $email,
            'orders' => $orders,
        ])
            ->toResponse($request)
            ->header('Cache-Control', 'no-store, private')
            ->header('Referrer-Policy', 'no-referrer');
    }

    public function show(
        Request $request,
        string $order
    ) {
        $email = $this->verifiedEmail($request);

        if (!$email) {
            return redirect()
                ->route('orders.index')
                ->with(
                    'error',
                    'Please request a new access link.'
                );
        }

        $customerOrder = Order::query()
            ->whereKey($order)
            ->whereRaw('LOWER(email) = ?', [$email])
            ->whereNotNull('mollie_payment_id')
            ->with($this->customerRelations($email))
            ->firstOrFail([
                'id',
                'name',
                'email',
                'address',
                'postal_code',
                'city',
                'quantity',
                'total_price',
                'status',
                'fulfillment_status',
                'shipping_carrier',
                'tracking_number',
                'tracking_url',
                'shipped_at',
                'delivered_at',
                'created_at',
            ]);

        return Inertia::render('orders/show', [
            'order' => [
                ...$customerOrder->attributesToArray(),

                ...$this->withdrawalInformation(
                    $customerOrder
                ),
            ],
        ])
            ->toResponse($request)
            ->header('Cache-Control', 'no-store, private')
            ->header('Referrer-Policy', 'no-referrer');
    }

    /**
     * Load only customer-visible withdrawal and refund fields.
     */
    private function customerRelations(
        string $email
    ): array {
        return [
            'withdrawals' => function ($query) use ($email) {
                $query
                    ->whereRaw('LOWER(email) = ?', [$email])

                    // Hide internal duplicate and invalid records.
                    ->whereNotIn(
                        'status',
                        Withdrawal::RESOLVED_STATUSES
                    )

                    // Prefer verified withdrawals.
                    ->orderByRaw(
                        'CASE WHEN verified_at IS NOT NULL THEN 0 ELSE 1 END'
                    )

                    ->oldest('submitted_at')
                    ->oldest('id')
                    ->select([
                        'id',
                        'order_id',
                        'reference',
                        'status',
                        'submitted_at',
                        'verified_at',
                        'return_received_at',
                        'return_evidence_received_at',
                        'closed_at',
                    ]);
            },

            'refunds' => function ($query) {
                $query
                    ->latest('id')
                    ->select([
                        'id',
                        'order_id',
                        'withdrawal_id',
                        'amount',
                        'currency',
                        'status',
                        'refunded_at',
                    ]);
            },
        ];
    }

    /**
     * Build safe withdrawal and refund information.
     */
    private function withdrawalInformation(
        Order $order
    ): array {
        $withdrawal = $order->withdrawals->first();

        $refunds = $order->refunds;

        $completedRefunds = $refunds->where(
            'status',
            'refunded'
        );

        // Calculate completed refunds in integer cents.
        // The monetary model fields use two decimal places.
        $refundedAmount = $completedRefunds->sum(
            fn ($refund) => (int) str_replace(
                '.',
                '',
                (string) $refund->amount
            )
        );

        $orderTotal = (int) str_replace(
            '.',
            '',
            (string) $order->total_price
        );

        $activeRefund = $refunds->first(
            fn ($refund) => in_array(
                $refund->status,
                [
                    'created',
                    'submitting',
                    'uncertain',
                    'queued',
                    'pending',
                    'processing',
                ],
                true
            )
        );

        $latestRefund = $refunds->first();

        $refundStatus = null;

        // A full completed refund takes priority.
        if (
            $refundedAmount > 0
            && $refundedAmount >= $orderTotal
        ) {
            $refundStatus = 'refunded';

        } elseif ($activeRefund) {
            $refundStatus = in_array(
                $activeRefund->status,
                [
                    'created',
                    'submitting',
                    'uncertain',
                ],
                true
            )
                ? 'under_review'
                : 'pending';

        } elseif ($refundedAmount > 0) {
            $refundStatus = 'partially_refunded';

        } elseif ($latestRefund) {
            // Failed, canceled or unexpected refund states
            // require administrator review.
            $refundStatus = 'under_review';

        } elseif ($withdrawal?->status === 'refund_pending') {
            $refundStatus = 'awaiting_refund';
        }

        return [
            'withdrawal' => $withdrawal ? [
                'reference' =>
                    $withdrawal->reference,

                'status' =>
                    $withdrawal->status,

                'submitted_at' =>
                    $withdrawal->submitted_at,

                'verified_at' =>
                    $withdrawal->verified_at,

                'return_received_at' =>
                    $withdrawal->return_received_at,

                'return_evidence_received_at' =>
                    $withdrawal->return_evidence_received_at,

                'closed_at' =>
                    $withdrawal->closed_at,

            ] : null,

            'refund_status' => $refundStatus,

            'refunded_amount' => number_format(
                $refundedAmount / 100,
                2,
                '.',
                ''
            ),

            'refunded_at' => $completedRefunds
                ->sortByDesc('refunded_at')
                ->first()?->refunded_at,

            // Allow a new withdrawal when only invalid
            // or duplicate notices exist and there are no refunds.
            'can_withdraw' =>
                $order->status === 'paid'
                && !$withdrawal
                && $refunds->isEmpty(),
        ];
    }

    /**
     * Get the verified customer email from the session.
     */
    private function verifiedEmail(
        Request $request
    ): ?string {
        $email = $request->session()->get(
            'order_access_email'
        );

        $expiresAt = (int) $request->session()->get(
            'order_access_expires_at',
            0
        );

        if (
            !is_string($email)
            || trim($email) === ''
            || $expiresAt <= now()->timestamp
        ) {
            $request->session()->forget([
                'order_access_email',
                'order_access_expires_at',
            ]);

            return null;
        }

        return Str::lower(trim($email));
    }
}
