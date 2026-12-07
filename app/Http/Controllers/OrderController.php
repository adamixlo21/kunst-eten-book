<?php

namespace App\Http\Controllers;

use App\Mail\NewOrderNotification;
use App\Mail\OrderConfirmation;
use App\Models\Order;
use BackedEnum;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Inertia\Inertia;
use Mollie\Laravel\Facades\Mollie;
use RuntimeException;
use Throwable;

class OrderController extends Controller
{
    public const BOOK_PRICE = 249.99;

    /**
     * Create an order and start the Mollie payment.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:255',
            ],

            'email' => [
                'required',
                'email',
                'max:255',
            ],

            'phone' => [
                'required',
                'string',
                'max:50',
            ],

            'address' => [
                'required',
                'string',
                'max:255',
            ],

            'postal_code' => [
                'required',
                'string',
                'max:20',
            ],

            'city' => [
                'required',
                'string',
                'max:100',
            ],

            'quantity' => [
                'required',
                'integer',
                'min:1',
            ],

            'checkout_token' => [
                'required',
                'uuid',
            ],
        ]);

        $token = $validated['checkout_token'];

        // Only accept tokens issued to this checkout session.
        $allowedTokens = $request->session()->get(
            'checkout_tokens',
            []
        );

        if (
            !is_array($allowedTokens)
            || !in_array($token, $allowedTokens, true)
        ) {
            return back()->withErrors([
                'checkout_token' =>
                    'Your checkout session has expired. Please reopen the checkout page.',
            ]);
        }

        $validated['email'] = mb_strtolower(
            trim($validated['email'])
        );

        // Calculate the price on the server.
        $totalCents = (int) round(
                self::BOOK_PRICE * 100
            ) * $validated['quantity'];

        $total = number_format(
            $totalCents / 100,
            2,
            '.',
            ''
        );

        // The unique database constraint prevents two orders
        // from being created with the same checkout token.
        $order = Order::query()->firstOrCreate(
            [
                'checkout_token' => $token,
            ],
            [
                ...$validated,
                'total_price' => $total,
                'status' => 'pending',
            ]
        );

        $isNewOrder = $order->wasRecentlyCreated;

        // Remember orders belonging to this checkout session.
        $checkoutOrders = $request->session()->get(
            'checkout_order_ids',
            []
        );

        $checkoutOrders[] = $order->id;

        $request->session()->put(
            'checkout_order_ids',
            array_values(
                array_unique($checkoutOrders)
            )
        );

        // An existing checkout token must never create
        // another Mollie payment.
        if (!$isNewOrder) {
            return redirect()->route(
                'checkout.success',
                [
                    'order' => $order->id,
                ]
            );
        }

        $paymentData = [
            'amount' => [
                'currency' => 'EUR',
                'value' => (string) $order->total_price,
            ],

            'description' =>
                'The Taste of Inspiration - Order #'
                . $order->id,

            'redirectUrl' => route(
                'payment.return',
                [
                    'order' => $order->id,
                ]
            ),

            'metadata' => [
                'order_id' => $order->id,
            ],
        ];

        if (app()->environment('production')) {
            $paymentData['webhookUrl'] = route(
                'mollie.webhook'
            );
        }

        try {
            // Use the persistent checkout token as the
            // Mollie API idempotency key.
            //
            // This provides additional protection against
            // duplicate payment creation.
            $client = Mollie::api();

            $client->setIdempotencyKey(
                $order->checkout_token
            );

            try {
                $payment = $client
                    ->payments
                    ->create($paymentData);

            } finally {
                // Prevent this custom idempotency key
                // from being reused by another operation.
                $client->setIdempotencyKey(null);
            }

            $order->update([
                'mollie_payment_id' => $payment->id,
            ]);

            $this->synchronizePayment(
                $order,
                $payment
            );

            $checkoutUrl = $payment->getCheckoutUrl();

            if (
                $order->fresh()->status === 'open'
                && $checkoutUrl
            ) {
                return Inertia::location(
                    $checkoutUrl
                );
            }

        } catch (Throwable $exception) {
            // The outcome may be uncertain.
            // Never automatically create another payment.
            Log::error(
                'Payment creation requires review',
                [
                    'order_id' => $order->id,
                    'error' => $exception->getMessage(),
                ]
            );

            return redirect()
                ->route(
                    'checkout.success',
                    [
                        'order' => $order->id,
                    ]
                )
                ->with(
                    'error',
                    'We could not confirm the payment setup. Please do not place another order until the payment has been checked.'
                );
        }

        return redirect()->route(
            'checkout.success',
            [
                'order' => $order->id,
            ]
        );
    }

    /**
     * Check the payment when the customer returns.
     */
    public function paymentReturn(
        Request $request,
        Order $order
    ) {
        if (!$this->ownsCheckoutOrder(
            $request,
            $order
        )) {
            return $this->redirectToOrderAccess();
        }

        return redirect()->route(
            'checkout.success',
            [
                'order' => $order->id,
            ]
        );
    }

    /**
     * Display and refresh the current payment status.
     */
    public function checkoutSuccess(
        Request $request,
        Order $order
    ) {
        if (!$this->ownsCheckoutOrder(
            $request,
            $order
        )) {
            return $this->redirectToOrderAccess();
        }

        $checkoutUrl = null;
        $paymentCheckFailed = false;
        $paymentVerified = false;
        $remoteStatus = null;

        if ($order->mollie_payment_id) {
            try {
                $payment = Mollie::api()
                    ->payments
                    ->get($order->mollie_payment_id);

                // Remember the latest status reported
                // directly by Mollie.
                $remoteStatus =
                    $payment->status instanceof BackedEnum
                        ? $payment->status->value
                        : $payment->status;

                $this->synchronizePayment(
                    $order,
                    $payment
                );

                $order->refresh();

                $paymentVerified = true;

                if ($order->status === 'open') {
                    $checkoutUrl =
                        $payment->getCheckoutUrl();
                }

            } catch (Throwable $exception) {
                $paymentCheckFailed = true;

                Log::error(
                    'Payment status verification failed',
                    [
                        'order_id' => $order->id,
                        'error' => $exception->getMessage(),
                    ]
                );
            }
        } else {
            $paymentCheckFailed = true;
        }

        $order->refresh();

        return Inertia::render('checkout-success', [
            'order' => [
                'id' => $order->id,

                'name' => $order->name,

                'quantity' => $order->quantity,

                'total_price' => $order->total_price,

                'status' => $order->status,
            ],

            'checkout_url' => $checkoutUrl,

            'payment_check_failed' =>
                $paymentCheckFailed,

            // Only allow a new checkout when Mollie
            // confirms the same retryable payment status
            // as the local order.
            'can_retry' =>
                $paymentVerified
                && !$paymentCheckFailed
                && $order->canRetryPayment()
                && $remoteStatus === $order->status,
        ])
            ->toResponse($request)
            ->header(
                'Cache-Control',
                'no-store, private'
            )
            ->header(
                'Referrer-Policy',
                'no-referrer'
            );
    }

    /**
     * Process payment notifications from Mollie.
     */
    public function webhook(Request $request)
    {
        $paymentId = $request->input('id');

        if (
            !is_string($paymentId)
            || !preg_match(
                '/^tr_[A-Za-z0-9]+$/D',
                $paymentId
            )
        ) {
            return response()->noContent();
        }

        $order = Order::query()
            ->where(
                'mollie_payment_id',
                $paymentId
            )
            ->first();

        if (!$order) {
            return response()->noContent();
        }

        try {
            // Never trust a status supplied by the webhook.
            // Retrieve it directly from Mollie.
            $payment = Mollie::api()
                ->payments
                ->get($paymentId);

            $this->synchronizePayment(
                $order,
                $payment
            );

        } catch (Throwable $exception) {
            Log::error(
                'Mollie payment webhook failed',
                [
                    'order_id' => $order->id,
                    'payment_id' => $paymentId,
                    'error' => $exception->getMessage(),
                ]
            );

            // Return an error so Mollie can retry
            // the webhook notification.
            return response()->json([
                'message' =>
                    'Payment synchronization failed.',
            ], 503);
        }

        return response()->noContent();
    }

    /**
     * Validate the payment and synchronize its status.
     */
    private function synchronizePayment(
        Order $order,
              $payment
    ): void {
        $status = $payment->status instanceof BackedEnum
            ? $payment->status->value
            : $payment->status;

        if (!in_array(
            $status,
            Order::PAYMENT_STATUSES,
            true
        )) {
            throw new RuntimeException(
                'Unknown Mollie payment status.'
            );
        }

        DB::transaction(function () use (
            $order,
            $payment,
            $status
        ) {
            $lockedOrder = Order::query()
                ->whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            $metadata = (array) (
                $payment->metadata ?? []
            );

            // Verify that this payment belongs
            // to the correct order.
            if (
                $payment->id
                !== $lockedOrder->mollie_payment_id

                || $payment->amount->currency
                !== 'EUR'

                || $payment->amount->value
                !== (string) $lockedOrder->total_price

                || (string) (
                    $metadata['order_id'] ?? ''
                ) !== (string) $lockedOrder->id
            ) {
                throw new RuntimeException(
                    'Mollie payment information does not match the order.'
                );
            }

            // Never overwrite a confirmed paid order
            // with an older unsuccessful payment status.
            if (
                $lockedOrder->isPaid()
                && $status !== 'paid'
            ) {
                return;
            }

            // Prevent older active responses from
            // overwriting a terminal unsuccessful status.
            if (
                $lockedOrder->canRetryPayment()
                && $status !== 'paid'
                && $status !== $lockedOrder->status
            ) {
                return;
            }

            if (
                $lockedOrder->status === 'authorized'
                && in_array(
                    $status,
                    ['open', 'pending'],
                    true
                )
            ) {
                return;
            }

            if (
                $lockedOrder->status === 'pending'
                && $status === 'open'
                && $lockedOrder->confirmation_email_sent_at
            ) {
                return;
            }

            $lockedOrder->update([
                'status' => $status,
            ]);
        });

        if ($status === 'paid') {
            $this->processPaidOrder($order);
        }
    }

    /**
     * Verify checkout session ownership.
     */
    private function ownsCheckoutOrder(
        Request $request,
        Order $order
    ): bool {
        $checkoutOrders = $request->session()->get(
            'checkout_order_ids',
            []
        );

        return is_array($checkoutOrders)
            && in_array(
                $order->id,
                $checkoutOrders,
                true
            );
    }

    /**
     * Redirect customers to secure order access.
     */
    private function redirectToOrderAccess()
    {
        return redirect()
            ->route('orders.index')
            ->with(
                'error',
                'Please use your email address to securely access your order.'
            );
    }

    /**
     * Send notifications for confirmed paid orders.
     */
    private function processPaidOrder(
        Order $order
    ): void {
        DB::transaction(function () use ($order) {
            $lockedOrder = Order::query()
                ->whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (!$lockedOrder->isPaid()) {
                return;
            }

            // Customer confirmation.
            if (
                !$lockedOrder
                    ->confirmation_email_sent_at
            ) {
                try {
                    Mail::to(
                        $lockedOrder->email
                    )->send(
                        new OrderConfirmation(
                            $lockedOrder
                        )
                    );

                    $lockedOrder->update([
                        'confirmation_email_sent_at' =>
                            now(),
                    ]);

                } catch (Throwable $exception) {
                    Log::error(
                        'Customer order confirmation failed',
                        [
                            'order_id' =>
                                $lockedOrder->id,

                            'error' =>
                                $exception->getMessage(),
                        ]
                    );
                }
            }

            // Administrator notification.
            if (
                !$lockedOrder
                    ->admin_notification_sent_at
            ) {
                $adminEmail = config(
                    'mail.order_notification_email'
                );

                if (!$adminEmail) {
                    Log::error(
                        'Order notification email not configured',
                        [
                            'order_id' =>
                                $lockedOrder->id,
                        ]
                    );

                    return;
                }

                try {
                    Mail::to($adminEmail)->send(
                        new NewOrderNotification(
                            $lockedOrder
                        )
                    );

                    $lockedOrder->update([
                        'admin_notification_sent_at' =>
                            now(),
                    ]);

                } catch (Throwable $exception) {
                    Log::error(
                        'Admin order notification failed',
                        [
                            'order_id' =>
                                $lockedOrder->id,

                            'error' =>
                                $exception->getMessage(),
                        ]
                    );
                }
            }
        });
    }
}
