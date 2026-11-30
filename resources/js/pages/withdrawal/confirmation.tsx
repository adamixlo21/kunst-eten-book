import { Link } from '@inertiajs/react';
import { CheckCircle2, Info } from 'lucide-react';

import OrderLayout from '@/components/OrderLayout';

type Props = {
    reference: string | null;
    duplicate: boolean;
};

export default function WithdrawalConfirmation({
                                                   reference,
                                                   duplicate,
                                               }: Props) {
    return (
        <OrderLayout
            title={
                duplicate
                    ? 'Withdrawal already submitted'
                    : 'Withdrawal received'
            }
            heading="Withdrawal"
            accent={
                duplicate
                    ? 'already submitted.'
                    : 'received.'
            }
            description={
                duplicate
                    ? 'A withdrawal notice has already been recorded for this order.'
                    : 'Your withdrawal notice has been recorded.'
            }
        >
            <div className="max-w-xl bg-[#eee7dc] p-6 sm:p-8">

                {duplicate ? (
                    <Info
                        size={36}
                        className="text-[#70512f]"
                        aria-hidden="true"
                    />
                ) : (
                    <CheckCircle2
                        size={36}
                        className="text-[#70512f]"
                        aria-hidden="true"
                    />
                )}

                <h2 className="mt-5 font-serif text-2xl">
                    {duplicate
                        ? 'Already received.'
                        : 'Thank you.'}
                </h2>

                {duplicate ? (
                    <>
                        <p className="mt-4 text-sm leading-7 text-[#564b40]">
                            We have already received a withdrawal
                            notice for this order.
                            You do not need to submit another request.
                        </p>

                        <p className="mt-4 text-sm leading-7 text-[#564b40]">
                            Please refer to your original withdrawal
                            confirmation email. If you need to correct
                            your notice or have any questions,
                            please contact us.
                        </p>
                    </>
                ) : (
                    <>
                        <p className="mt-4 text-sm leading-7 text-[#564b40]">
                            We have received your withdrawal notice.
                            Please keep the reference below for
                            your records.
                        </p>

                        {reference && (
                            <>
                                <p className="mt-5 text-xs uppercase tracking-wider text-[#70512f]">
                                    Withdrawal reference
                                </p>

                                <p className="mt-2 break-all font-medium">
                                    {reference}
                                </p>
                            </>
                        )}

                        <p className="mt-5 text-sm leading-7 text-[#564b40]">
                            We will provide information about the
                            return and refund process where applicable.
                        </p>
                    </>
                )}

                <div className="mt-6 flex flex-wrap items-center gap-4">
                    <Link
                        href="/orders"
                        className="inline-flex min-h-11 items-center bg-[#70512f] px-6 text-sm font-semibold text-white transition-colors hover:bg-[#56402a]"
                    >
                        My Orders
                    </Link>

                    {duplicate && (
                        <Link
                            href="/contact"
                            className="inline-flex min-h-11 items-center text-sm font-medium text-[#70512f] underline underline-offset-4"
                        >
                            Contact us
                        </Link>
                    )}
                </div>
            </div>
        </OrderLayout>
    );
}
