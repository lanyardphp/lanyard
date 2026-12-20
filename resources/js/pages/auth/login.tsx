import { usePasskeyLogin } from '@entity/keyring/react';
import { Form, Head } from '@inertiajs/react';
import { KeyRound } from 'lucide-react';
import { useState } from 'react';
import DemoLocationPicker from '@/components/demo-location-picker';
import InputError from '@/components/input-error';
import PasswordInput from '@/components/password-input';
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
};

export default function Login({
    status,
    canResetPassword,
    canRegister,
    email,
}: Props) {
    const [remember, setRemember] = useState(false);

    // Passkeys show up in the email field's autofill, or behind the button.
    const passkey = usePasskeyLogin({
        autofill: true,
        remember: () => remember,
    });

    return (
        <>
            <Head title="Log in" />

            {status && <StatusMessage className="mb-6">{status}</StatusMessage>}

            <Form
                {...store.form()}
                resetOnSuccess={['password']}
                className="flex flex-col gap-6"
            >
                {({ processing, errors }) => (
                    <>
                        <div className="grid gap-5">
                            <div className="grid gap-2">
                                <Label htmlFor="email">Email address</Label>
                                <Input
                                    id="email"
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
                                    autoFocus={email === ''}
                                    tabIndex={1}
                                    autoComplete="username webauthn"
                                    placeholder="email@example.com"
                                />
                                <InputError
                                    id="email-error"
                                    message={errors.email}
                                />
                            </div>

                            <div className="grid gap-2">
                                <div className="flex items-center">
                                    <Label htmlFor="password">Password</Label>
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
                                    aria-invalid={
                                        errors.password ? true : undefined
                                    }
                                    aria-describedby={
                                        errors.password
                                            ? 'password-error'
                                            : undefined
                                    }
                                    name="password"
                                    required
                                    autoFocus={email !== ''}
                                    tabIndex={2}
                                    autoComplete="current-password"
                                    placeholder="Password"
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
                                <Label htmlFor="remember">Remember me</Label>
                            </div>

                            <Button
                                type="submit"
                                className="mt-1 w-full"
                                tabIndex={4}
                                disabled={processing}
                                data-test="login-button"
                            >
                                {processing && <Spinner />}
                                Log in
                            </Button>
                        </div>

                        {passkey.supported && (
                            <div className="grid gap-4">
                                <TextDivider>or</TextDivider>
                                <Button
                                    type="button"
                                    variant="outline"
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
                            <div className="text-center text-sm text-muted-foreground">
                                Don't have an account?{' '}
                                <TextLink href={register()} tabIndex={5}>
                                    Sign up
                                </TextLink>
                            </div>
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

Login.layout = {
    title: 'Log in to your account',
    description: 'Enter your email and password below to log in',
};
