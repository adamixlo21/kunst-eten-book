export type CustomerWithdrawal = {
    reference: string;
    status:
        | 'submitted'
        | 'awaiting_return'
        | 'return_received'
        | 'refund_pending'
        | 'closed';
    submitted_at: string;
    verified_at: string | null;
    return_received_at: string | null;
    return_evidence_received_at: string | null;
    closed_at: string | null;
};

export type CustomerRefundStatus =
    | 'awaiting_refund'
    | 'pending'
    | 'refunded'
    | 'partially_refunded'
    | 'under_review';

export type WithdrawalInformation = {
    withdrawal: CustomerWithdrawal | null;
    refund_status: CustomerRefundStatus | null;
    refunded_amount: string;
    refunded_at: string | null;
    can_withdraw: boolean;
};

export function getWithdrawalLabel(
    status: CustomerWithdrawal['status'],
): string {
    const labels = {
        submitted: 'Withdrawal received',
        awaiting_return: 'Awaiting return',
        return_received: 'Return received',
        refund_pending: 'Refund pending',
        closed: 'Withdrawal closed',
    };

    return labels[status];
}

export function getRefundLabel(
    status: CustomerRefundStatus,
): string {
    const labels = {
        awaiting_refund: 'Awaiting refund',
        pending: 'Refund in progress',
        refunded: 'Refunded',
        partially_refunded: 'Partially refunded',
        under_review: 'Refund under review',
    };

    return labels[status];
}

export function formatRefundAmount(value: string): string {
    return new Intl.NumberFormat('en-NL', {
        style: 'currency',
        currency: 'EUR',
    }).format(Number(value));
}
