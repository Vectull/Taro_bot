<?php

namespace Tests\Feature;

use App\Services\Tarot\BirthNumber;
use App\Services\Tarot\DailyCard;
use App\Services\Tarot\Interpreter;
use App\Services\Tarot\MysticArt;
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
            'tarot.cloudflare.account' => str_repeat('a', 32),
            'tarot.cloudflare.key' => 'cf-test-only',
            'tarot.groq.key' => null,
            'tarot.groq.model' => 'openai/gpt-oss-120b',
            'tarot.order' => ['cloudflare', 'groq'],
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

        $this->assertSame(
            ['🏠 Главная', '📖 Дневник', '👤 Профиль'],
            array_column(Http::recorded()->first()[0]['reply_markup']['keyboard'][0], 'text'),
        );
        $request = Http::recorded()->last()[0];
        $this->assertStringEndsWith('/sendPhoto', $request->url());
        $parts = array_column($request->data(), 'contents', 'name');
        $this->assertSame('42', (string) $parts['chat_id']);
        $this->assertSame('Что подскажут карты?', $parts['caption']);
        $this->assertTrue($request->hasFile('photo', null, 'lunar-welcome.png'));
        $rows = json_decode($parts['reply_markup'], true)['inline_keyboard'];
        $this->assertSame([['🔮 Начать расклад'], ['🌙 Карта дня']], array_map(fn ($row) => array_column($row, 'text'), $rows));
        $this->assertMatchesRegularExpression('/^mystic:[a-f0-9]{16}$/D', $rows[0][0]['callback_data']);
        $this->assertSame('daily_card', $rows[1][0]['callback_data']);
    }

    public function test_home_falls_back_to_the_same_keyboard_if_photo_is_rejected(): void
    {
        // Isolate the more specific fake from the wildcard stub in setUp.
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::preventStrayRequests();
        Http::fake([
            'https://api.telegram.org/*/sendPhoto' => Http::response(['ok' => false], 400),
            'https://api.telegram.org/*/sendMessage' => Http::response(['ok' => true]),
        ]);

        $this->assertSame('Что подскажут карты?', $this->interact('/start', input: true));
        $rows = Http::recorded()->last()[0]['reply_markup']['inline_keyboard'];
        $this->assertSame([['🔮 Начать расклад'], ['🌙 Карта дня']], array_map(fn ($row) => array_column($row, 'text'), $rows));
        Http::assertSentCount(3);
    }

    public function test_nested_navigation_does_not_require_profile_data(): void
    {
        $this->interact('about');
        $this->assertSame('totem', $this->button('totem'));
        $this->assertSame('profile', $this->button('profile'));
        $this->interact($this->button('numerology'));
        $this->assertSame('years', $this->button('years'));
        $this->assertSame('number', $this->button('number'));
        $this->assertStringContainsString('дату рождения в профиле', $this->interact('years'));
        $this->assertStringContainsString('Профиль', $this->interact('/settings', input: true));
        $this->assertSame('zone', $this->button('zone'));
        $this->interact('spread');
        $this->assertSame('pair', $this->button('pair'));
        $this->assertStringContainsString('Сохранённой пары нет', $this->interact('pair'));
        Http::assertNotSent(fn (Request $r) => ! str_contains($r->url(), 'api.telegram.org'));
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
        $messages = Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/sendPhoto'))
            ->map(fn (array $pair) => $this->fields($pair[0])['caption'])->values();
        $this->assertSame($messages[0], $messages[1]);
        $this->assertStringContainsString('16.12.2026', $messages[0]);
        $this->assertStringContainsString('17.12.2026', $messages[2]);
        $this->assertStringContainsString('по Москве', $messages[0]);
    }

    private function startSpread(string $action = 'spread', int $id = 987654321): string
    {
        $this->interact($action, $id);
        $request = Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/sendMessage'))->last()[0];
        $topic = collect(array_merge(...$request['reply_markup']['inline_keyboard']))
            ->first(fn ($button) => $button['text'] === 'Общий')['callback_data'];
        $this->interact($topic, $id);

        return substr($topic, 0, -5);
    }

    private function completeSpread(string $action, int $id = 987654321): string
    {
        $prefix = $this->startSpread($action, $id);
        foreach ([5, 2, 6] as $slot) {
            $text = $this->interact($prefix.$slot, $id);
        }

        return $text;
    }

    private function interact(string $value, int $id = 987654321, bool $input = false): string
    {
        $chat = ['id' => $id, 'type' => 'private'];
        $this->telegram($input ? ['message' => ['chat' => $chat, 'text' => $value]] : [
            'callback_query' => [
                'id' => 'tap', 'from' => ['id' => $id], 'data' => $value,
                'message' => ['message_id' => 55, 'chat' => $chat],
            ],
        ])->assertOk();

        $reply = Http::recorded(fn (Request $r) => preg_match('~/(sendMessage|sendPhoto|editMessageText|editMessageCaption)$~', $r->url()) === 1)->last()[0];
        $fields = $this->fields($reply);
        return $fields['text'] ?? $fields['caption'];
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
        $spread = $this->completeSpread('spread');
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
        $limited = $this->completeSpread('spread', 42);
        $this->assertStringContainsString('Ситуация:', $limited);
        $this->assertStringContainsString('лимит', $limited);
        $this->completeSpread('spread', 43);
        $this->assertStringContainsString('лимит', $this->interact('daily_card', 44));
        $this->assertStringContainsString(self::BODY, $this->interact('daily_card', 42));
        $this->assertCalls(2);
        $this->travel(1)->day();
        $this->completeSpread('spread', 42);
        $this->assertCalls(3);
    }

    public function test_replayed_update_and_concurrent_click_do_not_generate_twice(): void
    {
        $this->enableOpenAI();
        $last = $this->startSpread('spread', 42);
        $this->interact($last.'5', 42);
        $this->interact($last.'2', 42);
        $body = ['update_id' => 456, 'callback_query' => [
            'id' => 'callback', 'from' => ['id' => 42], 'data' => $last.'6',
            'message' => ['message_id' => 55, 'chat' => ['type' => 'private', 'id' => 42]],
        ]];
        $this->telegram($body)->assertOk();
        $this->telegram($body)->assertOk();
        $user = hash_hmac('sha256', '42', config('app.key'));
        Cache::lock("gpt:busy:$user", 30)->get(fn () => $this->completeSpread('spread', 42));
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
        $this->assertStringContainsString('недоступна', $this->completeSpread('spread'));
        $this->assertCalls(0);
        $calls = Http::recorded(fn (Request $r) => $r->url() === $url);
        $this->assertCount(2, $calls);
        $request = $calls->first()[0];
        $this->assertFalse($request->hasHeader('Authorization'));
        $this->assertSame(['type' => 'Карта дня', 'result' => ['карта' => explode("\n", $first)[1]]],
            json_decode($request['prompt'], true));
    }

    private const LOCAL = 'http://127.0.0.1:11434/api/generate';

    private function fakePositions(?callable $followup = null): void
    {
        config(['tarot.provider' => 'ollama']);
        Http::fake([self::LOCAL => function (Request $request) use ($followup) {
            if ($followup && isset(json_decode($request['prompt'], true)['уточнение'])) {
                return $followup($request);
            }
            $fields = $request['format']['required'];
            $parts = [];
            foreach ($fields as $field) {
                $parts[$field] = match ($field) {
                    'Вывод' => 'Связь всех образов в выборе темпа.',
                    'Вопрос' => 'Какой темп мне подходит?',
                    default => 'Разбор темы «'.explode(' для чисел', explode(' · ', $field)[0])[0].'».',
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
        $text = $this->completeSpread($key);
        $this->assertSame($text, $this->interact($key));
        $this->assertStringNotContainsString('Разбор темы', $text);
        $text = $this->interact($this->button('details:'));
        $this->assertCount(1, $this->localCalls());
        $request = $this->localCalls()[0][0];
        $cards = json_decode($request['prompt'], true)['позиции'];
        $this->assertSame(DailyCard::POSITIONS, array_column($cards, 'позиция'));
        foreach ($cards as $i => $item) {
            $label = explode(' · ', $request['format']['required'][$i])[0];
            $this->assertStringContainsString($item['позиция'].': '.$item['карта']."\nРазбор темы «{$label}».", $text);
        }
        $this->assertStringContainsString("Вывод: Связь всех образов в выборе темпа.\n\nКакой темп мне подходит?", $text);
    }

    private function fields(Request $request): array
    {
        $fields = $request->isMultipart() ? array_column($request->data(), 'contents', 'name') : $request->data();
        if (is_string($fields['reply_markup'] ?? null)) {
            $fields['reply_markup'] = json_decode($fields['reply_markup'], true, flags: JSON_THROW_ON_ERROR);
        }

        return $fields;
    }

    private function button(string $prefix): string
    {
        $request = Http::recorded(fn (Request $r) => isset($this->fields($r)['reply_markup']['inline_keyboard']))->last()[0];
        $message = $this->fields($request);
        foreach ($message['reply_markup']['inline_keyboard'] as $row) {
            if (str_starts_with($row[0]['callback_data'], $prefix)) {
                return $row[0]['callback_data'];
            }
        }
        $this->fail("Missing button $prefix");
    }

    private function pair(bool $dates = false): string
    {
        $this->interact('pair');
        $this->interact($this->button('pair_add'));
        $this->interact($this->button($dates ? 'pair_self' : 'pair_two'));
        $this->interact('Анастасия', input: true);
        $this->interact('Алексей', input: true);
        if ($dates) {
            $this->assertStringContainsString('Проверь', $this->interact('31.02.1998', input: true));
            $this->interact('15.07.1998', input: true);
            $this->interact('01.01.2003', input: true);
        } else {
            $this->interact($this->button('pair_skip:'));
            $this->interact($this->button('pair_skip:'));
        }

        return $this->button('pair_read:');
    }

    public function test_pair_without_dates_is_private_and_replays_do_not_regenerate(): void
    {
        $this->fakePositions();
        $key = $this->pair();
        $this->assertCount(0, $this->localCalls());
        $text = $this->interact($key);
        $this->assertSame($text, $this->interact($key));
        $delete = $this->button('pair_delete:');
        $update = ['update_id' => 930, 'callback_query' => [
            'id' => 'retry', 'from' => ['id' => 987654321], 'data' => $key,
            'message' => ['chat' => ['type' => 'private', 'id' => 987654321]],
        ]];
        $this->telegram($update)->assertOk();
        $this->telegram($update)->assertOk();
        $this->assertCount(1, $this->localCalls());
        $request = $this->localCalls()[0][0];
        $input = json_decode($request['prompt'], true);
        $this->assertSame(['позиции'], array_keys($input));
        $this->assertSame(DailyCard::PAIR, array_column($input['позиции'], 'позиция'));
        $this->assertCount(6, array_unique(array_column($input['позиции'], 'карта')));
        foreach ($input['позиции'] as $card) {
            $this->assertStringContainsString($card['позиция'].': '.$card['карта']."\nРазбор темы", $text);
        }
        $this->assertStringContainsString('Вывод: Связь', $text);
        $this->assertStringContainsString('Сохранённой пары нет', $this->interact($key, 42));
        $this->interact($delete);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertStringContainsString('Сохранённой пары нет', $this->interact($key));
        $this->assertCount(1, $this->localCalls());
    }

    public function test_pair_numbers_are_calculated_locally_and_edit_invalidates_old_result(): void
    {
        $this->fakePositions();
        $old = $this->pair(true);
        $this->assertStringContainsString('Числа жизненного пути: 4 и 7', $this->interact($old));
        $request = $this->localCalls()[0][0];
        $prompt = json_decode($request['prompt'], true);
        $this->assertSame([4, 7], $prompt['числа жизненного пути']);
        foreach (['Анастасия', 'Алексей', '1998', '2003', '987654321'] as $secret) {
            $this->assertStringNotContainsString($secret, json_encode($request->data(), JSON_UNESCAPED_UNICODE));
        }
        $new = $this->pair();
        $this->assertNotSame($old, $new);
        $this->assertStringNotContainsString('Вывод:', $this->interact($old));
        $this->assertCount(1, $this->localCalls());
        $this->interact($new);
        $next = $this->button('pair_new:');
        $this->interact($next);
        $this->interact($next);
        $this->assertCount(3, $this->localCalls());
    }

    public function test_pair_failure_returns_same_six_cards_without_text(): void
    {
        config(['tarot.provider' => 'ollama']);
        Http::fake([self::LOCAL => Http::response([], 503)]);
        $key = $this->pair();
        $text = $this->interact($key);
        $this->assertSame($text, $this->interact($key));
        $this->assertCount(1, $this->localCalls());
        $this->assertStringNotContainsString('Вывод:', $text);
        $this->assertStringContainsString('недоступна', $text);
        foreach (json_decode($this->localCalls()[0][0]['prompt'], true)['позиции'] as $card) {
            $this->assertStringContainsString($card['позиция'].': '.$card['карта']."\n\n", $text);
        }
    }

    public function test_substituted_card_is_rejected(): void
    {
        config(['tarot.provider' => 'ollama']);
        Http::fake([self::LOCAL => function (Request $request) {
            $fields = $request['format']['required'];
            $parts = array_combine($fields, [
                'Башня указывает на перемены.', 'Сомнения мешают начать.',
                'Стоит уточнить цель.', 'Ясная цель помогает выбрать.', 'Что я хочу изменить?',
            ]);

            return Http::response(['done' => true, 'response' => json_encode($parts)]);
        }]);
        $cards = array_combine(DailyCard::POSITIONS, ['0. Шут', 'I. Маг', 'II. Верховная Жрица']);
        $this->assertNull(app(Interpreter::class)->positions($cards));
        $this->assertCount(1, $this->localCalls());
    }

    public function test_clarifications_reuse_the_same_positions_and_retry_only_failure(): void
    {
        config(['tarot.provider' => 'ollama']);
        $answer = fn ($fields) => ['done' => true, 'response' => json_encode($fields)];
        $this->fakePositions(Http::sequence()->pushStatus(503)
            ->push($answer(['Действие' => 'Запиши, что зависит от тебя.']))
            ->push($answer(['Нюанс' => 'Важна пауза перед выбором.', 'Вопрос' => 'Что можно отложить?'])));
        $this->completeSpread('spread');
        $this->interact($this->button('details:'));
        $act = $this->button('act:');
        $focus = $this->button('focus:');
        $this->assertStringContainsString('ещё раз', $this->interact($act));
        $this->assertStringContainsString('Запиши', $this->interact($act));
        $this->assertStringContainsString('Запиши', $this->interact($act));
        $this->assertStringContainsString('Что можно', $this->interact($focus));
        $this->assertStringContainsString('Важна пауза', $this->interact($focus));
        $this->assertCount(4, $this->localCalls());
        $original = json_decode($this->localCalls()[0][0]['prompt'], true);
        foreach ($this->localCalls() as [$request]) {
            $this->assertSame($original['позиции'], json_decode($request['prompt'], true)['позиции']);
        }
    }

    public function test_private_journal_notes_and_shared_answers_are_local(): void
    {
        $this->fakePositions();
        $this->completeSpread('spread');
        $save = $this->button('save:');
        $this->interact($this->button('details:'));
        $act = $this->button('act:');
        $this->assertStringContainsString('пуст', $this->interact('journal'));
        $this->interact($save);
        $this->assertStringContainsString('Уже', $this->interact($save));
        $open = $this->button('open:');
        $this->interact($open);
        $note = $this->button('note:');
        $remove = $this->button('remove:');
        $this->interact($note);
        $this->assertStringContainsString('Секрет', $this->interact('Секрет', input: true));
        $this->interact($note);
        $this->interact('Личная мысль', input: true);
        foreach ([$note, $open, $remove, $act] as $foreign) {
            $this->assertStringContainsString('недоступ', $this->interact($foreign, 42));
        }
        $this->assertCount(1, $this->localCalls());
        $answer = $this->interact($act);
        $this->assertStringContainsString('Действие:', $answer);
        $entry = $this->interact($open);
        $this->assertStringContainsString($answer, $entry);
        $this->assertStringContainsString('Личная мысль', $entry);
        $this->assertStringNotContainsString('Секрет', $entry);
        $this->assertSame($answer, $this->interact($this->button('act:')));
        $this->interact($remove);
        $this->assertStringContainsString('недоступна', $this->interact($open));
        $this->assertStringContainsString('пуст', $this->interact('journal'));
        $this->assertCount(2, $this->localCalls());
        foreach ($this->localCalls() as [$request]) {
            $payload = json_encode($request->data(), JSON_UNESCAPED_UNICODE);
            foreach (['Секрет', 'Личная мысль', '987654321'] as $private) {
                $this->assertStringNotContainsString($private, $payload);
            }
        }
    }

    public function test_pair_deletion_removes_saved_results_and_notes(): void
    {
        $this->fakePositions();
        $this->interact($this->pair(true));
        $next = $this->button('pair_new:');
        $save = $this->button('save:');
        $act = $this->button('act:');
        $this->interact($act);
        $this->interact($save);
        $open = $this->button('open:');
        $this->interact($next);
        $delete = $this->button('pair_delete:');
        $this->assertStringContainsString('Действие:', $this->interact($open));
        $this->interact($this->button('note:'));
        $this->interact('Личная мысль', input: true);
        $this->interact($delete);
        $this->assertSame([], Storage::disk('local')->allFiles());
        foreach ([$save, $open, $act] as $key) {
            $this->assertStringContainsString('недоступ', $this->interact($key));
        }
        $this->assertCount(3, $this->localCalls());
        $payload = json_decode($this->localCalls()[1][0]['prompt'], true);
        $this->assertSame([4, 7], $payload['числа жизненного пути']);
        $this->assertSame(['позиции', 'числа жизненного пути', 'уточнение'], array_keys($payload));
    }

    public function test_journal_pages_order_by_result_date_without_model_calls(): void
    {
        $this->fakePositions();
        for ($i = 0; $i < 6; $i++) {
            $this->travel(1)->minute();
            $this->completeSpread('spread:'.sprintf('%016x', $i));
            $this->interact($this->button('save:'));
            $keys[] = $this->button('open:');
        }
        $this->assertStringContainsString('1 из 2', $this->interact('journal'));
        $this->assertSame($keys[5], $this->button('open:'));
        $this->interact($this->button('journal:2'));
        $this->assertSame($keys[0], $this->button('open:'));
        $this->travel(3)->days();
        $this->assertStringContainsString('Вывод:', $this->interact($keys[0]));
        $this->assertCount(6, $this->localCalls());
    }

    public function test_year_requires_birth_and_defaults_to_local_year(): void
    {
        $this->fakePositions();
        $this->travelTo(now('UTC')->setDate(2026, 12, 31)->setTime(16, 0));
        $this->interact('number');
        $this->assertStringContainsString('профиле', $this->interact($this->button('years')));
        $this->interact('birth');
        $this->interact('15.07.1998', input: true);
        $this->assertStringContainsString('2026', $this->interact('years'));
        $this->interact('zone');
        $this->interact('Asia/Vladivostok', input: true);
        $this->assertStringContainsString('2027', $this->interact('years'));
        $this->assertCount(0, $this->localCalls());
        $text = $this->interact($this->button('years:2027'));
        $this->assertStringContainsString('1+5+0+7+2+0+2+7 = 24 → 6', $text);
        $this->assertStringContainsString('Тема года:', $text);
        $this->assertStringContainsString('На что обратить внимание:', $text);
        $this->assertStringContainsString('Вопрос:', $text);
        $this->interact('birth');
        $this->interact('15.07.1980', input: true);
        $this->assertSame($text, $this->interact('years:2027'));
        $this->interact('years:input');
        $this->interact('случайный текст', input: true);
        $this->assertSame($text, $this->interact('2027', input: true));
        $this->assertCount(1, $this->localCalls());
        $request = $this->localCalls()[0][0];
        $this->assertSame(['тип' => 'Личный год', 'год' => 2027, 'число' => 6], json_decode($request['prompt'], true));
        foreach (['1998', '1980', 'Vladivostok', '987654321', 'случайный текст'] as $private) {
            $this->assertStringNotContainsString($private, json_encode($request->data(), JSON_UNESCAPED_UNICODE));
        }
    }

    public function test_failed_year_keeps_the_calculation_and_can_be_retried(): void
    {
        config(['tarot.provider' => 'ollama']);
        Http::fake([self::LOCAL => Http::sequence()->pushStatus(503)->push([
            'done' => true, 'response' => json_encode(['Тема года' => 'Внимание к планам', 'На что обратить внимание' => 'Выбор задач', 'Вопрос' => 'Что сейчас важно?']),
        ])]);
        $this->interact('birth');
        $this->interact('15.07.1998', input: true);
        $this->assertSame("Личный год · 2027\n1+5+0+7+2+0+2+7 = 24 → 6\n\nТрактовка сейчас недоступна.", $this->interact('years:2027'));
        $this->assertStringContainsString('Что сейчас важно?', $this->interact('years:2027'));
        $this->assertCount(2, $this->localCalls());
    }

    public function test_incomplete_follow_up_is_not_saved(): void
    {
        config(['tarot.provider' => 'ollama']);
        $reply = fn ($nuance) => ['done' => true, 'response' => json_encode([
            'Нюанс' => $nuance, 'Вопрос' => 'Где можно замедлиться?',
        ])];
        $this->fakePositions(Http::sequence()
            ->push($reply('Карта'))->push($reply('Спешка мешает услышать собеседника.')));
        $this->completeSpread('spread');
        $this->interact($this->button('details:'));
        $focus = $this->button('focus:');
        $this->assertStringContainsString('ещё раз', $this->interact($focus));
        $this->assertStringContainsString('Спешка', $this->interact($focus));
        $this->assertCount(3, $this->localCalls());
    }

    private const CF = 'https://api.cloudflare.com/client/v4/accounts/*';

    private const GROQ = 'https://api.groq.com/openai/v1/chat/completions';

    private function providers()
    {
        return Http::recorded(fn (Request $r) => ! str_starts_with($r->url(), 'https://api.telegram.org/'))->values();
    }

    private function cloudParts(array $positions): array
    {
        $parts = [];
        foreach ($positions as $position) {
            $parts[$position] = "Разбор позиции «{$position}».";
        }

        return $parts + ['Вывод' => self::BODY, 'Вопрос' => self::QUESTION];
    }

    public function test_cloud_pair_is_one_private_request_without_groq_and_journal_is_offline(): void
    {
        config(['tarot.provider' => 'cloud']);
        $parts = $this->cloudParts(DailyCard::PAIR);
        Http::fake([self::CF => Http::response(['success' => true, 'result' => ['response' => $parts]])]);
        $button = $this->pair(true);
        $this->assertCount(0, $this->providers());
        $first = $this->interact($button);
        foreach ($parts as $part) {
            $this->assertStringContainsString($part, $first);
        }
        $this->assertSame($first, $this->interact($button));
        $this->interact($this->button('save:'));
        $open = $this->button('open:');
        $this->interact($open);
        $this->interact($this->button('note:'));
        $this->interact('Тайная запись', input: true);
        $this->interact($open);
        $this->assertCount(1, $this->providers());
        $request = $this->providers()[0][0];
        $this->assertTrue($request->hasHeader('Authorization', 'Bearer cf-test-only'));
        $this->assertSame('json_schema', $request['response_format']['type']);
        $this->assertSame(array_keys($parts), $request['response_format']['json_schema']['required']);
        $payload = json_decode($request['messages'][1]['content'], true);
        $this->assertSame(['позиции', 'числа жизненного пути', 'тип'], array_keys($payload));
        $this->assertSame([4, 7], $payload['числа жизненного пути']);
        $this->assertSame(DailyCard::PAIR, array_column($payload['позиции'], 'позиция'));
        foreach (['Анастасия', 'Алексей', '1998', '2003', '987654321', 'Тайная запись', 'cf-test-only'] as $private) {
            $this->assertStringNotContainsString($private, json_encode($request->data(), JSON_UNESCAPED_UNICODE));
        }
    }

    public function test_cloud_rate_limit_falls_back_with_identical_cards_and_honours_pause(): void
    {
        config(['tarot.provider' => 'cloud', 'tarot.groq.key' => 'groq-test-only']);
        $parts = $this->cloudParts(DailyCard::POSITIONS);
        Http::fake([
            self::CF => Http::sequence()->push([], 429, ['Retry-After' => '60'])->push(['result' => ['response' => $parts]]),
            self::GROQ => Http::response(['choices' => [['message' => ['content' => json_encode($parts)]]]]),
        ]);
        $key = 'spread:0000000000000001';
        $text = $this->completeSpread($key);
        $this->assertStringContainsString(self::QUESTION, $text);
        $this->assertSame($text, $this->interact($key));
        $this->assertCount(2, $this->providers());
        $this->assertSame($this->providers()[0][0]['messages'], $this->providers()[1][0]['messages']);
        $this->assertTrue($this->providers()[1][0]['response_format']['json_schema']['strict']);
        $this->assertSame($this->providers()[0][0]['response_format']['json_schema'], $this->providers()[1][0]['response_format']['json_schema']['schema']);
        $this->completeSpread('spread:0000000000000002');
        $this->assertSame(self::GROQ, $this->providers()[2][0]->url());
        $this->travel(61)->seconds();
        $this->completeSpread('spread:0000000000000003');
        $this->assertCount(4, $this->providers());
        $this->assertStringContainsString('api.cloudflare.com', $this->providers()[3][0]->url());
    }

    public function test_invalid_cloud_answer_uses_one_backup_even_on_validation_failure(): void
    {
        config(['tarot.provider' => 'cloud', 'tarot.groq.key' => 'test-groq', 'tarot.order' => ['cloudflare', 'groq', 'cloudflare']]);
        $parts = $this->cloudParts(DailyCard::PAIR);
        $parts['Будущее'] = 'Гарантирую свадьбу в мае.';
        Http::fake([
            self::CF => Http::response(['result' => ['response' => json_encode($parts)]]),
            self::GROQ => Http::response(['choices' => [['message' => ['content' => '{}']]]]),
        ]);
        $key = $this->pair();
        $text = $this->interact($key);
        $this->assertStringContainsString('недоступна', $text);
        $this->assertStringNotContainsString('Гарантирую', $text);
        foreach (DailyCard::PAIR as $position) {
            $this->assertStringContainsString($position.':', $text);
        }
        $this->assertSame($text, $this->interact($key));
        $this->assertCount(2, $this->providers());
    }

    public function test_cloud_daily_cache_and_groq_first_timeout(): void
    {
        config(['tarot.provider' => 'cloud', 'tarot.groq.key' => 'test-groq', 'tarot.order' => ['groq', 'cloudflare']]);
        Http::fake([
            self::GROQ => Http::failedConnection(),
            self::CF => Http::response(['result' => ['response' => ['interpretation' => self::BODY, 'question' => self::QUESTION]]]),
        ]);
        $first = $this->interact('daily_card');
        $this->assertStringContainsString(self::BODY, $first);
        $this->assertSame($first, $this->interact('daily_card'));
        $this->assertCount(2, $this->providers());
    }

    public function test_cloud_without_reserve_does_not_contact_local_or_paid_services(): void
    {
        config(['tarot.provider' => 'cloud']);
        Http::fake([self::CF => Http::response([], 503)]);
        $this->assertStringContainsString('недоступна', $this->completeSpread('spread'));
        $this->assertCount(1, $this->providers());
    }

    public function test_cloud_year_and_clarification_use_only_calculated_data_after_server_error(): void
    {
        config(['tarot.provider' => 'cloud', 'tarot.groq.key' => 'test-groq']);
        $year = ['Тема года' => 'Работа с планами', 'На что обратить внимание' => 'Выбор задач', 'Вопрос' => self::QUESTION];
        Http::fake([
            self::CF => Http::sequence()->pushStatus(502)
                ->push(['result' => ['response' => $this->cloudParts(DailyCard::POSITIONS)]])
                ->push(['result' => ['response' => ['Действие' => 'Запиши один посильный шаг.']]]),
            self::GROQ => Http::response(['choices' => [['message' => ['content' => json_encode($year)]]]]),
        ]);
        $this->interact('birth');
        $this->interact('15.07.1998', input: true);
        $answer = $this->interact('years:2027');
        $this->assertStringContainsString('Выбор задач', $answer);
        $this->assertSame($answer, $this->interact('years:2027'));
        $this->completeSpread('spread');
        $this->interact($this->button('save:'));
        $open = $this->button('open:');
        $this->interact($open);
        $this->interact($this->button('note:'));
        $this->interact('Заметка для себя', input: true);
        $action = $this->button('act:');
        $this->assertStringContainsString('посильный шаг', $this->interact($action));
        $this->interact($action);
        $calls = $this->providers();
        $this->assertCount(4, $calls);
        $this->assertSame(['тип' => 'Личный год', 'год' => 2027, 'число' => 6], json_decode($calls[1][0]['messages'][1]['content'], true));
        $input = json_decode($calls[3][0]['messages'][1]['content'], true);
        $this->assertSame(['позиции', 'уточнение'], array_keys($input));
        $this->assertSame(json_decode($calls[2][0]['messages'][1]['content'], true)['позиции'], $input['позиции']);
        foreach ($calls as [$request]) {
            $body = json_encode($request->data(), JSON_UNESCAPED_UNICODE);
            foreach (['Заметка для себя', '1998', '987654321'] as $private) {
                $this->assertStringNotContainsString($private, $body);
            }
        }
    }

    private function activeHand(): array
    {
        return Cache::get('hand:profiles/'.hash_hmac('sha256', '987654321', config('app.key')));
    }

    private function edits()
    {
        return Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/editMessageText'))
            ->map(fn ($pair) => $pair[0])->values();
    }

    public function test_manual_cards_stay_hidden_and_only_the_third_pick_calls_the_model(): void
    {
        $this->fakePositions();
        $prefix = $this->startSpread();
        $deck = $this->activeHand()['deck'];
        $this->assertCount(6, array_unique($deck));
        $this->assertEmpty(array_diff($deck, require resource_path('tarot/major_arcana.php')));
        $board = $this->edits()->last();
        $rows = $board['reply_markup']['inline_keyboard'];
        $this->assertSame([3, 3, 1, 1], array_map('count', $rows));
        $this->assertStringContainsString('Открыто 0 из 3', $board['text']);
        foreach (array_merge(...array_slice($rows, 0, 2)) as $index => $button) {
            $this->assertSame((string) ($index + 1), $button['text']);
            $this->assertSame($prefix.($index + 1), $button['callback_data']);
        }
        foreach ($deck as $card) {
            $this->assertStringNotContainsString(explode('. ', $card, 2)[1], $board['text']);
        }
        $this->interact($prefix.'open');
        $this->assertSame($deck, $this->activeHand()['deck']);
        $first = $this->interact($prefix.'5');
        $this->assertStringContainsString('Открыто 1 из 3', $first);
        $this->assertStringContainsString('Ситуация: '.$deck[5], $first);
        $before = $this->edits()->count();
        $this->interact($prefix.'5');
        $this->interact($prefix.'open');
        $this->assertCount($before, $this->edits());
        $second = $this->interact($prefix.'2');
        $this->assertStringContainsString('Открыто 2 из 3', $second);
        $this->assertStringContainsString('Что мешает: '.$deck[2], $second);
        $this->assertCount(0, $this->localCalls());

        $update = ['update_id' => 731, 'callback_query' => [
            'id' => 'third', 'data' => $prefix.'6', 'from' => ['id' => 987654321],
            'message' => ['message_id' => 55, 'chat' => ['id' => 987654321, 'type' => 'private']],
        ]];
        $this->telegram($update)->assertOk();
        $this->telegram($update)->assertOk();
        $this->interact($prefix.'1');
        $this->assertCount(1, $this->localCalls());
        $payload = json_decode($this->localCalls()[0][0]['prompt'], true);
        $this->assertSame(['позиции'], array_keys($payload));
        $this->assertSame(DailyCard::POSITIONS, array_column($payload['позиции'], 'позиция'));
        $this->assertSame([$deck[5], $deck[2], $deck[6]], array_column($payload['позиции'], 'карта'));
        $events = Http::recorded(fn (Request $r) => ! str_ends_with($r->url(), '/answerCallbackQuery'))->values();
        [$waiting,$model,$finished] = $events->slice(-3)->map(fn ($pair) => $pair[0])->values()->all();
        $this->assertStringContainsString('Готовлю трактовку…', $waiting['text']);
        $this->assertSame([], $waiting['reply_markup']['inline_keyboard']);
        $this->assertSame(self::LOCAL, $model->url());
        foreach ([$waiting, $finished] as $message) {
            $this->assertSame(55, $message['message_id']);
            $this->assertStringContainsString('На что обратить внимание: '.$deck[6], $message['text']);
            foreach ([1, 3, 4] as $hidden) {
                $this->assertStringNotContainsString($deck[$hidden], $message['text']);
            }
        }
        $this->assertSame(['Полная трактовка', 'Сохранить в дневник', 'В меню'],
            array_column(array_column($finished['reply_markup']['inline_keyboard'], 0), 'text'));
        $this->interact($this->button('details:'));
        $this->assertNotEmpty($this->button('act:'));
        $this->assertCount(1, $this->localCalls());
    }

    public function test_themed_reading_uses_selected_theme_and_details_need_no_second_request(): void
    {
        $this->fakePositions();
        $this->interact('spread');
        $topic = $this->button('hand:');
        $this->assertStringEndsWith(':theme-love', $topic);
        $this->assertStringContainsString('Любовь', $this->interact($topic));
        $prefix = substr($topic, 0, -strlen('theme-love'));
        foreach ([2, 1, 4] as $choice) {
            $summary = $this->interact($prefix.$choice);
        }
        $this->assertStringContainsString('Вывод:', $summary);
        $this->assertCount(1, $this->localCalls());
        $input = json_decode($this->localCalls()[0][0]['prompt'], true);
        $this->assertSame('Любовь', $input['тема']);
        $this->assertSame(DailyCard::POSITIONS, array_column($input['позиции'], 'позиция'));
        $details = $this->button('details:');
        $this->assertStringContainsString('Любовь', $this->interact($details));
        $this->assertStringContainsString('Расклад недоступен', $this->interact($details, 42));
        $this->assertCount(1, $this->localCalls());
    }

    public function test_hand_rejects_strangers_old_messages_superseded_and_expired_buttons(): void
    {
        $this->fakePositions();
        $old = $this->startSpread();
        $prefix = $this->startSpread();
        $state = $this->activeHand();
        $before = $this->edits()->count();
        $this->interact($old.'5');
        $this->interact($prefix.'5', 42);
        $this->telegram(['callback_query' => [
            'id' => 'other', 'data' => $prefix.'2', 'from' => ['id' => 987654321],
            'message' => ['message_id' => 56, 'chat' => ['id' => 987654321, 'type' => 'private']],
        ]])->assertOk();
        $this->assertSame($state, $this->activeHand());
        $this->assertCount($before, $this->edits());
        $this->travel(49)->hours();
        $this->assertStringContainsString('истёк', $this->interact($prefix.'6'));
        $this->assertStringStartsWith('spread:', $this->button('spread:'));
        $this->assertCount(0, $this->localCalls());
    }

    public function test_retry_is_single_use_and_retains_all_three_selected_cards(): void
    {
        config(['tarot.provider' => 'cloud']);
        Http::fake([self::CF => Http::sequence()->pushStatus(503)->pushStatus(503)
            ->push(['result' => ['response' => $this->cloudParts(DailyCard::POSITIONS)]])]);
        $prefix = $this->startSpread();
        foreach ([5, 2, 6] as $slot) {
            $failed = $this->interact($prefix.$slot);
        }
        $retry = $this->button($prefix.'retry-');
        $this->assertSame('Повторить трактовку', $this->edits()->last()['reply_markup']['inline_keyboard'][0][0]['text']);
        $this->interact($prefix.'6');
        $this->assertCount(1, $this->providers());
        $this->interact($retry);
        $again = $this->button($prefix.'retry-');
        $this->assertNotSame($retry, $again);
        $this->interact($retry);
        $this->assertCount(2, $this->providers());
        $success = $this->interact($again);
        $this->interact($again);
        $this->assertCount(3, $this->providers());
        $input = $this->providers()[0][0]['messages'];
        foreach ($this->providers() as [$request]) {
            $this->assertSame($input, $request['messages']);
        }
        foreach (json_decode($input[1]['content'], true)['позиции'] as $item) {
            $this->assertStringContainsString($item['карта'], $failed);
            $this->assertStringContainsString($item['карта'], $success);
        }
        $this->assertStringNotContainsString('Вывод:', $failed);
        $this->assertStringContainsString(self::QUESTION, $success);
    }

    public function test_v3_ritual_splits_native_navigation_and_inline_keyboards_and_illustrates_exact_cards(): void
    {
        $this->fakePositions();
        $this->interact('/start', input: true);
        $this->interact($this->button('mystic:'));
        $this->assertTrue(Http::recorded(fn (Request $r) => ($this->fields($r)['reply_markup']['remove_keyboard'] ?? false) === true)->isNotEmpty());
        $theme = $this->button('hand:');
        $this->assertStringEndsWith(':theme-love', $theme);
        $this->assertStringContainsString('Выбери 3 карты из 6.', $this->interact($theme));
        $scene = Http::recorded(fn (Request $r) => $r->hasFile('photo', null, 'deck-love.png'))->sole()[0];
        $buttons = $this->fields($scene)['reply_markup']['inline_keyboard'];
        $this->assertSame([['Карта 1', 'Карта 2'], ['Карта 3', 'Карта 4'], ['Карта 5', 'Карта 6'], ['Отмена']],
            array_map(fn ($row) => array_column($row, 'text'), $buttons));
        $prefix = substr($theme, 0, -strlen('theme-love'));
        $deck = $this->activeHand()['deck'];
        $this->assertStringContainsString('Выбрано 1 из 3.', $this->interact($prefix.'2'));
        $before = Http::recorded()->count();
        $this->interact($prefix.'2');
        $this->assertCount($before + 1, Http::recorded()); // only callback acknowledgement
        $this->interact($prefix.'4');
        $this->assertCount(0, $this->localCalls());
        $this->assertStringContainsString('Вывод:', $this->interact($prefix.'1'));
        $photo = Http::recorded(fn (Request $r) => $r->hasFile('photo', null, 'three-arcana.png'));
        if (function_exists('imagecreatetruecolor')) {
            $out = $this->fields($photo->sole()[0]);
            $this->assertSame([960, 554], array_slice(getimagesizefromstring($out['photo']), 0, 2));
            $this->assertSame(app(MysticArt::class)->collage([$deck[2], $deck[4], $deck[1]]), $out['photo']);
        } else {
            $this->assertCount(0, $photo);
            $out = $this->fields(Http::recorded()->last()[0]);
            $this->assertStringContainsString('Вывод:', $out['text']);
        }
        $this->assertSame(['Полная трактовка', '✨ Сохранить'], array_column(array_column($out['reply_markup']['inline_keyboard'], 0), 'text'));
        $this->assertNull($out['reply_markup']['keyboard'] ?? null);
        $this->assertCount(2, Http::recorded(fn (Request $r) => isset($this->fields($r)['reply_markup']['keyboard'])));
        $save = $this->button('save:');
        $this->assertStringContainsString('Разбор темы', $this->interact($this->button('details:')));
        $this->assertStringContainsString('Сохранено в дневнике', $this->interact($save));
        $this->assertStringContainsString('Дневник', $this->interact('📖 Дневник', input: true));
        $journal = $this->button('open:');
        $this->assertStringContainsString('Разбор темы', $this->interact($journal));
        $this->assertCount(1, $this->localCalls());
        $this->assertSame([$deck[2], $deck[4], $deck[1]],
            array_column(json_decode($this->localCalls()[0][0]['prompt'], true)['позиции'], 'карта'));
    }

    public function test_v3_cancel_restores_navigation_and_rejects_stale_hand(): void
    {
        $this->fakePositions();
        $this->interact('/start', input: true);
        $this->interact($this->button('mystic:'));
        $theme = $this->button('hand:');
        $this->interact($theme);
        $prefix = substr($theme, 0, -strlen('theme-love'));
        $this->interact($prefix.'1');
        $this->assertStringContainsString('Что подскажут карты?', $this->interact($prefix.'cancel'));
        $before = Http::recorded()->count();
        $this->interact($prefix.'2');
        $this->assertCount($before + 1, Http::recorded());
        $this->assertCount(0, $this->localCalls());
        $this->assertNull($this->activeHandOptional());
    }

    public function test_v3_profile_prompt_hides_navigation_then_restores_it(): void
    {
        $this->interact('/start', input: true);
        $this->interact('👤 Профиль', input: true);
        $this->interact($this->button('profile'));
        $this->interact($this->button('birth'));
        $this->assertCount(1, Http::recorded(fn (Request $r) => ($this->fields($r)['reply_markup']['remove_keyboard'] ?? false) === true));
        $this->assertStringContainsString('Проверь данные', $this->interact('31.02.1998', input: true));
        $this->assertStringContainsString('15.07.1998', $this->interact('15.07.1998', input: true));
        $this->assertCount(2, Http::recorded(fn (Request $r) => isset($this->fields($r)['reply_markup']['keyboard'])));
        $this->assertCount(1, Http::recorded(fn (Request $r) => ($this->fields($r)['reply_markup']['remove_keyboard'] ?? false) === true));
    }

    public function test_v3_all_arcana_are_distinct_and_day_card_uses_the_matching_face(): void
    {
        $art = app(MysticArt::class);
        $hashes = [];
        foreach (require resource_path('tarot/major_arcana.php') as $arcana) {
            $png = $art->face($arcana);
            $this->assertNotNull($png);
            $this->assertSame([320, 480], array_slice(getimagesizefromstring($png), 0, 2));
            $hashes[] = hash('sha256', $png);
        }
        $this->assertCount(22, array_unique($hashes));
        $this->interact('daily_card');
        $photo = Http::recorded(fn (Request $r) => $r->hasFile('photo', null, 'daily-arcana.png'))->sole()[0];
        $parts = $this->fields($photo);
        $card = explode("\n", $parts['caption'])[1];
        $this->assertSame($art->face($card), $parts['photo']);
    }

    public function test_v3_retry_and_transport_fallback_keep_selection_and_one_generation_per_attempt(): void
    {
        config(['tarot.provider' => 'cloud']);
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::preventStrayRequests();
        Http::fake([
            'https://api.telegram.org/*/sendPhoto' => Http::response(['ok' => false], 400),
            'https://api.telegram.org/*' => Http::response(['ok' => true]),
            self::CF => Http::sequence()->pushStatus(503)
                ->push(['result' => ['response' => $this->cloudParts(DailyCard::POSITIONS)]]),
        ]);
        $this->interact('/start', input: true);
        $this->interact($this->button('mystic:'));
        $theme = $this->button('hand:');
        $this->interact($theme);
        $prefix = substr($theme, 0, -strlen('theme-love'));
        foreach ([2, 4, 1] as $slot) {
            $first = $this->interact($prefix.$slot);
        }
        $this->assertStringContainsString('повторить с теми же картами', $first);
        $retry = $this->button($prefix.'retry-');
        $this->assertStringContainsString('Вывод:', $this->interact($retry));
        $this->interact($retry);
        $this->assertCount(2, $this->providers());
        $this->assertSame($this->providers()[0][0]['messages'], $this->providers()[1][0]['messages']);
        $this->assertNotEmpty($this->button('details:'));
    }

    public function test_section_art_keeps_passive_controls_and_does_not_decorate_forms_or_confirmations(): void
    {
        $this->enableOpenAI();
        $this->interact('/start', input: true);
        $this->assertStringContainsString('О себе', $this->interact('👤 Профиль', input: true));
        $this->assertSame(app(MysticArt::class)->scene('profile'), $this->sectionPhoto('profile.png')['photo']);
        $this->interact($this->button('numerology'));
        $this->assertSame(app(MysticArt::class)->scene('numerology'), $this->sectionPhoto('numerology.png')['photo']);
        $this->assertCalls(0);

        $this->assertStringContainsString('дату рождения', $this->interact($this->button('number')));
        $this->assertStringEndsWith('/sendMessage', Http::recorded()->last()[0]->url());
        $this->assertStringContainsString('Проверь данные', $this->interact('99.12.1998', input: true));
        $this->assertStringEndsWith('/sendMessage', Http::recorded()->last()[0]->url());
        $this->assertStringContainsString('Дата сохранена', $this->interact('15.07.1998', input: true));
        $this->assertStringEndsWith('/sendMessage', Http::recorded()->last()[0]->url());
        $this->assertCalls(0);

        $this->interact($this->button('number'));
        $number = $this->sectionPhoto('numerology.png');
        $this->assertStringContainsString('15.07.1998', $number['caption']);
        $this->assertSame('years', $number['reply_markup']['inline_keyboard'][0][0]['callback_data']);
        $this->interact($this->button('years'));
        $year = $this->sectionPhoto('personal-year.png');
        $this->assertStringContainsString('Личный год', $year['caption']);
        $this->assertNotSame($number['photo'], $year['photo']);
        $this->assertStringContainsString('→ 6', $this->interact('years:2027'));
        $this->assertStringContainsString('2027', $this->sectionPhoto('personal-year.png')['caption']);
        $this->assertStringContainsString('Дневник пуст', $this->interact('📖 Дневник', input: true));
        $journal = $this->sectionPhoto('journal.png');
        $this->assertSame([], $journal['reply_markup']['inline_keyboard']);
        $this->assertCount(2, Http::recorded(fn (Request $r) => isset($this->fields($r)['reply_markup']['keyboard'])));
        $this->assertCount(1, Http::recorded(fn (Request $r) => isset($this->fields($r)['reply_markup']['remove_keyboard'])));
        $this->assertCalls(1); // only the requested numerology reading; UI has no model calls
    }

    public function test_totem_illustration_uses_exact_existing_numeric_id_without_extra_calls(): void
    {
        $this->enableOpenAI();
        $art = app(MysticArt::class);
        $seen = [];
        foreach (BirthNumber::SYMBOLS as $code => $animal) {
            $png = $art->totem($code);
            $this->assertNotNull($png, $animal);
            $this->assertSame(IMAGETYPE_PNG, getimagesizefromstring($png)[2]);
            $seen[] = hash('sha256', $png);
        }
        $this->assertCount(9, array_unique($seen));
        $this->assertNull($art->totem(0));
        $this->assertNull($art->totem(10));

        $this->interact('totem');
        $this->interact('01.01.2000', input: true); // 0+1+0+1+2 = 4, bear
        $this->assertStringContainsString('4 → Медведь', $this->interact('totem'));
        $photo = $this->sectionPhoto('totem-04.png');
        $this->assertSame($art->totem(4), $photo['photo']);
        $request = Http::recorded(fn (Request $r) => $r->url() === self::API)->sole()[0];
        $this->assertSame(['животное' => 'Медведь'], json_decode($request['input'], true)['result']);
        $this->assertCalls(1);
    }

    public function test_missing_totem_art_preserves_specific_result_and_buttons(): void
    {
        $this->enableOpenAI();
        $art = \Mockery::mock(MysticArt::class)->makePartial();
        $art->shouldReceive('totem')->once()->with(4)->andReturnNull();
        $this->instance(MysticArt::class, $art);
        $this->interact('totem');
        $this->interact('01.01.2000', input: true);
        $this->assertStringContainsString('4 → Медведь', $this->interact('totem'));
        $request = Http::recorded()->last()[0];
        $this->assertStringEndsWith('/sendMessage', $request->url());
        $this->assertSame('about', $this->fields($request)['reply_markup']['inline_keyboard'][0][0]['callback_data']);
        $this->assertCalls(1);
    }

    public function test_each_existing_spread_theme_uses_its_own_art_and_pair_reuses_its_scene(): void
    {
        $art = app(MysticArt::class);
        $seen = [];
        foreach (['love', 'work', 'choice', 'general'] as $scene) {
            $this->interact('mystic');
            $base = substr($this->button('hand:'), 0, -strlen('theme-love'));
            $this->interact($base.($scene === 'general' ? 'theme' : 'theme-'.$scene));
            $photo = $this->sectionPhoto("deck-$scene.png");
            $this->assertSame($art->scene($scene), $photo['photo']);
            $seen[] = hash('sha256', $photo['photo']);
        }
        $this->assertCount(4, array_unique($seen));
        $this->interact('pair');
        $this->assertSame($art->scene('pair'), $this->sectionPhoto('pair.png')['photo']);
        $this->assertCount(0, $this->providers());
    }

    private function sectionPhoto(string $filename): array
    {
        $previous = Http::recorded()->last()[0];
        $this->assertTrue($previous->hasFile('photo', null, $filename));
        return $this->fields($previous);
    }

    private function activeHandOptional(): ?array
    {
        return Cache::get('hand:profiles/'.hash_hmac('sha256', '987654321', config('app.key')));
    }

    private function telegram(array $body)
    {
        return $this->postJson(self::ENDPOINT, $body, [
            'X-Telegram-Bot-Api-Secret-Token' => self::SECRET,
        ]);
    }
}
