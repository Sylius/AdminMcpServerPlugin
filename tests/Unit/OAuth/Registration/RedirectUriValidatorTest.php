<?php

/*
 * This file is part of the Sylius package.
 *
 * (c) Sylius Sp. z o.o.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Tests\Sylius\AdminMcpServerPlugin\Unit\OAuth\Registration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sylius\AdminMcpServerPlugin\OAuth\Registration\RedirectUriValidator;

final class RedirectUriValidatorTest extends TestCase
{
    #[DataProvider('provideInvalidRedirectUris')]
    public function testRejectsInvalidRedirectUri(mixed $redirectUri): void
    {
        self::assertFalse(self::validator()->isValid($redirectUri));
    }

    /** @return iterable<string, array{mixed}> */
    public static function provideInvalidRedirectUris(): iterable
    {
        yield 'javascript' => ['javascript:alert(document.domain)//'];
        yield 'javascript mixed case' => ['JaVaScRiPt:alert(1)//'];
        yield 'javascript with authority' => ['javascript://x/%0aalert(1)'];
        yield 'javascript with numeric body' => ['javascript:1/alert(1)'];
        yield 'javascript with leading space' => [' javascript:alert(1)//'];
        yield 'javascript with trailing newline' => ["javascript:alert(1)//\n"];
        yield 'javascript with tab inside scheme' => ["java\tscript:alert(1)//"];
        yield 'javascript with null byte' => ["java\0script:alert(1)//"];
        yield 'javascript with leading non-breaking space' => ["\u{00A0}javascript:alert(1)//"];
        yield 'javascript with zero width space in scheme' => ["javascript\u{200B}:alert(1)//"];
        yield 'javascript as html entity' => ['javascript&colon;alert(1)'];
        yield 'data' => ['data:text/html,<script>alert(1)</script>'];
        yield 'vbscript' => ['vbscript:msgbox(1)'];
        yield 'file' => ['file:///etc/passwd'];
        yield 'blob' => ['blob:https://example.com/uuid'];
        yield 'filesystem' => ['filesystem:https://example.com/temporary/x'];
        yield 'about' => ['about:blank'];
        yield 'view-source' => ['view-source:https://example.com'];
        yield 'jar' => ['jar:https://example.com/x.jar!/'];
        yield 'relative' => ['x'];
        yield 'absolute path' => ['/callback'];
        yield 'scheme relative' => ['//evil.example.com/callback'];
        yield 'https without host' => ['https:/callback'];
        yield 'https with empty authority' => ['https://'];
        yield 'https with backslashes' => ['https:\\\\evil.example.com'];
        yield 'https with fragment' => ['https://client.example.com/callback#fragment'];
        yield 'https with space' => ['https://client.example.com/call back'];
        yield 'private use scheme with fragment' => ['intent://x#Intent;end'];
        yield 'http on public host' => ['http://evil.example.com/callback'];
        yield 'http on private network' => ['http://192.168.1.10:8080/callback'];
        yield 'http on loopback lookalike' => ['http://127.0.0.1.evil.example.com/callback'];
        yield 'http on localhost lookalike' => ['http://localhost.evil.example.com/callback'];
        yield 'http with loopback as userinfo' => ['http://127.0.0.1@evil.example.com/callback'];
        yield 'http on shortened loopback' => ['http://127.1/callback'];
        yield 'http on decimal loopback' => ['http://2130706433/callback'];
        yield 'http with invalid port' => ['http://127.0.0.1:99999/callback'];
        yield 'empty string' => [''];
        yield 'integer' => [123];
        yield 'null' => [null];
        yield 'array' => [['https://client.example.com/callback']];
        yield 'https on host outside the allowlist' => ['https://attacker.example.com/callback'];
        yield 'https on subdomain of an allowed host' => ['https://evil.claude.ai/callback'];
        yield 'https on allowed host used as subdomain' => ['https://claude.ai.evil.example.com/callback'];
        yield 'https with allowed host as userinfo' => ['https://claude.ai@evil.example.com/callback'];
        yield 'https with foreign host before a backslash' => ['https://evil.example.com\\@claude.ai/callback'];
        yield 'https with foreign host before a backslash and a path' => ['https://evil.example.com\\path@claude.ai/callback'];
        yield 'https with backslash in path' => ['https://claude.ai/call\\back'];
        yield 'https with userinfo on an allowed host' => ['https://user:secret@claude.ai/callback'];
        yield 'https with encoded slash as userinfo on an allowed host' => ['https://evil.example.com%2F@claude.ai/callback'];
        yield 'http with foreign host before a backslash' => ['http://evil.example.com\\@localhost/callback'];
        yield 'http with userinfo on loopback' => ['http://user@127.0.0.1:33418/callback'];
        yield 'ftp' => ['ftp://evil.example.com/callback'];
        yield 'browser scheme wrapping an https url' => ['microsoft-edge:https://attacker.example.com/callback'];
        yield 'browser scheme with a foreign host' => ['googlechromes://attacker.example.com/callback'];
        yield 'private use scheme outside the allowlist' => ['vscode://vscode.dev/redirect'];
        yield 'reverse domain scheme outside the allowlist' => ['com.attacker.app:/oauth2redirect'];
        yield 'allowed scheme used as a prefix' => ['cursor-https://attacker.example.com/callback'];
    }

    #[DataProvider('provideValidRedirectUris')]
    public function testAcceptsValidRedirectUri(string $redirectUri): void
    {
        self::assertTrue(self::validator()->isValid($redirectUri));
    }

    /** @return iterable<string, array{string}> */
    public static function provideValidRedirectUris(): iterable
    {
        yield 'https' => ['https://claude.ai/api/mcp/auth_callback'];
        yield 'https uppercase' => ['HTTPS://CLIENT.EXAMPLE.COM/callback'];
        yield 'https with port' => ['https://client.example.com:8443/callback'];
        yield 'https with query' => ['https://client.example.com/callback?tenant=1&mode=x'];
        yield 'http on 127.0.0.1' => ['http://127.0.0.1:33418/callback'];
        yield 'http on 127.0.0.1 without port' => ['http://127.0.0.1/callback'];
        yield 'http on localhost' => ['http://localhost:6274/oauth/callback'];
        yield 'http on uppercase localhost' => ['http://LOCALHOST:6274/oauth/callback'];
        yield 'http on ipv6 loopback' => ['http://[::1]:8080/callback'];
        yield 'private use scheme' => ['cursor://anysphere.cursor-retrieval/oauth/user-sylius/callback'];
        yield 'private use scheme uppercase' => ['CURSOR://anysphere.cursor-retrieval/oauth/user-sylius/callback'];
        yield 'reverse domain scheme' => ['com.example.app:/oauth2redirect'];
    }

    public function testAllowedHostsAreCaseInsensitive(): void
    {
        self::assertTrue((new RedirectUriValidator(['Client.Example.COM']))->isValid('https://client.example.com/callback'));
    }

    public function testIgnoresBlankAllowedHostsAndSurroundingWhitespace(): void
    {
        $validator = new RedirectUriValidator([' client.example.com ', '']);

        self::assertTrue($validator->isValid('https://client.example.com/callback'));
        self::assertFalse($validator->isValid('https://attacker.example.com/callback'));
    }

    public function testAllowedSchemesAreCaseInsensitive(): void
    {
        self::assertTrue((new RedirectUriValidator([], ['Cursor']))->isValid('cursor://anysphere.cursor-retrieval/callback'));
    }

    public function testIgnoresBlankAllowedSchemesAndSurroundingWhitespace(): void
    {
        $validator = new RedirectUriValidator([], [' cursor ', '']);

        self::assertTrue($validator->isValid('cursor://anysphere.cursor-retrieval/callback'));
        self::assertFalse($validator->isValid('googlechromes://attacker.example.com/callback'));
    }

    public function testRejectsEveryPrivateUseSchemeWhenNoneIsAllowed(): void
    {
        self::assertFalse((new RedirectUriValidator(['claude.ai'], []))->isValid('cursor://anysphere.cursor-retrieval/callback'));
    }

    #[DataProvider('provideSchemesThatCannotBeAllowed')]
    public function testAllowlistCannotEnableADangerousOrWebScheme(string $scheme, string $redirectUri): void
    {
        self::assertFalse((new RedirectUriValidator(['claude.ai'], [$scheme]))->isValid($redirectUri));
    }

    /** @return iterable<string, array{string, string}> */
    public static function provideSchemesThatCannotBeAllowed(): iterable
    {
        yield 'javascript' => ['javascript', 'javascript:alert(document.domain)//'];
        yield 'data' => ['data', 'data:text/html,<script>alert(1)</script>'];
        yield 'https on a foreign host' => ['https', 'https://attacker.example.com/callback'];
        yield 'http on a public host' => ['http', 'http://attacker.example.com/callback'];
    }

    private static function validator(): RedirectUriValidator
    {
        return new RedirectUriValidator(['claude.ai', 'client.example.com'], ['cursor', 'com.example.app']);
    }
}
