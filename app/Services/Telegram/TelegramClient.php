<?php

namespace App\Services\Telegram;

use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class TelegramClient
{
    public function sendMessage(int|string $chatId, string $text, array $options = []): void
    {
        $this->request('sendMessage', ['chat_id' => $chatId, 'text' => $text] + $options);
    }

    public function answerCallbackQuery(string $id): void
    {
        $this->request('answerCallbackQuery', ['callback_query_id' => $id]);
    }

    public function setWebhook(string $url, string $secret): void
    {
        $this->request('setWebhook', [
            'url' => $url,
            'secret_token' => $secret,
            'allowed_updates' => ['message', 'callback_query'],
        ]);
    }

    private function request(string $method, array $payload): void
    {
        $token = (string) config('services.telegram.bot_token');
        if (! preg_match('/^\d+:[A-Za-z0-9_-]+$/D', $token)) {
            throw new RuntimeException('Укажи токен нового бота в TELEGRAM_BOT_TOKEN.');
        }

        try {
            $response = Http::withoutRedirecting()->connectTimeout(3)->timeout(5)
                ->post("https://api.telegram.org/bot{$token}/{$method}", $payload);
        } catch (Throwable) {
            // Do not leak the API URL containing the token in an exception.
            throw new RuntimeException("Нет соединения с Telegram API ({$method}).");
        }

        if (! $response->successful() || $response->json('ok') !== true) {
            throw new RuntimeException("Telegram API отклонил {$method} (HTTP {$response->status()}).");
        }
    }
}
