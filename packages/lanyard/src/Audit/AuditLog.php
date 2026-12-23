<?php

namespace Lanyard\Audit;

use DateInterval;
use Generator;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Lanyard\Support\UtcDateTime;
use Lanyard\Tables;
use Psr\Clock\ClockInterface;
use stdClass;

/**
 * The audit log (lanyard_audit_events), the one place that writes it: each
 * governance change, app sign in, refresh token used twice, signal received,
 * logout token delivered or given up on, and consent given or withdrawn
 * (RecordInAuditLog), with who did it. By ID: never a secret, a token or a
 * person's request reason. Read newest first a page at a time, exported as
 * CSV or JSON Lines, and kept for lanyard.audit.keep_for days (lanyard:prune).
 */
final readonly class AuditLog
{
    /** The row an export writes about itself. */
    public const string EXPORTED = 'audit_exported';

    /** An app sign in: a code redeemed. */
    public const string SIGNED_IN = 'signed_in';

    public const string REFRESH_TOKEN_REUSED = 'refresh_token_reused';

    public const string SIGNAL_RECEIVED = 'signal_received';

    public const string LOGOUT_DELIVERED = 'logout_delivered';

    public const string LOGOUT_FAILED = 'logout_failed';

    public const string CONSENT_GIVEN = 'consent_given';

    public const string CONSENT_WITHDRAWN = 'consent_withdrawn';

    private const int KEEP_FOR_DAYS = 365;

    /** An export's columns, as AuditEvent::toArray() orders them. */
    private const array COLUMNS = ['id', 'occurred_at', 'actor_id', 'action', 'user_id', 'client_id', 'group_id', 'reason', 'details'];

    /** A cell a spreadsheet would read as a formula starts with one of these (OWASP, CSV injection). */
    private const array FORMULA_STARTS = ['=', '+', '-', '@', "\t", "\r"];

    public function __construct(private DatabaseManager $db, private Tables $tables, private ClockInterface $clock, private Repository $config) {}

    /**
     * @param  string|null  $actorId  who did it: a person's ID, or null for an operator, the host's code or the system
     * @param  array<string, mixed>  $details  IDs, names and setting names; never a secret, a token or a person's request reason
     * @param  string|null  $reason  an admin's, given with the change
     */
    public function record(string $action, ?string $actorId, ?string $userId = null, ?string $clientId = null, ?int $groupId = null, array $details = [], ?string $reason = null): void
    {
        $this->table()->insert([
            'occurred_at' => UtcDateTime::now($this->clock),
            'actor_id' => $actorId,
            'action' => $action,
            'user_id' => $userId,
            'client_id' => $clientId,
            'group_id' => $groupId,
            'details' => self::json((object) $details),
            'reason' => $reason,
        ]);
    }

    /**
     * Up to $limit rows, newest first, from before the row with ID $before
     * (null: the newest). "before" is where the next page starts, null on
     * the last.
     *
     * @return array{events: list<AuditEvent>, before: int|null}
     */
    public function page(AuditFilter $filter, ?int $before = null, int $limit = 50): array
    {
        $rows = $this->filtered($filter)
            ->when($before !== null, fn (Builder $query) => $query->where('id', '<', $before))
            ->orderByDesc('id')
            ->limit($limit + 1)
            ->get();
        $events = array_values($rows->take($limit)->map(fn (stdClass $row) => AuditEvent::fromRow($row))->all());

        return ['events' => $events, 'before' => $rows->count() > $limit ? $events[$limit - 1]->id : null];
    }

    /**
     * The rows the filter reads, newest first, as lines to stream: CSV with
     * a header (every cell quoted, one starting like a formula after a ')
     * or one JSON object a line. Writes its own row first, with the format
     * and the filter.
     *
     * @return Generator<int, string>
     */
    public function export(AuditFilter $filter, ExportFormat $format, ?string $actorId): Generator
    {
        $this->record(self::EXPORTED, $actorId, details: ['format' => $format->value, 'filter' => $filter->toArray()]);

        return $this->lines($filter, $format);
    }

    /** Delete the rows older than lanyard.audit.keep_for days (null or 0: none, ever); returns how many. */
    public function prune(): int
    {
        $days = (int) $this->config->get('lanyard.audit.keep_for', self::KEEP_FOR_DAYS);

        if ($days < 1) {
            return 0;
        }

        return $this->table()->where('occurred_at', '<', UtcDateTime::of($this->clock->now()->sub(new DateInterval("P{$days}D"))))->delete();
    }

    /** @return Generator<int, string> */
    private function lines(AuditFilter $filter, ExportFormat $format): Generator
    {
        if ($format === ExportFormat::Csv) {
            yield self::csv(self::COLUMNS);
        }

        foreach ($this->filtered($filter)->lazyByIdDesc(500) as $row) {
            $event = AuditEvent::fromRow($row)->toArray();

            yield $format === ExportFormat::Csv
                ? self::csv([...$event, 'details' => self::json((object) $event['details'])])
                : self::json([...$event, 'details' => (object) $event['details']])."\n";
        }
    }

    /** @param  array<array-key, string|int|null>  $cells */
    private static function csv(array $cells): string
    {
        return implode(',', array_map(function (string|int|null $cell) {
            $text = (string) $cell;

            if ($text !== '' && in_array($text[0], self::FORMULA_STARTS, true)) {
                $text = "'{$text}";
            }

            return '"'.str_replace('"', '""', $text).'"';
        }, $cells))."\r\n";
    }

    private static function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private function filtered(AuditFilter $filter): Builder
    {
        $query = $this->table();

        if ($filter->actions !== []) {
            $query->whereIn('action', $filter->actions);
        }

        // Compared with null, so a "0" ID filters too.
        foreach (['actor_id' => $filter->actorId, 'user_id' => $filter->userId, 'client_id' => $filter->clientId, 'group_id' => $filter->groupId] as $column => $value) {
            if ($value !== null) {
                $query->where($column, $value);
            }
        }

        if ($filter->clientIds !== null) {
            $query->whereIn('client_id', $filter->clientIds);
        }

        if ($filter->since !== null) {
            $query->where('occurred_at', '>=', UtcDateTime::of($filter->since));
        }

        if ($filter->until !== null) {
            $query->where('occurred_at', '<', UtcDateTime::of($filter->until));
        }

        return $query;
    }

    private function table(): Builder
    {
        return $this->db->table($this->tables->name('audit_events'));
    }
}
