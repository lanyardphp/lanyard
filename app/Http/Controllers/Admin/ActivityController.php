<?php

namespace App\Http\Controllers\Admin;

use App\Admin\ConsoleAuthorizer;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Lanyard\Access\Events\AccessChanged;
use Lanyard\Access\Models\Group;
use Lanyard\Admin\Ability;
use Lanyard\Audit\AuditEvent;
use Lanyard\Audit\AuditFilter;
use Lanyard\Audit\AuditLog;
use Lanyard\Audit\ExportFormat;
use Lanyard\Audit\RecordInAuditLog;
use Lanyard\Events\AdminRoleChanged;
use Lanyard\Events\PersonChanged;
use Lanyard\Events\ProviderChanged;
use Lanyard\Lanyard;
use Lanyard\Models\Client;
use Lanyard\Models\SignalSender;
use Lanyard\Models\Stream;
use Lanyard\SecurityEvents\LogoutDeliveryState;
use Lanyard\SecurityEvents\SsfDeliveries;
use Lanyard\Support\UtcDateTime;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The console's activity: the audit log newest first, a page at a time,
 * one line per row with its time, what happened, to whom and by whom,
 * filtered by a chip (sign-ins, access, logout, signals, agents). Beside
 * it the signals sent on each app's stream and the senders signals are
 * taken from. An owner exports every row a chip reads as CSV or JSON
 * Lines, after a verification in the last five minutes; the export
 * writes its own row.
 *
 * @internal
 */
final class ActivityController extends Controller
{
    /** The chips, by their query value; the first is the default. */
    private const array KINDS = ['all', 'sign-ins', 'access', 'logout', 'signals', 'agents'];

    /** How many rows a page shows. */
    private const int PAGE = 100;

    private const array ACCESS = [
        AccessChanged::GROUP_CREATED, AccessChanged::GROUP_RENAMED, AccessChanged::GROUP_DELETED,
        AccessChanged::MEMBER_ADDED, AccessChanged::MEMBER_REMOVED, AccessChanged::MEMBER_EXPIRY_SET,
        AccessChanged::CLIENT_ACCESS_SET, AccessChanged::ASSIGNED, AccessChanged::UNASSIGNED,
        AccessChanged::ASSIGNMENT_EXPIRY_SET, AccessChanged::CLIENT_REQUESTABLE_SET,
        AccessChanged::REQUESTED, AccessChanged::REQUEST_APPROVED, AccessChanged::REQUEST_DENIED,
        AccessChanged::CLIENT_MINIMUM_SET, AccessChanged::GROUP_MINIMUM_SET,
        AccessChanged::CLIENT_CLAIM_MAPPED, AccessChanged::CLAIM_GROUP_ADDED, AccessChanged::CLAIM_GROUP_REMOVED,
        PersonChanged::INVITED, PersonChanged::UNLOCKED, PersonChanged::OFFBOARDED, PersonChanged::ENABLED,
    ];

    private const array LOGOUT = [RecordInAuditLog::LOGOUT_DELIVERED, RecordInAuditLog::LOGOUT_FAILED, PersonChanged::SESSIONS_ENDED];

    private const array SIGNALS = [
        RecordInAuditLog::SIGNAL_RECEIVED, ProviderChanged::STREAM_SET, ProviderChanged::STREAM_REMOVED,
        ProviderChanged::SIGNAL_SENDER_SAVED, ProviderChanged::SIGNAL_SENDER_REMOVED,
    ];

    /** Actions whose own words read badly; the rest are named by them. */
    private const array LABELS = [
        AccessChanged::REQUESTED => 'Access requested',
        AdminRoleChanged::BREAK_GLASS_ACTIVATED => 'Break-glass activated',
        RecordInAuditLog::REFRESH_TOKEN_REUSED => 'Refresh token used twice',
        RecordInAuditLog::LOGOUT_DELIVERED => 'Logout token delivered',
        RecordInAuditLog::LOGOUT_FAILED => 'Logout token not delivered',
        AuditLog::EXPORTED => 'Activity exported',
    ];

    /** What a row's details add to its line, by key. */
    private const array SHOWN = ['acr', 'min_acr', 'access', 'requestable', 'role', 'event_type', 'issuer', 'format', 'sessions', 'factors'];

    /** The rows that end well: the only green line. */
    private const array WENT_WELL = [
        RecordInAuditLog::SIGNED_IN, RecordInAuditLog::LOGOUT_DELIVERED, RecordInAuditLog::SIGNAL_RECEIVED,
        RecordInAuditLog::CONSENT_GIVEN, AccessChanged::REQUEST_APPROVED,
    ];

    public function __construct(private readonly ConsoleAuthorizer $authorizer) {}

    public function index(Request $request, AuditLog $audit): Response
    {
        $kind = self::kind($request->query('kind'));
        $before = $request->query('before');
        $page = $audit->page(self::filter($kind), is_string($before) && ctype_digit($before) ? (int) $before : null, self::PAGE);
        $canExport = $this->authorizer->allows((string) $request->user()->getAuthIdentifier(), Ability::ExportAuditLog);

        return Inertia::render('admin/activity', [
            'kind' => $kind,
            'lines' => self::lines($page['events']),
            'before' => $page['before'],
            'sent' => self::sent(),
            'received' => self::received(),
            'canExport' => $canExport,
            // The export is a plain form, so the browser downloads what it answers.
            'csrfToken' => $canExport ? csrf_token() : null,
        ]);
    }

    /** Every row the chip reads, newest first, as a file; the export writes its own row first. */
    public function export(Request $request, AuditLog $audit): StreamedResponse
    {
        $request->validate(['format' => ['required', Rule::enum(ExportFormat::class)], 'kind' => ['nullable', Rule::in(self::KINDS)]]);
        $format = ExportFormat::from((string) $request->input('format'));
        $kind = self::kind($request->input('kind'));
        $lines = $audit->export(self::filter($kind), $format, (string) $request->user()->getAuthIdentifier());

        return response()->streamDownload(function () use ($lines) {
            foreach ($lines as $line) {
                echo $line;
            }
        }, "activity-{$kind}-".Date::now()->utc()->format('Ymd-His').".{$format->value}", [
            'Content-Type' => $format === ExportFormat::Csv ? 'text/csv; charset=UTF-8' : 'application/jsonl; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** What an audit row's action is called in the console. */
    public static function label(string $action): string
    {
        return self::LABELS[$action] ?? Str::of($action)->replace('_', ' ')->replaceStart('client ', 'app ')->ucfirst()->toString();
    }

    private static function kind(mixed $given): string
    {
        return in_array($given, self::KINDS, true) ? (string) $given : self::KINDS[0];
    }

    private static function filter(string $kind): AuditFilter
    {
        return match ($kind) {
            'sign-ins' => new AuditFilter([RecordInAuditLog::SIGNED_IN]),
            'access' => new AuditFilter(self::ACCESS),
            'logout' => new AuditFilter(self::LOGOUT),
            'signals' => new AuditFilter(self::SIGNALS),
            // ponytail: every agent's ID in the query; a subquery on clients if agents run to thousands.
            'agents' => new AuditFilter(clientIds: array_values(Client::query()->where('metadata_document', true)->pluck('id')->all())),
            default => new AuditFilter,
        };
    }

    /**
     * Each row as a line: what happened, to whom, at which app or group,
     * what its details add and who did it, when that isn't the person it's
     * about. Names are looked up now, so a person or app gone since shows
     * by ID.
     *
     * @param  list<AuditEvent>  $events
     * @return list<array{id: int, at: string, key: string, text: string, wentWell: bool}>
     */
    private static function lines(array $events): array
    {
        $people = User::query()->whereKey(array_filter([...array_column($events, 'userId'), ...array_column($events, 'actorId')]))->pluck('name', 'id');
        $apps = Client::query()->whereKey(array_filter(array_column($events, 'clientId')))->get()->keyBy('id');
        $groups = Group::query()->whereKey(array_filter(array_column($events, 'groupId')))->pluck('display_name', 'id');

        return array_map(function (AuditEvent $event) use ($people, $apps, $groups) {
            $app = $event->clientId === null ? null : $apps->get($event->clientId);
            $details = [];

            foreach (array_intersect_key($event->details, array_flip(self::SHOWN)) as $key => $value) {
                $details[] = match (true) {
                    is_array($value) => implode(' ', $value),
                    $key === 'event_type' => Str::afterLast((string) $value, '/'),
                    $key === 'sessions' => $value === 'all' ? 'everywhere' : 'one browser',
                    default => (string) ($value ?? 'none'),
                };
            }

            $actor = $event->actorId === null || $event->actorId === $event->userId ? null : 'by '.($people[$event->actorId] ?? $event->actorId);

            return [
                'id' => $event->id,
                'at' => $event->occurredAt->format(DATE_ATOM),
                'key' => self::key($event->action),
                'text' => implode(' · ', array_filter([
                    self::label($event->action),
                    $event->userId === null ? null : (string) ($people[$event->userId] ?? $event->userId),
                    match (true) {
                        $app === null => $event->clientId,
                        // An agent names itself, so its document's host goes beside the name.
                        $app->metadataDocumentHost() !== null => "{$app->name} ({$app->metadataDocumentHost()})",
                        default => $app->name,
                    },
                    $event->groupId === null ? null : (string) ($groups[$event->groupId] ?? $event->details['group'] ?? "Group {$event->groupId}"),
                    ...$details,
                    $actor,
                ], fn (?string $part) => $part !== null && $part !== '')),
                'wentWell' => in_array($event->action, self::WENT_WELL, true),
            ];
        }, $events);
    }

    /** The word in a line's second column: the chip it's under, else what it's about. */
    private static function key(string $action): string
    {
        return match (true) {
            $action === RecordInAuditLog::SIGNED_IN => 'sign-in',
            in_array($action, self::ACCESS, true) => 'access',
            in_array($action, self::LOGOUT, true) => 'logout',
            in_array($action, self::SIGNALS, true) => 'signal',
            str_starts_with($action, 'client_') => 'app',
            str_starts_with($action, 'signing_key_') => 'key',
            str_starts_with($action, 'admin_role_'), $action === AdminRoleChanged::BREAK_GLASS_ACTIVATED => 'admin',
            $action === RecordInAuditLog::REFRESH_TOKEN_REUSED => 'token',
            default => Str::before($action, '_'),
        };
    }

    /**
     * Each app's stream, by the app's name, with how its signals are going: when the last one
     * was taken, how many wait, why the first in line waits (its last
     * answer and next try) and how many failed every attempt.
     *
     * @return list<array<string, mixed>>
     */
    private static function sent(): array
    {
        $streams = Stream::query()->get();
        $names = Client::query()->whereKey($streams->pluck('client_id'))->pluck('name', 'id');
        $deliveries = fn () => DB::table(Lanyard::table('event_deliveries'))->whereIn('channel', SsfDeliveries::CHANNELS)->whereIn('stream_id', $streams->modelKeys());
        $pending = LogoutDeliveryState::Pending->value;
        $totals = $deliveries()->groupBy('stream_id')->selectRaw(
            'stream_id, max(case when status = ? then delivered_at end) as delivered_at, sum(case when status = ? then 1 else 0 end) as queued, min(case when status = ? then id end) as first_queued, sum(case when status = ? then 1 else 0 end) as failed',
            [LogoutDeliveryState::Delivered->value, $pending, $pending, LogoutDeliveryState::Failed->value],
        )->get()->keyBy('stream_id');
        $firsts = $deliveries()->whereIn('id', $totals->pluck('first_queued')->filter())->get()->keyBy('stream_id');

        return array_values($streams->map(function (Stream $stream) use ($names, $totals, $firsts) {
            $totals = $totals->get($stream->id);
            $first = $firsts->get($stream->id);

            return [
                'app' => (string) ($names[$stream->client_id] ?? $stream->client_id),
                'status' => $stream->status,
                'deliveredAt' => self::time($totals?->delivered_at),
                'queued' => (int) ($totals->queued ?? 0),
                'failed' => (int) ($totals->failed ?? 0),
                'lastAnswer' => $first?->attempts > 0 ? $first->last_status : null,
                'triedAt' => $first?->attempts > 0 ? self::time($first->updated_at) : null,
                'nextTryAt' => self::time($first?->next_attempt_at),
            ];
        })->sortBy('app')->all());
    }

    /**
     * Each sender signals are taken from, with the kinds it may send and
     * when one was last taken (while the IdP keeps its ID against replay).
     *
     * @return list<array{issuer: string, app: string|null, events: list<string>, receivedAt: string|null}>
     */
    private static function received(): array
    {
        $senders = SignalSender::query()->with('client')->orderBy('issuer')->get();
        $last = DB::table(Lanyard::table('received_signals'))->whereIn('issuer', $senders->pluck('issuer'))
            ->groupBy('issuer')->selectRaw('issuer, max(received_at) as received_at')->pluck('received_at', 'issuer');

        return array_values($senders->map(fn (SignalSender $sender) => [
            'issuer' => $sender->issuer,
            'app' => $sender->client?->name,
            'events' => array_map(fn (string $type) => Str::afterLast($type, '/'), $sender->event_types),
            'receivedAt' => self::time($last[$sender->issuer] ?? null),
        ])->all());
    }

    /** A UTC time as stored, as ISO 8601; null for none. */
    private static function time(mixed $stored): ?string
    {
        return $stored === null ? null : UtcDateTime::parse((string) $stored)->format(DATE_ATOM);
    }
}
