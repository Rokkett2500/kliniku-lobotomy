<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Verifikasi reCAPTCHA - KLINIKU</title>
    <script src="https://www.google.com/recaptcha/api.js?render=explicit" async defer></script>
    <style>
        html, body {
            margin: 0;
            padding: 0;
            min-height: 100vh;
            background: #FFF7FA;
            color: #2D2428;
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
        }
        .wrap {
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            gap: 16px;
            padding: 24px;
            box-sizing: border-box;
        }
        #recaptcha-container { min-height: 78px; }
        #recaptcha-status { font-size: 14px; color: #6D314F; text-align: center; }
    </style>
</head>
<body>
    <div class="wrap">
        <div id="recaptcha-container"></div>
        <p id="recaptcha-status">Centang "Saya bukan robot" untuk melanjutkan.</p>
    </div>

    <script>
        const SITE_KEY = @json($siteKey);
        const CUSTOM_SCHEME = @json($customScheme);
        const statusEl = document.getElementById('recaptcha-status');
        let widgetId = null;

        // Kirim hasil ke aplikasi Flutter lewat dua jalur:
        // 1) JavaScript channel `KlinikuRecaptcha` (webview_flutter: addJavaScriptChannel)
        // 2) Redirect ke custom scheme `kliniku://recaptcha?token=...` (NavigationDelegate)
        function sendToApp(type, payload) {
            const message = Object.assign({ type: type }, payload || {});

            if (window.KlinikuRecaptcha && typeof window.KlinikuRecaptcha.postMessage === 'function') {
                window.KlinikuRecaptcha.postMessage(JSON.stringify(message));
            }

            if (type === 'recaptcha' && payload && payload.token) {
                window.location.href = CUSTOM_SCHEME + '://recaptcha?token=' + encodeURIComponent(payload.token);
            }
        }

        function onSuccess(token) {
            statusEl.textContent = 'Verifikasi berhasil. Mengembalikan token...';
            sendToApp('recaptcha', { token: token });
        }

        function onExpired() {
            statusEl.textContent = 'Token kedaluwarsa. Silakan centang ulang.';
            sendToApp('expired');
        }

        function onError() {
            statusEl.textContent = 'Verifikasi gagal. Silakan coba lagi.';
            sendToApp('error');
        }

        function renderWidget() {
            if (!window.grecaptcha || typeof window.grecaptcha.render !== 'function' || widgetId !== null) {
                return false;
            }

            widgetId = window.grecaptcha.render('recaptcha-container', {
                sitekey: SITE_KEY,
                callback: onSuccess,
                'expired-callback': onExpired,
                'error-callback': onError,
            });

            return true;
        }

        // api.js dimuat async; tunggu sampai grecaptcha siap.
        const timer = setInterval(function () {
            if (renderWidget()) {
                clearInterval(timer);
            }
        }, 200);
    </script>
</body>
</html>
