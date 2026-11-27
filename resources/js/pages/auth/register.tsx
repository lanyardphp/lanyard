import { Form, Head } from '@inertiajs/react';
import InputError from '@/components/input-error';
import PasswordInput from '@/components/password-input';
import StatusMessage from '@/components/status-message';
import TextLink from '@/components/text-link';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { login } from '@/routes';
import { store } from '@/routes/register';

type Props = {
    /**
     * Who may register (config/oidc.php): anyone, or only someone with an
     * invitation (which this browser may hold) or an address at one of the
     * domains. The server checks it again when the form is sent.
     */
    registration: { open: boolean; invited: boolean; domains: string[] };
};

function takesInvitation({ open, invited, domains }: Props['registration']) {
    return !open && !invited && domains.length === 0;
}

/**
 * Registering doesn't sign anyone in, and answers the same whether or not
 * the address already has an account: Keyring sends the visitor to the login
 * page with "check your email", and they sign in once they've followed the
 * link it sent.
 */
export default function Register({ registration }: Props) {
    if (takesInvitation(registration)) {
        return (
            <>
                <Head title="Register" />
                <p className="text-center text-sm text-muted-foreground">
                    If someone invited you, open the link in your invitation
                    email. Already have an account?{' '}
                    <TextLink href={login()}>Sign in</TextLink>
                </p>
            </>
        );
    }

    return (
        <>
            <Head title="Register" />

            {registration.invited && (
                <StatusMessage className="mb-6">
                    You were invited. Register with the address the invitation
                    was sent to.
                </StatusMessage>
            )}

            {!registration.open &&
                !registration.invited &&
                registration.domains.length > 0 && (
                    <p className="mb-6 text-sm text-muted-foreground">
                        Addresses at {registration.domains.join(', ')} can
                        register here. Anyone else needs an invitation.
                    </p>
                )}

            <Form
                {...store.form()}
                resetOnSuccess={['password', 'password_confirmation']}
                disableWhileProcessing
                className="flex flex-col gap-5"
            >
                {({ processing, errors }) => (
                    <>
                        <div className="grid gap-3.5">
                            <div className="grid gap-1.5">
                                <Label htmlFor="name">Name</Label>
                                <Input
                                    id="name"
                                    className="h-11"
                                    aria-invalid={
                                        errors.name ? true : undefined
                                    }
                                    aria-describedby={
                                        errors.name ? 'name-error' : undefined
                                    }
                                    type="text"
                                    required
                                    autoFocus
                                    tabIndex={1}
                                    autoComplete="name"
                                    name="name"
                                />
                                <InputError
                                    id="name-error"
                                    message={errors.name}
                                />
                            </div>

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
                                    required
                                    tabIndex={2}
                                    autoComplete="email"
                                    name="email"
                                />
                                <InputError
                                    id="email-error"
                                    message={errors.email}
                                />
                            </div>

                            <div className="grid gap-1.5">
                                <Label htmlFor="password">Password</Label>
                                <PasswordInput
                                    id="password"
                                    className="h-11"
                                    aria-invalid={
                                        errors.password ? true : undefined
                                    }
                                    aria-describedby={
                                        errors.password
                                            ? 'password-hint password-error'
                                            : 'password-hint'
                                    }
                                    required
                                    tabIndex={3}
                                    autoComplete="new-password"
                                    name="password"
                                    passwordrules="minlength: 15;"
                                />
                                <p
                                    id="password-hint"
                                    className="text-[13px] text-muted-foreground"
                                >
                                    At least 15 characters. A few words you'll
                                    remember work well.
                                </p>
                                <InputError
                                    id="password-error"
                                    message={errors.password}
                                />
                            </div>

                            <div className="grid gap-1.5">
                                <Label htmlFor="password_confirmation">
                                    Confirm password
                                </Label>
                                <PasswordInput
                                    id="password_confirmation"
                                    className="h-11"
                                    aria-invalid={
                                        errors.password_confirmation
                                            ? true
                                            : undefined
                                    }
                                    aria-describedby={
                                        errors.password_confirmation
                                            ? 'password_confirmation-error'
                                            : undefined
                                    }
                                    required
                                    tabIndex={4}
                                    autoComplete="new-password"
                                    name="password_confirmation"
                                    passwordrules="minlength: 15;"
                                />
                                <InputError
                                    id="password_confirmation-error"
                                    message={errors.password_confirmation}
                                />
                            </div>

                            <Button
                                type="submit"
                                size="lg"
                                className="w-full"
                                tabIndex={5}
                                data-test="register-user-button"
                            >
                                {processing && <Spinner />}
                                Create account
                            </Button>
                        </div>

                        <p className="text-center text-[13px] text-muted-foreground">
                            We'll email you a link to verify your address. You
                            can sign in once you've followed it.
                        </p>

                        <p className="border-t pt-5 text-center text-[13px] text-muted-foreground">
                            Already have an account?{' '}
                            <TextLink href={login()} tabIndex={6}>
                                Sign in
                            </TextLink>
                        </p>
                    </>
                )}
            </Form>
        </>
    );
}

Register.layout = ({ registration }: Props) =>
    takesInvitation(registration)
        ? {
              title: 'Registration is by invitation',
              description: 'Accounts here are made from an invitation.',
          }
        : {
              title: 'Create an account',
              description: 'Enter your details below to create your account',
          };
