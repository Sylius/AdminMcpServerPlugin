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

namespace Sylius\AdminMcpServerPlugin\Api;

final readonly class SelectAttributeValueKeysApiClient implements ApiClientInterface
{
    private const PRODUCT_PATH_PATTERN = '#^products(/[^/]+)?$#';

    public function __construct(private ApiClientInterface $decorated)
    {
    }

    public function get(string $path, array $query = []): string
    {
        return $this->decorated->get($path, $query);
    }

    public function post(string $path, array $body = []): string
    {
        return $this->decorated->post($path, $this->restoreSelectChoiceKeys($path, $body));
    }

    public function put(string $path, array $body = []): string
    {
        return $this->decorated->put($path, $this->restoreSelectChoiceKeys($path, $body));
    }

    public function patch(string $path, array $body = []): string
    {
        return $this->decorated->patch($path, $body);
    }

    public function delete(string $path): string
    {
        return $this->decorated->delete($path);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function restoreSelectChoiceKeys(string $path, array $body): array
    {
        if (!\is_array($body['attributes'] ?? null) || 1 !== preg_match(self::PRODUCT_PATH_PATTERN, $path)) {
            return $body;
        }

        $choicesByAttribute = [];

        foreach ($body['attributes'] as $index => $attributeValue) {
            if (!\is_array($attributeValue['value'] ?? null) || !\is_string($attributeValue['attribute'] ?? null)) {
                continue;
            }

            $attributeCode = basename($attributeValue['attribute']);
            $choices = $choicesByAttribute[$attributeCode] ??= $this->getChoices($attributeCode);
            $localeCode = \is_string($attributeValue['localeCode'] ?? null) ? $attributeValue['localeCode'] : null;

            $body['attributes'][$index]['value'] = array_map(
                fn (mixed $value): mixed => \is_string($value) ? $this->resolveChoiceKey($choices, $value, $localeCode) : $value,
                $attributeValue['value'],
            );
        }

        return $body;
    }

    /**
     * @param array<string, array<string, string>> $choices
     */
    private function resolveChoiceKey(array $choices, string $value, ?string $localeCode): string
    {
        if (isset($choices[$value])) {
            return $value;
        }

        if (null !== $localeCode) {
            foreach ($choices as $key => $labels) {
                if (($labels[$localeCode] ?? null) === $value) {
                    return (string) $key;
                }
            }
        }

        foreach ($choices as $key => $labels) {
            if (\in_array($value, $labels, true)) {
                return (string) $key;
            }
        }

        return $value;
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function getChoices(string $attributeCode): array
    {
        $definition = json_decode($this->decorated->get(sprintf('product-attributes/%s', $attributeCode)), true);
        if (!\is_array($definition) || 'select' !== ($definition['type'] ?? null)) {
            return [];
        }

        $choices = $definition['configuration']['choices'] ?? [];
        if (!\is_array($choices)) {
            return [];
        }

        return array_map(
            static fn (mixed $labels): array => array_filter((array) $labels, '\is_string'),
            $choices,
        );
    }
}
