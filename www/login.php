<?php
require_once 'config.php';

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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $clientIp = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    try {
        $pdo = getDB();

        // Occasionally prune old attempt rows (keep the table small).
        if (random_int(1, 100) === 1) {
            $pdo->exec("DELETE FROM login_attempts WHERE attempted_at < NOW() - INTERVAL 1 DAY");
        }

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
                $log = $pdo->prepare("INSERT INTO login_attempts (ip, username, success) VALUES (?, ?, 0)");
                $log->execute([$clientIp, $username]);
                error_log("Login rate limit hit for '{$username}' from {$clientIp}");
            } else {
                $stmt = $pdo->prepare("SELECT id, password_hash, is_admin FROM users WHERE username = ?");
                $stmt->execute([$username]);
                $user = $stmt->fetch(PDO::FETCH_ASSOC);

                // Always run password_verify to avoid timing differences between
                // existing and non-existing usernames.
                $hashToCheck = $user ? $user['password_hash'] : $dummyHash;
                $passwordOk = password_verify($password, $hashToCheck);

                if ($user && $passwordOk) {
                    $pdo->prepare("INSERT INTO login_attempts (ip, username, success) VALUES (?, ?, 1)")
                        ->execute([$clientIp, $username]);
                    // Invalidate any pre-login session ID (session fixation protection).
                    session_regenerate_id(true);
                    $_SESSION['user_id'] = $user['id'];
                    $_SESSION['username'] = $username;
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
    } catch (PDOException $e) {
        error_log('Login database error: ' . $e->getMessage());
        $error = 'Login is temporarily unavailable. Please try again later.';
    }
}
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
        <h1>Server Health Monitor</h1>
        <form method="post">
            <input type="text" name="username" placeholder="Username" required>
            <input type="password" name="password" placeholder="Password" required>
            <button type="submit">Login</button>
            <?php if ($error): ?>
                <p class="error"><?php echo htmlspecialchars($error); ?></p>
            <?php endif; ?>
        </form>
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