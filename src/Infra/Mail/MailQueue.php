<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Mail;

use ADCT\ParishIntake\Core\Ports\ClockInterface;
use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * The capped outbound mail queue: every plugin email is enqueued here and sent one at a time by the send_mail job.
 */
final class MailQueue implements MailerInterface
{
    public const DEFAULT_HOURLY_CAP = 100;
    public const MAX_HOURLY_CAP = 500;
    public const HOURLY_WINDOW_SECONDS = 3600;
    public const MAX_ATTEMPTS = 5;
    public const RETRY_BASE_SECONDS = 60;
    public const RETRY_MAX_SECONDS = 21600;
    public const SENT_RETENTION_DAYS = 30;
    public const PRUNE_BATCH_SIZE = 100;

    /**
     * @param TestModeSettings|null $testMode Fixed settings; null reads the stored test-mode options on every check.
     * @param (Closure(): void)|null $dispatchNow Runs a short send pass after a priority-one email is queued.
     */
    public function __construct(
        private readonly MailQueueRepository $repository,
        private readonly ClockInterface $clock,
        public readonly int $hourlyCap = self::DEFAULT_HOURLY_CAP,
        private readonly ?TestModeSettings $testMode = null,
        private readonly ?Closure $dispatchNow = null
    ) {
        if ($hourlyCap < 1 || $hourlyCap > self::MAX_HOURLY_CAP) {
            throw new InvalidArgumentException(sprintf(
                'The mail queue hourly cap must be between 1 and %d.',
                self::MAX_HOURLY_CAP
            ));
        }
    }

    public function enqueue(OutboundEmail $email): MailQueueEnqueueResult
    {
        $suppressed = ! $this->allows($email->recipient);
        $result = $this->repository->enqueue(
            $email,
            $suppressed ? MailQueueStatus::SUPPRESSED : MailQueueStatus::QUEUED,
            $this->clock->now()
        );

        if (
            ! $suppressed
            && $email->priority === MailPriority::LOGIN_OR_CONFIRMATION
            && $result->status->isPending()
            && $this->dispatchNow !== null
        ) {
            ($this->dispatchNow)();
        }

        return $result;
    }

    public function stats(): MailQueueStats
    {
        return $this->repository->stats($this->clock->now(), self::HOURLY_WINDOW_SECONDS);
    }

    public function dispatchOne(): MailQueueDispatchStatus
    {
        $now = $this->clock->now();
        $expiredClaim = $this->repository->findExpiredClaim(
            $now->modify('-' . self::HOURLY_WINDOW_SECONDS . ' seconds')
        );

        if ($expiredClaim !== null) {
            $retryAt = $this->nextAttemptAt($expiredClaim->attempts, $now);

            if (! $this->repository->markInterrupted($expiredClaim, $now, $retryAt)) {
                return MailQueueDispatchStatus::CLAIM_LOST;
            }

            return $retryAt === null ? MailQueueDispatchStatus::FAILED : MailQueueDispatchStatus::INTERRUPTED_REQUEUED;
        }

        $queued = $this->repository->findNextDue($now);

        if ($queued === null) {
            return MailQueueDispatchStatus::EMPTY;
        }

        // Test mode may have been switched on after this row was queued.
        if (! $this->allows($queued->email->recipient)) {
            return $this->repository->markSuppressed($queued, $now)
                ? MailQueueDispatchStatus::SUPPRESSED
                : MailQueueDispatchStatus::CLAIM_LOST;
        }

        $claimed = $this->repository->claim($queued->id, $now, $this->hourlyCap, self::HOURLY_WINDOW_SECONDS);

        if (! $claimed instanceof MailQueueRecord) {
            return $claimed;
        }

        $sent = $this->deliver($claimed->email, $claimed->messageId);

        if ($sent === null) {
            // The transport may have accepted it: keep the SENDING row (and its cap slot) until the claim expires.
            return MailQueueDispatchStatus::OUTCOME_UNKNOWN;
        }

        if ($sent) {
            return $this->repository->markSent($claimed, $this->clock->now())
                ? MailQueueDispatchStatus::SENT
                : MailQueueDispatchStatus::CLAIM_LOST;
        }

        $retryAt = $this->nextAttemptAt($claimed->attempts, $this->clock->now());

        if (! $this->repository->markDeliveryFailure($claimed, $this->clock->now(), $retryAt, 'wp_mail_returned_false')) {
            return MailQueueDispatchStatus::CLAIM_LOST;
        }

        return $retryAt === null ? MailQueueDispatchStatus::FAILED : MailQueueDispatchStatus::RETRY_SCHEDULED;
    }

    public function pruneSent(): int
    {
        return $this->repository->pruneSentBefore(
            $this->clock->now()->modify('-' . self::SENT_RETENTION_DAYS . ' days'),
            self::PRUNE_BATCH_SIZE
        );
    }

    public static function retryDelaySeconds(int $attempt): int
    {
        if ($attempt < 1) {
            throw new InvalidArgumentException('A mail attempt number must be positive.');
        }

        return min(self::RETRY_MAX_SECONDS, self::RETRY_BASE_SECONDS * (2 ** min($attempt - 1, 16)));
    }

    private function allows(string $recipient): bool
    {
        return ($this->testMode ?? TestModeSettings::current())->allowsRecipient($recipient);
    }

    private function nextAttemptAt(int $attempts, DateTimeImmutable $now): ?DateTimeImmutable
    {
        if ($attempts >= self::MAX_ATTEMPTS) {
            return null;
        }

        return $now->modify('+' . self::retryDelaySeconds($attempts) . ' seconds');
    }

    /**
     * Hands one email to wp_mail(): true when sent, false when wp_mail() refused it, null when the outcome is unknown.
     */
    private function deliver(OutboundEmail $email, ?string $messageId = null): ?bool
    {
        $hasHtml = $email->htmlBody !== '';
        $headers = ['Content-Type: ' . ($hasHtml ? 'text/html' : 'text/plain') . '; charset=UTF-8'];

        if ($email->threadHeaders !== null) {
            array_push($headers, ...$email->threadHeaders->toHeaderLines());
        }

        $stamped = null;
        $setAlternativeBody = static function ($mailer) use ($email, $hasHtml, $messageId, &$stamped): void {
            // Our own stored Message-ID, so a reply's In-Reply-To finds this row (ADR 0029).
            if ($messageId !== null && is_object($mailer) && property_exists($mailer, 'MessageID')) {
                $mailer->MessageID = $messageId;
                $stamped = $mailer;
            }

            if (! $hasHtml) {
                return;
            }

            if (! is_object($mailer) || ! property_exists($mailer, 'AltBody')) {
                throw new RuntimeException('The WordPress mailer does not support a text alternative.');
            }

            $mailer->AltBody = $email->textBody;
        };

        try {
            add_action('phpmailer_init', $setAlternativeBody, 10, 1);

            return (bool) wp_mail(
                $email->recipient,
                $email->subject,
                $hasHtml ? $email->htmlBody : $email->textBody,
                $headers,
                []
            );
        } catch (Throwable) {
            return null;
        } finally {
            remove_action('phpmailer_init', $setAlternativeBody, 10);
            // wp_mail() reuses one mailer and does not clear MessageID, so a later email must not inherit ours.
            if ($stamped !== null) {
                $stamped->MessageID = '';
            }
        }
    }
}
