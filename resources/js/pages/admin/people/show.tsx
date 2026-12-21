import type { Session } from '@entity/keyring/react';
import { Form, Head, Link, usePage } from '@inertiajs/react';
import { useState } from 'react';
import PeopleController from '@/actions/App/Http/Controllers/Admin/PeopleController';
import InputError from '@/components/input-error';
import Activity, { type ActivityRow } from '@/components/keyring/activity';
import { ago } from '@/components/keyring/sign-in-methods';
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
import { factorName, fullDate } from '@/keyring/format';
import { Panel, dateTime, when } from '@/components/console';
import { people } from '@/routes/admin';
import { show } from '@/routes/admin/apps';

type Props = {
    person: {
        id: string;
        name: string;
        email: string;
        verified: boolean;
        joinedAt: string | null;
        /** When they were offboarded; they can't sign in while it's set. */
        disabledAt: string | null;
    };
    groups: { name: string; until: string | null }[];
    /** The apps they're assigned to themselves, not through a group. */
    assignments: { app: string; appId: string; until: string | null }[];
    /** The apps they've signed in to. */
    grants: {
        app: string;
        appId: string;
        firstSignedInAt: string;
        lastSignedInAt: string;
    }[];
    sessions: Session[];
    factors: {
        factor: string;
        name: string | null;
        createdAt: string | null;
        lastUsedAt: string | null;
    }[];
    log: ActivityRow[];
    /** Never one's own, and only an owner an admin's. */
    canEndSessions: boolean;
    /** Offboarding, and letting them sign in again: an access admin over everything, or an owner. */
    canOffboard: boolean;
};

function Until({ until }: { until: string | null }) {
    return (
        <span className="text-muted-foreground">
            {until ? `until ${dateTime(until)}` : 'no end'}
        </span>
    );
}

function AppLink({ id, name }: { id: string; name: string }) {
    return (
        <Link
            href={show(id)}
            className="rounded-sm font-semibold text-ink underline-offset-3 hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
        >
            {name}
        </Link>
    );
}

/**
 * One person in the console: their groups and the apps they're assigned
 * to, the apps they've signed in to, where they're signed in (each of
 * which an access admin may end), their sign-in methods and Keyring's log
 * of their account.
 */
export default function Person() {
    const {
        person,
        groups,
        assignments,
        grants,
        sessions,
        factors,
        log,
        canEndSessions,
        canOffboard,
    } = usePage<Props>().props;

    return (
        <>
            <Head title={person.name} />
            <nav
                aria-label="Breadcrumb"
                className="text-[13.5px] text-muted-foreground"
            >
                <Link
                    href={people()}
                    className="text-soft underline underline-offset-3"
                >
                    People
                </Link>{' '}
                <span aria-hidden="true">/</span> {person.name}
            </nav>

            <div className="flex flex-col gap-1">
                <h1 className="text-[34px] leading-[1.08]">{person.name}</h1>
                <div className="flex flex-wrap items-center gap-2 text-sm text-muted-foreground">
                    {person.email}
                    <Badge variant="outline">
                        {person.verified ? 'Address verified' : 'Not verified'}
                    </Badge>
                    {person.disabledAt && (
                        <Badge variant="outline">
                            Can’t sign in since {dateTime(person.disabledAt)}
                        </Badge>
                    )}
                    {person.joinedAt && (
                        <span>
                            Joined{' '}
                            {new Date(person.joinedAt).toLocaleDateString([], {
                                day: 'numeric',
                                month: 'short',
                                year: 'numeric',
                            })}
                        </span>
                    )}
                </div>
            </div>

            <div className="grid grid-cols-[repeat(auto-fit,minmax(min(300px,100%),1fr))] gap-5">
                <Panel title="Groups">
                    {groups.length === 0 ? (
                        <p className="text-[13.5px] text-soft">In no group.</p>
                    ) : (
                        <ul className="flex flex-col gap-1.5 text-[13.5px] text-soft">
                            {groups.map((group) => (
                                <li key={group.name}>
                                    <b className="font-semibold text-ink">
                                        {group.name}
                                    </b>{' '}
                                    <Until until={group.until} />
                                </li>
                            ))}
                        </ul>
                    )}
                </Panel>
                <Panel title="Assigned apps">
                    {assignments.length === 0 ? (
                        <p className="text-[13.5px] text-soft">
                            No app of their own: any they use comes through a
                            group or is open to everyone.
                        </p>
                    ) : (
                        <ul className="flex flex-col gap-1.5 text-[13.5px] text-soft">
                            {assignments.map((assignment) => (
                                <li key={assignment.appId}>
                                    <AppLink
                                        id={assignment.appId}
                                        name={assignment.app}
                                    />{' '}
                                    <Until until={assignment.until} />
                                </li>
                            ))}
                        </ul>
                    )}
                </Panel>
                <Panel title="Sign-in methods">
                    <ul className="flex flex-col gap-1.5 text-[13.5px] text-soft">
                        <li>
                            <b className="font-semibold text-ink">Password</b>
                        </li>
                        {factors.map((factor, index) => {
                            const kind = factorName(factor.factor);
                            // A name that only repeats the kind ("Recovery codes") says nothing more.
                            const named =
                                factor.name &&
                                !factor.name
                                    .toLowerCase()
                                    .startsWith(kind.toLowerCase());

                            return (
                                <li key={index}>
                                    <b className="font-semibold text-ink">
                                        {kind.replace(/^./, (first) =>
                                            first.toUpperCase(),
                                        )}
                                    </b>
                                    {named && ` · ${factor.name}`}
                                    <span className="text-muted-foreground">
                                        {factor.createdAt &&
                                            ` · added ${when(factor.createdAt)}`}
                                        {` · last used ${ago(factor.lastUsedAt)}`}
                                    </span>
                                </li>
                            );
                        })}
                    </ul>
                </Panel>
            </div>

            <div className="flex flex-col gap-3">
                <h2 className="text-xl">Apps signed in to</h2>
                {grants.length === 0 ? (
                    <p className="text-[13.5px] text-soft">
                        They haven’t signed in to an app yet.
                    </p>
                ) : (
                    <Table label="Apps signed in to">
                        <thead>
                            <tr>
                                <th>App</th>
                                <th>First sign-in</th>
                                <th>Last sign-in</th>
                            </tr>
                        </thead>
                        <tbody>
                            {grants.map((grant) => (
                                <tr key={grant.appId}>
                                    <td>
                                        <AppLink
                                            id={grant.appId}
                                            name={grant.app}
                                        />
                                    </td>
                                    <td className="font-mono text-xs">
                                        {dateTime(grant.firstSignedInAt)}
                                    </td>
                                    <td className="font-mono text-xs">
                                        {dateTime(grant.lastSignedInAt)}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </Table>
                )}
            </div>

            <div className="flex flex-col gap-3">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <h2 className="text-xl">Where they’re signed in</h2>
                    {canEndSessions && sessions.length > 0 && (
                        <SignOutEverywhere person={person} />
                    )}
                </div>
                {sessions.length === 0 ? (
                    <p className="text-[13.5px] text-soft">
                        Signed in nowhere right now.
                    </p>
                ) : (
                    <Table label="Where they’re signed in">
                        <thead>
                            <tr>
                                <th>Browser</th>
                                <th>IP address</th>
                                <th>Signed in</th>
                                <th>Last active</th>
                                {canEndSessions && (
                                    <th>
                                        <span className="sr-only">Actions</span>
                                    </th>
                                )}
                            </tr>
                        </thead>
                        <tbody>
                            {sessions.map((session) => (
                                <tr key={session.id}>
                                    <td>
                                        {session.name ?? 'Unknown browser'}
                                        {session.remembered && (
                                            <span className="text-muted-foreground">
                                                {' '}
                                                · remembered
                                            </span>
                                        )}
                                        {session.current && (
                                            <>
                                                {' '}
                                                <Badge>This session</Badge>
                                            </>
                                        )}
                                    </td>
                                    <td className="font-mono text-xs">
                                        {session.ip ?? 'Unknown'}
                                    </td>
                                    <td
                                        className="font-mono text-xs"
                                        title={fullDate(session.signedInAt)}
                                    >
                                        {dateTime(session.signedInAt)}
                                    </td>
                                    <td title={fullDate(session.lastActiveAt)}>
                                        {ago(session.lastActiveAt)}
                                    </td>
                                    {canEndSessions && (
                                        <td className="text-right">
                                            <Form
                                                {...PeopleController.endSession.form(
                                                    {
                                                        person: person.id,
                                                        session: session.id,
                                                    },
                                                )}
                                                options={{
                                                    preserveScroll: true,
                                                }}
                                            >
                                                {({ processing }) => (
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        type="submit"
                                                        disabled={processing}
                                                    >
                                                        End session
                                                        <span className="sr-only">
                                                            {' '}
                                                            on{' '}
                                                            {session.name ??
                                                                'an unknown browser'}
                                                        </span>
                                                    </Button>
                                                )}
                                            </Form>
                                        </td>
                                    )}
                                </tr>
                            ))}
                        </tbody>
                    </Table>
                )}
            </div>

            <Activity activity={log} person={person.name} />

            {canOffboard &&
                (person.disabledAt ? (
                    <Enable person={person} />
                ) : (
                    <Offboard person={person} />
                ))}
        </>
    );
}

/** They can't sign in, and lose every session, token, group, app, consent, admin role and waiting request. */
function Offboard({ person }: { person: Props['person'] }) {
    const [open, setOpen] = useState(false);

    return (
        <section
            aria-label={`Offboard ${person.name}`}
            className="flex flex-wrap items-center justify-between gap-3 rounded-card border border-line px-5 py-4"
        >
            <div className="flex max-w-[52ch] flex-col gap-1">
                <h2 className="text-[17px]">Offboard {person.name}</h2>
                <p className="text-[13.5px] text-muted-foreground">
                    For someone who has left: they can’t sign in, and lose
                    everything they were given here.
                </p>
            </div>
            <Dialog open={open} onOpenChange={setOpen}>
                <DialogTrigger asChild>
                    <Button variant="outline">Offboard…</Button>
                </DialogTrigger>
                <DialogContent>
                    <DialogTitle>Offboard {person.name}?</DialogTitle>
                    <DialogDescription>
                        They can’t sign in from now on, and are signed out
                        everywhere, of every app too. They leave every group,
                        lose every app given to them, what they allowed apps and
                        any admin role, and their waiting requests are declined.
                        Letting them sign in again gives none of it back.
                    </DialogDescription>
                    <Form
                        {...PeopleController.offboard.form(person.id)}
                        options={{ preserveScroll: true }}
                        onSuccess={() => setOpen(false)}
                        className="flex flex-col gap-4"
                    >
                        {({ processing, errors }) => (
                            <>
                                <div className="grid gap-2">
                                    <Label htmlFor="offboard-reason">
                                        Reason
                                    </Label>
                                    <Input
                                        id="offboard-reason"
                                        name="reason"
                                        required
                                        maxLength={500}
                                        autoComplete="off"
                                        aria-invalid={
                                            errors.reason ? true : undefined
                                        }
                                        aria-describedby={
                                            errors.reason
                                                ? 'offboard-reason-hint offboard-reason-error'
                                                : 'offboard-reason-hint'
                                        }
                                    />
                                    <p
                                        id="offboard-reason-hint"
                                        className="text-[13px] text-muted-foreground"
                                    >
                                        Kept in the audit log.
                                    </p>
                                    <InputError
                                        id="offboard-reason-error"
                                        message={errors.reason}
                                    />
                                </div>
                                <DialogFooter className="gap-2">
                                    <DialogClose asChild>
                                        <Button variant="outline" type="button">
                                            Cancel
                                        </Button>
                                    </DialogClose>
                                    <Button
                                        variant="outline"
                                        type="submit"
                                        disabled={processing}
                                    >
                                        Offboard {person.name}
                                    </Button>
                                </DialogFooter>
                            </>
                        )}
                    </Form>
                </DialogContent>
            </Dialog>
        </section>
    );
}

/** They may sign in again, with nothing offboarding took given back. */
function Enable({ person }: { person: Props['person'] }) {
    const [open, setOpen] = useState(false);

    return (
        <section
            aria-label={`Let ${person.name} sign in again`}
            className="flex flex-wrap items-center justify-between gap-3 rounded-card border border-line px-5 py-4"
        >
            <div className="flex max-w-[52ch] flex-col gap-1">
                <h2 className="text-[17px]">{person.name} can’t sign in</h2>
                <p className="text-[13.5px] text-muted-foreground">
                    They were offboarded. Letting them sign in again gives back
                    no group, app or role.
                </p>
            </div>
            <Dialog open={open} onOpenChange={setOpen}>
                <DialogTrigger asChild>
                    <Button variant="outline">Let them sign in again…</Button>
                </DialogTrigger>
                <DialogContent>
                    <DialogTitle>Let {person.name} sign in again?</DialogTitle>
                    <DialogDescription>
                        They can sign in with the sign-in methods they had, and
                        use only what’s open to everyone until someone gives
                        them more.
                    </DialogDescription>
                    <Form
                        {...PeopleController.enable.form(person.id)}
                        options={{ preserveScroll: true }}
                        onSuccess={() => setOpen(false)}
                    >
                        {({ processing }) => (
                            <DialogFooter className="gap-2">
                                <DialogClose asChild>
                                    <Button variant="outline" type="button">
                                        Cancel
                                    </Button>
                                </DialogClose>
                                <Button type="submit" disabled={processing}>
                                    Let them sign in
                                </Button>
                            </DialogFooter>
                        )}
                    </Form>
                </DialogContent>
            </Dialog>
        </section>
    );
}

/** Every session ends, and with them "remember me" and the devices they trusted. */
function SignOutEverywhere({ person }: { person: Props['person'] }) {
    const [open, setOpen] = useState(false);

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button variant="outline">Sign out everywhere…</Button>
            </DialogTrigger>
            <DialogContent>
                <DialogTitle>Sign {person.name} out everywhere?</DialogTitle>
                <DialogDescription>
                    Every browser they’re signed in on is signed out, and of
                    each app it signed them in to. No browser stays remembered
                    or trusted, and an email change they started is cancelled.
                </DialogDescription>
                <Form
                    {...PeopleController.endSessions.form(person.id)}
                    options={{ preserveScroll: true }}
                    onSuccess={() => setOpen(false)}
                >
                    {({ processing }) => (
                        <DialogFooter className="gap-2">
                            <DialogClose asChild>
                                <Button variant="outline" type="button">
                                    Cancel
                                </Button>
                            </DialogClose>
                            <Button type="submit" disabled={processing}>
                                Sign out everywhere
                            </Button>
                        </DialogFooter>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}
