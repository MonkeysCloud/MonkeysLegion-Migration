<?php

declare(strict_types=1);

namespace MonkeysLegion\Migration\Lint;

/** An advisory finding about a planned schema change. */
final readonly class MigrationWarning
{
    public function __construct(
        public string $code,
        public string $table,
        public ?string $subject,
        public string $message,
        public string $recommendation,
    ) {
    }
}
