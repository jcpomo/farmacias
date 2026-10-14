<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => true,
            'throw' => false,
            'report' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => rtrim(env('APP_URL', 'http://localhost'), '/').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => false,
            'report' => false,
        ],

        // Archivos de cliente, siempre privados. En local se sirven con URL firmada en /files/*; en producción, FILES_DISK=s3.
        'files' => env('FILES_DISK', 'local') === 's3' ? [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'visibility' => 'private',
            // Flysystem envía siempre una ACL (prefiere `options.ACL` a `visibility`): con ObjectOwnership=BucketOwnerEnforced
            // solo se aceptan las de propietario del bucket, así que se fija esta (hito 7, revisión final).
            'options' => ['ACL' => 'bucket-owner-full-control'],
            'throw' => true,
            'report' => false,
        ] : [
            'driver' => 'local',
            'root' => storage_path('app/private/files'),
            'url' => rtrim((string) env('APP_URL', 'http://localhost'), '/').'/files',
            'serve' => true,
            'visibility' => 'private',
            'throw' => true,
            'report' => false,
        ],

        // Exportaciones cifradas de clientes (hito 7, §4.4). En producción, EXPORTS_DISK=s3 con el bucket de copias y su
        // propia clave (solo PutObject); en local, storage/app/private/exports.
        'exports' => env('EXPORTS_DISK', 'local') === 's3' ? [
            'driver' => 's3',
            'key' => env('EXPORTS_AWS_ACCESS_KEY_ID'),
            'secret' => env('EXPORTS_AWS_SECRET_ACCESS_KEY'),
            'region' => env('EXPORTS_AWS_DEFAULT_REGION', env('AWS_DEFAULT_REGION')),
            'bucket' => env('EXPORTS_AWS_BUCKET'),
            'endpoint' => env('EXPORTS_AWS_ENDPOINT'),
            'use_path_style_endpoint' => (bool) env('EXPORTS_AWS_USE_PATH_STYLE_ENDPOINT', false),
            'visibility' => 'private',
            // Flysystem envía siempre una ACL (prefiere `options.ACL` a `visibility`): con ObjectOwnership=BucketOwnerEnforced
            // solo se aceptan las de propietario del bucket, así que se fija esta (hito 7, revisión final).
            'options' => ['ACL' => 'bucket-owner-full-control'],
            'throw' => true,
            'report' => false,
        ] : [
            'driver' => 'local',
            'root' => storage_path('app/private/exports'),
            'visibility' => 'private',
            'throw' => true,
            'report' => false,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
