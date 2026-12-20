<?php
require_once 'config.php';
require_once 'totp.php';

if (isLoggedIn()) {
    header('Location: index.php');
    exit;
}

$error = '';

// Brute-force protection: sliding window of failed attempts.
$maxFailsPerUser = 5;
$maxFailsPerIp = 20;
$lockoutMinutes = 15;
// Valid bcrypt hash used to keep timing constant when the user does not exist.
$dummyHash = '$2y$12$72vp2.9JkyOHPTYaO3eC/uJmmXltLjAfmMDL0eYSC3ihQF38Bwzvm';

// Expire stale pending 2FA sessions after 5 minutes.
if (!empty($_SESSION['2fa_pending']) && (time() - (int)($_SESSION['2fa_started'] ?? 0)) > 300) {
    unset($_SESSION['2fa_pending'], $_SESSION['2fa_started']);
}

// Allow the user to abandon the 2FA step and return to the password form.
if (isset($_GET['cancel'])) {
    unset($_SESSION['2fa_pending'], $_SESSION['2fa_started']);
    header('Location: login.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $clientIp = $_SERVER['REMOTE_ADDR'] ?? 'unknown';

    try {
        $pdo = getDB();

        // Occasionally prune old attempt rows (keep the table small).
        if (random_int(1, 100) === 1) {
            $pdo->exec("DELETE FROM login_attempts WHERE attempted_at < NOW() - INTERVAL 1 DAY");
        }

        if (!empty($_SESSION['2fa_pending'])) {
            // Step 2: verify the TOTP or recovery code.
            $pending = $_SESSION['2fa_pending'];
            $username = $pending['username'];
            $code = trim($_POST['code'] ?? '');

            $stmt = $pdo->prepare(
                "SELECT
                    COALESCE(SUM(username = ?), 0) AS user_fails,
                    COALESCE(SUM(ip = ?), 0) AS ip_fails
                 FROM login_attempts
                 WHERE success = 0
                   AND attempted_at > NOW() - INTERVAL {$lockoutMinutes} MINUTE"
            );
            $stmt->execute([$username, $clientIp]);
            $fails = $stmt->fetch(PDO::FETCH_ASSOC);

            if ((int)$fails['user_fails'] >= $maxFailsPerUser || (int)$fails['ip_fails'] >= $maxFailsPerIp) {
                $error = "Too many failed login attempts. Please try again in {$lockoutMinutes} minutes.";
                $pdo->prepare("INSERT INTO login_attempts (ip, username, success) VALUES (?, ?, 0)")
                    ->execute([$clientIp, $username]);
                error_log("Login rate limit hit for '{$username}' from {$clientIp}");
            } elseif ($code === '') {
                $error = 'Please enter your authentication code.';
            } else {
                $stmt = $pdo->prepare(
                    "SELECT id, username, is_admin, totp_secret, totp_enabled, totp_last_step
                     FROM users WHERE id = ? AND totp_enabled = 1"
                );
                $stmt->execute([$pending['user_id']]);
                $user = $stmt->fetch(PDO::FETCH_ASSOC);

                if ($user && verify_second_factor($pdo, $user, $code, true)) {
                    $pdo->prepare("INSERT INTO login_attempts (ip, username, success) VALUES (?, ?, 1)")
                        ->execute([$clientIp, $username]);
                    unset($_SESSION['2fa_pending'], $_SESSION['2fa_started']);
                    // Invalidate the pre-login session ID (session fixation protection).
                    session_regenerate_id(true);
                    $_SESSION['user_id'] = $user['id'];
                    $_SESSION['username'] = $user['username'];
                    $_SESSION['is_admin'] = (bool)$user['is_admin'];
                    header('Location: index.php');
                    exit;
                }

                $pdo->prepare("INSERT INTO login_attempts (ip, username, success) VALUES (?, ?, 0)")
                    ->execute([$clientIp, $username]);
                error_log("Failed 2FA code for '{$username}' from {$clientIp}");
                $error = 'Invalid authentication code.';
            }
        } else {
            // Step 1: username and password.
            $username = trim($_POST['username'] ?? '');
            $password = $_POST['password'] ?? '';

            if ($username && $password) {
                $stmt = $pdo->prepare(
                    "SELECT
                        COALESCE(SUM(username = ?), 0) AS user_fails,
                        COALESCE(SUM(ip = ?), 0) AS ip_fails
                     FROM login_attempts
                     WHERE success = 0
                       AND attempted_at > NOW() - INTERVAL {$lockoutMinutes} MINUTE"
                );
                $stmt->execute([$username, $clientIp]);
                $fails = $stmt->fetch(PDO::FETCH_ASSOC);

                if ((int)$fails['user_fails'] >= $maxFailsPerUser || (int)$fails['ip_fails'] >= $maxFailsPerIp) {
                    $error = "Too many failed login attempts. Please try again in {$lockoutMinutes} minutes.";
                    $pdo->prepare("INSERT INTO login_attempts (ip, username, success) VALUES (?, ?, 0)")
                        ->execute([$clientIp, $username]);
                    error_log("Login rate limit hit for '{$username}' from {$clientIp}");
                } else {
                    $stmt = $pdo->prepare(
                        "SELECT id, username, password_hash, is_admin, totp_secret, totp_enabled
                         FROM users WHERE username = ?"
                    );
                    $stmt->execute([$username]);
                    $user = $stmt->fetch(PDO::FETCH_ASSOC);

                    // Always run password_verify to avoid timing differences between
                    // existing and non-existing usernames.
                    $hashToCheck = $user ? $user['password_hash'] : $dummyHash;
                    $passwordOk = password_verify($password, $hashToCheck);

                    if ($user && $passwordOk) {
                        $pdo->prepare("INSERT INTO login_attempts (ip, username, success) VALUES (?, ?, 1)")
                            ->execute([$clientIp, $username]);

                        if (!empty($user['totp_enabled']) && !empty($user['totp_secret'])) {
                            // Password OK, now require the second factor.
                            session_regenerate_id(true);
                            $_SESSION['2fa_pending'] = [
                                'user_id' => (int)$user['id'],
                                'username' => $user['username'],
                            ];
                            $_SESSION['2fa_started'] = time();
                            header('Location: login.php');
                            exit;
                        }

                        // Invalidate any pre-login session ID (session fixation protection).
                        session_regenerate_id(true);
                        $_SESSION['user_id'] = $user['id'];
                        $_SESSION['username'] = $user['username'];
                        $_SESSION['is_admin'] = (bool)$user['is_admin'];
                        header('Location: index.php');
                        exit;
                    }

                    $pdo->prepare("INSERT INTO login_attempts (ip, username, success) VALUES (?, ?, 0)")
                        ->execute([$clientIp, $username]);
                    error_log("Failed login for '{$username}' from {$clientIp}");
                    $error = 'Invalid username or password';
                }
            } else {
                $error = 'Please enter username and password';
            }
        }
    } catch (PDOException $e) {
        error_log('Login database error: ' . $e->getMessage());
        $error = 'Login is temporarily unavailable. Please try again later.';
    }
}

$twoFactorPending = !empty($_SESSION['2fa_pending']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login - Server Health</title>
    <link rel="icon" href="favicon.php?ts=<?php echo time(); ?>" type="image/svg+xml">
    <link rel="stylesheet" href="style.css">
</head>
<body>
    <div class="login-container">
        <h1><?php echo $twoFactorPending ? 'Two-Factor Authentication' : 'Server Health Monitor'; ?></h1>
        <?php if ($twoFactorPending): ?>
        <form method="post">
            <p>Enter the 6-digit code from your authenticator app, or a recovery code.</p>
            <input type="text" name="code" placeholder="6-digit code or recovery code" autocomplete="one-time-code" required autofocus>
            <button type="submit">Verify</button>
            <?php if ($error): ?>
                <p class="error"><?php echo htmlspecialchars($error); ?></p>
            <?php endif; ?>
        </form>
        <p class="login-alt-link"><a href="login.php?cancel=1">Back to password login</a></p>
        <?php else: ?>
        <form method="post">
            <input type="text" name="username" placeholder="Username" autocomplete="username" required>
            <input type="password" name="password" placeholder="Password" autocomplete="current-password" required>
            <button type="submit">Login</button>
            <?php if ($error): ?>
                <p class="error"><?php echo htmlspecialchars($error); ?></p>
            <?php endif; ?>
        </form>
        <?php endif; ?>
    </div>

    <script>
    document.addEventListener('DOMContentLoaded', function() {
        const form = document.querySelector('form');
        const errorP = document.querySelector('.error');

        form.addEventListener('submit', function(e) {
            e.preventDefault();
            
            const formData = new FormData(this);
            
            fetch('login.php', {
                method: 'POST',
                body: formData
            })
            .then(response => {
                if (response.redirected) {
                    window.location.href = response.url;
                } else {
                    return response.text();
                }
            })
            .then(html => {
                if (html) {
                    const tempDiv = document.createElement('div');
                    tempDiv.innerHTML = html;
                    const newError = tempDiv.querySelector('.error');
                    if (newError) {
                        let ep = errorP || form.querySelector('.error');
                        if (!ep) {
                            ep = document.createElement('p');
                            ep.className = 'error';
                            form.appendChild(ep);
                        }
                        ep.textContent = newError.textContent;
                        ep.style.display = 'block';
                    }
                }
            })
            .catch(err => {
                console.error('Error:', err);
                let ep = errorP || form.querySelector('.error');
                if (!ep) {
                    ep = document.createElement('p');
                    ep.className = 'error';
                    form.appendChild(ep);
                }
                ep.textContent = 'An error occurred. Please try again.';
                ep.style.display = 'block';
            });
        });
    });
    </script>
</body>
</html>