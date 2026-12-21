import { Form, Head, usePage } from '@inertiajs/react';
import { useState, type ReactNode } from 'react';
import SigningKeysController from '@/actions/App/Http/Controllers/Admin/SigningKeysController';
import { when } from '@/components/console';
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

type Key = {
    kid: string;
    state: 'current' | 'next' | 'retired';
    retiredAt: string | null;
};

type Props = {
    /** The current key first, then the next, then the retired ones, newest first. */
    keys: Key[];
    /** An owner: rotating and revoking. */
    canManage: boolean;
};

const STATES = { current: 'Current', next: 'Next', retired: 'Retired' };

function Code({ children }: { children: ReactNode }) {
    return (
        <code className="rounded-[5px] bg-ground-2 px-1.5 py-px font-mono text-[12.5px] wrap-anywhere text-soft">
            {children}
        </code>
    );
}

/**
 * The console's signing keys: every key in the JWKS with its state. An
 * owner rotates them and revokes a retired one; the current and next keys
 * are revoked from the terminal.
 */
export default function Keys() {
    const { keys, canManage } = usePage<Props>().props;
    const current = keys.find((key) => key.state === 'current');
    const next = keys.find((key) => key.state === 'next');

    return (
        <>
            <Head title="Signing keys" />
            <div className="flex flex-wrap items-end justify-between gap-4">
                <div className="flex flex-col gap-1.5">
                    <h1 className="text-[34px] leading-[1.08]">Signing keys</h1>
                    <p className="max-w-[60ch] text-[15px] text-muted-foreground">
                        The current key signs ID and logout tokens. The next one
                        is published already, so apps have it before it takes
                        over. Retired keys stay published while tokens they
                        signed may still come back. Or from the terminal:{' '}
                        <Code>php artisan lanyard:keys:rotate</Code>
                    </p>
                </div>
                {canManage && <Rotate current={current} next={next} />}
            </div>

            {keys.length === 0 ? (
                <p className="rounded-card border border-line bg-paper px-5 py-8 text-center text-sm text-soft">
                    No signing keys yet. Rotating makes the first two.
                </p>
            ) : (
                <Table label="Signing keys">
                    <thead>
                        <tr>
                            <th>Key ID</th>
                            <th>State</th>
                            <th>Retired</th>
                            {canManage && (
                                <th>
                                    <span className="sr-only">Revoke</span>
                                </th>
                            )}
                        </tr>
                    </thead>
                    <tbody>
                        {keys.map((key) => (
                            <tr key={key.kid}>
                                <td className="font-mono text-[12.5px] break-all text-ink">
                                    {key.kid}
                                </td>
                                <td>
                                    <Badge
                                        variant={
                                            key.state === 'current'
                                                ? 'default'
                                                : 'outline'
                                        }
                                    >
                                        {STATES[key.state]}
                                    </Badge>
                                </td>
                                <td className="whitespace-nowrap">
                                    {key.retiredAt
                                        ? when(key.retiredAt)
                                        : 'Not retired'}
                                </td>
                                {canManage && (
                                    <td className="text-right">
                                        {key.state === 'retired' && (
                                            <Revoke kid={key.kid} />
                                        )}
                                    </td>
                                )}
                            </tr>
                        ))}
                    </tbody>
                </Table>
            )}

            {canManage && (
                <p className="max-w-[70ch] text-[13.5px] text-muted-foreground">
                    A current or next key that may have leaked is revoked from
                    the terminal: <Code>php artisan lanyard:keys:revoke</Code>
                </p>
            )}
        </>
    );
}

function Rotate({ current, next }: { current?: Key; next?: Key }) {
    // Open until the rotation is done: the page stays the same, so nothing
    // else would close it.
    const [open, setOpen] = useState(false);

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button>Rotate keys…</Button>
            </DialogTrigger>
            <DialogContent>
                <DialogTitle>Rotate the signing keys?</DialogTitle>
                <DialogDescription>
                    {next ? (
                        <>
                            The next key, <Code>{next.kid}</Code>, signs from
                            now on.
                        </>
                    ) : (
                        'A new key signs from now on.'
                    )}{' '}
                    {current && (
                        <>
                            The current key, <Code>{current.kid}</Code>, is
                            retired and stays published, so tokens it signed are
                            still accepted.
                        </>
                    )}{' '}
                    A new next key is published.
                </DialogDescription>
                <Form
                    {...SigningKeysController.rotate.form()}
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
                                Rotate keys
                            </Button>
                        </DialogFooter>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}

function Revoke({ kid }: { kid: string }) {
    return (
        <Dialog>
            <DialogTrigger asChild>
                <Button variant="outline" aria-label={`Revoke key ${kid}`}>
                    Revoke…
                </Button>
            </DialogTrigger>
            <DialogContent>
                <DialogTitle>Revoke this key?</DialogTitle>
                <DialogDescription>
                    <Code>{kid}</Code> leaves the JWKS at once: apps stop
                    accepting tokens it signed, and an ID token it signed is no
                    longer taken as a logout hint here. Revoke a key that may
                    have leaked; otherwise it goes on its own once nothing it
                    signed can come back.
                </DialogDescription>
                <Form {...SigningKeysController.revoke.form(kid)}>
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
                                Revoke key
                            </Button>
                        </DialogFooter>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}
