<?php

use App\Mail\NewOrderNotification;
use App\Mail\OrderConfirmation;
use App\Models\Order;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Mollie\Laravel\Facades\Mollie;
use Mollie\Api\MollieApiClient;
use Mollie\Api\Fake\MockResponse;
use Mollie\Api\Http\Requests\GetPaymentRequest;
use Mollie\Api\Http\Requests\CreatePaymentRequest;

beforeEach(function () {
    Mail::fake();

    config([
        'mail.order_notification_email' =>
            'admin@example.com',
    ]);
});

/**
 * Create an order in the isolated testing database.
 */
function createPaymentTestOrder(
    string $status = 'open'
): Order {
    return Order::create([
        'name' => 'Test Customer',
        'email' => 'customer@example.com',
        'phone' => '+31612345678',
        'address' => 'Teststraat 10',
        'postal_code' => '1234 AB',
        'city' => 'Harderwijk',
        'quantity' => 1,
        'total_price' => '249.99',
        'status' => $status,
        'fulfillment_status' => 'unfulfilled',
        'checkout_token' => (string) Str::uuid(),
        'mollie_payment_id' => 'tr_test123456',
    ]);
}

/**
 * Create a simulated Mollie payment response.
 */
function fakeMolliePayment(
    Order $order,
    string $status,
    ?string $checkoutUrl = null,
    ?string $amount = null
): object {
    return new class(
        $order,
        $status,
        $checkoutUrl,
        $amount
    ) {
        public string $id;

        public string $status;

        public string $mode = 'test';

        public object $amount;

        public object $metadata;

        private ?string $checkoutUrl;

        public function __construct(
            Order $order,
            string $status,
            ?string $checkoutUrl,
            ?string $amount
        ) {
            $this->id = $order->mollie_payment_id;

            $this->status = $status;

            $this->amount = (object) [
                'currency' => 'EUR',
                'value' => $amount
                    ?? (string) $order->total_price,
            ];

            $this->metadata = (object) [
                'order_id' => $order->id,
            ];

            $this->checkoutUrl = $checkoutUrl;
        }

        public function getCheckoutUrl(): ?string
        {
            return $this->checkoutUrl;
        }

        public function isPaid(): bool
        {
            return $this->status === 'paid';
        }
    };
}

/**
 * Mock Mollie without making external API requests.
 */
function mockMolliePayment(
    Order $order,
    object $payment,
    int $times = 1
): void {
    $body = [
        'resource' => 'payment',
        'id' => $order->mollie_payment_id,
        'mode' => 'test',
        'status' => $payment->status,

        'amount' => [
            'currency' => $payment->amount->currency,
            'value' => $payment->amount->value,
        ],

        'description' => 'Test payment',

        'metadata' => [
            'order_id' => $order->id,
        ],

        'createdAt' => now()->toIso8601String(),

        '_links' => [
            'self' => [
                'href' => 'https://api.mollie.com/v2/payments/'
                    . $order->mollie_payment_id,
                'type' => 'application/hal+json',
            ],
        ],
    ];

    $checkoutUrl = $payment->getCheckoutUrl();

    if ($checkoutUrl !== null) {
        $body['_links']['checkout'] = [
            'href' => $checkoutUrl,
            'type' => 'text/html',
        ];
    }

    $client = MollieApiClient::fake([
        GetPaymentRequest::class => new MockResponse(
            body: $body,
            status: 200
        ),
    ], retainRequests: $times > 1);

    Mollie::swap($client);
}

test('successful payments update the order to paid', function () {
    $order = createPaymentTestOrder();

    mockMolliePayment(
        $order,
        fakeMolliePayment($order, 'paid')
    );

    $this->withSession([
        'checkout_order_ids' => [$order->id],
    ])
        ->get(route('checkout.success', $order))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('checkout-success')
            ->where('order.status', 'paid')
            ->where('can_retry', false)
            ->where('payment_check_failed', false)
        );

    expect($order->fresh()->status)
        ->toBe('paid');

    expect($order->fresh()->confirmation_email_sent_at)
        ->not->toBeNull();

    expect($order->fresh()->admin_notification_sent_at)
        ->not->toBeNull();

    Mail::assertSent(OrderConfirmation::class, 1);

    Mail::assertSent(NewOrderNotification::class, 1);
});

test('open payments can be continued', function () {
    $order = createPaymentTestOrder();

    $checkoutUrl =
        'https://www.mollie.com/checkout/test-payment';

    mockMolliePayment(
        $order,
        fakeMolliePayment(
            $order,
            'open',
            $checkoutUrl
        )
    );

    $this->withSession([
        'checkout_order_ids' => [$order->id],
    ])
        ->get(route('checkout.success', $order))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('checkout-success')
            ->where('order.status', 'open')
            ->where('checkout_url', $checkoutUrl)
            ->where('can_retry', false)
        );

    Mail::assertNothingSent();
});

test('open payments without a checkout URL cannot be retried', function () {
    $order = createPaymentTestOrder();

    mockMolliePayment(
        $order,
        fakeMolliePayment($order, 'open')
    );

    $this->withSession([
        'checkout_order_ids' => [$order->id],
    ])
        ->get(route('checkout.success', $order))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('order.status', 'open')
            ->where('checkout_url', null)
            ->where('can_retry', false)
        );

    Mail::assertNothingSent();
});

test('unsuccessful payments allow a new checkout', function (
    string $status
) {
    $order = createPaymentTestOrder();

    mockMolliePayment(
        $order,
        fakeMolliePayment($order, $status)
    );

    $this->withSession([
        'checkout_order_ids' => [$order->id],
    ])
        ->get(route('checkout.success', $order))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('checkout-success')
            ->where('order.status', $status)
            ->where('checkout_url', null)
            ->where('can_retry', true)
            ->where('payment_check_failed', false)
        );

    expect($order->fresh()->status)
        ->toBe($status);

    expect($order->fresh()->confirmation_email_sent_at)
        ->toBeNull();

    Mail::assertNothingSent();

})->with([
    'failed',
    'canceled',
    'expired',
]);

test('unfinished payments cannot be retried', function (
    string $status
) {
    $order = createPaymentTestOrder();

    mockMolliePayment(
        $order,
        fakeMolliePayment($order, $status)
    );

    $this->withSession([
        'checkout_order_ids' => [$order->id],
    ])
        ->get(route('checkout.success', $order))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('order.status', $status)
            ->where('can_retry', false)
        );

    expect($order->fresh()->status)
        ->toBe($status);

    Mail::assertNothingSent();

})->with([
    'pending',
    'authorized',
]);

test('incorrect payment amounts are rejected', function () {
    $order = createPaymentTestOrder();

    mockMolliePayment(
        $order,
        fakeMolliePayment(
            $order,
            'paid',
            null,
            '1.00'
        )
    );

    $this->withSession([
        'checkout_order_ids' => [$order->id],
    ])
        ->get(route('checkout.success', $order))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('order.status', 'open')
            ->where('payment_check_failed', true)
            ->where('can_retry', false)
        );

    expect($order->fresh()->status)
        ->toBe('open');

    Mail::assertNothingSent();
});

test('paid orders cannot be overwritten by unsuccessful statuses', function () {
    $order = createPaymentTestOrder('paid');

    $order->update([
        'confirmation_email_sent_at' => now(),
        'admin_notification_sent_at' => now(),
    ]);

    mockMolliePayment(
        $order,
        fakeMolliePayment($order, 'failed')
    );

    $this->withSession([
        'checkout_order_ids' => [$order->id],
    ])
        ->get(route('checkout.success', $order))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('order.status', 'paid')
            ->where('can_retry', false)
        );

    expect($order->fresh()->status)
        ->toBe('paid');

    Mail::assertNothingSent();
});

test('refreshing a paid order does not send duplicate emails', function () {
    $order = createPaymentTestOrder();

    mockMolliePayment(
        $order,
        fakeMolliePayment($order, 'paid'),
        2
    );

    $this->withSession([
        'checkout_order_ids' => [$order->id],
    ]);

    $this->get(route('checkout.success', $order))
        ->assertOk();

    $this->get(route('checkout.success', $order))
        ->assertOk();

    Mail::assertSent(OrderConfirmation::class, 1);

    Mail::assertSent(NewOrderNotification::class, 1);

    $this->assertDatabaseCount('orders', 1);
});

test('Mollie webhooks synchronize successful payments', function () {
    $order = createPaymentTestOrder();

    mockMolliePayment(
        $order,
        fakeMolliePayment($order, 'paid')
    );

    $this->post(route('mollie.webhook'), [
        'id' => $order->mollie_payment_id,
    ])
        ->assertNoContent();

    expect($order->fresh()->status)
        ->toBe('paid');

    Mail::assertSent(OrderConfirmation::class, 1);

    Mail::assertSent(NewOrderNotification::class, 1);
});

test('repeated webhooks do not send duplicate emails', function () {
    $order = createPaymentTestOrder();

    mockMolliePayment(
        $order,
        fakeMolliePayment($order, 'paid'),
        2
    );

    $this->post(route('mollie.webhook'), [
        'id' => $order->mollie_payment_id,
    ])
        ->assertNoContent();

    $this->post(route('mollie.webhook'), [
        'id' => $order->mollie_payment_id,
    ])
        ->assertNoContent();

    Mail::assertSent(OrderConfirmation::class, 1);

    Mail::assertSent(NewOrderNotification::class, 1);
});

test('webhooks synchronize unsuccessful payments', function (
    string $status
) {
    $order = createPaymentTestOrder();

    mockMolliePayment(
        $order,
        fakeMolliePayment($order, $status)
    );

    $this->post(route('mollie.webhook'), [
        'id' => $order->mollie_payment_id,
    ])
        ->assertNoContent();

    expect($order->fresh()->status)
        ->toBe($status);

    Mail::assertNothingSent();

})->with([
    'failed',
    'canceled',
    'expired',
]);

test('unknown payment webhooks are ignored', function () {
    $client = MollieApiClient::fake([]);

    Mollie::swap($client);

    $this->post(route('mollie.webhook'), [
        'id' => 'tr_unknown123456',
    ])
        ->assertNoContent();

    $this->assertDatabaseCount('orders', 0);

    $client->assertSentCount(0);

    Mail::assertNothingSent();
});
test('payment verification failures do not allow retrying', function () {
    $order = createPaymentTestOrder();

    $client = MollieApiClient::fake([
        GetPaymentRequest::class => MockResponse::error(
            status: 503,
            title: 'Service unavailable',
            detail: 'Mollie temporarily unavailable'
        ),
    ]);

    Mollie::swap($client);

    $this->withSession([
        'checkout_order_ids' => [$order->id],
    ])
        ->get(route('checkout.success', $order))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('payment_check_failed', true)
            ->where('can_retry', false)
            ->where('checkout_url', null)
        );

    expect($order->fresh()->status)
        ->toBe('open');

    $client->assertSentCount(1);

    Mail::assertNothingSent();
});
test('conflicting remote payment statuses prevent checkout retry', function (
    string $localStatus,
    string $remoteStatus
) {
    $order = createPaymentTestOrder($localStatus);

    mockMolliePayment(
        $order,
        fakeMolliePayment($order, $remoteStatus)
    );

    $this->withSession([
        'checkout_order_ids' => [$order->id],
    ])
        ->get(route('checkout.success', $order))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('order.status', $localStatus)
            ->where('can_retry', false)
        );

    expect($order->fresh()->status)
        ->toBe($localStatus);

    Mail::assertNothingSent();

})->with([
    ['failed', 'open'],
    ['failed', 'pending'],
    ['failed', 'authorized'],
    ['canceled', 'open'],
    ['expired', 'open'],
    ['failed', 'canceled'],
]);
test('checkout creates only one Mollie payment per checkout token', function () {
    $token = (string) Str::uuid();

    $checkoutUrl =
        'https://www.mollie.com/checkout/test-payment';

    $client = MollieApiClient::fake([
        CreatePaymentRequest::class => new MockResponse(
            body: [
                'resource' => 'payment',
                'id' => 'tr_test987654321',
                'mode' => 'test',
                'status' => 'open',

                'amount' => [
                    'currency' => 'EUR',
                    'value' => '249.99',
                ],

                'description' => 'Test payment',

                'metadata' => [
                    'order_id' => 1,
                ],

                'createdAt' => now()->toIso8601String(),

                '_links' => [
                    'self' => [
                        'href' =>
                            'https://api.mollie.com/v2/payments/tr_test987654321',

                        'type' => 'application/hal+json',
                    ],

                    'checkout' => [
                        'href' => $checkoutUrl,
                        'type' => 'text/html',
                    ],
                ],
            ],
            status: 201
        ),
    ]);

    Mollie::swap($client);

    $data = [
        'name' => 'Test Customer',
        'email' => 'customer@example.com',
        'phone' => '+31612345678',
        'address' => 'Teststraat 10',
        'postal_code' => '1234 AB',
        'city' => 'Harderwijk',
        'quantity' => 1,
        'checkout_token' => $token,
    ];

    $this->withSession([
        'checkout_tokens' => [$token],
    ])
        ->post(route('orders.store'), $data)
        ->assertRedirect($checkoutUrl);

    $this->assertDatabaseCount('orders', 1);

    $order = Order::firstOrFail();

    expect($order->checkout_token)
        ->toBe($token);

    expect($order->mollie_payment_id)
        ->toBe('tr_test987654321');

    expect($order->total_price)
        ->toBe('249.99');

    expect($order->status)
        ->toBe('open');

    $this->post(route('orders.store'), $data)
        ->assertRedirect(
            route('checkout.success', $order)
        );

    $this->assertDatabaseCount('orders', 1);

    $client->assertSentCount(1);

    Mail::assertNothingSent();
});
