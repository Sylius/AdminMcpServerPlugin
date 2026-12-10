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

namespace Sylius\AdminMcpServerPlugin\OAuth\Registration;

final readonly class RedirectUriValidator
{
    private const array FORBIDDEN_SCHEMES = [
        'about',
        'blob',
        'data',
        'file',
        'filesystem',
        'ftp',
        'javascript',
        'jar',
        'view-source',
        'vbscript',
        'ws',
        'wss',
    ];

    private const array LOOPBACK_HOSTS = [
        'localhost',
        '127.0.0.1',
        '[::1]',
    ];

    /** @var list<string> */
    private array $allowedHttpsHosts;

    /** @var list<string> */
    private array $allowedPrivateUseSchemes;

    /**
     * @param list<string> $allowedHttpsHosts
     * @param list<string> $allowedPrivateUseSchemes
     */
    public function __construct(array $allowedHttpsHosts, array $allowedPrivateUseSchemes = [])
    {
        $this->allowedHttpsHosts = self::normalize($allowedHttpsHosts);
        $this->allowedPrivateUseSchemes = self::normalize($allowedPrivateUseSchemes);
    }

    public function isValid(mixed $redirectUri): bool
    {
        if (!\is_string($redirectUri)) {
            return false;
        }

        if (preg_match('/[\x00-\x20\x7F]/', $redirectUri) === 1 || strpbrk($redirectUri, '#\\') !== false) {
            return false;
        }

        $parts = parse_url($redirectUri);
        if ($parts === false || !isset($parts['scheme'])) {
            return false;
        }

        $scheme = strtolower($parts['scheme']);
        if (\in_array($scheme, self::FORBIDDEN_SCHEMES, true) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        $host = strtolower($parts['host'] ?? '');

        return match ($scheme) {
            'https' => \in_array($host, $this->allowedHttpsHosts, true),
            'http' => \in_array($host, self::LOOPBACK_HOSTS, true),
            default => \in_array($scheme, $this->allowedPrivateUseSchemes, true),
        };
    }

    /**
     * @param list<string> $values
     *
     * @return list<string>
     */
    private static function normalize(array $values): array
    {
        return array_values(array_filter(
            array_map(static fn (string $value): string => strtolower(trim($value)), $values),
            static fn (string $value): bool => $value !== '',
        ));
    }
}
