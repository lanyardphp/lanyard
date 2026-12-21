import { Form, Head, Link, usePage } from '@inertiajs/react';
import { useState } from 'react';
import GroupsController from '@/actions/App/Http/Controllers/Admin/GroupsController';
import InputError from '@/components/input-error';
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
import UntilField, { untilEndOfDay } from '@/components/until-field';
import { CheckboxField, Panel, dateTime } from '@/components/console';
import { groups } from '@/routes/admin';
import { show as app } from '@/routes/admin/apps';
import { show as person } from '@/routes/admin/people';

type Group = {
    id: number;
    /** What the groups claim sends; it never changes. */
    name: string;
    displayName: string;
    /** Its own minimum level; null: none of its own. */
    minAcr: string | null;
};

type Props = {
    group: Group;
    members: {
        id: string;
        name: string;
        email: string | null;
        until: string | null;
        /** Never one's own membership, and only an owner an admin's. */
        canRemove: boolean;
    }[];
    apps: { app: string; appId: string; until: string | null }[];
    canManage: boolean;
    canManageMembers: boolean;
    /** An access admin over the group, or over every group. */
    canChangeMinimum: boolean;
    /** The levels the provider declares, weakest first. */
    levels: string[];
};

type Member = Props['members'][number];

const link =
    'rounded-sm font-semibold text-ink underline-offset-3 hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring';

function Until({ until }: { until: string | null }) {
    return (
        <span className="text-muted-foreground">
            {until ? `until ${dateTime(until)}` : 'no end'}
        </span>
    );
}

/**
 * One group in the console: its members with when each membership ends,
 * the apps it's assigned to and its minimum level. An access admin over
 * the group adds and removes members and sets its minimum level here; one
 * over everything, or an owner, renames or deletes it.
 */
export default function Show() {
    const {
        group,
        members,
        apps,
        canManage,
        canManageMembers,
        canChangeMinimum,
        levels,
    } = usePage<Props>().props;

    return (
        <>
            <Head title={group.displayName} />
            <nav
                aria-label="Breadcrumb"
                className="text-[13.5px] text-muted-foreground"
            >
                <Link
                    href={groups()}
                    className="text-soft underline underline-offset-3"
                >
                    Groups
                </Link>{' '}
                <span aria-hidden="true">/</span> {group.displayName}
            </nav>

            <div className="flex flex-col gap-1">
                <h1 className="text-[34px] leading-[1.08]">
                    {group.displayName}
                </h1>
                <div className="flex flex-wrap items-center gap-2 text-sm text-muted-foreground">
                    <span className="font-mono text-xs">{group.name}</span>
                    {group.minAcr && <Badge>{group.minAcr} floor</Badge>}
                </div>
            </div>

            <div className="grid grid-cols-[repeat(auto-fit,minmax(min(300px,100%),1fr))] items-start gap-5">
                <Panel title="Assigned apps">
                    {apps.length === 0 ? (
                        <p className="text-[13.5px] text-soft">
                            No app is assigned to {group.displayName}.
                        </p>
                    ) : (
                        <ul className="flex flex-col gap-1.5 text-[13.5px] text-soft">
                            {apps.map((assignment) => (
                                <li key={assignment.appId}>
                                    <Link
                                        href={app(assignment.appId)}
                                        className={link}
                                    >
                                        {assignment.app}
                                    </Link>{' '}
                                    <Until until={assignment.until} />
                                </li>
                            ))}
                        </ul>
                    )}
                </Panel>
                <Panel title="Minimum level">
                    <p className="text-[13.5px] text-soft">
                        {group.minAcr
                            ? `Its members sign in to every app at ${group.minAcr} or above.`
                            : 'None of its own: its members sign in at the level each app asks for.'}
                    </p>
                    {canChangeMinimum && (
                        <MinimumLevel group={group} levels={levels} />
                    )}
                </Panel>
                {canManage && <Rename group={group} />}
            </div>

            <div className="flex flex-col gap-3">
                <h2 className="text-xl">Members</h2>
                {canManageMembers && <AddMember group={group} />}
                {members.length === 0 ? (
                    <p className="text-[13.5px] text-soft">
                        Nobody is in {group.displayName}.
                    </p>
                ) : (
                    <Table label="Members">
                        <thead>
                            <tr>
                                <th>Person</th>
                                <th>Membership</th>
                                {canManageMembers && (
                                    <th>
                                        <span className="sr-only">Actions</span>
                                    </th>
                                )}
                            </tr>
                        </thead>
                        <tbody>
                            {members.map((member) => (
                                <tr key={member.id}>
                                    <td>
                                        <Link
                                            href={person(member.id)}
                                            className={`block ${link}`}
                                        >
                                            {member.name}
                                        </Link>
                                        {member.email && (
                                            <div className="text-[12.5px] text-muted-foreground">
                                                {member.email}
                                            </div>
                                        )}
                                    </td>
                                    <td>
                                        <Until until={member.until} />
                                    </td>
                                    {canManageMembers && (
                                        <td className="text-right">
                                            {member.canRemove && (
                                                <RemoveMember
                                                    group={group}
                                                    member={member}
                                                />
                                            )}
                                        </td>
                                    )}
                                </tr>
                            ))}
                        </tbody>
                    </Table>
                )}
            </div>

            {canManage && (
                <Delete
                    group={group}
                    members={members.length}
                    apps={apps.length}
                />
            )}
        </>
    );
}

/** The level its members sign in to every app at; "Apply now" signs them out of each, so they meet it at once. */
function MinimumLevel({ group, levels }: { group: Group; levels: string[] }) {
    return (
        <Form
            {...GroupsController.setMinimum.form(group.id)}
            options={{ preserveScroll: true }}
            aria-label={`Minimum level for ${group.displayName}`}
            className="flex flex-col gap-4"
        >
            {({ processing, errors }) => (
                <>
                    <div className="grid gap-2">
                        <Label htmlFor="min_acr">Minimum level</Label>
                        <select
                            id="min_acr"
                            name="min_acr"
                            defaultValue={group.minAcr ?? ''}
                            aria-invalid={errors.min_acr ? true : undefined}
                            aria-describedby={
                                errors.min_acr ? 'min_acr-error' : undefined
                            }
                            className="h-9 rounded-md border border-input bg-field px-3 text-sm focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring aria-invalid:border-foreground aria-invalid:ring-1 aria-invalid:ring-foreground"
                        >
                            <option value="">None of its own</option>
                            {levels.map((level) => (
                                <option key={level} value={level}>
                                    {level}
                                </option>
                            ))}
                        </select>
                        <InputError
                            id="min_acr-error"
                            message={errors.min_acr}
                        />
                    </div>
                    <CheckboxField name="apply_now" label="Apply now">
                        Signs its members out of every app they’re signed in to,
                        so each signs in again at this level. Otherwise it
                        applies at their next sign-in.
                    </CheckboxField>
                    <Button
                        type="submit"
                        disabled={processing}
                        className="self-start"
                    >
                        Save
                    </Button>
                </>
            )}
        </Form>
    );
}

/** Someone joins the group by the address they sign in with, until the end of a day or for good. */
function AddMember({ group }: { group: Group }) {
    return (
        <Form
            {...GroupsController.addMember.form(group.id)}
            transform={(data) => ({ ...data, ...untilEndOfDay(data) })}
            options={{ preserveScroll: true }}
            resetOnSuccess
            aria-label={`Add someone to ${group.displayName}`}
            className="flex flex-wrap items-end gap-3"
        >
            {({ processing, errors }) => (
                <>
                    <div className="grid gap-1.5">
                        <Label htmlFor="member-email">Email</Label>
                        <Input
                            id="member-email"
                            name="email"
                            type="email"
                            required
                            autoComplete="off"
                            className="w-72 max-w-full"
                            aria-invalid={errors.email ? true : undefined}
                            aria-describedby={
                                errors.email ? 'member-email-error' : undefined
                            }
                        />
                    </div>
                    <UntilField id="member-until" error={errors.until} />
                    <Button type="submit" disabled={processing}>
                        Add to {group.displayName}
                    </Button>
                    <InputError
                        id="member-email-error"
                        message={errors.email}
                        className="basis-full"
                    />
                    <InputError
                        id="member-until-error"
                        message={errors.until}
                        className="basis-full"
                    />
                </>
            )}
        </Form>
    );
}

function RemoveMember({ group, member }: { group: Group; member: Member }) {
    const [open, setOpen] = useState(false);

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button variant="outline" size="sm">
                    Remove…<span className="sr-only"> {member.name}</span>
                </Button>
            </DialogTrigger>
            <DialogContent>
                <DialogTitle>
                    Remove {member.name} from {group.displayName}?
                </DialogTitle>
                <DialogDescription>
                    They lose the apps {group.displayName} gives them, and are
                    signed out of each one they can’t use another way.
                </DialogDescription>
                <Form
                    {...GroupsController.removeMember.form({
                        group: group.id,
                        person: member.id,
                    })}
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
                            <Button
                                variant="outline"
                                type="submit"
                                disabled={processing}
                            >
                                Remove from {group.displayName}
                            </Button>
                        </DialogFooter>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}

function Rename({ group }: { group: Group }) {
    return (
        <Panel title="Name">
            <Form
                {...GroupsController.rename.form(group.id)}
                options={{ preserveScroll: true }}
                className="flex flex-col gap-3"
            >
                {({ processing, errors }) => (
                    <>
                        <div className="grid gap-2">
                            <Label htmlFor="display_name">Display name</Label>
                            <Input
                                id="display_name"
                                name="display_name"
                                required
                                autoComplete="off"
                                defaultValue={group.displayName}
                                aria-invalid={
                                    errors.display_name ? true : undefined
                                }
                                aria-describedby={
                                    errors.display_name
                                        ? 'display_name-hint display_name-error'
                                        : 'display_name-hint'
                                }
                            />
                            <p
                                id="display_name-hint"
                                className="text-[13px] text-muted-foreground"
                            >
                                Apps are still sent{' '}
                                <span className="font-mono">{group.name}</span>{' '}
                                in the groups claim.
                            </p>
                            <InputError
                                id="display_name-error"
                                message={errors.display_name}
                            />
                        </div>
                        <Button
                            type="submit"
                            disabled={processing}
                            className="self-start"
                        >
                            Rename
                        </Button>
                    </>
                )}
            </Form>
        </Panel>
    );
}

function Delete({
    group,
    members,
    apps,
}: {
    group: Group;
    members: number;
    apps: number;
}) {
    const people = members === 1 ? '1 person' : `${members} people`;

    return (
        <section
            aria-label={`Delete ${group.displayName}`}
            className="flex flex-wrap items-center justify-between gap-3 rounded-card border border-line px-5 py-4"
        >
            <div className="flex max-w-[46ch] flex-col gap-1">
                <h2 className="text-[17px]">Delete {group.displayName}</h2>
                <p className="text-[13.5px] text-muted-foreground">
                    Ends every membership and takes it off every app, for good.
                </p>
            </div>
            <Dialog>
                <DialogTrigger asChild>
                    <Button variant="outline">Delete group…</Button>
                </DialogTrigger>
                <DialogContent>
                    <DialogTitle>Delete {group.displayName}?</DialogTitle>
                    <DialogDescription>
                        {members === 0
                            ? 'Nobody is in it.'
                            : `The ${people} in it leave it.`}{' '}
                        {apps === 0
                            ? 'No app is assigned to it.'
                            : 'They lose the apps it gave them, and are signed out of each one they can’t use another way.'}{' '}
                        Apps are no longer sent{' '}
                        <span className="font-mono">{group.name}</span> in the
                        groups claim. Its history in the audit log stays.
                    </DialogDescription>
                    <Form
                        {...GroupsController.destroy.form(group.id)}
                        className="flex flex-col gap-4"
                    >
                        {({ processing, errors }) => (
                            <>
                                <InputError message={errors.name} />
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
                                        Delete {group.displayName}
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
