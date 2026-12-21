<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Core\Matching;

final class MatchReviewPolicy
{
    /**
     * SQL: candidate `c` points at another candidate, or a person must resolve its match. JSON true reads as
     * 'true' on MySQL and MariaDB and as 1 on SQLite (WordPress Playground, #258); JSON_UNQUOTE exists only on
     * the first two.
     */
    public const PENDING_MATCH_SQL = "CASE WHEN JSON_VALID(c.fields) THEN"
        . " (JSON_EXTRACT(c.fields, '$.matched_candidate_id') > 0"
        . " OR CAST(JSON_EXTRACT(c.fields, '$.match_review_required') AS CHAR) IN ('true','1'))"
        . ' ELSE 0 END';

    /**
     * @param array<string, mixed> $fields
     */
    public static function requiresManualReview(array $fields): bool
    {
        if (array_key_exists('matched_candidate_id', $fields)) {
            return true;
        }

        if (! array_key_exists('match_review_required', $fields)) {
            return false;
        }

        return ! is_bool($fields['match_review_required']) || $fields['match_review_required'];
    }
}
