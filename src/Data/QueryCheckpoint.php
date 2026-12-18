<?php

declare(strict_types=1);

namespace RaceProof\Laravel\Data;

use JsonSerializable;
use RaceProof\Laravel\Exceptions\InvalidRacePlan;
use RaceProof\Laravel\Support\Input;

/**
 * A checkpoint that a worker reaches just before it runs the first query whose
 * SQL contains the given text, instead of at a race_point() call.
 *
 * The match ignores case, identifier quotes (`, ", [ and ]) and repeated
 * whitespace, so "update products" matches the SQL Laravel sends to MySQL,
 * PostgreSQL and SQLite. The text must start and end on word boundaries:
 * "update products" does not match "update products_archive".
 */
final readonly class QueryCheckpoint implements JsonSerializable
{
    public const MAX_QUERY_LENGTH = 500;

    private string $pattern;

    public function __construct(
        public string $checkpoint,
        public string $beforeQuery,
    ) {
        $normalized = self::normalize($beforeQuery);

        if ($normalized === '') {
            throw new InvalidRacePlan("Checkpoint [{$checkpoint}] needs query text to match.");
        }

        if (strlen($beforeQuery) > self::MAX_QUERY_LENGTH) {
            throw new InvalidRacePlan(
                "The query text for checkpoint [{$checkpoint}] is longer than ".self::MAX_QUERY_LENGTH.' characters.',
            );
        }

        $this->pattern = '/(?<![a-z0-9_$])'.preg_quote($normalized, '/').'(?![a-z0-9_$])/';
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            Input::string($data, 'checkpoint'),
            Input::string($data, 'before_query'),
        );
    }

    public function matches(string $sql): bool
    {
        return preg_match($this->pattern, self::normalize($sql)) === 1;
    }

    /** @return array{checkpoint: string, before_query: string} */
    public function jsonSerialize(): array
    {
        return [
            'checkpoint' => $this->checkpoint,
            'before_query' => $this->beforeQuery,
        ];
    }

    private static function normalize(string $sql): string
    {
        $unquoted = str_replace(['`', '"', '[', ']'], '', strtolower($sql));

        return trim((string) preg_replace('/\s+/', ' ', $unquoted));
    }
}
