<?php

namespace Lanyard\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;
use Illuminate\Validation\ValidationException;
use Lanyard\Access\Access;
use Lanyard\Access\AccessRequests;
use Lanyard\Access\Assignments;
use Lanyard\Access\ClaimGroups;
use Lanyard\Access\ClientAccess;
use Lanyard\Access\RaisedMinimums;
use Lanyard\Access\Removals;
use Lanyard\Clients\Clients;
use Lanyard\Clients\Resources;
use Lanyard\Models\Client;
use Lanyard\Models\Stream;
use Lanyard\SecurityEvents\Streams;

#[Signature('lanyard:client-settings
    {client-id : The client\'s ID, as lanyard:client printed it}
    {--access= : Who may use it: everyone; assigned (those assigned to it); or exactly these groups, comma-separated, keeping the people assigned (lanyard:assign changes one at a time); left out, it stays as it is}
    {--requestable : Let those it doesn\'t admit ask to use it (lanyard:access-requests decides)}
    {--not-requestable : Stop them asking; requests already made stay to be decided}
    {--min-acr= : The least level anyone signs in to it at, one of the levels this provider declares, or "none" for none of its own; left out, it stays as it is}
    {--apply-now : With --min-acr: sign everyone out of it now, keeping their IdP sessions, so each meets the level at once, not at their next sign in}
    {--claim=* : A claim of its own, released with the profile scope, read from a path on the user model: --claim=department=profile_claims.department (an attribute or accessor the model doesn\'t hide, then keys of a JSON or array cast); an empty path unmaps it; repeat for more}
    {--claim-groups= : The groups its groups claim may name, comma-separated, or "none" for those assigned to it; left out, it stays as it is}
    {--initiate-login-uri= : Where the launcher sends people to sign in to it (OpenID Connect\'s third-party-initiated login), on the origin of one of its redirect URIs, or "none" for nowhere; left out, it stays as it is}
    {--refresh-tokens : Give it a refresh token with each sign in: each works once, rotating, and none outlives the person\'s IdP session}
    {--no-refresh-tokens : Give it none, revoking those it has; left out, it keeps what it has (a new client gets none)}
    {--ssf-push= : Push it security events (SSF, RFC 8935) at this URL, https outside local: every CAEP event Lanyard sends, in an operator\'s stream that replaces any it has}
    {--ssf-poll : Let it poll for them instead (RFC 8936), in an operator\'s stream that replaces any it has}
    {--ssf= : "none" removes its stream; back-channel logout carries on}
    {--ssf-subjects= : How its stream names people: complex (the person and the session, the default) or iss_sub (the person only)}
    {--resource=* : A protected resource it owns (RFC 8707), which agents\' tokens are bound to: an https URL without a fragment, matched exactly; repeat for more, all it owns, or "none" for none; left out, they stay as they are}
    {--third-party : Ask each person to consent before it gets anything, and again for anything more (an app another organisation runs)}
    {--first-party : Sign people in without asking them to consent; left out, it stays as it is}')]
#[Description('Change who may use a client, who may ask to, the level they sign in at, the claims it gets, where the launcher opens it, whether it gets refresh tokens, its security event stream, the resources it owns and whether people are asked to consent, and nothing else of its registration')]
final class ClientSettingsCommand extends Command
{
    use AppliesClientSettings;
    use AppliesMinimumNow;
    use PrintsStoredText;
    use ReportsRefusals;

    /** The stream's options, by the API's word for what each names (Streams), for ReportsRefusals. */
    private const array STREAM_OPTIONS = ['endpoint_url' => '--ssf-push', 'subject_format' => '--ssf-subjects'];

    public function handle(Clients $clients, Assignments $assignments, AccessRequests $requests, Access $access, RaisedMinimums $minimums, ClaimGroups $claimGroups, Resources $resources, DatabaseManager $db, Streams $streams, Removals $removals): int
    {
        $id = $this->argument('client-id');

        try {
            $client = $clients->find($id) ?? throw ValidationException::withMessages(['client-id' => "There is no client \"{$id}\" (client-id)."]);
            $appliesNow = $this->appliesNow();
            [$losing, $signedOut] = $db->transaction(function () use ($clients, $assignments, $requests, $minimums, $claimGroups, $resources, $client, $appliesNow, $streams, $removals) {
                // Before anything is read: --access and --apply-now sign out
                // whoever they reach from what this transaction reads.
                $removals->lockFirst($client);
                $this->applyRequestable($requests, $client);
                $this->applyMinimumAcr($clients, $client);
                $this->applyClaims($clients, $client);
                $this->applyClaimGroups($claimGroups, $client);
                $this->applyInitiateLoginUri($clients, $client);
                $this->applyRefreshTokens($clients, $client);
                $this->applyStream($streams, $client);
                $this->applyResources($resources, $client);
                $this->applyFirstParty($clients, $client);
                $losing = $this->applyAccess($assignments, $client);

                return [$losing, $appliesNow ? $minimums->applyAt($client) : []];
            });
        } catch (ValidationException $refusal) {
            return $this->refused($refusal, [...self::SETTING_OPTIONS, ...self::STREAM_OPTIONS]);
        }

        $app = self::printable($client->name);
        $this->components->info($client->access === ClientAccess::Everyone
            ? "Everyone may use \"{$app}\"."
            : "Only those assigned to \"{$app}\" may use it (lanyard:assign list ".self::printable($client->id).').'
        );
        $this->reportMinimumAcr($client);
        $this->reportClaims($client);
        $this->reportClaimGroups($claimGroups, $client);
        $this->reportInitiateLoginUri($client);
        $this->reportRefreshTokens($client);
        $this->reportStream($streams, $client);
        $this->reportResources($resources, $client);
        $this->reportFirstParty($client);

        if ($appliesNow) {
            $this->reportSignedOut($signedOut);
        }

        $this->reportAccess($access, $client, $losing);

        return self::SUCCESS;
    }

    /**
     * --ssf-push=<url> or --ssf-poll: an operator's stream, replacing any the
     * client has; --ssf=none: no stream; --ssf-subjects: how it names people.
     * None of them for a public client.
     *
     * @throws ValidationException
     */
    private function applyStream(Streams $streams, Client $client): void
    {
        if (! $this->changesStream()) {
            return;
        }

        $streams->checkMayHaveOne($client);
        $push = $this->option('ssf-push');
        $poll = (bool) $this->option('ssf-poll');
        $none = $this->option('ssf');
        $subjects = $this->option('ssf-subjects');

        if ($none !== null && $none !== 'none') {
            throw ValidationException::withMessages(['--ssf' => '--ssf takes only "none", which removes the client\'s stream; --ssf-push or --ssf-poll sets one up.']);
        }

        if (count(array_filter([$push !== null, $poll, $none !== null])) > 1 || $none !== null && $subjects !== null) {
            throw ValidationException::withMessages(['--ssf' => 'Give at most one of --ssf-push, --ssf-poll and --ssf=none, and no --ssf-subjects with --ssf=none.']);
        }

        if ($none !== null) {
            $streams->remove($client);

            return;
        }

        if ($push !== null || $poll) {
            $streams->setByOperator($client, $poll ? Stream::POLL : Stream::PUSH, $push);
        }

        if ($subjects !== null) {
            $streams->setSubjectFormat($client, $subjects);
        }
    }

    /** The client's stream once an --ssf option changed it. */
    private function reportStream(Streams $streams, Client $client): void
    {
        if (! $this->changesStream()) {
            return;
        }

        $stream = $streams->of($client);
        $app = self::printable($client->name);

        if ($stream === null) {
            $this->line("\"{$app}\" has no security event stream.");

            return;
        }

        $this->line($stream->delivery_method === Stream::PUSH
            ? "\"{$app}\" is pushed security events at ".self::printable($stream->endpoint_url).", naming people by {$stream->subject_format} subjects."
            : "\"{$app}\" polls for security events, naming people by {$stream->subject_format} subjects.");
    }

    private function changesStream(): bool
    {
        return $this->option('ssf-push') !== null || $this->option('ssf-poll') || $this->option('ssf') !== null || $this->option('ssf-subjects') !== null;
    }
}
