<?php
/**
 * connectwise-company-guard.php (SolutionsHub repo root)
 *
 * Standing rule (Michael, 2026-11-25): a ConnectWise Company's Company ID
 * (API field `identifier`) and Account ID (API field `accountNumber`) must
 * NEVER change once saved. They may be set only when the Company is first
 * created (POST).
 *
 * Every write to an EXISTING Company record goes through these helpers:
 *   - register_cw_put_company_with_retry()      (register/api/customers.php)
 *   - register_cw_put_entity_with_retry()       (register/api/connectwise.php)
 *   - relationships_cw_put_company_with_retry() (relationships/api/connectwise.php)
 *   - relationships_cw_put_entity_with_retry()  (relationships/api/connectwise.php)
 *   - ratesheet_cw_put_company_with_retry()     (ratesheet/api/connectwise.php)
 *
 * Those helpers fetch the full record, overlay the fields to change and PUT
 * the whole thing back. ConnectWise requires `identifier` on a PUT, so the
 * two fields cannot simply be omitted; instead the guard
 *   1. takes both values ONLY from the live record just fetched (never from
 *      caller input) -- a caller passing a different value is refused;
 *   2. refuses to strip either field in a strip-and-retry loop (a stripped
 *      field could be reset to blank by the PUT);
 *   3. compares the record ConnectWise returns after the write and logs an
 *      error if either value differs from what was read before.
 *
 * Company creation (POST) is deliberately NOT routed through here.
 *
 * Pure functions only -- no ConnectWise calls, no output.
 */

declare(strict_types=1);

if (!function_exists('cw_company_protected_fields')) {

    /** API field names that are write-once on a Company. */
    function cw_company_protected_fields(): array
    {
        return ['identifier', 'accountNumber'];
    }

    function cw_company_is_protected_field(string $field): bool
    {
        return in_array($field, cw_company_protected_fields(), true);
    }

    /**
     * True for a single existing Company record path, e.g.
     * "/company/companies/6790" (optionally with a trailing slash or query
     * string). False for sub-resources (.../teams, .../sites) and lists.
     */
    function cw_company_is_company_record_path(string $path): bool
    {
        $path = (string) parse_url($path, PHP_URL_PATH);
        return preg_match('#^/?(v4_6_release/apis/3\.0/)?company/companies/[^/]+/?$#i', $path) === 1;
    }

    /**
     * Builds the PUT payload for an existing Company: $fieldsToSet overlaid
     * on the live record $full, with `identifier` and `accountNumber` always
     * taken from $full. Throws RuntimeException if $fieldsToSet tries to give
     * either a value different from the live one.
     */
    function cw_company_guard_build_payload(array $full, array $fieldsToSet, string $context = ''): array
    {
        foreach (cw_company_protected_fields() as $field) {
            if (!array_key_exists($field, $fieldsToSet)) {
                continue;
            }
            $live = $full[$field] ?? null;
            if ((string) $fieldsToSet[$field] !== (string) $live) {
                throw new RuntimeException(
                    'Refused: Company ' . $field . ' is write-once and may not be changed'
                    . ($context !== '' ? ' (' . $context . ')' : '') . '.'
                );
            }
        }
        $modified = $fieldsToSet + $full;
        foreach (cw_company_protected_fields() as $field) {
            if (array_key_exists($field, $full)) {
                $modified[$field] = $full[$field];
            } else {
                unset($modified[$field]);
            }
        }
        return $modified;
    }

    /**
     * Throws if a strip-and-retry loop is about to remove a protected field
     * from the payload.
     */
    function cw_company_guard_assert_strippable(string $field, string $context = ''): void
    {
        if (cw_company_is_protected_field($field)) {
            throw new RuntimeException(
                'Refused to strip Company ' . $field . ' and retry: it is write-once and a stripped field could be reset'
                . ($context !== '' ? ' (' . $context . ')' : '') . '.'
            );
        }
    }

    /**
     * After a write: compares the live record read BEFORE the write with the
     * record ConnectWise returned. Logs an error (and returns the list of
     * changed field names) if either protected value differs. Never throws,
     * so a logging problem can't mask a successful write.
     */
    function cw_company_guard_verify(array $before, $after, string $context = ''): array
    {
        $changed = [];
        if (!is_array($after)) {
            return $changed;
        }
        foreach (cw_company_protected_fields() as $field) {
            if (!array_key_exists($field, $before) || !array_key_exists($field, $after)) {
                continue;
            }
            if ((string) $before[$field] !== (string) $after[$field]) {
                $changed[] = $field;
                error_log(
                    'CW COMPANY GUARD ERROR: Company ' . ($before['id'] ?? '?') . ' ' . $field
                    . ' changed from "' . (string) $before[$field] . '" to "' . (string) $after[$field] . '"'
                    . ($context !== '' ? ' (' . $context . ')' : '') . ' -- restore it in ConnectWise.'
                );
            }
        }
        return $changed;
    }
}
