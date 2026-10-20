<?php

namespace Tests\Unit;

use App\Exceptions\InvalidBaseUrlException;
use App\Services\BaseUrlValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class BaseUrlValidatorTest extends TestCase
{
    #[Test]
    #[DataProvider('allowedUrls')]
    public function test_allowed_urls_are_accepted(string $url): void
    {
        $this->assertNull(BaseUrlValidator::problem($url));
        $this->assertTrue(BaseUrlValidator::isValid($url));
    }

    /**
     * @return list<array{string}>
     */
    public static function allowedUrls(): array
    {
        return [
            ['https://api.groq.com/openai/v1'],
            ['https://openrouter.ai/api/v1'],
            ['https://generativelanguage.googleapis.com/v1beta/openai/'],
            ['https://opencode.ai/zen/v1'],
            ['http://localhost:20128/v1'],
            ['http://127.0.0.1:20128/v1'],
            ['https://router.internal.example.com/v1'],
            ['https://10.example.com/v1'],
        ];
    }

    #[Test]
    #[DataProvider('blockedUrls')]
    public function test_blocked_urls_are_rejected(string $url, string $expectedMessage): void
    {
        $problem = BaseUrlValidator::problem($url);

        $this->assertNotNull($problem, "URL harus ditolak: {$url}");
        $this->assertSame($expectedMessage, $problem);
        $this->assertFalse(BaseUrlValidator::isValid($url));
    }

    /**
     * @return list<array{string, string}>
     */
    public static function blockedUrls(): array
    {
        return [
            ['http://169.254.169.254/latest', 'Alamat tujuan tidak diizinkan.'],
            ['http://169.254.10.1/v1', 'Alamat tujuan tidak diizinkan.'],
            ['http://10.0.0.5/v1', 'Alamat tujuan tidak diizinkan.'],
            ['http://172.16.0.5/v1', 'Alamat tujuan tidak diizinkan.'],
            ['http://172.31.255.254/v1', 'Alamat tujuan tidak diizinkan.'],
            ['http://192.168.1.10/v1', 'Alamat tujuan tidak diizinkan.'],
            ['http://127.0.0.2:20128/v1', 'Alamat tujuan tidak diizinkan.'],
            ['http://0.0.0.0/v1', 'Alamat tujuan tidak diizinkan.'],
            ['file:///etc/passwd', 'Skema Base URL harus http atau https.'],
            ['gopher://example.com/v1', 'Skema Base URL harus http atau https.'],
            ['http://user:pass@example.com/v1', 'Base URL tidak boleh memuat kredensial.'],
            ['http://', 'Base URL harus memuat host.'],
            ['', 'Base URL wajib diisi.'],
            ['example.com/v1', 'Base URL harus diawali http:// atau https://.'],
        ];
    }

    #[Test]
    public function test_assert_usable_throws_for_blocked_url(): void
    {
        $this->expectException(InvalidBaseUrlException::class);
        $this->expectExceptionMessage('Alamat tujuan tidak diizinkan.');

        BaseUrlValidator::assertUsable('http://169.254.169.254/latest');
    }

    #[Test]
    public function test_assert_usable_passes_for_local_router(): void
    {
        BaseUrlValidator::assertUsable('http://localhost:20128/v1');

        $this->assertTrue(true);
    }

    #[Test]
    public function test_ipv6_loopback_is_allowed(): void
    {
        $this->assertNull(BaseUrlValidator::problem('http://[::1]:20128/v1'));
    }

    #[Test]
    public function test_ipv6_unique_local_is_blocked(): void
    {
        $this->assertSame(
            'Alamat tujuan tidak diizinkan.',
            BaseUrlValidator::problem('http://[fd00::1]/v1'),
        );
    }

    #[Test]
    public function test_redirect_guard_rejects_blocked_target(): void
    {
        $guard = BaseUrlValidator::redirectGuard();

        $this->assertArrayHasKey('allow_redirects', $guard);
        $this->assertSame(['http', 'https'], $guard['allow_redirects']['protocols']);

        $onRedirect = $guard['allow_redirects']['on_redirect'];

        $this->expectException(InvalidBaseUrlException::class);
        $onRedirect(null, null, 'http://169.254.169.254/latest');
    }

    #[Test]
    public function test_redirect_guard_allows_public_target(): void
    {
        $guard = BaseUrlValidator::redirectGuard();
        $onRedirect = $guard['allow_redirects']['on_redirect'];

        $onRedirect(null, null, 'https://api.groq.com/openai/v1/models');

        $this->assertTrue(true);
    }
}
