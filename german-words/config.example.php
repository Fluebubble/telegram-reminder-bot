<?php
// Скопируй в config.php и вставь токены между кавычками. Не коммить!
// Остальное меняется кнопками в самом боте: ⚙️ Настройки.
return [
    'BOT_TOKEN' => '',      // от @BotFather, отдельный бот
    'NOTION_TOKEN' => '',   // ключ интеграции Notion, у неё должен быть доступ к базе «Немецкие слова»
    'NOTION_DATA_SOURCE_ID' => '1f4c3817-e630-80de-be49-000b97b32315',
    'WEBHOOK_URL' => 'https://bot.trots.stream/words/webhook.php',
    'OWNER_ID' => 0,        // твой Telegram ID; 0 = владельцем станет первый, кто нажмёт /start
];
