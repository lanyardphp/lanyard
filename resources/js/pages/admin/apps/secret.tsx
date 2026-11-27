import { Head, Link, usePage } from '@inertiajs/react';
import CopyButton from '@/components/copy-button';
import { Button } from '@/components/ui/button';
import { show } from '@/routes/admin/apps';

type Props = {
    app: { id: string; name: string };
    secret: string;
    /** Just registered, rather than given a new secret. */
    created: boolean;
    /** Until when the secret it replaces keeps working; null: it stopped. */
    previousSecretUntil: string | null;
};

/**
 * An app's secret, shown this once: the server sent it with the response
 * that made it, kept none of it and told the browser to store none of it.
 * Reloading lands on the app's page, without it.
 */
export default function Secret() {
    const { app, secret, created, previousSecretUntil } =
        usePage<Props>().props;

    return (
        <>
            <Head
                title={
                    created
                        ? `${app.name} is registered`
                        : `A new secret for ${app.name}`
                }
            />
            <div className="flex flex-col gap-1.5">
                <h1 className="text-[34px] leading-[1.08]">
                    {created
                        ? `${app.name} is registered`
                        : `A new secret for ${app.name}`}
                </h1>
                <p className="max-w-[60ch] text-[15px] text-muted-foreground">
                    Copy the secret into {app.name} now. Lanyard keeps only a
                    hash, so this is the only time it’s shown.
                </p>
            </div>

            <section
                aria-label="Credentials"
                className="max-w-[760px] rounded-card border border-line bg-paper"
            >
                <dl>
                    {[
                        ['Client ID', app.id, 'client ID'],
                        ['Client secret', secret, 'client secret'],
                    ].map(([term, value, label]) => (
                        <div
                            key={term}
                            className="grid grid-cols-[minmax(120px,30%)_1fr] items-start gap-x-4 gap-y-1.5 border-b border-hairline px-5 py-3 text-[13.5px] last:border-b-0"
                        >
                            <dt className="text-muted-foreground">{term}</dt>
                            <dd className="flex flex-wrap items-center gap-2">
                                <span className="font-mono text-[12.5px] wrap-anywhere text-ink">
                                    {value}
                                </span>
                                <CopyButton value={value} label={label} />
                            </dd>
                        </div>
                    ))}
                </dl>
                {!created && (
                    <p className="border-t border-hairline px-5 py-3 text-[13.5px] text-soft">
                        {previousSecretUntil
                            ? `The secret it replaces keeps working until ${new Date(previousSecretUntil).toLocaleString([], { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' })}.`
                            : 'The secret it replaces has stopped working.'}
                    </p>
                )}
            </section>

            <Button asChild className="self-start">
                <Link href={show(app.id)}>Done</Link>
            </Button>
        </>
    );
}
