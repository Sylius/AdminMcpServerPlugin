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

namespace Tests\Sylius\AdminMcpServerPlugin\Integration\Api;

use Sylius\AdminMcpServerPlugin\Api\ApiClientInterface;
use Sylius\AdminMcpServerPlugin\Api\SelectAttributeValueKeysApiClient;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ApiClientServiceTest extends KernelTestCase
{
    public function testApiClientRestoresSelectChoiceKeys(): void
    {
        self::assertInstanceOf(
            SelectAttributeValueKeysApiClient::class,
            self::getContainer()->get('sylius_admin_mcp_server.client.api'),
        );
        self::assertInstanceOf(
            SelectAttributeValueKeysApiClient::class,
            self::getContainer()->get(ApiClientInterface::class),
        );
    }
}
