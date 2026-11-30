import { ArrowUpRight, BookOpen, Package } from 'lucide-react';

import OrderLayout from '@/components/OrderLayout';
import OrderWithdrawal from '@/components/OrderWithdrawal';

import {
    type WithdrawalInformation,
    formatRefundAmount,
} from '@/types/withdrawal';

type Order = WithdrawalInformation & {
    id: number;
    name: string;
    email: string;
    address: string;
    postal_code: string;
    city: string;
    quantity: number;
    total_price: string;
    status: string;
    fulfillment_status: string;
    shipping_carrier: string | null;
    tracking_number: string | null;
    tracking_url: string | null;
    shipped_at: string | null;
    delivered_at: string | null;
    created_at: string;
};

function formatStatus(status: string) {
    return status
        .replaceAll('_', ' ')
        .replace(/^./, (character) => character.toUpperCase());
}

function formatDate(date: string) {
    return new Date(date).toLocaleDateString('en-GB');
}

function safeTrackingUrl(value: string | null) {
    if (!value) return null;

    try {
        const url = new URL(value);

        return url.protocol === 'https:' ? url.href : null;
    } catch {
        return null;
    }
}

export default function ShowOrder({ order }: { order: Order }) {
    const trackingUrl = safeTrackingUrl(order.tracking_url);

    const total = formatRefundAmount(order.total_price);

    const isRefunded = order.refund_status === 'refunded';

    const requiresReturn = Boolean(
        order.shipped_at
        || ['shipped', 'completed'].includes(
            order.fulfillment_status,
        )
    );

    const paymentStatus = isRefunded
        ? 'Refunded'
        : order.refund_status === 'partially_refunded'
            ? 'Partially refunded'
            : formatStatus(order.status);

    const deliveryStatus = isRefunded && !requiresReturn
        ? 'Not shipped'
        : formatStatus(order.fulfillment_status);

    return (
        <OrderLayout
            title={`Order #${order.id}`}
            heading="Order"
            accent={`#${order.id}.`}
            description={`Placed on ${formatDate(order.created_at)}`}
            backHref="/orders"
            backLabel="Back to My Orders"
        >
            <div className="space-y-8">

                {/* Order status */}
                <section className="grid gap-5 bg-[#eee7dc] p-6 sm:grid-cols-2">
                    <div>
                        <p className="text-sm text-[#564b40]">
                            Payment status
                        </p>

                        <p
                            className={`mt-2 font-medium ${
                                isRefunded
                                    ? 'text-emerald-800'
                                    : ''
                            }`}
                        >
                            {paymentStatus}
                        </p>
                    </div>

                    <div>
                        <p className="text-sm text-[#564b40]">
                            Delivery status
                        </p>

                        <p className="mt-2 font-medium">
                            {deliveryStatus}
                        </p>
                    </div>
                </section>

                {/* Purchased book */}
                <section className="border-b border-[#70512f]/20 pb-8">
                    <h2 className="font-serif text-2xl">
                        Your purchase
                    </h2>

                    <div className="mt-6 flex items-center gap-5">
                        <div className="flex h-24 w-16 shrink-0 items-center justify-center bg-[#eee7dc]">
                            <BookOpen
                                size={28}
                                className="text-[#70512f]"
                                aria-hidden="true"
                            />
                        </div>

                        <div className="flex-1">
                            <h3 className="font-serif text-xl">
                                The Taste of Inspiration
                            </h3>

                            <p className="mt-2 text-sm text-[#564b40]">
                                Quantity: {order.quantity}
                            </p>
                        </div>
                    </div>

                    {/* Original payment amount */}
                    <div className="mt-6 flex justify-between border-t border-[#70512f]/15 pt-5">
                        <span>Original total</span>

                        <span className="font-semibold">
                            {total}
                        </span>
                    </div>

                    {/* Completed refund amount */}
                    {Number(order.refunded_amount) > 0 && (
                        <div className="mt-4 flex flex-wrap justify-between gap-3 bg-emerald-50 p-4 text-sm text-emerald-800">
                            <span>Refunded amount</span>

                            <span className="font-semibold">
                                {formatRefundAmount(
                                    order.refunded_amount,
                                )}
                            </span>
                        </div>
                    )}
                </section>

                {/* Withdrawal and refund information */}
                <OrderWithdrawal
                    orderId={order.id}
                    requiresReturn={requiresReturn}
                    withdrawal={order.withdrawal}
                    refund_status={order.refund_status}
                    refunded_amount={order.refunded_amount}
                    refunded_at={order.refunded_at}
                    can_withdraw={order.can_withdraw}
                />

                {/* Delivery address */}
                <section className="border-b border-[#70512f]/20 pb-8">
                    <h2 className="font-serif text-2xl">
                        Delivery address
                    </h2>

                    <address className="mt-4 text-base not-italic leading-8 text-[#564b40]">
                        {order.name}
                        <br />

                        {order.address}
                        <br />

                        {order.postal_code} {order.city}
                    </address>
                </section>

                {/* Delivery tracking */}
                <section className="border-b border-[#70512f]/20 pb-8">
                    <h2 className="font-serif text-2xl">
                        Delivery tracking
                    </h2>

                    {isRefunded && !requiresReturn ? (
                        <div className="mt-5 flex items-start gap-3 bg-[#eee7dc] p-4 text-sm leading-7 text-[#564b40]">
                            <Package
                                size={20}
                                className="mt-1 shrink-0"
                                aria-hidden="true"
                            />

                            <p>
                                This order has been refunded
                                and was not shipped.
                            </p>
                        </div>
                    ) : order.tracking_number || trackingUrl ? (
                        <div className="mt-5 space-y-4">

                            {order.shipping_carrier && (
                                <p className="text-sm">
                                    Carrier: {order.shipping_carrier}
                                </p>
                            )}

                            {order.tracking_number && (
                                <p className="break-all text-sm">
                                    Tracking number:{' '}
                                    {order.tracking_number}
                                </p>
                            )}

                            {order.shipped_at && (
                                <p className="text-sm">
                                    Shipped:{' '}
                                    {formatDate(order.shipped_at)}
                                </p>
                            )}

                            {order.delivered_at && (
                                <p className="text-sm">
                                    Delivered:{' '}
                                    {formatDate(order.delivered_at)}
                                </p>
                            )}

                            {trackingUrl && (
                                <a
                                    href={trackingUrl}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    className="inline-flex min-h-12 items-center gap-3 bg-[#70512f] px-6 py-3 text-sm font-semibold text-white hover:bg-[#56402a] focus-visible:outline-2"
                                >
                                    Track your delivery

                                    <ArrowUpRight
                                        size={17}
                                        aria-hidden="true"
                                    />
                                </a>
                            )}
                        </div>
                    ) : (
                        <div className="mt-5 flex items-start gap-3 text-sm leading-7 text-[#564b40]">
                            <Package
                                size={20}
                                className="mt-1 shrink-0"
                                aria-hidden="true"
                            />

                            <p>
                                Tracking information will appear here
                                when it becomes available.
                            </p>
                        </div>
                    )}
                </section>

                {/* Contact */}
                <section className="bg-[#eee7dc] p-6 sm:p-8">
                    <h2 className="font-serif text-2xl">
                        Need help with your order?
                    </h2>

                    <p className="mt-4 text-sm leading-7 text-[#564b40]">
                        Contact us and include your order number
                        #{order.id} so we can assist you.
                    </p>

                    <a
                        href="mailto:thetasteofinspiration@gmail.com"
                        className="mt-4 inline-flex min-h-11 break-all text-sm font-semibold text-[#70512f] underline underline-offset-4"
                    >
                        thetasteofinspiration@gmail.com
                    </a>
                </section>
            </div>
        </OrderLayout>
    );
}
