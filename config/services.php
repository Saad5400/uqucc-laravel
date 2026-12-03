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

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'telegram' => [
        'token' => env('TELEGRAM_BOT_TOKEN'),
    ],

    'ocr_space' => [
        'api_key' => env('OCR_SPACE_API_KEY'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Takumi image renderer
    |--------------------------------------------------------------------------
    |
    | The cards App\Support\TakumiRenderer draws are laid out by a Node script
    | (scripts/takumi-render.mjs). Only the interpreter is configurable, and
    | only because the deployment image installs Node through mise, which the
    | PHP server does not always see on PATH (start-container.sh exports
    | NODE_BINARY for it).
    | Everything else the render needs (the fonts, the packages) is in the repo.
    |
    */

    'takumi' => [
        'node_binary' => env('NODE_BINARY', 'node'),
    ],

    /*
    |--------------------------------------------------------------------------
    | ffmpeg
    |--------------------------------------------------------------------------
    |
    | App\Support\AnimationVideo re-encodes the bot's GIF attachments as MP4
    | so Telegram does not blur them with its own conversion, and asks ffprobe
    | whether a video attachment is silent. Both are found on PATH unless
    | pinned here; without them GIFs go as they are and videos as videos.
    |
    */

    'ffmpeg' => [
        'binary' => env('FFMPEG_BINARY', 'ffmpeg'),
        'ffprobe_binary' => env('FFPROBE_BINARY', 'ffprobe'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Code sandbox
    |--------------------------------------------------------------------------
    |
    | Where the bot's Java / Python runner executes user code: an unprivileged
    | uid of its own, an empty environment and rlimits (App\Support\CodeSandbox).
    | `path` is the only PATH the sandboxed program sees; start-container.sh
    | exports SANDBOX_PATH with the JDK's real bin dir in front, because the
    | mise shims need an environment the sandbox does not get. The JVM reserves
    | far more address space than it touches: with the handler's flags it
    | starts at 768MB and fails at 512MB, so the cap is 1GB.
    |
    */

    'code_sandbox' => [
        // start-container.sh firewalls the same uid (CODE_SANDBOX_UID there too).
        'uid' => (int) env('CODE_SANDBOX_UID', 47000),
        'root' => '/var/lib/code-sandbox',
        'path' => env('SANDBOX_PATH', '/usr/local/bin:/usr/bin:/bin'),
        'limits' => [
            'nproc' => 128,
            'address_space' => 1024 * 1024 * 1024,
            'cpu_seconds' => 20,
            'file_size' => 16 * 1024 * 1024,
            'open_files' => 256,
            // stdout + stderr; CodeSandbox::run() stops the program past it.
            'output_bytes' => 64 * 1024,
        ],
    ],

    'google_analytics' => [
        'id' => env('GOOGLE_ANALYTICS_ID', 'G-D6V76T469N'),
    ],

];
