import {
    useChallenge,
    type Challenge as ChallengeState,
    type ChallengeProps,
} from '@entity/keyring/react';
import { Head } from '@inertiajs/react';
import {
    ChevronRight,
    Fingerprint,
    KeyRound,
    LifeBuoy,
    Mail,
    Smartphone,
    Usb,
    type LucideIcon,
} from 'lucide-react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import { NeedsRecentCheck, NoSessionYet } from '@/components/session-glyph';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { codeLength, factors } from '@/keyring/factors';
import { cn } from '@/lib/utils';

const factorLabels: Record<string, string> = {
    password: 'Password',
    passkey: 'Passkey',
    'security-key': 'Security key',
    totp: 'Authenticator app',
    'email-code': 'Email code',
    recovery: 'Recovery code',
};

const factorIcons: Record<string, LucideIcon> = {
    password: KeyRound,
    passkey: Fingerprint,
    'security-key': Usb,
    totp: Smartphone,
    'email-code': Mail,
    recovery: LifeBuoy,
};

// What a step-up asks for depends on the account: the strongest proof it has.
const confirmCopy: Record<string, string> = {
    'security-key':
        'This changes how you sign in, so we need your security key: the strongest proof your account has.',
    passkey:
        'This changes how you sign in, so we need your passkey: the strongest proof your account has.',
};

/** What to do, under the heading. */
function prompt(challenge: ChallengeState): React.ReactNode {
    const { props } = challenge;

    switch (props.factor) {
        case 'password':
            return 'Enter your password to continue.';
        case 'totp':
            return `Enter the ${codeLength(challenge)}-digit code from your authenticator app.`;
        case 'email-code':
            return (
                <>
                    {props.challenge.sent
                        ? `Enter the ${codeLength(challenge)}-digit code we sent to`
                        : 'We’ll email a code to'}{' '}
                    <span className="block font-medium text-foreground">
                        {props.authenticator.hint}
                    </span>
                </>
            );
        case 'recovery':
            return 'Enter one of the recovery codes you saved.';
        case 'passkey':
            return 'Use your passkey to continue.';
        case 'security-key':
            return `Insert and tap your security key (${props.authenticator.name}).`;
        default:
            return 'Use one of your sign-in methods to continue.';
    }
}

/** The heading and what to do under it, for what the page is asked for. */
function heading(
    challenge: ChallengeState,
    app: string | null,
): { title: string; description: React.ReactNode } {
    const { props } = challenge;

    if (props.purpose === 'login') {
        return { title: 'Verify it’s you', description: prompt(challenge) };
    }

    // An app's authorize request asked for a check (max_age, prompt=login or
    // a level the session hasn't reached).
    if (app) {
        return {
            title: `${app} needs a recent check`,
            description: (
                <>
                    {app} asks you to confirm it’s you again.{' '}
                    {prompt(challenge)}
                </>
            ),
        };
    }

    return {
        title: 'Confirm it’s you',
        description: confirmCopy[props.factor] ?? (
            <>
                This changes how you sign in, so we need to check it’s really
                you. {prompt(challenge)}
            </>
        ),
    };
}

/**
 * Keyring renders this page for the second step of signing in
 * (purpose "login") and for step-up confirmation (purpose "confirm"); the
 * starter adds the app the authorize request behind either is for.
 */
export default function Challenge({
    app = null,
    ...props
}: ChallengeProps & { app?: string | null }) {
    const challenge = useChallenge(props, factors);
    const [showAlternatives, setShowAlternatives] = useState(false);
    const Factor = challenge.Component;
    const { title, description } = heading(challenge, app);

    return (
        <>
            <Head title={title} />

            <div className="grid gap-4.5">
                <header className="grid gap-4.5">
                    {props.purpose === 'login' ? (
                        <NoSessionYet className="size-10" />
                    ) : (
                        <NeedsRecentCheck />
                    )}
                    <div className="grid gap-2">
                        <h1 className="text-[23px] leading-[1.15] font-medium">
                            {title}
                        </h1>
                        {props.purpose === 'login' && app && (
                            <p className="text-[14.5px] text-muted-foreground">
                                to continue to{' '}
                                <b className="font-semibold text-foreground">
                                    {app}
                                </b>
                            </p>
                        )}
                        <p className="text-[14.5px] leading-normal text-muted-foreground">
                            {description}
                        </p>
                    </div>
                </header>

                {Factor ? (
                    <Factor
                        key={`${props.factor}:${props.authenticator.id}`}
                        challenge={challenge}
                    />
                ) : (
                    <InputError
                        message={`This page doesn't know the "${props.factor}" factor yet.`}
                    />
                )}

                {props.canTrustDevice && (
                    <div className="flex items-center gap-2.5">
                        <Checkbox
                            id="trust"
                            checked={challenge.form.data.trust}
                            onCheckedChange={(checked) =>
                                challenge.form.setData(
                                    'trust',
                                    checked === true,
                                )
                            }
                        />
                        <Label htmlFor="trust">
                            Don't ask again on this device
                        </Label>
                    </div>
                )}

                {props.alternatives.length > 0 && (
                    <div className="-mx-6 -mb-7 rounded-b-card border-t border-hairline bg-ground-2 px-6 py-4 sm:-mx-7 sm:px-7">
                        <p className="text-center text-[13px] text-muted-foreground">
                            Can’t use this?{' '}
                            <button
                                type="button"
                                aria-expanded={showAlternatives}
                                aria-controls="alternatives"
                                className="font-medium text-foreground underline decoration-border underline-offset-4 outline-none hover:decoration-current focus-visible:decoration-current"
                                onClick={() =>
                                    setShowAlternatives(!showAlternatives)
                                }
                            >
                                Try another way
                            </button>
                        </p>

                        {showAlternatives && (
                            <ul
                                id="alternatives"
                                className="mt-4 grid gap-1 rounded-xl border border-line bg-paper p-1"
                            >
                                {props.alternatives.map((option) => {
                                    const OptionIcon =
                                        factorIcons[option.factor] ?? KeyRound;

                                    return (
                                        <li
                                            key={`${option.factor}:${option.id}`}
                                        >
                                            <button
                                                type="button"
                                                className={cn(
                                                    'group flex w-full items-center gap-3 rounded-lg px-3 py-2.5 text-left transition-colors duration-150 hover:bg-accent focus-visible:outline-2 focus-visible:outline-ring',
                                                )}
                                                onClick={() =>
                                                    challenge.switchTo(option)
                                                }
                                            >
                                                <span className="flex size-8 shrink-0 items-center justify-center rounded-full bg-ground-2 text-muted-foreground">
                                                    <OptionIcon
                                                        className="size-4"
                                                        aria-hidden="true"
                                                    />
                                                </span>
                                                <span className="grid min-w-0 flex-1">
                                                    <span className="truncate text-sm font-medium">
                                                        {option.name}
                                                    </span>
                                                    <span className="truncate text-xs text-muted-foreground">
                                                        {option.hint ??
                                                            factorLabels[
                                                                option.factor
                                                            ] ??
                                                            option.factor}
                                                    </span>
                                                </span>
                                                <ChevronRight
                                                    className="size-4 text-muted-foreground transition-transform duration-150 group-hover:translate-x-0.5"
                                                    aria-hidden="true"
                                                />
                                            </button>
                                        </li>
                                    );
                                })}
                            </ul>
                        )}
                    </div>
                )}
            </div>
        </>
    );
}
