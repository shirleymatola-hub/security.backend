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
    | Disco dos anexos de ocorrências
    |--------------------------------------------------------------------------
    |
    | Anexos novos usam este disco (privado por defeito). A consulta faz-se
    | exclusivamente pelos controladores autenticados. Os ficheiros históricos
    | permanecem no disco `public` e continuam acessíveis via fallback de leitura.
    | Definir INCIDENT_ATTACHMENTS_DISK=public mantém o comportamento antigo.
    |
    */

    'incident_attachments_disk' => env('INCIDENT_ATTACHMENTS_DISK', 'incident_attachments'),

    'incident_attachments_migration_source_prefix' => env('INCIDENT_ATTACHMENTS_MIGRATION_SOURCE_PREFIX', 'incidents'),

    'incident_attachments_recovery_disk' => env('INCIDENT_ATTACHMENTS_RECOVERY_DISK', 'incident_attachments_recovery'),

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

        // Anexos de ocorrências: privado, sem URL pública. Servido apenas por
        // controladores autenticados (cidadão/autoridade/super admin).
        'incident_attachments' => [
            'driver' => 'local',
            'root' => storage_path('app/private/incident-attachments'),
            'serve' => false,
            'visibility' => 'private',
            'throw' => false,
            'report' => false,
        ],

        'incident_attachments_recovery' => [
            'driver' => 'local',
            'root' => storage_path('app/private/incident-attachment-recovery'),
            'serve' => false,
            'visibility' => 'private',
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
