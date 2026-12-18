<?php

declare(strict_types=1);

namespace RaceProof\Laravel\Support;

/**
 * Reads what a SQL statement does well enough to find a write to a table the
 * worker read before. It looks at the statement's leading keywords and at the
 * names after FROM, JOIN, INTO and UPDATE; it does not parse SQL.
 *
 * @internal
 */
final class SqlStatement
{
    private const TABLE = '([a-z0-9_$]+(?:\.[a-z0-9_$]+)*)';

    /**
     * Lowercase, without identifier quotes (`, ", [ and ]) and with runs of
     * whitespace collapsed, so the same text matches on every database.
     */
    public static function normalize(string $sql): string
    {
        $unquoted = str_replace(['`', '"', '[', ']'], '', strtolower($sql));

        return trim((string) preg_replace('/\s+/', ' ', $unquoted));
    }

    /**
     * The tables a SELECT reads, without schema prefixes. Empty for any other
     * statement, including the SELECT inside an INSERT ... SELECT.
     *
     * @return list<string>
     */
    public static function readTables(string $sql): array
    {
        $normalized = self::normalize($sql);

        if (preg_match('/^(?:\( ?)?(?:select|with)\b/', $normalized) !== 1) {
            return [];
        }

        preg_match_all('/\b(?:from|join) '.self::TABLE.'/', $normalized, $matches);

        return array_values(array_unique(array_map(self::withoutSchema(...), $matches[1])));
    }

    /**
     * The table an INSERT, REPLACE, UPDATE or DELETE writes to, without its
     * schema prefix, or null for any other statement.
     */
    public static function writtenTable(string $sql): ?string
    {
        $normalized = self::normalize($sql);
        $patterns = [
            '/^(?:insert|replace)(?: (?:or [a-z]+|ignore|low_priority|high_priority|delayed))* into '.self::TABLE.'/',
            '/^update(?: (?:or [a-z]+|ignore|low_priority|only))* '.self::TABLE.'/',
            // MySQL names the target before FROM when the delete has joins:
            // delete p from products as p inner join ...
            '/^delete(?: (?:low_priority|quick|ignore))*(?: [a-z0-9_$.]+)?? from (?:only )?'.self::TABLE.'/',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $normalized, $match) === 1) {
                return self::withoutSchema($match[1]);
            }
        }

        return null;
    }

    private static function withoutSchema(string $table): string
    {
        $position = strrpos($table, '.');

        return $position === false ? $table : substr($table, $position + 1);
    }
}
