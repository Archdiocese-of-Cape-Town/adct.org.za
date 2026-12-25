<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Review;

use ADCT\ParishIntake\Publish\SourceAttachment;
use ADCT\ParishIntake\Core\Ingestion\AttachmentStoragePolicy;
use ADCT\ParishIntake\Core\Review\AiFilledFields;
use ADCT\ParishIntake\Core\Review\CandidateEditResult;
use ADCT\ParishIntake\Core\Review\CandidateFieldSet;
use DateTimeImmutable;
use DateTimeZone;

/**
 * The reviewer's single-candidate screen: the edit form, what the parser stored and how, the source email
 * and its files. A GET only renders; every button posts its own nonced form to admin-post.php.
 */
final class CandidateDetailView
{
    /** The hidden form a promote button submits through, rendered once so the nonce is printed once. */
    public const PROMOTE_FORM = 'adct-pi-promote-source-form';

    public function __construct(private readonly CandidateEditForm $form = new CandidateEditForm())
    {
    }

    /**
     * @param array<string, mixed> $row the scoped candidate row
     * @param array<string, mixed>|null $message
     * @param list<array<string, mixed>> $attachments
     * @param list<array<string, mixed>> $parishes
     * @param string $posterPanel already-escaped poster markup, or ''
     * @param array{available: bool, reason: string, lastResentAt: ?DateTimeImmutable, nextAllowedAt: ?DateTimeImmutable, now?: DateTimeImmutable}|array{} $resend
     *        the resend panel (#176); [] renders nothing
     */
    public function render(
        array $row,
        ?array $message,
        array $attachments,
        array $parishes,
        string $tab,
        string $search,
        bool $editable,
        bool $canApprove,
        ?CandidateEditResult $attempt = null,
        ?callable $isDownloadable = null,
        ?callable $renderFieldConfidence = null,
        string $posterPanel = '',
        bool $canStartManual = false,
        bool $needsMatchResolution = false,
        bool $detailsUnreadable = false,
        array $resend = [],
        bool $canPromote = false
    ): void {
        $id = (int) $row['id'];
        $fields = CandidateFieldSet::decodeFields($row['fields'] ?? null);
        $inputs = $attempt?->submittedInputs() ?? [];
        if ($inputs === []) {
            $inputs = CandidateFieldSet::fromFields($fields, CandidateFieldSet::decodeFields($row['recurrence'] ?? null))->toInputs();
        }
        ?>
        <div class="wrap adct-pi-candidate-detail">
            <h1>Candidate #<?php echo esc_html((string) $id); ?></h1>
            <p><a href="<?php echo esc_url(ReviewQueuePage::queueUrl($tab, $search)); ?>">Back to review queue</a></p>
            <?php
            if ($attempt !== null) {
                self::notice(
                    $attempt->hasErrors() ? 'error' : 'success',
                    'Candidate #' . $id . ($attempt->hasErrors()
                        ? ' was not saved. Fix the highlighted fields and try again.'
                        : ' was saved. Review the source email before approving.')
                );
            }
            if ($detailsUnreadable) {
                self::notice('error', sprintf(
                    'The stored event details for candidate #%d could not be read, so this notice cannot be matched,'
                    . ' edited or approved here. The source email below is intact — an archdiocese reviewer needs'
                    . ' to repair the stored details by hand.',
                    $id
                ));
            }
            if ($needsMatchResolution) {
                $this->renderMatchResolution($row, $fields, $parishes, $id, $tab, $search);
            }
            $this->renderResendConfirmation($id, $tab, $search, $resend);
            ?>
            <div class="adct-pi-detail-columns">
                <div class="adct-pi-detail-main">
                    <?php $this->form->render(
                        $inputs,
                        $attempt?->errors ?? [],
                        $parishes,
                        ['action' => ReviewQueuePage::SAVE_ACTION, 'candidate_id' => $id, 'tab' => $tab, 'search' => $search],
                        ReviewQueuePage::SAVE_ACTION,
                        ReviewQueuePage::SAVE_NONCE,
                        $editable,
                        $canApprove,
                        CandidateReview::unparsedDateSentence($row),
                        'Reject',
                        null,
                        AiFilledFields::of($fields)
                    ); ?>
                </div>
                <div class="adct-pi-detail-side">
                    <?php echo $posterPanel; // already-escaped markup built by the page ?>
                    <?php $this->renderSummary($fields, $renderFieldConfidence); ?>
                    <?php $this->renderProvenance($row); ?>
                </div>
            </div>
            <?php $this->renderSource($message, $attachments, $isDownloadable, $canStartManual, $canPromote); ?>
            <?php $this->renderActionForms($id, $canPromote); ?>
        </div>
        <?php
    }

    /**
     * The source email and its attachments; everything here is parish-supplied, so it is escaped on output.
     *
     * @param array<string, mixed>|null $message
     * @param list<array<string, mixed>> $attachments
     * @param callable(string): bool|null $isDownloadable whether a stored name still resolves to a file
     */
    public function renderSource(
        ?array $message,
        array $attachments,
        ?callable $isDownloadable = null,
        bool $canStartManual = false,
        bool $canPromote = false
    ): void {
        ?>
        <h2>Source email and attachments</h2>
        <p class="description">This is what the parish sent. Check the notice against the details before approving: the parser can only read what it was given.</p>
        <?php if ($message === null) : ?>
            <p>This candidate is not linked to a stored email. It was sent from the My events page or entered by hand.</p>
        <?php else : ?>
            <?php
            $name = trim((string) ($message['sender_name'] ?? ''));
            $from = $name !== '' ? $name . ' <' . (string) ($message['sender_email'] ?? '') . '>' : (string) (($message['sender_email'] ?? '') ?: 'No inbound sender');
            $body = (string) ($message['body_text'] ?? '');
            ?>
            <h3>Email</h3>
            <ul class="adct-pi-source-meta">
                <li><strong>From</strong>: <?php echo esc_html($from); ?></li>
                <li><strong>Received</strong>: <?php echo esc_html((string) ($message['received_at'] ?? 'unknown')); ?> UTC</li>
                <?php if (trim((string) ($message['subject'] ?? '')) !== '') : ?>
                    <li><strong>Subject</strong>: <?php echo esc_html((string) $message['subject']); ?></li>
                <?php endif; ?>
                <li><strong>Mailbox status</strong>: <?php echo esc_html((string) ($message['status'] ?? 'unknown')); ?></li>
            </ul>
            <p><button type="submit" class="button" form="adct-pi-raw-message-form" formnovalidate>Download the original message</button></p>
            <?php if (trim($body) === '') : ?>
                <p>No body text was extracted from this email.</p>
            <?php else : ?>
                <pre class="adct-pi-source-body"><?php echo esc_html($body); ?></pre>
            <?php endif; ?>
        <?php endif; ?>
        <h3>Attachments (<?php echo esc_html((string) count($attachments)); ?>)</h3>
        <?php if ($attachments === []) : ?>
            <p><?php echo esc_html($message === null ? 'No poster was uploaded with this event.' : 'This email had no attachments.'); ?></p>
        <?php else : ?>
            <table class="widefat striped">
                <thead><tr><th scope="col">File</th><th scope="col">Type</th><th scope="col">Size</th><th scope="col">Extracted by</th><th scope="col">Actions</th></tr></thead>
                <tbody>
                <?php foreach ($attachments as $attachment) : ?>
                    <?php $this->attachmentRow($attachment, $isDownloadable, $canStartManual, $canPromote); ?>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
        <?php
    }

    /**
     * The candidate's own history, for a page wired without the shared audit panel.
     *
     * @param list<array<string, string>> $history
     */
    public function renderAuditTrail(array $history): void
    {
        if ($history === []) {
            return;
        }
        echo '<h2>History</h2><table class="widefat striped"><thead><tr><th scope="col">When (UTC)</th>'
            . '<th scope="col">Who</th><th scope="col">What</th></tr></thead><tbody>';
        foreach ($history as $entry) {
            printf(
                '<tr><td>%s</td><td>%s</td><td>%s</td></tr>',
                esc_html((string) ($entry['created_at'] ?? '')),
                esc_html((string) ($entry['actor'] ?? '')),
                esc_html((string) ($entry['action'] ?? ''))
            );
        }
        echo '</tbody></table>';
    }

    /**
     * #177: its own form, action and nonce, so Enter in a text field cannot clear a block.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $fields
     * @param list<array<string, mixed>> $parishes
     */
    private function renderMatchResolution(array $row, array $fields, array $parishes, int $id, string $tab, string $search): void
    {
        $matched = (int) ($fields['matched_candidate_id'] ?? 0);
        ?>
        <div class="adct-pi-card adct-pi-match-resolution">
            <h2>Resolve this match</h2>
            <?php self::notice('warning', 'The parser could not tell what this event refers to, so it cannot be approved until somebody resolves it here.'); ?>
            <p class="description">
                <?php echo esc_html($matched > 0
                    ? 'It most closely resembles event #' . $matched . ' on the list above.'
                    : 'It resembles another event closely enough that it was not treated as new.'); ?>
                Choose the parish this event really belongs to, or leave it unassigned for an archdiocese
                reviewer. Either choice clears the block and is recorded in the history below.
            </p>
            <?php self::openForm(ReviewQueuePage::RESOLVE_MATCH_ACTION, ReviewQueuePage::RESOLVE_MATCH_NONCE, ['candidate_id' => $id, 'tab' => $tab, 'search' => $search]); ?>
                <p>
                    <label for="adct-pi-resolve-parish">Parish</label>
                    <select name="parish_id" id="adct-pi-resolve-parish">
                        <option value="">Leave unassigned</option>
                        <?php foreach ($parishes as $parish) : ?>
                            <option value="<?php echo esc_attr((string) $parish['id']); ?>" <?php selected((int) $parish['id'], (int) ($row['parish_id'] ?? 0)); ?>>
                                <?php echo esc_html((string) ($parish['name'] ?? '')); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </p>
                <p>
                    <label for="adct-pi-resolve-venue">Venue</label>
                    <input type="number" name="venue_id" id="adct-pi-resolve-venue" min="1" class="small-text"
                        value="<?php echo esc_attr((string) (int) ($fields['venue_id'] ?? 0)); ?>" />
                    <span class="description">A venue number belonging to the parish above, or blank for none.</span>
                </p>
                <p class="submit"><button type="submit" class="button button-primary">Resolve this match</button></p>
            </form>
        </div>
        <?php
    }

    /**
     * #176: its own form, since it emails someone outside the archdiocese. The disabled button inside the
     * cooldown is presentation only; the booking refuses a second resend whatever is posted.
     *
     * @param array<string, mixed> $resend
     */
    private function renderResendConfirmation(int $id, string $tab, string $search, array $resend): void
    {
        if ($resend === []) {
            return;
        }
        $timezone = new DateTimeZone('Africa/Johannesburg');
        $last = $resend['lastResentAt'] ?? null;
        $next = $resend['nextAllowedAt'] ?? null;
        $now = $resend['now'] ?? null;
        $waiting = $next !== null && ($now === null || $next->getTimestamp() > $now->getTimestamp());
        $format = static fn (?DateTimeImmutable $at): string => $at?->setTimezone($timezone)->format('d/m/Y H:i') ?? 'an earlier time';
        ?>
        <div class="adct-pi-card adct-pi-resend-confirmation">
            <h2>Confirmation preview</h2>
            <?php if (($resend['available'] ?? false) !== true) : ?>
                <p class="description"><?php echo esc_html((string) $resend['reason']); ?></p>
            <?php else : ?>
                <p class="description">
                    The parish received a preview of this event when it arrived. Resending re-sends the
                    preview as it stands <strong>now</strong>, using the details saved above, and any
                    links in the older email stop working.
                </p>
                <?php if ($last !== null) : ?>
                    <p class="description"><?php echo esc_html('Last resent ' . $format($last) . '.'); ?></p>
                <?php endif; ?>
                <?php self::openForm(ReviewQueuePage::RESEND_CONFIRMATION_ACTION, ReviewQueuePage::RESEND_CONFIRMATION_NONCE, ['candidate_id' => $id, 'tab' => $tab, 'search' => $search]); ?>
                    <p class="submit">
                        <button type="submit" class="button" <?php echo $waiting ? 'disabled="disabled" aria-disabled="true"' : ''; ?>>
                            <?php echo esc_html($waiting ? 'Resend unavailable right now' : 'Resend confirmation'); ?>
                        </button>
                    </p>
                </form>
                <?php if ($waiting) : ?>
                    <p class="description"><?php echo esc_html(sprintf(
                        'A confirmation can only be resent once an hour, to keep within the email limits. '
                        . 'The last one was sent at %s; you may resend again after %s.',
                        $format($last),
                        $format($next)
                    )); ?></p>
                <?php endif; ?>
            <?php endif; ?>
        </div>
        <?php
    }

    /** @param array<string, mixed> $fields every stored key, editable ones first */
    private function renderSummary(array $fields, ?callable $renderFieldConfidence): void
    {
        $keys = array_values(array_intersect(CandidateFieldSet::EDITABLE_KEYS, array_keys($fields)));
        $extra = array_diff(array_keys($fields), $keys);
        $ai = AiFilledFields::of($fields);
        sort($extra);
        ?>
        <div class="adct-pi-card">
            <h2>Every extracted field</h2>
            <p class="description">What the parser stored, including the keys this form does not edit.</p>
            <table class="widefat striped"><tbody>
                <?php foreach ([...$keys, ...$extra] as $key) : ?>
                    <?php $value = self::display($fields[$key]); ?>
                    <tr<?php echo in_array($key, $ai, true) ? ' class="adct-pi-row-ai"' : ''; ?>><th scope="row"><code><?php echo esc_html((string) $key); ?></code></th><td><?php echo esc_html($value === '' ? '—' : $value); ?><?php echo in_array($key, $ai, true) ? ' <span class="adct-pi-ai-badge">(filled in by AI)</span>' : ''; ?></td></tr>
                <?php endforeach; ?>
                <?php if ($fields === []) : ?>
                    <tr><td>No fields were stored on this candidate.</td></tr>
                <?php endif; ?>
                <?php if ($renderFieldConfidence !== null) {
                    $renderFieldConfidence($fields);
                } ?>
            </tbody></table>
        </div>
        <?php
    }

    /** @param array<string, mixed> $row */
    private function renderProvenance(array $row): void
    {
        $strategies = json_decode((string) ($row['strategies'] ?? ''), true);
        $strategies = is_array($strategies) ? $strategies : [];
        $rows = [
            'Parser' => (string) ($row['parser_version'] ?? 'unknown'),
            'Confidence' => number_format((float) ($row['confidence'] ?? 0) * 100, 0) . '%',
            'AI used' => ($row['ai_used'] ?? 0) ? trim((string) ($row['ai_model'] ?? 'yes') . ' via ' . (string) ($row['ai_provider'] ?? 'unknown provider')) : 'no',
            'Filled in by AI' => AiFilledFields::labels(AiFilledFields::of(CandidateFieldSet::decodeFields($row['fields'] ?? null))) ?: 'nothing',
            'Match' => (string) ($row['match_kind'] ?? 'new')
                . (($row['match_event_id'] ?? null) !== null ? ' (event #' . (string) $row['match_event_id'] . ')' : ''),
            'Sender' => (string) (($row['sender_email'] ?? '') ?: 'No inbound sender'),
            'Parish' => (string) (($row['parish_name'] ?? '') ?: 'Unassigned'),
            'Status' => (string) ($row['status'] ?? 'unknown'),
            'Updated' => (string) ($row['updated_at'] ?? 'unknown') . ' UTC',
            'Decision' => (string) (($row['decided_by'] ?? '') ?: 'Not decided') . ' / ' . (string) (($row['decided_at'] ?? '') ?: '—'),
        ];
        if (($row['decision_note'] ?? '') !== '') {
            $rows['Reason'] = (string) $row['decision_note'];
        }
        ?>
        <div class="adct-pi-card">
            <h2>How this was parsed</h2>
            <table class="widefat striped"><tbody>
                <?php foreach ($rows as $label => $value) : ?>
                    <tr><th scope="row"><?php echo esc_html($label); ?></th><td><?php echo esc_html($value); ?></td></tr>
                <?php endforeach; ?>
                <?php foreach (CandidateReview::noteSentences($row, true, true) as $warning) : ?>
                    <tr><th scope="row">Parser warning</th><td><?php echo esc_html($warning); ?></td></tr>
                <?php endforeach; ?>
                <?php if ($strategies !== []) : ?>
                    <tr><th scope="row">Strategies</th><td><?php echo esc_html(implode(', ', array_map(
                        'strval',
                        array_is_list($strategies) ? $strategies : array_keys($strategies)
                    ))); ?></td></tr>
                <?php endif; ?>
            </tbody></table>
        </div>
        <?php
    }

    /** @param array<string, mixed> $attachment */
    private function attachmentRow(array $attachment, ?callable $isDownloadable, bool $canStartManual, bool $canPromote): void
    {
        $id = (int) ($attachment['id'] ?? 0);
        $method = trim((string) ($attachment['extraction_method'] ?? ''));
        $path = trim((string) ($attachment['storage_path'] ?? ''));
        $stored = $id > 0 && $path !== '' && ($isDownloadable === null || $isDownloadable($path));
        $mimeType = strtolower(trim((string) ($attachment['mime_type'] ?? '')));
        // HEIC is accepted at intake but no browser renders it, so it is never offered for publication.
        $publishable = $stored && SourceAttachment::isPromotableMimeType($mimeType);
        $bytes = (int) ($attachment['size_bytes'] ?? 0);
        ?>
        <tr>
            <td><?php echo esc_html((string) ($attachment['filename'] ?? '(unnamed)')); ?></td>
            <td><?php echo esc_html($mimeType === '' ? 'application/octet-stream' : $mimeType); ?></td>
            <td><?php echo esc_html($bytes < 1024 ? $bytes . ' B' : number_format($bytes / 1024, 1) . ' KB'); ?></td>
            <td><?php echo esc_html($method === '' ? 'not extracted' : $method); ?></td>
            <td>
                <?php if (! $stored) : ?>
                    <span class="description">No longer stored; only its extracted text was kept.</span>
                <?php else : ?>
                    <?php if (($attachment['status'] ?? '') === AttachmentStoragePolicy::STATUS_LIKELY_LOGO) : ?>
                        <span class="description">Looks like a logo, so it is not shown as the poster.</span>
                    <?php endif; ?>
                    <?php self::formButton('adct-pi-attachment-form', $id, 'button', 'Download'); ?>
                    <?php if ($canStartManual && str_starts_with($mimeType, 'image/')) : ?>
                        <?php self::formButton('adct-pi-create-manual-form', $id, 'button button-secondary', 'Create event from this poster'); ?>
                    <?php endif; ?>
                    <?php if ($canPromote && $publishable) : ?>
                        <?php $role = SourceAttachment::defaultRoleFor($mimeType); // the type decides the role ?>
                        <input type="hidden" form="<?php echo esc_attr(self::PROMOTE_FORM); ?>" name="role" value="<?php echo esc_attr($role); ?>">
                        <?php self::formButton(self::PROMOTE_FORM, $id, 'button button-primary', 'Publish this file with the event', sprintf(
                            'Publish %s with the event as its %s',
                            (string) ($attachment['filename'] ?? 'this file'),
                            $role
                        )); ?>
                    <?php elseif (! $publishable) : ?>
                        <span class="description">A <?php echo esc_html($mimeType); ?> file cannot be published with an event; no browser can display it.</span>
                    <?php endif; ?>
                <?php endif; ?>
            </td>
        </tr>
        <?php
    }

    /** The forms the screen's buttons submit through, apart from the edit form so Enter cannot trigger them. */
    private function renderActionForms(int $candidateId, bool $canPromote): void
    {
        $forms = [
            'adct-pi-raw-message-form' => [ReviewQueuePage::RAW_MESSAGE_ACTION, ReviewQueuePage::SOURCE_NONCE],
            'adct-pi-attachment-form' => [ReviewQueuePage::ATTACHMENT_ACTION, ReviewQueuePage::SOURCE_NONCE],
            'adct-pi-create-manual-form' => [ReviewQueuePage::CREATE_MANUAL_ACTION, ReviewQueuePage::CREATE_MANUAL_NONCE],
        ] + ($canPromote ? [self::PROMOTE_FORM => [ReviewQueuePage::PROMOTE_SOURCE_ACTION, ReviewQueuePage::PROMOTE_SOURCE_NONCE]] : []);
        foreach ($forms as $formId => [$action, $nonce]) {
            self::openForm($action, $nonce, ['candidate' => $candidateId], $formId);
            echo '</form>';
        }
    }

    /** @param array<string, string|int> $hidden */
    private static function openForm(string $action, string $nonce, array $hidden, string $id = ''): void
    {
        printf(
            '<form%s method="post" action="%s"><input type="hidden" name="action" value="%s" />',
            $id === '' ? '' : ' id="' . esc_attr($id) . '"',
            esc_url(admin_url('admin-post.php')),
            esc_attr($action)
        );
        foreach ($hidden as $name => $value) {
            printf('<input type="hidden" name="%s" value="%s" />', esc_attr($name), esc_attr((string) $value));
        }
        wp_nonce_field($action, $nonce);
    }

    private static function formButton(string $form, int $id, string $class, string $label, string $ariaLabel = ''): void
    {
        printf(
            '<button type="submit" class="%s" form="%s" name="attachment_id" value="%d" formnovalidate%s>%s</button> ',
            esc_attr($class),
            esc_attr($form),
            $id,
            $ariaLabel === '' ? '' : ' aria-label="' . esc_attr($ariaLabel) . '"',
            esc_html($label)
        );
    }

    private static function notice(string $type, string $message): void
    {
        printf('<div class="notice notice-%s inline"><p>%s</p></div>', esc_attr($type), esc_html($message));
    }

    /** A stored value, human-readable without changing what it means. */
    private static function display(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? 'yes' : 'no',
            $value === null, $value === [] => '—',
            is_int($value), is_float($value) => (string) $value,
            is_array($value) => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[unreadable]',
            mb_strlen((string) $value) > 300 => mb_substr((string) $value, 0, 300) . '…',
            default => (string) $value,
        };
    }
}
