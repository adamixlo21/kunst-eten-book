<?php

use App\Mail\OrderAccessLink;
use App\Models\Order;
use App\Models\OrderAccessToken;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Mollie\Laravel\Facades\Mollie;

beforeEach(function () {
    Mail::fake();

    // Prevent external Mollie API requests.
    Mollie::swap(
        \Mollie\Api\MollieApiClient::fake([])
    );
});

/**
 * Create a customer order.
 */
function createOrderAccessTestOrder(
    string $email = 'customer@example.com',
    bool $hasPayment = true
): Order {
    return Order::create([
        'name' => 'Test Customer',
        'email' => $email,
        'phone' => '+31612345678',
        'address' => 'Teststraat 10',
        'postal_code' => '1234 AB',
        'city' => 'Harderwijk',
        'quantity' => 1,
        'total_price' => '249.99',
        'status' => 'paid',
        'fulfillment_status' => 'unfulfilled',
        'checkout_token' => (string) Str::uuid(),
        'mollie_payment_id' => $hasPayment
            ? 'tr_'.Str::random(20)
            : null,
    ]);
}

/**
 * Create a secure access token.
 */
function createTestOrderAccessToken(
    string $email = 'customer@example.com',
    bool $expired = false,
    bool $used = false
): array {
    $token = Str::random(64);

    $record = OrderAccessToken::create([
        'email' => $email,

        'token_hash' => hash('sha256', $token),

        'expires_at' => $expired
            ? now()->subMinute()
            : now()->addMinutes(15),

        'used_at' => $used ? now() : null,
    ]);

    return [
        'token' => $token,
        'record' => $record,
    ];
}

/**
 * Create a verified customer session.
 */
function verifiedOrderAccessSession(
    string $email = 'customer@example.com'
): array {
    return [
        'order_access_email' => $email,

        'order_access_expires_at' =>
            now()->addHour()->timestamp,
    ];
}

test('guests see the order access page', function () {
    $this->get(route('orders.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('orders/access')
            ->missing('orders')
        );
});

test('customers can request an access link', function () {
    createOrderAccessTestOrder();

    $this->from(route('orders.index'))
        ->post(route('orders.access.request'), [
            'email' => 'customer@example.com',
        ])
        ->assertRedirect(route('orders.index'))
        ->assertSessionHas('success');

    $this->assertDatabaseCount(
        'order_access_tokens',
        1
    );

    $record = OrderAccessToken::firstOrFail();

    expect($record->email)
        ->toBe('customer@example.com');

    expect(strlen($record->token_hash))
        ->toBe(64);

    expect($record->expires_at->isFuture())
        ->toBeTrue();

    expect($record->used_at)
        ->toBeNull();

    Mail::assertSent(
        OrderAccessLink::class,
        1
    );

    Mail::assertSent(
        OrderAccessLink::class,
        fn ($mail) => $mail->hasTo(
            'customer@example.com'
        )
    );
});

test('access requests normalize email addresses', function () {
    createOrderAccessTestOrder();

    $this->from(route('orders.index'))
        ->post(route('orders.access.request'), [
            'email' => 'CUSTOMER@EXAMPLE.COM',
        ])
        ->assertRedirect(route('orders.index'));

    $this->assertDatabaseHas(
        'order_access_tokens',
        [
            'email' => 'customer@example.com',
        ]
    );

    Mail::assertSent(OrderAccessLink::class, 1);
});

test('unknown email addresses receive a generic response', function () {
    $this->from(route('orders.index'))
        ->post(route('orders.access.request'), [
            'email' => 'unknown@example.com',
        ])
        ->assertRedirect(route('orders.index'))
        ->assertSessionHas(
            'success',
            'If orders exist for this email address, '
            .'you will receive a secure access link shortly.'
        );

    $this->assertDatabaseCount(
        'order_access_tokens',
        0
    );

    Mail::assertNothingSent();
});

test('access requests reject invalid emails', function () {
    $this->post(route('orders.access.request'), [
        'email' => 'invalid-email',
    ])
        ->assertSessionHasErrors('email');

    $this->assertDatabaseCount(
        'order_access_tokens',
        0
    );

    Mail::assertNothingSent();
});

test('access links are limited to three requests per email', function () {
    createOrderAccessTestOrder();

    for ($i = 0; $i < 4; $i++) {
        $this->from(route('orders.index'))
            ->post(route('orders.access.request'), [
                'email' => 'customer@example.com',
            ])
            ->assertRedirect(route('orders.index'))
            ->assertSessionHas('success');
    }

    $this->assertDatabaseCount(
        'order_access_tokens',
        3
    );

    Mail::assertSent(OrderAccessLink::class, 3);
});

test('opening a valid link requires confirmation', function () {
    $access = createTestOrderAccessToken();

    $this->get(route('orders.access', [
        'token' => $access['token'],
    ]))
        ->assertRedirect(
            route('orders.access.confirm')
        )
        ->assertSessionHas(
            'pending_order_access_token',
            $access['token']
        )
        ->assertSessionMissing(
            'order_access_email'
        );

    expect($access['record']->fresh()->used_at)
        ->toBeNull();

    $this->get(route('orders.access.confirm'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('orders/confirm')
        );
});

test('confirming a token grants secure order access', function () {
    $access = createTestOrderAccessToken();

    $this->withSession([
        'pending_order_access_token' =>
            $access['token'],
    ])
        ->post(route('orders.access.verify'))
        ->assertRedirect(route('orders.index'))
        ->assertSessionHas(
            'order_access_email',
            'customer@example.com'
        )
        ->assertSessionMissing(
            'pending_order_access_token'
        );

    expect(session('order_access_expires_at'))
        ->toBeGreaterThan(now()->timestamp);

    expect($access['record']->fresh()->used_at)
        ->not->toBeNull();
});

test('invalid access links are rejected', function () {
    $this->get(route('orders.access', [
        'token' => Str::random(64),
    ]))
        ->assertRedirect(route('orders.index'))
        ->assertSessionHas('error')
        ->assertSessionMissing(
            'order_access_email'
        );
});

test('expired access links are rejected', function () {
    $access = createTestOrderAccessToken(
        expired: true
    );

    $this->get(route('orders.access', [
        'token' => $access['token'],
    ]))
        ->assertRedirect(route('orders.index'))
        ->assertSessionHas('error')
        ->assertSessionMissing(
            'order_access_email'
        );
});

test('used access links cannot be reopened', function () {
    $access = createTestOrderAccessToken(
        used: true
    );

    $this->get(route('orders.access', [
        'token' => $access['token'],
    ]))
        ->assertRedirect(route('orders.index'))
        ->assertSessionHas('error')
        ->assertSessionMissing(
            'order_access_email'
        );
});

test('used tokens cannot grant another session', function () {
    $access = createTestOrderAccessToken(
        used: true
    );

    $this->withSession([
        'pending_order_access_token' =>
            $access['token'],
    ])
        ->post(route('orders.access.verify'))
        ->assertRedirect(route('orders.index'))
        ->assertSessionHas('error')
        ->assertSessionMissing(
            'order_access_email'
        );
});

test('tokens that expire before confirmation are rejected', function () {
    $access = createTestOrderAccessToken();

    $this->get(route('orders.access', [
        'token' => $access['token'],
    ]))
        ->assertRedirect(
            route('orders.access.confirm')
        );

    $this->travel(16)->minutes();

    $this->post(route('orders.access.verify'))
        ->assertRedirect(route('orders.index'))
        ->assertSessionHas('error')
        ->assertSessionMissing(
            'order_access_email'
        );

    expect($access['record']->fresh()->used_at)
        ->toBeNull();

    $this->travelBack();
});

test('confirmation requires a pending token', function () {
    $this->get(route('orders.access.confirm'))
        ->assertRedirect(route('orders.index'));

    $this->post(route('orders.access.verify'))
        ->assertRedirect(route('orders.index'))
        ->assertSessionMissing(
            'order_access_email'
        );
});

test('customers only see their own orders', function () {
    $ownOrder = createOrderAccessTestOrder(
        'customer@example.com'
    );

    createOrderAccessTestOrder(
        'other@example.com'
    );

    $this->withSession(
        verifiedOrderAccessSession()
    )
        ->get(route('orders.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('orders/index')
            ->where(
                'email',
                'customer@example.com'
            )
            ->has('orders', 1)
            ->where(
                'orders.0.id',
                $ownOrder->id
            )
        );
});

test('orders without a Mollie payment are hidden', function () {
    $ownOrder = createOrderAccessTestOrder();

    createOrderAccessTestOrder(
        hasPayment: false
    );

    $this->withSession(
        verifiedOrderAccessSession()
    )
        ->get(route('orders.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('orders/index')
            ->has('orders', 1)
            ->where(
                'orders.0.id',
                $ownOrder->id
            )
        );
});

test('customers can view their own order details', function () {
    $order = createOrderAccessTestOrder();

    $this->withSession(
        verifiedOrderAccessSession()
    )
        ->get(route('orders.show', $order))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('orders/show')
            ->where('order.id', $order->id)
            ->where(
                'order.email',
                'customer@example.com'
            )
            ->where('order.status', 'paid')
            ->missing('order.checkout_token')
            ->missing('order.mollie_payment_id')
        );
});

test('customers cannot view another customers order', function () {
    $otherOrder = createOrderAccessTestOrder(
        'other@example.com'
    );

    $this->withSession(
        verifiedOrderAccessSession()
    )
        ->get(route('orders.show', $otherOrder))
        ->assertNotFound();
});

test('guests cannot view private order details', function () {
    $order = createOrderAccessTestOrder();

    $this->get(route('orders.show', $order))
        ->assertRedirect(route('orders.index'));
});

test('expired customer sessions lose access', function () {
    $order = createOrderAccessTestOrder();

    $this->withSession([
        'order_access_email' =>
            'customer@example.com',

        'order_access_expires_at' =>
            now()->subMinute()->timestamp,
    ])
        ->get(route('orders.show', $order))
        ->assertRedirect(route('orders.index'))
        ->assertSessionMissing(
            'order_access_email'
        )
        ->assertSessionMissing(
            'order_access_expires_at'
        );

    $this->get(route('orders.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('orders/access')
        );
});

test('logging out removes customer order access', function () {
    $order = createOrderAccessTestOrder();

    $this->withSession([
        ...verifiedOrderAccessSession(),

        'pending_order_access_token' =>
            Str::random(64),
    ])
        ->post(route('orders.logout'))
        ->assertRedirect(route('orders.index'))
        ->assertSessionMissing(
            'order_access_email'
        )
        ->assertSessionMissing(
            'order_access_expires_at'
        )
        ->assertSessionMissing(
            'pending_order_access_token'
        );

    $this->get(route('orders.show', $order))
        ->assertRedirect(route('orders.index'));
});

test('private order pages prevent browser caching', function () {
    $order = createOrderAccessTestOrder();

    $this->withSession(
        verifiedOrderAccessSession()
    );

    $response = $this->get(
        route('orders.show', $order)
    );

    $response->assertOk();

    $response->assertHeader(
        'Referrer-Policy',
        'no-referrer'
    );

    $cacheControl = $response->headers->get(
        'Cache-Control'
    );

    expect($cacheControl)
        ->toContain('no-store')
        ->toContain('private');
});
