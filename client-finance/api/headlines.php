<?php
/**
 * client-finance/api/headlines.php
 *
 * GET -> { ok, headlines } for the Client Finance home screen. See headlines-core.php for the rules.
 */

declare(strict_types=1);

require_once __DIR__ . '/_util.php';
require_once __DIR__ . '/headlines-core.php';
require_once __DIR__ . '/../../relationships/api/db.php';
require_once __DIR__ . '/../../commissions/api/db.php';

client_finance_require_access();

try {
    set_time_limit(120); // adds up every customer's agreement on each request
    client_finance_respond(200, ['ok' => true, 'headlines' => client_finance_headlines_build(finance_recap_db(), commissions_db(), relationships_db())]);
} catch (Throwable $e) {
    client_finance_respond(500, ['ok' => false, 'error' => $e->getMessage()]);
}
