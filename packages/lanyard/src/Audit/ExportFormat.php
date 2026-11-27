<?php

namespace Lanyard\Audit;

/** The formats AuditLog::export() writes: CSV (RFC 4180) or JSON Lines. */
enum ExportFormat: string
{
    case Csv = 'csv';
    case JsonLines = 'jsonl';
}
