import { Form, Head, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import AccessRequestsController from '@/actions/App/Http/Controllers/Admin/AccessRequestsController';
import InputError from '@/components/input-error';
import { Chip, Chips } from '@/components/link-tabs';
import Table from '@/components/table';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useInitials } from '@/hooks/use-initials';
import { Panel, when } from '@/pages/admin/apps';
import { dateTime } from '@/pages/admin/apps/show';
import { requests as requestsPage } from '@/routes/admin';

type State = 'waiting' | 'approved' | 'declined' | 'ended';

type Card = {
    id: number;
    appId: string;
    app: string;
    person: string;
    email: string | null;
    /** The groups they're in now, by name. */
    groups: string[];
    reason: string | null;
    at: string | null;
    /** The level a sign-in there is held to by the provider and the app. */
    level: string;
    /** Their kinds of sign-in method beside a password, while it waits. */
    factors: string[];
    decidedBy: string | null;
    decidedAt: string | null;
    /** The end an approval gave the access; null: none. */
    until: string | null;
    canDecide: boolean;
};

type Ending = {
    personId: string;
    person: string;
    email: string | null;
    /** The app, or the apps the group gives; null: none yet. */
    app: string | null;
    appId: string | null;
    /** Set for a membership: the group that gives the access. */
    group: string | null;
    groupId: number | null;
    givenBy: string | null;
    why: string | null;
    until: string;
    canExtend: boolean;
};

type Props = {
    state: State;
    counts: Record<State, number>;
    requests: Card[];
    ending: Ending[];
};

const STATES: { state: State; label: string; tag: string; none: string }[] = [
    {
        state: 'waiting',
        label: 'Waiting',
        tag: 'Waiting',
        none: 'No requests are waiting.',
    },
    {
        state: 'approved',
        label: 'Approved',
        tag: 'Approved',
        none: 'No approved requests give access now.',
    },
    {
        state: 'declined',
        label: 'Declined',
        tag: 'Declined',
        none: 'No declined requests.',
    },
    {
        state: 'ended',
        label: 'Ended',
        tag: 'Ended',
        none: 'No approved access has ended yet.',
    },
];

const FACTORS: Record<string, string> = {
    passkey: 'a passkey',
    'security-key': 'a security key',
    totp: 'an authenticator app',
    'email-code': 'an emailed code',
};

/** A date the date input gives ("2026-12-10") as the end of that day in the viewer's zone, as a moment. */
function endOfDay(date: string): string {
    const [year, month, day] = date.split('-').map(Number);

    return new Date(year, month - 1, day, 23, 59, 59).toISOString();
}

/** Today in the viewer's zone, as the date input writes it. */
function today(): string {
    const now = new Date();

    return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`;
}

/** The end of the day the form's "until" names, or nothing for none. */
function untilEndOfDay(data: Record<string, unknown>): {
    until: string | null;
} {
    return {
        until:
            typeof data.until === 'string' && data.until !== ''
                ? endOfDay(data.until)
                : null,
    };
}

/**
 * Access requests in the console: a chip per state, a card per request with
 * the person's reason, the app's minimum level and their sign-in methods,
 * and for one waiting an optional end date, Decline and Approve, as far as
 * the admin's roles reach. Below, the access that ends in the next 30 days,
 * each with Extend.
 */
export default function Requests() {
    const { state, counts, requests, ending, errors } = usePage<
        Props & { errors: Record<string, string> }
    >().props;
    const current = STATES.find((item) => item.state === state) ?? STATES[0];

    return (
        <>
            <Head title="Access requests" />
            <div className="flex flex-col gap-1.5">
                <h1 className="text-[34px] leading-[1.08]">Access requests</h1>
                <p className="max-w-[60ch] text-[15px] text-muted-foreground">
                    People ask from the no-access page or their apps page.
                    Approving gives access to that one app, for as long as you
                    choose.
                </p>
            </div>

            <Chips aria-label="Filter requests">
                {STATES.map((item) => (
                    <Chip
                        key={item.state}
                        href={requestsPage(
                            item.state === 'waiting'
                                ? undefined
                                : { query: { state: item.state } },
                        )}
                        current={state === item.state}
                        count={counts[item.state]}
                    >
                        {item.label}
                    </Chip>
                ))}
            </Chips>

            <InputError message={errors.id ?? errors.approver} />

            {requests.length === 0 ? (
                <p className="max-w-[760px] rounded-card border border-line bg-paper px-5 py-8 text-center text-sm text-soft">
                    {current.none}
                </p>
            ) : (
                <ul className="flex max-w-[760px] flex-col gap-3">
                    {requests.map((request) => (
                        <RequestCard
                            key={request.id}
                            request={request}
                            tag={current.tag}
                            state={state}
                        />
                    ))}
                </ul>
            )}

            <EndingSoon ending={ending} />
        </>
    );
}

function RequestCard({
    request,
    tag,
    state,
}: {
    request: Card;
    tag: string;
    state: State;
}) {
    const initials = useInitials();
    const title = `${request.person} asks for ${request.app}`;
    const firstName = request.person.split(' ')[0];
    const factors = request.factors.map((factor) => FACTORS[factor] ?? factor);

    return (
        <li>
            <article
                aria-label={title}
                className="flex flex-col gap-3.5 rounded-card border border-line bg-paper px-5 py-4.5"
            >
                <div className="flex items-start gap-3">
                    <span
                        aria-hidden="true"
                        className="grid size-9 flex-none place-items-center rounded-full border border-hairline bg-ground-2 text-[13px] font-semibold text-ink"
                    >
                        {initials(request.person)}
                    </span>
                    <div className="min-w-0 flex-1">
                        <h2 className="font-sans text-[15px] font-normal tracking-normal text-soft">
                            <b className="font-semibold text-ink">
                                {request.person}
                            </b>{' '}
                            asks for{' '}
                            <b className="font-semibold text-ink">
                                {request.app}
                            </b>
                        </h2>
                        <p className="text-[13px] text-muted-foreground">
                            {[request.email, ...request.groups]
                                .filter(Boolean)
                                .join(' · ')}
                        </p>
                    </div>
                    <Badge
                        variant={state === 'waiting' ? 'default' : 'outline'}
                    >
                        {tag}
                    </Badge>
                </div>

                {request.reason && (
                    <blockquote className="rounded-[10px] bg-ground-2 px-3.5 py-2.5 text-sm leading-relaxed text-soft">
                        “{request.reason}”
                    </blockquote>
                )}

                <p className="flex flex-wrap gap-x-4 gap-y-1.5 text-[13px] text-muted-foreground">
                    {request.at && (
                        <span className="font-mono text-xs">
                            {when(request.at)}
                        </span>
                    )}
                    {state === 'waiting' ? (
                        <span>
                            {request.app} needs{' '}
                            <Badge variant="outline">{request.level}</Badge>,{' '}
                            {firstName} has{' '}
                            {factors.length === 0
                                ? 'only a password'
                                : new Intl.ListFormat('en', {
                                      type: 'conjunction',
                                  }).format(factors)}
                        </span>
                    ) : (
                        <Decision request={request} state={state} />
                    )}
                </p>

                {state === 'waiting' &&
                    (request.canDecide ? (
                        <Decide request={request} />
                    ) : (
                        <p className="text-[13px] text-muted-foreground">
                            An access admin for {request.app} decides this one.
                        </p>
                    ))}
            </article>
        </li>
    );
}

function Decision({ request, state }: { request: Card; state: State }) {
    const decided = `${state === 'declined' ? 'Declined' : 'Approved'} by ${request.decidedBy ?? '—'}${request.decidedAt ? `, ${dateTime(request.decidedAt)}` : ''}`;

    if (state === 'ended') {
        return <span>{decided}; the access it gave has ended</span>;
    }

    return (
        <span>
            {decided}
            {state === 'approved' &&
                (request.until
                    ? `, until ${dateTime(request.until)}`
                    : ', with no end')}
        </span>
    );
}

function Decide({ request }: { request: Card }) {
    const field = `until-${request.id}`;
    const target = { client: request.appId, accessRequest: request.id };

    return (
        <Form
            {...AccessRequestsController.approve.form(target)}
            transform={untilEndOfDay}
            options={{ preserveScroll: true }}
            className="flex flex-wrap items-end gap-2"
        >
            {({ processing, errors }) => (
                <>
                    <div className="grid gap-1">
                        <Label
                            htmlFor={field}
                            className="text-xs text-muted-foreground"
                        >
                            Until (optional)
                        </Label>
                        <Input
                            id={field}
                            name="until"
                            type="date"
                            min={today()}
                            aria-invalid={errors.until ? true : undefined}
                            aria-describedby={
                                errors.until ? `${field}-error` : undefined
                            }
                            className="w-auto"
                        />
                    </div>
                    <div className="ml-auto flex gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            disabled={processing}
                            onClick={() =>
                                router.visit(
                                    AccessRequestsController.decline(target),
                                    { preserveScroll: true },
                                )
                            }
                        >
                            Decline
                        </Button>
                        <Button type="submit" disabled={processing}>
                            Approve
                        </Button>
                    </div>
                    <InputError
                        id={`${field}-error`}
                        message={errors.until}
                        className="basis-full"
                    />
                </>
            )}
        </Form>
    );
}

function EndingSoon({ ending }: { ending: Ending[] }) {
    return (
        <Panel title="Access ending soon">
            <p className="-mt-1 text-[13.5px] text-muted-foreground">
                Removed when it ends by{' '}
                <code className="rounded-[5px] bg-paper px-1.5 py-px font-mono text-[12.5px] text-soft">
                    lanyard:sweep
                </code>
                ; the person is signed out of that app.
            </p>
            {ending.length === 0 ? (
                <p className="text-[13.5px] text-soft">
                    No access ends in the next 30 days.
                </p>
            ) : (
                <Table label="Access ending soon">
                    <thead>
                        <tr>
                            <th>Person</th>
                            <th>App</th>
                            <th>Given by</th>
                            <th>Why</th>
                            <th>Ends</th>
                            <th>
                                <span className="sr-only">Actions</span>
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        {ending.map((row) => (
                            <tr
                                key={`${row.personId} ${row.appId ?? `group ${row.groupId}`}`}
                            >
                                <td>
                                    <div className="font-semibold text-ink">
                                        {row.person}
                                    </div>
                                    {row.email && (
                                        <div className="text-[12.5px] text-muted-foreground">
                                            {row.email}
                                        </div>
                                    )}
                                </td>
                                <td>{row.app ?? '—'}</td>
                                <td>
                                    {row.group
                                        ? `Group: ${row.group}`
                                        : (row.givenBy ?? '—')}
                                </td>
                                <td>{row.why ?? '—'}</td>
                                <td className="font-mono text-xs whitespace-nowrap">
                                    {dateTime(row.until)}
                                </td>
                                <td className="text-right">
                                    {row.canExtend && <Extend row={row} />}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </Table>
            )}
        </Panel>
    );
}

function Extend({ row }: { row: Ending }) {
    const what = row.group
        ? `${row.person}’s membership of ${row.group}`
        : `${row.person}’s access to ${row.app}`;
    const action =
        row.groupId !== null
            ? AccessRequestsController.extendMembership.form({
                  group: row.groupId,
                  person: row.personId,
              })
            : AccessRequestsController.extendAssignment.form({
                  client: row.appId ?? '',
                  person: row.personId,
              });

    const [open, setOpen] = useState(false);

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button variant="outline" size="sm">
                    Extend
                </Button>
            </DialogTrigger>
            <DialogContent>
                <DialogTitle>Extend {what}?</DialogTitle>
                <DialogDescription>
                    It ends {dateTime(row.until)} now. Choose the last day it
                    lasts.
                </DialogDescription>
                <Form
                    {...action}
                    transform={untilEndOfDay}
                    options={{ preserveScroll: true }}
                    onSuccess={() => setOpen(false)}
                    className="flex flex-col gap-5"
                >
                    {({ processing, errors }) => (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor="extend-until">Until</Label>
                                <Input
                                    id="extend-until"
                                    name="until"
                                    type="date"
                                    required
                                    min={today()}
                                    aria-invalid={
                                        errors.until ? true : undefined
                                    }
                                    aria-describedby={
                                        errors.until
                                            ? 'extend-until-error'
                                            : undefined
                                    }
                                />
                                <InputError
                                    id="extend-until-error"
                                    message={errors.until}
                                />
                            </div>
                            <DialogFooter className="gap-2">
                                <DialogClose asChild>
                                    <Button variant="outline" type="button">
                                        Cancel
                                    </Button>
                                </DialogClose>
                                <Button type="submit" disabled={processing}>
                                    Extend
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}
