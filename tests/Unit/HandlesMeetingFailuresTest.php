<?php

namespace Tests\Unit;

use App\Exceptions\NineRouterException;
use App\Jobs\Concerns\HandlesMeetingFailures;
use App\Services\ProviderCatalog;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as PsrRequest;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class HandlesMeetingFailuresTest extends TestCase
{
    private object $subject;

    protected function setUp(): void
    {
        parent::setUp();

        $this->subject = new class
        {
            use HandlesMeetingFailures;

            public function check(\Throwable $e): bool
            {
                return $this->isConnectionFailure($e);
            }
        };
    }

    #[Test]
    public function connection_message_prefix_matches_any_label(): void
    {
        $this->assertTrue($this->subject->check(
            new NineRouterException(ProviderCatalog::connectionMessage('Groq')),
        ));

        $this->assertTrue($this->subject->check(
            new NineRouterException(ProviderCatalog::connectionMessage('9Router')),
        ));

        $this->assertFalse($this->subject->check(
            new NineRouterException('Permintaan ke Groq gagal (HTTP 429): batas permintaan tercapai — coba lagi beberapa saat lagi.'),
        ));

        $this->assertTrue($this->subject->check(new NineRouterException(
            'Permintaan ke 9Router gagal (HTTP 401): kunci API ditolak — periksa API Key di Pengaturan AI.',
            0,
            new ConnectException('cURL error 7', new PsrRequest('GET', 'http://localhost:20128/v1/models')),
        )));
    }
}
