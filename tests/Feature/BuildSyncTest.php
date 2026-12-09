<?php

namespace Tests\Feature;

use Tests\TestCase;

class BuildSyncTest extends TestCase
{
    public function test_build_endpoint_is_public_and_uncached(): void
    {
        $r = $this->getJson('/api/v1/build')->assertOk();
        $this->assertNotEmpty($r->json('build'));
        $this->assertStringContainsString('no-store', (string) $r->headers->get('Cache-Control'));
    }

    public function test_page_shell_is_revalidated_and_carries_build_id(): void
    {
        $r = $this->get('/login')->assertOk();
        $this->assertStringContainsString('no-cache', (string) $r->headers->get('Cache-Control'));
        $this->assertStringContainsString('name="app-build"', $r->getContent());
    }
}
