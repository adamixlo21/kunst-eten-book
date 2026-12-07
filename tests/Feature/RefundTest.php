<?php

use App\Mail\RefundConfirmation;
use App\Models\Order;
use App\Models\Refund;
use App\Models\User;
use App\Models\Withdrawal;
use App\Services\MollieRefundService;
use App\Services\RefundNotificationService;
use App\Services\RefundSynchronizationService;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Mollie\Api\MollieApiClient;
use Mollie\Laravel\Facades\Mollie;

beforeEach(function () {
    Mail::fake();

    // Prevent any real Mollie API requests.
    Mollie::swap(
        MollieApiClient::fake([])
    );
});

/*
|--------------------------------------------------------------------------
| Test helpers
|--------------------------------------------------------------------------
*/

function refundTestAdmin(): User
{
    $user = User::factory()->create();

    $user->forceFill([
        'is_admin' => true,
    ])->save();

    return $user;
}

function refundTestOrder(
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

        'shipped_at' => in_array(
            $fulfillment,
            ['shipped', 'completed'],
            true
        ) ? now()->subDay() : null,
    ]);
}

function refundTestWithdrawal(
    Order $order,
    string $status = 'refund_pending',
    bool $verified = true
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

function refundTestRecord(
    Withdrawal $withdrawal,
    string $status = 'pending',
    bool $hasRemoteId = true
): Refund {
    return Refund::create([
        'order_id' => $withdrawal->order_id,
        'withdrawal_id' => $withdrawal->id,
        'reference' => (string) Str::uuid(),

        'mollie_refund_id' => $hasRemoteId
            ? 're_'.Str::random(20)
            : null,

        'amount' => '249.99',
        'currency' => 'EUR',
        'status' => $status,
        'description' => 'Test withdrawal refund',

        'refunded_at' => $status === 'refunded'
            ? now()
            : null,

        'confirmation_email_status' => 'pending',
    ]);
}

function refundTestRemote(
    Refund $refund,
    string $status = 'refunded',
    array $overrides = []
): object {
    return (object) array_replace([
        'id' => $refund->mollie_refund_id
            ?? 're_'.Str::random(20),

        'paymentId' => $refund->order->mollie_payment_id,

        'mode' => 'test',

        'status' => $status,

        'amount' => (object) [
            'currency' => $refund->currency,
            'value' => (string) $refund->amount,
        ],

        'metadata' => (object) [
            'refund_reference' => $refund->reference,
            'order_id' => $refund->order_id,
            'withdrawal_id' => $refund->withdrawal_id,
        ],
    ], $overrides);
}

function refundTestUrl(Withdrawal $withdrawal): string
{
    return '/admin/withdrawals/'
        .$withdrawal->id
        .'/refunds';
}

/**
 * Block all refund service operations.
 *
 * Used when the controller must reject a request
 * before communicating with Mollie.
 */
function blockRefundTestService(): void
{
    $service = Mockery::mock(
        MollieRefundService::class
    );

    $service->shouldNotReceive('validatePayment');
    $service->shouldNotReceive('createRefund');
    $service->shouldNotReceive('findRefund');

    app()->instance(
        MollieRefundService::class,
        $service
    );
}

/*
|--------------------------------------------------------------------------
| Refund creation
|--------------------------------------------------------------------------
*/

test('administrators can submit a full refund', function () {
    $admin = refundTestAdmin();

    $order = refundTestOrder();

    $withdrawal = refundTestWithdrawal($order);

    $service = Mockery::mock(
        MollieRefundService::class
    );

    $service->shouldReceive('validatePayment')
        ->once()
        ->andReturn(new stdClass());

    $service->shouldReceive('createRefund')
        ->once()
        ->andReturnUsing(function (Refund $refund) {
            expect($refund->status)
                ->toBe('submitting');

            expect($refund->amount)
                ->toBe('249.99');

            expect(Str::isUuid($refund->reference))
                ->toBeTrue();

            return refundTestRemote(
                $refund,
                'pending'
            );
        });

    app()->instance(
        MollieRefundService::class,
        $service
    );

    $this->actingAs($admin)
        ->post(refundTestUrl($withdrawal), [
            'confirmed' => true,
        ])
        ->assertRedirect(
            route('admin.withdrawals.show', $withdrawal)
        )
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success');

    $this->assertDatabaseCount('refunds', 1);

    $refund = Refund::firstOrFail();

    expect($refund->status)
        ->toBe('pending');

    expect($refund->amount)
        ->toBe('249.99');

    expect($refund->mollie_refund_id)
        ->not->toBeNull();

    expect($withdrawal->fresh()->status)
        ->toBe('refund_pending');

    Mail::assertNothingSent();
});

test('refund submission requires administrator confirmation', function () {
    blockRefundTestService();

    $admin = refundTestAdmin();

    $withdrawal = refundTestWithdrawal(
        refundTestOrder()
    );

    $this->actingAs($admin)
        ->post(refundTestUrl($withdrawal), [
            'confirmed' => false,
        ])
        ->assertSessionHasErrors('confirmed');

    $this->assertDatabaseCount('refunds', 0);
});

test('unpaid orders cannot be refunded', function () {
    blockRefundTestService();

    $admin = refundTestAdmin();

    $withdrawal = refundTestWithdrawal(
        refundTestOrder('pending')
    );

    $this->actingAs($admin)
        ->post(refundTestUrl($withdrawal), [
            'confirmed' => true,
        ])
        ->assertSessionHasErrors('refund');

    $this->assertDatabaseCount('refunds', 0);
});

test('unverified withdrawals cannot be refunded', function () {
    blockRefundTestService();

    $admin = refundTestAdmin();

    $withdrawal = refundTestWithdrawal(
        refundTestOrder(),
        verified: false
    );

    $this->actingAs($admin)
        ->post(refundTestUrl($withdrawal), [
            'confirmed' => true,
        ])
        ->assertSessionHasErrors('refund');

    $this->assertDatabaseCount('refunds', 0);
});

test('withdrawals must be refund pending before refund submission', function (
    string $status
) {
    blockRefundTestService();

    $admin = refundTestAdmin();

    $withdrawal = refundTestWithdrawal(
        refundTestOrder(),
        $status
    );

    $this->actingAs($admin)
        ->post(refundTestUrl($withdrawal), [
            'confirmed' => true,
        ])
        ->assertSessionHasErrors('refund');

    $this->assertDatabaseCount('refunds', 0);

})->with([
    'submitted',
    'awaiting_return',
    'return_received',
    'closed',
    'invalid',
    'duplicate',
]);

test('existing refunds block another refund attempt', function (
    string $status
) {
    blockRefundTestService();

    $admin = refundTestAdmin();

    $withdrawal = refundTestWithdrawal(
        refundTestOrder()
    );

    refundTestRecord($withdrawal, $status);

    $this->actingAs($admin)
        ->post(refundTestUrl($withdrawal), [
            'confirmed' => true,
            'retry_confirmed' => true,
        ])
        ->assertSessionHasErrors('refund');

    $this->assertDatabaseCount('refunds', 1);

})->with([
    'created',
    'submitting',
    'uncertain',
    'queued',
    'pending',
    'processing',
    'refunded',
]);

test('shipped orders require return evidence before refund submission', function () {
    $admin = refundTestAdmin();

    $order = refundTestOrder(
        fulfillment: 'shipped'
    );

    $withdrawal = refundTestWithdrawal($order);

    $service = Mockery::mock(
        MollieRefundService::class
    );

    $service->shouldReceive('validatePayment')
        ->once()
        ->andReturn(new stdClass());

    $service->shouldNotReceive('createRefund');

    app()->instance(
        MollieRefundService::class,
        $service
    );

    $this->actingAs($admin)
        ->post(refundTestUrl($withdrawal), [
            'confirmed' => true,
        ])
        ->assertSessionHasErrors('refund');

    $this->assertDatabaseCount('refunds', 0);
});

test('partial order refunds are rejected', function () {
    $admin = refundTestAdmin();

    $order = refundTestOrder();

    $order->update([
        'quantity' => 2,
        'total_price' => '499.98',
    ]);

    $withdrawal = refundTestWithdrawal($order);

    $withdrawal->update([
        'quantity' => 1,
    ]);

    $service = Mockery::mock(
        MollieRefundService::class
    );

    $service->shouldReceive('validatePayment')
        ->once()
        ->andReturn(new stdClass());

    $service->shouldNotReceive('createRefund');

    app()->instance(
        MollieRefundService::class,
        $service
    );

    $this->actingAs($admin)
        ->post(refundTestUrl($withdrawal), [
            'confirmed' => true,
        ])
        ->assertSessionHasErrors('refund');

    $this->assertDatabaseCount('refunds', 0);
});

test('payment verification failures prevent refund creation', function () {
    $admin = refundTestAdmin();

    $withdrawal = refundTestWithdrawal(
        refundTestOrder()
    );

    $service = Mockery::mock(
        MollieRefundService::class
    );

    $service->shouldReceive('validatePayment')
        ->once()
        ->andThrow(
            new RuntimeException('Invalid payment')
        );

    $service->shouldNotReceive('createRefund');

    app()->instance(
        MollieRefundService::class,
        $service
    );

    $this->actingAs($admin)
        ->post(refundTestUrl($withdrawal), [
            'confirmed' => true,
        ])
        ->assertSessionHasErrors('refund');

    $this->assertDatabaseCount('refunds', 0);
});

test('uncertain refund submissions are preserved and cannot be retried', function () {
    $admin = refundTestAdmin();

    $withdrawal = refundTestWithdrawal(
        refundTestOrder()
    );

    $service = Mockery::mock(
        MollieRefundService::class
    );

    $service->shouldReceive('validatePayment')
        ->once()
        ->andReturn(new stdClass());

    $service->shouldReceive('createRefund')
        ->once()
        ->andThrow(
            new RuntimeException('Connection interrupted')
        );

    app()->instance(
        MollieRefundService::class,
        $service
    );

    $this->actingAs($admin)
        ->post(refundTestUrl($withdrawal), [
            'confirmed' => true,
        ])
        ->assertSessionHas('error');

    $refund = Refund::firstOrFail();

    expect($refund->status)
        ->toBe('uncertain');

    expect($refund->reference)
        ->not->toBeEmpty();

    $this->post(refundTestUrl($withdrawal), [
        'confirmed' => true,
        'retry_confirmed' => true,
    ])
        ->assertSessionHasErrors('refund');

    $this->assertDatabaseCount('refunds', 1);
});

/*
|--------------------------------------------------------------------------
| Failed refund recovery
|--------------------------------------------------------------------------
*/

test('failed refund attempts require separate retry confirmation', function (
    string $status
) {
    blockRefundTestService();

    $admin = refundTestAdmin();

    $withdrawal = refundTestWithdrawal(
        refundTestOrder()
    );

    refundTestRecord($withdrawal, $status);

    $this->actingAs($admin)
        ->post(refundTestUrl($withdrawal), [
            'confirmed' => true,
        ])
        ->assertSessionHasErrors('retry_confirmed');

    $this->assertDatabaseCount('refunds', 1);

})->with([
    'failed',
    'canceled',
]);

test('verified failed refunds can receive a new authorized attempt', function (
    string $status
) {
    $admin = refundTestAdmin();

    $withdrawal = refundTestWithdrawal(
        refundTestOrder()
    );

    $previous = refundTestRecord(
        $withdrawal,
        $status
    );

    $service = Mockery::mock(
        MollieRefundService::class
    );

    $service->shouldReceive('validatePayment')
        ->once()
        ->andReturn(new stdClass());

    $service->shouldReceive('findRefund')
        ->once()
        ->andReturn(
            refundTestRemote($previous, $status)
        );

    $service->shouldReceive('createRefund')
        ->once()
        ->andReturnUsing(function (Refund $refund) {
            return refundTestRemote(
                $refund,
                'pending'
            );
        });

    app()->instance(
        MollieRefundService::class,
        $service
    );

    $this->actingAs($admin)
        ->post(refundTestUrl($withdrawal), [
            'confirmed' => true,
            'retry_confirmed' => true,
        ])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success');

    $this->assertDatabaseCount('refunds', 2);

    $new = Refund::latest('id')->firstOrFail();

    expect($previous->fresh()->status)
        ->toBe($status);

    expect($new->status)
        ->toBe('pending');

    expect($new->reference)
        ->not->toBe($previous->reference);

})->with([
    'failed',
    'canceled',
]);

test('refund retry is blocked when Mollie reports a conflicting status', function () {
    $admin = refundTestAdmin();

    $withdrawal = refundTestWithdrawal(
        refundTestOrder()
    );

    $previous = refundTestRecord(
        $withdrawal,
        'failed'
    );

    $service = Mockery::mock(
        MollieRefundService::class
    );

    $service->shouldReceive('validatePayment')
        ->once()
        ->andReturn(new stdClass());

    $service->shouldReceive('findRefund')
        ->once()
        ->andReturn(
            refundTestRemote($previous, 'pending')
        );

    $service->shouldNotReceive('createRefund');

    app()->instance(
        MollieRefundService::class,
        $service
    );

    $this->actingAs($admin)
        ->post(refundTestUrl($withdrawal), [
            'confirmed' => true,
            'retry_confirmed' => true,
        ])
        ->assertSessionHasErrors('refund');

    $this->assertDatabaseCount('refunds', 1);
});

/*
|--------------------------------------------------------------------------
| Mollie payment validation
|--------------------------------------------------------------------------
*/

test('refund service rejects invalid original payments', function (
    string $mode,
    string $status,
    string $amount,
    string $currency
) {
    $order = refundTestOrder();

    $payment = new class(
        $order,
        $mode,
        $status,
        $amount,
        $currency
    ) {
        public string $id;
        public object $amount;

        public function __construct(
            Order $order,
            public string $mode,
            public string $status,
            string $amount,
            string $currency
        ) {
            $this->id = $order->mollie_payment_id;

            $this->amount = (object) [
                'currency' => $currency,
                'value' => $amount,
            ];
        }

        public function isPaid(): bool
        {
            return $this->status === 'paid';
        }
    };

    $service = Mockery::mock(
        MollieRefundService::class
    )->makePartial();

    $service->shouldReceive('getPayment')
        ->once()
        ->andReturn($payment);

    expect(
        fn () => $service->validatePayment($order)
    )->toThrow(RuntimeException::class);

})->with([
    'live mode' => [
        'live', 'paid', '249.99', 'EUR',
    ],

    'unpaid payment' => [
        'test', 'open', '249.99', 'EUR',
    ],

    'incorrect amount' => [
        'test', 'paid', '1.00', 'EUR',
    ],

    'incorrect currency' => [
        'test', 'paid', '249.99', 'USD',
    ],
]);

test('refund service rejects submission of uncertain refunds', function () {
    $withdrawal = refundTestWithdrawal(
        refundTestOrder()
    );

    $refund = refundTestRecord(
        $withdrawal,
        'uncertain',
        false
    );

    expect(
        fn () => app(MollieRefundService::class)
            ->createRefund($refund)
    )->toThrow(
        RuntimeException::class,
        'This refund is not available for submission.'
    );
});

/*
|--------------------------------------------------------------------------
| Refund synchronization
|--------------------------------------------------------------------------
*/

test('completed refunds automatically close the withdrawal', function () {
    $order = refundTestOrder();

    $withdrawal = refundTestWithdrawal($order);

    $refund = refundTestRecord($withdrawal);

    $service = app(
        RefundSynchronizationService::class
    );

    $service->applyRemoteRefund(
        $refund,
        refundTestRemote($refund)
    );

    $refund->refresh();
    $withdrawal->refresh();

    expect($refund->status)
        ->toBe('refunded');

    expect($refund->refunded_at)
        ->not->toBeNull();

    expect($withdrawal->status)
        ->toBe('closed');

    expect($withdrawal->closed_at)
        ->not->toBeNull();

    expect($order->fresh()->status)
        ->toBe('paid');
});

test('active refunds do not close withdrawals', function (
    string $status
) {
    $withdrawal = refundTestWithdrawal(
        refundTestOrder()
    );

    $refund = refundTestRecord(
        $withdrawal,
        'submitting',
        false
    );

    app(RefundSynchronizationService::class)
        ->applyRemoteRefund(
            $refund,
            refundTestRemote($refund, $status)
        );

    expect($refund->fresh()->status)
        ->toBe($status);

    expect($refund->fresh()->refunded_at)
        ->toBeNull();

    expect($withdrawal->fresh()->status)
        ->toBe('refund_pending');

})->with([
    'queued',
    'pending',
    'processing',
    'failed',
    'canceled',
]);

test('uncertain refunds can be recovered using their persistent reference', function () {
    $withdrawal = refundTestWithdrawal(
        refundTestOrder()
    );

    $refund = refundTestRecord(
        $withdrawal,
        'uncertain',
        false
    );

    $remote = refundTestRemote(
        $refund,
        'pending'
    );

    app(RefundSynchronizationService::class)
        ->applyRemoteRefund($refund, $remote);

    expect($refund->fresh()->status)
        ->toBe('pending');

    expect($refund->fresh()->mollie_refund_id)
        ->toBe($remote->id);
});

test('refund synchronization rejects mismatched remote information', function (
    string $field
) {
    $withdrawal = refundTestWithdrawal(
        refundTestOrder()
    );

    $refund = refundTestRecord($withdrawal);

    $overrides = match ($field) {
        'amount' => [
            'amount' => (object) [
                'currency' => 'EUR',
                'value' => '1.00',
            ],
        ],

        'currency' => [
            'amount' => (object) [
                'currency' => 'USD',
                'value' => '249.99',
            ],
        ],

        'payment' => [
            'paymentId' => 'tr_incorrect123',
        ],

        'mode' => [
            'mode' => 'live',
        ],

        'remote_id' => [
            'id' => 're_incorrect123',
        ],

        'reference' => [
            'metadata' => (object) [
                'refund_reference' => 'incorrect-reference',
            ],
        ],

        'order_metadata' => [
            'metadata' => (object) [
                'order_id' => 999999,
            ],
        ],

        'withdrawal_metadata' => [
            'metadata' => (object) [
                'withdrawal_id' => 999999,
            ],
        ],
    };

    expect(fn () =>
    app(RefundSynchronizationService::class)
        ->applyRemoteRefund(
            $refund,
            refundTestRemote(
                $refund,
                'refunded',
                $overrides
            )
        )
    )->toThrow(RuntimeException::class);

    expect($refund->fresh()->status)
        ->toBe('pending');

    expect($withdrawal->fresh()->status)
        ->toBe('refund_pending');

})->with([
    'amount',
    'currency',
    'payment',
    'mode',
    'remote_id',
    'reference',
    'order_metadata',
    'withdrawal_metadata',
]);

test('completed refunds cannot return to pending', function () {
    $withdrawal = refundTestWithdrawal(
        refundTestOrder(),
        'closed'
    );

    $refund = refundTestRecord(
        $withdrawal,
        'refunded'
    );

    app(RefundSynchronizationService::class)
        ->applyRemoteRefund(
            $refund,
            refundTestRemote($refund, 'pending')
        );

    expect($refund->fresh()->status)
        ->toBe('refunded');

    expect($withdrawal->fresh()->status)
        ->toBe('closed');
});

test('conflicting terminal refund statuses require review', function () {
    $withdrawal = refundTestWithdrawal(
        refundTestOrder(),
        'closed'
    );

    $refund = refundTestRecord(
        $withdrawal,
        'refunded'
    );

    expect(fn () =>
    app(RefundSynchronizationService::class)
        ->applyRemoteRefund(
            $refund,
            refundTestRemote($refund, 'failed')
        )
    )->toThrow(RuntimeException::class);

    expect($refund->fresh()->status)
        ->toBe('refunded');
});

test('repeated successful synchronization preserves completion timestamps', function () {
    $withdrawal = refundTestWithdrawal(
        refundTestOrder()
    );

    $refund = refundTestRecord($withdrawal);

    $service = app(
        RefundSynchronizationService::class
    );

    $remote = refundTestRemote($refund);

    $service->applyRemoteRefund($refund, $remote);

    $refundedAt = $refund->fresh()
        ->refunded_at->timestamp;

    $closedAt = $withdrawal->fresh()
        ->closed_at->timestamp;

    $this->travel(10)->minutes();

    $service->applyRemoteRefund($refund, $remote);

    expect($refund->fresh()->refunded_at->timestamp)
        ->toBe($refundedAt);

    expect($withdrawal->fresh()->closed_at->timestamp)
        ->toBe($closedAt);

    $this->travelBack();
});

test('administrators can synchronize an existing refund', function () {
    $admin = refundTestAdmin();

    $withdrawal = refundTestWithdrawal(
        refundTestOrder()
    );

    $refund = refundTestRecord($withdrawal);

    $service = Mockery::mock(
        MollieRefundService::class
    );

    $service->shouldReceive('findRefund')
        ->once()
        ->andReturn(
            refundTestRemote($refund)
        );

    $service->shouldNotReceive('createRefund');

    app()->instance(
        MollieRefundService::class,
        $service
    );

    $this->actingAs($admin)
        ->patch(
            refundTestUrl($withdrawal)
            .'/'.$refund->id.'/sync'
        )
        ->assertSessionHas('success');

    expect($refund->fresh()->status)
        ->toBe('refunded');

    expect($withdrawal->fresh()->status)
        ->toBe('closed');
});

test('refunds cannot be synchronized through another withdrawal', function () {
    blockRefundTestService();

    $admin = refundTestAdmin();

    $first = refundTestWithdrawal(
        refundTestOrder()
    );

    $second = refundTestWithdrawal(
        refundTestOrder()
    );

    $refund = refundTestRecord($first);

    $this->actingAs($admin)
        ->patch(
            refundTestUrl($second)
            .'/'.$refund->id.'/sync'
        )
        ->assertNotFound();

    expect($refund->fresh()->status)
        ->toBe('pending');
});

/*
|--------------------------------------------------------------------------
| Refund confirmation emails
|--------------------------------------------------------------------------
*/

test('completed refunds send a confirmation email', function () {
    $withdrawal = refundTestWithdrawal(
        refundTestOrder(),
        'closed'
    );

    $refund = refundTestRecord(
        $withdrawal,
        'refunded'
    );

    $result = app(RefundNotificationService::class)
        ->sendConfirmation($refund);

    expect($result)->toBeTrue();

    expect($refund->fresh()->confirmation_email_status)
        ->toBe('sent');

    expect($refund->fresh()->confirmation_email_sent_at)
        ->not->toBeNull();

    Mail::assertSent(
        RefundConfirmation::class,
        1
    );

    Mail::assertSent(
        RefundConfirmation::class,
        fn ($mail) => $mail->hasTo(
            'customer@example.com'
        )
    );
});

test('unfinished refunds do not send confirmation emails', function (
    string $status
) {
    $withdrawal = refundTestWithdrawal(
        refundTestOrder()
    );

    $refund = refundTestRecord(
        $withdrawal,
        $status
    );

    $result = app(RefundNotificationService::class)
        ->sendConfirmation($refund);

    expect($result)->toBeFalse();

    expect($refund->fresh()->confirmation_email_sent_at)
        ->toBeNull();

    Mail::assertNothingSent();

})->with([
    'submitting',
    'uncertain',
    'pending',
    'processing',
    'failed',
    'canceled',
]);

test('refund confirmation emails cannot be sent twice', function () {
    $withdrawal = refundTestWithdrawal(
        refundTestOrder(),
        'closed'
    );

    $refund = refundTestRecord(
        $withdrawal,
        'refunded'
    );

    $service = app(
        RefundNotificationService::class
    );

    expect($service->sendConfirmation($refund))
        ->toBeTrue();

    expect($service->sendConfirmation($refund))
        ->toBeFalse();

    Mail::assertSent(
        RefundConfirmation::class,
        1
    );
});

test('uncertain or in progress confirmation emails are not resent', function (
    string $emailStatus
) {
    $withdrawal = refundTestWithdrawal(
        refundTestOrder(),
        'closed'
    );

    $refund = refundTestRecord(
        $withdrawal,
        'refunded'
    );

    $refund->update([
        'confirmation_email_status' => $emailStatus,
    ]);

    expect(
        app(RefundNotificationService::class)
            ->sendConfirmation($refund)
    )->toBeFalse();

    Mail::assertNothingSent();

})->with([
    'sending',
    'uncertain',
]);

/*
|--------------------------------------------------------------------------
| Customer refund information
|--------------------------------------------------------------------------
*/

test('customers can see completed refunds', function () {
    $order = refundTestOrder();

    $withdrawal = refundTestWithdrawal(
        $order,
        'closed'
    );

    refundTestRecord($withdrawal, 'refunded');

    $this->withSession([
        'order_access_email' => $order->email,

        'order_access_expires_at' =>
            now()->addHour()->timestamp,
    ])
        ->get(route('orders.show', $order))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('order.refund_status', 'refunded')
            ->where('order.refunded_amount', '249.99')
            ->where('order.withdrawal.status', 'closed')
            ->where('order.can_withdraw', false)
        );
});

test('customers see the correct refund status', function (
    string $status,
    string $customerStatus
) {
    $order = refundTestOrder();

    $withdrawal = refundTestWithdrawal($order);

    refundTestRecord($withdrawal, $status);

    $this->withSession([
        'order_access_email' => $order->email,

        'order_access_expires_at' =>
            now()->addHour()->timestamp,
    ])
        ->get(route('orders.show', $order))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where(
                'order.refund_status',
                $customerStatus
            )
            ->where('order.refunded_amount', '0.00')
            ->where('order.can_withdraw', false)
        );

})->with([
    ['pending', 'pending'],
    ['processing', 'pending'],
    ['queued', 'pending'],
    ['failed', 'under_review'],
    ['canceled', 'under_review'],
    ['uncertain', 'under_review'],
    ['submitting', 'under_review'],
]);

/*
|--------------------------------------------------------------------------
| Refund authorization
|--------------------------------------------------------------------------
*/

test('guests cannot submit refunds', function () {
    blockRefundTestService();

    $withdrawal = refundTestWithdrawal(
        refundTestOrder()
    );

    $this->post(refundTestUrl($withdrawal), [
        'confirmed' => true,
    ])
        ->assertRedirect(route('login'));

    $this->assertDatabaseCount('refunds', 0);
});

test('normal users cannot submit refunds', function () {
    blockRefundTestService();

    $user = User::factory()->create();

    $user->forceFill([
        'is_admin' => false,
    ])->save();

    $withdrawal = refundTestWithdrawal(
        refundTestOrder()
    );

    $this->actingAs($user)
        ->post(refundTestUrl($withdrawal), [
            'confirmed' => true,
        ])
        ->assertForbidden();

    $this->assertDatabaseCount('refunds', 0);
});
