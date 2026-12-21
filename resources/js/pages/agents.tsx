import { Form, Head, usePage } from '@inertiajs/react';
import { Bot } from 'lucide-react';
import InputError from '@/components/input-error';
import { ago } from '@/components/keyring/sign-in-methods';
import { Button } from '@/components/ui/button';
import { InsetCard, InsetCardList } from '@/components/ui/inset-card';
import { revoke } from '@/routes/lanyard/agents';

/**
 * Lanyard's your agents: the apps this account allowed to act for it, and
 * those holding a live token for one of its apps (an AI agent, say).
 */
type Agent = {
    clientId: string;
    name: string;
    /** For an agent known by its metadata document: the host of its URL. */
    host: string | null;
    /** The apps it may use for this account, by name. */
    apps: string[];
    /** What it may do, as the consent page words it. */
    scopes: string[];
    consentedAt: string | null;
    lastUsedAt: string | null;
};

function when(agent: Agent): string {
    const parts = [
        agent.consentedAt && `allowed ${ago(agent.consentedAt)}`,
        agent.lastUsedAt && `last used ${ago(agent.lastUsedAt)}`,
    ].filter(Boolean);

    return parts.join(' · ');
}

export default function Agents() {
    const { agents, errors } = usePage<{
        agents: Agent[];
        errors: Record<string, string>;
    }>().props;

    return (
        <>
            <Head title="Your agents" />
            <div className="mx-auto flex w-full max-w-3xl flex-1 flex-col gap-7 px-4 pt-8 pb-14 sm:px-6">
                <div className="space-y-1">
                    <h1 className="text-[30px] leading-[1.1] font-medium">
                        Your agents
                    </h1>
                    <p className="max-w-prose text-[15px] text-muted-foreground">
                        Apps and AI agents you allowed to act for you, or that
                        can still use one of your apps. Revoke one to take back
                        what you allowed it.
                    </p>
                </div>

                {agents.length === 0 ? (
                    <InsetCard className="items-center gap-2 px-6 py-10 text-center">
                        <Bot className="size-6 text-muted-foreground" />
                        <p className="text-sm font-medium">
                            Nothing acts for you yet
                        </p>
                        <p className="max-w-sm text-sm text-muted-foreground">
                            When you allow an app or an AI agent to use your
                            account, it shows up here, and you can take it back
                            at any time.
                        </p>
                    </InsetCard>
                ) : (
                    <div className="space-y-2">
                        <InsetCard>
                            <InsetCardList>
                                {agents.map((agent) => (
                                    <li
                                        key={agent.clientId}
                                        className="flex items-start justify-between gap-4 px-3.5 py-3 text-[13.5px] text-soft"
                                    >
                                        <div className="min-w-0 space-y-1">
                                            <p className="font-semibold text-ink">
                                                {agent.name}
                                                {agent.host && (
                                                    <span className="ml-2 font-mono text-xs font-normal text-muted-foreground">
                                                        {agent.host}
                                                    </span>
                                                )}
                                            </p>
                                            {agent.apps.length > 0 && (
                                                <p>
                                                    Uses {agent.apps.join(', ')}
                                                </p>
                                            )}
                                            {agent.scopes.length > 0 && (
                                                <ul className="list-disc pl-4 text-muted-foreground">
                                                    {agent.scopes.map(
                                                        (scope) => (
                                                            <li key={scope}>
                                                                {scope}
                                                            </li>
                                                        ),
                                                    )}
                                                </ul>
                                            )}
                                            <p className="text-[12.5px] text-muted-foreground">
                                                {when(agent)}
                                            </p>
                                        </div>
                                        <Form
                                            {...revoke.form()}
                                            options={{ preserveScroll: true }}
                                        >
                                            {({ processing }) => (
                                                <>
                                                    <input
                                                        type="hidden"
                                                        name="client_id"
                                                        value={agent.clientId}
                                                    />
                                                    <Button
                                                        size="lg"
                                                        variant="outline"
                                                        disabled={processing}
                                                        aria-label={`Revoke ${agent.name}`}
                                                    >
                                                        Revoke
                                                    </Button>
                                                </>
                                            )}
                                        </Form>
                                    </li>
                                ))}
                            </InsetCardList>
                        </InsetCard>
                        {/* The refusal is the API’s, worded for operators; the list already shows what acts for you now. */}
                        <InputError
                            message={
                                errors.client_id &&
                                'That agent isn’t on your list any more. The list above is up to date.'
                            }
                        />
                    </div>
                )}
            </div>
        </>
    );
}
