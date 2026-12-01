<?php

return [
    'default' => env('FILESYSTEM_DISK', 'local'),
    // The room picture feature uses its own disk; never switch unrelated uploads.
    'room_type_photo_storage' => env('PMS_ROOM_TYPE_PHOTO_STORAGE', 'database'),
    'disks' => [
        'room-type-bucket' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION', 'auto'),
            'bucket' => env('AWS_BUCKET', env('AWS_S3_BUCKET_NAME')),
            'endpoint' => env('AWS_ENDPOINT', env('AWS_ENDPOINT_URL')),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', env('AWS_S3_URL_STYLE') === 'path'),
            'throw' => true,
        ],
        'local' => ['driver' => 'local', 'root' => storage_path('app/private'), 'serve' => true, 'throw' => false],
        'public' => ['driver' => 'local', 'root' => storage_path('app/public'), 'url' => env('APP_URL').'/storage', 'visibility' => 'public', 'throw' => false],
    ],
    'links' => [public_path('storage') => storage_path('app/public')],
];
