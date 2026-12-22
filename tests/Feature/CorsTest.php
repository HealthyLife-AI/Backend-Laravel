<?php

namespace Tests\Feature;

use Tests\TestCase;

class CorsTest extends TestCase
{
    public function test_the_browser_may_keep_the_preflight_answer_for_two_hours(): void
    {
        $this->call('OPTIONS', '/api/v1/clients', server: [
            'HTTP_ORIGIN' => 'https://website.test',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'authorization',
        ])
            ->assertNoContent()
            ->assertHeader('Access-Control-Max-Age', '7200')
            ->assertHeader('Access-Control-Allow-Origin', '*');
    }
}
