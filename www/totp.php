<?php
/**
 * Minimal TOTP (RFC 6238) and recovery-code helpers for two-factor auth.
 * No external dependencies — uses PHP's built-in hash_hmac().
 */

function totp_base32_encode(string $bytes): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    for ($i = 0; $i < strlen($bytes); $i++) {
        $bits .= str_pad(decbin(ord($bytes[$i])), 8, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 5) as $chunk) {
        if (strlen($chunk) < 5) {
            $chunk = str_pad($chunk, 5, '0', STR_PAD_RIGHT);
        }
        $out .= $alphabet[bindec($chunk)];
    }
    return $out;
}

function totp_base32_decode(string $secret): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $secret = strtoupper(preg_replace('/[^A-Z2-7]/i', '', $secret));
    $bits = '';
    for ($i = 0; $i < strlen($secret); $i++) {
        $pos = strpos($alphabet, $secret[$i]);
        if ($pos === false) {
            continue;
        }
        $bits .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 8) as $byte) {
        if (strlen($byte) === 8) {
            $out .= chr(bindec($byte));
        }
    }
    return $out;
}

function totp_generate_secret(int $bytes = 20): string
{
    return totp_base32_encode(random_bytes($bytes));
}

/** Format a base32 secret for display in 4-character groups. */
function totp_format_secret(string $secret): string
{
    return trim(chunk_split(strtoupper($secret), 4, ' '));
}

function totp_code(string $secret, int $step): string
{
    $key = totp_base32_decode($secret);
    $counter = pack('N2', intdiv($step, 0x100000000), $step & 0xFFFFFFFF);
    $hash = hash_hmac('sha1', $counter, $key, true);
    $offset = ord($hash[19]) & 0x0F;
    $value = (
        ((ord($hash[$offset]) & 0x7F) << 24) |
        ((ord($hash[$offset + 1]) & 0xFF) << 16) |
        ((ord($hash[$offset + 2]) & 0xFF) << 8) |
        (ord($hash[$offset + 3]) & 0xFF)
    ) % 1000000;
    return sprintf('%06d', $value);
}

/**
 * Verify a 6-digit TOTP code. Returns the matched time step, or null.
 * Steps <= $lastStep are rejected to prevent replay of a used code.
 */
function totp_verify(string $secret, string $code, ?int $lastStep = null, int $window = 1): ?int
{
    $code = preg_replace('/\s+/', '', $code);
    if (!preg_match('/^\d{6}$/', $code)) {
        return null;
    }
    $nowStep = intdiv(time(), 30);
    for ($offset = -$window; $offset <= $window; $offset++) {
        $step = $nowStep + $offset;
        if ($lastStep !== null && $step <= $lastStep) {
            continue;
        }
        if (hash_equals(totp_code($secret, $step), $code)) {
            return $step;
        }
    }
    return null;
}

function totp_otpauth_uri(string $issuer, string $account, string $secret): string
{
    $label = rawurlencode($issuer . ':' . $account);
    $query = http_build_query([
        'secret' => $secret,
        'issuer' => $issuer,
        'algorithm' => 'SHA1',
        'digits' => 6,
        'period' => 30,
    ]);
    return "otpauth://totp/{$label}?{$query}";
}

/**
 * Render text as an inline SVG QR code (white background, black modules).
 * Uses the system TCPDF QR encoder when available; returns null otherwise.
 */
function totp_qr_svg(string $text, int $scale = 5, int $border = 4): ?string
{
    $lib = '/usr/share/php/tcpdf/include/barcodes/qrcode.php';
    if (!class_exists('QRcode') && is_readable($lib)) {
        require_once $lib;
    }
    if (!class_exists('QRcode')) {
        return null;
    }

    try {
        $qr = new QRcode($text, 'M');
        $barcode = $qr->getBarcodeArray();
    } catch (Throwable $e) {
        return null;
    }

    $rows = (int)($barcode['num_rows'] ?? 0);
    $cols = (int)($barcode['num_cols'] ?? 0);
    $matrix = $barcode['bcode'] ?? [];
    if ($rows <= 0 || $cols <= 0 || !$matrix) {
        return null;
    }

    $scale = max(2, $scale);
    $size = ($cols + 2 * $border) * $scale;
    $rects = [];
    for ($y = 0; $y < $rows; $y++) {
        $x = 0;
        while ($x < $cols) {
            if ((string)($matrix[$y][$x] ?? '0') !== '1') {
                $x++;
                continue;
            }
            $start = $x;
            while ($x < $cols && (string)($matrix[$y][$x] ?? '0') === '1') {
                $x++;
            }
            $rects[] = sprintf(
                '<rect x="%d" y="%d" width="%d" height="%d"/>',
                ($start + $border) * $scale,
                ($y + $border) * $scale,
                ($x - $start) * $scale,
                $scale
            );
        }
    }

    return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $size . ' ' . $size . '" '
        . 'width="' . $size . '" height="' . $size . '" role="img" aria-label="QR code">'
        . '<rect width="100%" height="100%" fill="#fff"/>'
        . '<g fill="#000">' . implode('', $rects) . '</g></svg>';
}

function recovery_normalize(string $code): string
{
    return strtoupper(preg_replace('/[^A-Z0-9]/i', '', $code));
}

function recovery_generate_codes(int $count = 8): array
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $codes = [];
    for ($i = 0; $i < $count; $i++) {
        $raw = '';
        for ($j = 0; $j < 8; $j++) {
            $raw .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        $codes[] = substr($raw, 0, 4) . '-' . substr($raw, 4, 4);
    }
    return $codes;
}

/**
 * Verify either a TOTP code or a single-use recovery code for a user row.
 * Updates totp_last_step / used_at on success so codes cannot be replayed.
 */
function verify_second_factor(PDO $pdo, array $user, string $code, bool $allowRecovery = true): bool
{
    $code = trim($code);
    if ($code === '') {
        return false;
    }

    if (!empty($user['totp_enabled']) && !empty($user['totp_secret'])
        && preg_match('/^\d{6}$/', preg_replace('/\s+/', '', $code))) {
        $lastStep = isset($user['totp_last_step']) && $user['totp_last_step'] !== null
            ? (int)$user['totp_last_step'] : null;
        $step = totp_verify($user['totp_secret'], $code, $lastStep, 1);
        if ($step !== null) {
            $pdo->prepare("UPDATE users SET totp_last_step = ? WHERE id = ?")
                ->execute([$step, $user['id']]);
            return true;
        }
    }

    if ($allowRecovery) {
        $normalized = recovery_normalize($code);
        if (strlen($normalized) === 8) {
            $stmt = $pdo->prepare(
                "SELECT id, code_hash FROM user_recovery_codes
                 WHERE user_id = ? AND used_at IS NULL"
            );
            $stmt->execute([$user['id']]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (password_verify($normalized, $row['code_hash'])) {
                    $pdo->prepare("UPDATE user_recovery_codes SET used_at = NOW() WHERE id = ?")
                        ->execute([$row['id']]);
                    return true;
                }
            }
        }
    }

    return false;
}
