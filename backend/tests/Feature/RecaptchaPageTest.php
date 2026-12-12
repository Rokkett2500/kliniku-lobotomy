<?php

namespace Tests\Feature;

use Tests\TestCase;

class RecaptchaPageTest extends TestCase
{
    public function test_recaptcha_page_renders_widget_and_bridge(): void
    {
        $response = $this->get('/api/recaptcha');

        $response->assertStatus(200);
        $response->assertHeader('Content-Type', 'text/html; charset=UTF-8');

        // Widget Google dan container-nya
        $response->assertSee('google.com/recaptcha/api.js', false);
        $response->assertSee('recaptcha-container', false);

        // Jembatan ke webview_flutter
        $response->assertSee('KlinikuRecaptcha', false);
        $response->assertSee('kliniku://recaptcha', false);

        // Site key dari konfigurasi
        $response->assertSee((string) config('services.recaptcha.site_key'), false);
    }
}
