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

        // AUCNET inventory feed (read-only). Access is IP-allowlisted on
        // AUCNET's side; auth is either password or an OpenSSH private key.
        'aucnet_sftp' => [
            'driver' => 'sftp',
            'host' => env('AUCNET_SFTP_HOST'),
            'port' => (int) env('AUCNET_SFTP_PORT', 22),
            'username' => env('AUCNET_SFTP_USERNAME'),
            'password' => env('AUCNET_SFTP_PASSWORD'),
            'privateKey' => env('AUCNET_SFTP_PRIVATE_KEY'),
            'passphrase' => env('AUCNET_SFTP_PASSPHRASE'),
            // Pin AUCNET's host key ("SHA256:..." from `ssh-keyscan HOST | ssh-keygen -lf -`)
            // so a spoofed server can't feed fake listings or prices. Blank = no check.
            'hostFingerprint' => env('AUCNET_SFTP_HOST_FINGERPRINT'),
            'root' => env('AUCNET_SFTP_ROOT', ''),
            'timeout' => 60,
            'throw' => true,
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
