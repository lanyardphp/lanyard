import { Head, Link, usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';
import ActivityController from '@/actions/App/Http/Controllers/Admin/ActivityController';
import { until } from '@/components/admin-roles';
import InputError from '@/components/input-error';
import { Chip, Chips } from '@/components/link-tabs';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import WireStrip, { type WireLine } from '@/components/wire-strip';
import { Panel, when } from '@/components/console';
import { activity } from '@/routes/admin';

type Kind = 'all' | 'sign-ins' | 'access' | 'logout' | 'signals' | 'agents';

type Line = {
    id: number;
    at: string;
    /** The chip it's under, or what it's about ("app", "admin"). */
    key: string;
    /** What happened, to whom, where, and who did it. */
    text: string;
    /** A sign-in, delivery, signal, consent or approval: the only green. */
    wentWell: boolean;
};

type Sent = {
    app: string;
    status: 'enabled' | 'paused' | 'disabled';
    deliveredAt: string | null;
    queued: number;
    failed: number;
    /** The first queued signal's last answer, once it was tried. */
    lastAnswer: number | null;
    triedAt: string | null;
    nextTryAt: string | null;
};

type Received = {
    issuer: string;
    /** The app a sender is bound to; null for a security vendor. */
    app: string | null;
    events: string[];
    receivedAt: string | null;
};

type Props = {
    kind: Kind;
    lines: Line[];
    /** Where the next, older page starts; null on the last. */
    before: number | null;
    sent: Sent[];
    received: Received[];
    canExport: boolean;
    csrfToken: string | null;
    errors: Record<string, string>;
};

const KINDS: { kind: Kind; label: string; none: string }[] = [
    { kind: 'all', label: 'All', none: 'Nothing recorded yet.' },
    {
        kind: 'sign-ins',
        label: 'Sign-ins',
        none: 'Nobody signed in to an app yet.',
    },
    { kind: 'access', label: 'Access', none: 'No access changed yet.' },
    { kind: 'logout', label: 'Logout', none: 'No logout tokens sent yet.' },
    { kind: 'signals', label: 'Signals', none: 'No signals or streams yet.' },
    { kind: 'agents', label: 'Agents', none: 'No agent did anything yet.' },
];

/** "Thu 27 Nov": the day something happened, in the viewer's zone. */
function day(at: string): string {
    return new Date(at).toLocaleDateString([], {
        weekday: 'short',
        day: 'numeric',
        month: 'short',
    });
}

/** One line a row, with a quiet line where a day ends. */
function wire(lines: Line[]): WireLine[] {
    let current = lines.length > 0 ? day(lines[0].at) : '';

    return lines.flatMap((line) => {
        const lineDay = day(line.at);
        const row: WireLine = {
            at: until(line.at),
            key: line.key,
            text: line.text,
            tone: line.wentWell ? 'ok' : undefined,
        };

        if (lineDay === current) {
            return [row];
        }

        current = lineDay;

        return [{ at: '', key: '·', text: lineDay, tone: 'quiet' }, row];
    });
}

const plural = (count: number, one: string) =>
    `${count} ${one}${count === 1 ? '' : 's'}`;

/**
 * The audit log as it happened, newest first: a chip per kind of row, one
 * line a row in the wire strip, and beside it the signals sent on each
 * app's stream and the senders signals come from. An owner exports every
 * row the chip reads.
 */
export default function Activity() {
    const {
        kind,
        lines,
        before,
        sent,
        received,
        canExport,
        csrfToken,
        errors,
    } = usePage<Props>().props;
    const current = KINDS.find((item) => item.kind === kind) ?? KINDS[0];
    const query = kind === 'all' ? {} : { kind };

    return (
        <>
            <Head title="Activity" />
            <div className="flex flex-wrap items-end justify-between gap-4">
                <div className="flex flex-col gap-1.5">
                    <h1 className="text-[34px] leading-[1.08]">Activity</h1>
                    <p className="max-w-[64ch] text-[15px] text-muted-foreground">
                        What changed, who signed in where and what went to and
                        from other services, newest first.
                    </p>
                </div>
                {canExport && csrfToken && (
                    <form
                        {...ActivityController.export.form()}
                        aria-label="Export"
                        className="flex flex-wrap items-center gap-2"
                    >
                        <input type="hidden" name="_token" value={csrfToken} />
                        {kind !== 'all' && (
                            <input type="hidden" name="kind" value={kind} />
                        )}
                        <Button
                            variant="outline"
                            type="submit"
                            name="format"
                            value="csv"
                        >
                            Export CSV
                        </Button>
                        <Button
                            variant="outline"
                            type="submit"
                            name="format"
                            value="jsonl"
                        >
                            Export JSON Lines
                        </Button>
                    </form>
                )}
            </div>

            <Chips aria-label="Filter activity">
                {KINDS.map((item) => (
                    <Chip
                        key={item.kind}
                        href={activity(
                            item.kind === 'all'
                                ? undefined
                                : { query: { kind: item.kind } },
                        )}
                        current={kind === item.kind}
                    >
                        {item.label}
                    </Chip>
                ))}
            </Chips>

            <InputError message={errors.format ?? errors.kind} />

            <div className="grid items-start gap-5 xl:grid-cols-[minmax(0,2fr)_minmax(300px,1fr)]">
                <div className="flex min-w-0 flex-col gap-3">
                    {lines.length === 0 ? (
                        <p className="rounded-card border border-line bg-paper px-5 py-8 text-center text-sm text-soft">
                            {current.none}
                        </p>
                    ) : (
                        <WireStrip
                            label="Activity, newest first"
                            caption="As it happened · newest first"
                            time={day(lines[0].at)}
                            lines={wire(lines)}
                        />
                    )}
                    {before !== null && (
                        <Link
                            href={activity({ query: { ...query, before } })}
                            className="self-start text-[13.5px] text-link underline-offset-3 hover:underline"
                        >
                            Older →
                        </Link>
                    )}
                </div>

                <div className="flex min-w-0 flex-col gap-5">
                    <SignalsSent sent={sent} />
                    <SignalsReceived received={received} />
                </div>
            </div>
        </>
    );
}

function List({ children }: { children: ReactNode }) {
    return (
        <ul className="rounded-[10px] border border-line bg-paper text-[13.5px] text-soft">
            {children}
        </ul>
    );
}

function Item({
    title,
    note,
    tag,
    on,
}: {
    title: string;
    note?: string | null;
    tag: string;
    on: boolean;
}) {
    return (
        <li className="flex items-start justify-between gap-3 border-b border-hairline px-3.5 py-2.5 last:border-b-0">
            <span className="flex min-w-0 flex-col gap-0.5">
                <b className="font-semibold wrap-anywhere text-ink">{title}</b>
                {note && (
                    <span className="text-[12.5px] text-muted-foreground">
                        {note}
                    </span>
                )}
            </span>
            <Badge variant={on ? 'default' : 'outline'}>{tag}</Badge>
        </li>
    );
}

/** The tag and note for a stream: how its signals are going. */
function stream(stream: Sent): {
    tag: string;
    note: string | null;
    on: boolean;
} {
    const failed =
        stream.failed > 0 ? `${stream.failed} failed every attempt` : null;

    if (stream.status !== 'enabled') {
        return {
            tag: stream.status === 'paused' ? 'Paused' : 'Disabled',
            note: failed,
            on: false,
        };
    }

    if (stream.queued > 0) {
        const tried = stream.triedAt
            ? [
                  `Answered ${stream.lastAnswer ?? 'nothing'} at ${until(stream.triedAt)}`,
                  stream.nextTryAt && `next try ${until(stream.nextTryAt)}`,
              ]
            : [];

        return {
            tag: stream.triedAt
                ? `Retrying, ${stream.queued} queued`
                : `${stream.queued} queued`,
            note: [...tried, failed].filter(Boolean).join(' · ') || null,
            on: false,
        };
    }

    return stream.deliveredAt
        ? {
              tag: `Delivered ${when(stream.deliveredAt)}`,
              note: failed,
              on: true,
          }
        : { tag: 'None lately', note: failed, on: false };
}

function SignalsSent({ sent }: { sent: Sent[] }) {
    return (
        <Panel
            title="Signals sent"
            aside={
                <span className="text-[13px] text-muted-foreground">
                    {plural(sent.length, 'stream')}
                </span>
            }
        >
            {sent.length === 0 ? (
                <p className="text-[13.5px] text-soft">No app has a stream.</p>
            ) : (
                <List>
                    {sent.map((item, index) => (
                        <Item key={index} title={item.app} {...stream(item)} />
                    ))}
                </List>
            )}
            <p className="text-[13px] text-muted-foreground">
                Queued signals keep their order.{' '}
                <code className="rounded-[5px] bg-paper px-1.5 py-px font-mono text-xs text-soft">
                    lanyard:deliveries
                </code>{' '}
                lists the failed ones and sends them again.
            </p>
        </Panel>
    );
}

function SignalsReceived({ received }: { received: Received[] }) {
    return (
        <Panel
            title="Signals received"
            aside={
                <span className="text-[13px] text-muted-foreground">
                    {plural(received.length, 'sender')}
                </span>
            }
        >
            {received.length === 0 ? (
                <p className="text-[13.5px] text-soft">
                    No signal senders. Add one:{' '}
                    <code className="rounded-[5px] bg-paper px-1.5 py-px font-mono text-xs text-soft">
                        php artisan lanyard:signal-sender add
                    </code>
                </p>
            ) : (
                <List>
                    {received.map((sender) => (
                        <Item
                            key={sender.issuer}
                            title={sender.issuer}
                            note={[
                                sender.events.join(', ') || 'No event types',
                                sender.app && `for ${sender.app}`,
                            ]
                                .filter(Boolean)
                                .join(' · ')}
                            tag={
                                sender.receivedAt
                                    ? `Received ${when(sender.receivedAt)}`
                                    : 'None lately'
                            }
                            on={sender.receivedAt !== null}
                        />
                    ))}
                </List>
            )}
        </Panel>
    );
}
