<?php

declare(strict_types=1);

namespace Frosh\Tools\Components\Security\Checker;

use Frosh\Tools\Components\Security\SecurityCollection;
use Frosh\Tools\Components\Security\SecurityFinding;

class CurlPqcChecker implements SecurityCheckerInterface
{
    public const ID = 'curl-pqc';
    public const REFERENCE = 'https://thephp.foundation/blog/2026/12/08/php-and-post-quantum-cryptography-where-we-stand/';

    public function __construct(
        private readonly string|false|null $sslVersion = null,
    ) {
    }

    public function collect(SecurityCollection $collection): void
    {
        $sslVersion = $this->sslVersion ?? (\function_exists('curl_version') ? (curl_version()['ssl_version'] ?? '') : false);

        if ($sslVersion === false) {
            $collection->add(SecurityFinding::low(
                self::ID,
                SecurityFinding::CATEGORY_RUNTIME,
                'cURL post-quantum TLS',
                'cURL unavailable',
                'Enable the PHP cURL extension with a TLS backend supporting hybrid ML-KEM key exchange.',
                self::REFERENCE,
            ));

            return;
        }

        $sslVersion = trim($sslVersion);

        if (preg_match('/\A(OpenSSL|LibreSSL)\/(\d+\.\d+\.\d+[a-z]*)\z/', $sslVersion, $matches) === 1) {
            $minimumVersion = $matches[1] === 'OpenSSL' ? '3.5.0' : '4.3.0';

            if (version_compare($matches[2], $minimumVersion, '<')) {
                $collection->add(SecurityFinding::low(
                    self::ID,
                    SecurityFinding::CATEGORY_RUNTIME,
                    'cURL post-quantum TLS',
                    $sslVersion . ' (PQC unavailable by version)',
                    \sprintf('Upgrade cURL\'s TLS backend to %s %s or later for hybrid ML-KEM key exchange.', $matches[1], $minimumVersion),
                    self::REFERENCE,
                ));

                return;
            }

            $collection->add(SecurityFinding::ok(
                self::ID,
                SecurityFinding::CATEGORY_RUNTIME,
                'cURL post-quantum TLS',
                $sslVersion . ' (PQC capable by version)',
                'This library version supports hybrid ML-KEM key exchange. Build options and TLS policy may disable it; actual negotiation has not been verified.',
                self::REFERENCE,
            ));

            return;
        }

        $recommended = match (true) {
            str_starts_with($sslVersion, 'wolfSSL/') => 'Verify that wolfSSL was built with ML-KEM support enabled. The backend version alone cannot establish PQC capability.',
            str_starts_with($sslVersion, 'GnuTLS/') => 'Verify the GnuTLS version and optional PQC build components, such as liboqs or leancrypto. The backend version alone cannot establish PQC capability.',
            str_starts_with($sslVersion, 'rustls/') || str_starts_with($sslVersion, 'rustls-ffi/') => 'Verify rustls\' crypto provider and enabled PQC features. The ring provider does not support PQC; the backend version alone cannot establish capability.',
            str_starts_with($sslVersion, 'Schannel') => 'Verify Windows updates and TLS curve policy. Schannel requires suitable operating system support and explicit hybrid ML-KEM configuration.',
            str_starts_with($sslVersion, 'BoringSSL') || str_starts_with($sslVersion, 'AWS-LC') => 'Verify hybrid ML-KEM support in this TLS backend build. There is no reliable universal version rule exposed by PHP cURL.',
            default => 'PQC capability cannot be determined from cURL\'s TLS backend information. Verify hybrid ML-KEM support in the backend build and TLS configuration.',
        };

        $collection->add(SecurityFinding::unknown(
            self::ID,
            SecurityFinding::CATEGORY_RUNTIME,
            'cURL post-quantum TLS',
            ($sslVersion !== '' ? $sslVersion : 'TLS backend unavailable') . ' (unverified)',
            $recommended,
            self::REFERENCE,
        ));
    }
}
