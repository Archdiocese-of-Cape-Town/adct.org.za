<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Infra\Audit;

/** The diff recorded for a settings save: only real changes, and a secret only as "set" / "not set". */
final class SettingsAuditRecorder
{
    /** @var array<string, bool> */
    private readonly array $secretOptions;

    /** @var list<array{option: string, before: string, after: string}> */
    private array $changes = [];

    /**
     * @param list<string> $secretOptions Option names whose values must never be recorded.
     */
    public function __construct(array $secretOptions = [])
    {
        $secretOptions = array_values(array_unique(array_filter(
            $secretOptions,
            static fn (string $option): bool => $option !== ''
        )));

        $this->secretOptions = array_fill_keys($secretOptions, true);
    }

    public function record(string $option, mixed $before, mixed $after): void
    {
        if ($this->isSecret($option)) {
            $this->changes[] = [
                'option' => $option,
                'before' => $this->secretState($before),
                'after' => $this->secretState($after),
            ];

            return;
        }

        if ($this->same($before, $after)) {
            return;
        }

        $this->changes[] = [
            'option' => $option,
            'before' => $this->describe($before),
            'after' => $this->describe($after),
        ];
    }

    /** A setting that was deleted, such as a revoked API key. */
    public function recordRemoval(string $option, mixed $before): void
    {
        $this->changes[] = [
            'option' => $option,
            'before' => $this->isSecret($option) ? $this->secretState($before) : $this->describe($before),
            'after' => 'removed',
        ];
    }

    public function hasChanges(): bool
    {
        return $this->changes !== [];
    }

    /**
     * @return array{changed: list<array{option: string, before: string, after: string}>}
     */
    public function toDetails(): array
    {
        return ['changed' => $this->changes];
    }

    private function isSecret(string $option): bool
    {
        return isset($this->secretOptions[$option]);
    }

    private function secretState(mixed $value): string
    {
        return $this->inUse($value) ? 'set' : 'not set';
    }

    private function inUse(mixed $value): bool
    {
        if ($value === null || $value === false) {
            return false;
        }

        if (is_string($value)) {
            return trim($value) !== '';
        }

        return true;
    }

    /** Compared as strings, so an unchanged checkbox ('0' vs false/''/null) is not logged. */
    private function same(mixed $before, mixed $after): bool
    {
        if (is_bool($before) || is_bool($after)) {
            return $this->flagValue($before) === $this->flagValue($after);
        }

        if (is_scalar($before) || $before === null) {
            if (is_scalar($after) || $after === null) {
                return (string) $before === (string) $after;
            }

            return false;
        }

        return $before === $after;
    }

    private function flagValue(mixed $value): string
    {
        if ($value === true) {
            return '1';
        }

        if ($value === false || $value === null || $value === '') {
            return '0';
        }

        return (string) $value;
    }

    /** Arrays are summarised by size so a long keyword list does not become one huge log cell. */
    private function describe(mixed $value): string
    {
        if ($value === null) {
            return 'not set';
        }

        if (is_bool($value)) {
            return $value ? 'yes' : 'no';
        }

        if (is_array($value)) {
            return sprintf('%d item(s)', count($value));
        }

        if (is_object($value)) {
            return 'object';
        }

        return (string) $value;
    }
}