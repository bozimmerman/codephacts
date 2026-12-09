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

/**
 * login_throttle.php
 *
 * File-backed admin login rate limiting. State is kept in the system temp
 * directory; state files contain timestamps and an IP hash, never passwords.
 */

function login_throttle_config(array $config): array
{
    $defaults = [
        'enabled'             => true,
        'max_attempts'        => 5,
        'window_seconds'      => 900,
        'lockout_seconds'     => 900,
        'max_lockout_seconds' => 3600,
        'escalate'            => true,
        'trust_proxy'         => false,
        'state_dir'           => null
    ];
    $configured = isset($config['login_throttle']) && is_array($config['login_throttle'])
        ? $config['login_throttle']
        : [];
    $settings = array_merge($defaults, $configured);

    // Never allow a zero/negative threshold, it would disable the feature by
    // accident and make every request look locked out.
    $settings['max_attempts'] = max(1, (int)$settings['max_attempts']);
    $settings['window_seconds'] = max(1, (int)$settings['window_seconds']);
    $settings['lockout_seconds'] = max(1, (int)$settings['lockout_seconds']);
    $settings['max_lockout_seconds'] = max($settings['lockout_seconds'], (int)$settings['max_lockout_seconds']);
    $settings['enabled'] = (bool)$settings['enabled'];
    $settings['escalate'] = (bool)$settings['escalate'];
    $settings['trust_proxy'] = (bool)$settings['trust_proxy'];

    return $settings;
}

/**
 * Collapse IPv6 addresses to their /64 network.
 *
 * A single IPv6 subscriber usually controls an entire /64, so keying the
 * throttle on the full address would let an attacker rotate addresses and
 * avoid the lockout.
 */
function login_throttle_normalize_ip(string $ip): string
{
    // IPv4-mapped IPv6 (::ffff:192.0.2.1) should behave like IPv4.
    if (stripos($ip, '::ffff:') === 0)
    {
        $mapped = substr($ip, 7);
        if (filter_var($mapped, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false)
            return $mapped;
    }

    $packed = @inet_pton($ip);
    if ($packed === false || strlen($packed) !== 16)
        return $ip;

    $network = substr($packed, 0, 8) . str_repeat("\0", 8);
    $normalized = @inet_ntop($network);
    return $normalized === false ? $ip : $normalized;
}

/**
 * Return the client IP used as the throttle key.
 *
 * REMOTE_ADDR is used by default because it cannot be forged by the client.
 * Set login_throttle.trust_proxy to true only when CodePhacts runs behind a
 * reverse proxy that overwrites the forwarding headers.
 */
function login_throttle_client_ip(array $config): string
{
    $settings = login_throttle_config($config);

    $ip = '';
    if ($settings['trust_proxy'])
    {
        $headers = ['HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP'];
        foreach ($headers as $header)
        {
            if (empty($_SERVER[$header]))
                continue;
            $parts = explode(',', $_SERVER[$header]);
            $candidate = trim($parts[0]);
            if (filter_var($candidate, FILTER_VALIDATE_IP) !== false)
            {
                $ip = $candidate;
                break;
            }
        }
    }

    if ($ip === '')
    {
        $ip = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';
        if (filter_var($ip, FILTER_VALIDATE_IP) === false)
            $ip = 'unknown';
    }

    return login_throttle_normalize_ip($ip);
}

/**
 * Find (and create if necessary) a writable directory for throttle state.
 */
function login_throttle_state_dir(array $config): string
{
    $settings = login_throttle_config($config);
    $appRoot = dirname(__DIR__);

    $tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR
        . 'codephacts-login-attempts-' . substr(hash('sha256', $appRoot), 0, 12);

    $candidates = [];
    if (!empty($settings['state_dir']))
        $candidates[] = rtrim($settings['state_dir'], DIRECTORY_SEPARATOR);
    $candidates[] = $tempDir;

    foreach ($candidates as $dir)
    {
        if (!is_dir($dir))
            @mkdir($dir, 0700, true);

        if (is_dir($dir) && is_writable($dir))
            return $dir;
    }

    error_log('CodePhacts login throttle: no writable state directory available.');
    return '';
}

/**
 * Open the state file for an IP and acquire an exclusive lock.
 *
 * @param bool $create When false, do not create a state file just to read it.
 * @return array|null ['fp','data','file','ip','settings'] or null on failure
 */
function login_throttle_open(array $config, bool $create = true)
{
    $settings = login_throttle_config($config);
    if (!$settings['enabled'])
        return null;

    $dir = login_throttle_state_dir($config);
    if ($dir === '')
        return null;

    $ip = login_throttle_client_ip($config);
    $file = $dir . DIRECTORY_SEPARATOR . 'ip-' . hash('sha256', $ip) . '.json';

    if (!$create && !is_file($file))
        return null;

    $fp = @fopen($file, 'c+');
    if ($fp === false)
    {
        error_log('CodePhacts login throttle: unable to open ' . $file);
        return null;
    }

    if (!@flock($fp, LOCK_EX))
    {
        fclose($fp);
        return null;
    }

    rewind($fp);
    $raw = stream_get_contents($fp);
    $data = json_decode(is_string($raw) ? $raw : '', true);
    if (!is_array($data))
        $data = [];

    $failures = [];
    if (isset($data['failures']) && is_array($data['failures']))
    {
        foreach ($data['failures'] as $timestamp)
        {
            if (is_numeric($timestamp))
                $failures[] = (int)$timestamp;
        }
    }

    $data = [
        'failures'     => $failures,
        'locked_until' => isset($data['locked_until']) ? (int)$data['locked_until'] : 0,
        'lockouts'     => isset($data['lockouts']) ? (int)$data['lockouts'] : 0
    ];

    return [
        'fp'       => $fp,
        'data'     => $data,
        'file'     => $file,
        'ip'       => $ip,
        'settings' => $settings
    ];
}

function login_throttle_save(array $context, bool $write): void
{
    if ($write)
    {
        rewind($context['fp']);
        if (ftruncate($context['fp'], 0))
        {
            fwrite($context['fp'], json_encode($context['data']));
            fflush($context['fp']);
        }
    }
    flock($context['fp'], LOCK_UN);
    fclose($context['fp']);
}

/**
 * Remove attempts that fell out of the observation window.
 */
function login_throttle_prune_failures(array &$context): bool
{
    $now = time();
    $windowStart = $now - $context['settings']['window_seconds'];
    $before = count($context['data']['failures']);

    $context['data']['failures'] = array_values(array_filter(
        $context['data']['failures'],
        function ($timestamp) use ($windowStart)
        {
            return $timestamp > $windowStart;
        }
    ));

    return count($context['data']['failures']) !== $before;
}

function login_throttle_result(array $context): array
{
    $now = time();
    $lockedUntil = $context['data']['locked_until'];
    $blocked = $lockedUntil > $now;

    return [
        'blocked'     => $blocked,
        'attempts'    => count($context['data']['failures']),
        'remaining'   => max(0, $context['settings']['max_attempts'] - count($context['data']['failures'])),
        'retry_after' => $blocked ? ($lockedUntil - $now) : 0,
        'ip'          => $context['ip']
    ];
}

/**
 * Current throttle state for the requesting client.
 */
function login_throttle_status(array $config): array
{
    $settings = login_throttle_config($config);
    $result = [
        'blocked'     => false,
        'attempts'    => 0,
        'remaining'   => $settings['max_attempts'],
        'retry_after' => 0,
        'ip'          => ''
    ];

    $context = login_throttle_open($config, false);
    if ($context === null)
        return $result;

    $changed = login_throttle_prune_failures($context);

    // A lockout has expired: start a fresh observation window.  The lockout
    // counter is retained so repeated offences escalate.
    if ($context['data']['locked_until'] > 0 && $context['data']['locked_until'] <= time())
    {
        $context['data']['locked_until'] = 0;
        $context['data']['failures'] = [];
        $changed = true;
    }

    $result = login_throttle_result($context);
    login_throttle_save($context, $changed);
    login_throttle_maybe_prune_files($context['file'], $config);

    return $result;
}

/**
 * Record one failed login attempt.
 *
 * When max_attempts is reached the client is locked out.  Additional failed
 * logins while locked out are not counted again (the caller should skip the
 * password check entirely while blocked).
 */
function login_throttle_failure(array $config): array
{
    $settings = login_throttle_config($config);
    $fallback = [
        'blocked'     => false,
        'attempts'    => 0,
        'remaining'   => $settings['max_attempts'],
        'retry_after' => 0,
        'ip'          => login_throttle_client_ip($config)
    ];

    if (!$settings['enabled'])
        return $fallback;

    $context = login_throttle_open($config);
    if ($context === null)
        return $fallback;

    login_throttle_prune_failures($context);

    // Another request may have locked this client while this one was waiting
    // for the state file.  Do not extend the lockout in that case.
    if ($context['data']['locked_until'] > time())
    {
        $result = login_throttle_result($context);
        login_throttle_save($context, false);
        login_throttle_maybe_prune_files($context['file'], $config);
        return $result;
    }

    $now = time();
    $context['data']['failures'][] = $now;

    if (count($context['data']['failures']) >= $settings['max_attempts'])
    {
        $context['data']['lockouts']++;
        $duration = $settings['lockout_seconds'];

        if ($settings['escalate'])
        {
            $exponent = min(max(0, $context['data']['lockouts'] - 1), 20);
            $duration = min(
                $settings['max_lockout_seconds'],
                $settings['lockout_seconds'] * (2 ** $exponent)
            );
        }

        $context['data']['locked_until'] = $now + $duration;
        $context['data']['failures'] = [];

        error_log('CodePhacts admin login: locked out ' . $context['ip']
            . ' for ' . $duration . ' seconds after repeated failures.');
    }

    $result = login_throttle_result($context);
    login_throttle_save($context, true);
    login_throttle_maybe_prune_files($context['file'], $config);

    return $result;
}

/**
 * Clear all throttle state for the requesting client (called on success).
 */
function login_throttle_reset(array $config): void
{
    $settings = login_throttle_config($config);
    if (!$settings['enabled'])
        return;

    $context = login_throttle_open($config, false);
    if ($context === null)
        return;

    $context['data'] = [
        'failures'     => [],
        'locked_until' => 0,
        'lockouts'     => 0
    ];
    login_throttle_save($context, true);
}

/**
 * Occasionally delete state files that have not been touched recently.
 */
function login_throttle_maybe_prune_files(string $currentFile, array $config): void
{
    // Only run on roughly 1 in 50 requests to keep the hot path cheap.
    try
    {
        if (random_int(1, 50) !== 1)
            return;
    }
    catch (Exception $e)
    {
        return;
    }

    $settings = login_throttle_config($config);
    $maxAge = max(
        86400,
        $settings['window_seconds'],
        $settings['max_lockout_seconds']
    );
    $cutoff = time() - $maxAge;
    $files = glob(dirname($currentFile) . DIRECTORY_SEPARATOR . 'ip-*.json');
    if (!is_array($files))
        return;

    $survivors = [];
    foreach ($files as $file)
    {
        if ($file === $currentFile)
        {
            $survivors[] = [$file, PHP_INT_MAX];
            continue;
        }
        $mtime = @filemtime($file);
        if ($mtime === false)
            continue;
        if ($mtime < $cutoff)
        {
            @unlink($file);
            continue;
        }
        $survivors[] = [$file, $mtime];
    }

    // Defend against an attacker cycling through many source addresses.
    $maxFiles = 5000;
    if (count($survivors) > $maxFiles)
    {
        usort($survivors, function ($a, $b)
        {
            return $a[1] <=> $b[1];
        });
        $remove = count($survivors) - $maxFiles;
        for ($i = 0; $i < $remove; $i++)
        {
            if ($survivors[$i][0] !== $currentFile)
                @unlink($survivors[$i][0]);
        }
    }
}

/**
 * Human readable duration, e.g. "15 minutes".
 */
function login_throttle_format_duration(int $seconds): string
{
    if ($seconds <= 1)
        return 'a moment';

    if ($seconds < 60)
        return $seconds . ' seconds';

    $minutes = (int)ceil($seconds / 60);
    if ($minutes < 60)
        return $minutes . ' minute' . ($minutes === 1 ? '' : 's');

    $hours = (int)ceil($minutes / 60);
    if ($hours < 24)
        return $hours . ' hour' . ($hours === 1 ? '' : 's');

    $days = (int)ceil($hours / 24);
    return $days . ' day' . ($days === 1 ? '' : 's');
}
