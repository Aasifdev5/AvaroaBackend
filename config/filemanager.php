<?php

// Public address of public/uploads. ASSET_URL is used when it already points there.
$assetUrl = rtrim((string) env('ASSET_URL'), '/');
$url = env('FM_URL') ?: (str_ends_with($assetUrl, '/uploads')
    ? $assetUrl
    : ($assetUrl ?: rtrim((string) env('APP_URL'), '/')) . '/uploads');

return [
    'root'       => public_path('uploads'),        // files are saved in public/uploads/file-manager
    'url'        => rtrim($url, '/'),
    'quota'      => 100 * 1024 * 1024 * 1024,      // bytes
    'max_upload' => 50 * 1024,                     // KB, per file
];
