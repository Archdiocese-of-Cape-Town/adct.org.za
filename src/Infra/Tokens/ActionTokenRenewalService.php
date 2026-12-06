<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Tokens;

use ADCT\ParishIntake\Infra\Mail\MailerInterface;
use ADCT\ParishIntake\Infra\Mail\MailPriority;
use ADCT\ParishIntake\Infra\Mail\MailQueueStatus;
use ADCT\ParishIntake\Infra\Mail\OutboundEmail;

/** Mails a fresh link to the original address for an expired or used token, within the rate limits. */
final class ActionTokenRenewalService
{
    public function __construct(
        private ActionTokenService $tokens,
        private ActionTokenRateLimiter $rateLimiter,
        private MailerInterface $mailer
    ) {
    }

    public function request(string $existingToken, string $remoteAddress): ActionTokenRenewalStatus
    {
        $inspection = $this->tokens->inspect($existingToken);

        if (
            ! in_array($inspection->status, [ActionTokenStatus::EXPIRED, ActionTokenStatus::USED], true)
            || $inspection->binding === null
            || $inspection->binding->purpose === ActionTokenPurpose::LOGIN
        ) {
            return ActionTokenRenewalStatus::NOT_ELIGIBLE;
        }

        if (! $this->rateLimiter->allowRequest($inspection->binding->email, $remoteAddress)) {
            return ActionTokenRenewalStatus::RATE_LIMITED;
        }

        $this->deliver($inspection->binding, $this->tokens->issue($inspection->binding));

        return ActionTokenRenewalStatus::REQUESTED;
    }

    private function deliver(ActionTokenBinding $binding, IssuedActionToken $issuedToken): void
    {
        $url = ActionTokenEndpoint::urlForToken($issuedToken->token());
        $intro = esc_html__(
            'You asked for a new secure link. It can be used once and expires automatically.',
            'adct-parish-intake'
        );
        $linkText = esc_html__('Open your secure link', 'adct-parish-intake');
        $html = '<p>' . $intro . '</p><p><a href="' . esc_url($url) . '">' . $linkText . '</a></p>';
        $text = __(
            'You asked for a new secure link. It can be used once and expires automatically.',
            'adct-parish-intake'
        ) . "\n\n" . $url;
        $result = $this->mailer->enqueue(new OutboundEmail(
            $binding->email,
            __('Your new secure action link', 'adct-parish-intake'),
            $html,
            $text,
            MailPriority::LOGIN_OR_CONFIRMATION,
            'action-token-renewal:' . hash('sha256', $issuedToken->token())
        ));

        if (! in_array($result->status, [MailQueueStatus::QUEUED, MailQueueStatus::SENDING, MailQueueStatus::SENT], true)) {
            throw new ActionTokenDeliveryException('The new action link could not be queued.');
        }
    }
}
