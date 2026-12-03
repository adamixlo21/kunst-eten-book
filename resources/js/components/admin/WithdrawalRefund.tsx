import { Link, useForm } from '@inertiajs/react';
import {
    AlertTriangle,
    CheckCircle2,
    Clock,
    ShieldAlert,
} from 'lucide-react';

type Refund = {
    id: number;
    reference: string;
    mollie_refund_id: string | null;
    amount: string;
    currency: string;
    description: string | null;
    status: string;
    refunded_at: string | null;
    created_at: string;
};

type Props = {
    withdrawal: {
        id: number;
        status: string;
        verified_at: string | null;
        return_received_at: string | null;
        return_evidence_received_at: string | null;

        duplicate_of: {
            id: number;
            reference: string;
        } | null;

        order: {
            id: number;
            total_price: string;
            status: string;
            fulfillment_status: string;
            shipped_at: string | null;
        } | null;

        refunds: Refund[];
    };
};

const retryableStatuses = [
    'failed',
    'canceled',
];

const activeStatuses = [
    'created',
    'submitting',
    'uncertain',
    'queued',
    'pending',
    'processing',
];

function formatPrice(value: string | number) {
    return new Intl.NumberFormat('en-IE', {
        style: 'currency',
        currency: 'EUR',
    }).format(Number(value));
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

function formatStatus(status: string) {
    return status
        .replaceAll('_', ' ')
        .replace(
            /^./,
            (character) => character.toUpperCase(),
        );
}

function statusClass(status: string) {
    if (status === 'refunded') {
        return 'bg-emerald-50 text-emerald-800';
    }

    if (retryableStatuses.includes(status)) {
        return 'bg-red-50 text-red-800';
    }

    if (activeStatuses.includes(status)) {
        return 'bg-amber-50 text-amber-800';
    }

    return 'bg-stone-100 text-stone-700';
}

function getStatusMessage(status: string) {
    switch (status) {
        case 'refunded':
            return 'Refund completed successfully.';

        case 'failed':
            return 'Mollie reported that this refund failed. Review the attempt before authorizing a new refund.';

        case 'canceled':
            return 'This refund was canceled. Review the attempt before authorizing a new refund.';

        case 'submitting':
        case 'created':
        case 'uncertain':
            return 'The refund result requires reconciliation. Synchronize with Mollie. Do not issue another refund.';

        case 'queued':
        case 'pending':
        case 'processing':
            return 'Mollie is processing the refund. Do not create another refund.';

        default:
            return 'This refund status requires administrator review.';
    }
}

export default function WithdrawalRefund({
                                             withdrawal,
                                         }: Props) {
    const endpoint =
        `/admin/withdrawals/${withdrawal.id}`;

    const refundForm = useForm<{
        confirmed: boolean;
        retry_confirmed: boolean;
        refund?: string;
    }>({
        confirmed: false,
        retry_confirmed: false,
    });

    const syncForm = useForm({});

    const isResolved = [
        'duplicate',
        'invalid',
    ].includes(withdrawal.status);

    const isClosed =
        withdrawal.status === 'closed';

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

    const refunds = [...withdrawal.refunds].sort(
        (first, second) => second.id - first.id,
    );

    const refundedAmount = refunds
        .filter((refund) =>
            refund.status === 'refunded',
        )
        .reduce(
            (total, refund) =>
                total + Math.round(
                    Number(refund.amount) * 100,
                ),
            0,
        ) / 100;

    const hasBlockingRefund = refunds.some(
        (refund) =>
            !retryableStatuses.includes(
                refund.status,
            ),
    );

    const isRetry =
        refunds.length > 0
        && !hasBlockingRefund;

    const canIssueRefund =
        !isResolved
        && !isClosed
        && Boolean(withdrawal.verified_at)
        && withdrawal.status === 'refund_pending'
        && canPrepareRefund
        && !hasBlockingRefund;

    const busy =
        refundForm.processing
        || syncForm.processing;

    const canSubmit =
        canIssueRefund
        && !busy
        && refundForm.data.confirmed
        && (
            !isRetry
            || refundForm.data.retry_confirmed
        );

    return (
        <section className="border border-[#70512f]/20 bg-white p-6">
            <h2 className="border-b border-[#70512f]/15 pb-5 font-serif text-2xl">
                Refund Information
            </h2>

            <div className="mt-6 space-y-5">
                <div className="flex flex-wrap justify-between gap-3 text-sm">
                    <span className="text-[#746b61]">
                        Original payment
                    </span>

                    <span className="font-medium">
                        {withdrawal.order
                            ? formatPrice(
                                withdrawal.order.total_price,
                            )
                            : 'Unknown'}
                    </span>
                </div>

                <div className="flex flex-wrap justify-between gap-3 text-sm">
                    <span className="text-[#746b61]">
                        Refunded for this withdrawal
                    </span>

                    <span className="font-medium">
                        {formatPrice(refundedAmount)}
                    </span>
                </div>

                {/* RESOLVED WITHDRAWAL */}
                {isResolved && (
                    <div className="bg-[#eee7dc] p-4 text-sm leading-7 text-[#564b40]">
                        Refund creation is unavailable
                        because this withdrawal has been resolved.

                        {withdrawal.duplicate_of && (
                            <Link
                                href={`/admin/withdrawals/${withdrawal.duplicate_of.id}`}
                                className="mt-3 block font-semibold text-[#70512f] underline"
                            >
                                View original withdrawal
                                and refund information
                            </Link>
                        )}
                    </div>
                )}

                {/* REFUND FORM */}
                {canIssueRefund && (
                    <form
                        className="space-y-5 border-t border-[#70512f]/15 pt-5"
                        onSubmit={(event) => {
                            event.preventDefault();

                            if (!canSubmit) {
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
                        {isRetry && (
                            <div
                                role="alert"
                                className="border border-amber-200 bg-amber-50 p-4 text-amber-800"
                            >
                                <div className="flex items-center gap-2 text-sm font-semibold">
                                    <AlertTriangle size={18} />

                                    Previous refund unsuccessful
                                </div>

                                <p className="mt-3 text-sm leading-6">
                                    All recorded attempts have
                                    failed or been canceled.

                                    The previous attempts will
                                    remain in the refund history.

                                    Mollie must confirm their
                                    status before a new refund
                                    can be issued.
                                </p>
                            </div>
                        )}

                        <div className="bg-[#eee7dc] p-5">
                            <p className="text-xs font-semibold uppercase tracking-wider text-[#70512f]">
                                Full refund amount
                            </p>

                            <p className="mt-3 font-serif text-3xl">
                                {formatPrice(
                                    withdrawal.order
                                        ?.total_price ?? 0,
                                )}
                            </p>

                            <p className="mt-3 text-sm leading-6 text-[#746b61]">
                                The refund will be issued
                                through the original payment
                                method.
                            </p>
                        </div>

                        <div className="border border-amber-200 bg-amber-50 p-4 text-amber-800">
                            <p className="text-sm font-semibold">
                                Test mode
                            </p>

                            <p className="mt-2 text-xs leading-6">
                                Live refunds are currently
                                disabled.
                            </p>
                        </div>

                        {/* EXTRA RETRY CONFIRMATION */}
                        {isRetry && (
                            <label className="flex items-start gap-3 text-sm leading-6">
                                <input
                                    type="checkbox"
                                    checked={
                                        refundForm.data
                                            .retry_confirmed
                                    }
                                    disabled={busy}
                                    onChange={(event) =>
                                        refundForm.setData(
                                            'retry_confirmed',
                                            event.target.checked,
                                        )
                                    }
                                    className="mt-1 h-4 w-4 accent-[#70512f]"
                                />

                                <span>
                                    I have reviewed the previous
                                    attempts in Mollie and confirm
                                    that a new refund attempt is
                                    appropriate.
                                </span>
                            </label>
                        )}

                        {refundForm.errors.retry_confirmed && (
                            <p
                                role="alert"
                                className="text-sm text-red-700"
                            >
                                {refundForm.errors.retry_confirmed}
                            </p>
                        )}

                        {/* REFUND CONFIRMATION */}
                        <label className="flex items-start gap-3 text-sm leading-6">
                            <input
                                type="checkbox"
                                checked={
                                    refundForm.data.confirmed
                                }
                                disabled={busy}
                                onChange={(event) =>
                                    refundForm.setData(
                                        'confirmed',
                                        event.target.checked,
                                    )
                                }
                                className="mt-1 h-4 w-4 accent-[#70512f]"
                            />

                            <span>
                                I confirm that I want to issue
                                a full refund for this order.
                            </span>
                        </label>

                        {refundForm.errors.confirmed && (
                            <p
                                role="alert"
                                className="text-sm text-red-700"
                            >
                                {refundForm.errors.confirmed}
                            </p>
                        )}

                        {refundForm.errors.refund && (
                            <p
                                role="alert"
                                className="text-sm text-red-700"
                            >
                                {refundForm.errors.refund}
                            </p>
                        )}

                        <button
                            type="submit"
                            disabled={!canSubmit}
                            className="min-h-12 w-full bg-[#25221f] px-5 py-3 text-sm font-semibold text-white transition-colors hover:bg-[#70512f] disabled:cursor-not-allowed disabled:opacity-40"
                        >
                            {refundForm.processing
                                ? 'Submitting refund...'
                                : isRetry
                                    ? 'Authorize new refund attempt'
                                    : 'Process refund through Mollie'}
                        </button>
                    </form>
                )}

                {/* REFUND HISTORY */}
                {refunds.length > 0 && (
                    <div className="space-y-4 border-t border-[#70512f]/15 pt-5">
                        <div className="flex items-center justify-between gap-3">
                            <h3 className="font-serif text-xl">
                                Refund History
                            </h3>

                            <span className="text-xs text-[#746b61]">
                                {refunds.length}{' '}
                                {refunds.length === 1
                                    ? 'attempt'
                                    : 'attempts'}
                            </span>
                        </div>

                        {refunds.map((refund, index) => (
                            <article
                                key={refund.id}
                                className="space-y-4 border border-[#70512f]/20 bg-[#faf8f4] p-5"
                            >
                                <div className="flex flex-wrap items-center justify-between gap-3">
                                    <p className="text-sm font-semibold">
                                        Attempt #{refunds.length - index}
                                    </p>

                                    <span
                                        className={`px-3 py-2 text-xs font-medium ${statusClass(
                                            refund.status,
                                        )}`}
                                    >
                                        {formatStatus(refund.status)}
                                    </span>
                                </div>

                                <p className="font-serif text-2xl">
                                    {formatPrice(refund.amount)}
                                </p>

                                <div className="space-y-3 border-t border-[#70512f]/15 pt-4 text-sm">
                                    <div className="flex flex-wrap justify-between gap-2">
                                        <span className="text-[#746b61]">
                                            Mollie refund ID
                                        </span>

                                        <span className="break-all font-medium">
                                            {refund.mollie_refund_id
                                                ?? 'Not available'}
                                        </span>
                                    </div>

                                    <div className="flex flex-wrap justify-between gap-2">
                                        <span className="text-[#746b61]">
                                            Created
                                        </span>

                                        <span>
                                            {formatDate(
                                                refund.created_at,
                                            )}
                                        </span>
                                    </div>

                                    <div className="flex flex-wrap justify-between gap-2">
                                        <span className="text-[#746b61]">
                                            Refund confirmed
                                        </span>

                                        <span>
                                            {formatDate(
                                                refund.refunded_at,
                                            )}
                                        </span>
                                    </div>

                                    <div>
                                        <p className="text-xs text-[#746b61]">
                                            Internal reference
                                        </p>

                                        <p className="mt-1 break-all text-xs">
                                            {refund.reference}
                                        </p>
                                    </div>
                                </div>

                                {/* STATUS INFORMATION */}
                                <div
                                    className={`flex items-start gap-3 p-3 text-sm leading-6 ${statusClass(
                                        refund.status,
                                    )}`}
                                >
                                    {refund.status === 'refunded' ? (
                                        <CheckCircle2
                                            size={19}
                                            className="mt-1 shrink-0"
                                        />
                                    ) : retryableStatuses.includes(
                                        refund.status,
                                    ) ? (
                                        <AlertTriangle
                                            size={19}
                                            className="mt-1 shrink-0"
                                        />
                                    ) : [
                                        'pending',
                                        'queued',
                                        'processing',
                                    ].includes(refund.status) ? (
                                        <Clock
                                            size={19}
                                            className="mt-1 shrink-0"
                                        />
                                    ) : (
                                        <ShieldAlert
                                            size={19}
                                            className="mt-1 shrink-0"
                                        />
                                    )}

                                    <p>
                                        {getStatusMessage(
                                            refund.status,
                                        )}
                                    </p>
                                </div>

                                {/* SYNCHRONIZE */}
                                {refund.status !== 'refunded' && (
                                    <button
                                        type="button"
                                        disabled={busy}
                                        onClick={() =>
                                            syncForm.patch(
                                                `${endpoint}/refunds/${refund.id}/sync`,
                                                {
                                                    preserveScroll: true,
                                                },
                                            )
                                        }
                                        className="min-h-11 w-full border border-[#70512f] px-4 py-3 text-sm font-medium text-[#70512f] hover:bg-[#eee7dc] disabled:opacity-50"
                                    >
                                        {syncForm.processing
                                            ? 'Synchronizing...'
                                            : 'Synchronize with Mollie'}
                                    </button>
                                )}
                            </article>
                        ))}
                    </div>
                )}

                {!canIssueRefund
                    && !isResolved
                    && refunds.length === 0 && (
                        <p className="text-sm leading-7 text-[#746b61]">
                            {isClosed
                                ? 'No refund has been recorded for this withdrawal.'
                                : 'Complete the required verification and return management steps before issuing a refund.'}
                        </p>
                    )}
            </div>
        </section>
    );
}
