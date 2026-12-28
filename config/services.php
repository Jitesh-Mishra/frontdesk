<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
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

    // GoHighLevel
    'ghl' => [
        // "fake" for local development without GHL, "real" for the GHL API.
        'driver' => env('GHL_DRIVER', 'fake'),
        'webhook_secret' => env('GHL_WEBHOOK_SECRET'),
        'token' => env('GHL_PRIVATE_TOKEN'),
        'location_id' => env('GHL_LOCATION_ID'),
        'calendar_id' => env('GHL_CALENDAR_ID'),
        'outbound_workflow_id' => env('GHL_OUTBOUND_WORKFLOW_ID'),
        'timezone' => env('GHL_TIMEZONE', 'America/Los_Angeles'),
        // Not secrets, so not read from the environment.
        'base_url' => 'https://services.leadconnectorhq.com',
        'api_version' => 'v3',
        // Contact custom field the outbound workflow reads for the reason for the call.
        'call_reason_field_name' => 'Call Reason',
        // Outbound calls are allowed from start_hour up to, not including, end_hour.
        'call_window' => ['start_hour' => 8, 'end_hour' => 20],
    ],

    'slack' => [
        // Incoming webhook URL for event messages (secret).
        'webhook_url' => env('SLACK_WEBHOOK_URL'),
        'call_logs_webhook_url' => env('SLACK_CALL_LOGS_WEBHOOK_URL'),
        // Verifies that slash commands come from Slack.
        'signing_secret' => env('SLACK_SIGNING_SECRET'),
        // Comma-separated Slack user IDs allowed to run commands.
        'allowed_user_ids' => array_values(array_filter(array_map('trim', explode(',', (string) env('SLACK_ALLOWED_USER_IDS'))))),

        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
