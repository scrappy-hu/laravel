<?php

declare(strict_types=1);

namespace Scrappy\Models;

use Scrappy\Exceptions\ScrappyException;

/**
 * A file for an action job's `upload` step, passed in
 * `Scrappy::actions()->run(files: ['invoice' => new UploadFile(...)])`
 * and referred to in the spec as `{{files.invoice}}`. The site sees this
 * name and MIME type. At most 30 MB, never empty.
 */
final class UploadFile
{
    public const MAX_BYTES = 30 * 1024 * 1024;

    public function __construct(
        public readonly string $name,
        public readonly string $mimeType,
        #[\SensitiveParameter]
        public readonly string $content,
    ) {
        $size = strlen($content);
        if ($size === 0 || $size > self::MAX_BYTES) {
            throw new ScrappyException("The file {$name} has {$size} bytes: 1 byte to 30 MB can be uploaded.", 'invalid_file');
        }
        if ($name === '' || strlen($name) > 255 || preg_match('#[/\\\\\x00-\x1f\x7f]#', $name) === 1) {
            throw new ScrappyException('An uploaded file needs a plain name, without a path.', 'invalid_file');
        }
    }

    /** Read from disk; the name defaults to the file's own. */
    public static function fromPath(string $path, string $mimeType, ?string $name = null): self
    {
        $content = is_file($path) ? file_get_contents($path) : false;
        if ($content === false) {
            throw new ScrappyException("Cannot read {$path}", 'invalid_file');
        }

        return new self($name ?? basename($path), $mimeType, $content);
    }

    /** Keeps the content out of dumps and logs. @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['name' => $this->name, 'mimeType' => $this->mimeType, 'bytes' => strlen($this->content)];
    }
}
