<?php

use App\Services\Telegram\TelegramClient;
use Illuminate\Support\Facades\Artisan;

Artisan::command('telegram:webhook {base-url}', function (TelegramClient $telegram) {
    $base = rtrim((string) $this->argument('base-url'), '/');
    if (! filter_var($base, FILTER_VALIDATE_URL) || parse_url($base, PHP_URL_SCHEME) !== 'https'
        || preg_match('~^https://[^/?#@]+$~D', $base) !== 1) {
        $this->error('Нужен публичный HTTPS-адрес этого бота без пути, например https://tarot.example.com.');

        return 1;
    }

    $secret = (string) config('services.telegram.webhook_secret');
    if (! preg_match('/^[A-Za-z0-9_-]{32,256}$/D', $secret)) {
        $this->error('Укажи случайный TELEGRAM_WEBHOOK_SECRET длиной 32–256 символов.');

        return 1;
    }

    try {
        $telegram->setWebhook($base.'/api/telegram/webhook', $secret);
    } catch (RuntimeException $exception) {
        $this->error($exception->getMessage());

        return 1;
    }

    $this->info('Telegram подтвердил регистрацию webhook.');

    return 0;
})->purpose('Подключить webhook отдельного Telegram-бота');
