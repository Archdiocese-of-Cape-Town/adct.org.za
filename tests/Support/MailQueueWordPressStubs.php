<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Mail {
    /*
     * wp_mail(), the phpmailer_init hook and get_option() as the Infra\Mail classes see them. Required by every
     * test that drives MailQueue or TestModeSettings::current(); declared once because a second declaration is fatal.
     */
    if (! function_exists('ADCT\ParishIntake\Infra\Mail\wp_mail')) {
        function add_action(string $hook, callable $callback, int $priority = 10, int $acceptedArgs = 1): void
        {
            MailQueueWordPressFixture::$hooks[$hook][] = $callback;
        }

        function remove_action(string $hook, callable $callback, int $priority = 10): void
        {
            MailQueueWordPressFixture::$hooks[$hook] = array_values(array_filter(
                MailQueueWordPressFixture::$hooks[$hook] ?? [],
                static fn (callable $registered): bool => $registered !== $callback
            ));
        }

        function wp_mail($to, $subject, $message, $headers = [], $attachments = []): bool
        {
            // One mailer for every call, like WordPress's global $phpmailer.
            $mailer = MailQueueWordPressFixture::$mailer ??= new class () {
                public string $AltBody = '';
                public string $MessageID = '';
            };
            $mailer->AltBody = ''; // wp_mail() clears the body but not MessageID.

            foreach (MailQueueWordPressFixture::$hooks['phpmailer_init'] ?? [] as $callback) {
                $callback($mailer);
            }

            MailQueueWordPressFixture::$sent[] = [
                'to' => $to,
                'subject' => $subject,
                'message' => $message,
                'headers' => $headers,
                'attachments' => $attachments,
                'alt_body' => $mailer->AltBody,
                'message_id' => $mailer->MessageID,
            ];

            if (MailQueueWordPressFixture::$exception !== null) {
                throw MailQueueWordPressFixture::$exception;
            }

            return MailQueueWordPressFixture::$result;
        }

        function get_option(string $option, mixed $default = false): mixed
        {
            return MailQueueWordPressFixture::$options[$option] ?? $default;
        }
    }

    final class MailQueueWordPressFixture
    {
        /** @var array<string, list<callable>> */
        public static array $hooks = [];

        /** @var list<array<string, mixed>> */
        public static array $sent = [];

        /** @var array<string, mixed> */
        public static array $options = [];

        public static bool $result = true;
        public static ?\Throwable $exception = null;
        public static ?object $mailer = null;

        public static function reset(): void
        {
            self::$hooks = [];
            self::$sent = [];
            self::$options = [];
            self::$result = true;
            self::$exception = null;
            self::$mailer = null;
        }

        /** @return list<string> */
        public static function recipients(): array
        {
            return array_column(self::$sent, 'to');
        }
    }
}
