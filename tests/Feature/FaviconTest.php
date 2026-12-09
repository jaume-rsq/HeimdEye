<?php

namespace Tests\Feature;

use Tests\TestCase;

class FaviconTest extends TestCase
{
    public function test_production_uses_the_normal_icons(): void
    {
        config(['heimdeye.environment' => 'production']);

        $html = view('partials.favicons')->render();

        $this->assertStringContainsString('href="/favicon-32x32.png', $html);
        $this->assertStringNotContainsString('staging-', $html);
    }

    public function test_staging_uses_the_red_icons(): void
    {
        config(['heimdeye.environment' => 'staging']);

        $html = view('partials.favicons')->render();

        foreach (['favicon.ico', 'favicon-32x32.png', 'favicon-16x16.png', 'apple-touch-icon.png'] as $file) {
            $this->assertStringContainsString('href="/staging-'.$file, $html);
            $this->assertFileExists(public_path('staging-'.$file));
        }
    }
}
