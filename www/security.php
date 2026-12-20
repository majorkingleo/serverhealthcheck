<?php
require_once 'config.php';
require_once 'totp.php';
requireLogin();

$pdo = getDB();
$userId = $_SESSION['user_id'];
$error = '';
$success = '';
$newRecoveryCodes = [];

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function loadSecurityUser(PDO $pdo, int $userId): ?array
{
    $stmt = $pdo->prepare(
        "SELECT id, username, password_hash, is_admin, totp_secret, totp_enabled, totp_last_step
         FROM users WHERE id = ?"
    );
    $stmt->execute([$userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

$user = loadSecurityUser($pdo, $userId);

$enrollSecret = $_SESSION['2fa_enroll_secret'] ?? null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $action = $_POST['action'] ?? '';
        $csrfOk = isset($_POST['csrf_token']) && hash_equals($_SESSION['csrf_token'], $_POST['csrf_token']);

        if (!$csrfOk) {
            $error = 'Invalid request token. Please try again.';
        } elseif ($action === 'start_enroll') {
            if ($user['totp_enabled']) {
                $error = 'Two-factor authentication is already enabled.';
            } else {
                $enrollSecret = totp_generate_secret();
                $_SESSION['2fa_enroll_secret'] = $enrollSecret;
            }
        } elseif ($action === 'cancel_enroll') {
            unset($_SESSION['2fa_enroll_secret']);
            $enrollSecret = null;
        } elseif ($action === 'confirm_enroll') {
            $secret = $_SESSION['2fa_enroll_secret'] ?? null;
            $code = trim($_POST['code'] ?? '');
            if (!$secret) {
                $error = 'Enrollment session expired. Please start again.';
            } else {
                $step = totp_verify($secret, $code, null, 1);
                if ($step === null) {
                    $error = 'Invalid authentication code. Make sure your device clock is correct and try again.';
                } else {
                    $pdo->prepare(
                        "UPDATE users SET totp_secret = ?, totp_enabled = 1, totp_last_step = ? WHERE id = ?"
                    )->execute([$secret, $step, $userId]);
                    unset($_SESSION['2fa_enroll_secret']);
                    $enrollSecret = null;

                    $codes = recovery_generate_codes();
                    $pdo->prepare("DELETE FROM user_recovery_codes WHERE user_id = ?")->execute([$userId]);
                    $insert = $pdo->prepare(
                        "INSERT INTO user_recovery_codes (user_id, code_hash) VALUES (?, ?)"
                    );
                    foreach ($codes as $c) {
                        $insert->execute([$userId, password_hash(recovery_normalize($c), PASSWORD_DEFAULT)]);
                    }
                    $newRecoveryCodes = $codes;
                    $success = 'Two-factor authentication enabled. Store the recovery codes below in a safe place — they will not be shown again.';
                    $user = loadSecurityUser($pdo, $userId);
                }
            }
        } elseif ($action === 'disable') {
            $password = $_POST['password'] ?? '';
            $code = trim($_POST['code'] ?? '');
            if (!$user['totp_enabled']) {
                $error = 'Two-factor authentication is not enabled.';
            } elseif (!password_verify($password, $user['password_hash'])) {
                $error = 'Current password is incorrect.';
            } elseif (!verify_second_factor($pdo, $user, $code, true)) {
                $error = 'Invalid authentication or recovery code.';
            } else {
                $pdo->prepare(
                    "UPDATE users SET totp_secret = NULL, totp_enabled = 0, totp_last_step = NULL WHERE id = ?"
                )->execute([$userId]);
                $pdo->prepare("DELETE FROM user_recovery_codes WHERE user_id = ?")->execute([$userId]);
                $success = 'Two-factor authentication disabled.';
                $user = loadSecurityUser($pdo, $userId);
            }
        } elseif ($action === 'regenerate_recovery') {
            $password = $_POST['password'] ?? '';
            $code = trim($_POST['code'] ?? '');
            if (!$user['totp_enabled']) {
                $error = 'Two-factor authentication is not enabled.';
            } elseif (!password_verify($password, $user['password_hash'])) {
                $error = 'Current password is incorrect.';
            } else {
                $lastStep = $user['totp_last_step'] !== null ? (int)$user['totp_last_step'] : null;
                $step = totp_verify((string)$user['totp_secret'], $code, $lastStep, 1);
                if ($step === null) {
                    $error = 'Invalid authentication code.';
                } else {
                    $pdo->prepare("UPDATE users SET totp_last_step = ? WHERE id = ?")
                        ->execute([$step, $userId]);
                    $codes = recovery_generate_codes();
                    $pdo->prepare("DELETE FROM user_recovery_codes WHERE user_id = ?")->execute([$userId]);
                    $insert = $pdo->prepare(
                        "INSERT INTO user_recovery_codes (user_id, code_hash) VALUES (?, ?)"
                    );
                    foreach ($codes as $c) {
                        $insert->execute([$userId, password_hash(recovery_normalize($c), PASSWORD_DEFAULT)]);
                    }
                    $newRecoveryCodes = $codes;
                    $success = 'New recovery codes generated. Store them in a safe place — they will not be shown again.';
                    $user = loadSecurityUser($pdo, $userId);
                }
            }
        } else {
            $error = 'Unknown action.';
        }
    } catch (PDOException $e) {
        error_log('Security settings database error: ' . $e->getMessage());
        $error = 'Could not update security settings. Please try again later.';
    }
}

$issuer = 'Server Health';
$otpauthUri = $enrollSecret ? totp_otpauth_uri($issuer, $user['username'], $enrollSecret) : '';
$qrSvg = $otpauthUri ? totp_qr_svg($otpauthUri) : null;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Security Settings - Server Health</title>
    <link rel="icon" href="favicon.php?ts=<?php echo time(); ?>" type="image/svg+xml">
    <link rel="stylesheet" href="style.css">
</head>
<body class="subpage">
    <a href="index.php" class="sticky-back-btn">Back to Dashboard</a>
    <div class="login-container">
        <h1>Security Settings</h1>
        <p><strong>Two-factor authentication:</strong>
            <?php echo $user['totp_enabled'] ? 'Enabled' : 'Disabled'; ?>
        </p>

        <?php if ($error): ?>
            <p class="error"><?php echo htmlspecialchars($error); ?></p>
        <?php endif; ?>
        <?php if ($success): ?>
            <p class="success"><?php echo htmlspecialchars($success); ?></p>
        <?php endif; ?>

        <?php if ($newRecoveryCodes): ?>
            <h2>Recovery Codes</h2>
            <p>Each code can be used once if you lose access to your authenticator app.</p>
            <pre class="totp-secret"><?php echo htmlspecialchars(implode("\n", $newRecoveryCodes)); ?></pre>
        <?php endif; ?>

        <?php if (!$user['totp_enabled']): ?>
            <?php if ($enrollSecret): ?>
                <h2>Set Up Authenticator</h2>
                <?php if ($qrSvg): ?>
                    <p>Scan this QR code with your authenticator app (Google Authenticator, Authy, 1Password, etc.):</p>
                    <div class="qr-code"><?php echo $qrSvg; ?></div>
                <?php else: ?>
                    <p>Add this account to your authenticator app (Google Authenticator, Authy, 1Password, etc.)
                       by entering the secret key manually:</p>
                <?php endif; ?>
                <p>Or enter the secret key manually:</p>
                <pre class="totp-secret"><?php echo htmlspecialchars(totp_format_secret($enrollSecret)); ?></pre>
                <p>Or use this URI:</p>
                <pre class="totp-secret"><?php echo htmlspecialchars($otpauthUri); ?></pre>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                    <input type="hidden" name="action" value="confirm_enroll">
                    <input type="text" name="code" placeholder="6-digit code" autocomplete="one-time-code" required autofocus>
                    <button type="submit">Confirm and Enable</button>
                </form>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                    <input type="hidden" name="action" value="cancel_enroll">
                    <button type="submit">Cancel</button>
                </form>
            <?php else: ?>
                <p>Protect your account with a time-based one-time password (TOTP) from an authenticator app.</p>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                    <input type="hidden" name="action" value="start_enroll">
                    <button type="submit">Enable Two-Factor Authentication</button>
                </form>
            <?php endif; ?>
        <?php else: ?>
            <h2>Regenerate Recovery Codes</h2>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                <input type="hidden" name="action" value="regenerate_recovery">
                <input type="password" name="password" placeholder="Current Password" autocomplete="current-password" required>
                <input type="text" name="code" placeholder="6-digit code" autocomplete="one-time-code" required>
                <button type="submit">Generate New Recovery Codes</button>
            </form>

            <h2>Disable Two-Factor Authentication</h2>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                <input type="hidden" name="action" value="disable">
                <input type="password" name="password" placeholder="Current Password" autocomplete="current-password" required>
                <input type="text" name="code" placeholder="6-digit or recovery code" autocomplete="one-time-code" required>
                <button type="submit">Disable Two-Factor Authentication</button>
            </form>
        <?php endif; ?>
    </div>
</body>
</html>
