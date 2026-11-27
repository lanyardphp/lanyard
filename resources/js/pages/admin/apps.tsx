import { Head, Link, usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { until } from '@/components/admin-roles';
import { Chip, Chips } from '@/components/link-tabs';
import Table from '@/components/table';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';
import { apps, requests } from '@/routes/admin';
import { create, show } from '@/routes/admin/apps';

export type App = {
    id: string;
    name: string;
    /** Its redirect URI's host, or "agent · host" for one known by its metadata document. */
    host: string | null;
    kind: string;
    retired: boolean;
    retiredAt: string | null;
    minimumLevel: string;
    /** Above the weakest level: an "on" tag. */
    minimumRaised: boolean;
    access: string;
    /** How it hears that someone signed out; null once retired. */
    signals: string | null;
    lastSignInAt: string | null;
};

type Props = {
    /** The Agents page: only the apps known by their metadata document. */
    agents: boolean;
    apps: App[];
    kind?: string | null;
    counts?: Record<string, number>;
    waiting?: { name: string; app: string; at: string | null }[];
    signingKey?: { kid: string; rotatedAt: string | null } | null;
    canAddApp?: boolean;
};

const KINDS = [
    { kind: null, label: 'All' },
    { kind: 'confidential', label: 'Confidential' },
    { kind: 'public', label: 'Public, with PKCE' },
    { kind: 'metadata-document', label: 'Metadata document' },
    { kind: 'retired', label: 'Retired' },
];

/** "10:02" today, else "2 Oct": when something happened, in the viewer's zone. */
export function when(at: string): string {
    const date = new Date(at);

    return date.toDateString() === new Date().toDateString()
        ? until(at)
        : date.toLocaleDateString([], { day: 'numeric', month: 'short' });
}

/** A UUID as its start and end ("a7f3c1d2…9e04"); a metadata document's URL as it is. */
function shortId(id: string): string {
    return id.length === 36 ? `${id.slice(0, 8)}…${id.slice(-4)}` : id;
}

/**
 * The console's apps list: a chip per kind, a row per app, and below them
 * the access requests waiting for this admin and the signing key. The
 * Agents page is the same list of the apps known by their metadata
 * document, each with how many people allowed it.
 */
export default function Apps() {
    const props = usePage<Props>().props;
    const title = props.agents ? 'Agents' : 'Apps';

    return (
        <>
            <Head title={title} />
            <div className="flex flex-wrap items-end justify-between gap-4">
                <div className="flex flex-col gap-1.5">
                    <h1 className="text-[34px] leading-[1.08]">{title}</h1>
                    <p className="max-w-[60ch] text-[15px] text-muted-foreground">
                        {props.agents ? (
                            'Apps known by their metadata document, which act for the people who allow them.'
                        ) : (
                            <>
                                Every app that signs people in here. Or from the
                                terminal:{' '}
                                <code className="rounded-[5px] bg-ground-2 px-1.5 py-px font-mono text-[12.5px] text-soft">
                                    php artisan lanyard:client
                                </code>
                            </>
                        )}
                    </p>
                </div>
                {props.canAddApp && (
                    <Button asChild>
                        <Link href={create()}>Add app</Link>
                    </Button>
                )}
            </div>

            {props.counts && (
                <Chips aria-label="Filter apps">
                    {KINDS.map(({ kind, label }) => (
                        <Chip
                            key={label}
                            href={apps(kind ? { query: { kind } } : undefined)}
                            current={(props.kind ?? null) === kind}
                            count={props.counts?.[kind ?? 'all'] ?? 0}
                        >
                            {label}
                        </Chip>
                    ))}
                </Chips>
            )}

            {props.apps.length === 0 ? (
                <p className="rounded-card border border-line bg-paper px-5 py-8 text-center text-sm text-soft">
                    {props.agents
                        ? 'No agents yet. One shows here once someone signs in to it.'
                        : props.kind
                          ? 'No apps of this kind.'
                          : 'No apps yet.'}
                </p>
            ) : (
                <AppsTable label={title} apps={props.apps} />
            )}

            {!props.agents && (
                <div className="grid grid-cols-[repeat(auto-fit,minmax(min(300px,100%),1fr))] gap-5">
                    <Waiting waiting={props.waiting ?? []} />
                    <SigningKey signingKey={props.signingKey ?? null} />
                </div>
            )}
        </>
    );
}

function AppsTable({ label, apps }: { label: string; apps: App[] }) {
    return (
        <Table label={label}>
            <thead>
                <tr>
                    <th>App</th>
                    <th>Client ID</th>
                    <th>Kind</th>
                    <th>Minimum level</th>
                    <th>Who has access</th>
                    <th>Logout and signals</th>
                    <th>Last sign-in</th>
                </tr>
            </thead>
            <tbody>
                {apps.map((app) => {
                    const off = app.retired ? 'text-off-ink' : undefined;

                    return (
                        <tr key={app.id}>
                            <td>
                                <div className="flex items-center gap-2.5">
                                    <span
                                        aria-hidden="true"
                                        className={cn(
                                            'grid size-8 flex-none place-items-center rounded-[9px] border border-hairline bg-ground-2 text-[13px] font-semibold text-ink',
                                            off,
                                        )}
                                    >
                                        {app.name.charAt(0).toUpperCase()}
                                    </span>
                                    <div>
                                        <Link
                                            href={show(app.id)}
                                            className={cn(
                                                'block rounded-sm font-semibold text-ink underline-offset-3 hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring',
                                                off,
                                            )}
                                        >
                                            {app.name}
                                        </Link>
                                        {app.host && (
                                            <div className="text-[12.5px] text-muted-foreground">
                                                {app.host}
                                            </div>
                                        )}
                                    </div>
                                </div>
                            </td>
                            <td
                                className={cn('font-mono text-xs', off)}
                                title={app.id}
                            >
                                {shortId(app.id)}
                            </td>
                            <td className={off}>{app.kind}</td>
                            <td>
                                <Badge
                                    variant={
                                        app.minimumRaised && !app.retired
                                            ? 'default'
                                            : 'outline'
                                    }
                                >
                                    {app.minimumLevel}
                                </Badge>
                            </td>
                            <td className={off}>{app.access}</td>
                            <td>
                                {app.signals === null ? (
                                    <Badge variant="outline">
                                        {app.retiredAt
                                            ? `Retired ${when(app.retiredAt)}`
                                            : 'Retired'}
                                    </Badge>
                                ) : (
                                    <Badge
                                        variant={
                                            app.signals === 'Stream on'
                                                ? 'default'
                                                : 'outline'
                                        }
                                    >
                                        {app.signals}
                                    </Badge>
                                )}
                            </td>
                            <td className={cn('font-mono text-xs', off)}>
                                {app.lastSignInAt
                                    ? when(app.lastSignInAt)
                                    : 'Never'}
                            </td>
                        </tr>
                    );
                })}
            </tbody>
        </Table>
    );
}

/** A grey panel named by its heading, as the Main artboard's "Waiting for you". */
export function Panel({
    title,
    aside,
    children,
}: {
    title: string;
    aside?: ReactNode;
    children: ReactNode;
}) {
    return (
        <section
            aria-label={title}
            className="flex flex-col gap-3 rounded-panel border border-line bg-ground-2 px-5.5 py-5"
        >
            <div className="flex items-baseline justify-between gap-3">
                <h2 className="text-xl">{title}</h2>
                {aside}
            </div>
            {children}
        </section>
    );
}

function Waiting({ waiting }: { waiting: NonNullable<Props['waiting']> }) {
    return (
        <Panel
            title="Waiting for you"
            aside={
                <Link
                    href={requests()}
                    className="text-[13.5px] text-link underline-offset-3 hover:underline"
                >
                    Review requests →
                </Link>
            }
        >
            {waiting.length === 0 ? (
                <p className="text-[13.5px] text-soft">
                    No access requests are waiting for you.
                </p>
            ) : (
                <ul className="flex flex-col gap-2 text-[13.5px] text-soft">
                    {waiting.map((request, index) => (
                        <li key={index} className="flex gap-3">
                            <span className="w-11 flex-none font-mono text-xs text-muted-foreground">
                                {request.at && when(request.at)}
                            </span>
                            <span>
                                <b className="font-semibold text-ink">
                                    {request.name}
                                </b>{' '}
                                asks for {request.app}
                            </span>
                        </li>
                    ))}
                </ul>
            )}
        </Panel>
    );
}

function SigningKey({
    signingKey,
}: {
    signingKey: NonNullable<Props['signingKey']> | null;
}) {
    const command = (
        <code className="rounded-[5px] bg-paper px-1.5 py-px font-mono text-[12.5px] text-soft">
            php artisan lanyard:keys:rotate
        </code>
    );

    return (
        <Panel title="Signing key" aside={signingKey && <Badge>Current</Badge>}>
            {signingKey === null ? (
                <p className="text-[13.5px] text-soft">
                    No signing key yet. Make one: {command}
                </p>
            ) : (
                <dl className="grid grid-cols-[max-content_1fr] gap-x-4 gap-y-1.5 text-[13.5px]">
                    <dt className="text-muted-foreground">Key ID</dt>
                    <dd className="font-mono text-[12.5px] break-all text-ink">
                        {signingKey.kid}
                    </dd>
                    <dt className="text-muted-foreground">Rotated</dt>
                    <dd className="text-soft">
                        {signingKey.rotatedAt
                            ? `${when(signingKey.rotatedAt)}, the previous key still published`
                            : 'Not yet'}
                    </dd>
                    <dt className="text-muted-foreground">Rotate</dt>
                    <dd>{command}</dd>
                </dl>
            )}
        </Panel>
    );
}
