<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    // ERP davomat API'si (INT-12): hodisalar, qurilmalar va xodimlar ro'yxati. Kalit — tashkilot shlyuz kaliti
    // (ATT_GATEWAY). Hujjat: docs/erp-attendance.md. Kalit faqat Authorization sarlavhasiga yoziladi, logga chiqmaydi.
    'erp_att' => [
        'enabled' => (bool) env('ERP_ATT_ENABLED', false),
        'url' => env('ERP_ATT_URL'),
        'key' => env('ERP_ATT_KEY'),
        'timeout' => (int) env('ERP_ATT_TIMEOUT', 15),
        // O'tishlari va terminallari ERP'ga boradigan bo'lim: kalit ERP'da bitta tashkilotniki. Bo'sh bo'lsa hech narsa ketmaydi.
        'attendance_department_id' => env('ERP_ATT_DEPARTMENT_ID'),

        // Qurilmalar ERP'da avtomatik ro'yxatga olinadi: PUT /ext/att/v1/devices/{ip} (erp:sync-devices).
        'sync_devices' => (bool) env('ERP_SYNC_DEVICES', true),

        // Xodimlar ERP'dan olinadi: GET /ext/att/v1/employees (erp:sync-employees), har N daqiqada. Sukutda o'chiq:
        // xodimlarni ERP API orqali o'zi yozadi, ikkalasi birga bo'lsa API o'chirgan xodim qayta yaratiladi.
        'sync_employees' => (bool) env('ERP_SYNC_EMPLOYEES', false),
        'employees_interval' => (int) env('ERP_SYNC_EMPLOYEES_INTERVAL', 10),
        // Yangi xodim shu bo'lim va jadvalga yoziladi (ERP bo'limi guruh nomiga mos kelsa, guruh bo'limi olinadi).
        'department_id' => env('ERP_SYNC_DEPARTMENT_ID'),
        'schedule_id' => env('ERP_SYNC_SCHEDULE_ID'),
        // ERP ro'yxatidan chiqqan xodim terminallardan ham olib tashlanadi.
        'remove_from_devices' => (bool) env('ERP_SYNC_REMOVE_FROM_DEVICES', true),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
