import { Form, Head, Link, usePage } from '@inertiajs/react';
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
import { show } from '@/routes/admin/groups';

type Props = {
    groups: {
        id: number;
        /** What the groups claim sends; it never changes. */
        name: string;
        displayName: string;
        members: number;
        /** The apps it's assigned to. */
        apps: string[];
        /** Its own minimum level; null: none of its own. */
        minAcr: string | null;
    }[];
    canManage: boolean;
};

/**
 * Every group, by name, with how many are in it, the apps it's assigned
 * to and its minimum level; each name leads to the group's page. An access
 * admin over everything, or an owner, creates one from here.
 */
export default function Groups() {
    const { groups, canManage } = usePage<Props>().props;

    return (
        <>
            <Head title="Groups" />
            <div className="flex flex-wrap items-end justify-between gap-4">
                <div className="flex flex-col gap-1.5">
                    <h1 className="text-[34px] leading-[1.08]">Groups</h1>
                    <p className="max-w-[60ch] text-[15px] text-muted-foreground">
                        Groups of people. An app assigned to a group lets its
                        members in, and apps may be sent the groups someone is
                        in.
                    </p>
                </div>
                {canManage && <Create />}
            </div>

            {groups.length === 0 ? (
                <p className="rounded-card border border-line bg-paper px-5 py-8 text-center text-sm text-soft">
                    No groups yet.
                </p>
            ) : (
                <Table label="Groups">
                    <thead>
                        <tr>
                            <th>Group</th>
                            <th>Members</th>
                            <th>Assigned apps</th>
                            <th>Minimum level</th>
                        </tr>
                    </thead>
                    <tbody>
                        {groups.map((group) => (
                            <tr key={group.id}>
                                <td>
                                    <Link
                                        href={show(group.id)}
                                        className="block rounded-sm font-semibold text-ink underline-offset-3 hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
                                    >
                                        {group.displayName}
                                    </Link>
                                    <div className="font-mono text-xs text-muted-foreground">
                                        {group.name}
                                    </div>
                                </td>
                                <td className="font-mono text-xs">
                                    {group.members}
                                </td>
                                <td>{group.apps.join(', ') || 'None'}</td>
                                <td>
                                    {group.minAcr ? (
                                        <Badge>{group.minAcr}</Badge>
                                    ) : (
                                        'None of its own'
                                    )}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </Table>
            )}
        </>
    );
}

function Create() {
    return (
        <Dialog>
            <DialogTrigger asChild>
                <Button>New group</Button>
            </DialogTrigger>
            <DialogContent>
                <DialogTitle>New group</DialogTitle>
                <DialogDescription>
                    Nobody is in it and no app is assigned to it until you add
                    them.
                </DialogDescription>
                <Form
                    {...GroupsController.store.form()}
                    className="flex flex-col gap-5"
                >
                    {({ processing, errors }) => (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor="display_name">
                                    Display name
                                </Label>
                                <Input
                                    id="display_name"
                                    name="display_name"
                                    required
                                    autoComplete="off"
                                    placeholder="Finance"
                                    aria-invalid={
                                        errors.display_name ? true : undefined
                                    }
                                    aria-describedby={
                                        errors.display_name
                                            ? 'display_name-error'
                                            : undefined
                                    }
                                />
                                <InputError
                                    id="display_name-error"
                                    message={errors.display_name}
                                />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="name">Name</Label>
                                <Input
                                    id="name"
                                    name="name"
                                    required
                                    autoComplete="off"
                                    placeholder="finance"
                                    className="font-mono"
                                    aria-invalid={
                                        errors.name ? true : undefined
                                    }
                                    aria-describedby={
                                        errors.name
                                            ? 'name-hint name-error'
                                            : 'name-hint'
                                    }
                                />
                                <p
                                    id="name-hint"
                                    className="text-[13px] text-muted-foreground"
                                >
                                    What apps are sent in the groups claim:
                                    lowercase letters, digits, - and _. It never
                                    changes.
                                </p>
                                <InputError
                                    id="name-error"
                                    message={errors.name}
                                />
                            </div>
                            <DialogFooter className="gap-2">
                                <DialogClose asChild>
                                    <Button variant="outline" type="button">
                                        Cancel
                                    </Button>
                                </DialogClose>
                                <Button type="submit" disabled={processing}>
                                    Create group
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}
