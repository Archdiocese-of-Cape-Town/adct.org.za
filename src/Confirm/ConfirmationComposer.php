<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Confirm;

use ADCT\ParishIntake\Core\Directory\SenderTrust;
use ADCT\ParishIntake\Core\Ingestion\EmailAddressSafety;
use ADCT\ParishIntake\Infra\Mail\EmailThreadHeaders;
use ADCT\ParishIntake\Infra\Mail\MailPriority;
use ADCT\ParishIntake\Infra\Mail\OutboundEmail;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenBinding;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenEndpoint;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenPurpose;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenService;
use Closure;
use JsonException;
use RuntimeException;

/**
 * Builds the confirmation email, shared by the automatic preview and the reviewer's resend so both send
 * the same email from the same stored fields. Every call mints fresh single-use action tokens.
 */
final class ConfirmationComposer
{
    /** Bumped only when the rendered email changes shape, so an older queue row can be told apart. */
    public const TEMPLATE_FINGERPRINT_VERSION = 'e4.2-confirmation-preview-v2';

    /** @var Closure(string): string */
    private Closure $linkFor;

    /** @param ?Closure(string): string $linkFor the URL for a token; defaults to the action token endpoint */
    public function __construct(
        private readonly ActionTokenService $tokens,
        private readonly ConfirmationRenderer $renderer,
        ?Closure $linkFor = null,
        private readonly EmailAddressSafety $addressSafety = new EmailAddressSafety()
    ) {
        $this->linkFor = $linkFor ?? ActionTokenEndpoint::urlForToken(...);
    }

    /** Who a new email may go to: never an automated or list message, otherwise {@see potentialRecipient()}. */
    public function recipient(ConfirmationBatch $batch): ?string
    {
        return $batch->automatedOrList ? null : $this->potentialRecipient($batch);
    }

    /**
     * The normalised address this batch belongs to: a verified, safe Reply-To, else the sender if safe.
     * Used without the automated-mail rule to reconcile an email that was already queued.
     */
    public function potentialRecipient(ConfirmationBatch $batch): ?string
    {
        if (! $this->addressSafety->isSafeConfirmationAddress($batch->senderEmail)) {
            return null;
        }
        $sender = ActionTokenBinding::normalizeEmailAddress((string) $batch->senderEmail);
        $replyTo = $batch->replyToEmail;

        return $replyTo !== null
            && strcasecmp(trim($replyTo), $sender) !== 0
            && $batch->replyToTrust === SenderTrust::VERIFIED
            && $this->addressSafety->isSafeConfirmationAddress($replyTo)
            ? ActionTokenBinding::normalizeEmailAddress($replyTo)
            : $sender;
    }

    /** A hash of everything that decides what the email says and who gets it, recipient and threading included. */
    public function fingerprint(ConfirmationBatch $batch, string $recipient): string
    {
        $candidates = array_map(fn (ConfirmationCandidate $candidate): array => [
            'id' => $candidate->id,
            'fields' => $this->canonicalize($candidate->fields),
            'recurrence' => $this->canonicalize($candidate->recurrence),
            'confidence' => number_format($candidate->confidence, 3, '.', ''),
            'notes' => $candidate->notes,
            'match_kind' => $candidate->matchKind,
            'match_title' => $candidate->matchTitle,
        ], $batch->candidates);
        try {
            $payload = json_encode([
                'version' => self::TEMPLATE_FINGERPRINT_VERSION,
                'message_id' => $batch->messageId,
                'source_id' => $batch->sourceId,
                'recipient' => $recipient,
                'thread_headers' => EmailThreadHeaders::fromOriginalMessageId($batch->originalMessageId)?->toJson(),
                'candidates' => $candidates,
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (JsonException $failure) {
            throw new RuntimeException('The confirmation preview payload could not be fingerprinted.', 0, $failure);
        }

        return hash('sha256', $payload);
    }

    /**
     * The queued email for this batch, threaded to the original when it had a usable Message-ID. A reminder
     * or a reply's fresh preview passes a plain-text $notice and its own $subject.
     */
    public function compose(
        ConfirmationBatch $batch,
        string $recipient,
        string $groupKey,
        string $notice = '',
        string $subject = ConfirmationRenderer::SUBJECT
    ): OutboundEmail {
        $fingerprint = $this->fingerprint($batch, $recipient);
        $links = [];
        foreach ($batch->candidates as $candidate) {
            $links[$candidate->id] = [
                'approve' => $this->link(ActionTokenPurpose::CONFIRM, 'event_candidate', $candidate->id, $recipient),
                'deny' => $this->link(ActionTokenPurpose::DENY, 'event_candidate', $candidate->id, $recipient),
                'edit' => $this->link(ActionTokenPurpose::EDIT, 'event_candidate', $candidate->id, $recipient),
            ];
        }
        // Confirm all confirms every draft of the message, so only an email showing all of them offers it.
        $all = $batch->partial ? null : $this->link(ActionTokenPurpose::CONFIRM, 'inbound_message', $batch->messageId, $recipient);
        $content = $this->renderer->render($batch, $links, $all, $notice, $subject);

        return new OutboundEmail(
            $recipient,
            $content['subject'],
            $content['html'],
            $content['text'],
            MailPriority::LOGIN_OR_CONFIRMATION,
            $groupKey,
            EmailThreadHeaders::fromOriginalMessageId($batch->originalMessageId),
            $fingerprint
        );
    }

    private function link(ActionTokenPurpose $purpose, string $subjectType, int $subjectId, string $recipient): string
    {
        $issued = $this->tokens->issue(new ActionTokenBinding($purpose, $subjectType, $subjectId, $recipient));

        return ($this->linkFor)($issued->token());
    }

    private function canonicalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            if ($value === null || is_scalar($value)) {
                return $value;
            }
            throw new RuntimeException('A confirmation preview field contains an unsupported value.');
        }
        if (array_is_list($value)) {
            return array_map(fn (mixed $item): mixed => $this->canonicalize($item), $value);
        }
        $keys = array_keys($value);
        usort($keys, static fn (int|string $a, int|string $b): int => strcmp((string) $a, (string) $b));
        $canonical = [];
        foreach ($keys as $key) {
            $canonical[$key] = $this->canonicalize($value[$key]);
        }

        return $canonical;
    }
}
