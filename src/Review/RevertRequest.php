<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Review;

use ADCT\ParishIntake\Core\Ports\ClockInterface;
use ADCT\ParishIntake\Infra\Mail\MailerInterface;
use ADCT\ParishIntake\Infra\Mail\MailPriority;
use ADCT\ParishIntake\Infra\Mail\MailQueueRepository;
use ADCT\ParishIntake\Infra\Mail\MailQueueStatus;
use ADCT\ParishIntake\Infra\Mail\OutboundEmail;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenBinding;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenEndpoint;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenPurpose;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenService;
use ADCT\ParishIntake\Publish\ChangeRemedyHandler;
use ADCT\ParishIntake\Review\Approval\ApprovalRecipients;
use Throwable;

/**
 * "Ask to revert" on the front-end queue (ADR 0008 point 4): mails the dean the same single-use Revert link a
 * change notice carries (ChangeNoticeJob), bound to the change and to the address they are an approver at.
 * The link grants nothing by itself: RevertChangeHandler re-checks the presser's live role when it is opened.
 */
final class RevertRequest
{
    public function __construct(
        private readonly ApprovalRecipients $recipients,
        private readonly ActionTokenService $tokens,
        private readonly MailerInterface $mailer,
        private readonly MailQueueRepository $queue,
        private readonly ClockInterface $clock
    ) {
    }

    /**
     * Queues the confirmation email. True only when one is queued or already went out today for this change and
     * address; false (logged) when the person is no longer an approver of the parish or the mail was not queued.
     */
    public function send(int $changeId, ?int $parishId, int $userId, string $accountEmail): bool
    {
        try {
            $address = $this->recipients->addressFor($parishId, $userId, $accountEmail);
            if ($address === null || $changeId < 1) {
                return false;
            }
            // One request a day per change and address: a repeated press finds the mail instead of sending another.
            $key = 'revert-request:' . $changeId . ':' . substr(hash('sha256', $address), 0, 24) . ':' . $this->clock->now()->format('Ymd');
            $existing = $this->queue->findByRecipientAndGroupKey($address, $key);
            if ($existing !== null) {
                return in_array($existing->status, [MailQueueStatus::QUEUED, MailQueueStatus::SENDING, MailQueueStatus::SENT], true);
            }
            $url = ActionTokenEndpoint::urlForToken($this->tokens->issue(new ActionTokenBinding(
                ActionTokenPurpose::REVERT_CHANGE,
                ChangeRemedyHandler::SUBJECT_TYPE,
                $changeId,
                $address
            ))->token());
            $text = sprintf(
                /* translators: %d: the change number. */
                __('You asked to revert change %d to an event you look after. Use the link below to review it and confirm. The link works once and expires in 14 days; the parish contact is told when it is used.', 'adct-parish-intake'),
                $changeId
            ) . "\n\n" . __('Revert this change', 'adct-parish-intake') . ': ' . $url;
            $html = '<p>' . esc_html(strtok($text, "\n")) . '</p><p><a href="' . esc_url($url) . '">'
                . esc_html__('Revert this change', 'adct-parish-intake') . '</a></p>';
            $result = $this->mailer->enqueue(new OutboundEmail(
                $address,
                __('Confirm reverting an event change', 'adct-parish-intake'),
                $html,
                $text,
                MailPriority::APPROVER_OR_CHANGE,
                $key
            ));
            if (in_array($result->status, [MailQueueStatus::QUEUED, MailQueueStatus::SENDING, MailQueueStatus::SENT], true)) {
                return true;
            }
            error_log('[ADCT Parish Intake] A revert confirmation could not be queued (' . $result->status->value . ').');
        } catch (Throwable $failure) {
            error_log('[ADCT Parish Intake] A revert confirmation could not be sent: ' . $failure->getMessage());
        }

        return false;
    }
}
