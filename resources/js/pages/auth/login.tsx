import { usePasskeyLogin } from '@entity/keyring/react';
import { Form, Head, usePage } from '@inertiajs/react';
import { KeyRound } from 'lucide-react';
import { useState } from 'react';
import DemoLocationPicker from '@/components/demo-location-picker';
import InputError from '@/components/input-error';
import PasswordInput from '@/components/password-input';
import { NoSessionYet } from '@/components/session-glyph';
import StatusMessage from '@/components/status-message';
import TextDivider from '@/components/text-divider';
import TextLink from '@/components/text-link';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { home, register } from '@/routes';
import { store } from '@/routes/login';
import { request } from '@/routes/password';

type Props = {
    /**
     * Keyring's message for whatever sent the visitor here, already
     * translated: "check your email" after registering, "sign in to finish
     * verifying" after following the emailed link, "you've been signed out"
     * and so on.
     */
    status?: string | null;
    canResetPassword: boolean;
    canRegister: boolean;
    /** The login_hint of the authorize request this sign in is for, if any. */
    email: string;
    /** The app of the authorize request this sign in is for, if any. */
    app: string | null;
    /** Who may make an account besides those invited: anyone, or anyone at these domains. */
    registration: { open: boolean; domains: string[] };
};

export default function Login({
    status,
    canResetPassword,
    canRegister,
    email,
    app,
    registration,
}: Props) {
    const { errors: pageErrors } = usePage().props;
    const [remember, setRemember] = useState(false);

    // Email first: Continue only shows the password field on the same form,
    // so nothing is sent (and no account looked up) before the person signs
    // in. A login_hint, or an answer that came back refused, starts there.
    const [askingPassword, setAskingPassword] = useState(
        email !== '' || Object.keys(pageErrors ?? {}).length > 0,
    );

    // Passkeys show up in the email field's autofill, or behind the button.
    const passkey = usePasskeyLogin({
        autofill: true,
        remember: () => remember,
    });

    return (
        <>
            <Head title="Sign in" />

            <div className="mb-6 flex flex-col items-center gap-3 text-center">
                <NoSessionYet />
                <h1 className="text-[28px] leading-tight font-medium">
                    Sign in
                </h1>
                {app && (
                    <p className="text-[15px] text-muted-foreground">
                        to continue to{' '}
                        <b className="font-semibold text-foreground">{app}</b>
                    </p>
                )}
            </div>

            {status && <StatusMessage className="mb-6">{status}</StatusMessage>}

            <Form
                {...store.form()}
                resetOnSuccess={['password']}
                onBefore={() => {
                    if (!askingPassword) {
                        setAskingPassword(true);

                        return false;
                    }
                }}
                className="flex flex-col gap-5"
            >
                {({ processing, errors }) => (
                    <>
                        <div className="grid gap-3.5">
                            <div className="grid gap-1.5">
                                <Label htmlFor="email">Work email</Label>
                                <Input
                                    id="email"
                                    className="h-11"
                                    aria-invalid={
                                        errors.email ? true : undefined
                                    }
                                    aria-describedby={
                                        errors.email ? 'email-error' : undefined
                                    }
                                    type="email"
                                    name="email"
                                    defaultValue={email}
                                    required
                                    autoFocus={!askingPassword}
                                    tabIndex={1}
                                    autoComplete="username webauthn"
                                />
                                <InputError
                                    id="email-error"
                                    message={errors.email}
                                />
                            </div>

                            {askingPassword && (
                                <>
                                    <div className="grid gap-1.5">
                                        <div className="flex items-center">
                                            <Label htmlFor="password">
                                                Password
                                            </Label>
                                            {canResetPassword && (
                                                <TextLink
                                                    href={request()}
                                                    className="ml-auto text-[13px]"
                                                    tabIndex={5}
                                                >
                                                    Forgot your password?
                                                </TextLink>
                                            )}
                                        </div>
                                        <PasswordInput
                                            id="password"
                                            className="h-11"
                                            aria-invalid={
                                                errors.password
                                                    ? true
                                                    : undefined
                                            }
                                            aria-describedby={
                                                errors.password
                                                    ? 'password-error'
                                                    : undefined
                                            }
                                            name="password"
                                            required
                                            autoFocus
                                            tabIndex={2}
                                            autoComplete="current-password"
                                        />
                                        <InputError
                                            id="password-error"
                                            message={errors.password}
                                        />
                                    </div>

                                    <div className="flex items-center gap-2.5">
                                        <Checkbox
                                            id="remember"
                                            name="remember"
                                            tabIndex={3}
                                            checked={remember}
                                            onCheckedChange={(checked) =>
                                                setRemember(checked === true)
                                            }
                                        />
                                        <Label htmlFor="remember">
                                            Remember me
                                        </Label>
                                    </div>
                                </>
                            )}

                            <Button
                                type="submit"
                                size="lg"
                                className="w-full"
                                tabIndex={4}
                                disabled={processing}
                                data-test="login-button"
                            >
                                {processing && <Spinner />}
                                {askingPassword ? 'Sign in' : 'Continue'}
                            </Button>
                        </div>

                        {passkey.supported && (
                            <div className="grid gap-4">
                                <TextDivider>or</TextDivider>
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="lg"
                                    className="w-full"
                                    disabled={passkey.processing}
                                    onClick={passkey.signIn}
                                >
                                    {passkey.processing ? (
                                        <Spinner />
                                    ) : (
                                        <KeyRound />
                                    )}
                                    Sign in with a passkey
                                </Button>
                                <InputError
                                    message={passkey.error ?? undefined}
                                />
                            </div>
                        )}

                        {canRegister && (
                            <p className="text-center text-[13px] text-muted-foreground">
                                No account yet?{' '}
                                {registration.open ||
                                registration.domains.length > 0 ? (
                                    <TextLink href={register()} tabIndex={5}>
                                        Sign up
                                    </TextLink>
                                ) : (
                                    'Ask your admin for an invite.'
                                )}
                            </p>
                        )}
                    </>
                )}
            </Form>

            <p className="mt-6 border-t pt-5 text-center text-[13px] text-muted-foreground">
                Trying the demo? The accounts are on the{' '}
                <TextLink href={home()}>home page</TextLink>.
            </p>

            <DemoLocationPicker />
        </>
    );
}
