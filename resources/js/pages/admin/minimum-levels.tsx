import { Head, Link, usePage } from '@inertiajs/react';
import Table from '@/components/table';
import { Badge } from '@/components/ui/badge';
import { Code, Panel } from '@/components/console';
import { show as app } from '@/routes/admin/apps';
import { show as group } from '@/routes/admin/groups';

type Props = {
    /** The environment sets it; null: none, the weakest level declared. */
    provider: { acr: string | null; variable: string };
    apps: { id: string; name: string; minAcr: string | null }[];
    groups: { id: number; displayName: string; minAcr: string | null }[];
};

const link =
    'rounded-sm font-semibold text-ink underline-offset-3 hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring';

function Level({ acr }: { acr: string | null }) {
    return acr ? <Badge>{acr}</Badge> : <>None of its own</>;
}

/**
 * The least level people sign in at: the provider's, read only, then each
 * app's and group's, each changed with "Apply now" on its own page. A
 * sign-in meets every one that holds it.
 */
export default function MinimumLevels() {
    const { provider, apps, groups } = usePage<Props>().props;

    return (
        <>
            <Head title="Minimum levels" />
            <div className="flex flex-col gap-1.5">
                <h1 className="text-[34px] leading-[1.08]">Minimum levels</h1>
                <p className="max-w-[60ch] text-[15px] text-muted-foreground">
                    The least level someone signs in at. A sign-in meets the
                    provider’s, the app’s and that of each group they’re in.
                </p>
            </div>

            <Panel
                title="Provider"
                aside={provider.acr ? <Badge>{provider.acr}</Badge> : undefined}
            >
                <p className="max-w-[70ch] text-[13.5px] text-soft">
                    {provider.acr
                        ? `Everyone signs in to every app at ${provider.acr} or above.`
                        : 'None: each app and group sets its own.'}{' '}
                    It comes from <Code>{provider.variable}</Code> in the
                    environment, so it changes with a deploy, not here;{' '}
                    <Code>php artisan lanyard:apply-minimum</Code> then holds
                    everyone to it at once.
                </p>
            </Panel>

            <div className="flex flex-col gap-3">
                <h2 className="text-xl">Apps</h2>
                <p className="text-[13.5px] text-muted-foreground">
                    Changed on an app’s Sign-in tab.
                </p>
                {apps.length === 0 ? (
                    <p className="text-[13.5px] text-soft">No apps yet.</p>
                ) : (
                    <Table label="Apps’ minimum levels">
                        <thead>
                            <tr>
                                <th>App</th>
                                <th>Minimum level</th>
                            </tr>
                        </thead>
                        <tbody>
                            {apps.map((item) => (
                                <tr key={item.id}>
                                    <td>
                                        <Link
                                            href={app(item.id, {
                                                query: { tab: 'sign-in' },
                                            })}
                                            className={link}
                                        >
                                            {item.name}
                                        </Link>
                                    </td>
                                    <td>
                                        <Level acr={item.minAcr} />
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </Table>
                )}
            </div>

            <div className="flex flex-col gap-3">
                <h2 className="text-xl">Groups</h2>
                <p className="text-[13.5px] text-muted-foreground">
                    Changed on a group’s page; it holds its members at every
                    app.
                </p>
                {groups.length === 0 ? (
                    <p className="text-[13.5px] text-soft">No groups yet.</p>
                ) : (
                    <Table label="Groups’ minimum levels">
                        <thead>
                            <tr>
                                <th>Group</th>
                                <th>Minimum level</th>
                            </tr>
                        </thead>
                        <tbody>
                            {groups.map((item) => (
                                <tr key={item.id}>
                                    <td>
                                        <Link
                                            href={group(item.id)}
                                            className={link}
                                        >
                                            {item.displayName}
                                        </Link>
                                    </td>
                                    <td>
                                        <Level acr={item.minAcr} />
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </Table>
                )}
            </div>
        </>
    );
}
