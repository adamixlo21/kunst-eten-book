import { Link } from '@inertiajs/react';

import {
    CheckCircle2,
    Circle,
    RotateCcw,
} from 'lucide-react';

import {
    type WithdrawalInformation,
    getWithdrawalLabel,
    getRefundLabel,
    formatRefundAmount,
} from '@/types/withdrawal';

type Props = WithdrawalInformation & {
    orderId: number;
    requiresReturn: boolean;
};

function formatDate(value: string | null) {
    if (!value) {
        return null;
    }

    return new Date(value).toLocaleDateString('en-GB', {
        day: 'numeric',
        month: 'long',
        year: 'numeric',
    });
}

function ProgressStep({
                          title,
                          completed,
                          date,
                      }: {
    title: string;
    completed: boolean;
    date?: string | null;
}) {
    return (
        <li className="flex items-start gap-3">
            {completed ? (
                <CheckCircle2
                    size={21}
                    className="mt-0.5 shrink-0 text-emerald-700"
                    aria-hidden="true"
                />
            ) : (
                <Circle
                    size={21}
                    className="mt-0.5 shrink-0 text-[#746b61]"
                    aria-hidden="true"
                />
            )}

            <div>
                <p className="text-sm font-medium">
                    {title}

                    <span className="sr-only">
                        {completed
                            ? ' — Completed'
                            : ' — Not completed'}
                    </span>
                </p>

                {date && (
                    <p className="mt-1 text-xs text-[#564b40]">
                        {formatDate(date)}
                    </p>
                )}
            </div>
        </li>
    );
}

export default function OrderWithdrawal({
                                            orderId,
                                            requiresReturn,
                                            withdrawal,
                                            refund_status,
                                            refunded_amount,
                                            refunded_at,
                                            can_withdraw,
                                        }: Props) {
    const isRefunded = refund_status === 'refunded';

    return (
        <section
            id="withdrawal"
            className="border-b border-[#70512f]/20 pb-8"
        >
            <h2 className="font-serif text-2xl">
                Returns &amp; refunds
            </h2>

            {!withdrawal && !refund_status ? (
                <>
                    <p className="mt-4 text-base leading-8 text-[#564b40]">
                        If you would like to return your purchase,
                        please read our Shipping &amp; Returns policy
                        for information about your rights.
                    </p>

                    {can_withdraw && (
                        <Link
                            href={`/withdrawal?order=${orderId}`}
                            className="mt-5 inline-flex min-h-12 items-center justify-center gap-3 border border-[#70512f] px-6 py-3 text-sm font-semibold text-[#70512f] transition hover:bg-[#eee7dc]"
                        >
                            <RotateCcw
                                size={17}
                                aria-hidden="true"
                            />

                            Withdraw from this order
                        </Link>
                    )}
                </>
            ) : (
                <div className="mt-6 border border-[#70512f]/20 bg-white p-5 sm:p-7">
                    <div className="flex flex-wrap items-start justify-between gap-4">
                        <div>
                            <p className="text-xs uppercase tracking-wider text-[#70512f]">
                                Customer care
                            </p>

                            <h3 className="mt-2 font-serif text-2xl">
                                Withdrawal &amp; refund
                            </h3>
                        </div>

                        {refund_status && (
                            <span
                                className={`px-3 py-2 text-xs font-medium ${
                                    isRefunded
                                        ? 'bg-emerald-50 text-emerald-800'
                                        : 'bg-[#eee7dc] text-[#70512f]'
                                }`}
                            >
                                {getRefundLabel(refund_status)}
                            </span>
                        )}
                    </div>

                    {withdrawal && (
                        <div className="mt-6 space-y-4 border-t border-[#70512f]/15 pt-5">
                            <div className="flex flex-wrap justify-between gap-3 text-sm">
                                <span className="text-[#564b40]">
                                    Withdrawal reference
                                </span>

                                <span className="break-all font-medium">
                                    {withdrawal.reference}
                                </span>
                            </div>

                            <div className="flex flex-wrap justify-between gap-3 text-sm">
                                <span className="text-[#564b40]">
                                    Withdrawal status
                                </span>

                                <span className="font-medium">
                                    {getWithdrawalLabel(
                                        withdrawal.status,
                                    )}
                                </span>
                            </div>
                        </div>
                    )}

                    {refund_status && (
                        <div className="mt-6 bg-[#eee7dc] p-5">
                            <p className="text-xs uppercase tracking-wider text-[#70512f]">
                                Refunded amount
                            </p>

                            <p className="mt-3 font-serif text-3xl">
                                {formatRefundAmount(refunded_amount)}
                            </p>

                            <p className="mt-3 text-sm leading-6 text-[#564b40]">
                                {isRefunded
                                    ? 'Your refund has been processed successfully.'
                                    : 'Only completed refunds are included in this amount.'}
                            </p>

                            {refunded_at && (
                                <p className="mt-3 text-xs text-[#564b40]">
                                    Refund confirmed on{' '}
                                    {formatDate(refunded_at)}
                                </p>
                            )}
                        </div>
                    )}

                    {withdrawal && (
                        <div className="mt-7 border-t border-[#70512f]/15 pt-6">
                            <h4 className="font-serif text-xl">
                                Withdrawal progress
                            </h4>

                            <ol className="mt-5 space-y-5">
                                <ProgressStep
                                    title="Withdrawal received"
                                    completed={true}
                                    date={withdrawal.submitted_at}
                                />

                                <ProgressStep
                                    title="Withdrawal verified"
                                    completed={Boolean(
                                        withdrawal.verified_at,
                                    )}
                                    date={withdrawal.verified_at}
                                />

                                {requiresReturn && (
                                    <ProgressStep
                                        title={
                                            withdrawal.return_received_at
                                                ? 'Return received'
                                                : withdrawal.return_evidence_received_at
                                                    ? 'Return evidence received'
                                                    : 'Return or evidence of return'
                                        }
                                        completed={Boolean(
                                            withdrawal.return_received_at
                                            || withdrawal.return_evidence_received_at,
                                        )}
                                        date={
                                            withdrawal.return_received_at
                                            ?? withdrawal.return_evidence_received_at
                                        }
                                    />
                                )}

                                <ProgressStep
                                    title="Refund completed"
                                    completed={isRefunded}
                                    date={isRefunded ? refunded_at : null}
                                />

                                <ProgressStep
                                    title="Withdrawal closed"
                                    completed={
                                        withdrawal.status === 'closed'
                                    }
                                    date={withdrawal.closed_at}
                                />
                            </ol>
                        </div>
                    )}

                    <div
                        className="mt-7 bg-[#f7f3ec] p-4 text-sm leading-7 text-[#564b40]"
                        role="status"
                    >
                        {isRefunded ? (
                            <p>
                                Your refund has been processed through
                                your original payment method.
                                Depending on your payment provider,
                                it may take a few business days to
                                appear in your account.
                            </p>
                        ) : refund_status === 'under_review' ? (
                            <p>
                                Your refund requires further review.
                                Please contact us if you need more
                                information. You do not need to
                                submit another withdrawal.
                            </p>
                        ) : refund_status === 'pending' ? (
                            <p>
                                Your refund is being processed.
                                We will send you a confirmation email
                                when it is complete.
                            </p>
                        ) : refund_status === 'partially_refunded' ? (
                            <p>
                                Part of your payment has been refunded.
                                Please contact us for further
                                information.
                            </p>
                        ) : refund_status === 'awaiting_refund' ? (
                            <p>
                                Your withdrawal is awaiting refund
                                processing.
                            </p>
                        ) : withdrawal?.status === 'awaiting_return' ? (
                            <p>
                                We are awaiting your return or
                                evidence that the order has been
                                returned. Please follow the return
                                instructions provided to you.
                            </p>
                        ) : withdrawal?.status === 'return_received' ? (
                            <p>
                                Your return has been received.
                                Your withdrawal is being processed.
                            </p>
                        ) : withdrawal?.status === 'closed' ? (
                            <p>
                                Your withdrawal has been closed.
                                Please contact us if you have any
                                questions.
                            </p>
                        ) : (
                            <p>
                                Your withdrawal notice has been
                                received. We will provide further
                                information about the return and
                                refund process where applicable.
                            </p>
                        )}
                    </div>
                </div>
            )}

            <Link
                href="/shipping-and-returns"
                className="mt-5 inline-flex min-h-11 items-center text-sm font-semibold text-[#70512f] underline underline-offset-4"
            >
                Shipping &amp; Returns policy
            </Link>
        </section>
    );
}
