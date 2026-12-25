<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Tokens;

use ADCT\ParishIntake\Review\Approval\ApprovalEditHandler;
use ADCT\ParishIntake\Review\Approval\NotifyModeChangeHandler;
use ADCT\ParishIntake\Review\Attachments\ActionTokenImageEndpoint;
use ADCT\ParishIntake\Review\Attachments\OcrControl;
use DomainException;
use RuntimeException;

/** The emailed-link page: GET only shows a preview, a nonce-checked POST acts or asks for a new link. */
final class ActionTokenEndpoint
{
    public const QUERY_VAR = 'adct_action_token';
    public const TOKEN_PARAM = 'adct_token';
    public const ACTION_FIELD = 'adct_token_action';
    public const NONCE_FIELD = 'adct_token_nonce';
    public const REASON_FIELD = 'adct_denial_reason';
    /** Read by NotifyModeChangeHandler; kept out of the whitelisted edit fields. */
    public const NOTIFY_MODE_FIELD = NotifyModeChangeHandler::POST_FIELD;

    private const ROUTE_VALUE = '1';
    private const EDIT_FIELDS = ['title', 'event_date', 'event_time', 'description'];
    private const DECISION_PURPOSES = [ActionTokenPurpose::APPROVE_EVENT, ActionTokenPurpose::REJECT_EVENT];

    public function __construct(
        private ActionTokenService $tokens,
        private ActionTokenHandlerRegistry $handlers,
        private ActionTokenRenewalService $renewals,
        private ?ActionTokenImageEndpoint $images = null,
        private ?OcrControl $ocr = null
    ) {
    }

    /**
     * @param string[] $queryVars
     * @return string[]
     */
    public function registerQueryVars(array $queryVars): array
    {
        $queryVars[] = self::QUERY_VAR;
        $queryVars[] = self::TOKEN_PARAM;

        return array_values(array_unique($queryVars));
    }

    public function handleRequest(): void
    {
        if (get_query_var(self::QUERY_VAR) !== self::ROUTE_VALUE) {
            return;
        }

        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $queryToken = $this->stringInput(get_query_var(self::TOKEN_PARAM));

        // The poster image is a GET sub-route; it never consumes the token.
        if ($method === 'GET' && $this->serveImageIfRequested($queryToken)) {
            return;
        }

        $postToken = $this->stringInput($_POST[self::TOKEN_PARAM] ?? null);
        $postAction = $this->stringInput($_POST[self::ACTION_FIELD] ?? null);
        $nonce = $this->stringInput($_POST[self::NONCE_FIELD] ?? null);
        $reason = $this->stringInput($_POST[self::REASON_FIELD] ?? null);
        $edits = [];
        foreach (self::EDIT_FIELDS as $field) {
            $edits[$field] = $this->stringInput($_POST['adct_edit_' . $field] ?? null);
        }
        $notifyMode = $this->stringInput($_POST[self::NOTIFY_MODE_FIELD] ?? null);
        $remoteAddress = ActionTokenRateLimiter::clientAddress($_SERVER);

        $this->send($this->respond(
            $method,
            $queryToken,
            $postToken,
            $postAction,
            $nonce,
            $remoteAddress,
            $reason,
            $edits,
            $notifyMode
        ));
    }

    /**
     * @param array<string, mixed> $edits
     */
    public function respond(
        string $method,
        string $queryToken,
        string $postToken,
        string $postAction,
        string $nonce,
        string $remoteAddress,
        string $reason = '',
        array $edits = [],
        string $notifyMode = ''
    ): ActionTokenHttpResponse {
        $method = strtoupper($method);

        if ($method === 'GET') {
            return $this->respondToGet($queryToken);
        }

        if ($method !== 'POST') {
            return $this->page(405, __('Request not allowed', 'adct-parish-intake'),
                __('This link can only be opened or submitted from its confirmation page.', 'adct-parish-intake'), '', ['Allow' => 'GET, POST']);
        }

        if (! in_array($postAction, ['perform', 'renew'], true)) {
            return $this->page(400, __('Request not recognised', 'adct-parish-intake'),
                __('Please reopen the link from the original email.', 'adct-parish-intake'));
        }

        if (! $this->verifyNonce($postAction, $postToken, $nonce)) {
            return $this->page(403, __('Request could not be verified', 'adct-parish-intake'),
                __('Please reopen the link from the original email and try again.', 'adct-parish-intake'));
        }

        if ($postAction === 'renew') {
            return $this->respondToRenewal($postToken, $remoteAddress);
        }

        return $this->respondToAction($postToken, $reason, $edits, $notifyMode);
    }

    public static function urlForToken(string $token): string
    {
        return add_query_arg(self::TOKEN_PARAM, $token, add_query_arg(self::QUERY_VAR, self::ROUTE_VALUE, home_url('/')));
    }

    /** The id is only a hint: the server re-resolves the image from the token's own candidate. */
    public function imageUrlForToken(string $token, int $attachmentId): string
    {
        return add_query_arg(
            ActionTokenImageEndpoint::IMAGE_PARAM,
            (string) $attachmentId,
            add_query_arg(self::TOKEN_PARAM, $token, $this->endpointUrl())
        );
    }

    /** Returns false when no image was asked for; an image this token may not see is a 404. */
    private function serveImageIfRequested(string $token): bool
    {
        $attachmentId = ActionTokenImageEndpoint::requestedAttachmentId();

        if ($attachmentId < 1) {
            return false;
        }

        $image = $this->images?->allowedImage($token, $attachmentId);
        $path = $image === null ? null : $this->images->resolvePath($image);

        if ($image === null || $path === null) {
            $this->notFoundResponse();
        }

        $this->images->send($image, $path);
    }

    private function respondToGet(string $token): ActionTokenHttpResponse
    {
        $inspection = $this->tokens->inspect($token);
        $binding = $inspection->binding;

        if ($binding === null || ! in_array($inspection->status, [ActionTokenStatus::VALID, ActionTokenStatus::USED], true)) {
            return $this->statusResponse($inspection, $token);
        }

        // An approver may revisit the decision page they have just used.
        if ($inspection->status === ActionTokenStatus::USED) {
            $preview = in_array($binding->purpose, self::DECISION_PURPOSES, true)
                ? $this->handlers->forPurpose($binding->purpose)?->preview($binding)
                : null;

            return $preview === null
                ? $this->statusResponse($inspection, $token)
                : $this->previewResponse($preview, $token, $binding->purpose);
        }

        $handler = $this->handlers->forPurpose($binding->purpose);

        if ($handler === null) {
            return $this->unavailableResponse($binding->purpose);
        }

        $preview = $handler->preview($binding);

        return $preview === null
            ? $this->invalidResponse()
            : $this->previewResponse($preview, $token, $binding->purpose);
    }

    /**
     * @param array<string, mixed> $edits
     */
    private function respondToAction(
        string $token,
        string $reason,
        array $edits,
        string $notifyMode = ''
    ): ActionTokenHttpResponse {
        $inspection = $this->tokens->inspect($token);
        $binding = $inspection->binding;

        if ($binding === null || ! in_array($inspection->status, [ActionTokenStatus::VALID, ActionTokenStatus::USED], true)) {
            return $this->statusResponse($inspection, $token);
        }

        $handler = $this->handlers->forPurpose($binding->purpose);

        if ($handler === null) {
            return $this->unavailableResponse($binding->purpose);
        }

        $valid = $inspection->status === ActionTokenStatus::VALID;

        if ($valid && $handler->preview($binding) === null) {
            return $this->invalidResponse();
        }

        if ($handler instanceof ApprovalEditHandler || $handler instanceof NotifyModeChangeHandler) {
            return $valid
                ? $this->respondToSave($handler, $binding, $token, $edits, $notifyMode)
                : $this->statusResponse($inspection, $token);
        }

        $atomic = $handler instanceof AtomicActionTokenHandlerInterface;

        if ($atomic && (strlen($reason) > 1000 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $reason))) {
            return $this->page(400, __('Reason is too long or invalid', 'adct-parish-intake'),
                __('Please shorten your reason and try again.', 'adct-parish-intake'));
        }

        if (! $atomic) {
            if (! $valid) {
                return $this->statusResponse($inspection, $token);
            }

            $consumption = $this->tokens->consume($token, $binding);

            if ($consumption->status !== ActionTokenStatus::CONSUMED) {
                return $this->statusResponse($consumption, $token);
            }

            // The token is already spent here, so a failure must not promise that a retry is safe.
            try {
                $outcome = $handler->perform($binding);
            } catch (DomainException $failure) {
                return $this->page(409, __('This link can no longer be used', 'adct-parish-intake'), $failure->getMessage());
            } catch (RuntimeException $failure) {
                error_log('[ADCT Parish Intake] Action token action failed (' . get_class($failure) . ').');
                return $this->page(503, __('The action could not be completed', 'adct-parish-intake'),
                    __('This link has now been used. You can ask for a new link below.', 'adct-parish-intake'),
                    $this->renderRenewalForm($token, $binding));
            }

            return $this->outcomePage($outcome);
        }

        try {
            $outcome = $valid
                ? $handler->performAtomic($binding, $token, $this->tokens, trim($reason))
                : $handler->recover($binding);
        } catch (DomainException $failure) {
            return $this->page(409, __('Already decided or unavailable', 'adct-parish-intake'),
                in_array($binding->purpose, self::DECISION_PURPOSES, true) && str_starts_with($failure->getMessage(), 'Already ')
                    ? $failure->getMessage()
                    : __('This event cannot be changed using this link.', 'adct-parish-intake'));
        } catch (RuntimeException $failure) {
            error_log('[ADCT Parish Intake] Action token decision failed (' . get_class($failure) . ').');
            return $this->page(503, __('The event could not be completed', 'adct-parish-intake'),
                __('This decision may already be recorded. Please try this button again later; retrying is safe.', 'adct-parish-intake'));
        }

        return $this->outcomePage($outcome);
    }

    private function outcomePage(ActionTokenOutcome $outcome): ActionTokenHttpResponse
    {
        return $this->page(200, __('Response recorded', 'adct-parish-intake'),
            $outcome->message,
            implode('', array_map(
                static fn (string $url): string => '<p><a href="' . esc_url($url) . '">'
                    . esc_html__('View published event', 'adct-parish-intake') . '</a></p>',
                $outcome->eventUrls
            )));
    }

    /**
     * @param array<string, mixed> $edits
     */
    private function respondToSave(
        ApprovalEditHandler|NotifyModeChangeHandler $handler,
        ActionTokenBinding $binding,
        string $token,
        array $edits,
        string $notifyMode
    ): ActionTokenHttpResponse {
        $edit = $handler instanceof ApprovalEditHandler;

        try {
            $outcome = $handler instanceof ApprovalEditHandler
                ? $handler->save($binding, $token, $this->tokens, $edits)
                : $handler->save($binding, $token, $this->tokens, $notifyMode);
        } catch (DomainException $failure) {
            return $this->page(409, $edit ? __('Edit unavailable', 'adct-parish-intake') : __('Preference not changed', 'adct-parish-intake'),
                $failure->getMessage());
        } catch (RuntimeException $failure) {
            error_log('[ADCT Parish Intake] ' . ($edit ? 'Approval edit failed' : 'Notification mode change failed')
                . ' (' . get_class($failure) . ').');
            return $this->page(503, $edit ? __('Edit could not be saved', 'adct-parish-intake') : __('Preference could not be saved', 'adct-parish-intake'),
                __('Please try again later.', 'adct-parish-intake'));
        }

        return $this->page(200, $edit ? __('Correction saved', 'adct-parish-intake') : __('Preference saved', 'adct-parish-intake'),
            $outcome->message);
    }

    private function respondToRenewal(string $token, string $remoteAddress): ActionTokenHttpResponse
    {
        $inspection = $this->tokens->inspect($token);

        if (
            ! in_array($inspection->status, [ActionTokenStatus::EXPIRED, ActionTokenStatus::USED], true)
            || ! $this->renewable($inspection->binding)
        ) {
            return $this->statusResponse($inspection, $token);
        }

        try {
            $this->renewals->request($token, $remoteAddress);
        } catch (ActionTokenDeliveryException) {
            return $this->page(503, __('A new link could not be sent', 'adct-parish-intake'),
                __('Please wait a little and try again, or contact the person who sent the email.', 'adct-parish-intake'));
        }

        return $this->page(200, __('Link request received', 'adct-parish-intake'),
            __('If another link can be sent, it will be delivered to the original address.', 'adct-parish-intake'));
    }

    private function statusResponse(ActionTokenInspection $inspection, string $token): ActionTokenHttpResponse
    {
        if ($inspection->status === ActionTokenStatus::EXPIRED) {
            return $this->page(200, __('This link has expired', 'adct-parish-intake'),
                __('You can ask for a new link below. The expired link has not changed anything.', 'adct-parish-intake'),
                $this->renderRenewalForm($token, $inspection->binding));
        }

        if ($inspection->status === ActionTokenStatus::USED) {
            return $this->page(200, __('This link has already been used', 'adct-parish-intake'),
                __('If you need to take this action again, you can ask for a new link below.', 'adct-parish-intake'),
                $this->renderRenewalForm($token, $inspection->binding));
        }

        return $this->invalidResponse();
    }

    private function previewResponse(ActionTokenPreview $preview, string $token, ActionTokenPurpose $purpose): ActionTokenHttpResponse
    {
        $details = $preview->details === [] ? '' : '<ul>' . implode('', array_map(
            static fn (string $detail): string => '<li>' . esc_html($detail) . '</li>',
            $preview->details
        )) . '</ul>';

        $form = ! $preview->actionable ? '' : '<form method="post" action="' . esc_url($this->endpointUrl()) . '">'
            . $this->hiddenField(self::TOKEN_PARAM, $token)
            . $this->hiddenField(self::ACTION_FIELD, 'perform')
            . $this->nonceField('perform', $token)
            . ($purpose === ActionTokenPurpose::CHANGE_NOTIFY_MODE
                ? $this->notifyModeField($preview)
                : $this->editFields($preview))
            . (in_array($purpose, [ActionTokenPurpose::DENY, ActionTokenPurpose::REJECT_EVENT], true)
                ? '<label>' . esc_html__('Reason (optional)', 'adct-parish-intake')
                    . ' <textarea name="' . esc_attr(self::REASON_FIELD) . '" maxlength="1000"></textarea></label>'
                : '')
            . '<button type="submit">' . esc_html($preview->submitLabel) . '</button>'
            . '</form>';

        $ocr = $this->renderOcrControl($token, $purpose);
        $body = $this->renderPage($preview->title, $preview->summary, $details . $ocr . $form, $ocr !== '');

        // The OCR control's poster, assets and tesseract need sources the bare policy refuses.
        return new ActionTokenHttpResponse(200, $body, [], $ocr === '' ? [] : $this->ocr->contentSecurityPolicy($this->endpointUrl()));
    }

    /** OCR text only lands in the description box as a suggestion; nothing about the image is stored (ADR 0018). */
    private function renderOcrControl(string $token, ActionTokenPurpose $purpose): string
    {
        $image = $this->ocr === null ? null : $this->images?->imageForToken($token);

        if ($image === null) {
            return '';
        }
        $note = $purpose === ActionTokenPurpose::APPROVE_EVENT && $image->goesLiveWithItsEvent()
            ? '<p>' . esc_html__('Approving the event also puts this poster on its page.', 'adct-parish-intake') . '</p>' : '';

        return $note . $this->ocr->render(
            $this->imageUrlForToken($token, $image->attachmentId),
            'adct_edit_description',
            __('Read the text on the poster this event came from', 'adct-parish-intake')
        );
    }

    private function editFields(ActionTokenPreview $preview): string
    {
        $html = '';
        foreach ($preview->formFields as $field => $value) {
            if (! in_array($field, self::EDIT_FIELDS, true)) {
                continue;
            }
            $label = [
                'title' => 'Event title', 'event_date' => 'Date (DD/MM/YYYY)',
                'event_time' => 'Time (HH:MM)', 'description' => 'Description',
            ][$field];
            $html .= '<p><label>' . esc_html($label) . ' ';
            if ($field === 'description') {
                $html .= '<textarea name="adct_edit_description" maxlength="2000">'
                    . esc_textarea((string) $value) . '</textarea>';
            } else {
                $html .= '<input name="adct_edit_' . esc_attr($field) . '" value="'
                    . esc_attr((string) $value) . '" required>';
            }
            $html .= '</label></p>';
        }
        return $html;
    }

    /** Radio buttons for NotifyModeChangeHandler::MODES only, with the stored choice preselected. */
    private function notifyModeField(ActionTokenPreview $preview): string
    {
        $stored = $preview->formFields[NotifyModeChangeHandler::FORM_FIELD] ?? null;
        $html = '';

        foreach (NotifyModeChangeHandler::MODES as $value => $label) {
            $id = self::NOTIFY_MODE_FIELD . '_' . $value;
            $html .= '<label for="' . esc_attr($id) . '">'
                . '<input type="radio" name="' . esc_attr(self::NOTIFY_MODE_FIELD) . '"'
                . ' id="' . esc_attr($id) . '"'
                . ' value="' . esc_attr($value) . '"'
                . ($value === $stored ? ' checked' : '')
                . ' required>'
                . ' ' . esc_html($label)
                . '</label><br>';
        }

        return $html;
    }

    private function renderRenewalForm(string $token, ?ActionTokenBinding $binding): string
    {
        if ($binding?->purpose === ActionTokenPurpose::LOGIN) {
            return '<p>' . esc_html__('Please request a new sign-in link from the approval queue sign-in page.', 'adct-parish-intake') . '</p>';
        }
        if (! $this->renewable($binding)) {
            return '<p>' . esc_html__('Please contact the person who sent the email to request a new link.', 'adct-parish-intake') . '</p>';
        }

        return '<form method="post" action="' . esc_url($this->endpointUrl()) . '">'
            . $this->hiddenField(self::TOKEN_PARAM, $token)
            . $this->hiddenField(self::ACTION_FIELD, 'renew')
            . $this->nonceField('renew', $token)
            . '<button type="submit">' . esc_html__('Send me a new link', 'adct-parish-intake') . '</button>'
            . '</form>';
    }

    /** Sign-in links are only issued by the sign-in form, which applies the portal and login limits. */
    private function renewable(?ActionTokenBinding $binding): bool
    {
        return $binding !== null && $binding->purpose !== ActionTokenPurpose::LOGIN && $this->handlers->forPurpose($binding->purpose) !== null;
    }

    private function nonceField(string $action, string $token): string
    {
        return $this->hiddenField(self::NONCE_FIELD, wp_create_nonce($this->nonceAction($action, $token)));
    }

    private function verifyNonce(string $action, string $token, string $nonce): bool
    {
        return $token !== '' && $nonce !== '' && wp_verify_nonce($nonce, $this->nonceAction($action, $token)) !== false;
    }

    private function nonceAction(string $action, string $token): string
    {
        return 'adct_pi_action_token_' . $action . '_' . hash('sha256', $token);
    }

    private function hiddenField(string $name, string $value): string
    {
        return '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '">';
    }

    private function endpointUrl(): string
    {
        return add_query_arg(self::QUERY_VAR, self::ROUTE_VALUE, home_url('/'));
    }

    private function renderPage(string $title, string $message, string $content = '', bool $withOcr = false): string
    {
        return '<!doctype html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="referrer" content="no-referrer"><title>' . esc_html($title)
            . '</title>'
            // Rendered outside the theme, so no wp_head().
            . ($withOcr && $this->ocr !== null ? $this->ocr->headTags() : '')
            . '</head><body><main><h1>' . esc_html($title) . '</h1><p>'
            . esc_html($message) . '</p>' . $content . '</main></body></html>';
    }

    /** @param array<string, string> $headers */
    private function page(int $status, string $title, string $message, string $content = '', array $headers = []): ActionTokenHttpResponse
    {
        return new ActionTokenHttpResponse($status, $this->renderPage($title, $message, $content), $headers);
    }

    private function notFoundResponse(): never
    {
        $this->send($this->page(404, __('This image is not available', 'adct-parish-intake'),
            __('The image for this link could not be found.', 'adct-parish-intake')));
    }

    private function invalidResponse(): ActionTokenHttpResponse
    {
        return $this->page(200, __('This link is not valid', 'adct-parish-intake'),
            __('The link is invalid or unavailable. No action has been taken.', 'adct-parish-intake'));
    }

    /** Every purpose has a handler, so reaching this means a registration was dropped; log it. */
    private function unavailableResponse(ActionTokenPurpose $purpose): ActionTokenHttpResponse
    {
        error_log('[ADCT Parish Intake] Action token purpose "' . $purpose->value
            . '" has no registered handler, so the link was not actioned.'
            . ' Register a handler for it in Context::actionTokenHandlers().');

        return $this->page(200, __('This link is not available', 'adct-parish-intake'),
            __('This action is not available yet. The link has not been used.', 'adct-parish-intake'));
    }

    private function send(ActionTokenHttpResponse $response): void
    {
        if (! headers_sent()) {
            status_header($response->statusCode);

            foreach ($response->headers() as $name => $value) {
                header($name . ': ' . $value, true);
            }
        }

        echo $response->body;
        exit;
    }

    private function stringInput(mixed $value): string
    {
        return is_string($value) ? wp_unslash($value) : '';
    }
}
