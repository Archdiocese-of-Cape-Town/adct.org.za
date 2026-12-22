<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Core\Approval;

use ADCT\ParishIntake\Core\Directory\EmailAddress;
use InvalidArgumentException;

/** One deanery approver assignment, as stored. */
final readonly class Approver
{
    public const NOTIFY_EACH = 'each';
    public const NOTIFY_DIGEST = 'digest';

    public string $email;
    public string $label;

    public function __construct(
        public int $id,
        public int $wpUserId,
        string $email,
        string $label,
        public string $notifyMode,
        public bool $remindersEnabled,
        public bool $active
    ) {
        if ($id < 1 || $wpUserId < 1) {
            throw new InvalidArgumentException('Approver IDs must be positive.');
        }
        if (! self::isValidNotifyMode($notifyMode)) {
            throw new InvalidArgumentException('The notification mode must be each or digest.');
        }
        $this->email = EmailAddress::normalize($email);
        $this->label = trim($label);
    }

    public static function isValidNotifyMode(string $notifyMode): bool
    {
        return in_array($notifyMode, [self::NOTIFY_EACH, self::NOTIFY_DIGEST], true);
    }
}
