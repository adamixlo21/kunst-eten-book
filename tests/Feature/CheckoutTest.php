<?php

use App\Models\Order;
use Inertia\Testing\AssertableInertia as Assert;
use Illuminate\Support\Str;
use Mollie\Laravel\Facades\Mollie;

beforeEach(function () {
    // Prevent accidental requests to the real Mollie API.
    Mollie::shouldReceive('api')->never();
});

function validCheckoutData(string $token): array
{
    return [
        'name' => 'Test Customer',
        'email' => 'customer@example.com',
        'phone' => '+31612345678',
        'address' => 'Teststraat 10',
        'postal_code' => '1234 AB',
        'city' => 'Harderwijk',
        'quantity' => 1,
        'checkout_token' => $token,
    ];
}

test('customers can open the checkout page', function () {
    $this->get(route('checkout', [
        'quantity' => 2,
    ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('checkout')
            ->where('quantity', 2)
            ->has('checkout_token')
        );
});

test('checkout generates a valid session token', function () {
    $this->get(route('checkout'))
        ->assertOk();

    $tokens = session('checkout_tokens');

    expect($tokens)
        ->toBeArray()
        ->not->toBeEmpty();

    expect(Str::isUuid(end($tokens)))
        ->toBeTrue();
});

test('checkout rejects missing customer information', function () {
    $this->post(route('orders.store'), [])
        ->assertSessionHasErrors([
            'name',
            'email',
            'phone',
            'address',
            'postal_code',
            'city',
            'quantity',
            'checkout_token',
        ]);

    $this->assertDatabaseCount('orders', 0);
});

test('checkout rejects invalid email addresses', function () {
    $token = (string) Str::uuid();

    $data = validCheckoutData($token);

    $data['email'] = 'invalid-email';

    $this->withSession([
        'checkout_tokens' => [$token],
    ])
        ->post(route('orders.store'), $data)
        ->assertSessionHasErrors('email');

    $this->assertDatabaseCount('orders', 0);
});

test('checkout rejects invalid quantities', function () {
    $token = (string) Str::uuid();

    $data = validCheckoutData($token);

    $data['quantity'] = 0;

    $this->withSession([
        'checkout_tokens' => [$token],
    ])
        ->post(route('orders.store'), $data)
        ->assertSessionHasErrors('quantity');

    $this->assertDatabaseCount('orders', 0);
});

test('checkout rejects tokens from another session', function () {
    $token = (string) Str::uuid();

    $this->withSession([
        'checkout_tokens' => [
            (string) Str::uuid(),
        ],
    ])
        ->post(
            route('orders.store'),
            validCheckoutData($token)
        )
        ->assertSessionHasErrors('checkout_token');

    $this->assertDatabaseCount('orders', 0);
});

test('checkout rejects malformed tokens', function () {
    $this->post(
        route('orders.store'),
        validCheckoutData('invalid-token')
    )
        ->assertSessionHasErrors('checkout_token');

    $this->assertDatabaseCount('orders', 0);
});

test('duplicate checkout submissions reuse the existing order', function () {
    $token = (string) Str::uuid();

    $data = validCheckoutData($token);

    $order = Order::create([
        ...$data,
        'total_price' => '249.99',
        'status' => 'open',
        'mollie_payment_id' => 'tr_test123456',
    ]);

    $this->withSession([
        'checkout_tokens' => [$token],
    ])
        ->post(route('orders.store'), $data)
        ->assertRedirect(
            route('checkout.success', [
                'order' => $order->id,
            ])
        );

    $this->assertDatabaseCount('orders', 1);

    expect(session('checkout_order_ids'))
        ->toBe([$order->id]);

    expect($order->fresh()->mollie_payment_id)
        ->toBe('tr_test123456');
});

test('customers cannot access another checkout order', function () {
    $token = (string) Str::uuid();

    $order = Order::create([
        ...validCheckoutData($token),
        'total_price' => '249.99',
        'status' => 'pending',
    ]);

    $this->get(route('checkout.success', [
        'order' => $order->id,
    ]))
        ->assertRedirect(route('orders.index'));
});

test('customers cannot access another payment return', function () {
    $token = (string) Str::uuid();

    $order = Order::create([
        ...validCheckoutData($token),
        'total_price' => '249.99',
        'status' => 'pending',
    ]);

    $this->get(route('payment.return', [
        'order' => $order->id,
    ]))
        ->assertRedirect(route('orders.index'));
});
