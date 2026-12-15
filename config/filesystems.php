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
            // Phase 14: private files are served only through authorised, audited download routes,
            // never through framework temporary URLs.
            'serve' => false,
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
            // Production readiness closure: objects are private (no public ACL, no public URLs: downloads stream
            // through authorised, audited routes), and storage failures throw instead of silently returning false.
            'visibility' => 'private',
            'throw' => true,
            'report' => false,
        ],

        // Closure (runbook review): the audit chain's daily anchors (HUMIQ_AUDIT_ANCHOR_DISK=audit_anchors), kept where
        // whoever can change the database cannot rewrite them: a folder on another volume or host (local driver, root
        // outside storage/), or an object-lock bucket (s3 driver; needs league/flysystem-aws-s3-v3).
        'audit_anchors' => [
            'driver' => env('HUMIQ_AUDIT_ANCHOR_DRIVER', 'local'),
            'root' => env('HUMIQ_AUDIT_ANCHOR_ROOT', storage_path('app/audit-anchors')),
            'key' => env('HUMIQ_AUDIT_ANCHOR_S3_KEY'),
            'secret' => env('HUMIQ_AUDIT_ANCHOR_S3_SECRET'),
            'region' => env('HUMIQ_AUDIT_ANCHOR_S3_REGION'),
            'bucket' => env('HUMIQ_AUDIT_ANCHOR_S3_BUCKET'),
            'endpoint' => env('HUMIQ_AUDIT_ANCHOR_S3_ENDPOINT'),
            'use_path_style_endpoint' => (bool) env('HUMIQ_AUDIT_ANCHOR_S3_PATH_STYLE', false),
            'visibility' => 'private',
            'serve' => false,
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
