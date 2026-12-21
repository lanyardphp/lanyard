import { Form, Head, Link } from '@inertiajs/react';
import AppsController from '@/actions/App/Http/Controllers/Admin/AppsController';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { apps } from '@/routes/admin';

const KINDS = [
    ['0', 'Confidential', 'A server-side app that keeps a secret.'],
    [
        '1',
        'Public, with PKCE',
        'A phone, desktop or browser app that can’t keep one.',
    ],
] as const;

/** A field's error, else its hint, wired to it. */
function described(name: string, errors: Record<string, string | undefined>) {
    return {
        'aria-invalid': errors[name] ? true : undefined,
        'aria-describedby': errors[name] ? `${name}-error` : `${name}-hint`,
    };
}

/**
 * Registering an app: its name, kind and addresses, and whether people are
 * asked to consent. Nobody may use it until an access admin gives access.
 * A confidential app's secret is shown once, on the page that follows.
 */
export default function Create() {
    return (
        <>
            <Head title="Add app" />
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
                <span aria-hidden="true">/</span> Add app
            </nav>
            <div className="flex flex-col gap-1.5">
                <h1 className="text-[34px] leading-[1.08]">Add app</h1>
                <p className="max-w-[60ch] text-[15px] text-muted-foreground">
                    Register an app that signs people in here. Nobody may use it
                    until an access admin gives access. Or from the terminal:{' '}
                    <code className="rounded-[5px] bg-ground-2 px-1.5 py-px font-mono text-[12.5px] text-soft">
                        php artisan lanyard:client
                    </code>
                </p>
            </div>

            <Form
                {...AppsController.store.form()}
                className="flex max-w-[640px] flex-col gap-5 rounded-card border border-line bg-paper px-5 py-5"
            >
                {({ processing, errors }) => (
                    <>
                        <div className="grid gap-2">
                            <Label htmlFor="name">Name</Label>
                            <Input
                                id="name"
                                name="name"
                                required
                                maxLength={100}
                                {...described('name', errors)}
                            />
                            <p
                                id="name-hint"
                                className="text-[13px] text-muted-foreground"
                            >
                                As people see it: on their apps page and when
                                they consent.
                            </p>
                            <InputError id="name-error" message={errors.name} />
                        </div>

                        <fieldset className="grid gap-3">
                            <legend className="mb-1 text-[13px] font-medium text-foreground/80">
                                Kind
                            </legend>
                            {KINDS.map(([value, label, hint]) => (
                                <label
                                    key={value}
                                    className="flex items-start gap-3 text-sm"
                                >
                                    <input
                                        type="radio"
                                        name="public"
                                        value={value}
                                        defaultChecked={value === '0'}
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
                                message={errors.public ?? errors.secret}
                            />
                        </fieldset>

                        <div className="grid gap-2">
                            <Label htmlFor="redirect_uris">Redirect URIs</Label>
                            <Textarea
                                id="redirect_uris"
                                name="redirect_uris"
                                required
                                rows={2}
                                className="font-mono text-[12.5px]"
                                {...described('redirect_uris', errors)}
                            />
                            <p
                                id="redirect_uris-hint"
                                className="text-[13px] text-muted-foreground"
                            >
                                Where sign-ins come back to, one a line, matched
                                exactly.
                            </p>
                            <InputError
                                id="redirect_uris-error"
                                message={errors.redirect_uris}
                            />
                        </div>

                        <div className="grid gap-2">
                            <Label htmlFor="post_logout_redirect_uris">
                                After logout (optional)
                            </Label>
                            <Textarea
                                id="post_logout_redirect_uris"
                                name="post_logout_redirect_uris"
                                rows={2}
                                className="font-mono text-[12.5px]"
                                {...described(
                                    'post_logout_redirect_uris',
                                    errors,
                                )}
                            />
                            <p
                                id="post_logout_redirect_uris-hint"
                                className="text-[13px] text-muted-foreground"
                            >
                                Where signing out may come back to, one a line.
                            </p>
                            <InputError
                                id="post_logout_redirect_uris-error"
                                message={errors.post_logout_redirect_uris}
                            />
                        </div>

                        <div className="grid gap-2">
                            <Label htmlFor="backchannel_logout_uri">
                                Back-channel logout URI (optional)
                            </Label>
                            <Input
                                id="backchannel_logout_uri"
                                name="backchannel_logout_uri"
                                type="url"
                                className="font-mono text-[12.5px]"
                                {...described('backchannel_logout_uri', errors)}
                            />
                            <p
                                id="backchannel_logout_uri-hint"
                                className="text-[13px] text-muted-foreground"
                            >
                                Where Lanyard tells it that someone signed out.
                            </p>
                            <InputError
                                id="backchannel_logout_uri-error"
                                message={errors.backchannel_logout_uri}
                            />
                        </div>

                        <div className="flex items-start gap-3">
                            <Checkbox
                                id="third_party"
                                name="third_party"
                                value="1"
                                className="mt-0.5"
                                aria-describedby="third_party-hint"
                            />
                            <div className="grid gap-1.5">
                                <Label htmlFor="third_party">
                                    Ask people to consent
                                </Label>
                                <p
                                    id="third_party-hint"
                                    className="text-[13px] text-muted-foreground"
                                >
                                    Each person consents before it gets
                                    anything, as for an app another organisation
                                    runs.
                                </p>
                            </div>
                        </div>

                        <Button
                            type="submit"
                            disabled={processing}
                            className="self-start"
                        >
                            Register app
                        </Button>
                    </>
                )}
            </Form>
        </>
    );
}
