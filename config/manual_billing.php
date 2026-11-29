<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Public path to GCash QR image (under /public)
    |--------------------------------------------------------------------------
    */
    'gcash_qr_path' => env('MANUAL_BILLING_GCASH_QR_PATH', '/images/gcash-qr.svg'),

    'currency_code' => 'PHP',

    'currency_symbol' => '₱',

    /*
    |--------------------------------------------------------------------------
    | Show legacy GCash reference flow on servicing payment page (UI + POST accepted)
    |--------------------------------------------------------------------------
    |
    | When false, only PayMongo QR Ph checkout is surfaced; billing.servicing.manual_gcash
    | returns HTTP 403 to prevent bypass via crafted requests.
    |
    */
    'show_manual_gcash_section' => env('MANUAL_BILLING_SHOW_MANUAL_GCASH', false),

    /*
    |--------------------------------------------------------------------------
    | Basic tier bundled QR Ph (Vue @assets, no PayMongo PaymentIntent)
    |--------------------------------------------------------------------------
    |
    | service_tiers.slug matched case-insensitively; that tier gets a fixed
    | qr image in Billing/Gcash instead of Generate QR Ph API checkout.
    |
    */
    'servicing_basic_tier_slug' => env('SERVICING_BASIC_TIER_SLUG', 'basic'),

    /*
    |--------------------------------------------------------------------------
    | (Historical) tiers excluded from Billing/Gcash picker on first migration
    |--------------------------------------------------------------------------
    |
    | Was read exactly once, by the migration that added service_tiers.shown_on_billing, to seed
    | which tiers started hidden. That migration has already run; this list does nothing now.
    | Whether a plan shows on the billing page is set per-tier by super admins on the Plans page
    | (service_tiers.shown_on_billing) — edit it there, not here.
    |
    */
    'billing_hidden_tier_slugs' => [],

];
