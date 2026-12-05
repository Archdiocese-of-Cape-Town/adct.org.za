<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Core\Ports;

use InvalidArgumentException;
use RuntimeException;

/** Private storage for raw inbound mail and attachments (Infra\Storage\PrivateStorage). */
interface InboundMailStorageReaderInterface
{
    public function storeRawMessage(string $rawMessage): string;

    public function storeAttachment(string $content, string $extension): string;

    public function delete(string $relativePath): void;

    public function readRawMessage(string $relativePath): string;

    /**
     * The absolute path of a stored attachment; only the storage knows the private directory.
     *
     * @throws InvalidArgumentException if the path is not a stored attachment name
     * @throws RuntimeException if the stored file is missing
     */
    public function resolveAttachmentPath(string $relativePath): string;
}
