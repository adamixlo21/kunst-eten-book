import { Head, Link, router } from '@inertiajs/react';

import {
    ArrowRight,
    CheckCircle2,
    Clock3,
    CircleX,
    RefreshCw,
    AlertTriangle,
} from 'lucide-react';

import { useEffect, useState } from 'react';

import Navbar from '@/components/Navbar';
import Footer from '@/components/Footer';

import {
    BookCartProvider,
    useBookCart,
} from '@/components/BookCartContext';

interface Order {
    id: number;
    name: string;
    quantity: number;
    total_price: string;
    status: string;
}

interface CheckoutSuccessProps {
    order: Order;
    checkout_url: string | null;
    payment_check_failed: boolean;
    can_retry: boolean;
}

function ResetCartAfterPayment({
                                   status,
                               }: {
    status: string;
}) {
    const { resetCart } = useBookCart();

    useEffect(() => {
        if (status === 'paid') {
            resetCart();
        }
    }, [status, resetCart]);

    return null;
}

function getPaymentInformation(status: string) {
    switch (status) {
        case 'paid':
            return {
                title: 'Thank you for',
                subtitle: 'your order.',
                description:
                    'Your payment has been confirmed. Thank you for being part of The Taste of Inspiration.',
                label: 'Paid',
            };

        case 'open':
            return {
                title: 'Complete',
                subtitle: 'your payment.',
                description:
                    'Your payment is still open. You can continue your existing payment without placing another order.',
                label: 'Awaiting payment',
            };

        case 'failed':
            return {
                title: 'Payment',
                subtitle: 'unsuccessful.',
                description:
                    'Your payment could not be completed. You can return to checkout and try again.',
                label: 'Failed',
            };

        case 'canceled':
            return {
                title: 'Payment',
                subtitle: 'canceled.',
                description:
                    'Your payment was canceled. You can return to checkout whenever you are ready.',
                label: 'Canceled',
            };

        case 'expired':
            return {
                title: 'Payment',
                subtitle: 'expired.',
                description:
                    'Your payment session has expired. Return to checkout to start a new payment.',
                label: 'Expired',
            };

        case 'authorized':
            return {
                title: 'Payment',
                subtitle: 'authorized.',
                description:
                    'Your payment has been authorized and is awaiting final confirmation. Please do not place another order.',
                label: 'Authorized',
            };

        default:
            return {
                title: 'Payment',
                subtitle: 'being processed.',
                description:
                    'We are waiting for confirmation of your payment. Please check the status before placing another order.',
                label: 'Pending',
            };
    }
}

export default function CheckoutSuccess({
                                            order,
                                            checkout_url,
                                            payment_check_failed,
                                            can_retry,
                                        }: CheckoutSuccessProps) {
    const [checking, setChecking] = useState(false);

    const isPaid = order.status === 'paid';

    const isFailed = [
        'failed',
        'canceled',
        'expired',
    ].includes(order.status);

    const information =
        order.status === 'open' && !checkout_url
            ? {
                title: 'Payment',
                subtitle: 'awaiting confirmation.',
                description:
                    'Your payment session is currently unavailable. Please check your payment status again before placing another order.',
                label: 'Awaiting confirmation',
            }
            : getPaymentInformation(order.status);

    const total = new Intl.NumberFormat('en-IE', {
        style: 'currency',
        currency: 'EUR',
    }).format(Number(order.total_price));

    function checkPayment() {
        router.reload({
            onStart: () => setChecking(true),
            onFinish: () => setChecking(false),
        });
    }

    return (
        <BookCartProvider>
            <ResetCartAfterPayment
                status={order.status}
            />

            <Head
                title={
                    isPaid
                        ? 'Order Confirmed | The Taste of Inspiration'
                        : 'Payment Status | The Taste of Inspiration'
                }
            >
                <meta
                    name="robots"
                    content="noindex, nofollow"
                />
            </Head>

            <Navbar />

            <main className="flex min-h-screen items-center justify-center bg-[#f7f3ec] px-5 py-20 text-[#25221f] sm:px-8">

                <div className="w-full max-w-2xl border border-[#d9cec0] bg-[#fffdf9] px-6 py-10 shadow-[0_20px_70px_rgba(70,55,40,0.05)] sm:px-12 sm:py-14">

                    {/* Payment status icon */}

                    <div
                        className={`mx-auto flex h-20 w-20 items-center justify-center rounded-full border ${
                            isPaid
                                ? 'border-[#66765d]/25 bg-[#66765d]/10 text-[#66765d]'
                                : isFailed
                                    ? 'border-red-200 bg-red-50 text-red-700'
                                    : 'border-[#8a6a48]/25 bg-[#8a6a48]/10 text-[#8a6a48]'
                        }`}
                    >
                        {isPaid ? (
                            <CheckCircle2
                                size={42}
                                strokeWidth={1.2}
                                aria-hidden="true"
                            />
                        ) : isFailed ? (
                            <CircleX
                                size={42}
                                strokeWidth={1.2}
                                aria-hidden="true"
                            />
                        ) : (
                            <Clock3
                                size={42}
                                strokeWidth={1.2}
                                aria-hidden="true"
                            />
                        )}
                    </div>

                    {/* Heading */}

                    <div className="mt-8 text-center">
                        <p className="text-[10px] font-semibold uppercase tracking-[0.25em] text-[#8a6a48]">
                            The Taste of Inspiration
                        </p>

                        <h1 className="mt-5 font-serif text-4xl font-light leading-tight tracking-[-0.04em] sm:text-5xl">
                            {information.title}

                            <span className="block italic text-[#8a6a48]">
                                {information.subtitle}
                            </span>
                        </h1>

                        <p className="mx-auto mt-6 max-w-md text-sm leading-7 text-[#746b61]">
                            {information.description}
                        </p>
                    </div>

                    {/* Payment verification warning */}

                    {payment_check_failed && !isPaid && (
                        <div
                            role="alert"
                            className="mt-7 flex items-start gap-3 border border-amber-200 bg-amber-50 p-4 text-sm leading-6 text-amber-800"
                        >
                            <AlertTriangle
                                size={20}
                                className="mt-1 shrink-0"
                            />

                            <p>
                                We could not verify your
                                payment at this time.

                                Please check the payment
                                status again or contact us
                                before placing another order.
                            </p>
                        </div>
                    )}

                    {/* Order details */}

                    <div className="mt-10 border-y border-[#d9cec0] py-7">
                        <div className="space-y-5 text-sm">

                            <div className="flex items-start justify-between gap-5">
                                <span className="text-[#746b61]">
                                    Order Number
                                </span>

                                <span className="font-medium">
                                    #{order.id}
                                </span>
                            </div>

                            <div className="flex items-start justify-between gap-5">
                                <span className="text-[#746b61]">
                                    Name
                                </span>

                                <span className="break-words text-right font-medium">
                                    {order.name}
                                </span>
                            </div>

                            <div className="flex items-start justify-between gap-5">
                                <span className="text-[#746b61]">
                                    Quantity
                                </span>

                                <span className="font-medium">
                                    {order.quantity}{' '}

                                    {order.quantity === 1
                                        ? 'book'
                                        : 'books'}
                                </span>
                            </div>

                            <div className="flex items-start justify-between gap-5">
                                <span className="text-[#746b61]">
                                    Payment Status
                                </span>

                                <span
                                    className={`font-medium ${
                                        isPaid
                                            ? 'text-emerald-800'
                                            : isFailed
                                                ? 'text-red-700'
                                                : 'text-[#8a6a48]'
                                    }`}
                                >
                                    {information.label}
                                </span>
                            </div>

                            <div className="flex items-start justify-between gap-5 border-t border-[#d9cec0] pt-5">
                                <span className="text-[#746b61]">
                                    Total
                                </span>

                                <span className="text-lg font-medium">
                                    {total}
                                </span>
                            </div>

                        </div>
                    </div>

                    {/* Successful payment note */}

                    {isPaid && (
                        <p className="mt-7 text-center text-xs leading-6 text-[#746b61]">
                            Your order confirmation will be
                            sent to the email address provided
                            during checkout.
                        </p>
                    )}

                    {/* Payment actions */}

                    <div className="mt-9 flex flex-col gap-3">

                        {isPaid ? (
                            <Link
                                href="/orders"
                                className="inline-flex min-h-12 items-center justify-center gap-3 bg-[#25221f] px-7 py-4 text-sm font-semibold text-white transition-colors hover:bg-[#8a6a48]"
                            >
                                View My Orders

                                <ArrowRight size={17} />
                            </Link>
                        ) : can_retry ? (
                            <Link
                                href={`/checkout?quantity=${order.quantity}`}
                                className="inline-flex min-h-12 items-center justify-center gap-3 bg-[#25221f] px-7 py-4 text-sm font-semibold text-white transition-colors hover:bg-[#8a6a48]"
                            >
                                Try payment again

                                <ArrowRight size={17} />
                            </Link>
                        ) : checkout_url
                        && !payment_check_failed ? (
                            <a
                                href={checkout_url}
                                className="inline-flex min-h-12 items-center justify-center gap-3 bg-[#25221f] px-7 py-4 text-sm font-semibold text-white transition-colors hover:bg-[#8a6a48]"
                            >
                                Continue payment

                                <ArrowRight size={17} />
                            </a>
                        ) : (
                            <button
                                type="button"
                                disabled={checking}
                                onClick={checkPayment}
                                className="inline-flex min-h-12 items-center justify-center gap-3 bg-[#25221f] px-7 py-4 text-sm font-semibold text-white transition-colors hover:bg-[#8a6a48] disabled:opacity-50"
                            >
                                <RefreshCw
                                    size={17}
                                    className={
                                        checking
                                            ? 'animate-spin'
                                            : ''
                                    }
                                />

                                {checking
                                    ? 'Checking payment...'
                                    : 'Check payment status'}
                            </button>
                        )}

                        {!isPaid
                            && checkout_url
                            && !payment_check_failed
                            && !can_retry && (
                                <button
                                    type="button"
                                    onClick={checkPayment}
                                    disabled={checking}
                                    className="min-h-12 border border-[#70512f]/25 px-6 py-3 text-sm text-[#70512f] hover:bg-[#eee7dc] disabled:opacity-50"
                                >
                                    {checking
                                        ? 'Checking...'
                                        : 'Check payment status'}
                                </button>
                            )}

                        <Link
                            href="/"
                            className="inline-flex min-h-12 items-center justify-center border border-[#70512f]/25 px-7 py-4 text-sm font-medium text-[#70512f] transition-colors hover:bg-[#eee7dc]"
                        >
                            Back to Homepage
                        </Link>

                    </div>

                    <div className="mt-10 border-t border-[#d9cec0] pt-6 text-center">
                        <p className="text-[9px] uppercase tracking-[0.2em] text-[#8a6a48]">
                            Food · Art · Inspiration
                        </p>
                    </div>
                </div>
            </main>

            <Footer />
        </BookCartProvider>
    );
}
