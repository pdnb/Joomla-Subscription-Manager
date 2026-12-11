<?php

declare(strict_types=1);

namespace Jsm\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Static checks of every extension manifest in the package: well-formed, one version everywhere, every file
 * and folder a manifest names exists, plugins are J4+ native (namespace + services provider), the package
 * lists exactly the extensions that exist, and the component's schema version follows the manifest version.
 * The install test then proves Joomla accepts them; this test catches mistakes before a build.
 */
final class ManifestTest extends TestCase
{
    private const SRC = __DIR__ . '/../../src';

    private const PLUGINS = [
        'plg_system_jsm'           => ['system', 'jsm', 'jsm.xml', 'Jsm\\Plugin\\System\\Jsm'],
        'plg_content_jsm'          => ['content', 'jsm', 'jsm.xml', 'Jsm\\Plugin\\Content\\Jsm'],
        'plg_task_jsm'             => ['task', 'jsm', 'jsm.xml', 'Jsm\\Plugin\\Task\\Jsm'],
        'plg_jsmpayment_bank'      => ['jsmpayment', 'bank', 'bank.xml', 'Jsm\\Plugin\\JsmPayment\\Bank'],
        'plg_jsmpayment_promptpay' => ['jsmpayment', 'promptpay', 'promptpay.xml', 'Jsm\\Plugin\\JsmPayment\\PromptPay'],
        'plg_jsmpayment_gateway'   => ['jsmpayment', 'gateway', 'gateway.xml', 'Jsm\\Plugin\\JsmPayment\\Gateway'],
        'plg_jsmpayment_twoctwop'  => ['jsmpayment', 'twoctwop', 'twoctwop.xml', 'Jsm\\Plugin\\JsmPayment\\TwoCTwoP'],
    ];

    public function testEveryXmlFileIsWellFormed(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::SRC, \FilesystemIterator::SKIP_DOTS));
        $count = 0;

        foreach ($files as $file) {
            if ($file->getExtension() === 'xml') {
                self::assertNotFalse(@simplexml_load_file($file->getPathname()), $file->getPathname() . ' is not well-formed');
                $count++;
            }
        }

        self::assertGreaterThan(20, $count);
    }

    public function testOneVersionAndUpgradeMethodEverywhere(): void
    {
        $package = self::load('pkg_jsm.xml');
        $version = (string) $package->version;
        self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', $version);

        foreach (array_merge(['pkg_jsm.xml', 'com_jsm/jsm.xml'], array_map(static fn (string $dir, array $p): string => $dir . '/' . $p[2], array_keys(self::PLUGINS), self::PLUGINS)) as $path) {
            $xml = self::load($path);
            self::assertSame($version, (string) $xml->version, $path);
            self::assertSame('upgrade', (string) $xml['method'], $path . ' must upgrade in place');
            self::assertSame('GNU General Public License version 2 or later', (string) $xml->license, $path);
            self::assertNotSame('', (string) $xml->name, $path);
        }
    }

    public function testPackageListsExactlyTheExtensionsThatExist(): void
    {
        $listed = [];

        foreach (self::load('pkg_jsm.xml')->files->file as $file) {
            $listed[(string) $file] = [(string) $file['type'], (string) $file['id'], (string) $file['group']];
        }

        $expected = ['com_jsm.zip' => ['component', 'com_jsm', '']];

        foreach (self::PLUGINS as $dir => [$group, $element]) {
            $expected[$dir . '.zip'] = ['plugin', $element, $group];
        }

        self::assertEquals($expected, $listed);
        self::assertFileExists(self::SRC . '/' . (string) self::load('pkg_jsm.xml')->scriptfile);
    }

    public function testPluginsAreNativeAndShipWhatTheyList(): void
    {
        foreach (self::PLUGINS as $dir => [$group, $element, $manifest, $namespace]) {
            $xml = self::load($dir . '/' . $manifest);
            self::assertSame('plugin', (string) $xml['type'], $dir);
            self::assertSame($group, (string) $xml['group'], $dir);
            self::assertSame($namespace, (string) $xml->namespace, $dir);
            self::assertDirectoryExists(self::SRC . '/' . $dir . '/' . (string) $xml->namespace['path'], $dir);

            $provider = $xml->xpath('files/folder[@plugin]');
            self::assertCount(1, $provider, $dir . ' needs exactly one <folder plugin="…">');
            self::assertSame($element, (string) $provider[0]['plugin'], $dir . ': the plugin attribute is the element');
            self::assertSame('services', (string) $provider[0], $dir);
            self::assertFileExists(self::SRC . '/' . $dir . '/services/provider.php', $dir);

            self::assertFilesExist($dir, $xml->files);
            self::assertLanguages($dir, $xml, strtolower('plg_' . $group . '_' . $element));
        }
    }

    public function testComponentManifest(): void
    {
        $xml = self::load('com_jsm/jsm.xml');
        self::assertSame('component', (string) $xml['type']);
        self::assertSame('Jsm\\Component\\Jsm', (string) $xml->namespace);
        self::assertFileExists(self::SRC . '/com_jsm/' . (string) $xml->scriptfile);
        self::assertFileExists(self::SRC . '/com_jsm/admin/' . (string) $xml->install->sql->file);
        self::assertSame([], $xml->xpath('uninstall/sql'), 'financial history is retained on uninstall: no uninstall SQL');

        self::assertFilesExist('com_jsm/site', $xml->files);
        self::assertFilesExist('com_jsm/admin', $xml->administration->files);
        self::assertFilesExist('com_jsm/media', $xml->media);
        self::assertFileExists(self::SRC . '/com_jsm/admin/services/provider.php');

        // Every submenu view of the component has a view class.
        foreach ($xml->administration->submenu->menu as $menu) {
            parse_str(html_entity_decode((string) $menu['link']), $query);

            if (($query['option'] ?? '') === 'com_jsm') {
                self::assertFileExists(self::SRC . '/com_jsm/admin/src/View/' . ucfirst((string) $query['view']) . '/HtmlView.php', (string) $menu);
                self::assertSame($query['view'], (string) $menu['view']);
            }
        }
    }

    public function testSchemaVersionFollowsTheManifestVersion(): void
    {
        $version = (string) self::load('com_jsm/jsm.xml')->version;
        $files   = array_map(static fn (string $f): string => basename($f, '.sql'), glob(self::SRC . '/com_jsm/admin/sql/updates/mysql/*.sql') ?: []);
        usort($files, 'version_compare');

        self::assertSame($version, end($files), 'the newest update file is the manifest version, so #__schemas records it');
        self::assertDoesNotMatchRegularExpression('/\bENUM\s*\(/i', (string) file_get_contents(self::SRC . '/com_jsm/admin/sql/install.mysql.utf8.sql'));

        foreach ($files as $file) {
            self::assertDoesNotMatchRegularExpression('/\bENUM\s*\(/i', (string) file_get_contents(self::SRC . '/com_jsm/admin/sql/updates/mysql/' . $file . '.sql'), $file);
        }
    }

    public function testInstallerGatesMatchComposer(): void
    {
        $composer = json_decode((string) file_get_contents(__DIR__ . '/../../composer.json'), true);
        self::assertIsArray($composer);
        self::assertMatchesRegularExpression('/^\^?>?=?\s*8\.3/', (string) ($composer['require']['php'] ?? ''), 'composer and the installers agree on PHP 8.3');

        $package = (string) file_get_contents(self::SRC . '/pkg_script.php');
        self::assertStringContainsString("version_compare(PHP_VERSION, '8.3.0', '<')", $package);
        self::assertStringContainsString("version_compare(JVERSION, '6.0.0', '<')", $package);

        $component = (string) file_get_contents(self::SRC . '/com_jsm/script.php');
        self::assertStringContainsString("isCompatible('7.0.0')", $component, 'Joomla 7 is refused until it is tested');
    }

    private static function load(string $relative): \SimpleXMLElement
    {
        $xml = simplexml_load_file(self::SRC . '/' . $relative);
        self::assertNotFalse($xml, $relative);

        return $xml;
    }

    private static function assertFilesExist(string $base, ?\SimpleXMLElement $files): void
    {
        self::assertNotNull($files, $base);
        $root = self::SRC . '/' . $base . ((string) $files['folder'] !== '' && !str_ends_with($base, (string) $files['folder']) ? '/' . $files['folder'] : '');

        foreach ($files->folder as $folder) {
            self::assertDirectoryExists($root . '/' . $folder, $base);
        }

        foreach ($files->filename as $file) {
            self::assertFileExists($root . '/' . $file, $base);
        }
    }

    private static function assertLanguages(string $dir, \SimpleXMLElement $xml, string $prefix): void
    {
        $tags = [];

        foreach ($xml->languages->language as $language) {
            self::assertFileExists(self::SRC . '/' . $dir . '/' . $xml->languages['folder'] . '/' . $language, $dir);
            self::assertStringContainsString($prefix, (string) $language, $dir);
            $tags[(string) $language['tag']] = true;
        }

        self::assertSame(['en-GB', 'th-TH'], array_keys($tags), $dir . ' ships English and Thai');
    }
}
