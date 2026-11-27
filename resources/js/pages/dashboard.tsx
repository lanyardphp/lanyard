import { Form, Head, Link, usePage } from '@inertiajs/react';
import { ArrowRight, TriangleAlert } from 'lucide-react';
import InputError from '@/components/input-error';
import { ago } from '@/components/keyring/sign-in-methods';
import { SignedIn } from '@/components/session-glyph';
import StatusMessage from '@/components/status-message';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    InsetCard,
    InsetCardBody,
    InsetCardDescription,
    InsetCardHeader,
    InsetCardList,
    InsetCardTitle,
} from '@/components/ui/inset-card';
import {
    type Assurance,
    assuranceLabels,
    assuranceTags,
    factorList,
    fullDate,
    isToday,
    timeOrDate,
} from '@/keyring/format';
import { cn } from '@/lib/utils';
import { accessRequests } from '@/routes/lanyard';
import { edit as editProfile } from '@/routes/profile';
import { edit as editSecurity } from '@/routes/security';

type KeyringAlert = {
    type: string;
    factor: string | null;
    at: string;
    ip: string | null;
};

// The entry types in keyring.security_log.alerts, which Keyring shows once
// after the next sign in.
const alertText: Record<string, string> = {
    second_factor_failed:
        'Someone entered your password but failed the second step',
    device_reported:
        'A device was signed out from a “this wasn’t me” link in an email',
    email_change_reverted: 'A change to your email address was undone',
    clone_suspected: 'One of your security keys looked like a copy',
    remember_me_reused:
        'A “remember me” cookie was used twice, so that session was ended',
};

type ConnectedApp = {
    clientId: string;
    name: string;
    firstSignedInAt: string;
    lastSignedInAt: string;
};

/**
 * Lanyard's launcher: the apps this account may open, each linking to the
 * app's own sign in (OpenID Connect's third-party-initiated login), and the
 * apps it may ask to use, with its latest request's state.
 */
type YourApps = {
    open: { clientId: string; name: string; url: string }[];
    requestable: {
        clientId: string;
        name: string;
        requestState: 'pending' | 'approved' | 'denied' | null;
    }[];
};

/** This session, as Keyring counts it. */
type YourSession = {
    /** Null for a session Keyring didn't sign in itself. */
    signedInAt: string | null;
    /** The factors it proved, first to last, by key. */
    factors: string[];
    assurance: Assurance;
};

type DemoSettings = {
    /** Which locator KEYRING_LOCATOR picked, if any. */
    locator: 'demo' | 'cloudflare' | 'other' | null;
    /**
     * Have I Been Pwned: sign ins only with BREACHED_PASSWORD_CHECK=true,
     * new passwords then or, left unset, in production.
     */
    breachCheck: { signIns: boolean; newPasswords: boolean };
    /** The /emails previews, which only exist while running locally. */
    emailPreviews: boolean;
};

type Step = {
    title: string;
    text: string;
    /** Where to go to try it, if there's anywhere. */
    href?: string | ReturnType<typeof editSecurity>;
    where: string;
    /** For the ones that need a setting: whether it's on. */
    setting?: { on: boolean; name: string };
    external?: boolean;
};

function tour(settings: DemoSettings): Step[] {
    return [
        {
            title: 'Add a passkey',
            text: 'Add one, then sign out and use “Sign in with a passkey”, or pick it from the email field’s autofill.',
            href: editSecurity(),
            where: 'Settings → Security → Add',
        },
        {
            title: 'Add a second factor',
            text: 'Everyone needs one here, so a new account is sent to Security until it has a passkey, a security key or an authenticator app. The first one comes with recovery codes.',
            href: editSecurity(),
            where: 'Settings → Security',
        },
        {
            title: 'Try step-up',
            text: 'Security settings need a verification from the last 15 minutes, with the strongest proof your account has: if you have a security key, that’s what it asks for.',
            href: editSecurity(),
            where: 'Settings → Security',
        },
        {
            title: 'End your other sessions',
            text: 'Sign in from a second browser, then see both here. End one, sign out everywhere else, or tick the box to do it while adding or removing a sign-in method.',
            href: editSecurity(),
            where: 'Settings → Security',
        },
        {
            title: 'Trip a risk signal',
            text: 'Get the password wrong five times, wait a minute, then sign in: Keyring emails you about the failed attempts. Get the password right and the code wrong, and the next sign in asks “Was this you?”. Recent activity shows what was found and what was done.',
            href: editSecurity(),
            where: 'Settings → Security → Recent activity',
        },
        {
            title: 'Travel faster than a plane',
            text:
                settings.locator === 'demo'
                    ? 'Sign out and pick a city on the login page. Paris after London is a new country, and asks for a second factor. Tokyo a minute later is impossible travel too, and the sign in is refused.'
                    : 'Start the app with KEYRING_LOCATOR=demo and the login page lets you pretend to be in London, Paris, New York or Tokyo, to trip the new country and impossible travel signals.',
            href: editSecurity(),
            where: 'Settings → Security → devices',
            setting: {
                on: settings.locator === 'demo',
                name: 'KEYRING_LOCATOR=demo',
            },
        },
        {
            title: 'Use a breached password',
            text:
                (settings.breachCheck.signIns
                    ? 'Signing in'
                    : 'With BREACHED_PASSWORD_CHECK=true, signing in') +
                ' with a password from a known breach holds you on Security until you choose another (the demo accounts’ “password” is one), and a breached new password is refused.' +
                (settings.breachCheck.signIns
                    ? ''
                    : settings.breachCheck.newPasswords
                      ? ' For now only new passwords are checked, as Keyring does in production.'
                      : ' Every check asks Have I Been Pwned, so Keyring only checks new passwords in production unless you say otherwise.'),
            href: editSecurity(),
            where: 'Settings → Security → Change password',
            setting: {
                on: settings.breachCheck.signIns,
                name: 'BREACHED_PASSWORD_CHECK=true',
            },
        },
        {
            title: 'Change your email',
            text: 'The new address must confirm, and the old one gets an undo link. For a week afterwards, a sign in counts the change as a risk signal.',
            href: editProfile(),
            where: 'Settings → Profile',
        },
        {
            title: 'Read the emails',
            text: settings.emailPreviews
                ? 'Every email Keyring sends, with sample content. The ones sent for real go to storage/logs/laravel.log.'
                : 'Emails go to storage/logs/laravel.log. While running locally, /emails shows every one Keyring sends, with sample content.',
            // The gallery only exists locally: anywhere else it's a 404.
            href: settings.emailPreviews ? '/emails' : undefined,
            where: '/emails',
            setting: { on: settings.emailPreviews, name: 'APP_ENV=local' },
            external: true,
        },
    ];
}

/** "Good morning", by the viewer's clock. */
function greeting(): string {
    const hour = new Date().getHours();

    return hour < 12
        ? 'Good morning'
        : hour < 18
          ? 'Good afternoon'
          : 'Good evening';
}

/**
 * One app as a letter: when its person last signed in there (the grant;
 * the method and level aren't kept per app), its name, and a Signal Blue
 * seal for a sign in today or a dashed ring for none.
 */
function Letter({
    app,
    lastSignedInAt,
}: {
    app: YourApps['open'][number];
    lastSignedInAt: string | undefined;
}) {
    const today = lastSignedInAt !== undefined && isToday(lastSignedInAt);
    const when =
        lastSignedInAt === undefined
            ? 'Not opened yet'
            : today
              ? `Signed in at ${timeOrDate(lastSignedInAt)}`
              : `Last signed in ${ago(lastSignedInAt)}`;

    return (
        <a
            href={app.url}
            aria-label={`${app.name}, ${when.toLowerCase()}`}
            className="flex min-h-26 flex-col justify-between gap-6 rounded-[10px] border border-line bg-paper px-4 py-3.5 text-ink shadow-lift transition-colors duration-150 hover:border-soft focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
        >
            <span
                className={cn(
                    'text-xs font-medium tabular-nums',
                    today ? 'text-link' : 'text-muted-foreground',
                )}
            >
                {when}
            </span>
            <span className="flex items-end justify-between gap-3">
                <span className="text-[17px] font-semibold">{app.name}</span>
                <svg
                    viewBox="0 0 14 14"
                    aria-hidden="true"
                    className="size-3.5 flex-none"
                >
                    {today ? (
                        <>
                            <circle
                                cx="7"
                                cy="7"
                                r="6"
                                className="fill-signal"
                            />
                            <path
                                d="M4.2 7.2l1.9 1.9 3.7-3.9"
                                fill="none"
                                strokeWidth="1.6"
                                strokeLinecap="round"
                                strokeLinejoin="round"
                                className="stroke-white"
                            />
                        </>
                    ) : (
                        <circle
                            cx="7"
                            cy="7"
                            r="5.5"
                            fill="none"
                            strokeWidth="1.5"
                            strokeDasharray="2 2"
                            className="stroke-off-ink"
                        />
                    )}
                </svg>
            </span>
        </a>
    );
}

export default function Dashboard() {
    const {
        auth,
        keyringAlerts,
        replaceRecoveryCodes,
        statusMessage,
        session,
        demoSettings,
        connectedApps,
        yourApps,
        errors,
    } = usePage<{
        keyringAlerts: KeyringAlert[];
        replaceRecoveryCodes: boolean;
        statusMessage: string | null;
        session: YourSession;
        demoSettings: DemoSettings;
        connectedApps: ConnectedApp[];
        yourApps: YourApps;
        errors: Record<string, string>;
    }>().props;
    // A refused request keeps the panel, to say why, even with nothing
    // left to ask for.
    const asking =
        yourApps.requestable.length > 0 || errors.client_id !== undefined;
    const lastSignIns = new Map(
        connectedApps.map((app) => [app.clientId, app.lastSignedInAt]),
    );

    return (
        <>
            <Head title="Your apps" />
            <div className="mx-auto flex w-full max-w-[1120px] flex-1 flex-col gap-7 px-4 pt-8 pb-14 sm:px-6">
                {keyringAlerts.length > 0 && (
                    <Alert>
                        <TriangleAlert />
                        <AlertTitle>Was this you?</AlertTitle>
                        <AlertDescription>
                            <ul className="list-disc pl-4">
                                {keyringAlerts.map((alert) => (
                                    <li key={`${alert.type}:${alert.at}`}>
                                        {alertText[alert.type] ?? alert.type} (
                                        {alert.ip}, {ago(alert.at)})
                                    </li>
                                ))}
                            </ul>
                            <p className="mt-2">
                                If not,{' '}
                                <Link
                                    href={editSecurity()}
                                    className="underline"
                                >
                                    check your devices and change your password
                                </Link>
                                .
                            </p>
                        </AlertDescription>
                    </Alert>
                )}

                {replaceRecoveryCodes && (
                    <Alert>
                        <TriangleAlert />
                        <AlertTitle>Make new recovery codes</AlertTitle>
                        <AlertDescription>
                            <p>
                                One of your recovery codes has been used.{' '}
                                <Link
                                    href={editSecurity()}
                                    className="underline"
                                >
                                    Make a new set
                                </Link>{' '}
                                and save it, so you still have a way back in.
                            </p>
                        </AlertDescription>
                    </Alert>
                )}

                {statusMessage && (
                    <StatusMessage>{statusMessage}</StatusMessage>
                )}

                <section
                    aria-label="Your session"
                    className="flex flex-wrap items-center gap-x-6 gap-y-5 rounded-panel border border-line bg-paper px-6 py-5"
                >
                    <SignedIn className="flex-none" />
                    <div className="flex flex-[1_1_320px] flex-col gap-1">
                        <h1 className="text-[30px] leading-[1.1] font-medium">
                            {greeting()}, {auth.user.name.split(' ')[0]}
                        </h1>
                        <p className="text-[15px] text-muted-foreground">
                            Signed in
                            {session.signedInAt && (
                                <>
                                    {' at '}
                                    <time
                                        dateTime={session.signedInAt}
                                        title={fullDate(session.signedInAt)}
                                        className="font-mono text-[13.5px]"
                                    >
                                        {timeOrDate(session.signedInAt)}
                                    </time>
                                </>
                            )}
                            {session.factors.length > 0 &&
                                ` with your ${factorList(session.factors)}`}{' '}
                            <Badge
                                variant={assuranceTags[session.assurance]}
                                className="ml-1 align-[1px]"
                            >
                                {assuranceLabels[session.assurance]}
                            </Badge>
                        </p>
                    </div>
                </section>

                {yourApps.open.length > 0 && (
                    <section
                        aria-labelledby="your-apps"
                        className="flex flex-col gap-3.5"
                    >
                        <h2 id="your-apps" className="text-[22px] font-medium">
                            Your apps
                        </h2>
                        <ul className="grid grid-cols-[repeat(auto-fill,minmax(min(230px,100%),1fr))] gap-4">
                            {yourApps.open.map((app) => (
                                <li key={app.clientId} className="grid">
                                    <Letter
                                        app={app}
                                        lastSignedInAt={lastSignIns.get(
                                            app.clientId,
                                        )}
                                    />
                                </li>
                            ))}
                        </ul>
                    </section>
                )}

                {(asking || connectedApps.length > 0) && (
                    <div className="grid grid-cols-[repeat(auto-fit,minmax(min(320px,100%),1fr))] items-start gap-5">
                        {asking && (
                            <InsetCard aria-labelledby="ask-for-access">
                                <InsetCardHeader>
                                    <div>
                                        <InsetCardTitle
                                            id="ask-for-access"
                                            className="text-[19px]"
                                        >
                                            Ask for access
                                        </InsetCardTitle>
                                        <InsetCardDescription>
                                            Apps you can’t use yet. An admin
                                            decides, and this list shows what
                                            they said.
                                        </InsetCardDescription>
                                    </div>
                                </InsetCardHeader>
                                {yourApps.requestable.length > 0 && (
                                    <InsetCardList>
                                        {yourApps.requestable.map((app) => (
                                            <li
                                                key={app.clientId}
                                                className="flex items-center justify-between gap-3 px-3.5 py-3 text-[13.5px]"
                                            >
                                                <span className="flex flex-col gap-0.5">
                                                    <span className="font-semibold text-ink">
                                                        {app.name}
                                                    </span>
                                                    {app.requestState !==
                                                        null &&
                                                        app.requestState !==
                                                            'approved' && (
                                                            <span className="text-[12.5px] text-muted-foreground">
                                                                {app.requestState ===
                                                                'pending'
                                                                    ? 'You asked. An admin will look at it.'
                                                                    : 'Not approved last time'}
                                                            </span>
                                                        )}
                                                </span>
                                                {app.requestState ===
                                                'pending' ? (
                                                    <Badge variant="secondary">
                                                        Request pending
                                                    </Badge>
                                                ) : (
                                                    <Form
                                                        {...accessRequests.form()}
                                                        options={{
                                                            preserveScroll: true,
                                                        }}
                                                    >
                                                        {({ processing }) => (
                                                            <>
                                                                <input
                                                                    type="hidden"
                                                                    name="client_id"
                                                                    value={
                                                                        app.clientId
                                                                    }
                                                                />
                                                                <Button
                                                                    size="lg"
                                                                    variant="outline"
                                                                    disabled={
                                                                        processing
                                                                    }
                                                                    aria-label={`Ask for access to ${app.name}`}
                                                                >
                                                                    Ask for
                                                                    access
                                                                </Button>
                                                            </>
                                                        )}
                                                    </Form>
                                                )}
                                            </li>
                                        ))}
                                    </InsetCardList>
                                )}
                                {/* The refusal is the API’s, worded for operators; the list already shows where the app stands now. */}
                                <InputError
                                    className="px-3 pb-2"
                                    message={
                                        errors.client_id &&
                                        'You can’t ask for that app now. The list above shows what you can open and ask for.'
                                    }
                                />
                            </InsetCard>
                        )}

                        {connectedApps.length > 0 && (
                            <InsetCard aria-labelledby="connected-apps">
                                <InsetCardHeader>
                                    <div>
                                        <InsetCardTitle
                                            id="connected-apps"
                                            className="text-[19px]"
                                        >
                                            Connected apps
                                        </InsetCardTitle>
                                        <InsetCardDescription>
                                            Apps you signed in to with this
                                            account. Each knows you by a
                                            different ID.
                                        </InsetCardDescription>
                                    </div>
                                </InsetCardHeader>
                                <InsetCardList>
                                    {connectedApps.map((app) => (
                                        <li
                                            key={app.clientId}
                                            className="flex items-center justify-between gap-3 px-3.5 py-3 text-[13.5px]"
                                        >
                                            <span className="font-semibold text-ink">
                                                {app.name}
                                            </span>
                                            <span
                                                className="text-[12.5px] text-muted-foreground"
                                                title={fullDate(
                                                    app.lastSignedInAt,
                                                )}
                                            >
                                                last signed in{' '}
                                                {ago(app.lastSignedInAt)}
                                            </span>
                                        </li>
                                    ))}
                                </InsetCardList>
                            </InsetCard>
                        )}
                    </div>
                )}

                <section
                    aria-labelledby="things-to-try"
                    className="flex flex-col gap-3.5"
                >
                    <div className="space-y-1">
                        <h2
                            id="things-to-try"
                            className="text-[22px] font-medium"
                        >
                            Things to try
                        </h2>
                        <p className="text-sm text-muted-foreground">
                            Everything here is Keyring, swapped in for Fortify.
                            The{' '}
                            <a
                                href="https://github.com/entity/keyring/tree/main/docs"
                                target="_blank"
                                rel="noreferrer"
                                className="text-link underline underline-offset-4 hover:text-ink"
                            >
                                docs
                            </a>{' '}
                            explain each one.
                        </p>
                    </div>

                    <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                        {tour(demoSettings).map((step) => {
                            const card = (
                                <InsetCard className="h-full transition-[box-shadow,transform] duration-150 ease-out-quint group-active:scale-[0.99]">
                                    <div className="flex min-h-9 items-center justify-between gap-2 px-3 pt-1.5 pb-0.5">
                                        <h3 className="text-sm font-medium">
                                            {step.title}
                                        </h3>
                                        {step.setting && (
                                            <Badge
                                                variant={
                                                    step.setting.on
                                                        ? 'default'
                                                        : 'secondary'
                                                }
                                                title={step.setting.name}
                                            >
                                                {step.setting.on ? 'On' : 'Off'}
                                            </Badge>
                                        )}
                                    </div>
                                    <InsetCardBody className="flex flex-1 flex-col gap-4 p-4 transition-colors duration-150 group-hover:bg-card/60 group-focus-visible:bg-card/60">
                                        <p className="text-[13px] leading-5 text-muted-foreground">
                                            {step.text}
                                        </p>
                                        <p className="mt-auto flex flex-wrap items-center gap-x-1 text-xs text-muted-foreground">
                                            {step.setting &&
                                            !step.setting.on ? (
                                                <>
                                                    Needs{' '}
                                                    <code className="rounded bg-muted px-1 font-mono text-foreground">
                                                        {step.setting.name}
                                                    </code>
                                                </>
                                            ) : (
                                                <>
                                                    {step.where}
                                                    {step.href && (
                                                        <ArrowRight className="size-3 transition-transform duration-150 group-hover:translate-x-0.5" />
                                                    )}
                                                </>
                                            )}
                                        </p>
                                    </InsetCardBody>
                                </InsetCard>
                            );

                            const className =
                                'group block rounded-xl focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring';

                            if (!step.href) {
                                return (
                                    <div
                                        key={step.title}
                                        className="rounded-xl"
                                    >
                                        {card}
                                    </div>
                                );
                            }

                            return step.external ? (
                                <a
                                    key={step.title}
                                    href={step.href as string}
                                    target="_blank"
                                    rel="noreferrer"
                                    className={className}
                                >
                                    {card}
                                </a>
                            ) : (
                                <Link
                                    key={step.title}
                                    href={step.href}
                                    className={className}
                                >
                                    {card}
                                </Link>
                            );
                        })}
                    </div>
                </section>
            </div>
        </>
    );
}
