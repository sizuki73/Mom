<?php

namespace Tests\Unit;

use App\Exceptions\NineRouterException;
use App\Services\ProviderErrorClassifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class ProviderErrorClassifierTest extends TestCase
{
    #[Test]
    #[DataProvider('transientStatuses')]
    public function test_transient_statuses_are_retried(int $status): void
    {
        $this->assertTrue(ProviderErrorClassifier::isTransient($status));
    }

    /**
     * @return list<array{int}>
     */
    public static function transientStatuses(): array
    {
        return [[408], [425], [429], [500], [502], [503], [504]];
    }

    #[Test]
    #[DataProvider('permanentStatuses')]
    public function test_permanent_statuses_are_not_retried(int $status): void
    {
        $this->assertFalse(ProviderErrorClassifier::isTransient($status));
    }

    /**
     * @return list<array{int}>
     */
    public static function permanentStatuses(): array
    {
        return [[400], [401], [403], [404], [405], [413], [422], [451], [501], [505]];
    }

    #[Test]
    public function test_null_status_is_not_transient(): void
    {
        $this->assertFalse(ProviderErrorClassifier::isTransient(null));
    }

    #[Test]
    public function test_exception_carries_http_status(): void
    {
        $exception = NineRouterException::fromHttpStatus(429, 'Permintaan ke Groq gagal (HTTP 429).');

        $this->assertSame(429, $exception->status);
        $this->assertTrue(ProviderErrorClassifier::isTransient($exception->status));
    }

    #[Test]
    public function test_plain_exception_has_no_status(): void
    {
        $exception = new NineRouterException('Koneksi ke Groq gagal — periksa Base URL & API Key.');

        $this->assertNull($exception->status);
        $this->assertFalse(ProviderErrorClassifier::isTransient($exception->status));
    }
}
