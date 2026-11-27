import { Form, Head, Link, usePage } from '@inertiajs/react';
import { useState, type ReactNode } from 'react';
import AppsController from '@/actions/App/Http/Controllers/Admin/AppsController';
import AssignmentsController from '@/actions/App/Http/Controllers/Admin/AssignmentsController';
import { until } from '@/components/admin-roles';
import CopyButton from '@/components/copy-button';
import InputError from '@/components/input-error';
import { Tab, Tabs } from '@/components/link-tabs';
import Table from '@/components/table';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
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
import WireStrip from '@/components/wire-strip';
import { type App, Panel, when } from '@/pages/admin/apps';
import { apps, requests } from '@/routes/admin';
import type { RouteFormDefinition } from '@/wayfinder';
import { show } from '@/routes/admin/apps';

type Detail = App & {
    confidential: boolean;
    metadataDocument: boolean;
    redirectUris: string[];
    postLogoutRedirectUris: string[];
    backchannelLogoutUri: string | null;
    scopes: string[];
    claims: { claim: string; path: string }[];
    /** Shared with the other apps of one product; null: a sector of its own. */
    sector: string | null;
    /** Its own minimum level; null: none of its own. */
    minAcr: string | null;
    initiateLoginUri: string | null;
    refreshTokens: boolean;
    firstParty: boolean;
    everyone: boolean;
    requestable: boolean;
    previousSecretUntil: string | null;
};

type Props = {
    tab: 'overview' | 'access' | 'sign-in' | 'signals' | 'activity';
    app: Detail;
    levels: string[];
    who: {
        groups: { id: number; name: string; until: string | null }[];
        people: {
            id: string;
            name: string;
            until: string | null;
            /** Never one's own access, and only an owner an admin's. */
            canRemove: boolean;
        }[];
    };
    /** The groups the admin may give access to; none unless they may. */
    groups: { id: number; displayName: string }[];
    waiting: number;
    stream: {
        status: string;
        delivery: 'Push' | 'Poll';
        endpointUrl: string | null;
        events: string[];
    } | null;
    deliveries: { at: string; delivered: boolean }[];
    activity: { at: string; action: string; actor: string | null }[];
    can: {
        changeSettings: boolean;
        manageAccess: boolean;
        makeFirstParty: boolean;
        rotateSecret: boolean;
        retire: boolean;
    };
};

const TABS = [
    { tab: 'overview', label: 'Overview' },
    { tab: 'access', label: 'Access' },
    { tab: 'sign-in', label: 'Sign-in' },
    { tab: 'signals', label: 'Logout and signals' },
    { tab: 'activity', label: 'Activity' },
] as const;

/** A date and time, "27 Nov, 10:02", in the viewer's zone. */
export function dateTime(at: string): string {
    return new Date(at).toLocaleString([], {
        day: 'numeric',
        month: 'short',
        hour: '2-digit',
        minute: '2-digit',
        hourCycle: 'h23',
    });
}

function Code({ children }: { children: ReactNode }) {
    return (
        <code className="rounded-[5px] bg-ground-2 px-1.5 py-px font-mono text-[12.5px] text-soft">
            {children}
        </code>
    );
}

/**
 * One app in the console: its kind, level and signals in the header, then
 * its tabs. Overview shows everything at a glance with "Make a new secret…"
 * and "Retire app…"; Access and Sign-in hold the forms the admin's roles
 * allow; Logout and signals shows the recent logout tokens; Activity is its
 * audit log.
 */
export default function Show() {
    const props = usePage<Props>().props;
    const { app, tab } = props;

    return (
        <>
            <Head title={app.name} />
            <nav
                aria-label="Breadcrumb"
                className="text-[13.5px] text-muted-foreground"
            >
                <Link
                    href={apps()}
                    className="text-soft underline underline-offset-3"
                >
                    Apps
                </Link>{' '}
                <span aria-hidden="true">/</span> {app.name}
            </nav>

            <div className="flex flex-wrap items-center justify-between gap-4">
                <div className="flex items-center gap-3.5">
                    <span
                        aria-hidden="true"
                        className="grid size-11 flex-none place-items-center rounded-[9px] border border-hairline bg-ground-2 text-[17px] font-semibold text-ink"
                    >
                        {app.name.charAt(0).toUpperCase()}
                    </span>
                    <div className="flex flex-col gap-1">
                        <h1 className="text-[34px] leading-[1.08]">
                            {app.name}
                        </h1>
                        <div className="flex flex-wrap items-center gap-2 text-sm text-muted-foreground">
                            {app.host}
                            <Badge variant="outline">{app.kind}</Badge>
                            <Badge
                                variant={
                                    app.minimumRaised && !app.retired
                                        ? 'default'
                                        : 'outline'
                                }
                            >
                                {app.minimumLevel}
                            </Badge>
                            <Badge
                                variant={
                                    app.signals === 'Stream on'
                                        ? 'default'
                                        : 'outline'
                                }
                            >
                                {app.signals ??
                                    (app.retiredAt
                                        ? `Retired ${when(app.retiredAt)}`
                                        : 'Retired')}
                            </Badge>
                        </div>
                    </div>
                </div>
                <div className="flex flex-wrap gap-2">
                    {app.initiateLoginUri && !app.retired && (
                        <Button variant="outline" asChild>
                            <a href={app.initiateLoginUri}>Open {app.name}</a>
                        </Button>
                    )}
                    {mayGiveAccess(props) && tab !== 'access' && (
                        <Button asChild>
                            <Link
                                href={show(app.id, {
                                    query: { tab: 'access' },
                                })}
                            >
                                Give access
                            </Link>
                        </Button>
                    )}
                </div>
            </div>

            {app.retired && (
                <p className="rounded-card border border-line bg-paper px-5 py-4 text-sm text-soft">
                    {app.name} is retired
                    {app.retiredAt && ` since ${dateTime(app.retiredAt)}`}: it
                    signs nobody in, and its client ID never signs in again. Its
                    history and access records stay.
                </p>
            )}

            <Tabs aria-label={`${app.name} sections`}>
                {TABS.map((item) => (
                    <Tab
                        key={item.tab}
                        href={show(
                            app.id,
                            item.tab === 'overview'
                                ? undefined
                                : { query: { tab: item.tab } },
                        )}
                        current={tab === item.tab}
                    >
                        {item.label}
                    </Tab>
                ))}
            </Tabs>

            {tab === 'overview' && <Overview {...props} />}
            {tab === 'access' && (
                <div className="grid grid-cols-[repeat(auto-fit,minmax(min(380px,100%),1fr))] items-start gap-5">
                    {props.can.manageAccess ? (
                        <AccessForm {...props} />
                    ) : (
                        <AccessSummary app={app} />
                    )}
                    <div className="flex min-w-0 flex-col gap-5">
                        <WhoHasAccess {...props} editable />
                        {mayGiveAccess(props) && <GiveAccess {...props} />}
                    </div>
                </div>
            )}
            {tab === 'sign-in' && (
                <div className="grid grid-cols-[repeat(auto-fit,minmax(min(380px,100%),1fr))] items-start gap-5">
                    {props.can.changeSettings ? (
                        <SignInForm {...props} />
                    ) : (
                        <SignInCard app={app} />
                    )}
                    {props.can.changeSettings && <SignInCard app={app} fixed />}
                </div>
            )}
            {tab === 'signals' && (
                <div className="flex max-w-[760px] flex-col gap-3">
                    <LogoutCard {...props} />
                    <p className="text-[13.5px] text-muted-foreground">
                        Its stream changes from the terminal:{' '}
                        <Code>php artisan lanyard:client-settings</Code> with{' '}
                        <Code>--ssf-push=</Code>, <Code>--ssf-poll</Code> or{' '}
                        <Code>--ssf=none</Code>.
                    </p>
                </div>
            )}
            {tab === 'activity' && <Activity {...props} />}
        </>
    );
}

function Overview(props: Props) {
    return (
        <div className="grid grid-cols-[repeat(auto-fit,minmax(min(380px,100%),1fr))] items-start gap-5">
            <div className="flex min-w-0 flex-col gap-5">
                <Credentials {...props} />
                <SignInCard app={props.app} />
            </div>
            <div className="flex min-w-0 flex-col gap-5">
                <WhoHasAccess {...props} />
                <LogoutCard {...props} />
                {props.can.retire && <Retire app={props.app} />}
            </div>
        </div>
    );
}

/** A paper card named by its heading, with a list of terms. */
function Card({
    title,
    aside,
    children,
}: {
    title: string;
    aside?: ReactNode;
    children: ReactNode;
}) {
    return (
        <section
            aria-label={title}
            className="min-w-0 rounded-card border border-line bg-paper"
        >
            <div className="flex items-center justify-between gap-3 px-5 py-4">
                <h2 className="text-[19px]">{title}</h2>
                {aside}
            </div>
            {children}
        </section>
    );
}

function Row({ term, children }: { term: string; children: ReactNode }) {
    return (
        <div className="grid grid-cols-[minmax(120px,36%)_1fr] items-start gap-x-4 gap-y-1.5 border-t border-hairline px-5 py-3 text-[13.5px]">
            <dt className="text-muted-foreground">{term}</dt>
            <dd className="min-w-0 text-soft">{children}</dd>
        </div>
    );
}

function Uris({ uris, none }: { uris: string[]; none: string }) {
    return uris.length === 0 ? (
        none
    ) : (
        <span className="flex flex-col gap-1 font-mono text-[12.5px] wrap-anywhere">
            {uris.map((uri) => (
                <span key={uri}>{uri}</span>
            ))}
        </span>
    );
}

function Credentials({ app, can }: Props) {
    return (
        <Card title="Credentials">
            <dl>
                <Row term="Client ID">
                    <span className="flex flex-wrap items-center gap-2">
                        <span className="font-mono text-[12.5px] wrap-anywhere text-ink">
                            {app.id}
                        </span>
                        <CopyButton value={app.id} label="client ID" />
                    </span>
                </Row>
                <Row term="Client secret">
                    {app.confidential ? (
                        <span className="flex flex-col items-start gap-2">
                            <span>
                                Shown once, when it was made. {app.name} has it;
                                Lanyard keeps only a hash.
                                {app.previousSecretUntil &&
                                    ` The one before it works until ${dateTime(app.previousSecretUntil)}.`}
                            </span>
                            {can.rotateSecret && <NewSecret app={app} />}
                        </span>
                    ) : (
                        'None: it signs people in with PKCE.'
                    )}
                </Row>
                <Row term="Redirect URIs">
                    <Uris uris={app.redirectUris} none="None" />
                </Row>
                <Row term="After logout">
                    <Uris uris={app.postLogoutRedirectUris} none="None" />
                </Row>
            </dl>
        </Card>
    );
}

function NewSecret({ app }: { app: Detail }) {
    return (
        <Dialog>
            <DialogTrigger asChild>
                <Button variant="outline" size="sm">
                    Make a new secret…
                </Button>
            </DialogTrigger>
            <DialogContent>
                <DialogTitle>Make a new secret for {app.name}?</DialogTitle>
                <DialogDescription>
                    The new secret is shown once, on the next page. {app.name}{' '}
                    needs it before the current one stops working.
                </DialogDescription>
                <Form
                    {...AppsController.rotateSecret.form(app.id)}
                    className="flex flex-col gap-5"
                >
                    {({ processing, errors }) => (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor="keep_previous_for">
                                    The current secret
                                </Label>
                                <select
                                    id="keep_previous_for"
                                    name="keep_previous_for"
                                    required
                                    defaultValue=""
                                    aria-invalid={
                                        errors.keep_previous_for
                                            ? true
                                            : undefined
                                    }
                                    aria-describedby={
                                        errors.keep_previous_for
                                            ? 'keep_previous_for-error'
                                            : undefined
                                    }
                                    className="h-9 rounded-md border border-input bg-field px-3 text-sm focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring aria-invalid:border-foreground aria-invalid:ring-1 aria-invalid:ring-foreground"
                                >
                                    <option value="" disabled>
                                        Choose when it stops
                                    </option>
                                    <option value="0">Stops working now</option>
                                    <option value="1">
                                        Keeps working for 1 hour
                                    </option>
                                    <option value="24">
                                        Keeps working for 24 hours
                                    </option>
                                    <option value="168">
                                        Keeps working for 7 days
                                    </option>
                                </select>
                                <InputError
                                    id="keep_previous_for-error"
                                    message={
                                        errors.keep_previous_for ??
                                        errors.secret
                                    }
                                />
                            </div>
                            <DialogFooter className="gap-2">
                                <DialogClose asChild>
                                    <Button variant="outline" type="button">
                                        Cancel
                                    </Button>
                                </DialogClose>
                                <Button type="submit" disabled={processing}>
                                    Make a new secret
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}

/** Its sign-in settings as they are; `fixed` shows only those the form doesn't change. */
function SignInCard({ app, fixed = false }: { app: Detail; fixed?: boolean }) {
    return (
        <Card title={fixed ? 'Set from the terminal' : 'Sign-in'}>
            <dl>
                {!fixed && (
                    <>
                        <Row term="Minimum level">
                            <span className="flex flex-col items-start gap-1.5">
                                <Badge
                                    variant={
                                        app.minimumRaised
                                            ? 'default'
                                            : 'outline'
                                    }
                                >
                                    {app.minimumLevel}
                                </Badge>
                                {app.minAcr
                                    ? 'Its own minimum.'
                                    : 'The provider’s minimum: it has none of its own.'}
                            </span>
                        </Row>
                        {!app.metadataDocument && (
                            <>
                                <Row term="Consent">
                                    {app.firstParty
                                        ? 'Not asked: people sign in without being asked to consent.'
                                        : 'Asked: each person consents before it gets anything.'}
                                </Row>
                                <Row term="Refresh tokens">
                                    {app.refreshTokens
                                        ? 'Given with each sign-in'
                                        : 'None'}
                                </Row>
                                <Row term="Launcher">
                                    {app.initiateLoginUri ? (
                                        <span className="font-mono text-[12.5px] wrap-anywhere">
                                            {app.initiateLoginUri}
                                        </span>
                                    ) : (
                                        'Not in the launcher'
                                    )}
                                </Row>
                            </>
                        )}
                    </>
                )}
                <Row term="Scopes">
                    <span className="font-mono text-[12.5px]">
                        {app.scopes.join(' ')}
                    </span>
                </Row>
                <Row term="Claims">
                    {app.claims.length === 0 ? (
                        'None of its own'
                    ) : (
                        <span className="flex flex-col gap-1">
                            {app.claims.map(({ claim, path }) => (
                                <span key={claim}>
                                    <span className="font-mono text-[12.5px]">
                                        {claim}
                                    </span>{' '}
                                    · from{' '}
                                    <span className="font-mono text-[12.5px]">
                                        {path}
                                    </span>
                                </span>
                            ))}
                        </span>
                    )}
                </Row>
                <Row term="Subject">
                    {app.sector
                        ? `Pairwise, shared with the other apps in ${app.sector}.`
                        : `Pairwise. ${app.name} sees its own ID for each person, never the one other apps see.`}
                </Row>
            </dl>
            {fixed && (
                <p className="border-t border-hairline px-5 py-3 text-[13.5px] text-muted-foreground">
                    Claims and resources change with{' '}
                    <Code>php artisan lanyard:client-settings</Code>.
                </p>
            )}
        </Card>
    );
}

function SignInForm({ app, levels, can }: Props) {
    return (
        <Card title="Sign-in">
            <Form
                {...AppsController.updateSettings.form(app.id)}
                options={{ preserveScroll: true }}
                className="flex flex-col gap-5 border-t border-hairline px-5 py-4"
            >
                {({ processing, errors }) => (
                    <>
                        <div className="grid gap-2">
                            <Label htmlFor="min_acr">Minimum level</Label>
                            <select
                                id="min_acr"
                                name="min_acr"
                                defaultValue={app.minAcr ?? ''}
                                aria-invalid={errors.min_acr ? true : undefined}
                                aria-describedby={
                                    errors.min_acr ? 'min_acr-error' : undefined
                                }
                                className="h-9 rounded-md border border-input bg-field px-3 text-sm focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring aria-invalid:border-foreground aria-invalid:ring-1 aria-invalid:ring-foreground sm:max-w-xs"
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
                            Signs everyone out of {app.name}, so each signs in
                            again at this level. Otherwise it applies at their
                            next sign-in.
                        </CheckboxField>
                        {!app.metadataDocument && (
                            <>
                                <div className="grid gap-2">
                                    <Label htmlFor="initiate_login_uri">
                                        Launcher link
                                    </Label>
                                    <Input
                                        id="initiate_login_uri"
                                        name="initiate_login_uri"
                                        type="url"
                                        defaultValue={
                                            app.initiateLoginUri ?? ''
                                        }
                                        aria-invalid={
                                            errors.initiate_login_uri
                                                ? true
                                                : undefined
                                        }
                                        aria-describedby={
                                            errors.initiate_login_uri
                                                ? 'initiate_login_uri-error'
                                                : 'initiate_login_uri-hint'
                                        }
                                    />
                                    <p
                                        id="initiate_login_uri-hint"
                                        className="text-[13px] text-muted-foreground"
                                    >
                                        Where people's apps page opens it, on
                                        the origin of one of its redirect URIs.
                                        Empty leaves it out.
                                    </p>
                                    <InputError
                                        id="initiate_login_uri-error"
                                        message={errors.initiate_login_uri}
                                    />
                                </div>
                                <CheckboxField
                                    name="refresh_tokens"
                                    label="Refresh tokens"
                                    defaultChecked={app.refreshTokens}
                                >
                                    One with each sign-in, each working once;
                                    none outlives the person's session here.
                                </CheckboxField>
                                {can.makeFirstParty ? (
                                    <CheckboxField
                                        name="third_party"
                                        label="Ask people to consent"
                                        defaultChecked={!app.firstParty}
                                    >
                                        Each person consents before it gets
                                        anything, as for an app another
                                        organisation runs.
                                    </CheckboxField>
                                ) : (
                                    <input
                                        type="hidden"
                                        name="third_party"
                                        value={app.firstParty ? '0' : '1'}
                                    />
                                )}
                            </>
                        )}
                        <InputError
                            message={
                                errors.stream ??
                                errors.refresh_tokens ??
                                errors.first_party
                            }
                        />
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
        </Card>
    );
}

function CheckboxField({
    name,
    label,
    defaultChecked = false,
    children,
}: {
    name: string;
    label: string;
    defaultChecked?: boolean;
    children: ReactNode;
}) {
    return (
        <div className="flex items-start gap-3">
            <Checkbox
                id={name}
                name={name}
                value="1"
                defaultChecked={defaultChecked}
                className="mt-0.5"
                aria-describedby={`${name}-hint`}
            />
            <div className="grid gap-1.5">
                <Label htmlFor={name}>{label}</Label>
                <p
                    id={`${name}-hint`}
                    className="text-[13px] text-muted-foreground"
                >
                    {children}
                </p>
            </div>
        </div>
    );
}

function AccessSummary({ app }: { app: Detail }) {
    return (
        <Card title="Who may use it">
            <dl>
                <Row term="Who">{app.access}</Row>
                <Row term="Asking for access">
                    {app.requestable ? 'Others may ask' : 'Nobody may ask'}
                </Row>
            </dl>
        </Card>
    );
}

function AccessForm({ app }: Props) {
    return (
        <Card title="Who may use it">
            <Form
                {...AppsController.updateAccess.form(app.id)}
                options={{ preserveScroll: true }}
                className="flex flex-col gap-5 border-t border-hairline px-5 py-4"
            >
                {({ processing, errors }) => (
                    <>
                        <fieldset
                            className="grid gap-3"
                            aria-describedby={
                                errors.access ? 'access-error' : undefined
                            }
                        >
                            <legend className="mb-1 text-[13px] font-medium text-foreground/80">
                                Who may use {app.name}
                            </legend>
                            {(
                                [
                                    [
                                        'everyone',
                                        'Everyone',
                                        'Anyone who can sign in here.',
                                    ],
                                    [
                                        'assigned',
                                        'Only those given access',
                                        'The groups and people assigned to it.',
                                    ],
                                ] as const
                            ).map(([value, label, hint]) => (
                                <label
                                    key={value}
                                    className="flex items-start gap-3 text-sm"
                                >
                                    <input
                                        type="radio"
                                        name="access"
                                        value={value}
                                        defaultChecked={
                                            app.everyone ===
                                            (value === 'everyone')
                                        }
                                        className="mt-0.5 size-4 accent-ink focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
                                    />
                                    <span className="grid gap-1">
                                        <span className="font-medium text-ink">
                                            {label}
                                        </span>
                                        <span className="text-[13px] text-muted-foreground">
                                            {hint}
                                        </span>
                                    </span>
                                </label>
                            ))}
                            <InputError
                                id="access-error"
                                message={errors.access}
                            />
                        </fieldset>
                        <CheckboxField
                            name="requestable"
                            label="Others may ask for access"
                            defaultChecked={app.requestable}
                        >
                            Someone it doesn't admit can ask from its no-access
                            page; an access admin decides.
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
        </Card>
    );
}

/** Whether the admin gives access here: to an app that admits only those given it, and not to an agent, which each person allows. */
function mayGiveAccess({ app, can }: Props): boolean {
    return can.manageAccess && !app.everyone && !app.metadataDocument;
}

function WhoHasAccess({
    app,
    who,
    waiting,
    can,
    editable = false,
}: Props & { editable?: boolean }) {
    const rows = [
        ...who.groups.map((group) => ({
            key: `group ${group.id}`,
            name: group.name,
            what: 'group',
            until: group.until,
            remove:
                editable && can.manageAccess
                    ? AssignmentsController.destroyGroup.form({
                          client: app.id,
                          group: group.id,
                      })
                    : null,
            consequence: `Its members are signed out of ${app.name}, each unless they may use it another way.`,
        })),
        ...who.people.map((person) => ({
            key: `person ${person.id}`,
            name: person.name,
            what: 'on their own',
            until: person.until,
            remove:
                editable && person.canRemove
                    ? AssignmentsController.destroyPerson.form({
                          client: app.id,
                          person: person.id,
                      })
                    : null,
            consequence: `They’re signed out of ${app.name}, unless they may use it another way.`,
        })),
    ];

    return (
        <Panel title="Who has access">
            {app.retired ||
            app.everyone ||
            app.metadataDocument ||
            rows.length === 0 ? (
                <p className="text-[13.5px] text-soft">
                    {app.everyone && !app.retired && !app.metadataDocument
                        ? `Everyone may use ${app.name}.`
                        : app.access}
                    {!app.retired &&
                        !app.everyone &&
                        rows.length === 0 &&
                        !app.metadataDocument &&
                        ': nobody has been given access yet.'}
                </p>
            ) : (
                <ul className="rounded-field border border-line bg-paper text-[13.5px]">
                    {rows.map((row) => (
                        <li
                            key={row.key}
                            className="flex flex-wrap items-center justify-between gap-3 border-b border-hairline px-3.5 py-2.5 last:border-b-0"
                        >
                            <span>
                                <b className="font-semibold text-ink">
                                    {row.name}
                                </b>{' '}
                                <span className="text-muted-foreground">
                                    {row.what}
                                </span>
                            </span>
                            <span className="flex items-center gap-3">
                                {row.until && (
                                    <span className="font-mono text-xs text-muted-foreground">
                                        until {when(row.until)}
                                    </span>
                                )}
                                {row.remove && (
                                    <TakeAway
                                        name={row.name}
                                        app={app.name}
                                        action={row.remove}
                                        consequence={row.consequence}
                                    />
                                )}
                            </span>
                        </li>
                    ))}
                </ul>
            )}
            {!app.retired && (
                <p className="text-[13.5px] text-muted-foreground">
                    {app.requestable
                        ? 'Others may ask for access.'
                        : 'Nobody may ask for access.'}
                    {waiting > 0 && (
                        <>
                            {' '}
                            <Link
                                href={requests()}
                                className="text-link underline-offset-3 hover:underline"
                            >
                                {waiting === 1
                                    ? '1 request'
                                    : `${waiting} requests`}{' '}
                                waiting
                            </Link>
                            .
                        </>
                    )}
                </p>
            )}
        </Panel>
    );
}

function TakeAway({
    name,
    app,
    action,
    consequence,
}: {
    name: string;
    app: string;
    action: RouteFormDefinition<'post'>;
    consequence: string;
}) {
    const [open, setOpen] = useState(false);

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button variant="outline" size="sm">
                    Remove…<span className="sr-only"> {name}</span>
                </Button>
            </DialogTrigger>
            <DialogContent>
                <DialogTitle>
                    Take away {name}’s access to {app}?
                </DialogTitle>
                <DialogDescription>{consequence}</DialogDescription>
                <Form
                    {...action}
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
                                Take away access
                            </Button>
                        </DialogFooter>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}

/** A group or a person given the app, until the end of a day or for good. */
function GiveAccess({ app, groups }: Props) {
    return (
        <Card title="Give access">
            <div className="flex flex-col gap-5 border-t border-hairline px-5 py-4">
                <Form
                    {...AssignmentsController.storeGroup.form(app.id)}
                    transform={(data) => ({ ...data, ...untilEndOfDay(data) })}
                    options={{ preserveScroll: true }}
                    resetOnSuccess
                    aria-label="Give a group access"
                    className="flex flex-wrap items-end gap-3"
                >
                    {({ processing, errors }) => (
                        <>
                            <div className="grid gap-1.5">
                                <Label htmlFor="give-group">Group</Label>
                                <select
                                    id="give-group"
                                    name="group"
                                    required
                                    defaultValue=""
                                    aria-invalid={
                                        errors.group ? true : undefined
                                    }
                                    aria-describedby={
                                        errors.group
                                            ? 'give-group-error'
                                            : undefined
                                    }
                                    className="h-9 rounded-md border border-input bg-field px-3 text-sm focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring aria-invalid:border-foreground aria-invalid:ring-1 aria-invalid:ring-foreground"
                                >
                                    <option value="" disabled>
                                        Choose a group
                                    </option>
                                    {groups.map((group) => (
                                        <option key={group.id} value={group.id}>
                                            {group.displayName}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <UntilField
                                id="give-group-until"
                                error={errors.until}
                            />
                            <Button type="submit" disabled={processing}>
                                Give access
                            </Button>
                            <InputError
                                id="give-group-error"
                                message={errors.group}
                                className="basis-full"
                            />
                            <InputError
                                id="give-group-until-error"
                                message={errors.until}
                                className="basis-full"
                            />
                        </>
                    )}
                </Form>
                <Form
                    {...AssignmentsController.storePerson.form(app.id)}
                    transform={(data) => ({ ...data, ...untilEndOfDay(data) })}
                    options={{ preserveScroll: true }}
                    resetOnSuccess
                    aria-label="Give a person access"
                    className="flex flex-wrap items-end gap-3 border-t border-hairline pt-5"
                >
                    {({ processing, errors }) => (
                        <>
                            <div className="grid gap-1.5">
                                <Label htmlFor="give-email">Email</Label>
                                <Input
                                    id="give-email"
                                    name="email"
                                    type="email"
                                    required
                                    autoComplete="off"
                                    className="w-64 max-w-full"
                                    aria-invalid={
                                        errors.email ? true : undefined
                                    }
                                    aria-describedby={
                                        errors.email
                                            ? 'give-email-error'
                                            : undefined
                                    }
                                />
                            </div>
                            <UntilField
                                id="give-person-until"
                                error={errors.until}
                            />
                            <Button type="submit" disabled={processing}>
                                Give access
                            </Button>
                            <InputError
                                id="give-email-error"
                                message={errors.email}
                                className="basis-full"
                            />
                            <InputError
                                id="give-person-until-error"
                                message={errors.until}
                                className="basis-full"
                            />
                        </>
                    )}
                </Form>
            </div>
        </Card>
    );
}

function LogoutCard({ app, stream, deliveries }: Props) {
    return (
        <Card
            title="Logout and signals"
            aside={
                app.signals && (
                    <Badge
                        variant={
                            app.signals === 'Stream on' ? 'default' : 'outline'
                        }
                    >
                        {app.signals}
                    </Badge>
                )
            }
        >
            <dl>
                <Row term="Back-channel logout">
                    {app.backchannelLogoutUri ? (
                        <span className="font-mono text-[12.5px] wrap-anywhere">
                            {app.backchannelLogoutUri}
                        </span>
                    ) : (
                        'None'
                    )}
                </Row>
                <Row term="Stream">
                    {stream ? (
                        <>
                            {stream.status},{' '}
                            {stream.delivery === 'Push'
                                ? 'pushed to '
                                : 'polled'}
                            {stream.endpointUrl && (
                                <span className="font-mono text-[12.5px] wrap-anywhere">
                                    {stream.endpointUrl}
                                </span>
                            )}
                        </>
                    ) : (
                        'None'
                    )}
                </Row>
                {stream && (
                    <Row term="Signals sent">
                        <span className="font-mono text-[12.5px]">
                            {stream.events.join(', ')}
                        </span>
                    </Row>
                )}
            </dl>
            {deliveries.length > 0 && (
                <div className="px-3.5 pb-3.5">
                    <WireStrip
                        label={`Recent logout tokens to ${app.name}`}
                        time={until(deliveries[0].at)}
                        lines={deliveries.map((delivery) => ({
                            at: until(delivery.at),
                            key: delivery.delivered ? 'sent' : 'failed',
                            text: delivery.delivered
                                ? 'logout token received'
                                : 'logout token not received',
                            tone: delivery.delivered ? 'ok' : 'quiet',
                        }))}
                    />
                </div>
            )}
        </Card>
    );
}

function Retire({ app }: { app: Detail }) {
    return (
        <section
            aria-label={`Retire ${app.name}`}
            className="flex flex-wrap items-center justify-between gap-3 rounded-card border border-line px-5 py-4"
        >
            <div className="flex max-w-[46ch] flex-col gap-1">
                <h2 className="text-[17px]">Retire {app.name}</h2>
                <p className="text-[13.5px] text-muted-foreground">
                    Signs everyone out of {app.name} and stops new sign-ins, for
                    good. Its history and access records stay.
                </p>
            </div>
            <Dialog>
                <DialogTrigger asChild>
                    <Button variant="outline">Retire app…</Button>
                </DialogTrigger>
                <DialogContent>
                    <DialogTitle>Retire {app.name}?</DialogTitle>
                    <DialogDescription>
                        Everyone signed in to {app.name} is signed out, its
                        tokens stop working and its stream goes. It never signs
                        anyone in again: to bring it back, register a new app,
                        with a new client ID. Its history, access records and
                        audit log stay.
                    </DialogDescription>
                    <Form
                        {...AppsController.retire.form(app.id)}
                        className="flex flex-col gap-4"
                    >
                        {({ processing, errors }) => (
                            <>
                                <InputError message={errors.client} />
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
                                        Retire {app.name}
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

function Activity({ app, activity }: Props) {
    return activity.length === 0 ? (
        <p className="rounded-card border border-line bg-paper px-5 py-8 text-center text-sm text-soft">
            Nothing recorded for {app.name} yet.
        </p>
    ) : (
        <Table label={`Activity of ${app.name}`}>
            <thead>
                <tr>
                    <th>When</th>
                    <th>What</th>
                    <th>Who</th>
                </tr>
            </thead>
            <tbody>
                {activity.map((row, index) => (
                    <tr key={index}>
                        <td className="font-mono text-xs whitespace-nowrap">
                            {dateTime(row.at)}
                        </td>
                        <td className="text-ink">{row.action}</td>
                        <td>{row.actor ?? 'The shell or Lanyard'}</td>
                    </tr>
                ))}
            </tbody>
        </Table>
    );
}
