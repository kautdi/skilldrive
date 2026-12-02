<?php

return [
    'driver' => env('DRIVE_STORAGE', 'disabled'),
    'test_path' => env('DRIVE_TEST_PATH', sys_get_temp_dir().'/clouddrive-dev'),
    'telegram_token' => env('TELEGRAM_BOT_TOKEN'),
    'telegram_chat' => env('TELEGRAM_CHAT_ID'),
    'discord_token' => env('DISCORD_BOT_TOKEN'),
    'discord_channel' => env('DISCORD_CHANNEL_ID'),
    'discord_part_limit' => (int) env('DISCORD_PART_LIMIT', 8 * 1024 * 1024 + 28),
    'kek' => env('DRIVE_KEK'),
];
