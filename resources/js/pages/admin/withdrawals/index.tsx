import { Head, Link, router } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';

import {
    ArrowUpRight,
    Search,
    RotateCcw,
} from 'lucide-react';

type Withdrawal = {
    id: number;
    reference: string;
    order_id: number | null;
    order_number: string;
    name: string;
    email: string;
    status: string;
    verified_at: string | null;
    submitted_at: string;
};

type Props = {
    withdrawals: {
        data: Withdrawal[];
        total: number;

        links: {
            url: string | null;
            label: string;
            active: boolean;
        }[];
    };

    filters: {
        search: string;
        status: string;
    };

    stats: Record<string, number>;
};

const statuses = [
    {
        value: 'submitted',
        label: 'Submitted',
    },
    {
        value: 'awaiting_return',
        label: 'Awaiting return',
    },
    {
        value: 'return_received',
        label: 'Return received',
    },
    {
        value: 'refund_pending',
        label: 'Refund pending',
    },
    {
        value: 'closed',
        label: 'Closed',
    },
    {
        value: 'duplicate',
        label: 'Duplicate',
    },
    {
        value: 'invalid',
        label: 'Invalid',
    },
];

function formatStatus(status: string) {
    return statuses.find(
            (item) => item.value === status,
        )?.label
        ?? status
            .replaceAll('_', ' ')
            .replace(
                /^./,
                (character) => character.toUpperCase(),
            );
}

function isResolved(status: string) {
    return ['duplicate', 'invalid'].includes(status);
}

function getStatusClass(status: string) {
    switch (status) {
        case 'closed':
            return 'bg-emerald-50 text-emerald-800';

        case 'duplicate':
        case 'invalid':
            return 'bg-stone-200 text-stone-700';

        case 'refund_pending':
            return 'bg-amber-50 text-amber-800';

        default:
            return 'bg-[#eee7dc] text-[#70512f]';
    }
}

export default function WithdrawalsIndex({
                                             withdrawals,
                                             filters,
                                             stats,
                                         }: Props) {
    const [search, setSearch] = useState(filters.search);

    const [status, setStatus] = useState(filters.status);

    function submit(
        event: FormEvent<HTMLFormElement>,
    ) {
        event.preventDefault();

        router.get(
            '/admin/withdrawals',
            {
                search,
                status,
            },
            {
                preserveScroll: true,
                preserveState: true,
                replace: true,
            },
        );
    }

    return (
        <>
            <Head title="Withdrawals | Admin" />

            <main className="min-h-screen bg-[#f7f3ec] p-5 text-[#25221f] sm:p-8 lg:p-10">
                <div className="mx-auto max-w-7xl">

                    {/* HEADING */}
                    <header className="mb-8 border-b border-[#70512f]/20 pb-8">
                        <p className="text-xs font-semibold uppercase tracking-[0.15em] text-[#70512f]">
                            Administration / Customer Care
                        </p>

                        <h1 className="mt-4 font-serif text-4xl font-light sm:text-5xl">
                            Withdrawals.
                        </h1>

                        <p className="mt-3 text-sm text-[#746b61]">
                            Manage customer withdrawals,
                            returns and refunds.
                        </p>
                    </header>

                    {/* STATISTICS */}
                    <div className="mb-8 grid grid-cols-2 gap-3 md:grid-cols-4 xl:grid-cols-7">
                        {statuses.map((item) => (
                            <Link
                                key={item.value}
                                href="/admin/withdrawals"
                                data={{
                                    search,
                                    status: item.value,
                                }}
                                className={`border p-5 transition-colors hover:bg-[#eee7dc] ${
                                    filters.status === item.value
                                        ? 'border-[#70512f] bg-[#eee7dc]'
                                        : 'border-[#70512f]/20 bg-white'
                                }`}
                            >
                                <p className="text-xs text-[#746b61]">
                                    {item.label}
                                </p>

                                <p className="mt-3 font-serif text-3xl">
                                    {stats[item.value] ?? 0}
                                </p>
                            </Link>
                        ))}
                    </div>

                    {/* SEARCH AND FILTERS */}
                    <form
                        onSubmit={submit}
                        className="mb-6 flex flex-col gap-3 sm:flex-row"
                    >
                        <div className="relative flex-1">
                            <Search
                                size={18}
                                className="absolute left-4 top-4 text-[#70512f]"
                                aria-hidden="true"
                            />

                            <input
                                type="search"
                                aria-label="Search withdrawals"
                                placeholder="Search name, email or reference..."
                                value={search}
                                onChange={(event) =>
                                    setSearch(
                                        event.target.value,
                                    )
                                }
                                className="min-h-12 w-full border border-[#70512f]/25 bg-white py-3 pl-11 pr-4 text-sm"
                            />
                        </div>

                        <select
                            aria-label="Withdrawal status"
                            value={status}
                            onChange={(event) =>
                                setStatus(
                                    event.target.value,
                                )
                            }
                            className="min-h-12 border border-[#70512f]/25 bg-white px-4 text-sm"
                        >
                            <option value="">
                                All statuses
                            </option>

                            {statuses.map((item) => (
                                <option
                                    key={item.value}
                                    value={item.value}
                                >
                                    {item.label}
                                </option>
                            ))}
                        </select>

                        <button
                            type="submit"
                            className="min-h-12 bg-[#25221f] px-6 text-sm font-semibold text-white transition-colors hover:bg-[#70512f]"
                        >
                            Filter
                        </button>

                        <Link
                            href="/admin/withdrawals"
                            className="inline-flex min-h-12 items-center justify-center px-4 text-sm text-[#70512f]"
                        >
                            Clear
                        </Link>
                    </form>

                    {/* WITHDRAWALS LIST */}
                    {withdrawals.data.length === 0 ? (
                        <div className="border border-[#70512f]/20 bg-white p-12 text-center">
                            <RotateCcw
                                size={30}
                                className="mx-auto text-[#70512f]"
                                aria-hidden="true"
                            />

                            <h2 className="mt-5 font-serif text-2xl">
                                No withdrawals found.
                            </h2>

                            <p className="mt-3 text-sm text-[#746b61]">
                                Customer withdrawal notices
                                will appear here.
                            </p>
                        </div>
                    ) : (
                        <div className="overflow-x-auto border border-[#70512f]/20 bg-white">
                            <table className="w-full min-w-[750px] text-left text-sm">
                                <thead className="bg-[#eee7dc] text-xs text-[#746b61]">
                                <tr>
                                    <th
                                        scope="col"
                                        className="p-5"
                                    >
                                        Reference
                                    </th>

                                    <th
                                        scope="col"
                                        className="p-5"
                                    >
                                        Customer
                                    </th>

                                    <th
                                        scope="col"
                                        className="p-5"
                                    >
                                        Order
                                    </th>

                                    <th
                                        scope="col"
                                        className="p-5"
                                    >
                                        Status
                                    </th>

                                    <th
                                        scope="col"
                                        className="p-5"
                                    >
                                        Submitted
                                    </th>

                                    <th
                                        scope="col"
                                        className="p-5"
                                    >
                                        Action
                                    </th>
                                </tr>
                                </thead>

                                <tbody>
                                {withdrawals.data.map((item) => {
                                    const resolved = isResolved(
                                        item.status,
                                    );

                                    const needsVerification =
                                        !item.verified_at
                                        && !resolved
                                        && item.status !== 'closed';

                                    return (
                                        <tr
                                            key={item.id}
                                            className="border-t border-[#70512f]/15 hover:bg-[#faf8f4]"
                                        >
                                            {/* REFERENCE */}
                                            <td className="p-5 font-medium">
                                                {item.reference}
                                            </td>

                                            {/* CUSTOMER */}
                                            <td className="p-5">
                                                <p>
                                                    {item.name}
                                                </p>

                                                <p className="mt-1 text-xs text-[#746b61]">
                                                    {item.email}
                                                </p>
                                            </td>

                                            {/* ORDER */}
                                            <td className="p-5">
                                                {item.order_id ? (
                                                    <Link
                                                        href={`/admin/orders/${item.order_id}`}
                                                        className="text-[#70512f] underline"
                                                    >
                                                        #{item.order_id}
                                                    </Link>
                                                ) : (
                                                    <div>
                                                            <span className="text-amber-800">
                                                                Unmatched
                                                            </span>

                                                        <p className="mt-1 text-xs text-[#746b61]">
                                                            Reference:{' '}
                                                            {item.order_number}
                                                        </p>
                                                    </div>
                                                )}
                                            </td>

                                            {/* STATUS */}
                                            <td className="p-5">
                                                    <span
                                                        className={`inline-block px-3 py-2 text-xs font-medium ${getStatusClass(
                                                            item.status,
                                                        )}`}
                                                    >
                                                        {formatStatus(
                                                            item.status,
                                                        )}
                                                    </span>

                                                {needsVerification && (
                                                    <p className="mt-2 text-xs text-amber-800">
                                                        Needs verification
                                                    </p>
                                                )}

                                                {resolved && (
                                                    <p className="mt-2 text-xs text-[#746b61]">
                                                        Resolved
                                                    </p>
                                                )}
                                            </td>

                                            {/* SUBMITTED DATE */}
                                            <td className="p-5">
                                                {new Date(
                                                    item.submitted_at,
                                                ).toLocaleDateString(
                                                    'en-GB',
                                                )}
                                            </td>

                                            {/* ACTION */}
                                            <td className="p-5">
                                                <Link
                                                    href={`/admin/withdrawals/${item.id}`}
                                                    className="inline-flex items-center gap-2 font-semibold text-[#70512f]"
                                                >
                                                    View

                                                    <ArrowUpRight
                                                        size={16}
                                                        aria-hidden="true"
                                                    />
                                                </Link>
                                            </td>
                                        </tr>
                                    );
                                })}
                                </tbody>
                            </table>
                        </div>
                    )}

                    {/* PAGINATION */}
                    <div className="mt-6 flex flex-wrap items-center justify-between gap-4">
                        <p className="text-sm text-[#746b61]">
                            {withdrawals.total}{' '}

                            {withdrawals.total === 1
                                ? 'withdrawal'
                                : 'withdrawals'}
                        </p>

                        <div className="flex flex-wrap gap-2">
                            {withdrawals.links.map(
                                (link, index) => {
                                    const label = link.label
                                        .replace('&laquo;', '←')
                                        .replace('&raquo;', '→');

                                    return link.url ? (
                                        <Link
                                            key={index}
                                            href={link.url}
                                            aria-current={
                                                link.active
                                                    ? 'page'
                                                    : undefined
                                            }
                                            className={`border px-4 py-3 text-xs ${
                                                link.active
                                                    ? 'border-[#70512f] bg-[#70512f] text-white'
                                                    : 'border-[#70512f]/20 bg-white'
                                            }`}
                                        >
                                            {label}
                                        </Link>
                                    ) : (
                                        <span
                                            key={index}
                                            className="px-4 py-3 text-xs opacity-40"
                                        >
                                            {label}
                                        </span>
                                    );
                                },
                            )}
                        </div>
                    </div>
                </div>
            </main>
        </>
    );
}
