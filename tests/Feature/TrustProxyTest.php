<?php

namespace Tests\Feature;

use Tests\TestCase;

class TrustProxyTest extends TestCase
{
    public function test_login_redirect_uses_https_when_forwarded_proto_is_https(): void
    {
        $this->withHeaders([
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-For' => '203.0.113.10',
        ])->get('/mom')
            ->assertRedirect('https://localhost:8000/login');
    }

    public function test_login_redirect_stays_http_without_forwarded_proto(): void
    {
        $this->get('/mom')
            ->assertRedirect('http://localhost:8000/login');
    }
}
