<?php

use App\Mail\WithdrawalConfirmation;
use App\Models\Order;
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

/**
 * Create a test administrator.
 */
function withdrawalTestAdmin(): User
{
    $user = User::factory()->create();

    $user->forceFill([
        'is_admin' => true,
    ])->save();

    return $user;
}

/**
 * Create a customer order.
 */
function withdrawalTestOrder(
    string $status = 'paid',
    string $fulfillment = 'unfulfilled',
    string $email = 'customer@example.com'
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
        'status' => $status,
        'fulfillment_status' => $fulfillment,
        'checkout_token' => (string) Str::uuid(),
        'mollie_payment_id' => 'tr_'.Str::random(20),

        'shipped_at' => in_array(
            $fulfillment,
            ['shipped', 'completed'],
            true
        ) ? now()->subDays(2) : null,
    ]);
}

/**
 * Create a withdrawal notice.
 */
function withdrawalTestNotice(
    ?Order $order = null,
    string $status = 'submitted',
    bool $verified = false
): Withdrawal {
    return Withdrawal::create([
        'order_id' => $order?->id,

        'reference' =>
            'WD-'.Str::upper(Str::random(12)),

        'order_number' =>
            $order ? (string) $order->id : '999999',

        'name' => $order?->name ?? 'Test Customer',

        'email' =>
            $order?->email ?? 'customer@example.com',

        'quantity' => $order?->quantity,

        'reason' => 'Test withdrawal notice',

        'status' => $status,

        'submitted_at' => now(),

        'verified_at' => $verified ? now() : null,
    ]);
}

/**
 * Valid customer withdrawal data.
 */
function validWithdrawalTestData(Order $order): array
{
    return [
        'order_number' => (string) $order->id,
        'name' => $order->name,
        'email' => $order->email,
        'reason' => 'I wish to return my order.',
        'confirmed' => true,
    ];
}

/*
|--------------------------------------------------------------------------
| Public withdrawal tests
|--------------------------------------------------------------------------
*/

test('customers can open the withdrawal page', function () {
    $this->get(route('withdrawal.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('withdrawal/index')
            ->where('order', null)
        );
});

test('customers can open the standard withdrawal form', function () {
    $this->get(route('withdrawal.form'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('withdrawal/form')
        );
});

test('customers can submit a withdrawal', function () {
    $order = withdrawalTestOrder();

    $this->post(
        route('withdrawal.store'),
        validWithdrawalTestData($order)
    )
        ->assertRedirect(
            route('withdrawal.confirmation')
        )
        ->assertSessionHas(
            'withdrawal_duplicate',
            false
        );

    $this->assertDatabaseCount('withdrawals', 1);

    $notice = Withdrawal::firstOrFail();

    expect($notice->order_id)
        ->toBe($order->id);

    expect($notice->status)
        ->toBe('submitted');

    expect($notice->quantity)
        ->toBe(1);

    expect($notice->reference)
        ->toStartWith('WD-');

    expect($notice->verified_at)
        ->toBeNull();

    expect($notice->confirmation_email_sent_at)
        ->not->toBeNull();

    Mail::assertSent(
        WithdrawalConfirmation::class,
        1
    );
});

test('withdrawal requires customer information', function () {
    $this->post(route('withdrawal.store'), [])
        ->assertSessionHasErrors([
            'order_number',
            'name',
            'email',
            'confirmed',
        ]);

    $this->assertDatabaseCount('withdrawals', 0);

    Mail::assertNothingSent();
});

test('withdrawal requires customer confirmation', function () {
    $order = withdrawalTestOrder();

    $data = validWithdrawalTestData($order);

    $data['confirmed'] = false;

    $this->post(
        route('withdrawal.store'),
        $data
    )
        ->assertSessionHasErrors('confirmed');

    $this->assertDatabaseCount('withdrawals', 0);

    Mail::assertNothingSent();
});

test('withdrawal normalizes order numbers and email addresses', function () {
    $order = withdrawalTestOrder();

    $data = validWithdrawalTestData($order);

    $data['order_number'] = '#000'.$order->id;

    $data['email'] = strtoupper($order->email);

    $this->post(
        route('withdrawal.store'),
        $data
    )
        ->assertRedirect(
            route('withdrawal.confirmation')
        );

    $this->assertDatabaseHas('withdrawals', [
        'order_id' => $order->id,
        'order_number' => (string) $order->id,
        'email' => $order->email,
    ]);
});

test('unmatched withdrawals are preserved for review', function () {
    $order = withdrawalTestOrder();

    $data = validWithdrawalTestData($order);

    $data['order_number'] = '999999';

    $this->post(
        route('withdrawal.store'),
        $data
    )
        ->assertRedirect(
            route('withdrawal.confirmation')
        );

    $notice = Withdrawal::firstOrFail();

    expect($notice->order_id)
        ->toBeNull();

    expect($notice->status)
        ->toBe('submitted');

    expect($notice->quantity)
        ->toBeNull();

    Mail::assertSent(
        WithdrawalConfirmation::class,
        1
    );
});

test('incorrect email cannot automatically link another customers order', function () {
    $order = withdrawalTestOrder();

    $data = validWithdrawalTestData($order);

    $data['email'] = 'other@example.com';

    $this->post(
        route('withdrawal.store'),
        $data
    )
        ->assertRedirect(
            route('withdrawal.confirmation')
        );

    $notice = Withdrawal::firstOrFail();

    expect($notice->order_id)
        ->toBeNull();

    expect($notice->verified_at)
        ->toBeNull();
});

test('duplicate submissions do not create another withdrawal', function () {
    $order = withdrawalTestOrder();

    $data = validWithdrawalTestData($order);

    $this->post(route('withdrawal.store'), $data)
        ->assertRedirect(
            route('withdrawal.confirmation')
        );

    $this->post(route('withdrawal.store'), $data)
        ->assertRedirect(
            route('withdrawal.confirmation')
        )
        ->assertSessionHas(
            'withdrawal_duplicate',
            true
        );

    $this->assertDatabaseCount('withdrawals', 1);

    Mail::assertSent(
        WithdrawalConfirmation::class,
        1
    );
});

test('customers can submit a new withdrawal after invalidation', function () {
    $order = withdrawalTestOrder();

    $invalid = withdrawalTestNotice(
        $order,
        'invalid'
    );

    $this->post(
        route('withdrawal.store'),
        validWithdrawalTestData($order)
    )
        ->assertRedirect(
            route('withdrawal.confirmation')
        )
        ->assertSessionHas(
            'withdrawal_duplicate',
            false
        );

    $this->assertDatabaseCount('withdrawals', 2);

    expect($invalid->fresh()->status)
        ->toBe('invalid');

    $this->assertDatabaseHas('withdrawals', [
        'order_id' => $order->id,
        'status' => 'submitted',
    ]);

    Mail::assertSent(
        WithdrawalConfirmation::class,
        1
    );
});

test('closed withdrawals prevent duplicate submissions', function () {
    $order = withdrawalTestOrder();

    withdrawalTestNotice(
        $order,
        'closed',
        true
    );

    $this->post(
        route('withdrawal.store'),
        validWithdrawalTestData($order)
    )
        ->assertRedirect(
            route('withdrawal.confirmation')
        )
        ->assertSessionHas(
            'withdrawal_duplicate',
            true
        );

    $this->assertDatabaseCount('withdrawals', 1);

    Mail::assertNothingSent();
});

test('customers can prefill their own withdrawal form', function () {
    $order = withdrawalTestOrder();

    $this->withSession([
        'order_access_email' => $order->email,

        'order_access_expires_at' =>
            now()->addHour()->timestamp,
    ])
        ->get(route('withdrawal.index', [
            'order' => $order->id,
        ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('withdrawal/index')
            ->where('order.id', $order->id)
            ->where('order.email', $order->email)
        );
});

test('customers cannot prefill another customers order', function () {
    $order = withdrawalTestOrder();

    $this->withSession([
        'order_access_email' =>
            'other@example.com',

        'order_access_expires_at' =>
            now()->addHour()->timestamp,
    ])
        ->get(route('withdrawal.index', [
            'order' => $order->id,
        ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('order', null)
        );
});

test('expired sessions cannot prefill withdrawal forms', function () {
    $order = withdrawalTestOrder();

    $this->withSession([
        'order_access_email' => $order->email,

        'order_access_expires_at' =>
            now()->subMinute()->timestamp,
    ])
        ->get(route('withdrawal.index', [
            'order' => $order->id,
        ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('order', null)
        );
});

test('withdrawal confirmation requires a submitted notice', function () {
    $this->get(route('withdrawal.confirmation'))
        ->assertRedirect(
            route('withdrawal.index')
        );
});

/*
|--------------------------------------------------------------------------
| Administrator verification tests
|--------------------------------------------------------------------------
*/

test('administrators can view withdrawals', function () {
    $admin = withdrawalTestAdmin();

    $order = withdrawalTestOrder();

    withdrawalTestNotice($order);

    $this->actingAs($admin)
        ->get(route('admin.withdrawals.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/withdrawals/index')
            ->has('withdrawals.data', 1)
        );
});

test('guests cannot access administrator withdrawals', function () {
    $this->get(route('admin.withdrawals.index'))
        ->assertRedirect(route('login'));
});

test('administrators can verify a linked withdrawal', function () {
    $admin = withdrawalTestAdmin();

    $order = withdrawalTestOrder();

    $notice = withdrawalTestNotice($order);

    $this->actingAs($admin)
        ->patch(
            route('admin.withdrawals.verify', $notice),
            ['confirmed' => true]
        )
        ->assertRedirect(
            route('admin.withdrawals.show', $notice)
        )
        ->assertSessionHasNoErrors();

    $notice->refresh();

    expect($notice->verified_at)
        ->not->toBeNull();

    expect((int) $notice->verified_by)
        ->toBe($admin->id);
});

test('unlinked withdrawals cannot be verified', function () {
    $admin = withdrawalTestAdmin();

    $notice = withdrawalTestNotice();

    $this->actingAs($admin)
        ->patch(
            route('admin.withdrawals.verify', $notice),
            ['confirmed' => true]
        )
        ->assertSessionHasErrors('confirmed');

    expect($notice->fresh()->verified_at)
        ->toBeNull();
});

test('administrators can associate an unmatched withdrawal with an order', function () {
    $admin = withdrawalTestAdmin();

    $order = withdrawalTestOrder();

    $notice = withdrawalTestNotice();

    $this->actingAs($admin)
        ->patch(
            route('admin.withdrawals.link-order', $notice),
            ['order_id' => $order->id]
        )
        ->assertSessionHasNoErrors();

    $notice->refresh();

    expect($notice->order_id)
        ->toBe($order->id);

    expect($notice->quantity)
        ->toBe($order->quantity);
});

test('linked withdrawals cannot be reassigned to another order', function () {
    $admin = withdrawalTestAdmin();

    $order = withdrawalTestOrder();

    $otherOrder = withdrawalTestOrder();

    $notice = withdrawalTestNotice($order);

    $this->actingAs($admin)
        ->patch(
            route('admin.withdrawals.link-order', $notice),
            ['order_id' => $otherOrder->id]
        )
        ->assertSessionHasErrors('order_id');

    expect($notice->fresh()->order_id)
        ->toBe($order->id);
});

test('only one withdrawal can be verified per order', function () {
    $admin = withdrawalTestAdmin();

    $order = withdrawalTestOrder();

    withdrawalTestNotice(
        $order,
        verified: true
    );

    $duplicate = withdrawalTestNotice($order);

    $this->actingAs($admin)
        ->patch(
            route('admin.withdrawals.verify', $duplicate),
            ['confirmed' => true]
        )
        ->assertSessionHasErrors('confirmed');

    expect($duplicate->fresh()->verified_at)
        ->toBeNull();
});

/*
|--------------------------------------------------------------------------
| Return management tests
|--------------------------------------------------------------------------
*/

test('unverified withdrawals cannot change status', function () {
    $admin = withdrawalTestAdmin();

    $order = withdrawalTestOrder();

    $notice = withdrawalTestNotice($order);

    $this->actingAs($admin)
        ->patch(
            route('admin.withdrawals.update-status', $notice),
            ['status' => 'refund_pending']
        )
        ->assertSessionHasErrors('status');

    expect($notice->fresh()->status)
        ->toBe('submitted');
});

test('verified unshipped paid orders can become refund pending', function () {
    $admin = withdrawalTestAdmin();

    $order = withdrawalTestOrder();

    $notice = withdrawalTestNotice(
        $order,
        verified: true
    );

    $this->actingAs($admin)
        ->patch(
            route('admin.withdrawals.update-status', $notice),
            ['status' => 'refund_pending']
        )
        ->assertSessionHasNoErrors();

    expect($notice->fresh()->status)
        ->toBe('refund_pending');
});

test('unpaid orders cannot become refund pending', function () {
    $admin = withdrawalTestAdmin();

    $order = withdrawalTestOrder(
        status: 'pending'
    );

    $notice = withdrawalTestNotice(
        $order,
        verified: true
    );

    $this->actingAs($admin)
        ->patch(
            route('admin.withdrawals.update-status', $notice),
            ['status' => 'refund_pending']
        )
        ->assertSessionHasErrors('status');

    expect($notice->fresh()->status)
        ->toBe('submitted');
});

test('shipped orders require a return or return evidence before refunding', function () {
    $admin = withdrawalTestAdmin();

    $order = withdrawalTestOrder(
        fulfillment: 'shipped'
    );

    $notice = withdrawalTestNotice(
        $order,
        verified: true
    );

    $this->actingAs($admin)
        ->patch(
            route('admin.withdrawals.update-status', $notice),
            ['status' => 'refund_pending']
        )
        ->assertSessionHasErrors('status');

    expect($notice->fresh()->status)
        ->toBe('submitted');
});

test('administrators can register a received return', function () {
    $admin = withdrawalTestAdmin();

    $order = withdrawalTestOrder(
        fulfillment: 'shipped'
    );

    $notice = withdrawalTestNotice(
        $order,
        'awaiting_return',
        true
    );

    $this->actingAs($admin)
        ->patch(
            route('admin.withdrawals.update-status', $notice),
            ['status' => 'return_received']
        )
        ->assertSessionHasNoErrors();

    $notice->refresh();

    expect($notice->status)
        ->toBe('return_received');

    expect($notice->return_received_at)
        ->not->toBeNull();
});

test('received returns can become refund pending', function () {
    $admin = withdrawalTestAdmin();

    $order = withdrawalTestOrder(
        fulfillment: 'shipped'
    );

    $notice = withdrawalTestNotice(
        $order,
        'return_received',
        true
    );

    $notice->update([
        'return_received_at' => now(),
    ]);

    $this->actingAs($admin)
        ->patch(
            route('admin.withdrawals.update-status', $notice),
            ['status' => 'refund_pending']
        )
        ->assertSessionHasNoErrors();

    expect($notice->fresh()->status)
        ->toBe('refund_pending');
});

test('administrators can register return evidence', function () {
    $admin = withdrawalTestAdmin();

    $order = withdrawalTestOrder(
        fulfillment: 'shipped'
    );

    $notice = withdrawalTestNotice(
        $order,
        'awaiting_return',
        true
    );

    $this->actingAs($admin)
        ->patch(
            route('admin.withdrawals.register-evidence', $notice),
            [
                'evidence_notes' =>
                    'Customer supplied a carrier receipt.',
            ]
        )
        ->assertSessionHasNoErrors();

    $notice->refresh();

    expect($notice->return_evidence_received_at)
        ->not->toBeNull();

    expect($notice->admin_notes)
        ->toContain(
            'Customer supplied a carrier receipt.'
        );
});

test('return evidence allows a shipped order to become refund pending', function () {
    $admin = withdrawalTestAdmin();

    $order = withdrawalTestOrder(
        fulfillment: 'shipped'
    );

    $notice = withdrawalTestNotice(
        $order,
        'awaiting_return',
        true
    );

    $notice->update([
        'return_evidence_received_at' => now(),
    ]);

    $this->actingAs($admin)
        ->patch(
            route('admin.withdrawals.update-status', $notice),
            ['status' => 'refund_pending']
        )
        ->assertSessionHasNoErrors();

    expect($notice->fresh()->status)
        ->toBe('refund_pending');
});

test('unverified withdrawals cannot register return evidence', function () {
    $admin = withdrawalTestAdmin();

    $order = withdrawalTestOrder();

    $notice = withdrawalTestNotice($order);

    $this->actingAs($admin)
        ->patch(
            route('admin.withdrawals.register-evidence', $notice),
            [
                'evidence_notes' =>
                    'Test return evidence.',
            ]
        )
        ->assertSessionHasErrors('evidence_notes');

    expect(
        $notice->fresh()->return_evidence_received_at
    )->toBeNull();
});

test('withdrawal status cannot move backwards', function () {
    $admin = withdrawalTestAdmin();

    $order = withdrawalTestOrder();

    $notice = withdrawalTestNotice(
        $order,
        'refund_pending',
        true
    );

    $this->actingAs($admin)
        ->patch(
            route('admin.withdrawals.update-status', $notice),
            ['status' => 'awaiting_return']
        )
        ->assertSessionHasErrors('status');

    expect($notice->fresh()->status)
        ->toBe('refund_pending');
});

test('administrators cannot manually close withdrawals', function () {
    $admin = withdrawalTestAdmin();

    $order = withdrawalTestOrder();

    $notice = withdrawalTestNotice(
        $order,
        'refund_pending',
        true
    );

    $this->actingAs($admin)
        ->patch(
            route('admin.withdrawals.update-status', $notice),
            ['status' => 'closed']
        )
        ->assertSessionHasErrors('status');

    expect($notice->fresh()->status)
        ->toBe('refund_pending');
});

/*
|--------------------------------------------------------------------------
| Invalid and duplicate withdrawal resolution
|--------------------------------------------------------------------------
*/

test('administrators can resolve an invalid withdrawal', function () {
    $admin = withdrawalTestAdmin();

    $order = withdrawalTestOrder();

    $notice = withdrawalTestNotice($order);

    $this->actingAs($admin)
        ->patch(
            route('admin.withdrawals.resolve', $notice),
            [
                'resolution' => 'invalid',

                'resolution_reason' =>
                    'Customer submitted an incorrect notice.',

                'confirmed' => true,
            ]
        )
        ->assertSessionHasNoErrors();

    $notice->refresh();

    expect($notice->status)
        ->toBe('invalid');

    expect($notice->resolved_at)
        ->not->toBeNull();

    expect((int) $notice->resolved_by)
        ->toBe($admin->id);

    expect($notice->resolution_reason)
        ->toBe(
            'Customer submitted an incorrect notice.'
        );

    $this->assertDatabaseCount('withdrawals', 1);
});

test('administrators can resolve a duplicate withdrawal', function () {
    $admin = withdrawalTestAdmin();

    $order = withdrawalTestOrder();

    $original = withdrawalTestNotice(
        $order,
        verified: true
    );

    $duplicate = withdrawalTestNotice($order);

    $this->actingAs($admin)
        ->patch(
            route('admin.withdrawals.resolve', $duplicate),
            [
                'resolution' => 'duplicate',

                'resolution_reason' =>
                    'An original verified withdrawal already exists.',

                'duplicate_of_id' => $original->id,

                'confirmed' => true,
            ]
        )
        ->assertSessionHasNoErrors();

    $duplicate->refresh();

    expect($duplicate->status)
        ->toBe('duplicate');

    expect($duplicate->duplicate_of_id)
        ->toBe($original->id);

    expect($duplicate->resolved_at)
        ->not->toBeNull();

    expect($original->fresh()->status)
        ->toBe('submitted');

    $this->assertDatabaseCount('withdrawals', 2);
});

test('duplicates cannot reference withdrawals from another order', function () {
    $admin = withdrawalTestAdmin();

    $order = withdrawalTestOrder();

    $otherOrder = withdrawalTestOrder();

    $original = withdrawalTestNotice(
        $otherOrder,
        verified: true
    );

    $notice = withdrawalTestNotice($order);

    $this->actingAs($admin)
        ->patch(
            route('admin.withdrawals.resolve', $notice),
            [
                'resolution' => 'duplicate',

                'resolution_reason' =>
                    'Attempt to link an unrelated withdrawal.',

                'duplicate_of_id' => $original->id,

                'confirmed' => true,
            ]
        )
        ->assertSessionHasErrors('duplicate_of_id');

    expect($notice->fresh()->status)
        ->toBe('submitted');
});

test('verified withdrawals cannot be marked invalid', function () {
    $admin = withdrawalTestAdmin();

    $order = withdrawalTestOrder();

    $notice = withdrawalTestNotice(
        $order,
        verified: true
    );

    $this->actingAs($admin)
        ->patch(
            route('admin.withdrawals.resolve', $notice),
            [
                'resolution' => 'invalid',

                'resolution_reason' =>
                    'Attempt to invalidate a verified notice.',

                'confirmed' => true,
            ]
        )
        ->assertSessionHasErrors('resolution');

    expect($notice->fresh()->status)
        ->toBe('submitted');
});

test('resolved withdrawals cannot be verified', function (
    string $status
) {
    $admin = withdrawalTestAdmin();

    $order = withdrawalTestOrder();

    $notice = withdrawalTestNotice(
        $order,
        $status
    );

    $this->actingAs($admin)
        ->patch(
            route('admin.withdrawals.verify', $notice),
            ['confirmed' => true]
        )
        ->assertSessionHasErrors('confirmed');

    expect($notice->fresh()->verified_at)
        ->toBeNull();

})->with([
    'invalid',
    'duplicate',
]);

test('resolved withdrawals cannot change status', function (
    string $status
) {
    $admin = withdrawalTestAdmin();

    $order = withdrawalTestOrder();

    $notice = withdrawalTestNotice(
        $order,
        $status
    );

    $this->actingAs($admin)
        ->patch(
            route('admin.withdrawals.update-status', $notice),
            ['status' => 'refund_pending']
        )
        ->assertSessionHasErrors('status');

    expect($notice->fresh()->status)
        ->toBe($status);

})->with([
    'invalid',
    'duplicate',
]);

/*
|--------------------------------------------------------------------------
| Customer withdrawal information
|--------------------------------------------------------------------------
*/

test('invalid withdrawals are hidden from customer order details', function () {
    $order = withdrawalTestOrder();

    withdrawalTestNotice(
        $order,
        'invalid'
    );

    $this->withSession([
        'order_access_email' => $order->email,

        'order_access_expires_at' =>
            now()->addHour()->timestamp,
    ])
        ->get(route('orders.show', $order))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('order.withdrawal', null)
            ->where('order.can_withdraw', true)
        );
});

test('customers see their legitimate withdrawal without internal notes', function () {
    $order = withdrawalTestOrder();

    $notice = withdrawalTestNotice(
        $order,
        'refund_pending',
        true
    );

    $notice->update([
        'admin_notes' =>
            'Private administrator information.',
    ]);

    $this->withSession([
        'order_access_email' => $order->email,

        'order_access_expires_at' =>
            now()->addHour()->timestamp,
    ])
        ->get(route('orders.show', $order))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where(
                'order.withdrawal.reference',
                $notice->reference
            )
            ->where(
                'order.withdrawal.status',
                'refund_pending'
            )
            ->where(
                'order.refund_status',
                'awaiting_refund'
            )
            ->where('order.can_withdraw', false)
            ->missing('order.withdrawal.admin_notes')
            ->missing('order.withdrawal.verified_by')
        );
});
