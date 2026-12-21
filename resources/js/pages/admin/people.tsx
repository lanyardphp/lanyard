import { Form, Head, Link, usePage } from '@inertiajs/react';
import PeopleController from '@/actions/App/Http/Controllers/Admin/PeopleController';
import InputError from '@/components/input-error';
import Table from '@/components/table';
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
import { factorList } from '@/keyring/format';
import { people } from '@/routes/admin';
import { show } from '@/routes/admin/people';

type Props = {
    search: string;
    people: {
        id: string;
        name: string;
        email: string;
        groups: string[];
        /** Their sign-in methods beside a password and recovery codes. */
        factors: string[];
    }[];
    /** More people than the list shows. */
    more: boolean;
    canInvite: boolean;
};

/**
 * Everyone with an account, by name, found by a part of their name or
 * email address; each name leads to the person's page. An access admin
 * over everything, or an owner, invites an address from here.
 */
export default function People() {
    const props = usePage<Props>().props;

    return (
        <>
            <Head title="People" />
            <div className="flex flex-wrap items-end justify-between gap-4">
                <div className="flex flex-col gap-1.5">
                    <h1 className="text-[34px] leading-[1.08]">People</h1>
                    <p className="max-w-[60ch] text-[15px] text-muted-foreground">
                        Everyone with an account here, with their groups and how
                        they sign in.
                    </p>
                </div>
                {props.canInvite && <Invite />}
            </div>

            <Form
                {...people.form()}
                options={{ preserveState: true }}
                role="search"
                className="flex max-w-[480px] items-end gap-2"
            >
                <div className="grid flex-1 gap-1.5">
                    <Label htmlFor="q">Search people</Label>
                    <Input
                        id="q"
                        name="q"
                        type="search"
                        defaultValue={props.search}
                        placeholder="A name or an email address"
                    />
                </div>
                <Button type="submit" variant="outline">
                    Search
                </Button>
            </Form>

            {props.people.length === 0 ? (
                <p className="rounded-card border border-line bg-paper px-5 py-8 text-center text-sm text-soft">
                    {props.search
                        ? `Nobody’s name or email address has “${props.search}” in it.`
                        : 'Nobody has an account yet.'}
                </p>
            ) : (
                <Table label="People">
                    <thead>
                        <tr>
                            <th>Person</th>
                            <th>Groups</th>
                            <th>Sign-in methods</th>
                        </tr>
                    </thead>
                    <tbody>
                        {props.people.map((person) => (
                            <tr key={person.id}>
                                <td>
                                    <Link
                                        href={show(person.id)}
                                        className="block rounded-sm font-semibold text-ink underline-offset-3 hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
                                    >
                                        {person.name}
                                    </Link>
                                    <div className="text-[12.5px] text-muted-foreground">
                                        {person.email}
                                    </div>
                                </td>
                                <td>{person.groups.join(', ') || 'None'}</td>
                                <td>
                                    {person.factors.length === 0
                                        ? 'Password only'
                                        : `Password and ${factorList(person.factors)}`}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </Table>
            )}

            {props.more && (
                <p className="text-[13.5px] text-soft">
                    These are the first 100 by name. Search to find anyone else.
                </p>
            )}
        </>
    );
}

function Invite() {
    return (
        <Dialog>
            <DialogTrigger asChild>
                <Button>Invite person</Button>
            </DialogTrigger>
            <DialogContent>
                <DialogTitle>Invite someone</DialogTitle>
                <DialogDescription>
                    The next page shows a link that lets this address alone make
                    an account. Nothing is emailed: you send it to them.
                </DialogDescription>
                <Form
                    {...PeopleController.invite.form()}
                    className="flex flex-col gap-5"
                >
                    {({ processing, errors }) => (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor="email">Work email</Label>
                                <Input
                                    id="email"
                                    name="email"
                                    type="email"
                                    required
                                    autoComplete="off"
                                    aria-invalid={
                                        errors.email ? true : undefined
                                    }
                                    aria-describedby={
                                        errors.email ? 'email-error' : undefined
                                    }
                                />
                                <InputError
                                    id="email-error"
                                    message={errors.email}
                                />
                            </div>
                            <DialogFooter className="gap-2">
                                <DialogClose asChild>
                                    <Button variant="outline" type="button">
                                        Cancel
                                    </Button>
                                </DialogClose>
                                <Button type="submit" disabled={processing}>
                                    Make the link
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}
