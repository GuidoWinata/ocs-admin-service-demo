<?php

return [
    'demo_mode' => env('OCS_DEMO_MODE', false),
    'local_guest_access' => env('OCS_LOCAL_GUEST_ACCESS', true),
    'tauri_public_key' => env('OCS_TAURI_PUBLIC_KEY', ''),
    'max_installer_kb' => 1048576,
    'release_disk' => 'ocs_releases',
];
