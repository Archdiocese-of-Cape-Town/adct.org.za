<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Core\Matching;

final class MatchReviewPolicy
{
    /**
     * requiresManualReview() in SQL, for candidate `c`: retention deletes files by it, so the two must agree on
     * every value (QueueClassificationCheck compares them). It looks for the key as text because databases differ
     * on JSON null and booleans (#258). Every writer uses compact JSON, and a quote inside a value is escaped, so
     * `"name":` can only be a key.
     */
    public const PENDING_MATCH_SQL = "CASE WHEN JSON_VALID(c.fields) THEN"
        . " (INSTR(c.fields, '\"matched_candidate_id\":') > 0"
        . " OR (INSTR(c.fields, '\"match_review_required\":') > 0"
        . " AND INSTR(c.fields, '\"match_review_required\":false') = 0))"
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
