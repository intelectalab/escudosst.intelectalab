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

        // Copias de seguridad cifradas. En producción: el bucket de respaldos (S3/B2 con bloqueo de objetos).
        'backups' => [
            'driver' => 'local',
            'root' => storage_path('app/private/backups'),
            'throw' => true,
        ],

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

        // M-EMO RN-EMO-09: archivos médicos (cifrados con la llave médica). Por defecto, el mismo volumen privado del servidor;
        // con MEDICAL_DISK_DRIVER=s3, el bucket médico separado (B2 u otro compatible con S3) con cifrado del lado del servidor.
        // Se elige con MEDICAL_FILES_DISK=medical (config/escudo.php). Las llaves van solo en backend/.env del servidor.
        'medical' => [
            'driver' => env('MEDICAL_DISK_DRIVER', 'local'),
            'root' => env('MEDICAL_DISK_DRIVER', 'local') === 'local' ? storage_path('app/private') : '',
            'key' => env('MEDICAL_S3_KEY'),
            'secret' => env('MEDICAL_S3_SECRET'),
            'region' => env('MEDICAL_S3_REGION', 'us-east-1'),
            'bucket' => env('MEDICAL_S3_BUCKET'),
            'endpoint' => env('MEDICAL_S3_ENDPOINT'),
            'use_path_style_endpoint' => true,
            'visibility' => 'private',
            'options' => ['ServerSideEncryption' => 'AES256'],
            'throw' => true,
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
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', true),
            'visibility' => 'private',
            'options' => ['ServerSideEncryption' => 'AES256'],
            'throw' => false,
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
