<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Lesily staff (SLICE-platform-admin PA2)
    |--------------------------------------------------------------------------
    |
    | Comma-separated user UUIDs: Lesily's staff. They pass the platform.admin
    | middleware on /api/v1/admin/* (everyone else gets the generic 404, no
    | info leak), enter the staff panel (User::canAccessPanel; others 404),
    | and receive the missed-deadline alerts for DSAR requests and breach
    | incidents. Raw explode here (the LD impersonate.php shape);
    | PlatformAdminAllowlist trims, lower-cases and drops blank segments for
    | every reader, so a padded or upper-case entry still names its user and
    | a blank one names no one.
    |
    */

    'admin_user_ids' => explode(',', (string) env('PLATFORM_ADMIN_IDS', '')),

    /*
    |--------------------------------------------------------------------------
    | Staff panel domain (SLICE-platform-admin, §2.29)
    |--------------------------------------------------------------------------
    |
    | The one host the staff panel answers on, at its root. Never the API's
    | own host. admin.lesily.com in production (MA-145). A blank value reads
    | as unset: Filament registers a panel with no domain on every host.
    |
    */

    'panel_domain' => strtolower((string) (env('PLATFORM_PANEL_DOMAIN') ?: 'admin.lesily.test')),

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
