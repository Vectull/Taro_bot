<?php

namespace App\Http\Controllers;

use App\Services\Telegram\BotMenu;
use App\Services\Telegram\TelegramClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

class TelegramWebhookController extends Controller
{
    public function __invoke(Request $request, TelegramClient $telegram, BotMenu $menu): JsonResponse
    {
        $secret = (string) config('services.telegram.webhook_secret');
        abort_unless($secret !== '' && hash_equals($secret, (string) $request->header('X-Telegram-Bot-Api-Secret-Token')), 403);

        $text = $request->input('message.text');
        $chat = $request->input('message.chat.id');

        if (is_int($chat) && $request->input('message.chat.type') === 'private'
            && is_string($text)
        ) {
            $menu->handle($chat, '', $text);
        }
        $callbackId = $request->input('callback_query.id');
        $callbackChat = $request->input('callback_query.message.chat.id');
        $user = $request->input('callback_query.from.id');
        if (is_string($request->input('callback_query.data')) && $callbackChat === $user
            && is_int($callbackChat) && is_int($user) && is_string($callbackId)
            && $request->input('callback_query.message.chat.type') === 'private'
        ) {
            try {
                $telegram->answerCallbackQuery($callbackId);
            } catch (RuntimeException $exception) {
                // A stale callback must not prevent delivery of the card on a retry.
                report($exception);
            }
            $action = $request->input('callback_query.data');
            $update = $request->input('update_id');
            if (in_array($action, ['daily_card', 'spread', 'number', 'totem'], true)
                && is_int($update) && ! Cache::add("telegram:update:$update", true, 172800)) {
                return response()->json(['ok' => true]);
            }
            $menu->handle($user, $action);
        }

        return response()->json(['ok' => true]);
    }
}
