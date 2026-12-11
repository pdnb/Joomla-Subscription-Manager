<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Service;

use Jsm\Component\Jsm\Administrator\Domain\ValidationException;

/**
 * Protected download files in the private storage path (the same deny-all directory outside the web root as payment
 * slips). Files get random names with a neutral ".bin" extension, so nothing stored can be executed or guessed;
 * the original name is kept in the database only. Paths are accepted only in the generated shape, which rules out
 * path traversal.
 */
final class DownloadStorage
{
    private const PATTERN = '#^downloads/\d{4}/\d{2}/[a-f0-9]{32}\.bin$#';

    public function __construct(
        private readonly string $root,
        private readonly int $maxBytes,
        private readonly ?string $webRoot = null
    ) {
    }

    /**
     * @return array{path: string, mime: string, size: int, sha256: string, name: string}
     * @throws ValidationException
     */
    public function store(string $tmpPath, string $originalName, bool $isUpload): array
    {
        if (!$isUpload || !is_file($tmpPath)) {
            throw new ValidationException(['file' => 'COM_JSM_ERROR_DOWNLOAD_UPLOAD']);
        }

        $size = (int) filesize($tmpPath);

        if ($size <= 0 || $size > $this->maxBytes) {
            throw new ValidationException(['file' => 'COM_JSM_ERROR_DOWNLOAD_SIZE']);
        }

        $mime     = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($tmpPath) ?: 'application/octet-stream';
        $relative = 'downloads/' . gmdate('Y/m') . '/' . bin2hex(random_bytes(16)) . '.bin';
        $target   = $this->absolute($relative);
        $dir      = \dirname($target);

        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create download directory');
        }

        $sha = (string) hash_file('sha256', $tmpPath);

        if (!(is_uploaded_file($tmpPath) ? move_uploaded_file($tmpPath, $target) : rename($tmpPath, $target))) {
            throw new \RuntimeException('Cannot store download');
        }

        @chmod($target, 0640);

        return ['path' => $relative, 'mime' => mb_substr($mime, 0, 100), 'size' => $size, 'sha256' => $sha, 'name' => self::safeName($originalName)];
    }

    /** Absolute path of a stored file; anything not in the generated shape is refused. */
    public function absolute(string $relative): string
    {
        if (!preg_match(self::PATTERN, $relative)) {
            throw new \InvalidArgumentException('Invalid download path');
        }

        return (new SlipStorage($this->root, 1, $this->webRoot))->root() . '/' . $relative;
    }

    public function delete(string $relative): void
    {
        $path = $this->absolute($relative);

        if (is_file($path)) {
            @unlink($path);
        }
    }

    /** The name offered to the browser: no directories, no control or shell-special characters. */
    public static function safeName(string $name): string
    {
        $name = preg_replace('/[^\p{L}\p{M}\p{N}._ ()-]+/u', '_', basename(str_replace('\\', '/', $name))) ?? '';
        $name = trim($name, ' .');

        return mb_substr($name !== '' ? $name : 'download', 0, 200);
    }
}
