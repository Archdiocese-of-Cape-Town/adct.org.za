<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Confirm;

use InvalidArgumentException;

final readonly class ConfirmationCandidate
{
    /**
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $recurrence
     * @param list<string> $notes
     * @param array<string, mixed> $fieldConfidence the stored `field_confidence`; any other shape is ignored,
     *        so a candidate parsed before per-field scoring still renders
     */
    public function __construct(
        public int $id,
        public array $fields,
        public array $recurrence,
        public float $confidence,
        public array $notes,
        public string $matchKind = 'new',
        public ?string $matchTitle = null,
        public array $fieldConfidence = []
    ) {
        if ($id < 1 || ! is_finite($confidence) || $confidence < 0 || $confidence > 1) {
            throw new InvalidArgumentException('A confirmation preview candidate has invalid identifiers or confidence.');
        }
        if (! array_is_list($notes) || array_filter($notes, static fn (mixed $note): bool => ! is_string($note)) !== []) {
            throw new InvalidArgumentException('Confirmation preview notes must be a list of text.');
        }
    }

    /** @return array<string, array{score: float, origin: string, flags: list<string>}> */
    public function fieldScores(): array
    {
        $scores = [];
        foreach ((array) ($this->fieldConfidence['fields'] ?? []) as $name => $entry) {
            if (is_string($name) && is_array($entry) && is_numeric($entry['score'] ?? null)) {
                $scores[$name] = [
                    'score' => (float) $entry['score'],
                    'origin' => is_string($entry['origin'] ?? null) ? $entry['origin'] : 'unknown',
                    'flags' => array_values(array_filter((array) ($entry['flags'] ?? []), 'is_string')),
                ];
            }
        }

        return $scores;
    }
}
