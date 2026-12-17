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

namespace Tests\Sylius\AdminMcpServerPlugin\Functional\OAuth;

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Sylius\AdminMcpServerPlugin\Entity\OAuth\OAuthClient;
use Sylius\AdminMcpServerPlugin\Security\AdminUserRole;
use Sylius\Component\Core\Model\AdminUserInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class RedirectUriSecurityTest extends WebTestCase
{
    private const CODE_CHALLENGE = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';

    private const JAVASCRIPT_URI = 'javascript:alert(document.domain)//';

    private const CALLBACK_URI = 'https://client.example.com/callback';

    private const DISALLOWED_HOST_URI = 'https://attacker.example.com/callback';

    private const BROWSER_SCHEME_URI = 'googlechromes://attacker.example.com/callback';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->purgeDatabase();
    }

    #[DataProvider('provideDangerousRedirectUris')]
    public function testRegistrationRejectsDangerousRedirectUri(mixed $redirectUri): void
    {
        $this->register(['redirect_uris' => [$redirectUri]]);

        self::assertResponseStatusCodeSame(400);
        self::assertSame('invalid_redirect_uri', $this->jsonResponse()['error']);
        self::assertSame(0, (int) $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM sylius_admin_mcp_oauth_clients'));
    }

    /** @return iterable<string, array{mixed}> */
    public static function provideDangerousRedirectUris(): iterable
    {
        yield 'javascript' => [self::JAVASCRIPT_URI];
        yield 'javascript uppercase' => ['JavaScript:alert(1)//'];
        yield 'javascript with leading whitespace' => [' javascript:alert(1)//'];
        yield 'javascript with tab inside scheme' => ["java\tscript:alert(1)//"];
        yield 'data' => ['data:text/html,<script>alert(1)</script>'];
        yield 'vbscript' => ['vbscript:msgbox(1)'];
        yield 'file' => ['file:///etc/passwd'];
        yield 'blob' => ['blob:https://example.com/uuid'];
        yield 'about' => ['about:blank'];
        yield 'relative' => ['x'];
        yield 'scheme relative' => ['//evil.example.com/callback'];
        yield 'http on public host' => ['http://evil.example.com/callback'];
        yield 'http on loopback lookalike' => ['http://127.0.0.1.evil.example.com/callback'];
        yield 'https without host' => ['https:/callback'];
        yield 'fragment' => ['https://client.example.com/callback#fragment'];
        yield 'https on host outside the allowlist' => [self::DISALLOWED_HOST_URI];
        yield 'https with foreign host before a backslash' => ['https://attacker.example.com\\@claude.ai/callback'];
        yield 'https with userinfo on an allowed host' => ['https://attacker.example.com@claude.ai/callback'];
        yield 'browser scheme wrapping an https url' => ['microsoft-edge:https://attacker.example.com/callback'];
        yield 'browser scheme with a foreign host' => [self::BROWSER_SCHEME_URI];
        yield 'private use scheme outside the allowlist' => ['vscode://vscode.dev/redirect'];
        yield 'not a string' => [123];
        yield 'empty string' => [''];
    }

    #[DataProvider('provideLegitimateRedirectUris')]
    public function testRegistrationAcceptsLegitimateRedirectUri(string $redirectUri): void
    {
        $this->register(['redirect_uris' => [$redirectUri]]);

        self::assertResponseStatusCodeSame(201);
        self::assertSame([$redirectUri], $this->jsonResponse()['redirect_uris']);
    }

    /** @return iterable<string, array{string}> */
    public static function provideLegitimateRedirectUris(): iterable
    {
        yield 'https' => ['https://claude.ai/api/mcp/auth_callback'];
        yield 'https with query' => ['https://client.example.com/callback?tenant=1'];
        yield 'http on 127.0.0.1' => ['http://127.0.0.1:33418/callback'];
        yield 'http on localhost' => ['http://localhost:6274/oauth/callback'];
        yield 'http on ipv6 loopback' => ['http://[::1]:8080/callback'];
        yield 'private use scheme' => ['cursor://anysphere.cursor-retrieval/oauth/user-sylius/callback'];
        yield 'reverse domain scheme' => ['com.example.app:/oauth2redirect'];
    }

    public function testRegistrationRejectsWhenAnyRedirectUriIsDangerous(): void
    {
        $this->register([
            'redirect_uris' => [self::CALLBACK_URI, self::JAVASCRIPT_URI],
        ]);

        self::assertResponseStatusCodeSame(400);
        self::assertSame('invalid_redirect_uri', $this->jsonResponse()['error']);
    }

    /** @param list<string> $roles */
    #[DataProvider('provideRejectedStoredClients')]
    public function testAuthorizeRejectsStoredClientWithRejectedRedirectUri(string $redirectUri, array $roles): void
    {
        $oauthClient = $this->storeClient($redirectUri);
        $this->client->loginUser($this->createAdmin($roles), 'admin');

        $this->client->request('GET', $this->authorizeUrl($oauthClient));

        $this->assertRejectedWithout($redirectUri);
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function provideRejectedStoredClients(): iterable
    {
        foreach (self::provideRejectedStoredRedirectUris() as $uriName => [$redirectUri]) {
            yield $uriName . ', admin without api access' => [$redirectUri, [AdminUserRole::ADMINISTRATION_ACCESS]];
            yield $uriName . ', admin with api access' => [$redirectUri, [AdminUserRole::ADMINISTRATION_ACCESS, AdminUserRole::API_ACCESS]];
        }
    }

    /** @return iterable<string, array{string}> */
    public static function provideRejectedStoredRedirectUris(): iterable
    {
        yield 'javascript' => [self::JAVASCRIPT_URI];
        yield 'https on host outside the allowlist' => [self::DISALLOWED_HOST_URI];
        yield 'scheme outside the allowlist' => [self::BROWSER_SCHEME_URI];
    }

    public function testConsentRejectsStoredClientWithJavascriptUri(): void
    {
        $oauthClient = $this->storeClient(self::JAVASCRIPT_URI);
        $this->openConsentPage($this->storeClient(self::CALLBACK_URI));

        $this->client->request('POST', '/admin/mcp/oauth/authorize', [
            '_csrf_token' => (string) $this->client->getCrawler()->filter('input[name="_csrf_token"]')->attr('value'),
            'approve' => '1',
            'response_type' => 'code',
            'client_id' => $oauthClient->getClientId(),
            'redirect_uri' => self::JAVASCRIPT_URI,
            'state' => 'x',
            'code_challenge' => self::CODE_CHALLENGE,
            'code_challenge_method' => 'S256',
        ]);

        $this->assertRejectedWithout(self::JAVASCRIPT_URI);
    }

    #[DataProvider('provideRejectedStoredRedirectUris')]
    public function testTokenEndpointRejectsStoredClientWithRejectedRedirectUri(string $redirectUri): void
    {
        $oauthClient = $this->storeClient($redirectUri);

        $this->client->request('POST', '/mcp/admin/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $oauthClient->getClientId(),
            'code' => 'irrelevant',
            'redirect_uri' => $redirectUri,
            'code_verifier' => str_repeat('a', 43),
        ]);

        self::assertResponseStatusCodeSame(401);
        self::assertSame('invalid_client', $this->jsonResponse()['error']);
    }

    public function testDeniedConsentPageEscapesClientName(): void
    {
        $this->openConsentPage($this->storeClient(self::CALLBACK_URI, '<img src=x onerror=alert(1)>'));

        $this->client->submitForm('Deny');

        $content = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('<img src=x onerror=alert(1)>', $content);
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $content);
    }

    public function testConsentPageShowsWhereTheAuthorizationCodeWillBeSent(): void
    {
        $this->openConsentPage($this->storeClient(self::CALLBACK_URI));

        self::assertStringContainsString(self::CALLBACK_URI, $this->client->getCrawler()->filter('.card-body')->text());
    }

    public function testConsentPageShowsTheRegisteredRedirectUriWhenTheRequestOmitsIt(): void
    {
        $this->openConsentPage($this->storeClient(self::CALLBACK_URI), false);

        self::assertStringContainsString(self::CALLBACK_URI, $this->client->getCrawler()->filter('.card-body')->text());

        $this->client->submitForm('Allow');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('https:\/\/client.example.com\/callback?code=', (string) $this->client->getResponse()->getContent());
    }

    public function testAdminWithoutApiAccessIsSentBackToTheRegisteredRedirectUriWhenTheRequestOmitsIt(): void
    {
        $oauthClient = $this->storeClient(self::CALLBACK_URI);
        $this->client->loginUser($this->createAdmin([AdminUserRole::ADMINISTRATION_ACCESS]), 'admin');

        $this->client->request('GET', $this->authorizeUrl($oauthClient, false));

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('https:\/\/client.example.com\/callback?error=access_denied', (string) $this->client->getResponse()->getContent());
    }

    public function testAnonymousClientCannotObtainAnAdminTokenThroughAForeignRedirectUri(): void
    {
        self::assertNull($this->obtainAccessTokenThroughForeignRedirectUri());
    }

    public function testLegitimateClientIsRedirectedAfterApproval(): void
    {
        $this->openConsentPage($this->storeClient(self::CALLBACK_URI));

        $this->client->submitForm('Allow');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('https:\/\/client.example.com\/callback?code=', (string) $this->client->getResponse()->getContent());
    }

    private function obtainAccessTokenThroughForeignRedirectUri(): ?string
    {
        $this->register(['client_name' => 'Claude', 'redirect_uris' => [self::DISALLOWED_HOST_URI]]);
        if (201 !== $this->client->getResponse()->getStatusCode()) {
            return null;
        }

        $clientId = (string) $this->jsonResponse()['client_id'];
        $verifier = bin2hex(random_bytes(32));
        $codeChallenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        $this->client->loginUser($this->createAdmin([AdminUserRole::ADMINISTRATION_ACCESS, AdminUserRole::API_ACCESS]), 'admin');
        $this->client->request('GET', '/admin/mcp/oauth/authorize?' . http_build_query([
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => self::DISALLOWED_HOST_URI,
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => 'S256',
            'state' => 'x',
        ]));
        if (!$this->client->getResponse()->isSuccessful()) {
            return null;
        }

        $this->client->submitForm('Allow');
        $content = (string) $this->client->getResponse()->getContent();
        if (1 !== preg_match('#\?code=([^&"\\\\]+)#', $content, $matches)) {
            return null;
        }

        $this->client->request('POST', '/mcp/admin/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'code' => urldecode($matches[1]),
            'redirect_uri' => self::DISALLOWED_HOST_URI,
            'code_verifier' => $verifier,
        ]);
        if (!$this->client->getResponse()->isSuccessful()) {
            return null;
        }

        $accessToken = $this->jsonResponse()['access_token'] ?? null;

        return \is_string($accessToken) ? $accessToken : null;
    }

    /** @param array<string, mixed> $payload */
    private function register(array $payload): void
    {
        $this->client->request(
            'POST',
            '/mcp/admin/oauth/register',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode($payload, \JSON_THROW_ON_ERROR),
        );
    }

    /** @return array<string, mixed> */
    private function jsonResponse(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    private function storeClient(string $redirectUri, string $clientName = 'Claude'): OAuthClient
    {
        $oauthClient = OAuthClient::register(
            redirectUris: [$redirectUri],
            clientName: $clientName,
            tokenEndpointAuthMethod: 'none',
        );

        $this->entityManager()->persist($oauthClient);
        $this->entityManager()->flush();

        return $oauthClient;
    }

    /** @param list<string> $roles */
    private function createAdmin(array $roles): AdminUserInterface
    {
        /** @var AdminUserInterface $admin */
        $admin = self::getContainer()->get('sylius.factory.admin_user')->createNew();
        $admin->setEmail('admin@example.com');
        $admin->setUsername('admin');
        $admin->setPassword('irrelevant');
        $admin->setLocaleCode('en_US');
        $admin->setEnabled(true);
        foreach ($roles as $role) {
            $admin->addRole($role);
        }

        self::getContainer()->get('sylius.manager.admin_user')->persist($admin);
        self::getContainer()->get('sylius.manager.admin_user')->flush();

        return $admin;
    }

    private function openConsentPage(OAuthClient $oauthClient, bool $withRedirectUri = true): void
    {
        $this->client->loginUser($this->createAdmin([AdminUserRole::ADMINISTRATION_ACCESS, AdminUserRole::API_ACCESS]), 'admin');
        $this->client->request('GET', $this->authorizeUrl($oauthClient, $withRedirectUri));
        self::assertResponseIsSuccessful();
    }

    private function assertRejectedWithout(string $redirectUri): void
    {
        self::assertResponseStatusCodeSame(400);
        self::assertStringNotContainsString($redirectUri, (string) $this->client->getResponse()->getContent());
    }

    private function authorizeUrl(OAuthClient $oauthClient, bool $withRedirectUri = true): string
    {
        return '/admin/mcp/oauth/authorize?' . http_build_query([
            'response_type' => 'code',
            'client_id' => $oauthClient->getClientId(),
            'redirect_uri' => $withRedirectUri ? $oauthClient->getRedirectUri()[0] : null,
            'code_challenge' => self::CODE_CHALLENGE,
            'code_challenge_method' => 'S256',
            'state' => 'x',
        ]);
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get('doctrine.orm.entity_manager');
    }

    private function purgeDatabase(): void
    {
        $connection = $this->entityManager()->getConnection();
        foreach ([
            'sylius_admin_mcp_oauth_authorization_codes',
            'sylius_admin_mcp_oauth_refresh_tokens',
            'sylius_admin_mcp_oauth_clients',
            'sylius_avatar_image',
            'sylius_admin_user',
        ] as $table) {
            $connection->executeStatement(sprintf('DELETE FROM %s', $table));
        }
    }
}
