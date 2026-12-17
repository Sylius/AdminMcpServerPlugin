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

namespace Tests\Sylius\AdminMcpServerPlugin\Functional\Tool\ProductAttribute;

use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Mcp\Exception\ToolCallException;
use Sylius\AdminMcpServerPlugin\Api\ApiClientInterface;
use Sylius\AdminMcpServerPlugin\Api\SelectAttributeValueKeysApiClient;
use Sylius\AdminMcpServerPlugin\Tool\Product\Show;
use Sylius\AdminMcpServerPlugin\Tool\Product\Update;
use Sylius\AdminMcpServerPlugin\Tool\ProductAttribute\RemoveValue;
use Sylius\AdminMcpServerPlugin\Tool\ProductAttribute\SetValue;
use Sylius\Component\Core\Model\AdminUserInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Tests\Sylius\AdminMcpServerPlugin\Functional\FunctionalTestCase;

final class SelectAttributeValueKeysTest extends FunctionalTestCase
{
    private const PRODUCT_CODE = 'TSHIRT_BLACK';

    private const COLOR_CODE = 'color';

    private const MATERIAL_CODE = 'material';

    private AdminUserInterface $adminUser;

    protected function setUp(): void
    {
        parent::setUp();

        $fixtures = $this->loadFixturesFromFiles([
            'channel.yaml',
            'authentication.yaml',
            'product_with_select_attribute.yaml',
        ]);

        self::assertInstanceOf(AdminUserInterface::class, $fixtures['admin']);

        $this->adminUser = $fixtures['admin'];
    }

    public function testSetProductAttributeValueKeepsSelectChoiceKeys(): void
    {
        (new SetValue($this->apiClient()))(self::PRODUCT_CODE, self::MATERIAL_CODE, '100 % Baumwolle', 'de_DE');

        self::assertSame(['black'], $this->storedValue(self::COLOR_CODE, 'en_US'));
        self::assertSame('100 % Baumwolle', $this->storedValue(self::MATERIAL_CODE, 'de_DE'));
        self::assertSame('Cotton', $this->storedValue(self::MATERIAL_CODE, 'en_US'));

        $this->client()->request('GET', '/en_US/products/black-t-shirt');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Black');
    }

    public function testUpdateProductWithoutAttributesKeepsThem(): void
    {
        (new Update($this->apiClient()))(self::PRODUCT_CODE, '{"enabled": false}');

        self::assertSame(['black'], $this->storedValue(self::COLOR_CODE, 'en_US'));
        self::assertSame('Cotton', $this->storedValue(self::MATERIAL_CODE, 'en_US'));
    }

    public function testUpdateProductResendingAttributesFromGetProductKeepsSelectChoiceKeys(): void
    {
        $product = (new Show($this->apiClient()))(self::PRODUCT_CODE);

        (new Update($this->apiClient()))(self::PRODUCT_CODE, $product);

        self::assertSame(['black'], $this->storedValue(self::COLOR_CODE, 'en_US'));
        self::assertSame('Cotton', $this->storedValue(self::MATERIAL_CODE, 'en_US'));
    }

    public function testRemoveProductAttributeValueKeepsSelectChoiceKeys(): void
    {
        (new RemoveValue($this->apiClient()))(self::PRODUCT_CODE, self::MATERIAL_CODE, 'en_US');

        self::assertSame(['black'], $this->storedValue(self::COLOR_CODE, 'en_US'));
        self::assertFalse($this->storedValue(self::MATERIAL_CODE, 'en_US'));
    }

    private function apiClient(): ApiClientInterface
    {
        $jwtManager = self::getContainer()->get('lexik_jwt_authentication.jwt_manager');
        self::assertInstanceOf(JWTTokenManagerInterface::class, $jwtManager);

        $token = $jwtManager->create($this->adminUser);

        return new SelectAttributeValueKeysApiClient(new KernelBrowserApiClient($this->client(), $token));
    }

    private function client(): KernelBrowser
    {
        self::assertNotNull($this->client);

        return $this->client;
    }

    private function storedValue(string $attributeCode, string $localeCode): mixed
    {
        $row = $this->entityManager()->getConnection()->fetchAssociative(
            'SELECT v.json_value, v.text_value FROM sylius_product_attribute_value v
                JOIN sylius_product_attribute a ON a.id = v.attribute_id
                JOIN sylius_product p ON p.id = v.product_id
                WHERE a.code = :attribute AND p.code = :product AND v.locale_code = :locale',
            ['attribute' => $attributeCode, 'product' => self::PRODUCT_CODE, 'locale' => $localeCode],
        );

        if (false === $row) {
            return false;
        }

        return null !== $row['json_value'] ? json_decode((string) $row['json_value'], true) : $row['text_value'];
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }
}

final readonly class KernelBrowserApiClient implements ApiClientInterface
{
    public function __construct(private KernelBrowser $client, private string $token)
    {
    }

    public function get(string $path, array $query = []): string
    {
        return $this->request('GET', $path . ([] !== $query ? '?' . http_build_query($query) : ''));
    }

    public function post(string $path, array $body = []): string
    {
        return $this->request('POST', $path, $body);
    }

    public function put(string $path, array $body = []): string
    {
        return $this->request('PUT', $path, $body);
    }

    public function patch(string $path, array $body = []): string
    {
        throw new \LogicException('Unexpected PATCH');
    }

    public function delete(string $path): string
    {
        throw new \LogicException('Unexpected DELETE');
    }

    /**
     * @param array<string, mixed>|null $body
     */
    private function request(string $method, string $path, ?array $body = null): string
    {
        $this->client->request(
            $method,
            '/api/v2/admin/' . $path,
            server: [
                'HTTP_AUTHORIZATION' => 'Bearer ' . $this->token,
                'HTTP_ACCEPT' => 'application/ld+json',
                'CONTENT_TYPE' => 'application/ld+json',
            ],
            content: null !== $body ? json_encode($body, \JSON_THROW_ON_ERROR) : null,
        );

        $response = $this->client->getResponse();
        $content = (string) $response->getContent();

        if ($response->getStatusCode() >= 400) {
            throw new ToolCallException($content);
        }

        return $content;
    }
}
