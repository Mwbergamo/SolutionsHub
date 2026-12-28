<?php
/**
 * relationships/api/cw-members-core.php
 *
 * Every CodeBlue employee with a ConnectWise login, as a to-do assignee -- added 2026-12-07 per
 * Michael: "Every connectwise user should be listed when creating To-Do's [in the Outlook add-in].
 * Currently it's only a few people. It needs to be every CodeBlue employee with a ConnectWise account."
 *
 * Source: ConnectWise Manage GET /system/members, cached in cw_members (db.php) so the add-in's
 * dropdown doesn't wait on ConnectWise. Kept: active members (inactiveFlag false) whose office email
 * is an @codebluetechnology.com address, minus API members (licenseClass 'A' -- integration logins
 * like the one this app itself uses, not people).
 *
 * Refreshed nightly by connectwise-cron.php, and on demand when the cache is more than 12 hours old
 * (relationships_cw_members_refresh_if_stale(), run by the add-in's roster action after it answers). A failed
 * refresh keeps the last good list.
 *
 * The 7-name fixed roster (relationships_todo_roster(), catalog.php) is unchanged and always
 * included, so nothing that already worked depends on ConnectWise being reachable.
 */

declare(strict_types=1);

require_once __DIR__ . '/_util.php';

const RELATIONSHIPS_CW_MEMBERS_EMAIL_DOMAIN = 'codebluetechnology.com';
const RELATIONSHIPS_CW_MEMBERS_MAX_AGE_SECONDS = 12 * 3600;

/**
 * Pulls /system/members and replaces cw_members. $fetch (tests) returns the raw member rows;
 * by default it is the live ConnectWise call. Returns the number of members kept.
 */
function relationships_cw_members_sync(PDO $pdo, ?callable $fetch = null): int
{
    if ($fetch === null) {
        require_once __DIR__ . '/connectwise.php';
        $fetch = static fn (): array => relationships_cw_list(
            '/system/members',
            'inactiveFlag=false',
            ['id', 'identifier', 'firstName', 'lastName', 'officeEmail', 'licenseClass', 'inactiveFlag'],
            1000
        );
    }
    $rows = $fetch();
    $keep = [];
    foreach ($rows as $m) {
        if (!is_array($m) || !isset($m['id']) || !empty($m['inactiveFlag'])) {
            continue;
        }
        if (strtoupper((string) ($m['licenseClass'] ?? '')) === 'A') {
            continue; // API member, not a person
        }
        $email = strtolower(trim((string) ($m['officeEmail'] ?? '')));
        if (!str_ends_with($email, '@' . RELATIONSHIPS_CW_MEMBERS_EMAIL_DOMAIN)) {
            continue;
        }
        $name = trim(preg_replace('/\s+/', ' ', trim((string) ($m['firstName'] ?? '')) . ' ' . trim((string) ($m['lastName'] ?? ''))) ?? '');
        if ($name === '') {
            continue;
        }
        $keep[(int) $m['id']] = ['id' => (int) $m['id'], 'identifier' => (string) ($m['identifier'] ?? ''), 'name' => $name, 'email' => trim((string) $m['officeEmail'])];
    }
    if (!$keep) {
        // An empty answer is far more likely a ConnectWise/permission problem than CodeBlue having no
        // staff -- keep the last good list rather than wiping everyone out of the dropdown.
        throw new RuntimeException('ConnectWise returned no active CodeBlue members.');
    }
    $pdo->beginTransaction();
    try {
        $pdo->exec('DELETE FROM cw_members');
        $ins = $pdo->prepare('INSERT INTO cw_members (cw_member_id, identifier, name, email, synced_at) VALUES (:id, :ident, :n, :e, :at)');
        $now = gmdate('Y-m-d H:i:s');
        foreach ($keep as $m) {
            $ins->execute([':id' => $m['id'], ':ident' => $m['identifier'], ':n' => $m['name'], ':e' => $m['email'], ':at' => $now]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    $pdo->prepare('INSERT INTO cw_sync_meta (key, value) VALUES (:k, :v) ON CONFLICT(key) DO UPDATE SET value = excluded.value')
        ->execute([':k' => 'cw_members_synced_at', ':v' => (string) time()]);
    return count($keep);
}

/** Refreshes the cache if it's older than 12 hours. Never throws: a failure just logs and keeps the cache. */
function relationships_cw_members_refresh_if_stale(PDO $pdo, ?callable $fetch = null): void
{
    $stmt = $pdo->prepare('SELECT value FROM cw_sync_meta WHERE key = :k');
    $stmt->execute([':k' => 'cw_members_synced_at']);
    $last = (int) ($stmt->fetchColumn() ?: 0);
    if ($last > 0 && time() - $last < RELATIONSHIPS_CW_MEMBERS_MAX_AGE_SECONDS) {
        return;
    }
    try {
        relationships_cw_members_sync($pdo, $fetch);
    } catch (Throwable $e) {
        error_log('[cw-members] refresh failed: ' . $e->getMessage());
        // Don't retry on every dropdown load while ConnectWise is down: wait an hour.
        try {
            $pdo->prepare('INSERT INTO cw_sync_meta (key, value) VALUES (:k, :v) ON CONFLICT(key) DO UPDATE SET value = excluded.value')
                ->execute([':k' => 'cw_members_synced_at', ':v' => (string) max($last, time() - RELATIONSHIPS_CW_MEMBERS_MAX_AGE_SECONDS + 3600)]);
        } catch (Throwable $e2) {
            error_log('[cw-members] could not record the failed refresh: ' . $e2->getMessage()); // e.g. database locked
        }
    }
}

/** True once at least one ConnectWise member has been cached. */
function relationships_cw_members_cached(PDO $pdo): bool
{
    return $pdo->query('SELECT 1 FROM cw_members LIMIT 1')->fetchColumn() !== false;
}

/**
 * Everyone a to-do can be assigned to: the fixed roster plus every cached ConnectWise member,
 * de-duplicated by name (case-insensitive; the fixed roster's spelling wins), A to Z.
 */
function relationships_todo_assignees(PDO $pdo): array
{
    $byKey = [];
    foreach (relationships_todo_roster() as $n) {
        $byKey[mb_strtolower($n)] = $n;
    }
    foreach ($pdo->query('SELECT name FROM cw_members')->fetchAll(PDO::FETCH_COLUMN) as $n) {
        $k = mb_strtolower((string) $n);
        if (!isset($byKey[$k])) {
            $byKey[$k] = (string) $n;
        }
    }
    $names = array_values($byKey);
    usort($names, static fn (string $a, string $b): int => strcasecmp($a, $b));
    return $names;
}

/** Exact name match against the fixed roster or the cached ConnectWise members. */
function relationships_todo_is_assignable(PDO $pdo, string $name): bool
{
    if ($name === '') {
        return false;
    }
    if (in_array($name, relationships_todo_roster(), true)) {
        return true;
    }
    $stmt = $pdo->prepare('SELECT 1 FROM cw_members WHERE name = :n LIMIT 1');
    $stmt->execute([':n' => $name]);
    return $stmt->fetchColumn() !== false;
}

/** A cached ConnectWise member's office email by exact name, or null. */
function relationships_cw_member_email_by_name(PDO $pdo, string $name): ?string
{
    $stmt = $pdo->prepare('SELECT email FROM cw_members WHERE name = :n ORDER BY cw_member_id LIMIT 1');
    $stmt->execute([':n' => $name]);
    $e = $stmt->fetchColumn();
    return $e === false || $e === '' ? null : (string) $e;
}
