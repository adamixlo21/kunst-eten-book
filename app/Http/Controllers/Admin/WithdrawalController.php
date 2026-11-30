<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Withdrawal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class WithdrawalController extends Controller
{
    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'search' => [
                'nullable',
                'string',
                'max:255',
            ],

            'status' => [
                'nullable',
                Rule::in([
                    'submitted',
                    'awaiting_return',
                    'return_received',
                    'refund_pending',
                    'closed',
                    'duplicate',
                    'invalid',
                ]),
            ],
        ]);

        $search = $filters['search'] ?? '';
        $status = $filters['status'] ?? '';

        $withdrawals = Withdrawal::query()
            ->with('order:id,name,email,status,total_price')
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    $query
                        ->where('reference', 'like', "%{$search}%")
                        ->orWhere('order_number', 'like', "%{$search}%")
                        ->orWhere('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%");
                });
            })
            ->when($status !== '', function ($query) use ($status) {
                $query->where('status', $status);
            })
            ->latest('submitted_at')
            ->paginate(15)
            ->withQueryString();

        $stats = Withdrawal::query()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return Inertia::render('admin/withdrawals/index', [
            'withdrawals' => $withdrawals,

            'filters' => [
                'search' => $search,
                'status' => $status,
            ],

            'stats' => $stats,
        ]);
    }

    /**
     * Display withdrawal details.
     */
    public function show(Withdrawal $withdrawal): Response
    {
        $withdrawal->load([
            'order',
            'refunds',
            'duplicateOf:id,reference,status',
            'resolvedBy:id,name',
        ]);

        $duplicateCandidates = [];

        if ($withdrawal->order_id) {
            $duplicateCandidates = Withdrawal::query()
                ->where('order_id', $withdrawal->order_id)
                ->where('id', '!=', $withdrawal->id)
                ->whereNotNull('verified_at')
                ->whereRaw('LOWER(email) = ?', [
                    strtolower(trim($withdrawal->email)),
                ])
                ->whereNotIn(
                    'status',
                    Withdrawal::RESOLVED_STATUSES
                )
                ->get([
                    'id',
                    'reference',
                    'status',
                ]);
        }

        return Inertia::render('admin/withdrawals/show', [
            'withdrawal' => [
                ...$withdrawal->toArray(),

                'resolved_by' => $withdrawal->resolvedBy ? [
                    'id' => $withdrawal->resolvedBy->id,
                    'name' => $withdrawal->resolvedBy->name,
                ] : null,
            ],

            'duplicate_candidates' => $duplicateCandidates,

            'can_resolve' =>
                $withdrawal->status === 'submitted'
                && !$withdrawal->verified_at
                && $withdrawal->refunds->isEmpty(),
        ]);
    }

    /**
     * Associate an order with a withdrawal.
     */
    public function linkOrder(
        Request $request,
        Withdrawal $withdrawal
    ) {
        $validated = $this->validateWithdrawalRequest(
            $request,
            $withdrawal,
            [
                'order_id' => [
                    'required',
                    'integer',
                    'exists:orders,id',
                ],
            ]
        );

        DB::transaction(function () use (
            $withdrawal,
            $validated
        ) {
            $order = Order::query()
                ->whereKey($validated['order_id'])
                ->lockForUpdate()
                ->firstOrFail();

            $notice = Withdrawal::query()
                ->whereKey($withdrawal->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                $notice->order_id
                && (int) $notice->order_id !== (int) $order->id
            ) {
                $this->validationError($withdrawal, [
                    'order_id' =>
                        'This notice is already associated '
                        .'with another order.',
                ]);
            }

            if (
                $notice->verified_at
                || $notice->status !== 'submitted'
                || $notice->isResolved()
                || $notice->refunds()->exists()
            ) {
                $this->validationError($withdrawal, [
                    'order_id' =>
                        'This withdrawal cannot be reassigned.',
                ]);
            }

            $notice->update([
                'order_id' => $order->id,
                'quantity' => $order->quantity,
            ]);
        });

        return $this->redirectToWithdrawal(
            $withdrawal,
            'Order associated successfully.'
        );
    }

    /**
     * Verify the withdrawal.
     */
    public function verify(
        Request $request,
        Withdrawal $withdrawal
    ) {
        $this->validateWithdrawalRequest(
            $request,
            $withdrawal,
            [
                'confirmed' => [
                    'required',
                    'accepted',
                ],
            ]
        );

        $orderId = $withdrawal->order_id;

        if (!$orderId) {
            $this->validationError($withdrawal, [
                'confirmed' =>
                    'Link an order before verification.',
            ]);
        }

        DB::transaction(function () use (
            $request,
            $withdrawal,
            $orderId
        ) {
            $order = Order::query()
                ->whereKey($orderId)
                ->lockForUpdate()
                ->firstOrFail();

            $notice = Withdrawal::query()
                ->whereKey($withdrawal->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($notice->isResolved()) {
                $this->validationError($withdrawal, [
                    'confirmed' =>
                        'This withdrawal has already been resolved.',
                ]);
            }

            if ((int) $notice->order_id !== (int) $order->id) {
                $this->validationError($withdrawal, [
                    'confirmed' =>
                        'Review the associated order again.',
                ]);
            }

            if ($notice->verified_at) {
                return;
            }

            if ($notice->status !== 'submitted') {
                $this->validationError($withdrawal, [
                    'confirmed' =>
                        'This withdrawal cannot be verified.',
                ]);
            }

            $duplicate = Withdrawal::query()
                ->where('order_id', $order->id)
                ->where('id', '!=', $notice->id)
                ->whereNotNull('verified_at')
                ->whereNotIn(
                    'status',
                    Withdrawal::RESOLVED_STATUSES
                )
                ->exists();

            if ($duplicate) {
                $this->validationError($withdrawal, [
                    'confirmed' =>
                        'Another verified withdrawal exists '
                        .'for this order. Review the original notice.',
                ]);
            }

            $notice->update([
                'verified_at' => now(),
                'verified_by' => $request->user()->id,
            ]);
        });

        return $this->redirectToWithdrawal(
            $withdrawal,
            'Withdrawal verified.'
        );
    }

    /**
     * Update withdrawal status.
     */
    public function updateStatus(
        Request $request,
        Withdrawal $withdrawal
    ) {
        $validated = $this->validateWithdrawalRequest(
            $request,
            $withdrawal,
            [
                'status' => [
                    'required',
                    Rule::in([
                        'awaiting_return',
                        'return_received',
                        'refund_pending',
                    ]),
                ],
            ]
        );

        $orderId = $withdrawal->order_id;

        if (!$orderId) {
            $this->validationError($withdrawal, [
                'status' =>
                    'An associated order is required.',
            ]);
        }

        DB::transaction(function () use (
            $withdrawal,
            $validated,
            $orderId
        ) {
            $order = Order::query()
                ->whereKey($orderId)
                ->lockForUpdate()
                ->firstOrFail();

            $notice = Withdrawal::query()
                ->whereKey($withdrawal->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($notice->isResolved()) {
                $this->validationError($withdrawal, [
                    'status' =>
                        'Resolved withdrawals cannot be updated.',
                ]);
            }

            if (
                !$notice->verified_at
                || (int) $notice->order_id !== (int) $order->id
            ) {
                $this->validationError($withdrawal, [
                    'status' =>
                        'Verify the associated order first.',
                ]);
            }

            $newStatus = $validated['status'];

            if ($notice->status === $newStatus) {
                return;
            }

            $transitions = [
                'submitted' => [
                    'awaiting_return',
                    'return_received',
                    'refund_pending',
                ],

                'awaiting_return' => [
                    'return_received',
                    'refund_pending',
                ],

                'return_received' => [
                    'refund_pending',
                ],

                'refund_pending' => [],

                'closed' => [],

                'duplicate' => [],

                'invalid' => [],
            ];

            if (!in_array(
                $newStatus,
                $transitions[$notice->status] ?? [],
                true
            )) {
                $this->validationError($withdrawal, [
                    'status' =>
                        'This status change is not allowed.',
                ]);
            }

            if ($newStatus === 'return_received') {
                $notice->return_received_at ??= now();
            }

            if ($newStatus === 'refund_pending') {
                if ($order->status !== 'paid') {
                    $this->validationError($withdrawal, [
                        'status' =>
                            'The order must have a confirmed payment.',
                    ]);
                }

                $requiresReturn =
                    $order->shipped_at !== null
                    || in_array(
                        $order->fulfillment_status,
                        ['shipped', 'completed'],
                        true
                    );

                if (
                    $requiresReturn
                    && !$notice->return_received_at
                    && !$notice->return_evidence_received_at
                ) {
                    $this->validationError($withdrawal, [
                        'status' =>
                            'Register the return or evidence '
                            .'of return first.',
                    ]);
                }
            }

            $notice->status = $newStatus;

            $notice->save();
        });

        return $this->redirectToWithdrawal(
            $withdrawal,
            'Withdrawal status updated.'
        );
    }

    /**
     * Register evidence that the customer returned the order.
     */
    public function registerEvidence(
        Request $request,
        Withdrawal $withdrawal
    ) {
        $validated = $this->validateWithdrawalRequest(
            $request,
            $withdrawal,
            [
                'evidence_notes' => [
                    'required',
                    'string',
                    'max:2000',
                ],
            ]
        );

        DB::transaction(function () use (
            $withdrawal,
            $validated
        ) {
            $notice = Withdrawal::query()
                ->whereKey($withdrawal->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                !$notice->verified_at
                || $notice->status === 'closed'
                || $notice->isResolved()
            ) {
                $this->validationError($withdrawal, [
                    'evidence_notes' =>
                        'This withdrawal cannot be updated.',
                ]);
            }

            $notice->return_evidence_received_at ??= now();

            $notes = trim(
                ($notice->admin_notes ?? '')
                . "\n\nReturn evidence: "
                . $validated['evidence_notes']
            );

            if (mb_strlen($notes) > 10000) {
                $this->validationError($withdrawal, [
                    'evidence_notes' =>
                        'Internal notes limit exceeded.',
                ]);
            }

            $notice->admin_notes = $notes;

            $notice->save();
        });

        return $this->redirectToWithdrawal(
            $withdrawal,
            'Return evidence recorded.'
        );
    }

    /**
     * Save administrator notes.
     */
    public function updateNotes(
        Request $request,
        Withdrawal $withdrawal
    ) {
        $validated = $this->validateWithdrawalRequest(
            $request,
            $withdrawal,
            [
                'admin_notes' => [
                    'nullable',
                    'string',
                    'max:10000',
                ],
            ]
        );

        DB::transaction(function () use (
            $withdrawal,
            $validated
        ) {
            $notice = Withdrawal::query()
                ->whereKey($withdrawal->id)
                ->lockForUpdate()
                ->firstOrFail();

            $notice->update([
                'admin_notes' =>
                    $validated['admin_notes'] ?? null,
            ]);
        });

        return $this->redirectToWithdrawal(
            $withdrawal,
            'Internal notes saved.'
        );
    }

    /**
     * Resolve an unverified duplicate or invalid notice.
     *
     * Preserve the original customer notice.
     */
    public function resolve(
        Request $request,
        Withdrawal $withdrawal
    ) {
        $validated = $this->validateWithdrawalRequest(
            $request,
            $withdrawal,
            [
                'resolution' => [
                    'required',
                    Rule::in([
                        'duplicate',
                        'invalid',
                    ]),
                ],

                'resolution_reason' => [
                    'required',
                    'string',
                    'min:10',
                    'max:2000',
                ],

                'duplicate_of_id' => [
                    'nullable',
                    'required_if:resolution,duplicate',
                    'integer',
                    'exists:withdrawals,id',
                ],

                'confirmed' => [
                    'required',
                    'accepted',
                ],
            ]
        );

        $orderId = $withdrawal->order_id;

        DB::transaction(function () use (
            $request,
            $withdrawal,
            $validated,
            $orderId
        ) {
            // Lock the order before the withdrawal.
            // This follows the same locking order used
            // by fulfillment and refund management.
            if ($orderId) {
                Order::query()
                    ->whereKey($orderId)
                    ->lockForUpdate()
                    ->firstOrFail();
            }

            $notice = Withdrawal::query()
                ->whereKey($withdrawal->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                (string) $notice->order_id
                !== (string) $orderId
            ) {
                $this->validationError($withdrawal, [
                    'resolution' =>
                        'The associated order has changed. '
                        .'Reload the page and review the notice.',
                ]);
            }

            // Verified withdrawals and withdrawals with
            // refund history must not be resolved here.
            if (
                $notice->status !== 'submitted'
                || $notice->verified_at
                || $notice->refunds()->exists()
                || $notice->isResolved()
            ) {
                $this->validationError($withdrawal, [
                    'resolution' =>
                        'This withdrawal cannot be resolved '
                        .'as duplicate or invalid.',
                ]);
            }

            $original = null;

            if ($validated['resolution'] === 'duplicate') {
                if (!$notice->order_id) {
                    $this->validationError($withdrawal, [
                        'duplicate_of_id' =>
                            'Associate an order before resolving '
                            .'a duplicate notice.',
                    ]);
                }

                $original = Withdrawal::query()
                    ->whereKey($validated['duplicate_of_id'])
                    ->where('order_id', $notice->order_id)
                    ->where('id', '!=', $notice->id)
                    ->whereRaw('LOWER(email) = ?', [
                        strtolower(trim($notice->email)),
                    ])
                    ->whereNotNull('verified_at')
                    ->whereNotIn(
                        'status',
                        Withdrawal::RESOLVED_STATUSES
                    )
                    ->lockForUpdate()
                    ->first();

                if (!$original) {
                    $this->validationError($withdrawal, [
                        'duplicate_of_id' =>
                            'Select an existing verified withdrawal '
                            .'for the same order and customer.',
                    ]);
                }
            }

            $reason = trim(
                $validated['resolution_reason']
            );

            if (mb_strlen($reason) < 10) {
                $this->validationError($withdrawal, [
                    'resolution_reason' =>
                        'Please provide a meaningful reason.',
                ]);
            }

            $notice->update([
                'status' => $validated['resolution'],

                'duplicate_of_id' => $original?->id,

                'resolution_reason' => $reason,

                'resolved_at' => now(),

                'resolved_by' => $request->user()->id,
            ]);
        });

        return $this->redirectToWithdrawal(
            $withdrawal,
            $validated['resolution'] === 'duplicate'
                ? 'Withdrawal marked as duplicate.'
                : 'Withdrawal marked as invalid.'
        );
    }

    /**
     * Always redirect to the admin withdrawal details page.
     */
    private function redirectToWithdrawal(
        Withdrawal $withdrawal,
        string $message
    ) {
        return redirect()
            ->route('admin.withdrawals.show', [
                'withdrawal' => $withdrawal->id,
            ])
            ->with('success', $message);
    }

    /**
     * Validate requests with an explicit redirect destination.
     */
    private function validateWithdrawalRequest(
        Request $request,
        Withdrawal $withdrawal,
        array $rules
    ): array {
        try {
            return Validator::make(
                $request->all(),
                $rules
            )->validate();

        } catch (ValidationException $exception) {
            throw $exception->redirectTo(
                route('admin.withdrawals.show', [
                    'withdrawal' => $withdrawal->id,
                ])
            );
        }
    }

    /**
     * Return business validation errors to the correct page.
     */
    private function validationError(
        Withdrawal $withdrawal,
        array $messages
    ): never {
        throw ValidationException::withMessages($messages)
            ->redirectTo(
                route('admin.withdrawals.show', [
                    'withdrawal' => $withdrawal->id,
                ])
            );
    }
}
