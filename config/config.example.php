<?php
// Copy to config/config.php (outside public/) and fill in. Never commit config.php.
// Secrets may instead come from environment variables, which take precedence.
return [
    'db' => [
        'host' => getenv('DB_HOST') ?: '127.0.0.1',
        'port' => getenv('DB_PORT') ?: '3306',
        'name' => getenv('DB_NAME') ?: 'voice_platform',
        'user' => getenv('DB_USER') ?: 'voice_app',
        'pass' => getenv('DB_PASS') ?: '',
    ],
    'app' => [
        'name' => getenv('APP_NAME') ?: 'VoiceStudio',
        'base_url' => getenv('APP_URL') ?: '', // e.g. https://voice.example.com (no trailing slash)
        'timezone' => 'Asia/Kolkata',
        'support_email' => getenv('SUPPORT_EMAIL') ?: '',
        'guest_preview_max_chars' => 500,
    ],
    // Downloadable audio needs an authorized TTS provider. Leave api_key empty to run
    // preview-only: jobs then stay clearly marked provider_not_configured (never faked).
    // Adapter speaks the widely used POST {model,input,voice,response_format,speed}
    // shape and expects raw audio bytes back. Verify against your provider's current docs.
    'tts' => [
        'endpoint' => getenv('TTS_ENDPOINT') ?: '', // e.g. https://api.openai.com/v1/audio/speech
        'api_key'  => getenv('TTS_API_KEY') ?: '',
        'model'    => getenv('TTS_MODEL') ?: '',
        'timeout'  => 60,
    ],
    'mail_from' => getenv('MAIL_FROM') ?: '',
];
