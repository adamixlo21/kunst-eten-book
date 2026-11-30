import { Head, Link, useForm } from '@inertiajs/react';
import { ArrowLeft, ShieldCheck } from 'lucide-react';
import { useEffect, type ReactNode } from 'react';

import WithdrawalResolution from '@/components/admin/WithdrawalResolution';

type Status =
    | 'submitted'
    | 'awaiting_return'
    | 'return_received'
    | 'refund_pending'
    | 'closed'
    | 'duplicate'
    | 'invalid';

type DuplicateCandidate = {
    id: number;
    reference: string;
    status: string;
};

type Withdrawal = {
    id: number;
    reference: string;
    order_id: number | null;
    order_number: string;
    name: string;
    email: string;
    quantity: number | null;
    reason: string | null;
    status: Status;
    submitted_at: string;
    verified_at: string | null;
    return_received_at: string | null;
    return_evidence_received_at: string | null;
    admin_notes: string | null;

    // Resolution information
    resolution_reason: string | null;
    resolved_at: string | null;

    duplicate_of: DuplicateCandidate | null;

    resolved_by: {
        id: number;
        name: string;
    } | null;

    // Associated order
    order: {
        id: number;
        name: string;
        email: string;
        total_price: string;
        status: string;
        fulfillment_status: string;
        shipped_at: string | null;
    } | null;

    // Refund history
    refunds: {
        id: number;
        reference: string;
        mollie_refund_id: string | null;
        amount: string;
        currency: string;
        description: string | null;
        status: string;
        refunded_at: string | null;
        created_at: string;
    }[];
};

type Props = {
    withdrawal: Withdrawal;
    duplicate_candidates: DuplicateCandidate[];
    can_resolve: boolean;
};

const inputClass =
    'mt-2 min-h-12 w-full border border-[#70512f]/25 bg-white px-4 py-3 text-sm focus:outline-2 focus:outline-[#70512f] disabled:cursor-not-allowed disabled:opacity-50';

const buttonClass =
    'mt-5 min-h-12 w-full bg-[#25221f] px-5 py-3 text-sm font-semibold text-white transition-colors hover:bg-[#70512f] disabled:cursor-not-allowed disabled:opacity-40';

function formatStatus(status: string) {
    return status
        .replaceAll('_', ' ')
        .replace(/^./, (character) => character.toUpperCase());
}

function formatDate(value: string | null) {
    if (!value) {
        return 'Not recorded';
    }

    return new Date(value).toLocaleString('en-GB', {
        dateStyle: 'medium',
        timeStyle: 'short',
    });
}

function formatPrice(value: number | string) {
    return new Intl.NumberFormat('en-IE', {
        style: 'currency',
        currency: 'EUR',
    }).format(Number(value));
}

function Section({
                     title,
                     children,
                 }: {
    title: string;
    children: ReactNode;
}) {
    return (
        <section className="border border-[#70512f]/20 bg-white p-6">
            <h2 className="border-b border-[#70512f]/15 pb-5 font-serif text-2xl">
                {title}
            </h2>

            <div className="mt-6">
                {children}
            </div>
        </section>
    );
}

function Detail({
                    label,
                    value,
                }: {
    label: string;
    value: ReactNode;
}) {
    return (
        <div className="flex flex-wrap items-start justify-between gap-3 text-sm">
            <span className="text-[#746b61]">
                {label}
            </span>

            <span className="break-all font-medium">
                {value}
            </span>
        </div>
    );
}

function ErrorMessage({
                          message,
                      }: {
    message?: string;
}) {
    return message ? (
        <p
            role="alert"
            className="mt-2 text-sm text-red-700"
        >
            {message}
        </p>
    ) : null;
}

export default function WithdrawalShow({
                                           withdrawal,
                                           duplicate_candidates,
                                           can_resolve,
                                       }: Props) {
    const endpoint =
        `/admin/withdrawals/${withdrawal.id}`;

    const orderForm = useForm({
        order_id: withdrawal.order_id
            ? String(withdrawal.order_id)
            : '',
    });

    const verifyForm = useForm({
        confirmed: false,
    });

    const statusForm = useForm({
        status: withdrawal.status,
    });

    const notesForm = useForm({
        admin_notes: withdrawal.admin_notes ?? '',
    });

    const evidenceForm = useForm({
        evidence_notes: '',
    });

    const refundForm = useForm<{
        confirmed: boolean;
        refund?: string;
    }>({
        confirmed: false,
    });

    const syncRefundForm = useForm({});

    useEffect(() => {
        notesForm.setData(
            'admin_notes',
            withdrawal.admin_notes ?? '',
        );
    }, [withdrawal.admin_notes]);

    useEffect(() => {
        statusForm.setData(
            'status',
            withdrawal.status,
        );
    }, [withdrawal.status]);

    useEffect(() => {
        orderForm.setData(
            'order_id',
            withdrawal.order_id
                ? String(withdrawal.order_id)
                : '',
        );
    }, [withdrawal.order_id]);

    const isVerified = Boolean(
        withdrawal.verified_at,
    );

    const isResolved = [
        'duplicate',
        'invalid',
    ].includes(withdrawal.status);

    const isClosed =
        withdrawal.status === 'closed';

    const canManageReturn =
        isVerified
        && !isResolved
        && !isClosed;

    const requiresReturn = Boolean(
        withdrawal.order?.shipped_at
        || ['shipped', 'completed'].includes(
            withdrawal.order?.fulfillment_status ?? '',
        ),
    );

    const canPrepareRefund =
        withdrawal.order?.status === 'paid'
        && (
            !requiresReturn
            || Boolean(withdrawal.return_received_at)
            || Boolean(withdrawal.return_evidence_received_at)
        );

    const transitions: Record<Status, Status[]> = {
        submitted: [
            'awaiting_return',
            'return_received',
            'refund_pending',
        ],

        awaiting_return: [
            'return_received',
            'refund_pending',
        ],

        return_received: [
            'refund_pending',
        ],

        refund_pending: [],

        closed: [],

        duplicate: [],

        invalid: [],
    };

    const availableStatuses = [
        withdrawal.status,
        ...transitions[withdrawal.status],
    ].filter((status) =>
        status !== 'refund_pending'
        || canPrepareRefund
        || withdrawal.status === 'refund_pending',
    );

    const refundedAmount = withdrawal.refunds
        .filter((refund) =>
            refund.status === 'refunded',
        )
        .reduce(
            (total, refund) =>
                total + Number(refund.amount),
            0,
        );

    const hasActiveRefund = withdrawal.refunds.some(
        (refund) =>
            !['failed', 'canceled'].includes(refund.status),
    );

    const canIssueRefund =
        !isResolved
        && isVerified
        && withdrawal.status === 'refund_pending'
        && canPrepareRefund
        && !hasActiveRefund;

    const canLinkOrder =
        !isVerified
        && !isResolved
        && withdrawal.status === 'submitted'
        && withdrawal.refunds.length === 0;

    return (
        <>
            <Head
                title={`Withdrawal ${withdrawal.reference}`}
            />

            <main className="min-h-screen bg-[#f7f3ec] p-5 text-[#25221f] sm:p-8 lg:p-10">
                <div className="mx-auto max-w-6xl">

                    {/* BACK */}
                    <Link
                        href="/admin/withdrawals"
                        className="mb-8 inline-flex items-center gap-2 text-sm text-[#70512f]"
                    >
                        <ArrowLeft size={16} />

                        Back to Withdrawals
                    </Link>

                    {/* HEADER */}
                    <header className="mb-8 border-b border-[#70512f]/20 pb-8">
                        <p className="text-xs font-semibold uppercase tracking-[0.15em] text-[#70512f]">
                            Customer Care
                        </p>

                        <h1 className="mt-4 font-serif text-4xl font-light sm:text-5xl">
                            Withdrawal.
                        </h1>

                        <div className="mt-3 flex flex-wrap items-center gap-4">
                            <p className="text-sm text-[#746b61]">
                                {withdrawal.reference}
                            </p>

                            <span
                                className={`px-3 py-2 text-xs font-medium ${
                                    isClosed
                                        ? 'bg-emerald-50 text-emerald-800'
                                        : isResolved
                                            ? 'bg-stone-200 text-stone-700'
                                            : 'bg-[#eee7dc] text-[#70512f]'
                                }`}
                            >
                                {formatStatus(
                                    withdrawal.status,
                                )}
                            </span>
                        </div>
                    </header>

                    {/* RESOLVED NOTICE */}
                    {isResolved && (
                        <div
                            role="status"
                            className="mb-6 border border-[#70512f]/20 bg-[#eee7dc] p-5"
                        >
                            <h2 className="font-serif text-xl">
                                {withdrawal.status === 'duplicate'
                                    ? 'Duplicate withdrawal'
                                    : 'Invalid withdrawal'}
                            </h2>

                            <p className="mt-3 text-sm leading-7 text-[#564b40]">
                                This withdrawal notice has been
                                resolved and preserved for your records.
                                Verification, returns and refund
                                creation are no longer available.
                            </p>

                            {withdrawal.duplicate_of && (
                                <Link
                                    href={`/admin/withdrawals/${withdrawal.duplicate_of.id}`}
                                    className="mt-4 inline-flex min-h-10 items-center text-sm font-semibold text-[#70512f] underline underline-offset-4"
                                >
                                    View original withdrawal:{' '}
                                    {withdrawal.duplicate_of.reference}
                                </Link>
                            )}
                        </div>
                    )}

                    <div className="grid items-start gap-6 lg:grid-cols-2">

                        {/* CUSTOMER WITHDRAWAL */}
                        <Section title="Withdrawal Information">
                            <div className="space-y-5">
                                <Detail
                                    label="Customer"
                                    value={withdrawal.name}
                                />

                                <Detail
                                    label="Email"
                                    value={withdrawal.email}
                                />

                                <Detail
                                    label="Order reference"
                                    value={withdrawal.order_number}
                                />

                                <Detail
                                    label="Quantity"
                                    value={
                                        withdrawal.quantity
                                        ?? 'Unknown'
                                    }
                                />

                                <Detail
                                    label="Submitted"
                                    value={formatDate(
                                        withdrawal.submitted_at,
                                    )}
                                />

                                <Detail
                                    label="Status"
                                    value={formatStatus(
                                        withdrawal.status,
                                    )}
                                />

                                <div className="border-t border-[#70512f]/15 pt-5">
                                    <p className="text-xs text-[#746b61]">
                                        Customer's reason
                                    </p>

                                    <p className="mt-3 whitespace-pre-wrap break-words text-sm leading-7">
                                        {withdrawal.reason
                                            || 'No reason provided.'}
                                    </p>
                                </div>
                            </div>
                        </Section>

                        {/* ASSOCIATED ORDER */}
                        <Section title="Associated Order">
                            {withdrawal.order ? (
                                <div className="space-y-5">
                                    <Detail
                                        label="Order"
                                        value={
                                            <Link
                                                href={`/admin/orders/${withdrawal.order.id}`}
                                                className="text-[#70512f] underline"
                                            >
                                                #{withdrawal.order.id}
                                            </Link>
                                        }
                                    />

                                    <Detail
                                        label="Customer"
                                        value={withdrawal.order.name}
                                    />

                                    <Detail
                                        label="Order email"
                                        value={withdrawal.order.email}
                                    />

                                    <Detail
                                        label="Payment status"
                                        value={formatStatus(
                                            withdrawal.order.status,
                                        )}
                                    />

                                    <Detail
                                        label="Fulfillment"
                                        value={formatStatus(
                                            withdrawal.order.fulfillment_status,
                                        )}
                                    />

                                    <Detail
                                        label="Order total"
                                        value={formatPrice(
                                            withdrawal.order.total_price,
                                        )}
                                    />
                                </div>
                            ) : (
                                <p className="text-sm text-amber-800">
                                    No order has been linked.
                                </p>
                            )}

                            {canLinkOrder && !withdrawal.order_id && (
                                <form
                                    className="mt-6 border-t border-[#70512f]/15 pt-5"
                                    onSubmit={(event) => {
                                        event.preventDefault();

                                        orderForm.patch(
                                            `${endpoint}/order`,
                                            {
                                                preserveScroll: true,
                                            },
                                        );
                                    }}
                                >
                                    <label
                                        htmlFor="order-id"
                                        className="text-sm font-medium"
                                    >
                                        Associate order ID
                                    </label>

                                    <input
                                        id="order-id"
                                        type="number"
                                        min="1"
                                        required
                                        disabled={
                                            orderForm.processing
                                        }
                                        value={orderForm.data.order_id}
                                        onChange={(event) =>
                                            orderForm.setData(
                                                'order_id',
                                                event.target.value,
                                            )
                                        }
                                        className={inputClass}
                                    />

                                    <ErrorMessage
                                        message={
                                            orderForm.errors.order_id
                                        }
                                    />

                                    <button
                                        type="submit"
                                        disabled={
                                            orderForm.processing
                                        }
                                        className={buttonClass}
                                    >
                                        {orderForm.processing
                                            ? 'Linking...'
                                            : 'Link order'}
                                    </button>
                                </form>
                            )}
                        </Section>

                        {/* VERIFICATION */}
                        <Section title="Withdrawal Verification">
                            {isResolved ? (
                                <p className="text-sm leading-7 text-[#746b61]">
                                    This withdrawal has been resolved.
                                    Verification is no longer available.
                                </p>
                            ) : isVerified ? (
                                <div>
                                    <div className="flex items-center gap-2 text-sm text-emerald-800">
                                        <ShieldCheck size={20} />

                                        Verified by administrator
                                    </div>

                                    <p className="mt-3 text-sm text-[#746b61]">
                                        {formatDate(
                                            withdrawal.verified_at,
                                        )}
                                    </p>
                                </div>
                            ) : (
                                <form
                                    onSubmit={(event) => {
                                        event.preventDefault();

                                        if (
                                            !withdrawal.order
                                            || !verifyForm.data.confirmed
                                            || verifyForm.processing
                                        ) {
                                            return;
                                        }

                                        verifyForm.patch(
                                            `${endpoint}/verify`,
                                            {
                                                preserveScroll: true,
                                                onSuccess: () =>
                                                    verifyForm.reset(),
                                            },
                                        );
                                    }}
                                >
                                    <p className="text-sm leading-7 text-[#746b61]">
                                        Review the notice and independently
                                        verify the customer and associated
                                        purchase before continuing.
                                    </p>

                                    <label className="mt-5 flex items-start gap-3 text-sm leading-6">
                                        <input
                                            type="checkbox"
                                            checked={
                                                verifyForm.data.confirmed
                                            }
                                            disabled={
                                                verifyForm.processing
                                            }
                                            onChange={(event) =>
                                                verifyForm.setData(
                                                    'confirmed',
                                                    event.target.checked,
                                                )
                                            }
                                            className="mt-1 accent-[#70512f]"
                                        />

                                        I have verified this withdrawal.
                                    </label>

                                    <ErrorMessage
                                        message={
                                            verifyForm.errors.confirmed
                                        }
                                    />

                                    <button
                                        type="submit"
                                        disabled={
                                            !withdrawal.order
                                            || !verifyForm.data.confirmed
                                            || verifyForm.processing
                                        }
                                        className={buttonClass}
                                    >
                                        {verifyForm.processing
                                            ? 'Verifying...'
                                            : 'Verify withdrawal'}
                                    </button>
                                </form>
                            )}
                        </Section>

                        {/* RETURN MANAGEMENT */}
                        <Section title="Return Management">

                            {isResolved && (
                                <p className="mb-5 text-sm leading-7 text-[#746b61]">
                                    Return management is unavailable
                                    for resolved withdrawals.
                                </p>
                            )}

                            {!isVerified && !isResolved && (
                                <p className="mb-5 text-sm leading-7 text-amber-800">
                                    Verify the withdrawal before
                                    managing the return.
                                </p>
                            )}

                            <form
                                onSubmit={(event) => {
                                    event.preventDefault();

                                    if (
                                        !canManageReturn
                                        || statusForm.processing
                                        || statusForm.data.status
                                        === withdrawal.status
                                    ) {
                                        return;
                                    }

                                    statusForm.patch(
                                        `${endpoint}/status`,
                                        {
                                            preserveScroll: true,
                                        },
                                    );
                                }}
                            >
                                <label
                                    htmlFor="withdrawal-status"
                                    className="text-sm font-medium"
                                >
                                    Withdrawal status
                                </label>

                                <select
                                    id="withdrawal-status"
                                    value={statusForm.data.status}
                                    disabled={
                                        !canManageReturn
                                        || statusForm.processing
                                    }
                                    onChange={(event) =>
                                        statusForm.setData(
                                            'status',
                                            event.target.value as Status,
                                        )
                                    }
                                    className={inputClass}
                                >
                                    {availableStatuses.map((status) => (
                                        <option
                                            key={status}
                                            value={status}
                                        >
                                            {formatStatus(status)}
                                        </option>
                                    ))}
                                </select>

                                <ErrorMessage
                                    message={statusForm.errors.status}
                                />

                                <button
                                    type="submit"
                                    disabled={
                                        !canManageReturn
                                        || statusForm.processing
                                        || statusForm.data.status
                                        === withdrawal.status
                                    }
                                    className={buttonClass}
                                >
                                    {statusForm.processing
                                        ? 'Updating...'
                                        : 'Update status'}
                                </button>
                            </form>

                            <div className="mt-6 space-y-4 border-t border-[#70512f]/15 pt-5">
                                <Detail
                                    label="Return required"
                                    value={
                                        withdrawal.order
                                            ? requiresReturn
                                                ? 'Yes'
                                                : 'No'
                                            : 'Unknown'
                                    }
                                />

                                <Detail
                                    label="Return received"
                                    value={formatDate(
                                        withdrawal.return_received_at,
                                    )}
                                />

                                <Detail
                                    label="Return evidence"
                                    value={formatDate(
                                        withdrawal.return_evidence_received_at,
                                    )}
                                />
                            </div>

                            {canManageReturn && (
                                <form
                                    className="mt-6 border-t border-[#70512f]/15 pt-5"
                                    onSubmit={(event) => {
                                        event.preventDefault();

                                        if (
                                            evidenceForm.processing
                                            || !evidenceForm.data
                                                .evidence_notes.trim()
                                        ) {
                                            return;
                                        }

                                        evidenceForm.patch(
                                            `${endpoint}/evidence`,
                                            {
                                                preserveScroll: true,

                                                onSuccess: () =>
                                                    evidenceForm.reset(),
                                            },
                                        );
                                    }}
                                >
                                    <label
                                        htmlFor="return-evidence"
                                        className="text-sm font-medium"
                                    >
                                        Evidence of return
                                    </label>

                                    <textarea
                                        id="return-evidence"
                                        rows={3}
                                        required
                                        maxLength={2000}
                                        disabled={
                                            evidenceForm.processing
                                        }
                                        value={
                                            evidenceForm.data.evidence_notes
                                        }
                                        onChange={(event) =>
                                            evidenceForm.setData(
                                                'evidence_notes',
                                                event.target.value,
                                            )
                                        }
                                        placeholder="Return tracking number or evidence..."
                                        className={inputClass}
                                    />

                                    <ErrorMessage
                                        message={
                                            evidenceForm.errors.evidence_notes
                                        }
                                    />

                                    <button
                                        type="submit"
                                        disabled={
                                            evidenceForm.processing
                                            || !evidenceForm.data
                                                .evidence_notes.trim()
                                        }
                                        className={buttonClass}
                                    >
                                        {evidenceForm.processing
                                            ? 'Registering...'
                                            : 'Register return evidence'}
                                    </button>
                                </form>
                            )}
                        </Section>

                        {/* REFUND INFORMATION */}
                        <Section title="Refund Information">
                            <div className="space-y-5">
                                <Detail
                                    label="Original payment"
                                    value={
                                        withdrawal.order
                                            ? formatPrice(
                                                withdrawal.order.total_price,
                                            )
                                            : 'Unknown'
                                    }
                                />

                                <Detail
                                    label="Refunded for this withdrawal"
                                    value={formatPrice(
                                        refundedAmount,
                                    )}
                                />

                                {isResolved && (
                                    <div className="bg-[#eee7dc] p-4 text-sm leading-7 text-[#564b40]">
                                        Refund creation is unavailable
                                        because this withdrawal has
                                        been resolved.

                                        {withdrawal.duplicate_of && (
                                            <Link
                                                href={`/admin/withdrawals/${withdrawal.duplicate_of.id}`}
                                                className="mt-3 block font-semibold text-[#70512f] underline underline-offset-4"
                                            >
                                                View original withdrawal
                                                and refund information
                                            </Link>
                                        )}
                                    </div>
                                )}

                                {/* CREATE REFUND */}
                                {canIssueRefund && (
                                    <form
                                        className="border-t border-[#70512f]/15 pt-5"
                                        onSubmit={(event) => {
                                            event.preventDefault();

                                            if (
                                                !canIssueRefund
                                                || refundForm.processing
                                                || !refundForm.data.confirmed
                                            ) {
                                                return;
                                            }

                                            refundForm.post(
                                                `${endpoint}/refunds`,
                                                {
                                                    preserveScroll: true,

                                                    onSuccess: () =>
                                                        refundForm.reset(),
                                                },
                                            );
                                        }}
                                    >
                                        <div className="bg-[#eee7dc] p-5">
                                            <p className="text-xs font-semibold uppercase tracking-wider text-[#70512f]">
                                                Full refund amount
                                            </p>

                                            <p className="mt-3 font-serif text-3xl text-[#25221f]">
                                                {formatPrice(
                                                    withdrawal.order
                                                        ?.total_price ?? 0,
                                                )}
                                            </p>

                                            <p className="mt-3 text-sm leading-6 text-[#746b61]">
                                                The refund will be issued
                                                through the original
                                                payment method.
                                            </p>
                                        </div>

                                        <div className="mt-4 border border-amber-200 bg-amber-50 p-4">
                                            <p className="text-sm font-semibold text-amber-800">
                                                Test mode
                                            </p>

                                            <p className="mt-2 text-xs leading-6 text-amber-800">
                                                Live refunds are currently
                                                disabled.
                                            </p>
                                        </div>

                                        <label className="mt-6 flex items-start gap-3">
                                            <input
                                                type="checkbox"
                                                checked={
                                                    refundForm.data.confirmed
                                                }
                                                disabled={
                                                    refundForm.processing
                                                }
                                                onChange={(event) =>
                                                    refundForm.setData(
                                                        'confirmed',
                                                        event.target.checked,
                                                    )
                                                }
                                                className="mt-1 h-4 w-4 accent-[#70512f]"
                                            />

                                            <span className="text-sm leading-6">
                                                I confirm that I want to
                                                issue a full refund
                                                for this order.
                                            </span>
                                        </label>

                                        <ErrorMessage
                                            message={
                                                refundForm.errors.confirmed
                                            }
                                        />

                                        <ErrorMessage
                                            message={
                                                refundForm.errors.refund
                                            }
                                        />

                                        <button
                                            type="submit"
                                            disabled={
                                                refundForm.processing
                                                || !refundForm.data.confirmed
                                            }
                                            className={buttonClass}
                                        >
                                            {refundForm.processing
                                                ? 'Submitting refund...'
                                                : 'Process refund through Mollie'}
                                        </button>
                                    </form>
                                )}

                                {/* REFUND HISTORY */}
                                {withdrawal.refunds.length > 0 && (
                                    <div className="space-y-4 border-t border-[#70512f]/15 pt-5">
                                        <h3 className="font-serif text-xl">
                                            Refund History
                                        </h3>

                                        {withdrawal.refunds.map((refund) => (
                                            <div
                                                key={refund.id}
                                                className="space-y-4 border border-[#70512f]/20 bg-[#faf8f4] p-5"
                                            >
                                                <Detail
                                                    label="Amount"
                                                    value={formatPrice(
                                                        refund.amount,
                                                    )}
                                                />

                                                <Detail
                                                    label="Status"
                                                    value={formatStatus(
                                                        refund.status,
                                                    )}
                                                />

                                                <Detail
                                                    label="Mollie refund ID"
                                                    value={
                                                        refund.mollie_refund_id
                                                        ?? 'Not available'
                                                    }
                                                />

                                                <Detail
                                                    label="Created"
                                                    value={formatDate(
                                                        refund.created_at,
                                                    )}
                                                />

                                                <Detail
                                                    label="Refund confirmed"
                                                    value={formatDate(
                                                        refund.refunded_at,
                                                    )}
                                                />

                                                {refund.status ===
                                                    'uncertain' && (
                                                        <p
                                                            role="alert"
                                                            className="bg-amber-50 p-3 text-sm leading-6 text-amber-800"
                                                        >
                                                            The refund result
                                                            is uncertain.
                                                            Synchronize with
                                                            Mollie and review
                                                            the payment in your
                                                            Mollie dashboard.
                                                            Do not issue
                                                            another refund.
                                                        </p>
                                                    )}

                                                {refund.status ===
                                                'refunded' ? (
                                                    <p className="text-sm font-medium text-emerald-800">
                                                        Refund completed
                                                        successfully.
                                                    </p>
                                                ) : (
                                                    <button
                                                        type="button"
                                                        disabled={
                                                            syncRefundForm.processing
                                                        }
                                                        onClick={() =>
                                                            syncRefundForm.patch(
                                                                `${endpoint}/refunds/${refund.id}/sync`,
                                                                {
                                                                    preserveScroll: true,
                                                                },
                                                            )
                                                        }
                                                        className="min-h-11 w-full border border-[#70512f] px-4 py-3 text-sm font-medium text-[#70512f] hover:bg-[#eee7dc] disabled:opacity-50"
                                                    >
                                                        {syncRefundForm.processing
                                                            ? 'Synchronizing...'
                                                            : 'Synchronize with Mollie'}
                                                    </button>
                                                )}
                                            </div>
                                        ))}
                                    </div>
                                )}

                                {!canIssueRefund
                                    && !isResolved
                                    && withdrawal.refunds.length === 0 && (
                                        <p className="text-sm leading-7 text-[#746b61]">
                                            {isClosed
                                                ? 'No refund has been recorded for this withdrawal.'
                                                : 'Complete the required verification and return management steps before issuing a refund.'}
                                        </p>
                                    )}
                            </div>
                        </Section>

                        {/* WITHDRAWAL RESOLUTION */}
                        <WithdrawalResolution
                            key={withdrawal.id}
                            withdrawal={withdrawal}
                            candidates={duplicate_candidates}
                            canResolve={can_resolve}
                        />

                        {/* INTERNAL NOTES */}
                        <Section title="Internal Notes">
                            <form
                                onSubmit={(event) => {
                                    event.preventDefault();

                                    notesForm.patch(
                                        `${endpoint}/notes`,
                                        {
                                            preserveScroll: true,
                                        },
                                    );
                                }}
                            >
                                <p className="text-sm text-[#746b61]">
                                    Only visible to administrators.
                                </p>

                                <textarea
                                    aria-label="Internal notes"
                                    rows={6}
                                    maxLength={10000}
                                    disabled={
                                        notesForm.processing
                                    }
                                    value={
                                        notesForm.data.admin_notes
                                    }
                                    onChange={(event) =>
                                        notesForm.setData(
                                            'admin_notes',
                                            event.target.value,
                                        )
                                    }
                                    className={inputClass}
                                />

                                <ErrorMessage
                                    message={
                                        notesForm.errors.admin_notes
                                    }
                                />

                                <button
                                    type="submit"
                                    disabled={
                                        notesForm.processing
                                    }
                                    className={buttonClass}
                                >
                                    {notesForm.processing
                                        ? 'Saving...'
                                        : 'Save notes'}
                                </button>
                            </form>
                        </Section>
                    </div>
                </div>
            </main>
        </>
    );
}
