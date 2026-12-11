<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Tests\Unit;

use Jsm\Component\Jsm\Administrator\Domain\AccessDecision;
use Jsm\Component\Jsm\Administrator\Domain\ContentPreview;
use Jsm\Component\Jsm\Administrator\Domain\ResourceType;
use Jsm\Component\Jsm\Administrator\Domain\Restriction;
use Jsm\Component\Jsm\Administrator\Domain\RestrictionMode;
use Jsm\Component\Jsm\Administrator\Service\AccessRuleService;
use Jsm\Component\Jsm\Administrator\Service\DownloadStorage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AccessDomainTest extends TestCase
{
    public function testPreviewWithoutLengthIsTheIntroductionWithoutPluginTags(): void
    {
        self::assertSame(
            '<p>Teaser  text</p>',
            ContentPreview::make('<p>Teaser {loadmodule mod_secret} text</p>{loadposition members}', '<p>Secret body</p>', 0)
        );
    }

    public function testPreviewWithLengthIsEscapedPlainTextCutAtAWord(): void
    {
        $preview = ContentPreview::make('<p>Hello <b>world</b> &amp; friends</p>', '<p>The secret <script>alert(1)</script>ending is here</p>', 30);

        self::assertStringStartsWith('<p>Hello world &amp; friends', $preview);
        self::assertStringEndsWith('…</p>', $preview);
        self::assertStringNotContainsString('<script', $preview);
        self::assertStringNotContainsString('ending is here', $preview);
        self::assertLessThanOrEqual(30 + 1, mb_strlen(html_entity_decode(strip_tags($preview))));
    }

    public function testShortTextIsNotTruncated(): void
    {
        self::assertSame('<p>Short</p>', ContentPreview::make('Short', '', 100));
        self::assertSame('', ContentPreview::make('', '', 100));
    }

    public function testEachResourceTypeOffersOnlyItsModes(): void
    {
        self::assertSame([RestrictionMode::Full, RestrictionMode::Preview], ResourceType::Article->allowedModes());
        self::assertSame([RestrictionMode::Hide, RestrictionMode::Full], ResourceType::Menu->allowedModes());
        self::assertSame([RestrictionMode::Hide], ResourceType::Module->allowedModes());
        self::assertSame(['article', 'category', 'menu', 'module'], ResourceType::ruleValues());
        self::assertFalse(ResourceType::Download->usesRules());
    }

    public function testDecisions(): void
    {
        $r = new Restriction(ResourceType::Article, 1, RestrictionMode::Full, [2]);
        self::assertFalse(AccessDecision::grant(AccessDecision::UNRESTRICTED)->isProtected());
        self::assertTrue(AccessDecision::grant(AccessDecision::ENTITLED, $r)->isProtected());
        self::assertFalse(AccessDecision::deny(AccessDecision::GUEST, $r)->granted);
    }

    /** @return iterable<string, array{0: string, 1: bool}> */
    public static function redirects(): iterable
    {
        yield 'root path'             => ['/membership', true];
        yield 'root'                  => ['/', true];
        yield 'joomla url'            => ['index.php?option=com_jsm&view=plans', true];
        yield 'protocol relative'     => ['//evil.example/', false];
        yield 'absolute http'         => ['https://evil.example/', false];
        yield 'javascript'            => ['javascript:alert(1)', false];
        yield 'backslash trick'       => ['/\\evil.example', false];
        yield 'relative without slash' => ['membership', false];
        yield 'whitespace prefix'     => [' /x', false];
        yield 'newline injection'     => ["/x\nLocation: https://evil", false];
        yield 'data url'              => ['data:text/html,hi', false];
    }

    #[DataProvider('redirects')]
    public function testRedirectsMustStayOnTheSite(string $url, bool $ok): void
    {
        self::assertSame($ok, AccessRuleService::isLocalUrl($url));
    }

    public function testDownloadNamesAreSanitised(): void
    {
        self::assertSame('report.pdf', DownloadStorage::safeName('C:\\Users\\x\\..\\report.pdf'));
        self::assertSame('passwd', DownloadStorage::safeName('../../etc/passwd'));
        self::assertSame('a_b_.txt', DownloadStorage::safeName('a"b<>.txt'));
        self::assertSame('คู่มือ สมาชิก.pdf', DownloadStorage::safeName('คู่มือ สมาชิก.pdf'));
        self::assertSame('download', DownloadStorage::safeName('...'));
    }

    /** @return iterable<string, array{0: string}> */
    public static function badPaths(): iterable
    {
        yield 'traversal'      => ['downloads/2026/12/../../../configuration.php'];
        yield 'absolute'       => ['/etc/passwd'];
        yield 'slip path'      => ['slips/2026/12/' . str_repeat('a', 32) . '.png'];
        yield 'php extension'  => ['downloads/2026/12/' . str_repeat('a', 32) . '.php'];
        yield 'short name'     => ['downloads/2026/12/abc.bin'];
        yield 'windows'        => ['downloads\\2026\\12\\' . str_repeat('a', 32) . '.bin'];
    }

    #[DataProvider('badPaths')]
    public function testOnlyGeneratedStoragePathsAreAccepted(string $path): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new DownloadStorage(sys_get_temp_dir() . '/jsm-never-created', 1))->absolute($path);
    }
}
