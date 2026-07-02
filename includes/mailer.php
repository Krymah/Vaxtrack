<?php
/**
 * Gmail SMTP mailer with OTP support
 */

if (!function_exists('mailerLastError')) {
    function mailerLastError(): string
    {
        return $GLOBALS['vaxtrack_mailer_error'] ?? '';
    }

    function mailerSetError(string $msg): void
    {
        $GLOBALS['vaxtrack_mailer_error'] = $msg;
        debugLog('Mailer: ' . $msg, 'error');
    }

    function mailerClearError(): void
    {
        $GLOBALS['vaxtrack_mailer_error'] = '';
    }

    function smtpRead($socket): string
    {
        $data = '';
        while (!feof($socket)) {
            $line = fgets($socket, 8192);
            if ($line === false) {
                break;
            }
            $data .= $line;
            if (strlen($line) >= 4 && $line[3] === ' ') {
                break;
            }
        }
        return $data;
    }

    function smtpWrite($socket, string $cmd): void
    {
        fwrite($socket, $cmd . "\r\n");
    }

    function smtpExpect(string $response, array $codes): bool
    {
        $code = (int) substr(trim($response), 0, 3);
        if (!in_array($code, $codes, true)) {
            mailerSetError('SMTP error [' . $code . ']: ' . trim($response));
            return false;
        }
        return true;
    }

    function smtpAuthenticate($socket, string $user, string $pass): bool
    {
        smtpWrite($socket, 'AUTH PLAIN ' . base64_encode("\0{$user}\0{$pass}"));
        $plainResponse = smtpRead($socket);
        if (smtpExpect($plainResponse, [235])) {
            return true;
        }

        mailerClearError();

        smtpWrite($socket, 'AUTH LOGIN');
        if (!smtpExpect(smtpRead($socket), [334])) {
            return false;
        }

        smtpWrite($socket, base64_encode($user));
        if (!smtpExpect(smtpRead($socket), [334])) {
            return false;
        }

        smtpWrite($socket, base64_encode($pass));
        return smtpExpect(smtpRead($socket), [235]);
    }

    function sendSmtpEmail(string $to, string $subject, string $htmlBody, ?string $fromAddress = null, ?string $fromName = null, ?string $plainBody = null): bool
    {
        mailerClearError();

        if (!extension_loaded('openssl')) {
            mailerSetError('OpenSSL extension is not enabled in PHP.');
            return false;
        }

        $host = MAIL_HOST;
        $port = (int) MAIL_PORT;
        $user = MAIL_USERNAME;
        $pass = str_replace(' ', '', MAIL_PASSWORD);
        $fromAddress = $fromAddress ?: MAIL_FROM_ADDRESS;
        $fromName = $fromName ?: MAIL_FROM_NAME;
        $encryption = strtolower(MAIL_ENCRYPTION);
        $plainBody = $plainBody ?? strip_tags(str_replace(['<br>', '<br/>', '<br />'], "\n", $htmlBody));

        $errno = 0;
        $errstr = '';
        $remote = ($encryption === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $socket = @stream_socket_client($remote, $errno, $errstr, 30, STREAM_CLIENT_CONNECT);

        if (!$socket) {
            mailerSetError("Could not connect to $host:$port — $errstr ($errno)");
            return false;
        }

        stream_set_timeout($socket, 30);

        if (!smtpExpect(smtpRead($socket), [220])) {
            fclose($socket);
            return false;
        }

        $ehloHost = 'localhost';
        smtpWrite($socket, 'EHLO ' . $ehloHost);
        if (!smtpExpect(smtpRead($socket), [250])) {
            fclose($socket);
            return false;
        }

        if ($encryption === 'tls') {
            smtpWrite($socket, 'STARTTLS');
            if (!smtpExpect(smtpRead($socket), [220])) {
                fclose($socket);
                return false;
            }

            $crypto = STREAM_CRYPTO_METHOD_TLS_CLIENT;
            if (defined('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT')) {
                $crypto |= STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
            }

            if (!@stream_socket_enable_crypto($socket, true, $crypto)) {
                mailerSetError('TLS encryption failed.');
                fclose($socket);
                return false;
            }

            smtpWrite($socket, 'EHLO ' . $ehloHost);
            if (!smtpExpect(smtpRead($socket), [250])) {
                fclose($socket);
                return false;
            }
        }

        if (!smtpAuthenticate($socket, $user, $pass)) {
            fclose($socket);
            return false;
        }

        smtpWrite($socket, 'MAIL FROM:<' . $fromAddress . '>');
        if (!smtpExpect(smtpRead($socket), [250])) {
            fclose($socket);
            return false;
        }

        smtpWrite($socket, 'RCPT TO:<' . $to . '>');
        if (!smtpExpect(smtpRead($socket), [250, 251])) {
            fclose($socket);
            return false;
        }

        smtpWrite($socket, 'DATA');
        if (!smtpExpect(smtpRead($socket), [354])) {
            fclose($socket);
            return false;
        }

        $boundary = 'vt_' . bin2hex(random_bytes(8));
        $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';

        $headers = [
            'MIME-Version: 1.0',
            'From: ' . $fromName . ' <' . $fromAddress . '>',
            'Reply-To: ' . $fromAddress,
            'To: <' . $to . '>',
            'Subject: ' . $encodedSubject,
            'Date: ' . date('r'),
            'X-Mailer: VaxTrack',
            'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
        ];

        foreach ($headers as $h) {
            smtpWrite($socket, $h);
        }
        smtpWrite($socket, '');

        smtpWrite($socket, '--' . $boundary);
        smtpWrite($socket, 'Content-Type: text/plain; charset=UTF-8');
        smtpWrite($socket, 'Content-Transfer-Encoding: 8bit');
        smtpWrite($socket, '');
        foreach (preg_split('/\r\n|\r|\n/', $plainBody) as $line) {
            smtpWrite($socket, ($line !== '' && $line[0] === '.') ? '.' . $line : $line);
        }

        smtpWrite($socket, '--' . $boundary);
        smtpWrite($socket, 'Content-Type: text/html; charset=UTF-8');
        smtpWrite($socket, 'Content-Transfer-Encoding: 8bit');
        smtpWrite($socket, '');
        foreach (preg_split('/\r\n|\r|\n/', $htmlBody) as $line) {
            smtpWrite($socket, ($line !== '' && $line[0] === '.') ? '.' . $line : $line);
        }

        smtpWrite($socket, '--' . $boundary . '--');
        smtpWrite($socket, '.');

        if (!smtpExpect(smtpRead($socket), [250])) {
            fclose($socket);
            return false;
        }

        smtpWrite($socket, 'QUIT');
        fclose($socket);
        return true;
    }

    function buildOtpEmailHtml(string $patientName, string $otp): string
    {
        $app = htmlspecialchars(APP_NAME);
        $name = htmlspecialchars($patientName);
        $code = htmlspecialchars($otp);
        $year = date('Y');

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><title>{$app} Password Reset</title></head>
<body style="margin:0;padding:0;background:#f0f4f8;font-family:Arial,Helvetica,sans-serif;">
  <table width="100%" cellpadding="0" cellspacing="0" style="background:#f0f4f8;padding:32px 16px;">
    <tr><td align="center">
      <table width="100%" style="max-width:520px;background:#ffffff;border-radius:16px;overflow:hidden;box-shadow:0 4px 24px rgba(0,0,0,0.08);">
        <tr>
          <td style="background:linear-gradient(135deg,#00C9A7,#00a88d);padding:28px 32px;text-align:center;">
            <h1 style="margin:0;color:#ffffff;font-size:24px;letter-spacing:-0.5px;">{$app}</h1>
            <p style="margin:8px 0 0;color:rgba(255,255,255,0.9);font-size:14px;">Password Reset Verification</p>
          </td>
        </tr>
        <tr>
          <td style="padding:32px;">
            <p style="margin:0 0 8px;font-size:15px;color:#333;">Hello <strong>{$name}</strong>,</p>
            <p style="margin:0 0 24px;font-size:14px;color:#555;line-height:1.6;">
              You requested to reset your password. Use the verification code below to continue. This code expires in <strong>10 minutes</strong>.
            </p>
            <div style="background:#f8fafc;border:2px dashed #00C9A7;border-radius:12px;padding:24px;text-align:center;margin:0 0 24px;">
              <p style="margin:0 0 8px;font-size:12px;color:#888;text-transform:uppercase;letter-spacing:2px;">Your OTP Code</p>
              <p style="margin:0;font-size:40px;font-weight:800;color:#0F1623;letter-spacing:12px;font-family:monospace;">{$code}</p>
            </div>
            <p style="margin:0;font-size:13px;color:#888;line-height:1.5;">
              If you did not request a password reset, please ignore this email. Your account remains secure.
            </p>
          </td>
        </tr>
        <tr>
          <td style="background:#f8fafc;padding:16px 32px;text-align:center;border-top:1px solid #eee;">
            <p style="margin:0;font-size:11px;color:#aaa;">&copy; {$year} {$app} &mdash; Community Immunization Tracker</p>
          </td>
        </tr>
      </table>
    </td></tr>
  </table>
</body>
</html>
HTML;
    }

    function buildOtpEmailPlain(string $patientName, string $otp): string
    {
        return APP_NAME . " Password Reset\n\n"
            . "Hello {$patientName},\n\n"
            . "Your verification code is: {$otp}\n\n"
            . "This code expires in 10 minutes.\n\n"
            . "If you did not request this, ignore this email.\n\n"
            . "— " . APP_NAME;
    }

    function sendOtpEmail(string $to, string $patientName, string $otp): bool
    {
        $subject = APP_NAME . ' — Your Password Reset Code: ' . $otp;
        $html = buildOtpEmailHtml($patientName, $otp);
        $plain = buildOtpEmailPlain($patientName, $otp);

        return sendSmtpEmail($to, $subject, $html, MAIL_FROM_ADDRESS, MAIL_FROM_NAME, $plain);
    }
}
