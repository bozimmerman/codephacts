<?php
/*
 Copyright 2025-2025 Bo Zimmerman
 
 Licensed under the Apache License, Version 2.0 (the "License");
 you may not use this file except in compliance with the License.
 You may obtain a copy of the License at
 
 http://www.apache.org/licenses/LICENSE-2.0
 
 Unless required by applicable law or agreed to in writing, software
 distributed under the License is distributed on an "AS IS" BASIS,
 WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
 See the License for the specific language governing permissions and
 limitations under the License.
 */
session_start();

$config = require __DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'conphig.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'login_throttle.php';

$error = null;
$throttle = login_throttle_status($config);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['password']))
{
    if ($throttle['blocked'])
    {
        // Do not evaluate the password while locked out.  This keeps failed
        // attempts from being a useful guessing oracle.
        http_response_code(429);
        header('Retry-After: ' . $throttle['retry_after']);
        $error = 'Too many failed login attempts. Try again in '
            . login_throttle_format_duration($throttle['retry_after']) . '.';
    }
    else
    {
        $submitted = is_string($_POST['password']) ? $_POST['password'] : '';
        $expected = isset($config['admin_password']) && is_string($config['admin_password'])
            ? $config['admin_password']
            : '';

        // hash_equals() avoids leaking the password through response timing.
        if ($expected !== '' && hash_equals($expected, $submitted))
        {
            login_throttle_reset($config);
            session_regenerate_id(true);
            $_SESSION['admin_logged_in'] = true;
            header('Location: index.php');
            exit;
        }

        $throttle = login_throttle_failure($config);
        if ($throttle['blocked'])
        {
            $error = 'Too many failed login attempts. Try again in '
                . login_throttle_format_duration($throttle['retry_after']) . '.';
        }
        else
        {
            $error = 'Invalid password. ' . $throttle['remaining']
                . ' attempt' . ($throttle['remaining'] === 1 ? '' : 's')
                . ' remaining before a temporary lockout.';
        }
    }
}
elseif ($throttle['blocked'])
{
    $error = 'Too many failed login attempts. Try again in '
        . login_throttle_format_duration($throttle['retry_after']) . '.';
}

header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Admin Login - CodePhacts</title>
    <meta name="robots" content="noindex, nofollow">
    <link rel="stylesheet" href="../public/style.css">
</head>
<body>
    <div class="login-box">
        <h2>CodePhacts Admin</h2>
        <?php if ($error): ?>
            <div class="error"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>
        <form method="POST">
            <input type="password" name="password" placeholder="Admin Password"
                autocomplete="current-password" required autofocus
                <?= $throttle['blocked'] ? 'disabled' : '' ?>>
            <button type="submit" <?= $throttle['blocked'] ? 'disabled' : '' ?>>Login</button>
        </form>
    </div>
    <footer style="text-align: center; padding: 20px; margin-top: 40px; font-size: 0.8em; color: #999;">
        <span>CodePhacts v<?= $config['version'] ?? '1.0.0' ?></span>
    </footer>
</body>
</html>