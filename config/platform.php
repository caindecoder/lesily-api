<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Lesily staff (SLICE-platform-admin PA2)
    |--------------------------------------------------------------------------
    |
    | Comma-separated user UUIDs: Lesily's staff. They enter the staff panel
    | (User::canAccessPanel; a signed-in person off the list gets a 404, no
    | info leak) and receive the staff alerts (a breach filing request, the
    | missed DSAR and breach deadlines); the audit trail's staff filter and
    | the console's sign-in record read the list too. Raw explode here (the
    | LD impersonate.php shape);
    | PlatformAdminAllowlist trims and lower-cases each entry for every
    | reader, so a padded or upper-case entry still names its user.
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
