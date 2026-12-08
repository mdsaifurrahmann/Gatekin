import { Link } from '@inertiajs/react';
import { ActionBadge } from '@/components/gk/badges';
import { dateTime, fileName, shortHash } from '@/lib/format';
import { show as computerShow } from '@/routes/computers';
import type { AgentEvent } from '@/types';

export function EventTable({
    events,
    showComputer = true,
}: {
    events: AgentEvent[];
    showComputer?: boolean;
}) {
    return (
        <div className="overflow-x-auto">
            <table className="w-full min-w-[720px] text-sm">
                <thead>
                    <tr className="border-b text-left text-xs text-muted-foreground">
                        <th className="px-4 py-2.5 font-medium">When</th>
                        {showComputer && (
                            <th className="px-3 py-2.5 font-medium">
                                Computer
                            </th>
                        )}
                        <th className="px-3 py-2.5 font-medium">Event</th>
                        <th className="px-3 py-2.5 font-medium">File</th>
                        <th className="px-3 py-2.5 font-medium">User</th>
                        <th className="px-4 py-2.5 text-right font-medium">
                            Result
                        </th>
                    </tr>
                </thead>
                <tbody className="divide-y">
                    {events.map((e) => (
                        <tr key={e.id} className="align-top">
                            <td className="tabular px-4 py-2.5 whitespace-nowrap text-muted-foreground">
                                {dateTime(e.occurred_at)}
                            </td>
                            {showComputer && (
                                <td className="px-3 py-2.5 whitespace-nowrap">
                                    {e.computer && (
                                        <Link
                                            href={computerShow(e.computer.id)}
                                            className="font-medium hover:underline"
                                        >
                                            {e.computer.hostname}
                                        </Link>
                                    )}
                                </td>
                            )}
                            <td className="px-3 py-2.5 font-mono text-xs whitespace-nowrap text-muted-foreground">
                                {e.type}
                            </td>
                            <td
                                className="w-full max-w-0 px-3 py-2.5"
                                title={e.path ?? undefined}
                            >
                                <p className="truncate font-medium">
                                    {fileName(e.path) || '-'}
                                </p>
                                <p className="truncate text-xs text-muted-foreground">
                                    {e.publisher ??
                                        (e.sha256 ? (
                                            <span className="font-mono">
                                                {shortHash(e.sha256)}
                                            </span>
                                        ) : null)}
                                </p>
                            </td>
                            <td className="px-3 py-2.5 whitespace-nowrap text-muted-foreground">
                                {e.username ?? '-'}
                            </td>
                            <td className="px-4 py-2.5 text-right">
                                <ActionBadge action={e.action} />
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
