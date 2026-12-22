<?php

return [
    'admin_path' => env('HADER_ADMIN_PATH', 'admin'),

    // فقط إن كان أمام الخادم موازن أو CDN.
    'trusted_proxies' => env('TRUSTED_PROXIES'),

    // محاكي الدفع المحلي: لا يعمل إطلاقًا في بيئة الإنتاج (انظر App\Payments\Gateways).
    'payment_simulator' => (bool) env('HADER_PAYMENT_SIMULATOR', false),

    'vapid' => [
        'public' => env('VAPID_PUBLIC_KEY'),
        'private' => env('VAPID_PRIVATE_KEY'),
        'subject' => env('VAPID_SUBJECT', 'mailto:support@ihader.com'),
    ],

    'sms' => [
        'driver' => env('SMS_DRIVER', 'none'), // none | log | taqnyat
        'token' => env('TAQNYAT_TOKEN'),
        'sender' => env('SMS_SENDER'),
    ],

    // نطاقات خدمات Web Push المقبولة؛ غيرها يُرفض منعًا لـ SSRF.
    'push_hosts' => [
        'fcm.googleapis.com', 'updates.push.services.mozilla.com', 'web.push.apple.com', '.notify.windows.com',
    ],
];
