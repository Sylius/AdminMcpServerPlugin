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

namespace Tests\Sylius\AdminMcpServerPlugin\Functional\Controller\OAuth;

use Doctrine\ORM\EntityManagerInterface;
use Sylius\Component\Core\Model\AdminUser;
use Sylius\Component\Core\Model\AdminUserInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

final class OAuthFlowTest extends WebTestCase
{
    private const REDIRECT_URI = 'https://client.test/callback';

    private KernelBrowser $client;

    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        $this->entityManager = $entityManager;
    }

    public function testAuthorizationCodeFlowWithPkceIssuesUsableAccessToken(): void
    {
        $registration = $this->registerClient('client_secret_post');
        $admin = $this->createAdminUser(['ROLE_ADMINISTRATION_ACCESS', 'ROLE_API_ACCESS']);
        $this->client->loginUser($admin, 'admin');

        $codeVerifier = 'verifier-' . bin2hex(random_bytes(32));
        $authorizationCode = $this->approveConsent($registration['client_id'], $this->codeChallengeFor($codeVerifier));

        $token = $this->requestAccessToken([
            'grant_type' => 'authorization_code',
            'client_id' => $registration['client_id'],
            'client_secret' => (string) $registration['client_secret'],
            'redirect_uri' => self::REDIRECT_URI,
            'code_verifier' => $codeVerifier,
            'code' => $authorizationCode,
        ]);

        self::assertSame(Response::HTTP_OK, $token['status'], $token['body']);
        self::assertSame('Bearer', $token['payload']['token_type'] ?? null);
        self::assertNotEmpty($token['payload']['access_token'] ?? null);
        self::assertNotEmpty($token['payload']['refresh_token'] ?? null);

        // The issued token must carry a real MCP session: initialize, then list the tools.
        $accessToken = (string) $token['payload']['access_token'];

        $initialize = $this->callMcp($accessToken, [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-06-18',
                'capabilities' => new \stdClass(),
                'clientInfo' => ['name' => 'functional-test', 'version' => '1.0'],
            ],
        ]);

        self::assertSame(Response::HTTP_OK, $initialize['status'], $initialize['body']);
        self::assertSame('Sylius Admin MCP Server', $initialize['payload']['result']['serverInfo']['name'] ?? null);
        self::assertNotNull($initialize['session_id'], 'The MCP server did not open a session for the bearer token.');

        $tools = $this->callMcp(
            $accessToken,
            ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'],
            $initialize['session_id'],
        );

        self::assertSame(Response::HTTP_OK, $tools['status'], $tools['body']);
        self::assertNotEmpty($tools['payload']['result']['tools'] ?? [], 'No MCP tools were exposed to the authenticated client.');
    }

    public function testAccessTokenIsRefreshable(): void
    {
        $registration = $this->registerClient('client_secret_post');
        $admin = $this->createAdminUser(['ROLE_ADMINISTRATION_ACCESS', 'ROLE_API_ACCESS']);
        $this->client->loginUser($admin, 'admin');

        $codeVerifier = 'verifier-' . bin2hex(random_bytes(32));
        $authorizationCode = $this->approveConsent($registration['client_id'], $this->codeChallengeFor($codeVerifier));

        $token = $this->requestAccessToken([
            'grant_type' => 'authorization_code',
            'client_id' => $registration['client_id'],
            'client_secret' => (string) $registration['client_secret'],
            'redirect_uri' => self::REDIRECT_URI,
            'code_verifier' => $codeVerifier,
            'code' => $authorizationCode,
        ]);
        self::assertSame(Response::HTTP_OK, $token['status'], $token['body']);

        $refreshed = $this->requestAccessToken([
            'grant_type' => 'refresh_token',
            'client_id' => $registration['client_id'],
            'client_secret' => (string) $registration['client_secret'],
            'refresh_token' => (string) $token['payload']['refresh_token'],
        ]);

        self::assertSame(Response::HTTP_OK, $refreshed['status'], $refreshed['body']);
        self::assertNotEmpty($refreshed['payload']['access_token'] ?? null);
    }

    public function testTokenRequestIsRejectedWithWrongClientSecret(): void
    {
        $registration = $this->registerClient('client_secret_post');
        $admin = $this->createAdminUser(['ROLE_ADMINISTRATION_ACCESS', 'ROLE_API_ACCESS']);
        $this->client->loginUser($admin, 'admin');

        $codeVerifier = 'verifier-' . bin2hex(random_bytes(32));
        $authorizationCode = $this->approveConsent($registration['client_id'], $this->codeChallengeFor($codeVerifier));

        $token = $this->requestAccessToken([
            'grant_type' => 'authorization_code',
            'client_id' => $registration['client_id'],
            'client_secret' => 'not-the-right-secret',
            'redirect_uri' => self::REDIRECT_URI,
            'code_verifier' => $codeVerifier,
            'code' => $authorizationCode,
        ]);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $token['status'], $token['body']);
        self::assertSame('invalid_client', $token['payload']['error'] ?? null);
    }

    public function testTokenRequestIsRejectedWithWrongCodeVerifier(): void
    {
        $registration = $this->registerClient('client_secret_post');
        $admin = $this->createAdminUser(['ROLE_ADMINISTRATION_ACCESS', 'ROLE_API_ACCESS']);
        $this->client->loginUser($admin, 'admin');

        $authorizationCode = $this->approveConsent(
            $registration['client_id'],
            $this->codeChallengeFor('verifier-' . bin2hex(random_bytes(32))),
        );

        $token = $this->requestAccessToken([
            'grant_type' => 'authorization_code',
            'client_id' => $registration['client_id'],
            'client_secret' => (string) $registration['client_secret'],
            'redirect_uri' => self::REDIRECT_URI,
            'code_verifier' => 'verifier-' . bin2hex(random_bytes(32)),
            'code' => $authorizationCode,
        ]);

        self::assertSame(Response::HTTP_BAD_REQUEST, $token['status'], $token['body']);
    }

    public function testConsentIsRefusedForAdminWithoutApiAccess(): void
    {
        $registration = $this->registerClient('client_secret_post');
        $admin = $this->createAdminUser(['ROLE_ADMINISTRATION_ACCESS']);
        $this->client->loginUser($admin, 'admin');

        $crawler = $this->client->request('GET', '/admin/mcp/oauth/authorize', [
            'client_id' => $registration['client_id'],
            'response_type' => 'code',
            'redirect_uri' => self::REDIRECT_URI,
            'scope' => 'admin_api',
            'state' => 'state-123',
        ]);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertCount(0, $crawler->filter('form'), 'The consent form must not be shown without API access.');
        self::assertStringContainsString('does not have API access', $crawler->text());
    }

    public function testConsentDeniedByUserDoesNotIssueCode(): void
    {
        $registration = $this->registerClient('client_secret_post');
        $admin = $this->createAdminUser(['ROLE_ADMINISTRATION_ACCESS', 'ROLE_API_ACCESS']);
        $this->client->loginUser($admin, 'admin');

        $crawler = $this->client->request('GET', '/admin/mcp/oauth/authorize', [
            'client_id' => $registration['client_id'],
            'response_type' => 'code',
            'redirect_uri' => self::REDIRECT_URI,
            'scope' => 'admin_api',
            'state' => 'state-123',
        ]);

        $this->client->submit($crawler->filter('button[name="approve"][value="0"]')->form());

        $body = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('?code=', $body);
        self::assertStringContainsString('error=access_denied', $body);
    }

    public function testConsentIsRejectedWithInvalidCsrfToken(): void
    {
        $registration = $this->registerClient('client_secret_post');
        $admin = $this->createAdminUser(['ROLE_ADMINISTRATION_ACCESS', 'ROLE_API_ACCESS']);
        $this->client->loginUser($admin, 'admin');

        $this->client->request('POST', '/admin/mcp/oauth/authorize', [
            '_csrf_token' => 'tampered',
            'approve' => '1',
            'client_id' => $registration['client_id'],
            'response_type' => 'code',
            'redirect_uri' => self::REDIRECT_URI,
            'scope' => 'admin_api',
        ]);

        self::assertSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode());
    }

    public function testAuthorizationRequiresLogin(): void
    {
        $registration = $this->registerClient('none');

        $this->client->request('GET', '/admin/mcp/oauth/authorize', [
            'client_id' => $registration['client_id'],
            'response_type' => 'code',
            'redirect_uri' => self::REDIRECT_URI,
            'state' => 'state-123',
        ]);

        $response = $this->client->getResponse();
        self::assertTrue($response->isRedirect() || $response->getStatusCode() === Response::HTTP_FORBIDDEN);
    }

    public function testRegistrationRejectsInvalidRedirectUri(): void
    {
        $this->client->request('POST', '/mcp/admin/oauth/register', [], [], [
            'CONTENT_TYPE' => 'application/json',
        ], (string) json_encode([
            'client_name' => 'Client',
            'redirect_uris' => ['not-a-url'],
        ]));

        $response = $this->client->getResponse();
        $payload = json_decode((string) $response->getContent(), true);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame('invalid_client_metadata', $payload['error'] ?? null);
        self::assertStringContainsString('redirect_uris must be valid URLs', $payload['error_description'] ?? '');
    }

    public function testMcpEndpointRejectsRequestWithoutBearerToken(): void
    {
        $this->client->request('GET', '/mcp/admin');

        $response = $this->client->getResponse();
        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertStringContainsString('Bearer', (string) $response->headers->get('WWW-Authenticate'));
    }

    public function testMcpEndpointRejectsInvalidBearerToken(): void
    {
        $this->client->request('GET', '/mcp/admin', [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer invalid-token',
        ]);

        $response = $this->client->getResponse();
        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertStringContainsString('invalid_token', (string) $response->getContent());
    }

    /** @return array{client_id: string, client_secret: ?string} */
    private function registerClient(string $authMethod): array
    {
        $this->client->request('POST', '/mcp/admin/oauth/register', [], [], [
            'CONTENT_TYPE' => 'application/json',
        ], (string) json_encode([
            'client_name' => 'Functional test client',
            'redirect_uris' => [self::REDIRECT_URI],
            'token_endpoint_auth_method' => $authMethod,
        ]));

        $response = $this->client->getResponse();
        self::assertSame(Response::HTTP_CREATED, $response->getStatusCode(), (string) $response->getContent());

        /** @var array<string, mixed> $payload */
        $payload = json_decode((string) $response->getContent(), true);

        return [
            'client_id' => (string) $payload['client_id'],
            'client_secret' => isset($payload['client_secret']) ? (string) $payload['client_secret'] : null,
        ];
    }

    /**
     * Walks the consent page and submits "Allow", returning the issued authorization code.
     */
    private function approveConsent(string $clientId, string $codeChallenge): string
    {
        $crawler = $this->client->request('GET', '/admin/mcp/oauth/authorize', [
            'client_id' => $clientId,
            'response_type' => 'code',
            'redirect_uri' => self::REDIRECT_URI,
            'scope' => 'admin_api',
            'state' => 'state-123',
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => 'S256',
        ]);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());

        // Submitting the rendered form also carries the CSRF token Twig put in it.
        $this->client->submit($crawler->filter('button[name="approve"][value="1"]')->form());

        $redirectUrl = $this->extractRedirectUrl((string) $this->client->getResponse()->getContent());
        parse_str((string) parse_url($redirectUrl, \PHP_URL_QUERY), $query);

        self::assertSame('state-123', $query['state'] ?? null);
        self::assertArrayHasKey('code', $query, 'The consent page did not hand back an authorization code.');
        self::assertIsString($query['code']);

        return $query['code'];
    }

    /**
     * @param array<string, string> $parameters
     *
     * @return array{status: int, body: string, payload: array<string, mixed>}
     */
    private function requestAccessToken(array $parameters): array
    {
        $this->client->request('POST', '/mcp/admin/oauth/token', $parameters);

        $response = $this->client->getResponse();
        $body = (string) $response->getContent();

        return [
            'status' => $response->getStatusCode(),
            'body' => $body,
            'payload' => (array) json_decode($body, true),
        ];
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array{status: int, body: string, payload: array<string, mixed>, session_id: ?string}
     */
    private function callMcp(string $accessToken, array $payload, ?string $sessionId = null): array
    {
        $server = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json, text/event-stream',
            'HTTP_AUTHORIZATION' => 'Bearer ' . $accessToken,
        ];

        if ($sessionId !== null) {
            $server['HTTP_MCP_SESSION_ID'] = $sessionId;
        }

        $this->client->request('POST', '/mcp/admin', [], [], $server, (string) json_encode($payload));

        $response = $this->client->getResponse();
        $body = (string) $response->getContent();

        return [
            'status' => $response->getStatusCode(),
            'body' => $body,
            'payload' => (array) json_decode($body, true),
            'session_id' => $response->headers->get('Mcp-Session-Id'),
        ];
    }

    /**
     * The success and error pages redirect from JavaScript, so the target lives in a script tag.
     */
    private function extractRedirectUrl(string $html): string
    {
        self::assertSame(1, preg_match('/window\.location\.href = (".*?");/', $html, $matches), $html);

        return (string) json_decode($matches[1]);
    }

    private function codeChallengeFor(string $codeVerifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');
    }

    /** @param list<string> $roles */
    private function createAdminUser(array $roles): AdminUserInterface
    {
        $suffix = bin2hex(random_bytes(8));

        $admin = new AdminUser();
        $admin->setEmail(sprintf('mcp-flow-%s@example.com', $suffix));
        $admin->setUsername(sprintf('mcp-flow-%s', $suffix));
        $admin->setPassword('not-used-the-session-is-forced');
        $admin->setEnabled(true);
        $admin->setLocaleCode('en_US');
        foreach ($roles as $role) {
            $admin->addRole($role);
        }

        $this->entityManager->persist($admin);
        $this->entityManager->flush();

        return $admin;
    }
}
