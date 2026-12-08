<?php

/*
|--------------------------------------------------------------------------
| Accurate Online integration
|--------------------------------------------------------------------------
|
| Approved invoices are pushed to Accurate as Sales Invoices, and Sales
| Receipts entered in Accurate are pulled back to update invoice payment.
| Everything is OFF by default. Credentials live in .env only — never here.
|
| Auth uses Accurate "API Token": Bearer token + X-Api-Timestamp +
| X-Api-Signature (HMAC-SHA256 of the timestamp, keyed with the Signature
| Secret). The database host is discovered via /api/api-token.do and cached.
*/

$jsonMap = static function (?string $raw): array {
    if ($raw === null || trim($raw) === '') {
        return [];
    }

    $decoded = json_decode($raw, true);

    return is_array($decoded) ? $decoded : [];
};

return [
    // Master switch. When false nothing is queued, sent, or pulled.
    'enabled' => (bool) env('ACCURATE_ENABLED', false),

    // Queue invoices on approval and send them (scheduler accurate:push-invoices).
    'push_enabled' => (bool) env('ACCURATE_PUSH_ENABLED', false),

    // Pull Sales Receipts back into ERP (scheduler accurate:pull-receipts).
    'pull_enabled' => (bool) env('ACCURATE_PULL_ENABLED', false),

    'account_url' => rtrim((string) env('ACCURATE_ACCOUNT_URL', 'https://account.accurate.id'), '/'),

    // Optional fixed database host (e.g. https://zeus.accurate.id). Empty = discover.
    'host' => env('ACCURATE_HOST'),

    'api_token' => env('ACCURATE_API_TOKEN'),
    'signature_secret' => env('ACCURATE_SIGNATURE_SECRET'),

    'timeout' => (int) env('ACCURATE_TIMEOUT', 30),

    // Accurate allows 8 requests/second per token; keep a gap between calls.
    'min_interval_ms' => (int) env('ACCURATE_MIN_INTERVAL_MS', 150),

    // Send the ERP invoice number as the Accurate invoice number. Also lets a
    // retry find an invoice that was saved but whose response was lost.
    'use_erp_number' => (bool) env('ACCURATE_USE_ERP_NUMBER', true),

    // Item source for rental lines: "rental_code" (master_rentals.rental_code)
    // or "default" (always ACCURATE_DEFAULT_ITEM_NO).
    'item_source' => env('ACCURATE_ITEM_SOURCE', 'rental_code'),

    // Item used for manual lines, header-only invoices, and rental lines with
    // no code. Empty = such invoices fail with a clear mapping error.
    'default_item_no' => env('ACCURATE_DEFAULT_ITEM_NO'),

    // ERP branch code => Accurate branch name, as JSON: {"JKT":"Jakarta","SBY":"Surabaya"}.
    // Branch codes not listed are sent without a branch.
    'branch_map' => $jsonMap(env('ACCURATE_BRANCH_MAP')),

    // Create the invoice's customer in Accurate (number = ERP customer_code)
    // when it does not exist there yet. Existing Accurate customers are never
    // changed. Off = the customer must already exist in Accurate.
    'auto_create_customer' => (bool) env('ACCURATE_AUTO_CREATE_CUSTOMER', false),

    // Invoices dated before this date (Y-m-d) are not sent automatically.
    'send_from_date' => env('ACCURATE_SEND_FROM_DATE'),

    'max_attempts' => (int) env('ACCURATE_MAX_ATTEMPTS', 8),
    'push_batch_size' => (int) env('ACCURATE_PUSH_BATCH', 50),

    // Accurate total vs ERP grand_total difference (Rupiah) that is flagged.
    'total_tolerance' => (float) env('ACCURATE_TOTAL_TOLERANCE', 1),

    // Receipt polling: re-read this many minutes before the last cursor, and
    // look back this many days on the very first run.
    'receipt_overlap_minutes' => (int) env('ACCURATE_RECEIPT_OVERLAP_MINUTES', 10),
    'receipt_initial_lookback_days' => (int) env('ACCURATE_RECEIPT_LOOKBACK_DAYS', 7),
    'receipt_page_size' => (int) env('ACCURATE_RECEIPT_PAGE_SIZE', 100),
];
