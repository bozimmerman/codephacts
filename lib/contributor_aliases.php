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
 * Contributor aliases are a display-time overlay.  They never modify the
 * commits table; every public page resolves raw commit_user values through
 * this map before grouping or displaying them.
 *
 * Aliases live in the contributor_aliases table so they are backed up and
 * restored with the rest of the database.  The table is created on demand so
 * existing installations do not need a separate migration step.
 */
function contributor_alias_table(): string
{
    return 'contributor_aliases';
}

/**
 * Create the alias table when it is missing.  The SQL is intentionally
 * limited to syntax shared by MySQL and SQLite.
 */
function contributor_alias_ensure_table($pdo): void
{
    $table = contributor_alias_table();
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS {$table} (
            alias VARCHAR(255) NOT NULL PRIMARY KEY,
            canonical VARCHAR(255) NOT NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        )
    ");
}

/**
 * Follow an alias chain to its final display name.
 *
 * Cycles are tolerated defensively: if one is found the last name reached is
 * returned instead of looping forever.
 */
function contributor_alias_resolve(string $name, array $aliases): string
{
    $seen = [];
    $current = $name;

    while (isset($aliases[$current]) && is_string($aliases[$current]))
    {
        $next = $aliases[$current];
        if ($next === $current || isset($seen[$next]))
            break;
        $seen[$current] = true;
        $current = $next;
    }

    return $current;
}

/**
 * Flatten chains and reject cycles.
 *
 * @throws RuntimeException when the map contains a cycle.
 */
function contributor_alias_normalize(array $aliases): array
{
    $clean = [];
    foreach ($aliases as $source => $target)
    {
        if (!is_string($source) || !is_string($target))
            continue;

        $source = trim($source);
        $target = trim($target);
        if ($source === '' || $target === '' || $source === $target)
            continue;
        $clean[$source] = $target;
    }

    $normalized = [];
    foreach (array_keys($clean) as $source)
    {
        $seen = [];
        $current = $source;

        while (isset($clean[$current]))
        {
            if (isset($seen[$current]))
                throw new RuntimeException('Contributor alias cycle detected involving "' . $source . '".');
            $seen[$current] = true;
            $current = $clean[$current];
        }

        if ($current !== $source)
            $normalized[$source] = $current;
    }

    ksort($normalized);
    return $normalized;
}

/**
 * Read the alias map, surfacing storage errors to the caller.
 *
 * @throws RuntimeException when the table cannot be read or contains a cycle.
 */
function contributor_alias_load_strict($pdo): array
{
    contributor_alias_ensure_table($pdo);

    $table = contributor_alias_table();
    $stmt = $pdo->query("SELECT alias, canonical FROM {$table}");
    $aliases = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row)
    {
        if (!isset($row['alias'], $row['canonical']))
            continue;
        $aliases[(string)$row['alias']] = (string)$row['canonical'];
    }

    return contributor_alias_normalize($aliases);
}

/**
 * Load aliases for display.  A database problem degrades to "no aliases"
 * rather than breaking every public page.
 */
function contributor_alias_load($pdo): array
{
    try
    {
        return contributor_alias_load_strict($pdo);
    }
    catch (Throwable $e)
    {
        error_log('CodePhacts contributor aliases: ' . $e->getMessage());
        return [];
    }
}

/**
 * Read-modify-write the alias table in a transaction.
 *
 * @param callable $mutator Receives the current map and returns the new map.
 * @return array The normalized map that was saved.
 * @throws RuntimeException on validation or database failure.
 */
function contributor_alias_update(callable $mutator, $pdo): array
{
    contributor_alias_ensure_table($pdo);

    $started = false;
    try
    {
        if (!$pdo->inTransaction())
        {
            $pdo->beginTransaction();
            $started = true;
        }

        $table = contributor_alias_table();
        $isMysql = ($pdo instanceof PDO)
            && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $select = "SELECT alias, canonical FROM {$table}" . ($isMysql ? ' FOR UPDATE' : '');
        $stmt = $pdo->query($select);

        $current = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row)
        {
            if (!isset($row['alias'], $row['canonical']))
                continue;
            $current[(string)$row['alias']] = (string)$row['canonical'];
        }

        $next = $mutator($current);
        if (!is_array($next))
            throw new RuntimeException('The contributor alias update did not return a map.');
        $next = contributor_alias_normalize($next);

        $pdo->exec("DELETE FROM {$table}");
        $insert = $pdo->prepare("
            INSERT INTO {$table} (alias, canonical, updated_at)
            VALUES (?, ?, CURRENT_TIMESTAMP)
        ");
        foreach ($next as $alias => $canonical)
            $insert->execute([$alias, $canonical]);

        if ($started)
            $pdo->commit();

        return $next;
    }
    catch (Throwable $e)
    {
        if ($started && $pdo->inTransaction())
            $pdo->rollBack();
        throw $e;
    }
}

/**
 * Return true when aliasing $source to $target would produce a loop.
 */
function contributor_alias_would_cycle(array $aliases, string $source, string $target): bool
{
    $seen = [];
    $current = $target;

    while (true)
    {
        if ($current === $source)
            return true;
        if (!isset($aliases[$current]))
            return false;
        if (isset($seen[$current]))
            return true;
        $seen[$current] = true;
        $current = $aliases[$current];
    }
}

/**
 * Group raw contributor names by their resolved display name.
 *
 * @return array<string, string[]> canonical name => raw names
 */
function contributor_alias_group(array $names, array $aliases): array
{
    $groups = [];
    foreach (array_unique($names) as $name)
    {
        if (!is_string($name) || $name === '')
            continue;
        $canonical = contributor_alias_resolve($name, $aliases);
        $groups[$canonical][] = $name;
    }
    ksort($groups);
    return $groups;
}
