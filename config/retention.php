<?php

return [
    'webhook_events_days' => (int) env('RETENTION_WEBHOOK_EVENTS_DAYS', 30),
    'media_assets_days' => (int) env('RETENTION_MEDIA_ASSETS_DAYS', 90),
    'messages_days' => (int) env('RETENTION_MESSAGES_DAYS', 365),
    // consent_histories and audit_logs are permanently retained by compliance policy.
];
