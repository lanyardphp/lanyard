import { Form, Head, Link, usePage } from '@inertiajs/react';
import { useState } from 'react';
import LockoutsController from '@/actions/App/Http/Controllers/Admin/LockoutsController';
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
import { factorName, fullDate } from '@/keyring/format';
import { dateTime } from '@/components/console';
import { show as personPage } from '@/routes/admin/people';

type Person = {
    id: string;
    name: string;
    email: string;
    locks: {
        factor: string;
        /** Refused from every browser, not only those they haven't signed in from. */
        everywhere: boolean;
        since: string | null;
    }[];
    canUnlock: boolean;
};

type Props = { people: Person[] };

/**
 * Who is refused a way of signing in for too many failures in a row, and
 * since when. An access admin over everything, or an owner, unlocks them.
 */
export default function Lockouts() {
    const { people } = usePage<Props>().props;

    return (
        <>
            <Head title="Lockouts" />
            <div className="flex flex-col gap-1.5">
                <h1 className="text-[34px] leading-[1.08]">Lockouts</h1>
                <p className="max-w-[60ch] text-[15px] text-muted-foreground">
                    People refused a way of signing in after too many failures
                    in a row. A lock a risk check placed lasts a short while and
                    isn’t listed; unlocking someone lifts that too.
                </p>
            </div>

            {people.length === 0 ? (
                <p className="rounded-card border border-line bg-paper px-5 py-8 text-center text-sm text-soft">
                    Nobody is locked out.
                </p>
            ) : (
                <Table label="Locked out">
                    <thead>
                        <tr>
                            <th>Person</th>
                            <th>Refused</th>
                            <th>
                                <span className="sr-only">Actions</span>
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        {people.map((person) => (
                            <tr key={person.id}>
                                <td>
                                    <Link
                                        href={personPage(person.id)}
                                        className="block rounded-sm font-semibold text-ink underline-offset-3 hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
                                    >
                                        {person.name}
                                    </Link>
                                    <div className="text-[12.5px] text-muted-foreground">
                                        {person.email}
                                    </div>
                                </td>
                                <td>
                                    <ul className="flex flex-col gap-1">
                                        {person.locks.map((lock) => (
                                            <li key={lock.factor}>
                                                <b className="font-semibold text-ink">
                                                    {factorName(
                                                        lock.factor,
                                                    ).replace(/^./, (first) =>
                                                        first.toUpperCase(),
                                                    )}
                                                </b>{' '}
                                                {lock.everywhere
                                                    ? 'from every browser'
                                                    : 'from browsers they haven’t used'}
                                                {lock.since && (
                                                    <span
                                                        className="text-muted-foreground"
                                                        title={fullDate(
                                                            lock.since,
                                                        )}
                                                    >
                                                        {' '}
                                                        since{' '}
                                                        {dateTime(lock.since)}
                                                    </span>
                                                )}
                                            </li>
                                        ))}
                                    </ul>
                                </td>
                                <td className="text-right">
                                    {person.canUnlock && (
                                        <Unlock person={person} />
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

function Unlock({ person }: { person: Person }) {
    const [open, setOpen] = useState(false);

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button variant="outline" size="sm">
                    Unlock…<span className="sr-only"> {person.name}</span>
                </Button>
            </DialogTrigger>
            <DialogContent>
                <DialogTitle>Unlock {person.name}?</DialogTitle>
                <DialogDescription>
                    Each way of signing in they’re refused works again, and
                    whoever has been guessing gets new tries. Make sure it’s
                    them asking.
                </DialogDescription>
                <Form
                    {...LockoutsController.unlock.form(person.id)}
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
                                Unlock {person.name}
                            </Button>
                        </DialogFooter>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}
