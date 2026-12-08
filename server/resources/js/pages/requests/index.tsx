import { Head, Link, router, usePage } from '@inertiajs/react';
import { Check, X } from 'lucide-react';
import { useCallback, useEffect, useMemo, useState } from 'react';
import { OsMark, RequestBadge } from '@/components/gk/badges';
import { EmptyState, PageHeader } from '@/components/gk/page-header';
import { Segmented } from '@/components/gk/segmented';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { dateTime, durationLabel, scopeLabel, timeAgo } from '@/lib/format';
import { cn } from '@/lib/utils';
import { show as computerShow } from '@/routes/computers';
import { approve, index as requestsIndex, reject } from '@/routes/requests';
import type {
    ApprovalRequest,
    Auth,
    Duration,
    RequestStatus,
    Scope,
} from '@/types';

type Props = {
    status: RequestStatus;
    counts: Partial<Record<RequestStatus, number>>;
    requests: ApprovalRequest[];
};

const tabs: { value: RequestStatus; label: string }[] = [
    { value: 'pending', label: 'Pending' },
    { value: 'approved', label: 'Approved' },
    { value: 'rejected', label: 'Rejected' },
];

function Kbd({ children }: { children: string }) {
    return (
        <kbd className="inline-flex h-5 min-w-5 items-center justify-center rounded border bg-muted px-1 font-mono text-[10px] text-muted-foreground">
            {children}
        </kbd>
    );
}

function Detail({
    request,
    canApprove,
}: {
    request: ApprovalRequest;
    canApprove: boolean;
}) {
    const [scope, setScope] = useState<Scope>('computer');
    const [duration, setDuration] = useState<Duration>('always');
    const [note, setNote] = useState('');
    const [match, setMatch] = useState<'file' | 'publisher'>(
        request.publisher && request.catalog?.length ? 'publisher' : 'file',
    );
    const [processing, setProcessing] = useState(false);
    const pending = request.status === 'pending';

    const decide = useCallback(
        (decision: 'approve' | 'reject') => {
            if (!pending || !canApprove || processing) {
                return;
            }

            const route =
                decision === 'approve'
                    ? approve(request.id)
                    : reject(request.id);
            const data =
                decision === 'approve'
                    ? { scope, duration, note, match }
                    : { note };

            router.post(route.url, data, {
                preserveScroll: true,
                onStart: () => setProcessing(true),
                onFinish: () => setProcessing(false),
            });
        },
        [
            request.id,
            scope,
            duration,
            note,
            match,
            pending,
            canApprove,
            processing,
        ],
    );

    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            if (
                e.target instanceof HTMLInputElement ||
                e.metaKey ||
                e.ctrlKey ||
                e.altKey
            ) {
                return;
            }

            if (e.key === 'a') {
                decide('approve');
            }

            if (e.key === 'r') {
                decide('reject');
            }
        };

        window.addEventListener('keydown', onKey);

        return () => window.removeEventListener('keydown', onKey);
    }, [decide]);

    return (
        <div className="flex min-h-0 flex-col">
            <div className="space-y-1 border-b px-6 py-5">
                <div className="flex items-center gap-2">
                    <RequestBadge status={request.status} />
                    <span className="text-xs text-muted-foreground">
                        Requested {timeAgo(request.created_at).toLowerCase()}
                    </span>
                </div>
                <h2 className="text-lg font-semibold tracking-tight break-all">
                    {request.file_name}
                </h2>
                <p className="text-sm text-muted-foreground">
                    {request.username ?? 'Unknown user'} on{' '}
                    <Link
                        href={computerShow(request.computer.id)}
                        className="font-medium text-foreground underline-offset-4 hover:underline"
                    >
                        {request.computer.hostname}
                    </Link>{' '}
                    in {request.computer.group}
                </p>
            </div>

            <div className="flex-1 space-y-5 overflow-y-auto px-6 py-5">
                {request.reason && (
                    <blockquote className="rounded-md border-l-2 border-brand bg-brand-soft/50 px-4 py-3 text-sm">
                        {request.reason}
                    </blockquote>
                )}

                <dl className="grid grid-cols-[110px_minmax(0,1fr)] gap-x-4 gap-y-2.5 text-sm">
                    <dt className="text-muted-foreground">Publisher</dt>
                    <dd>
                        {request.publisher ?? (
                            <span className="text-deny">Unsigned</span>
                        )}
                        {request.catalog && request.catalog.length > 0 && (
                            <span className="mt-0.5 block text-xs text-muted-foreground">
                                Known publisher of{' '}
                                {request.catalog.slice(0, 3).join(', ')}
                                {request.catalog.length > 3 && ' and more'}
                            </span>
                        )}
                    </dd>
                    <dt className="text-muted-foreground">Path</dt>
                    <dd className="font-mono text-xs break-all">
                        {request.path}
                    </dd>
                    <dt className="text-muted-foreground">SHA-256</dt>
                    <dd className="font-mono text-xs break-all">
                        {request.sha256}
                    </dd>
                    <dt className="text-muted-foreground">Reputation</dt>
                    <dd>
                        <ReputationLine request={request} />
                    </dd>
                    {!pending && (
                        <>
                            <dt className="text-muted-foreground">Decision</dt>
                            <dd>
                                {request.status === 'approved' &&
                                request.decision_scope &&
                                request.decision_duration
                                    ? `${scopeLabel[request.decision_scope]}, ${durationLabel[request.decision_duration].toLowerCase()}`
                                    : 'Rejected'}{' '}
                                by {request.decided_by ?? 'someone'} on{' '}
                                {dateTime(request.decided_at)}
                            </dd>
                            {request.decision_note && (
                                <>
                                    <dt className="text-muted-foreground">
                                        Note
                                    </dt>
                                    <dd>{request.decision_note}</dd>
                                </>
                            )}
                        </>
                    )}
                </dl>

                {!request.publisher && pending && (
                    <p className="rounded-md bg-pending-soft px-3 py-2 text-xs text-pending">
                        This file is not signed by a known publisher. Check
                        where it came from before you approve it.
                    </p>
                )}
            </div>

            {pending && canApprove && (
                <div className="space-y-4 border-t bg-muted/30 px-6 py-5">
                    {request.publisher && (
                        <div className="space-y-1.5">
                            <Label className="text-xs text-muted-foreground">
                                Allow
                            </Label>
                            <Segmented
                                name="Allow"
                                value={match}
                                onChange={setMatch}
                                options={[
                                    { value: 'file', label: 'This exact file' },
                                    {
                                        value: 'publisher',
                                        label: 'All apps from this publisher',
                                    },
                                ]}
                            />
                        </div>
                    )}
                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="space-y-1.5">
                            <Label className="text-xs text-muted-foreground">
                                Allow on
                            </Label>
                            <Segmented
                                name="Allow on"
                                value={scope}
                                onChange={setScope}
                                options={(
                                    ['computer', 'group', 'global'] as Scope[]
                                ).map((v) => ({
                                    value: v,
                                    label: scopeLabel[v],
                                }))}
                            />
                        </div>
                        <div className="space-y-1.5">
                            <Label className="text-xs text-muted-foreground">
                                For
                            </Label>
                            <Segmented
                                name="For"
                                value={duration}
                                onChange={setDuration}
                                options={(
                                    ['1h', '1d', '7d', 'always'] as Duration[]
                                ).map((v) => ({
                                    value: v,
                                    label: durationLabel[v],
                                }))}
                            />
                        </div>
                    </div>
                    <div className="space-y-1.5">
                        <Label
                            htmlFor="note"
                            className="text-xs text-muted-foreground"
                        >
                            Note to {request.username ?? 'the user'} (optional)
                        </Label>
                        <Input
                            id="note"
                            value={note}
                            onChange={(e) => setNote(e.target.value)}
                            maxLength={255}
                            placeholder="Shown in the notification on their computer"
                        />
                    </div>
                    <div className="flex items-center gap-2">
                        <Button
                            onClick={() => decide('approve')}
                            disabled={processing}
                            className="bg-allow text-background hover:bg-allow/90"
                        >
                            <Check /> Approve <Kbd>A</Kbd>
                        </Button>
                        <Button
                            variant="outline"
                            onClick={() => decide('reject')}
                            disabled={processing}
                        >
                            <X /> Reject <Kbd>R</Kbd>
                        </Button>
                    </div>
                </div>
            )}
        </div>
    );
}

function ReputationLine({ request }: { request: ApprovalRequest }) {
    const r = request.reputation;
    const link = (
        <a
            href={`https://www.virustotal.com/gui/file/${request.sha256}`}
            target="_blank"
            rel="noreferrer"
            className="text-muted-foreground underline-offset-4 hover:text-foreground hover:underline"
        >
            {r ? 'Details' : 'Look up on VirusTotal'}
        </a>
    );

    if (!r) {
        return link;
    }

    const flagged = r.malicious + r.suspicious;
    const text = !r.found
        ? 'Not known to VirusTotal'
        : flagged > 0
          ? `${flagged} of ${r.engines} engines flag it${r.label ? ` (${r.label})` : ''}`
          : `Clean on ${r.engines} engines`;

    return (
        <span className="flex flex-wrap items-center gap-x-2">
            <span
                className={
                    flagged > 0
                        ? 'font-medium text-deny'
                        : r.found
                          ? 'text-allow'
                          : ''
                }
            >
                {text}
            </span>
            {link}
        </span>
    );
}

export default function Requests({ status, counts, requests }: Props) {
    const { auth } = usePage<{ auth: Auth }>().props;
    const initial = Number(
        new URLSearchParams(
            typeof window !== 'undefined' ? window.location.search : '',
        ).get('selected'),
    );
    const [selectedId, setSelectedId] = useState<number | null>(
        requests.find((r) => r.id === initial)?.id ?? requests[0]?.id ?? null,
    );
    const selected = useMemo(
        () => requests.find((r) => r.id === selectedId) ?? requests[0] ?? null,
        [requests, selectedId],
    );

    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            if (e.target instanceof HTMLInputElement || !selected) {
                return;
            }

            const index = requests.findIndex((r) => r.id === selected.id);

            if (e.key === 'j' || e.key === 'ArrowDown') {
                setSelectedId(
                    requests[Math.min(index + 1, requests.length - 1)]?.id ??
                        null,
                );
                e.preventDefault();
            }

            if (e.key === 'k' || e.key === 'ArrowUp') {
                setSelectedId(requests[Math.max(index - 1, 0)]?.id ?? null);
                e.preventDefault();
            }
        };

        window.addEventListener('keydown', onKey);

        return () => window.removeEventListener('keydown', onKey);
    }, [requests, selected]);

    return (
        <>
            <Head title="Requests" />
            <PageHeader
                title="Requests"
                description="Workers ask for software here when Gatekin blocks it. Approving creates an allow rule with the scope and duration you pick."
                actions={
                    <div className="hidden items-center gap-1.5 text-xs text-muted-foreground lg:flex">
                        <Kbd>J</Kbd>
                        <Kbd>K</Kbd> move <span className="mx-1">·</span>
                        <Kbd>A</Kbd> approve <span className="mx-1">·</span>
                        <Kbd>R</Kbd> reject
                    </div>
                }
            />

            <div className="flex gap-1 border-b px-6">
                {tabs.map((tab) => (
                    <Link
                        key={tab.value}
                        href={requestsIndex({ query: { status: tab.value } })}
                        className={cn(
                            '-mb-px flex items-center gap-2 border-b-2 px-3 py-2.5 text-sm font-medium transition-colors',
                            status === tab.value
                                ? 'border-foreground text-foreground'
                                : 'border-transparent text-muted-foreground hover:text-foreground',
                        )}
                    >
                        {tab.label}
                        <span className="tabular rounded-full bg-muted px-1.5 text-[11px] text-muted-foreground">
                            {counts[tab.value] ?? 0}
                        </span>
                    </Link>
                ))}
            </div>

            {requests.length === 0 ? (
                <EmptyState
                    title={
                        status === 'pending'
                            ? 'No one is waiting'
                            : `No ${status} requests`
                    }
                    description={
                        status === 'pending'
                            ? 'When a worker asks for blocked software, the request lands here and you get a notification.'
                            : undefined
                    }
                />
            ) : (
                <div className="grid md:h-[calc(100dvh-15rem)] md:min-h-[480px] md:grid-cols-[minmax(260px,360px)_minmax(0,1fr)]">
                    <ul
                        className="divide-y overflow-y-auto border-b md:border-r md:border-b-0"
                        role="listbox"
                        aria-label="Requests"
                    >
                        {requests.map((r) => (
                            <li
                                key={r.id}
                                role="option"
                                aria-selected={selected?.id === r.id}
                            >
                                <button
                                    type="button"
                                    onClick={() => setSelectedId(r.id)}
                                    className={cn(
                                        'flex w-full items-start gap-3 px-4 py-3 text-left transition-colors hover:bg-accent/40',
                                        selected?.id === r.id &&
                                            'bg-accent/70 hover:bg-accent/70',
                                    )}
                                >
                                    <OsMark os={r.computer.os} />
                                    <div className="min-w-0 flex-1">
                                        <p className="truncate text-sm font-medium">
                                            {r.file_name}
                                        </p>
                                        <p className="truncate text-xs text-muted-foreground">
                                            {r.username ?? 'Unknown'} ·{' '}
                                            {r.computer.hostname}
                                        </p>
                                    </div>
                                    <span className="shrink-0 pt-0.5 text-[11px] text-muted-foreground">
                                        {timeAgo(r.decided_at ?? r.created_at)}
                                    </span>
                                </button>
                            </li>
                        ))}
                    </ul>
                    {selected && (
                        <Detail
                            key={selected.id}
                            request={selected}
                            canApprove={auth.can.approve}
                        />
                    )}
                </div>
            )}
        </>
    );
}

Requests.layout = {
    breadcrumbs: [{ title: 'Requests', href: requestsIndex() }],
};
