<?php

return [
    'admin_phone' => env('MANDADITOS_ADMIN_WHATSAPP_PHONE'),
    'admin_pin_hash' => env('MANDADITOS_ADMIN_WHATSAPP_PIN_HASH'),
    'transcription_key' => env('MANDADITOS_TRANSCRIPTION_KEY'),
    'transcription_model' => env('MANDADITOS_TRANSCRIPTION_MODEL'),
    'template_name' => env('MANDADITOS_WHATSAPP_TEMPLATE_NAME'),
    'image_template_name' => env('MANDADITOS_WHATSAPP_IMAGE_TEMPLATE_NAME'),
    'template_language' => env('MANDADITOS_WHATSAPP_TEMPLATE_LANGUAGE'),
    'enabled' => (bool) env('MANDADITOS_WHATSAPP_ENABLED', false),
    'company_uuid' => env('MANDADITOS_WHATSAPP_COMPANY_UUID'),
    'phone_number_id' => env('MANDADITOS_WHATSAPP_PHONE_NUMBER_ID'),
    'token' => env('MANDADITOS_WHATSAPP_TOKEN'),
    'app_secret' => env('MANDADITOS_WHATSAPP_APP_SECRET'),
    'verify_token' => env('MANDADITOS_WHATSAPP_VERIFY_TOKEN'),
    'graph_version' => env('MANDADITOS_WHATSAPP_GRAPH_VERSION'),
    'reminder_minutes' => env('MANDADITOS_WHATSAPP_REMINDER_MINUTES'),
];
