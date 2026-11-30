<?php

namespace Tests\Feature;

use Tests\TestCase;

class HttpsProxyTest extends TestCase
{
    public function test_urls_use_https_when_the_proxy_terminates_tls(): void
    {
        $this->get('http://localhost/dashboard', ['X-Forwarded-Proto' => 'https'])->assertRedirect('https://localhost/login');
    }

    public function test_the_forwarded_host_is_not_trusted(): void
    {
        $this->get('http://localhost/dashboard', ['X-Forwarded-Host' => 'otro.example'])->assertRedirect('http://localhost/login');
    }
}
