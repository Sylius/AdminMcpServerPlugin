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

namespace Tests\Sylius\AdminMcpServerPlugin\Unit\Api;

use PHPUnit\Framework\TestCase;
use Sylius\AdminMcpServerPlugin\Api\ApiClientInterface;
use Sylius\AdminMcpServerPlugin\Api\SelectAttributeValueKeysApiClient;

final class SelectAttributeValueKeysApiClientTest extends TestCase
{
    private const COLOR = '/api/v2/admin/product-attributes/color';

    private const MATERIAL = '/api/v2/admin/product-attributes/material';

    private const CONTENT = '/api/v2/admin/product-attributes/content';

    private RecordingApiClient $inner;

    private SelectAttributeValueKeysApiClient $client;

    protected function setUp(): void
    {
        $this->inner = new RecordingApiClient([
            'product-attributes/color' => [
                'code' => 'color',
                'type' => 'select',
                'configuration' => [
                    'multiple' => true,
                    'choices' => [
                        'black' => ['fr_FR' => 'Noir', 'en_US' => 'Black'],
                        'red' => ['fr_FR' => 'Rouge', 'en_US' => 'Red'],
                    ],
                ],
            ],
            'product-attributes/content' => [
                'code' => 'content',
                'type' => 'select',
                'configuration' => [
                    'choices' => [
                        'present' => ['en_US' => 'Gift', 'de_DE' => 'Geschenk'],
                        'poison' => ['en_US' => 'Poison', 'de_DE' => 'Gift'],
                    ],
                ],
            ],
            'product-attributes/material' => ['code' => 'material', 'type' => 'text', 'configuration' => []],
        ]);
        $this->client = new SelectAttributeValueKeysApiClient($this->inner);
    }

    public function testMapsSelectLabelsOfAnyLocaleToChoiceKeys(): void
    {
        $this->client->put('products/TSHIRT-BLACK', [
            'attributes' => [
                ['@id' => '/api/v2/admin/product-attribute-values/1', 'attribute' => self::COLOR, 'localeCode' => 'fr_FR', 'value' => ['Red', 'black', 'Noir', 'Unknown']],
            ],
        ]);

        self::assertSame(
            [['@id' => '/api/v2/admin/product-attribute-values/1', 'attribute' => self::COLOR, 'localeCode' => 'fr_FR', 'value' => ['red', 'black', 'black', 'Unknown']]],
            $this->inner->writes[0]['attributes'],
        );
    }

    public function testPrefersTheLabelOfTheValueLocaleWhenLabelsAreAmbiguous(): void
    {
        $this->client->put('products/BOX', [
            'attributes' => [
                ['attribute' => self::CONTENT, 'localeCode' => 'de_DE', 'value' => ['Gift']],
                ['attribute' => self::CONTENT, 'localeCode' => 'en_US', 'value' => ['Gift']],
                ['attribute' => self::CONTENT, 'localeCode' => 'fr_FR', 'value' => ['Geschenk']],
            ],
        ]);

        self::assertSame(['poison'], $this->inner->writes[0]['attributes'][0]['value']);
        self::assertSame(['present'], $this->inner->writes[0]['attributes'][1]['value']);
        self::assertSame(['present'], $this->inner->writes[0]['attributes'][2]['value']);
    }

    public function testLeavesValuesWithoutAnAttributeUntouched(): void
    {
        $this->client->put('products/TSHIRT-BLACK', ['attributes' => [['localeCode' => 'en_US', 'value' => ['Red']]]]);

        self::assertSame(['Red'], $this->inner->writes[0]['attributes'][0]['value']);
        self::assertSame([], $this->inner->reads);
    }

    public function testMapsSelectLabelsWhenCreatingProducts(): void
    {
        $this->client->post('products', ['code' => 'TSHIRT-RED', 'attributes' => [['attribute' => self::COLOR, 'localeCode' => 'en_US', 'value' => ['Red']]]]);

        self::assertSame(['red'], $this->inner->writes[0]['attributes'][0]['value']);
    }

    public function testFetchesEachAttributeDefinitionOnceAndLeavesOtherTypesUntouched(): void
    {
        $this->client->put('products/TSHIRT-BLACK', [
            'attributes' => [
                ['attribute' => self::COLOR, 'localeCode' => 'en_US', 'value' => ['Red']],
                ['attribute' => self::COLOR, 'localeCode' => 'fr_FR', 'value' => ['Noir']],
                ['attribute' => self::MATERIAL, 'localeCode' => 'en_US', 'value' => ['Noir']],
                ['attribute' => self::MATERIAL, 'localeCode' => 'fr_FR', 'value' => 'Noir'],
            ],
        ]);

        self::assertSame(['product-attributes/color', 'product-attributes/material'], $this->inner->reads);
        self::assertSame(['Noir'], $this->inner->writes[0]['attributes'][2]['value']);
        self::assertSame('Noir', $this->inner->writes[0]['attributes'][3]['value']);
    }

    public function testLeavesAttributeValueIrisUntouched(): void
    {
        $body = ['attributes' => ['/api/v2/admin/product-attribute-values/1', ['attribute' => self::COLOR, 'localeCode' => 'en_US', 'value' => ['Red']]]];

        $this->client->put('products/TSHIRT-BLACK', $body);

        self::assertSame('/api/v2/admin/product-attribute-values/1', $this->inner->writes[0]['attributes'][0]);
        self::assertSame(['red'], $this->inner->writes[0]['attributes'][1]['value']);
    }

    public function testLeavesOtherResourcesAndBodiesWithoutAttributesUntouched(): void
    {
        $attributes = ['attributes' => [['attribute' => self::COLOR, 'localeCode' => 'en_US', 'value' => ['Red']]]];

        $this->client->put('product-variants/TSHIRT-BLACK-S', $attributes);
        $this->client->put('products/TSHIRT-BLACK', ['enabled' => false]);

        self::assertSame([$attributes, ['enabled' => false]], $this->inner->writes);
        self::assertSame([], $this->inner->reads);
    }
}

final class RecordingApiClient implements ApiClientInterface
{
    /** @var list<string> */
    public array $reads = [];

    /** @var list<array<string, mixed>> */
    public array $writes = [];

    /**
     * @param array<string, array<string, mixed>> $responses
     */
    public function __construct(private readonly array $responses)
    {
    }

    public function get(string $path, array $query = []): string
    {
        $this->reads[] = $path;

        return (string) json_encode($this->responses[$path] ?? throw new \LogicException(sprintf('Unexpected GET %s', $path)));
    }

    public function post(string $path, array $body = []): string
    {
        $this->writes[] = $body;

        return '{}';
    }

    public function put(string $path, array $body = []): string
    {
        $this->writes[] = $body;

        return '{}';
    }

    public function patch(string $path, array $body = []): string
    {
        throw new \LogicException('Unexpected PATCH');
    }

    public function delete(string $path): string
    {
        throw new \LogicException('Unexpected DELETE');
    }
}
