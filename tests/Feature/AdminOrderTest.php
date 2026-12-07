<?php

use App\Mail\OrderShipped;
use App\Models\Order;
use App\Models\Refund;
use App\Models\User;
use App\Models\Withdrawal;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Mollie\Api\MollieApiClient;
use Mollie\Laravel\Facades\Mollie;

beforeEach(function () {
    Mail::fake();

    Mollie::swap(
        MollieApiClient::fake([])
    );
});

/*
|--------------------------------------------------------------------------
| Test helpers
|--------------------------------------------------------------------------
*/

function adminOrderTestAdmin(): User
{
    $user = User::factory()->create();

    $user->forceFill([
        'is_admin' => true,
    ])->save();

    return $user;
}

function adminOrderTestCustomer(): User
{
    $user = User::factory()->create();

    $user->forceFill([
        'is_admin' => false,
    ])->save();

    return $user;
}

function adminOrderTestOrder(
    string $status = 'paid',
    string $fulfillment = 'unfulfilled'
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
        'fulfillment_status' => $fulfillment,
        'checkout_token' => (string) Str::uuid(),
        'mollie_payment_id' => 'tr_'.Str::random(20),
        'shipping_email_status' => 'pending',

        'shipped_at' => in_array(
            $fulfillment,
            ['shipped', 'completed'],
            true
        ) ? now()->subDay() : null,

        'delivered_at' => $fulfillment === 'completed'
            ? now()
            : null,
    ]);
}

function adminOrderTestWithdrawal(
    Order $order,
    string $status = 'submitted',
    bool $verified = false
): Withdrawal {
    return Withdrawal::create([
        'order_id' => $order->id,
        'reference' => 'WD-'.Str::upper(Str::random(12)),
        'order_number' => (string) $order->id,
        'name' => $order->name,
        'email' => $order->email,
        'quantity' => $order->quantity,
        'status' => $status,
        'submitted_at' => now(),
        'verified_at' => $verified ? now() : null,
    ]);
}

function adminOrderTestRefund(
    Order $order,
    string $status,
    ?Withdrawal $withdrawal = null
): Refund {
    return Refund::create([
        'order_id' => $order->id,
        'withdrawal_id' => $withdrawal?->id,
        'reference' => (string) Str::uuid(),
        'mollie_refund_id' => 're_'.Str::random(20),
        'amount' => $order->total_price,
        'currency' => 'EUR',
        'status' => $status,
        'description' => 'Test refund',

        'refunded_at' => $status === 'refunded'
            ? now()
            : null,

        'confirmation_email_status' => 'pending',
    ]);
}

function adminOrderFulfillmentUrl(Order $order): string
{
    return '/admin/orders/'.$order->id.'/fulfillment';
}

function adminOrderShippingData(): array
{
    return [
        'fulfillment_status' => 'shipped',
        'shipping_carrier' => 'PostNL',
        'tracking_number' => 'TEST123456789',
        'tracking_url' => 'https://example.com/tracking/123',
    ];
}

/*
|--------------------------------------------------------------------------
| Administrator permissions
|--------------------------------------------------------------------------
*/

test('administrators can view all orders', function () {
    $admin = adminOrderTestAdmin();

    adminOrderTestOrder();
    adminOrderTestOrder('pending');

    $this->actingAs($admin)
        ->get(route('admin.orders.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/orders/index')
            ->has('orders', 2)
        );
});

test('administrators can view order details', function () {
    $admin = adminOrderTestAdmin();

    $order = adminOrderTestOrder();

    $this->actingAs($admin)
        ->get(route('admin.orders.show', $order))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/orders/show')
            ->where('order.id', $order->id)
            ->where('order.status', 'paid')
            ->where('fulfillment_block', null)
            ->missing('order.checkout_token')
        );
});

test('guests cannot access administrator orders', function () {
    $this->get(route('admin.orders.index'))
        ->assertRedirect(route('login'));
});

test('normal users cannot access administrator orders', function () {
    $user = adminOrderTestCustomer();

    $this->actingAs($user)
        ->get(route('admin.orders.index'))
        ->assertForbidden();
});

test('normal users cannot access administrator order details', function () {
    $user = adminOrderTestCustomer();

    $order = adminOrderTestOrder();

    $this->actingAs($user)
        ->get(route('admin.orders.show', $order))
        ->assertForbidden();
});

test('guests cannot update order fulfillment', function () {
    $order = adminOrderTestOrder();

    $this->patch(
        adminOrderFulfillmentUrl($order),
        adminOrderShippingData()
    )->assertRedirect(route('login'));

    expect($order->fresh()->fulfillment_status)
        ->toBe('unfulfilled');

    Mail::assertNothingSent();
});

test('normal users cannot update order fulfillment', function () {
    $user = adminOrderTestCustomer();

    $order = adminOrderTestOrder();

    $this->actingAs($user)
        ->patch(
            adminOrderFulfillmentUrl($order),
            adminOrderShippingData()
        )
        ->assertForbidden();

    expect($order->fresh()->fulfillment_status)
        ->toBe('unfulfilled');

    Mail::assertNothingSent();
});

test('administrators cannot manually change payment status', function () {
    $admin = adminOrderTestAdmin();

    $order = adminOrderTestOrder('pending');

    $this->actingAs($admin)
        ->patch(
            '/admin/orders/'.$order->id.'/status',
            ['status' => 'paid']
        )
        ->assertForbidden();

    expect($order->fresh()->status)
        ->toBe('pending');
});

/*
|--------------------------------------------------------------------------
| Fulfillment management
|--------------------------------------------------------------------------
*/

test('paid orders can be marked as processing', function () {
    $admin = adminOrderTestAdmin();

    $order = adminOrderTestOrder();

    $this->actingAs($admin)
        ->patch(adminOrderFulfillmentUrl($order), [
            'fulfillment_status' => 'processing',
        ])
        ->assertRedirect(
            route('admin.orders.show', $order)
        )
        ->assertSessionHasNoErrors();

    expect($order->fresh()->fulfillment_status)
        ->toBe('processing');

    expect($order->fresh()->shipped_at)
        ->toBeNull();

    Mail::assertNothingSent();
});

test('paid orders can be shipped with tracking information', function () {
    $admin = adminOrderTestAdmin();

    $order = adminOrderTestOrder(
        fulfillment: 'processing'
    );

    $this->actingAs($admin)
        ->patch(
            adminOrderFulfillmentUrl($order),
            adminOrderShippingData()
        )
        ->assertRedirect(
            route('admin.orders.show', $order)
        )
        ->assertSessionHasNoErrors();

    $order->refresh();

    expect($order->fulfillment_status)
        ->toBe('shipped');

    expect($order->shipping_carrier)
        ->toBe('PostNL');

    expect($order->tracking_number)
        ->toBe('TEST123456789');

    expect($order->tracking_url)
        ->toBe('https://example.com/tracking/123');

    expect($order->shipped_at)
        ->not->toBeNull();

    expect($order->shipping_email_status)
        ->toBe('sent');

    expect($order->shipping_email_sent_at)
        ->not->toBeNull();

    Mail::assertSent(OrderShipped::class, 1);

    Mail::assertSent(
        OrderShipped::class,
        fn ($mail) => $mail->hasTo(
            'customer@example.com'
        )
    );
});

test('shipped orders can be marked as completed', function () {
    $admin = adminOrderTestAdmin();

    $order = adminOrderTestOrder(
        fulfillment: 'shipped'
    );

    $this->actingAs($admin)
        ->patch(adminOrderFulfillmentUrl($order), [
            'fulfillment_status' => 'completed',
        ])
        ->assertSessionHasNoErrors();

    expect($order->fresh()->fulfillment_status)
        ->toBe('completed');

    expect($order->fresh()->delivered_at)
        ->not->toBeNull();

    Mail::assertNothingSent();
});

test('orders must be shipped before completion', function (
    string $fulfillment
) {
    $admin = adminOrderTestAdmin();

    $order = adminOrderTestOrder(
        fulfillment: $fulfillment
    );

    $this->actingAs($admin)
        ->patch(adminOrderFulfillmentUrl($order), [
            'fulfillment_status' => 'completed',
        ])
        ->assertSessionHasErrors(
            'fulfillment_status'
        );

    expect($order->fresh()->fulfillment_status)
        ->toBe($fulfillment);

    expect($order->fresh()->delivered_at)
        ->toBeNull();

    Mail::assertNothingSent();

})->with([
    'unfulfilled',
    'processing',
]);

test('fulfillment cannot move backwards', function (
    string $current,
    string $requested
) {
    $admin = adminOrderTestAdmin();

    $order = adminOrderTestOrder(
        fulfillment: $current
    );

    $this->actingAs($admin)
        ->patch(adminOrderFulfillmentUrl($order), [
            'fulfillment_status' => $requested,
        ])
        ->assertSessionHasErrors(
            'fulfillment_status'
        );

    expect($order->fresh()->fulfillment_status)
        ->toBe($current);

    Mail::assertNothingSent();

})->with([
    ['processing', 'unfulfilled'],
    ['shipped', 'processing'],
    ['shipped', 'unfulfilled'],
    ['completed', 'shipped'],
    ['completed', 'processing'],
]);

test('unpaid orders cannot be shipped', function (
    string $status
) {
    $admin = adminOrderTestAdmin();

    $order = adminOrderTestOrder($status);

    $this->actingAs($admin)
        ->patch(
            adminOrderFulfillmentUrl($order),
            adminOrderShippingData()
        )
        ->assertSessionHasErrors(
            'fulfillment_status'
        );

    expect($order->fresh()->fulfillment_status)
        ->toBe('unfulfilled');

    expect($order->fresh()->shipped_at)
        ->toBeNull();

    Mail::assertNothingSent();

})->with([
    'open',
    'pending',
    'authorized',
    'failed',
    'canceled',
    'expired',
]);

test('unpaid orders display a fulfillment restriction', function () {
    $admin = adminOrderTestAdmin();

    $order = adminOrderTestOrder('open');

    $this->actingAs($admin)
        ->get(route('admin.orders.show', $order))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where(
                'fulfillment_block.reason',
                'unpaid'
            )
        );
});

/*
|--------------------------------------------------------------------------
| Tracking validation
|--------------------------------------------------------------------------
*/

test('invalid fulfillment statuses are rejected', function () {
    $admin = adminOrderTestAdmin();

    $order = adminOrderTestOrder();

    $this->actingAs($admin)
        ->patch(adminOrderFulfillmentUrl($order), [
            'fulfillment_status' => 'invalid',
        ])
        ->assertSessionHasErrors(
            'fulfillment_status'
        );

    expect($order->fresh()->fulfillment_status)
        ->toBe('unfulfilled');
});

test('fulfillment status is required', function () {
    $admin = adminOrderTestAdmin();

    $order = adminOrderTestOrder();

    $this->actingAs($admin)
        ->patch(
            adminOrderFulfillmentUrl($order),
            []
        )
        ->assertSessionHasErrors(
            'fulfillment_status'
        );
});

test('unsafe tracking URLs are rejected', function (
    string $url
) {
    $admin = adminOrderTestAdmin();

    $order = adminOrderTestOrder();

    $this->actingAs($admin)
        ->patch(adminOrderFulfillmentUrl($order), [
            'fulfillment_status' => 'shipped',
            'tracking_url' => $url,
        ])
        ->assertSessionHasErrors('tracking_url');

    expect($order->fresh()->fulfillment_status)
        ->toBe('unfulfilled');

    expect($order->fresh()->tracking_url)
        ->toBeNull();

    Mail::assertNothingSent();

})->with([
    'http://example.com/tracking',
    'javascript:alert(1)',
    'ftp://example.com/tracking',
    'invalid-url',
]);

test('shipping carrier length is validated', function () {
    $admin = adminOrderTestAdmin();

    $order = adminOrderTestOrder();

    $this->actingAs($admin)
        ->patch(adminOrderFulfillmentUrl($order), [
            'fulfillment_status' => 'processing',
            'shipping_carrier' => str_repeat('A', 101),
        ])
        ->assertSessionHasErrors('shipping_carrier');
});

test('tracking number length is validated', function () {
    $admin = adminOrderTestAdmin();

    $order = adminOrderTestOrder();

    $this->actingAs($admin)
        ->patch(adminOrderFulfillmentUrl($order), [
            'fulfillment_status' => 'processing',
            'tracking_number' => str_repeat('A', 256),
        ])
        ->assertSessionHasErrors('tracking_number');
});

test('tracking information can be updated after shipping', function () {
    $admin = adminOrderTestAdmin();

    $order = adminOrderTestOrder(
        fulfillment: 'shipped'
    );

    $order->update([
        'shipping_email_status' => 'sent',
        'shipping_email_sent_at' => now(),
    ]);

    $this->actingAs($admin)
        ->patch(adminOrderFulfillmentUrl($order), [
            'fulfillment_status' => 'shipped',
            'shipping_carrier' => 'DHL',
            'tracking_number' => 'UPDATED123',
            'tracking_url' =>
                'https://example.com/tracking/updated',
        ])
        ->assertSessionHasNoErrors();

    $order->refresh();

    expect($order->shipping_carrier)
        ->toBe('DHL');

    expect($order->tracking_number)
        ->toBe('UPDATED123');

    expect($order->tracking_url)
        ->toBe('https://example.com/tracking/updated');

    Mail::assertNothingSent();
});

/*
|--------------------------------------------------------------------------
| Shipping confirmation emails
|--------------------------------------------------------------------------
*/

test('repeated shipping updates do not send duplicate emails', function () {
    $admin = adminOrderTestAdmin();

    $order = adminOrderTestOrder();

    $this->actingAs($admin)
        ->patch(
            adminOrderFulfillmentUrl($order),
            adminOrderShippingData()
        )
        ->assertSessionHasNoErrors();

    $originalShipment = $order->fresh()
        ->shipped_at->timestamp;

    $originalEmail = $order->fresh()
        ->shipping_email_sent_at->timestamp;

    $this->travel(10)->minutes();

    $this->patch(
        adminOrderFulfillmentUrl($order),
        adminOrderShippingData()
    )->assertSessionHasNoErrors();

    expect($order->fresh()->shipped_at->timestamp)
        ->toBe($originalShipment);

    expect($order->fresh()->shipping_email_sent_at->timestamp)
        ->toBe($originalEmail);

    Mail::assertSent(OrderShipped::class, 1);

    $this->travelBack();
});

test('claimed shipping emails are not sent again', function () {
    $admin = adminOrderTestAdmin();

    $order = adminOrderTestOrder(
        fulfillment: 'shipped'
    );

    $order->update([
        'shipping_email_status' => 'sending',
        'shipping_email_sent_at' => null,
    ]);

    $this->actingAs($admin)
        ->patch(
            adminOrderFulfillmentUrl($order),
            adminOrderShippingData()
        )
        ->assertSessionHasNoErrors();

    Mail::assertNothingSent();

    expect($order->fresh()->shipping_email_status)
        ->toBe('sending');
});

test('completed orders preserve their original delivery timestamp', function () {
    $admin = adminOrderTestAdmin();

    $order = adminOrderTestOrder(
        fulfillment: 'completed'
    );

    $originalDelivery = $order
        ->delivered_at->timestamp;

    $this->travel(10)->minutes();

    $this->actingAs($admin)
        ->patch(adminOrderFulfillmentUrl($order), [
            'fulfillment_status' => 'completed',
        ])
        ->assertSessionHasNoErrors();

    expect($order->fresh()->delivered_at->timestamp)
        ->toBe($originalDelivery);

    Mail::assertNothingSent();

    $this->travelBack();
});

/*
|--------------------------------------------------------------------------
| Withdrawal fulfillment restrictions
|--------------------------------------------------------------------------
*/

test('unverified withdrawals prevent shipping', function () {
    $admin = adminOrderTestAdmin();

    $order = adminOrderTestOrder();

    $withdrawal = adminOrderTestWithdrawal($order);

    $this->actingAs($admin)
        ->get(route('admin.orders.show', $order))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where(
                'fulfillment_block.reason',
                'withdrawal_unverified'
            )
            ->where(
                'fulfillment_block.withdrawal_id',
                $withdrawal->id
            )
        );

    $this->patch(
        adminOrderFulfillmentUrl($order),
        adminOrderShippingData()
    )->assertSessionHasErrors(
        'fulfillment_status'
    );

    expect($order->fresh()->fulfillment_status)
        ->toBe('unfulfilled');

    Mail::assertNothingSent();
});

test('verified withdrawals prevent shipping', function (
    string $status
) {
    $admin = adminOrderTestAdmin();

    $order = adminOrderTestOrder();

    adminOrderTestWithdrawal(
        $order,
        $status,
        true
    );

    $this->actingAs($admin)
        ->get(route('admin.orders.show', $order))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where(
                'fulfillment_block.reason',
                'withdrawal_verified'
            )
        );

    $this->patch(
        adminOrderFulfillmentUrl($order),
        adminOrderShippingData()
    )->assertSessionHasErrors(
        'fulfillment_status'
    );

    expect($order->fresh()->fulfillment_status)
        ->toBe('unfulfilled');

    Mail::assertNothingSent();

})->with([
    'submitted',
    'awaiting_return',
    'return_received',
    'refund_pending',
    'closed',
]);

test('resolved invalid and duplicate withdrawals do not block fulfillment', function (
    string $status
) {
    $admin = adminOrderTestAdmin();

    $order = adminOrderTestOrder();

    adminOrderTestWithdrawal(
        $order,
        $status
    );

    $this->actingAs($admin)
        ->get(route('admin.orders.show', $order))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('fulfillment_block', null)
        );

    $this->patch(
        adminOrderFulfillmentUrl($order),
        adminOrderShippingData()
    )->assertSessionHasNoErrors();

    expect($order->fresh()->fulfillment_status)
        ->toBe('shipped');

    Mail::assertSent(OrderShipped::class, 1);

})->with([
    'invalid',
    'duplicate',
]);

test('verified withdrawals take priority over unverified notices', function () {
    $admin = adminOrderTestAdmin();

    $order = adminOrderTestOrder();

    adminOrderTestWithdrawal($order);

    $verified = adminOrderTestWithdrawal(
        $order,
        verified: true
    );

    $this->actingAs($admin)
        ->get(route('admin.orders.show', $order))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where(
                'fulfillment_block.reason',
                'withdrawal_verified'
            )
            ->where(
                'fulfillment_block.withdrawal_id',
                $verified->id
            )
        );
});

/*
|--------------------------------------------------------------------------
| Refund fulfillment restrictions
|--------------------------------------------------------------------------
*/

test('refunded orders cannot be shipped', function () {
    $admin = adminOrderTestAdmin();

    $order = adminOrderTestOrder();

    $withdrawal = adminOrderTestWithdrawal(
        $order,
        'closed',
        true
    );

    adminOrderTestRefund(
        $order,
        'refunded',
        $withdrawal
    );

    $this->actingAs($admin)
        ->get(route('admin.orders.show', $order))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where(
                'fulfillment_block.reason',
                'refunded'
            )
        );

    $this->patch(
        adminOrderFulfillmentUrl($order),
        adminOrderShippingData()
    )->assertSessionHasErrors(
        'fulfillment_status'
    );

    expect($order->fresh()->fulfillment_status)
        ->toBe('unfulfilled');

    Mail::assertNothingSent();
});

test('active refunds block fulfillment', function (
    string $status
) {
    $admin = adminOrderTestAdmin();

    $order = adminOrderTestOrder();

    $withdrawal = adminOrderTestWithdrawal(
        $order,
        'refund_pending',
        true
    );

    adminOrderTestRefund(
        $order,
        $status,
        $withdrawal
    );

    $this->actingAs($admin)
        ->get(route('admin.orders.show', $order))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where(
                'fulfillment_block.reason',
                'refund_pending'
            )
        );

    $this->patch(
        adminOrderFulfillmentUrl($order),
        adminOrderShippingData()
    )->assertSessionHasErrors(
        'fulfillment_status'
    );

    expect($order->fresh()->fulfillment_status)
        ->toBe('unfulfilled');

    Mail::assertNothingSent();

})->with([
    'created',
    'submitting',
    'uncertain',
    'queued',
    'pending',
    'processing',
]);

test('failed refunds do not remove withdrawal restrictions', function (
    string $status
) {
    $admin = adminOrderTestAdmin();

    $order = adminOrderTestOrder();

    $withdrawal = adminOrderTestWithdrawal(
        $order,
        'refund_pending',
        true
    );

    adminOrderTestRefund(
        $order,
        $status,
        $withdrawal
    );

    $this->actingAs($admin)
        ->get(route('admin.orders.show', $order))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where(
                'fulfillment_block.reason',
                'withdrawal_verified'
            )
        );

    $this->patch(
        adminOrderFulfillmentUrl($order),
        adminOrderShippingData()
    )->assertSessionHasErrors(
        'fulfillment_status'
    );

    expect($order->fresh()->fulfillment_status)
        ->toBe('unfulfilled');

    Mail::assertNothingSent();

})->with([
    'failed',
    'canceled',
]);

test('blocked fulfillment updates cannot change tracking information', function () {
    $admin = adminOrderTestAdmin();

    $order = adminOrderTestOrder();

    adminOrderTestWithdrawal(
        $order,
        'refund_pending',
        true
    );

    $this->actingAs($admin)
        ->patch(
            adminOrderFulfillmentUrl($order),
            adminOrderShippingData()
        )
        ->assertSessionHasErrors(
            'fulfillment_status'
        );

    $order->refresh();

    expect($order->shipping_carrier)
        ->toBeNull();

    expect($order->tracking_number)
        ->toBeNull();

    expect($order->tracking_url)
        ->toBeNull();

    expect($order->shipped_at)
        ->toBeNull();

    expect($order->shipping_email_sent_at)
        ->toBeNull();

    Mail::assertNothingSent();
});
test('uncertain shipping emails are not automatically resent', function () {
    $admin = adminOrderTestAdmin();

    $order = adminOrderTestOrder(
        fulfillment: 'shipped'
    );

    $order->update([
        'shipping_email_status' => 'uncertain',
        'shipping_email_sent_at' => null,
    ]);

    $this->actingAs($admin)
        ->patch(
            adminOrderFulfillmentUrl($order),
            adminOrderShippingData()
        )
        ->assertSessionHasNoErrors();

    $order->refresh();

    expect($order->shipping_email_status)
        ->toBe('uncertain');

    expect($order->shipping_email_sent_at)
        ->toBeNull();

    expect($order->fulfillment_status)
        ->toBe('shipped');

    Mail::assertNothingSent();
});
