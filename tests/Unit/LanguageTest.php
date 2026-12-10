<?php

declare(strict_types=1);

namespace Jsm\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Language files: English and Thai carry the same keys, and every key a template builds from a prefix
 * (e.g. 'COM_JSM_PAYMENT_STATUS_' . strtoupper($status)) exists in the language file of that side.
 */
final class LanguageTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../src/com_jsm';

    public function testEnglishAndThaiHaveTheSameKeys(): void
    {
        foreach (['admin/language/%s/com_jsm.ini', 'admin/language/%s/com_jsm.sys.ini', 'site/language/%s/com_jsm.ini'] as $file) {
            $en = self::keys(\sprintf($file, 'en-GB'));
            $th = self::keys(\sprintf($file, 'th-TH'));

            self::assertSame([], array_values(array_diff($en, $th)), $file . ': missing in th-TH');
            self::assertSame([], array_values(array_diff($th, $en)), $file . ': missing in en-GB');
        }
    }

    public function testPrefixedKeysExistOnEachSide(): void
    {
        $admin = self::keys('admin/language/en-GB/com_jsm.ini');

        foreach (['site' => self::keys('site/language/en-GB/com_jsm.ini'), 'admin' => $admin] as $side => $keys) {
            foreach (self::prefixes($side) as $prefix) {
                $expected = array_filter($admin, static fn (string $k): bool => str_starts_with($k, $prefix));
                self::assertNotSame([], $expected, $prefix . ' has no keys at all');
                self::assertSame([], array_values(array_diff($expected, $keys)), $side . ' lacks keys for ' . $prefix);
            }
        }
    }

    /** @return list<string> */
    private static function keys(string $relative): array
    {
        return array_keys(parse_ini_file(self::ROOT . '/' . $relative, false, INI_SCANNER_RAW) ?: []);
    }

    /** @return list<string> enumeration prefixes such as COM_JSM_PAYMENT_STATUS_ used with strtoupper() in that side's code */
    private static function prefixes(string $side): array
    {
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT . '/' . $side, \FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if ($file->getExtension() === 'php' && preg_match_all("/'(COM_JSM_[A-Z_]+_)' \\. strtoupper/", (string) file_get_contents($file->getPathname()), $m)) {
                array_push($found, ...$m[1]);
            }
        }

        // Enumerations only (statuses, types); other prefixes such as COM_JSM_PAY_ name a fixed field list.
        return array_values(array_unique(array_filter($found, static fn (string $p): bool => (bool) preg_match("/_(STATUS|TYPE)_$/", $p))));
    }
}
