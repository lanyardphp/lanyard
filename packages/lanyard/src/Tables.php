<?php

namespace Lanyard;

/** The names of Lanyard's tables, with the configured prefix (lanyard.table_prefix), for its services. */
final readonly class Tables
{
    public function __construct(public string $prefix) {}

    public function name(string $name): string
    {
        return $this->prefix.$name;
    }
}
