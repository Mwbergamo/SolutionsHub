<?php
/**
 * relationships/api/sherweb-config.sample.php
 *
 * Copy this file to relationships/api/sherweb-config.php on the SERVER
 * (not in git -- sherweb-config.php is listed in .gitignore) and fill in the
 * real values there. Never commit them, and never paste them into chat,
 * tickets or screenshots.
 *
 * Where the values come from: Sherweb Partner Portal (Cumulus) -> Security
 * -> APIs. Create a new key named e.g. "Solutions Hub" (don't reuse the
 * CIPP / Gradient / IT Glue / Pia keys -- each integration gets its own so
 * one can be revoked without breaking the others). The row gives you:
 *   - Client ID        -> client_id
 *   - Client Secret    -> client_secret   (shown once, at creation)
 *   - Subscription Key -> subscription_key
 *
 * Access is READ-ONLY by design in this app: it only calls GetCustomers,
 * GetCustomerSubscriptionsDetails, GetCustomerCatalog and
 * GetCustomerCatalogItemsPricingInformation (a POST, but read-only).
 * Nothing here changes a license quantity, places an order or cancels a
 * subscription.
 *
 * Sherweb limits (developers.sherweb.com/docs/limits): 3 concurrent
 * requests, 100 requests/minute and 10,000/day per API, and no calls from
 * a web browser (CORS) -- which is why this runs server-side and the sync
 * paces itself (see sherweb-core.php).
 */

return [
    'client_id' => 'REPLACE_ME',
    'client_secret' => 'REPLACE_ME',
    'subscription_key' => 'REPLACE_ME',

    // Optional. Defaults shown.
    // 'base_url' => 'https://api.sherweb.com',

    // How many days ahead a renewal raises a "schedule a meeting" card.
    // 'warning_days' => 30,

    // Commitment terms that raise a card. Monthly terms are left out on
    // purpose: they renew every month, so every client with a monthly
    // license would sit on the board permanently. Add 'Monthly' here if
    // you want them anyway. (Monthly subscriptions still show on each
    // client's own Microsoft 365 Licenses card.)
    // 'alert_term_types' => ['Annual', 'Biennial', 'Triennial'],

    // Only Microsoft products raise cards (Sherweb also resells Acronis,
    // Keeper, etc.). Set false to include every vendor.
    // 'microsoft_only' => true,

    // Provided Licenses (Solutions Hub > IT Services): the Sherweb customer
    // id (a GUID, from Cumulus) whose catalog and price list reps quote
    // from. Sherweb only publishes catalogs per customer, so pick one on
    // your standard price list -- your own internal tenant is ideal. Left
    // blank, the first active Sherweb customer is used.
    // 'catalog_customer_id' => '',
];
