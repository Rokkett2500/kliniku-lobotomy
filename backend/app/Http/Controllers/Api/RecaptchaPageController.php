<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class RecaptchaPageController extends Controller
{
    /**
     * Halaman kosong berisi widget reCAPTCHA v2 untuk dibuka di WebView
     * (mis. webview_flutter pada aplikasi Android) dan mengambil token-nya.
     */
    public function __invoke(Request $request): Response
    {
        return response()->view('recaptcha', [
            'siteKey' => (string) config('services.recaptcha.site_key'),
            'customScheme' => 'kliniku',
        ]);
    }
}
