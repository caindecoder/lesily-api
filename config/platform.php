<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Platform Admin Allowlist (INTERIM — slice-plans-billing B2)
    |--------------------------------------------------------------------------
    |
    | Comma-separated user UUIDs granted the /api/v1/admin/* surface via the
    | platform.admin middleware, which answers everyone else with the generic
    | 404 (no-info-leak), and alerted when a DSAR request misses its deadline
    | (no DPO is appointed yet). Raw explode here (the LD impersonate.php
    | shape); PlatformAdminAllowlist trims and filters for both readers, so
    | padding and blank segments fail closed. Entries must be LOWERCASE
    | canonical UUIDs — membership is a strict compare against the stored key
    | (a hand-typed uppercase entry fails CLOSED: that admin is locked out,
    | nothing leaks).
    | INTERIM binding: the platform-admin slice
    | replaces this with real admin auth — never extend the allowlist to
    | further admin surfaces without that slice's design (slice §9 pointer).
    |
    */

    'admin_user_ids' => explode(',', (string) env('PLATFORM_ADMIN_IDS', '')),

    /*
    |--------------------------------------------------------------------------
    | Staff panel domain (SLICE-platform-admin, §2.29)
    |--------------------------------------------------------------------------
    |
    | The one host the staff panel answers on, at its root. Never the API's
    | own host. admin.lesily.com in production (MA-145).
    |
    */

    'panel_domain' => (string) env('PLATFORM_PANEL_DOMAIN', 'admin.lesily.test'),

    /*
    |--------------------------------------------------------------------------
    | Regulator address (UC-1-131)
    |--------------------------------------------------------------------------
    |
    | The Data Protection Authority's address a breach filing is mailed to. Empty
    | until Lesily registers with the authority (MA-124) - a filing is then
    | refused with 503 and nothing is recorded.
    |
    */

    'regulator_address' => (string) env('PLATFORM_REGULATOR_ADDRESS', ''),

];
