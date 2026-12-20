<?php

declare(strict_types=1);

namespace Frosh\Tools\Tests\Components\Security\Checker;

use Frosh\Tools\Components\Security\Checker\CurlPqcChecker;
use Frosh\Tools\Components\Security\SecurityCollection;
use Frosh\Tools\Components\Security\SecurityFinding;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(CurlPqcChecker::class)]
class CurlPqcCheckerTest extends TestCase
{
    public function testReportsLowWhenCurlIsUnavailable(): void
    {
        $finding = $this->collect(false);

        static::assertSame(SecurityFinding::SEVERITY_LOW, $finding->severity);
        static::assertSame('cURL unavailable', $finding->current);
        static::assertStringContainsString('PHP cURL extension', $finding->recommended);
    }

    #[DataProvider('backendProvider')]
    public function testReportsBackendCapability(string $backend, string $severity, string $status, string $recommendation): void
    {
        $finding = $this->collect($backend);

        static::assertSame($severity, $finding->severity);
        static::assertSame(trim($backend) . ' (' . $status . ')', $finding->current);
        static::assertStringContainsString($recommendation, $finding->recommended);

        if ($severity === SecurityFinding::SEVERITY_OK) {
            static::assertStringContainsString('Build options and TLS policy may disable it', $finding->recommended);
            static::assertStringContainsString('actual negotiation has not been verified', $finding->recommended);
        }
    }

    public static function backendProvider(): iterable
    {
        yield 'older OpenSSL' => ['OpenSSL/1.1.1w', SecurityFinding::SEVERITY_LOW, 'PQC unavailable by version', 'OpenSSL 3.5.0 or later'];
        yield 'OpenSSL below boundary' => ['OpenSSL/3.4.99', SecurityFinding::SEVERITY_LOW, 'PQC unavailable by version', 'OpenSSL 3.5.0 or later'];
        yield 'OpenSSL at boundary' => ['OpenSSL/3.5.0', SecurityFinding::SEVERITY_OK, 'PQC capable by version', 'hybrid ML-KEM'];
        yield 'newer OpenSSL' => ['OpenSSL/3.5.1', SecurityFinding::SEVERITY_OK, 'PQC capable by version', 'hybrid ML-KEM'];
        yield 'next major OpenSSL' => ['OpenSSL/4.1.1', SecurityFinding::SEVERITY_OK, 'PQC capable by version', 'hybrid ML-KEM'];
        yield 'backend whitespace' => [' OpenSSL/3.5.0 ', SecurityFinding::SEVERITY_OK, 'PQC capable by version', 'hybrid ML-KEM'];
        yield 'LibreSSL below boundary' => ['LibreSSL/4.2.99', SecurityFinding::SEVERITY_LOW, 'PQC unavailable by version', 'LibreSSL 4.3.0 or later'];
        yield 'LibreSSL at boundary' => ['LibreSSL/4.3.0', SecurityFinding::SEVERITY_OK, 'PQC capable by version', 'hybrid ML-KEM'];
        yield 'newer LibreSSL' => ['LibreSSL/4.4.1', SecurityFinding::SEVERITY_OK, 'PQC capable by version', 'hybrid ML-KEM'];
        yield 'wolfSSL build unknown' => ['wolfSSL/5.9.4', SecurityFinding::SEVERITY_UNKNOWN, 'unverified', 'built with ML-KEM support enabled'];
        yield 'GnuTLS build unknown' => ['GnuTLS/3.8.9', SecurityFinding::SEVERITY_UNKNOWN, 'unverified', 'liboqs or leancrypto'];
        yield 'newer GnuTLS build unknown' => ['GnuTLS/3.8.13', SecurityFinding::SEVERITY_UNKNOWN, 'unverified', 'optional PQC build components'];
        yield 'rustls provider unknown' => ['rustls/0.23.48', SecurityFinding::SEVERITY_UNKNOWN, 'unverified', 'ring provider does not support PQC'];
        yield 'rustls-ffi provider unknown' => ['rustls-ffi/0.15.0/rustls/0.23.27', SecurityFinding::SEVERITY_UNKNOWN, 'unverified', 'crypto provider'];
        yield 'Schannel policy unknown' => ['Schannel', SecurityFinding::SEVERITY_UNKNOWN, 'unverified', 'Windows updates and TLS curve policy'];
        yield 'BoringSSL build unknown' => ['BoringSSL', SecurityFinding::SEVERITY_UNKNOWN, 'unverified', 'no reliable universal version rule'];
        yield 'AWS-LC build unknown' => ['AWS-LC/3.0.0', SecurityFinding::SEVERITY_UNKNOWN, 'unverified', 'no reliable universal version rule'];
        yield 'mbedTLS unverified' => ['mbedTLS/3.6.0', SecurityFinding::SEVERITY_UNKNOWN, 'unverified', 'backend build and TLS configuration'];
        yield 'Secure Transport unverified' => ['SecureTransport', SecurityFinding::SEVERITY_UNKNOWN, 'unverified', 'backend build and TLS configuration'];
        yield 'unknown backend' => ['ExampleTLS/9.0.0', SecurityFinding::SEVERITY_UNKNOWN, 'unverified', 'cannot be determined'];
        yield 'missing OpenSSL version' => ['OpenSSL', SecurityFinding::SEVERITY_UNKNOWN, 'unverified', 'cannot be determined'];
        yield 'malformed OpenSSL version' => ['OpenSSL/not-a-version', SecurityFinding::SEVERITY_UNKNOWN, 'unverified', 'cannot be determined'];
        yield 'incomplete OpenSSL version' => ['OpenSSL/3.5', SecurityFinding::SEVERITY_UNKNOWN, 'unverified', 'cannot be determined'];
        yield 'OpenSSL prerelease' => ['OpenSSL/3.5.0-beta1', SecurityFinding::SEVERITY_UNKNOWN, 'unverified', 'cannot be determined'];
        yield 'LibreSSL prerelease' => ['LibreSSL/4.3.0-dev', SecurityFinding::SEVERITY_UNKNOWN, 'unverified', 'cannot be determined'];
        yield 'multiple TLS backends' => ['(OpenSSL/3.5.0) GnuTLS/3.8.9', SecurityFinding::SEVERITY_UNKNOWN, 'unverified', 'cannot be determined'];
        yield 'OpenSSL vendor suffix' => ['OpenSSL/3.5.0-custom', SecurityFinding::SEVERITY_UNKNOWN, 'unverified', 'cannot be determined'];
    }

    #[DataProvider('missingBackendProvider')]
    public function testReportsUnverifiedWhenBackendInformationIsMissing(string $sslVersion): void
    {
        $finding = $this->collect($sslVersion);

        static::assertSame(SecurityFinding::SEVERITY_UNKNOWN, $finding->severity);
        static::assertSame('TLS backend unavailable (unverified)', $finding->current);
        static::assertStringContainsString('cannot be determined', $finding->recommended);
    }

    public static function missingBackendProvider(): iterable
    {
        yield 'empty ssl_version' => [''];
        yield 'whitespace ssl_version' => [' '];
    }

    public function testUsesPhpCurlBackendByDefault(): void
    {
        $collection = new SecurityCollection();
        (new CurlPqcChecker())->collect($collection);

        $expected = $this->collect(\function_exists('curl_version') ? (curl_version()['ssl_version'] ?? '') : false);

        static::assertCount(1, $collection);
        static::assertEquals($expected, $collection->first());
    }

    private function collect(string|false $sslVersion): SecurityFinding
    {
        $collection = new SecurityCollection();
        (new CurlPqcChecker($sslVersion))->collect($collection);

        static::assertCount(1, $collection);
        $finding = $collection->first();
        static::assertInstanceOf(SecurityFinding::class, $finding);
        static::assertSame(CurlPqcChecker::ID, $finding->id);
        static::assertSame(SecurityFinding::CATEGORY_RUNTIME, $finding->category);
        static::assertSame('cURL post-quantum TLS', $finding->title);
        static::assertSame(CurlPqcChecker::REFERENCE, $finding->url);

        return $finding;
    }
}
