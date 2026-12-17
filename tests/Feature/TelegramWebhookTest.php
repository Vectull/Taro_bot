<?php

namespace Tests\Feature;

use App\Services\Tarot\DailyCard;
use App\Services\Tarot\Interpreter;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TelegramWebhookTest extends TestCase
{
    private const ENDPOINT = '/api/telegram/webhook';

    private const TOKEN = '12345:test_token';

    private const SECRET = 'test-secret-with-more-than-32-characters';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.key' => str_repeat('k', 32),
            'services.telegram.bot_token' => self::TOKEN,
            'services.telegram.webhook_secret' => self::SECRET,
            'tarot.provider' => 'openai',
            'tarot.openai.key' => null,
            'tarot.openai.user_limit' => 5,
            'tarot.openai.bot_limit' => 100,
            'tarot.timezone' => 'Europe/Moscow',
        ]);
        Storage::fake('local');
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);
    }

    public function test_start_sends_daily_card_button_to_private_chat(): void
    {
        $this->telegram(['message' => [
            'chat' => ['type' => 'private', 'id' => 42],
            'text' => '/start',
        ]])->assertOk()->assertExactJson(['ok' => true]);

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/sendMessage')
            && $r['chat_id'] === 42
            && $r['reply_markup']['inline_keyboard'][0][0]['callback_data'] === 'daily_card');
        Http::assertSentCount(1);
    }

    public function test_secret_is_required_and_fails_closed(): void
    {
        $this->postJson(self::ENDPOINT, [])->assertForbidden();
        $this->postJson(self::ENDPOINT, [], ['X-Telegram-Bot-Api-Secret-Token' => 'wrong'])->assertForbidden();
        config(['services.telegram.webhook_secret' => '']);
        $this->telegram([])->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_group_and_other_messages_are_ignored(): void
    {
        foreach ([['group', '/start'], ['private', '/starting']] as [$type, $text]) {
            $this->telegram(['message' => [
                'chat' => ['type' => $type, 'id' => 42], 'text' => $text,
            ]])->assertOk();
        }
        Http::assertNothingSent();
    }

    public function test_daily_button_acknowledges_tap_and_uses_moscow_midnight(): void
    {
        $callback = ['callback_query' => [
            'id' => 'test-callback',
            'data' => 'daily_card',
            'from' => ['id' => 42],
            'message' => ['chat' => ['type' => 'private', 'id' => 42]],
        ]];

        $this->travelTo(now('UTC')->setDate(2026, 12, 16)->setTime(20, 59));
        $this->telegram($callback)->assertOk();
        $this->telegram($callback)->assertOk();
        $this->travelTo(now('UTC')->setDate(2026, 12, 16)->setTime(21, 0));
        $this->telegram($callback)->assertOk();

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/answerCallbackQuery')
            && $r['callback_query_id'] === 'test-callback');
        Http::assertSentCount(6);
        $messages = Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/sendMessage'))
            ->map(fn (array $pair) => $pair[0]['text'])->values();
        $this->assertSame($messages[0], $messages[1]);
        $this->assertStringContainsString('16.12.2026', $messages[0]);
        $this->assertStringContainsString('17.12.2026', $messages[2]);
        $this->assertStringContainsString('по Москве', $messages[0]);
    }

    private function interact(string $value, int $id = 987654321, bool $input = false): string
    {
        $chat = ['id' => $id, 'type' => 'private'];
        $this->telegram($input ? ['message' => ['chat' => $chat, 'text' => $value]] : [
            'callback_query' => [
                'id' => 'tap', 'from' => ['id' => $id], 'data' => $value,
                'message' => ['chat' => $chat],
            ],
        ])->assertOk();

        return Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/sendMessage'))->last()[0]['text'];
    }

    public function test_local_dates_and_profile_deletion(): void
    {
        $this->travelTo(now('UTC')->setDate(2026, 12, 16)->setTime(13, 59));
        $this->interact('zone');
        $this->assertStringContainsString('Проверь', $this->interact('+10', input: true));
        $this->interact('Asia/Vladivostok', input: true);
        $this->assertStringContainsString('16.12.2026', $this->interact('daily_card'));
        $this->travel(1)->minute();
        $this->assertStringContainsString('16.12.2026', $this->interact('daily_card', 42));
        $day = $this->interact('daily_card');
        $this->assertStringContainsString('17.12.2026', $day);
        $this->assertSame($day, $this->interact('daily_card'));
        $this->interact('number');
        $this->assertStringContainsString('Проверь', $this->interact('31.02.1998', input: true));
        $this->assertStringNotContainsString('31.02', $this->interact('profile'));
        $this->interact('birth');
        $this->interact('29.02.2000', input: true);
        $this->interact('delete');
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertStringContainsString('16.12.2026', $this->interact('daily_card'));
        $this->assertStringContainsString('Введи дату', $this->interact('totem'));
    }

    public function test_only_calculated_results_reach_model(): void
    {
        $this->enableOpenAI();
        $this->interact('name');
        $this->interact('Анастасия', input: true);
        $this->interact('zone');
        $this->interact('Asia/Vladivostok', input: true);
        $this->interact('number');
        $this->interact('15.07.1998', input: true);
        $this->assertCalls(0);
        $number = $this->interact('number');
        $this->assertStringContainsString('15.07.1998 → 40 → 4', $number);
        $this->assertStringContainsString(self::BODY."\n\n".self::QUESTION, $number);
        $this->assertStringContainsString('Медведь', $this->interact('totem'));
        $daily = $this->interact('daily_card');
        $spread = $this->interact('spread');
        $calls = Http::recorded(fn (Request $r) => $r->url() === self::API)->values();
        $this->assertCount(4, $calls);
        $results = [];
        foreach ($calls as [$request]) {
            $body = json_encode($request->data(), JSON_UNESCAPED_UNICODE);
            foreach (['Анастасия', '1998', 'Vladivostok', '987654321', '2026'] as $private) {
                $this->assertStringNotContainsString($private, $body);
            }
            $this->assertFalse($request['store']);
            $this->assertSame([], $request['tools']);
            $this->assertTrue($request['text']['format']['strict']);
            $this->assertSame(['model', 'store', 'tools', 'max_output_tokens', 'instructions', 'input', 'text'], array_keys($request->data()));
            $input = json_decode($request['input'], true);
            $this->assertSame(['type', 'result'], array_keys($input));
            $results[] = $input['result'];
        }
        $this->assertSame(['число' => 4], $results[0]);
        $this->assertSame(['животное' => 'Медведь'], $results[1]);
        $this->assertSame(['карта' => explode("\n", $daily)[1]], $results[2]);
        $this->assertSame(['Ситуация', 'Что мешает', 'На что обратить внимание'], array_keys($results[3]));
        $this->assertCount(3, array_unique($results[3]));
        foreach ($results[3] as $position => $card) {
            $this->assertStringContainsString("$position: $card", $spread);
        }
    }

    public function test_model_failure_keeps_result_and_menu_without_old_reading(): void
    {
        config(['tarot.openai.key' => 'fake']);
        Http::fake([self::API => Http::sequence()->pushStatus(503)->push(['status' => 'incomplete'])
            ->push($this->response('Всё будет хорошо. Это точно.'))->push($this->response('Выпали Шут и Маг. Сделай паузу.'))]);
        for ($i = 0; $i < 4; $i++) {
            $lines = explode("\n", $this->interact('daily_card'));
            $this->assertContains($lines[1], require resource_path('tarot/major_arcana.php'));
            $this->assertSame(['', 'Трактовка сейчас недоступна.', '', 'Карта дня считается по Москве (Europe/Moscow).'], array_slice($lines, 2));
        }
        $this->assertCalls(4);
        $this->assertStringContainsString('Имя', $this->interact('profile'));
    }

    private const API = 'https://api.openai.com/v1/responses';

    private const BODY = 'Образ напоминает о терпении. Можно дать себе паузу.';

    private const QUESTION = 'Что хочется обдумать?';

    private function response(string $body = self::BODY): array
    {
        return ['status' => 'completed', 'output' => [[
            'type' => 'message', 'content' => [[
                'type' => 'output_text',
                'text' => json_encode(['interpretation' => $body, 'question' => self::QUESTION]),
            ]],
        ]]];
    }

    private function enableOpenAI(): void
    {
        config(['tarot.openai.key' => 'fake']);
        Http::fake([self::API => Http::response($this->response())]);
    }

    private function assertCalls(int $count): void
    {
        $this->assertCount($count, Http::recorded(fn (Request $r) => $r->url() === self::API));
    }

    public function test_free_text_and_date_never_generate(): void
    {
        $this->enableOpenAI();
        $this->interact('/start', input: true);
        $this->assertStringContainsString('меню', $this->interact('daily_card', input: true));
        $this->interact('totem');
        $this->interact('15.07.1998', input: true);
        $this->interact('profile');
        $this->interact('birth');
        $this->interact('15.07.1999', input: true);
        $client = app(Interpreter::class);
        $client->explain(42, 'Чат', ['текст' => 'Привет']);
        $client->explain(42, 'Карта дня', ['карта' => 'Свободный текст']);
        $client->explain(42, 'Нумерология', ['число' => 4, 'id' => 42]);
        $this->assertCalls(0);
    }

    public function test_daily_cache_uses_local_date(): void
    {
        $this->enableOpenAI();
        $this->travelTo(now('UTC')->setDate(2026, 12, 16)->setTime(13, 59));
        $this->interact('zone');
        $this->interact('Asia/Vladivostok', input: true);
        $first = $this->interact('daily_card');
        $this->assertStringContainsString(self::BODY, $first);
        $this->assertSame($first, $this->interact('daily_card'));
        $this->assertCalls(1);
        $this->travel(1)->minute();
        $this->interact('daily_card');
        $this->assertCalls(2);
    }

    public function test_limits_keep_calculation_and_reset_next_day(): void
    {
        $this->enableOpenAI();
        config(['tarot.openai.user_limit' => 1, 'tarot.openai.bot_limit' => 2]);
        $this->interact('daily_card', 42);
        $limited = $this->interact('spread', 42);
        $this->assertStringContainsString('Ситуация:', $limited);
        $this->assertStringContainsString('лимит', $limited);
        $this->interact('spread', 43);
        $this->assertStringContainsString('лимит', $this->interact('daily_card', 44));
        $this->assertStringContainsString(self::BODY, $this->interact('daily_card', 42));
        $this->assertCalls(2);
        $this->travel(1)->day();
        $this->interact('spread', 42);
        $this->assertCalls(3);
    }

    public function test_replayed_update_and_concurrent_click_do_not_generate_twice(): void
    {
        $this->enableOpenAI();
        $body = ['update_id' => 456, 'callback_query' => [
            'id' => 'callback', 'from' => ['id' => 42], 'data' => 'spread',
            'message' => ['chat' => ['type' => 'private', 'id' => 42]],
        ]];
        $this->telegram($body)->assertOk();
        $this->telegram($body)->assertOk();
        $user = hash_hmac('sha256', '42', config('app.key'));
        Cache::lock("gpt:busy:$user", 30)->get(fn () => $this->interact('spread', 42));
        $this->assertCalls(1);
    }

    public function test_local_model_uses_only_calculated_data_and_never_falls_back_to_openai(): void
    {
        config(['tarot.provider' => 'ollama', 'tarot.openai.key' => 'fake', 'tarot.openai.bot_limit' => 0]);
        $url = 'http://127.0.0.1:11434/api/generate';
        Http::fake([$url => Http::sequence()->push([
            'done' => true,
            'response' => json_encode(['смысл' => 'Образ напоминает о терпении.', 'размышление' => 'Можно дать себе паузу.', 'вопрос' => self::QUESTION]),
        ])->pushStatus(503)]);
        $first = $this->interact('daily_card');
        $this->assertStringContainsString(self::BODY, $first);
        $this->assertSame($first, $this->interact('daily_card'));
        $this->assertStringContainsString('недоступна', $this->interact('spread'));
        $this->assertCalls(0);
        $calls = Http::recorded(fn (Request $r) => $r->url() === $url);
        $this->assertCount(2, $calls);
        $request = $calls->first()[0];
        $this->assertFalse($request->hasHeader('Authorization'));
        $this->assertSame(['type' => 'Карта дня', 'result' => ['карта' => explode("\n", $first)[1]]],
            json_decode($request['prompt'], true));
    }

    private const LOCAL = 'http://127.0.0.1:11434/api/generate';

    private function fakePositions(): void
    {
        config(['tarot.provider' => 'ollama']);
        Http::fake([self::LOCAL => function (Request $request) {
            $fields = $request['format']['required'];
            $parts = [];
            foreach ($fields as $field) {
                $parts[$field] = match ($field) {
                    'Вывод' => 'Связь всех образов в выборе темпа.',
                    'Вопрос' => 'Какой темп мне подходит?',
                    default => "Разбор темы «{$field}».",
                };
            }

            return Http::response(['done' => true, 'response' => json_encode($parts)]);
        }]);
    }

    private function localCalls()
    {
        return Http::recorded(fn (Request $r) => $r->url() === self::LOCAL)->values();
    }

    public function test_position_reading_is_one_request_per_button(): void
    {
        $this->fakePositions();
        $key = 'spread:0123456789abcdef';
        $text = $this->interact($key);
        $this->assertSame($text, $this->interact($key));
        $this->assertCount(1, $this->localCalls());
        $request = $this->localCalls()[0][0];
        $cards = json_decode($request['prompt'], true)['позиции'];
        $this->assertSame(DailyCard::POSITIONS, array_column($cards, 'позиция'));
        foreach ($cards as $i => $item) {
            $label = $request['format']['required'][$i];
            $this->assertStringContainsString($item['позиция'].': '.$item['карта']."\nРазбор темы «{$label}».", $text);
        }
        $this->assertStringContainsString("Вывод: Связь всех образов в выборе темпа.\n\nКакой темп мне подходит?", $text);
    }

    private function telegram(array $body)
    {
        return $this->postJson(self::ENDPOINT, $body, [
            'X-Telegram-Bot-Api-Secret-Token' => self::SECRET,
        ]);
    }
}
