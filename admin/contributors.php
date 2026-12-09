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
$config = require_once 'auth.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'db.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'contributor_aliases.php';

$message = null;
$messageType = 'success';
$error = null;

if (empty($_SESSION['csrf_token']))
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
$csrfToken = $_SESSION['csrf_token'];

if (isset($_SESSION['contributor_flash']))
{
    $message = $_SESSION['contributor_flash']['message'] ?? null;
    $messageType = $_SESSION['contributor_flash']['type'] ?? 'success';
    unset($_SESSION['contributor_flash']);
}

$knownContributors = [];
$aliasMap = [];

try
{
    $pdo = getDatabase($config);
    $stmt = $pdo->query("
        SELECT commit_user, COUNT(*) AS commit_count
        FROM {$config['tables']['commits']}
        WHERE commit_user IS NOT NULL AND commit_user != '' AND processing_state = 'done'
        GROUP BY commit_user
        ORDER BY commit_user ASC
    ");
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row)
        $knownContributors[$row['commit_user']] = (int)$row['commit_count'];

    try
    {
        $aliasMap = contributor_alias_load_strict($pdo);
    }
    catch (Throwable $e)
    {
        $error = 'Contributor alias storage error: ' . $e->getMessage();
    }
}
catch (PDOException $e)
{
    $error = 'Database error: ' . $e->getMessage();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $error === null)
{
    if (!isset($_POST['csrf_token']) || !is_string($_POST['csrf_token'])
        || !hash_equals($csrfToken, $_POST['csrf_token']))
    {
        $error = 'Invalid security token. Please reload the page and try again.';
    }
    else
    {
        $action = isset($_POST['action']) && is_string($_POST['action']) ? $_POST['action'] : '';

        try
        {
            if ($action === 'add_aliases')
            {
                $canonical = isset($_POST['canonical']) && is_string($_POST['canonical'])
                    ? trim($_POST['canonical']) : '';
                $aliasInput = isset($_POST['aliases']) ? $_POST['aliases'] : [];
                if (!is_array($aliasInput))
                    $aliasInput = [$aliasInput];

                $aliasesToAdd = [];
                foreach ($aliasInput as $source)
                {
                    if (!is_string($source))
                        continue;
                    $source = trim($source);
                    if ($source !== '')
                        $aliasesToAdd[$source] = $source;
                }

                if ($canonical === '')
                    throw new RuntimeException('Choose the contributor to keep.');
                if (empty($aliasesToAdd))
                    throw new RuntimeException('Choose at least one contributor to alias.');

                $canonical = contributor_alias_resolve($canonical, $aliasMap);
                if (!isset($knownContributors[$canonical]) && !in_array($canonical, $aliasMap, true))
                    throw new RuntimeException('The selected contributor to keep is not known.');

                foreach ($aliasesToAdd as $source)
                {
                    if ($source === $canonical)
                        throw new RuntimeException('A contributor cannot be aliased to themselves.');
                    if (!isset($knownContributors[$source]) && !array_key_exists($source, $aliasMap))
                        throw new RuntimeException('Unknown contributor: ' . $source);
                }

                $aliasMap = contributor_alias_update(function(array $current) use ($aliasesToAdd, $canonical)
                {
                    foreach ($aliasesToAdd as $source)
                    {
                        if (contributor_alias_would_cycle($current, $source, $canonical))
                            throw new RuntimeException('That alias would create a loop.');
                        $current[$source] = $canonical;
                    }
                    return $current;
                }, $pdo);

                $_SESSION['contributor_flash'] = [
                    'type' => 'success',
                    'message' => count($aliasesToAdd) . ' contributor alias' . (count($aliasesToAdd) === 1 ? '' : 'es') . ' saved.'
                ];
                header('Location: contributors.php');
                exit;
            }

            if ($action === 'remove_alias')
            {
                $source = isset($_POST['source']) && is_string($_POST['source'])
                    ? trim($_POST['source']) : '';
                if ($source === '')
                    throw new RuntimeException('No alias was selected for removal.');
                if (!array_key_exists($source, $aliasMap))
                    throw new RuntimeException('That alias no longer exists.');

                $aliasMap = contributor_alias_update(function(array $current) use ($source)
                {
                    unset($current[$source]);
                    return $current;
                }, $pdo);

                $_SESSION['contributor_flash'] = [
                    'type' => 'success',
                    'message' => 'Alias for "' . $source . '" removed.'
                ];
                header('Location: contributors.php');
                exit;
            }

            throw new RuntimeException('Unknown action.');
        }
        catch (Throwable $e)
        {
            $error = $e->getMessage();
        }
    }
}

// Include aliases for names that are no longer in the current commit set so
// they can still be inspected or removed.
$aliasCandidates = $knownContributors;
foreach ($aliasMap as $source => $target)
{
    if (!isset($aliasCandidates[$source]))
        $aliasCandidates[$source] = 0;
    if (!isset($aliasCandidates[$target]))
        $aliasCandidates[$target] = 0;
}
ksort($aliasCandidates);

$canonicalNames = [];
foreach (array_keys($aliasCandidates) as $rawName)
    $canonicalNames[contributor_alias_resolve($rawName, $aliasMap)] = true;
ksort($canonicalNames);

$contributorGroups = contributor_alias_group(array_keys($aliasCandidates), $aliasMap);
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Manage Contributors - CodePhacts</title>
    <link rel="stylesheet" href="../public/style.css">
</head>
<body>
    <header>
        <div class="container">
            <div style="display: flex; align-items: center; justify-content: space-between;">
                <a href="index.php" style="text-decoration: none;">
                    <img src="../images/codephactsa.png" alt="CodePhacts Admin" style="height: 100px; display: block; margin: -30px 0;">
                </a>
                <nav>
                    <a href="index.php">Dashboard</a>
                    <a href="projects.php">Manage Projects</a>
                    <a href="contributors.php">Manage Contributors</a>
                    <a href="../public/index.php">View Public Site</a>
                    <a href="logout.php">Logout</a>
                </nav>
            </div>
        </div>
    </header>

    <div class="container">
        <?php if ($message): ?>
            <div class="<?= $messageType === 'error' ? 'error' : 'success' ?>"><?= htmlspecialchars($message) ?></div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="error"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>

        <div class="card">
            <h2>Manage Contributors</h2>
            <p>
                Alias one or more contributor names to a single display name. CodePhacts will then
                merge their commits, line counts, and charts, and every public page will show only
                the canonical name. The commits table is not modified.
            </p>
        </div>

        <div class="card">
            <h2>Create Aliases</h2>
            <?php if (empty($knownContributors)): ?>
                <p>No contributors have been discovered yet. Run a project update first.</p>
            <?php else: ?>
                <form method="POST">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="action" value="add_aliases">

                    <label for="canonical">Keep this contributor:</label>
                    <select name="canonical" id="canonical" required>
                        <option value="">— Select a contributor —</option>
                        <?php foreach (array_keys($canonicalNames) as $canonicalName): ?>
                            <option value="<?= htmlspecialchars($canonicalName) ?>"><?= htmlspecialchars($canonicalName) ?></option>
                        <?php endforeach; ?>
                    </select>

                    <label for="aliases">Alias these contributors to the one above:</label>
                    <select name="aliases[]" id="aliases" multiple size="10" required>
                        <?php foreach ($aliasCandidates as $aliasName => $commitCount): ?>
                            <?php $effectiveName = contributor_alias_resolve($aliasName, $aliasMap); ?>
                            <option value="<?= htmlspecialchars($aliasName) ?>">
                                <?= htmlspecialchars($aliasName) ?><?= $effectiveName !== $aliasName ? ' (currently shows as ' . htmlspecialchars($effectiveName) . ')' : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>

                    <p style="font-size: 0.85em; color: #6c757d; margin-top: 8px;">
                        Use Ctrl/Cmd-click (or Shift-click) to select more than one name.
                    </p>

                    <button type="submit" class="button">Save Aliases</button>
                </form>
            <?php endif; ?>
        </div>

        <div class="card">
            <h2>Current Aliases</h2>
            <?php if (empty($aliasMap)): ?>
                <p>No aliases configured.</p>
            <?php else: ?>
                <table>
                    <thead>
                        <tr>
                            <th>Alias</th>
                            <th>Shown As</th>
                            <th>Commits</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($aliasMap as $source => $target): ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($source) ?></strong></td>
                                <td><?= htmlspecialchars(contributor_alias_resolve($target, $aliasMap)) ?></td>
                                <td><?= number_format($knownContributors[$source] ?? 0) ?></td>
                                <td class="actions">
                                    <form method="POST" style="display: inline;"
                                          onsubmit="return confirm('Remove this alias?');">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                        <input type="hidden" name="action" value="remove_alias">
                                        <input type="hidden" name="source" value="<?= htmlspecialchars($source) ?>">
                                        <button type="submit" class="button danger">Remove</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>

        <div class="card">
            <h2>Known Contributors</h2>
            <?php if (empty($contributorGroups)): ?>
                <p>No contributors found.</p>
            <?php else: ?>
                <table>
                    <thead>
                        <tr>
                            <th>Display Name</th>
                            <th>Aliases</th>
                            <th>Commits</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($contributorGroups as $canonical => $rawNames): ?>
                            <?php
                            $groupCommits = 0;
                            $aliasesForGroup = [];
                            foreach ($rawNames as $rawName)
                            {
                                $groupCommits += $knownContributors[$rawName] ?? 0;
                                if ($rawName !== $canonical)
                                    $aliasesForGroup[] = $rawName;
                            }
                            ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($canonical) ?></strong></td>
                                <td>
                                    <?= empty($aliasesForGroup)
                                        ? '<span style="color: #6c757d;">None</span>'
                                        : htmlspecialchars(implode(', ', $aliasesForGroup)) ?>
                                </td>
                                <td><?= number_format($groupCommits) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    </div>

    <footer style="text-align: center; padding: 20px; margin-top: 40px; font-size: 0.8em; color: #999;">
        <span>CodePhacts v<?= $config['version'] ?? '1.0.0' ?></span>
    </footer>
</body>
</html>
