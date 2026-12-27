<?php

declare(strict_types=1);

namespace Scrappy\Models;

/**
 * A file an action job's fetch step downloaded (`response: "file"`), as
 * listed in ActionResult::$files. Download it with
 * Scrappy::actions()->downloadFile($result->id, $file->fileId, $path).
 * Scrappy deletes it at `expiresAt` (at most 7 days after it was stored).
 */
final class ActionFile
{
    public function __construct(
        public readonly string $fileId,
        /** The fetch step that downloaded it. */
        public readonly string $stepId,
        /** Read from the bytes: image/jpeg, image/png, image/webp or image/gif. */
        public readonly string $contentType,
        public readonly int $sizeBytes,
        /** Hex sha256 of the bytes. */
        public readonly string $sha256,
        public readonly ?string $expiresAt,
    ) {
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            fileId: (string) ($data['file_id'] ?? ''),
            stepId: (string) ($data['step_id'] ?? ''),
            contentType: (string) ($data['content_type'] ?? ''),
            sizeBytes: (int) ($data['size_bytes'] ?? 0),
            sha256: (string) ($data['sha256'] ?? ''),
            expiresAt: isset($data['expires_at']) && is_string($data['expires_at']) ? $data['expires_at'] : null,
        );
    }
}
