import { Head, Link, usePage } from '@inertiajs/react';
import CopyButton from '@/components/copy-button';
import { Button } from '@/components/ui/button';
import { people } from '@/routes/admin';

type Props = {
    email: string;
    link: string;
    /** How many days the link works. */
    days: number;
};

/**
 * An invitation link, shown this once: the server sent it with the
 * response that made it and told the browser to keep none of it.
 * Reloading lands on People, without it.
 */
export default function Invited() {
    const { email, link, days } = usePage<Props>().props;

    return (
        <>
            <Head title={`An invitation for ${email}`} />
            <div className="flex flex-col gap-1.5">
                <h1 className="text-[34px] leading-[1.08]">
                    An invitation for {email}
                </h1>
                <p className="max-w-[60ch] text-[15px] text-muted-foreground">
                    Send them this link. It lets this address alone make an
                    account, for {days} days, and the address is verified as
                    they do. Nothing is emailed, and the link isn’t shown again.
                </p>
            </div>

            <section
                aria-label="Invitation link"
                className="flex max-w-[760px] flex-wrap items-center gap-2 rounded-card border border-line bg-paper px-5 py-3"
            >
                <span className="font-mono text-[12.5px] wrap-anywhere text-ink">
                    {link}
                </span>
                <CopyButton value={link} label="invitation link" />
            </section>

            <Button asChild className="self-start">
                <Link href={people()}>Done</Link>
            </Button>
        </>
    );
}
