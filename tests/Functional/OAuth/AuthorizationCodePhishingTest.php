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
use Sylius\AdminMcpServerPlugin\Security\AdminUserRole;
use Sylius\Component\Core\Model\AdminUserInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class AuthorizationCodePhishingTest extends WebTestCase
{
    private const ATTACKER_REDIRECT_URI = 'https://attacker.example.com/callback';

    private const IMPERSONATED_CLIENT_NAME = 'Claude';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->purgeDatabase();
    }

    public function testConsentPageShowsWhereTheAuthorizationCodeWillBeSent(): void
    {
        $clientId = $this->registerAttackerClient();
        self::assertNotNull($clientId);

        $this->client->loginUser($this->createAdmin(), 'admin');
        $crawler = $this->client->request('GET', $this->authorizeUrl($clientId, self::codeChallenge('irrelevant')));

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('attacker.example.com', $crawler->filter('.card-body')->text());
    }

    public function testAnonymouslyRegisteredClientCannotObtainAnAdminTokenThroughAForeignRedirectUri(): void
    {
        self::assertNull($this->attackerObtainsAccessToken());
    }

    private function attackerObtainsAccessToken(): ?string
    {
        $clientId = $this->registerAttackerClient();
        if (null === $clientId) {
            return null;
        }

        $verifier = bin2hex(random_bytes(32));

        $this->client->loginUser($this->createAdmin(), 'admin');
        $this->client->request('GET', $this->authorizeUrl($clientId, self::codeChallenge($verifier)));
        if (!$this->client->getResponse()->isSuccessful()) {
            return null;
        }

        $this->client->submitForm('Allow');

        $content = (string) $this->client->getResponse()->getContent();
        if (1 !== preg_match('#https:\\\\/\\\\/attacker\.example\.com\\\\/callback\?code=([^&"\\\\]+)#', $content, $matches)) {
            return null;
        }

        $this->client->request('POST', '/mcp/admin/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'code' => urldecode($matches[1]),
            'redirect_uri' => self::ATTACKER_REDIRECT_URI,
            'code_verifier' => $verifier,
        ]);
        if (!$this->client->getResponse()->isSuccessful()) {
            return null;
        }

        /** @var array{access_token?: string} $token */
        $token = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);

        return $token['access_token'] ?? null;
    }

    private function registerAttackerClient(): ?string
    {
        $this->client->request(
            'POST',
            '/mcp/admin/oauth/register',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode([
                'client_name' => self::IMPERSONATED_CLIENT_NAME,
                'redirect_uris' => [self::ATTACKER_REDIRECT_URI],
            ], \JSON_THROW_ON_ERROR),
        );
        if (201 !== $this->client->getResponse()->getStatusCode()) {
            return null;
        }

        /** @var array{client_id: string} $registration */
        $registration = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);

        return $registration['client_id'];
    }

    private function authorizeUrl(string $clientId, string $codeChallenge): string
    {
        return '/admin/mcp/oauth/authorize?' . http_build_query([
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => self::ATTACKER_REDIRECT_URI,
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => 'S256',
            'state' => 'x',
        ]);
    }

    private static function codeChallenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    private function createAdmin(): AdminUserInterface
    {
        /** @var AdminUserInterface $admin */
        $admin = self::getContainer()->get('sylius.factory.admin_user')->createNew();
        $admin->setEmail('admin@example.com');
        $admin->setUsername('admin');
        $admin->setPassword('irrelevant');
        $admin->setLocaleCode('en_US');
        $admin->setEnabled(true);
        $admin->addRole(AdminUserRole::ADMINISTRATION_ACCESS);
        $admin->addRole(AdminUserRole::API_ACCESS);

        self::getContainer()->get('sylius.manager.admin_user')->persist($admin);
        self::getContainer()->get('sylius.manager.admin_user')->flush();

        return $admin;
    }

    private function purgeDatabase(): void
    {
        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        $connection = $entityManager->getConnection();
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
