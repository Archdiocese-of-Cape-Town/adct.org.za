<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Intake;

use ADCT\ParishIntake\Core\Parsing\ParseOutcome;
use ADCT\ParishIntake\Intake\EventCandidateRepository;
use InvalidArgumentException;
use JsonException;

/** Replaces a message's draft candidates with a new parse. Not final: tests replace it with small in-memory fakes. */
class EventCandidateStore
{
    public function __construct(private EventCandidateRepository $candidates)
    {
    }

    public function replaceDraftCandidatesForMessage(
        int $messageId,
        ParseOutcome $outcome,
        string $timestamp
    ): void {
        $this->candidates->replaceDraftCandidatesForMessage($messageId, $this->candidateRows($outcome), $timestamp);
    }

    /**
     * A parse as candidate rows (block_index first); shared by mail processing and PDF sources (ADR 0031).
     *
     * @return list<array<string, mixed>>
     */
    public function candidateRows(ParseOutcome $outcome): array
    {
        $candidates = [];

        foreach ($outcome->getCandidates() as $candidate) {
            $blockIndex = $candidate->getBlockIndex();

            if ($blockIndex === null) {
                throw new InvalidArgumentException('An event candidate has no source block index.');
            }

            $fields = $candidate->fields();
            $fields['source_snippet'] = $candidate->getSourceSnippet();
            $fields['reprocess_needed'] = $candidate->needsReprocess();
            if ($candidate->usedAi()) {
                $fields['ai_fields_filled'] = $candidate->getAiFieldsFilled();
            }
            $recurrence = $candidate->getRecurrence();

            $candidates[] = [
                'block_index' => $blockIndex,
                'parish_id' => $this->nullablePositiveId($candidate->getField('parish_id')),
                'fields' => $this->encode($fields),
                'recurrence' => $recurrence === [] ? null : $this->encode($recurrence),
                'confidence' => $candidate->getConfidence(),
                'parser_version' => $candidate->getParserVersion(),
                'strategies' => $this->encode($candidate->getStrategies()),
                'notes' => $this->encode($candidate->getNotes()),
                'ai_used' => $candidate->usedAi() ? 1 : 0,
                'ai_provider' => $candidate->getAiProvider(),
                'ai_model' => $candidate->getAiModel(),
            ];
        }

        return $candidates;
    }

    /**
     * A candidate typed on the parish portal (ADR 0028): already confirmed by its signed-in submitter, with
     * no inbound message. The caller owns the transaction and the audit row. $contactChange records the
     * submitter as approver (`contact_change`) only when the injected publication authority said yes (ADR 0023).
     *
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $recurrence
     */
    public function addSubmission(
        int $parishId,
        array $fields,
        array $recurrence,
        string $matchKind,
        ?int $eventId,
        string $confirmedBy,
        string $timestamp,
        bool $contactChange = false
    ): int {
        if ($parishId < 1 || ! in_array($matchKind, ['new', 'update', 'cancellation'], true) || ($matchKind === 'new') !== ($eventId === null)) {
            throw new InvalidArgumentException('A portal submission needs a parish, and an event only for a change.');
        }
        $approval = $contactChange && $eventId !== null
            ? ['approved_by' => $confirmedBy, 'approved_at' => $timestamp, 'approved_via' => 'contact_change']
            : [];

        return $this->candidates->insert([
            'parish_id' => $parishId,
            'fields' => $this->encode($fields),
            'recurrence' => $recurrence === [] ? null : $this->encode($recurrence),
            'confidence' => 1.0,
            'notes' => '[]',
            'match_kind' => $matchKind,
            'source' => 'portal',
            'status' => 'awaiting_approval',
            'confirmed_by' => $confirmedBy,
            'confirmed_at' => $timestamp,
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ] + ($eventId === null ? [] : ['match_event_id' => $eventId]) + $approval);
    }

    public function discardDraftCandidatesForMessage(int $messageId, string $timestamp): void
    {
        $this->candidates->replaceDraftCandidatesForMessage($messageId, [], $timestamp);
    }

    /**
     * @throws JsonException
     */
    private function encode(array $value): string
    {
        return json_encode(
            $value,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );
    }

    private function nullablePositiveId(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if (! is_int($id)) {
            throw new InvalidArgumentException('An event candidate parish ID must be positive.');
        }

        return $id;
    }
}
