<?php

return [
    // Meta Lead Ads → Google Sheet. Kimlik yalnızca sunucu ortam değişkeninde tutulur:
    // Sheet içinde kişisel veri (ad, telefon) bulunduğundan depoya yazılmaz.
    'sheet_id'  => env('CRM_SHEET_ID'),
    'sheet_gid' => env('CRM_SHEET_GID', '0'),
    // Otomatik senkron hedef projesi. Boşsa arayüzden Sheet ile gerçek aktarım yapılan proje kullanılır.
    'sheet_project_id' => env('CRM_SHEET_PROJECT_ID'),
];
