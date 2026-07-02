<?php
/**
 * Verify Google Identity Services ID tokens.
 */

if (!function_exists('verifyGoogleIdToken')) {
    function verifyGoogleIdToken(string $idToken): ?array
    {
        if ($idToken === '') {
            return null;
        }

        $url = 'https://oauth2.googleapis.com/tokeninfo?id_token=' . urlencode($idToken);
        $raw = false;

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_SSL_VERIFYPEER => true,
            ]);
            $raw = curl_exec($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($httpCode !== 200) {
                $raw = false;
            }
        } else {
            $ctx = stream_context_create(['http' => ['timeout' => 15]]);
            $raw = @file_get_contents($url, false, $ctx);
        }

        if ($raw === false || $raw === '') {
            return null;
        }

        $payload = json_decode($raw, true);
        if (!is_array($payload) || empty($payload['email'])) {
            return null;
        }

        $aud = $payload['aud'] ?? '';
        if ($aud !== GOOGLE_CLIENT_ID) {
            return null;
        }

        $emailVerified = $payload['email_verified'] ?? false;
        if ($emailVerified !== true && $emailVerified !== 'true') {
            return null;
        }

        $exp = (int) ($payload['exp'] ?? 0);
        if ($exp > 0 && $exp < time()) {
            return null;
        }

        return [
            'email' => strtolower(trim($payload['email'])),
            'name' => trim($payload['name'] ?? ''),
            'google_id' => $payload['sub'] ?? '',
            'picture' => $payload['picture'] ?? '',
        ];
    }
}
