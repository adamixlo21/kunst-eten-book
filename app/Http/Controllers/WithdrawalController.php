<?php

namespace App\Http\Controllers;

use App\Mail\WithdrawalConfirmation;
use App\Models\Order;
use App\Models\Withdrawal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Throwable;

class WithdrawalController extends Controller
{
    public function index(Request $request)
    {
        $order = null;

        $email = $request->session()->get(
            'order_access_email'
        );

        $expiresAt = (int) $request->session()->get(
            'order_access_expires_at',
            0
        );

        $orderId = $request->query('order');

        if (
            is_string($email)
            && $email !== ''
            && $expiresAt > now()->timestamp
            && is_string($orderId)
            && ctype_digit($orderId)
        ) {
            $order = Order::query()
                ->whereKey($orderId)
                ->whereRaw('LOWER(email) = ?', [
                    Str::lower(trim($email)),
                ])
                ->first([
                    'id',
                    'name',
                    'email',
                ]);
        }

        return Inertia::render('withdrawal/index', [
            'order' => $order,
        ])
            ->toResponse($request)
            ->header('Cache-Control', 'no-store, private')
            ->header('Referrer-Policy', 'no-referrer');
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'order_number' => [
                'required',
                'string',
                'max:100',
            ],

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

            'reason' => [
                'nullable',
                'string',
                'max:2000',
            ],

            'confirmed' => [
                'required',
                'accepted',
            ],
        ]);

        $email = Str::lower(
            trim($validated['email'])
        );

        $orderNumber = trim(
            ltrim(
                trim($validated['order_number']),
                '#'
            )
        );

        // Normalize numeric order references.
        if (ctype_digit($orderNumber)) {
            $orderNumber =
                ltrim($orderNumber, '0') ?: '0';
        }

        $result = DB::transaction(function () use (
            $validated,
            $email,
            $orderNumber
        ) {
            $order = null;

            // Lock the order to prevent simultaneous
            // withdrawal submissions for the same purchase.
            if (ctype_digit($orderNumber)) {
                $order = Order::query()
                    ->whereKey($orderNumber)
                    ->whereRaw('LOWER(email) = ?', [$email])
                    ->lockForUpdate()
                    ->first();
            }

            // Check whether a legitimate or unresolved
            // withdrawal already exists.
            if ($order) {
                $existingWithdrawal = Withdrawal::query()
                    ->where('order_id', $order->id)
                    ->whereRaw('LOWER(email) = ?', [$email])

                    // Ignore resolved duplicate and invalid notices.
                    ->whereNotIn(
                        'status',
                        Withdrawal::RESOLVED_STATUSES
                    )

                    // Prefer the original verified withdrawal.
                    ->orderByRaw(
                        'CASE WHEN verified_at IS NOT NULL THEN 0 ELSE 1 END'
                    )

                    ->oldest('submitted_at')
                    ->oldest('id')
                    ->first();

                if ($existingWithdrawal) {
                    return [
                        'withdrawal' => $existingWithdrawal,
                        'created' => false,
                    ];
                }
            }

            // Create a new notice.
            //
            // Unmatched notices are preserved
            // for manual administrator review.
            $withdrawal = Withdrawal::create([
                'order_id' => $order?->id,

                'reference' => 'WD-' . Str::upper(
                        Str::random(12)
                    ),

                'order_number' => $orderNumber,

                'name' => $validated['name'],

                'email' => $email,

                'quantity' => $order?->quantity,

                'reason' =>
                    $validated['reason'] ?? null,

                'status' => 'submitted',

                'submitted_at' => now(),
            ]);

            return [
                'withdrawal' => $withdrawal,
                'created' => true,
            ];
        });

        $withdrawal = $result['withdrawal'];

        // Do not generate another reference or send
        // another email for an existing withdrawal.
        if (!$result['created']) {
            return redirect()
                ->route('withdrawal.confirmation')
                ->with('withdrawal_reference', null)
                ->with('withdrawal_duplicate', true);
        }

        // Send confirmation only for newly created notices.
        try {
            Mail::to($withdrawal->email)->send(
                new WithdrawalConfirmation($withdrawal)
            );

            $withdrawal->update([
                'confirmation_email_sent_at' => now(),
            ]);

        } catch (Throwable $exception) {
            // The withdrawal remains recorded even
            // when email delivery fails.
            report($exception);
        }

        return redirect()
            ->route('withdrawal.confirmation')
            ->with(
                'withdrawal_reference',
                $withdrawal->reference
            )
            ->with('withdrawal_duplicate', false);
    }

    public function confirmation(Request $request)
    {
        $reference = $request->session()->get(
            'withdrawal_reference'
        );

        $duplicate = (bool) $request->session()->get(
            'withdrawal_duplicate',
            false
        );

        if (!$reference && !$duplicate) {
            return redirect()
                ->route('withdrawal.index');
        }

        return Inertia::render('withdrawal/confirmation', [
            'reference' => $reference,
            'duplicate' => $duplicate,
        ])
            ->toResponse($request)
            ->header('Cache-Control', 'no-store, private')
            ->header('Referrer-Policy', 'no-referrer');
    }

    public function form()
    {
        return Inertia::render('withdrawal/form');
    }
}
