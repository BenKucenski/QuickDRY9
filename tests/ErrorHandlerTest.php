<?php
declare(strict_types=1);

namespace QuickDRY\Tests;

use PHPUnit\Framework\TestCase;
use QuickDRY\Utilities\ErrorHandler;
use ReflectionMethod;

/**
 * The parts of ErrorHandler that don't exit. Report() itself is covered by
 * DebugLogIntegrationTest, which runs it in a child process.
 */
final class ErrorHandlerTest extends TestCase
{
    private const string HASH = '0123456789abcdef0123456789abcdef';

    public function testUrlAddsHashToQueryString(): void
    {
        self::assertSame(
            'https://example.com/admin/error?hash=' . self::HASH,
            ErrorHandler::Url(self::HASH, 'https://example.com/admin/error')
        );
    }

    public function testUrlAppendsToExistingQueryString(): void
    {
        self::assertSame(
            'https://example.com/index.php?page=error&hash=' . self::HASH,
            ErrorHandler::Url(self::HASH, 'https://example.com/index.php?page=error')
        );
    }

    public function testUrlKeepsFragmentAtTheEnd(): void
    {
        self::assertSame(
            'https://example.com/error?hash=' . self::HASH . '#details',
            ErrorHandler::Url(self::HASH, 'https://example.com/error#details')
        );
    }

    public function testUrlReplacesPlaceholder(): void
    {
        self::assertSame(
            'https://example.com/admin/error/' . self::HASH,
            ErrorHandler::Url(self::HASH, 'https://example.com/admin/error/{hash}')
        );
    }

    public function testUrlIsNullWithoutABaseUrl(): void
    {
        self::assertNull(ErrorHandler::Url(self::HASH, ''));
        self::assertNull(ErrorHandler::Url(self::HASH, '   '));
    }

    public function testIsHash(): void
    {
        self::assertTrue(ErrorHandler::IsHash(self::HASH));
        self::assertFalse(ErrorHandler::IsHash(strtoupper(self::HASH)));
        self::assertFalse(ErrorHandler::IsHash(substr(self::HASH, 1)));
        self::assertFalse(ErrorHandler::IsHash('*'));
        self::assertFalse(ErrorHandler::IsHash('../' . substr(self::HASH, 3)));
    }

    public function testInvalidHashLoadsNothingWithoutTouchingDataFolder(): void
    {
        // Returns before DataFolder is used, so this works whatever DATA_FOLDER is
        self::assertNull(ErrorHandler::Load('*'));
        self::assertNull(ErrorHandler::Load('../../etc/passwd'));
        self::assertNull(ErrorHandler::FindFile(''));
    }

    public function testLinkBodySummarisesTheExceptionAndHoldsTheLink(): void
    {
        $secrets = ['hunter2secret' => '[DB_PASSWORD]'];
        $args = ErrorHandler::Redact(['Exception', [new \RuntimeException('Access denied using password hunter2secret')]], $secrets);

        $method = new ReflectionMethod(ErrorHandler::class, 'LinkBody');
        $body = $method->invoke(null, '123.456', 'https://example.com/error?hash=' . self::HASH, $args);

        self::assertStringContainsString('123.456', $body);
        self::assertStringContainsString('RuntimeException: Access denied using password [DB_PASSWORD]', $body);
        self::assertStringContainsString('href="https://example.com/error?hash=' . self::HASH . '"', $body);
        self::assertStringContainsString('View Error Details', $body);
        self::assertStringNotContainsString('hunter2secret', $body);
        self::assertStringNotContainsString('backtrace', $body);
    }

    public function testLinkBodyEscapesHtml(): void
    {
        $args = ErrorHandler::Redact(['Exception', [new \RuntimeException('Bad <script>alert(1)</script> & "quotes"')]], []);

        $method = new ReflectionMethod(ErrorHandler::class, 'LinkBody');
        $body = $method->invoke(null, '123.456', 'https://example.com/error?hash=' . self::HASH, $args);

        self::assertStringNotContainsString('<script>', $body);
        self::assertStringContainsString('Bad &lt;script&gt;alert(1)&lt;/script&gt; &amp; &quot;quotes&quot;', $body);
    }

    public function testLinkBodyShowsWhereSeparately(): void
    {
        $args = ErrorHandler::Redact(['Exception', [new \RuntimeException('boom')]], []);

        $method = new ReflectionMethod(ErrorHandler::class, 'LinkBody');
        $body = $method->invoke(null, '123.456', 'https://example.com/error?hash=' . self::HASH, $args);

        self::assertStringContainsString('RuntimeException: boom<', $body); // message on its own, no "(file:line)" tail
        self::assertStringContainsString(htmlspecialchars(__FILE__) . ':', $body);
    }
}
