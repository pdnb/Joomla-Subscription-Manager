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

    /**
     * Every literal key in component code and manifests is defined (admin code may run on the site, e.g. the
     * access gate, so a key counts when either side or the .sys file has it). Controller/model $text_prefix
     * values are prefixes, not keys.
     */
    public function testEveryLiteralKeyIsDefined(): void
    {
        $known = array_flip(array_merge(
            self::keys('admin/language/en-GB/com_jsm.ini'),
            self::keys('admin/language/en-GB/com_jsm.sys.ini'),
            self::keys('site/language/en-GB/com_jsm.ini')
        ));
        $missing = [];
        $files   = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT, \FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if (!\in_array($file->getExtension(), ['php', 'xml'], true)) {
                continue;
            }

            foreach (file($file->getPathname()) ?: [] as $line) {
                if (str_contains($line, 'text_prefix')) {
                    continue;
                }

                // A key directly followed by "_' ." or "' ." is a prefix that code completes.
                preg_match_all("/\\b(COM_JSM_[A-Z0-9_]*[A-Z0-9])\\b(?!_?['\"]\\s*\\.)/", $line, $m);

                foreach ($m[1] as $key) {
                    if (!isset($known[$key])) {
                        $missing[] = basename($file->getPathname()) . ': ' . $key;
                    }
                }
            }
        }

        self::assertSame([], array_values(array_unique($missing)));
    }

    /**
     * Plugins: English and Thai carry the same keys in each file, and every PLG_ key a plugin's code or manifest
     * uses is defined in its own language files.
     */
    public function testPluginLanguagesMatchAndCoverTheirCode(): void
    {
        $plugins = glob(self::ROOT . '/../plg_*', GLOB_ONLYDIR) ?: [];
        self::assertNotSame([], $plugins);

        foreach ($plugins as $dir) {
            $name  = basename($dir);
            $known = [];

            foreach (['%s.ini', '%s.sys.ini'] as $pattern) {
                $file = \sprintf($pattern, $name);
                $en   = self::pluginKeys($dir . '/language/en-GB/' . $file);
                $th   = self::pluginKeys($dir . '/language/th-TH/' . $file);

                self::assertSame([], array_values(array_diff($en, $th)), $name . '/' . $file . ': missing in th-TH');
                self::assertSame([], array_values(array_diff($th, $en)), $name . '/' . $file . ': missing in en-GB');
                $known += array_flip($en);
            }

            $missing = [];
            $files   = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));

            foreach ($files as $file) {
                if (!\in_array($file->getExtension(), ['php', 'xml'], true)) {
                    continue;
                }

                foreach (file($file->getPathname()) ?: [] as $line) {
                    // Scheduler routines name a prefix (…_TITLE / …_DESC are appended by Joomla).
                    if (str_contains($line, 'langConstPrefix')) {
                        continue;
                    }

                    preg_match_all("/\\b(PLG_[A-Z0-9_]*[A-Z0-9])\\b(?!_?['\"]\\s*\\.)/", $line, $m);

                    foreach ($m[1] as $key) {
                        if (!isset($known[$key])) {
                            $missing[] = $name . ': ' . $key;
                        }
                    }
                }
            }

            self::assertSame([], array_values(array_unique($missing)));
        }
    }

    /** @return list<string> */
    private static function pluginKeys(string $path): array
    {
        self::assertFileExists($path);

        return array_keys(parse_ini_file($path, false, INI_SCANNER_RAW) ?: []);
    }

    /**
     * The subscription page suspends one subscription, not the member: its button must not reuse the member
     * page's "Suspend member" label.
     */
    public function testSubscriptionPageNamesItsOwnSuspendAction(): void
    {
        $tmpl = (string) file_get_contents(self::ROOT . '/admin/tmpl/subscription/default.php');

        self::assertStringContainsString("Text::_('COM_JSM_ACTION_SUSPEND_SUBSCRIPTION')", $tmpl);
        self::assertStringNotContainsString("Text::_('COM_JSM_ACTION_SUSPEND')", $tmpl);

        foreach (['en-GB' => 'member', 'th-TH' => 'สมาชิก'] as $lang => $memberWord) {
            $ini = parse_ini_file(self::ROOT . "/admin/language/$lang/com_jsm.ini", false, INI_SCANNER_RAW) ?: [];
            self::assertArrayHasKey('COM_JSM_ACTION_SUSPEND_SUBSCRIPTION', $ini, $lang);
            self::assertStringNotContainsStringIgnoringCase($memberWord, $ini['COM_JSM_ACTION_SUSPEND_SUBSCRIPTION'], $lang);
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
