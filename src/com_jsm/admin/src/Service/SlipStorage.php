<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Service;

use Jsm\Component\Jsm\Administrator\Domain\ValidationException;

/**
 * Payment slips in private storage. Files are never served by the web server: the root must lie outside the
 * Joomla web root, each file gets a random name, and the type is detected from content, not from the browser.
 * Deny-all .htaccess / web.config files are written too, in case the root is ever placed under a document root.
 */
final class SlipStorage
{
    /** Detected MIME type => stored extension. */
    public const TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'application/pdf' => 'pdf'];

    public function __construct(
        private readonly string $root,
        private readonly int $maxBytes,
        private readonly ?string $webRoot = null
    ) {
    }

    /**
     * Validates and moves an uploaded file. $isUpload must come from is_uploaded_file() in production code.
     *
     * @return array{path: string, mime: string, sha256: string, name: string}
     * @throws ValidationException
     */
    public function store(string $tmpPath, string $originalName, bool $isUpload): array
    {
        if (!$isUpload || !is_file($tmpPath)) {
            throw new ValidationException(['slip' => 'COM_JSM_ERROR_SLIP_UPLOAD']);
        }

        $size = (int) filesize($tmpPath);

        if ($size <= 0 || $size > $this->maxBytes) {
            throw new ValidationException(['slip' => 'COM_JSM_ERROR_SLIP_SIZE']);
        }

        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($tmpPath);

        if (!isset(self::TYPES[$mime])) {
            throw new ValidationException(['slip' => 'COM_JSM_ERROR_SLIP_TYPE']);
        }

        if ($mime !== 'application/pdf' && @getimagesize($tmpPath) === false) {
            throw new ValidationException(['slip' => 'COM_JSM_ERROR_SLIP_TYPE']);
        }

        if ($mime === 'application/pdf' && file_get_contents($tmpPath, false, null, 0, 5) !== '%PDF-') {
            throw new ValidationException(['slip' => 'COM_JSM_ERROR_SLIP_TYPE']);
        }

        $relative = 'slips/' . gmdate('Y/m') . '/' . bin2hex(random_bytes(16)) . '.' . self::TYPES[$mime];
        $target   = $this->absolute($relative);
        $dir      = \dirname($target);

        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create slip directory');
        }

        $sha = (string) hash_file('sha256', $tmpPath);

        if (!(is_uploaded_file($tmpPath) ? move_uploaded_file($tmpPath, $target) : rename($tmpPath, $target))) {
            throw new \RuntimeException('Cannot store slip');
        }

        @chmod($target, 0640);

        $name = preg_replace('/[^\p{L}\p{M}\p{N}._ -]+/u', '_', basename(str_replace('\\', '/', $originalName))) ?: 'slip';

        return ['path' => $relative, 'mime' => $mime, 'sha256' => $sha, 'name' => mb_substr($name, 0, 200)];
    }

    /** Absolute path of a stored slip, refusing anything that escapes the root. */
    public function absolute(string $relative): string
    {
        if (!preg_match('#^slips/\d{4}/\d{2}/[a-f0-9]{32}\.(jpg|png|pdf)$#', $relative)) {
            throw new \InvalidArgumentException('Invalid slip path');
        }

        return $this->root() . '/' . $relative;
    }

    /** @throws \RuntimeException when the storage root is missing, unwritable or inside the web root */
    public function root(): string
    {
        $root = rtrim(str_replace('\\', '/', $this->root), '/');

        if ($root === '') {
            throw new \RuntimeException('JSM private storage path is not configured');
        }

        if (!is_dir($root) && !mkdir($root, 0750, true) && !is_dir($root)) {
            throw new \RuntimeException('JSM private storage path cannot be created');
        }

        $real = str_replace('\\', '/', (string) realpath($root));

        if ($this->webRoot !== null) {
            $web = rtrim(str_replace('\\', '/', (string) realpath($this->webRoot)), '/');

            if ($web !== '' && (strcasecmp($real, $web) === 0 || stripos($real . '/', $web . '/') === 0)) {
                throw new \RuntimeException('JSM private storage path must be outside the web root');
            }
        }

        foreach (['.htaccess' => "Require all denied\nDeny from all\n", 'web.config' => self::WEB_CONFIG, 'index.html' => ''] as $file => $content) {
            if (!is_file($real . '/' . $file)) {
                file_put_contents($real . '/' . $file, $content);
            }
        }

        return $real;
    }

    private const WEB_CONFIG = '<?xml version="1.0"?><configuration><system.webServer><authorization><deny users="*" /></authorization></system.webServer></configuration>';
}
