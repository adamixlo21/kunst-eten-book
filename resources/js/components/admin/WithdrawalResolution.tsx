import { Link, useForm } from '@inertiajs/react';
import { ShieldAlert, CheckCircle2 } from 'lucide-react';

type DuplicateCandidate = {
    id: number;
    reference: string;
    status: string;
};

type Withdrawal = {
    id: number;
    status: string;
    resolution_reason: string | null;
    resolved_at: string | null;

    duplicate_of: DuplicateCandidate | null;

    resolved_by: {
        id: number;
        name: string;
    } | null;
};

type Props = {
    withdrawal: Withdrawal;
    candidates: DuplicateCandidate[];
    canResolve: boolean;
};

type ResolutionForm = {
    resolution: 'duplicate' | 'invalid';
    duplicate_of_id: string;
    resolution_reason: string;
    confirmed: boolean;
};

const inputClass =
    'mt-2 min-h-12 w-full border border-[#70512f]/25 bg-white px-4 py-3 text-sm focus:outline-2 focus:outline-[#70512f] disabled:opacity-50';

function ErrorMessage({
                          message,
                      }: {
    message?: string;
}) {
    return message ? (
        <p role="alert" className="mt-2 text-sm text-red-700">
            {message}
        </p>
    ) : null;
}

export default function WithdrawalResolution({
                                                 withdrawal,
                                                 candidates,
                                                 canResolve,
                                             }: Props) {
    const form = useForm<ResolutionForm>({
        resolution: candidates.length > 0
            ? 'duplicate'
            : 'invalid',

        duplicate_of_id: candidates.length === 1
            ? String(candidates[0].id)
            : '',

        resolution_reason: '',
        confirmed: false,
    });

    const isResolved = [
        'duplicate',
        'invalid',
    ].includes(withdrawal.status);

    const canSubmit =
        canResolve
        && form.data.confirmed
        && form.data.resolution_reason.trim().length >= 10
        && (
            form.data.resolution !== 'duplicate'
            || Boolean(form.data.duplicate_of_id)
        )
        && !form.processing;

    if (!isResolved && !canResolve) {
        return null;
    }

    return (
        <section className="border border-[#70512f]/20 bg-white p-6">
            <h2 className="border-b border-[#70512f]/15 pb-5 font-serif text-2xl">
                Withdrawal Review
            </h2>

            {isResolved ? (
                <div className="mt-6 space-y-5">

                    {/* Resolution status */}
                    <div className="flex items-start gap-3 bg-[#eee7dc] p-4">
                        <CheckCircle2
                            size={21}
                            className="mt-1 shrink-0 text-[#70512f]"
                            aria-hidden="true"
                        />

                        <div>
                            <p className="text-sm font-semibold">
                                {withdrawal.status === 'duplicate'
                                    ? 'Duplicate withdrawal'
                                    : 'Invalid withdrawal'}
                            </p>

                            <p className="mt-2 text-sm leading-6 text-[#746b61]">
                                This notice has been resolved.
                                The original record has been preserved.
                            </p>
                        </div>
                    </div>

                    {/* Original withdrawal */}
                    {withdrawal.duplicate_of && (
                        <div>
                            <p className="text-xs text-[#746b61]">
                                Original withdrawal
                            </p>

                            <Link
                                href={`/admin/withdrawals/${withdrawal.duplicate_of.id}`}
                                className="mt-2 inline-flex min-h-10 items-center text-sm font-semibold text-[#70512f] underline underline-offset-4"
                            >
                                {withdrawal.duplicate_of.reference}
                            </Link>
                        </div>
                    )}

                    {/* Resolution reason */}
                    <div>
                        <p className="text-xs text-[#746b61]">
                            Resolution reason
                        </p>

                        <p className="mt-2 whitespace-pre-wrap break-words text-sm leading-7">
                            {withdrawal.resolution_reason
                                ?? 'Not recorded'}
                        </p>
                    </div>

                    {/* Administrator */}
                    <div>
                        <p className="text-xs text-[#746b61]">
                            Resolved by
                        </p>

                        <p className="mt-2 text-sm font-medium">
                            {withdrawal.resolved_by?.name
                                ?? 'Administrator'}
                        </p>
                    </div>

                    {/* Resolution date */}
                    {withdrawal.resolved_at && (
                        <div>
                            <p className="text-xs text-[#746b61]">
                                Resolution date
                            </p>

                            <p className="mt-2 text-sm font-medium">
                                {new Date(
                                    withdrawal.resolved_at,
                                ).toLocaleString('en-GB')}
                            </p>
                        </div>
                    )}
                </div>
            ) : (
                <form
                    className="mt-6 space-y-5"
                    onSubmit={(event) => {
                        event.preventDefault();

                        if (!canSubmit) {
                            return;
                        }

                        form.patch(
                            `/admin/withdrawals/${withdrawal.id}/resolve`,
                            {
                                preserveScroll: true,

                                onSuccess: () => form.reset(),
                            },
                        );
                    }}
                >

                    {/* Warning */}
                    <div className="flex items-start gap-3 border border-amber-200 bg-amber-50 p-4 text-amber-900">
                        <ShieldAlert
                            size={20}
                            className="mt-1 shrink-0"
                            aria-hidden="true"
                        />

                        <p className="text-sm leading-6">
                            Review the customer's notice before
                            resolving it. Do not mark legitimate
                            withdrawal requests as invalid.
                        </p>
                    </div>

                    {/* Resolution type */}
                    <div>
                        <label
                            htmlFor="resolution"
                            className="text-sm font-medium"
                        >
                            Resolution
                        </label>

                        <select
                            id="resolution"
                            value={form.data.resolution}
                            disabled={form.processing}
                            onChange={(event) => {
                                const resolution =
                                    event.target.value as
                                        ResolutionForm['resolution'];

                                form.setData({
                                    ...form.data,

                                    resolution,

                                    duplicate_of_id:
                                        resolution === 'invalid'
                                            ? ''
                                            : candidates.length === 1
                                                ? String(candidates[0].id)
                                                : '',

                                    confirmed: false,
                                });
                            }}
                            className={inputClass}
                        >
                            <option
                                value="duplicate"
                                disabled={candidates.length === 0}
                            >
                                Mark as duplicate
                            </option>

                            <option value="invalid">
                                Mark as invalid
                            </option>
                        </select>

                        <ErrorMessage
                            message={form.errors.resolution}
                        />
                    </div>

                    {/* Original withdrawal selector */}
                    {form.data.resolution === 'duplicate' && (
                        <div>
                            <label
                                htmlFor="original-withdrawal"
                                className="text-sm font-medium"
                            >
                                Original withdrawal
                            </label>

                            <select
                                id="original-withdrawal"
                                required
                                disabled={form.processing}
                                value={form.data.duplicate_of_id}
                                onChange={(event) =>
                                    form.setData(
                                        'duplicate_of_id',
                                        event.target.value,
                                    )
                                }
                                className={inputClass}
                            >
                                <option value="">
                                    Select original withdrawal
                                </option>

                                {candidates.map((candidate) => (
                                    <option
                                        key={candidate.id}
                                        value={candidate.id}
                                    >
                                        {candidate.reference}
                                        {' — '}
                                        {candidate.status.replaceAll('_', ' ')}
                                    </option>
                                ))}
                            </select>

                            <ErrorMessage
                                message={form.errors.duplicate_of_id}
                            />
                        </div>
                    )}

                    {/* Administrator reason */}
                    <div>
                        <label
                            htmlFor="resolution-reason"
                            className="text-sm font-medium"
                        >
                            Administrator reason
                        </label>

                        <textarea
                            id="resolution-reason"
                            required
                            minLength={10}
                            maxLength={2000}
                            rows={4}
                            disabled={form.processing}
                            value={form.data.resolution_reason}
                            onChange={(event) =>
                                form.setData(
                                    'resolution_reason',
                                    event.target.value,
                                )
                            }
                            placeholder="Explain why this notice is being resolved..."
                            className={inputClass}
                        />

                        <ErrorMessage
                            message={form.errors.resolution_reason}
                        />
                    </div>

                    {/* Confirmation */}
                    <label className="flex items-start gap-3">
                        <input
                            type="checkbox"
                            checked={form.data.confirmed}
                            disabled={form.processing}
                            onChange={(event) =>
                                form.setData(
                                    'confirmed',
                                    event.target.checked,
                                )
                            }
                            className="mt-1 h-4 w-4 accent-[#70512f]"
                        />

                        <span className="text-sm leading-6">
                            I have reviewed this notice and confirm
                            that this resolution is correct.
                        </span>
                    </label>

                    <ErrorMessage
                        message={form.errors.confirmed}
                    />

                    {/* Submit */}
                    <button
                        type="submit"
                        disabled={!canSubmit}
                        className="min-h-12 w-full bg-[#25221f] px-5 py-3 text-sm font-semibold text-white transition-colors hover:bg-[#70512f] disabled:cursor-not-allowed disabled:opacity-40"
                    >
                        {form.processing
                            ? 'Resolving...'
                            : 'Resolve withdrawal'}
                    </button>
                </form>
            )}
        </section>
    );
}
