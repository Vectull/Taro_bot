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

    public function sendPhoto(int $chatId, string $path, string $caption, array $rows): bool
    {
        $bytes = is_readable($path) ? @file_get_contents($path) : false;

        return is_string($bytes) && $this->sendImage($chatId, $bytes, $caption, $rows, basename($path));
    }

    public function sendImage(int $chatId, string $image, string $caption, array $rows, string $filename = 'mystic-tarot.png'): bool
    {
        // Count UTF-16 code units conservatively, including emoji; no format markup.
        if (strlen(mb_convert_encoding($caption, 'UTF-16LE', 'UTF-8')) > 2048) {
            return false;
        }
        try {
            $this->request('sendPhoto', [
                'chat_id' => $chatId,
                'caption' => $caption,
                'reply_markup' => json_encode(['inline_keyboard' => $rows], JSON_THROW_ON_ERROR),
            ], $image, $filename);

            return true;
        } catch (RuntimeException) {
            return false;
        }
    }

    public function editMessage(int $chatId, int $messageId, string $text, array $rows): void
    {
        $this->request('editMessageText', [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'text' => $text,
            'reply_markup' => ['inline_keyboard' => $rows],
        ]);
    }

    public function editCaption(int $chatId, int $messageId, string $caption, array $rows): void
    {
        $this->request('editMessageCaption', [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'caption' => $caption,
            'reply_markup' => ['inline_keyboard' => $rows],
        ]);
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

    private function request(string $method, array $payload, ?string $image = null, ?string $filename = null): void
    {
        $token = (string) config('services.telegram.bot_token');
        if (! preg_match('/^\d+:[A-Za-z0-9_-]+$/D', $token)) {
            throw new RuntimeException('Укажи токен нового бота в TELEGRAM_BOT_TOKEN.');
        }

        try {
            $request = Http::withoutRedirecting()->connectTimeout(3)->timeout(5);
            if ($image !== null) {
                $request->attach('photo', $image, $filename, ['Content-Type' => 'image/png']);
            }
            $response = $request->post("https://api.telegram.org/bot{$token}/{$method}", $payload);
        } catch (Throwable) {
            // Do not leak the API URL containing the token in an exception.
            throw new RuntimeException("Нет соединения с Telegram API ({$method}).");
        }

        if (in_array($method, ['editMessageText', 'editMessageCaption'], true) && $response->status() === 400
            && str_contains((string) $response->json('description'), 'message is not modified')) {
            return;
        }

        if (! $response->successful() || $response->json('ok') !== true) {
            throw new RuntimeException("Telegram API отклонил {$method} (HTTP {$response->status()}).");
        }
    }
}
