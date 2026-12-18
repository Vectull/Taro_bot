<?php

namespace App\Services\Tarot;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

class Interpreter
{
    public function __construct(private CloudClient $cloud) {}

    private const ERROR = 'Трактовка сейчас недоступна.';

    private function changesResult(string $text): bool
    {
        $cards = require resource_path('tarot/major_arcana.php');
        $symbols = array_merge($cards, BirthNumber::SYMBOLS);
        foreach ($symbols as $symbol) {
            $name = preg_replace('/^(?:0|[IVX]+)\. /', '', $symbol);
            if (preg_match('/\b'.preg_quote($name, '/').'\b/u', $text)) {
                return true;
            }
        }

        return (bool) preg_match('/\b(?:число|цифра)\s*[—:–-]?\s*(?:один|два|три|четыре|пять|шесть|семь|восемь|девять)\b/iu', $text);
    }

    private function allowed(string $type, array $result): bool
    {
        $deck = require resource_path('tarot/major_arcana.php');

        return match ($type) {
            'Карта дня' => array_keys($result) === ['карта'] && in_array($result['карта'], $deck, true),
            'Расклад на три карты' => array_keys($result) === DailyCard::POSITIONS
                && count(array_filter($result, fn ($card) => in_array($card, $deck, true))) === 3
                && count(array_unique($result)) === 3,
            'Нумерология' => array_keys($result) === ['число'] && in_array($result['число'], range(1, 9), true),
            'Тотем' => array_keys($result) === ['животное'] && in_array($result['животное'], BirthNumber::SYMBOLS, true),
            default => false,
        };
    }

    public function explain(int $id, string $type, array $result, ?string $day = null, ?string $topic = null): string
    {
        $provider = config('tarot.provider');
        if (! $this->allowed($type, $result) || ! in_array($provider, ['ollama', 'openai', 'cloud'], true)
            || ($provider !== 'cloud' && ! config("tarot.$provider.model")) || ($provider === 'openai' && ! config('tarot.openai.key'))) {
            return self::ERROR;
        }

        try {
            $user = hash_hmac('sha256', (string) $id, config('app.key'));
            $answer = Cache::lock("gpt:busy:$user", 45)->get(function () use ($provider, $user, $day, $type, $result, $topic) {
                $ttl = 259200;
                if ($provider === 'cloud' && $day === null) {
                    $cacheInput = [$type, $result];
                    if (isset(DailyCard::TOPICS[$topic])) {
                        $cacheInput[] = DailyCard::TOPICS[$topic];
                    }
                    $day = hash('sha256', serialize($cacheInput));
                    $ttl = 86400;
                }
                $key = "$provider:daily:$user:$day";
                if ($day !== null && ($cached = Cache::get($key)) !== null) {
                    return $cached;
                }
                if ($provider === 'openai' && ! $this->reserve($user)) {
                    return 'Дневной лимит трактовок исчерпан.';
                }
                $text = $this->generate($type, $result, $topic);
                if ($day !== null && $text !== null) {
                    Cache::put($key, $text, $ttl);
                }

                return $text;
            });

            return $answer ?: self::ERROR;
        } catch (Throwable) {
            // HTTP exceptions can contain authentication details. Never report them.
            return self::ERROR;
        }
    }

    private function reserve(string $user): bool
    {
        // Reserve before sending. Even a timed-out request may have been billed.
        return Cache::lock('gpt:budget', 5)->block(1, function () use ($user) {
            $now = now('Europe/Moscow');
            $day = $now->toDateString();
            $global = "gpt:total:$day";
            $personal = "gpt:user:$day:$user";
            $total = Cache::get($global, 0);
            $used = Cache::get($personal, 0);
            if ($total >= config('tarot.openai.bot_limit') || $used >= config('tarot.openai.user_limit')) {
                return false;
            }

            return Cache::put($global, $total + 1, 172800) && Cache::put($personal, $used + 1, 172800);
        });
    }

    private function structured(array $input, string $system, array $fields, int $tokens, callable $validate): array|string|null
    {
        $json = json_encode($input, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (config('tarot.provider') === 'cloud') {
            return $this->cloud->request($json, $system, $fields, $tokens, $validate);
        }
        if (config('tarot.provider') !== 'ollama') {
            return null;
        }
        $raw = $this->local($json, $system, $fields, $tokens);

        return $raw === null ? null : $validate($raw);
    }

    private function local(string $input, string $system, array $fields, int $tokens = 144): ?string
    {
        $schema = [
            'type' => 'object',
            'properties' => array_fill_keys($fields, ['type' => 'string']),
            'required' => $fields,
            'additionalProperties' => false,
        ];
        if ($tokens > 320) {
            foreach ($fields as $field) {
                $schema['properties'][$field]['pattern'] = $field === 'Вопрос'
                    ? '^[^.!?]{12,125}[?]$' : '^[^.!?]{12,125}[.]$';
            }
        }
        $response = Http::withoutRedirecting()->connectTimeout(2)
            ->timeout($tokens > 320 ? 40 : max(1, min(35, config('tarot.ollama.timeout'))))
            ->post('http://127.0.0.1:11434/api/generate', [
                'model' => config('tarot.ollama.model'),
                'system' => $system,
                'prompt' => $input,
                'stream' => false,
                'format' => $schema,
                'keep_alive' => '20m',
                'options' => ['num_ctx' => 1024, 'num_predict' => $tokens, 'temperature' => 0.2,
                    'num_gpu' => config('tarot.ollama.gpu_layers'), 'num_thread' => 6],
            ]);

        return $response->successful() && $response->json('done') === true
            ? $response->json('response') : null;
    }

    private function positionInput(array $cards, array $numbers): ?array
    {
        $pair = array_keys($cards) === DailyCard::PAIR;
        if ((! $pair && array_keys($cards) !== DailyCard::POSITIONS)
            || count(array_unique($cards)) !== count($cards)
            || array_diff($cards, require resource_path('tarot/major_arcana.php'))
            || ($numbers && (! $pair || count($numbers) !== 2 || ! array_is_list($numbers)
                || count(array_filter($numbers, fn ($n) => is_int($n) && $n >= 1 && $n <= 9)) !== 2))) {
            return null;
        }
        $input = ['позиции' => []];
        foreach ($cards as $position => $card) {
            $input['позиции'][] = ['позиция' => $position, 'карта' => $card];
        }
        if ($numbers) {
            $input['числа жизненного пути'] = $numbers;
        }

        return $input;
    }

    public function clarify(string $kind, array $cards, array $numbers, ?string $topic = null): ?string
    {
        $input = $this->positionInput($cards, $numbers);
        if (! $input || ! in_array($kind, ['act', 'focus'], true)) {
            return null;
        }
        if (isset(DailyCard::TOPICS[$topic]) && array_keys($cards) === DailyCard::POSITIONS) {
            $input['тема'] = DailyCard::TOPICS[$topic];
        }
        $action = $kind === 'act';
        $input['уточнение'] = $action ? 'Что я могу сделать?' : 'На что обратить внимание?';

        return $this->shortAnswer($input,
            $action ? ['Действие'] : ['Нюанс', 'Вопрос'],
            $action ? 'Предложи одно конкретное действие, которое я могу выполнить самостоятельно на основе этих карт и темы, если она указана.'
                : 'В поле Нюанс опиши одним полным предложением, какое противоречие между позициями можно упустить в рамках темы, если она указана. В поле Вопрос задай один вопрос для размышления.');
    }

    public function personalYear(int $year, int $number): ?string
    {
        if ($year < 1000 || $year > 9999 || $number < 1 || $number > 9) {
            return null;
        }

        return $this->shortAnswer(['тип' => 'Личный год', 'год' => $year, 'число' => $number],
            ['Тема года', 'На что обратить внимание', 'Вопрос'],
            'Объясни символическое значение числа личного года. Назови тему, один практический ориентир и задай вопрос для размышления.');
    }

    private function shortAnswer(array $input, array $fields, string $instruction): ?string
    {
        try {
            return $this->structured($input,
                $instruction.' По-русски, одно короткое предложение в каждом поле. Не называй карты, числа и даты. Без предсказаний, обещаний и утверждений о чужих чувствах.',
                $fields, 200, function (string $raw) use ($fields, $input) {
                    $parts = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
                    $lines = [];
                    foreach ($fields as $field) {
                        $part = $parts[$field] ?? null;
                        if (! is_string($part)) {
                            return null;
                        }
                        $part = trim($part);
                        if (isset($input['уточнение']) && ($this->changesResult($part)
                            || preg_match_all('/\p{L}+/u', $part) < 3)) {
                            return null;
                        }
                        if (mb_strlen($part) < 5 || mb_strlen($part) > 240
                            || preg_match('/[\d%\r\n]|гарантир|обязательно произойд|неизбеж|точно будет|вас жд[её]т|(?:он[а]?|партн[её]р|другой человек) (?:точно |тайно )?(?:любит|чувствует|влюбл|скрывает|испытывает)/iu', $part)
                            || ($field === 'Вопрос' ? ! preg_match('/^[^?]+\?$/uD', $part) : str_contains($part, '?'))) {
                            return null;
                        }
                        $lines[] = $field.': '.$part;
                    }

                    return implode("\n", $lines);
                });
        } catch (Throwable) {
            return null;
        }
    }

    public function positions(array $cards, array $numbers = [], ?string $topic = null): ?array
    {
        $input = $this->positionInput($cards, $numbers);
        if (! $input) {
            return null;
        }
        $pair = array_keys($cards) === DailyCard::PAIR;
        if (config('tarot.provider') === 'cloud') {
            $input['тип'] = $pair ? 'Прогноз для пары' : 'Расклад на три карты';
        }
        if (! $pair && isset(DailyCard::TOPICS[$topic])) {
            $input['тема'] = DailyCard::TOPICS[$topic];
        }
        $fields = [...array_keys($cards), 'Вывод', 'Вопрос'];
        $labels = $pair
            ? ['Близость', 'Ожидания', 'Договорённости', 'Поддержка', 'Повторяющийся урок', 'Возможное направление']
            : ['Суть ситуации', 'В чём препятствие', 'На чём сосредоточиться'];
        if ($numbers) {
            $labels[1] .= ' для чисел '.implode(' и ', $numbers);
        }
        foreach (array_values($cards) as $index => $card) {
            $labels[$index] .= ' · '.explode('. ', $card, 2)[1];
        }
        $labels = config('tarot.provider') === 'cloud' ? $fields : [...$labels, 'Вывод', 'Вопрос'];
        $system = 'Дай по порядку трактовки таро на русском, учитывая позицию каждой карты. '
            .'Покажи смысл символа через конкретные действия одним коротким предложением. Не упоминай карты и цифры. '
            .'Вывод связывает карты, вопрос для размышления заканчивается знаком вопроса. Без обещаний и предсказаний.'
            .(isset($input['тема']) ? ' Свяжи трактовки и вывод с выбранной темой.' : '')
            .($pair ? ' Что помогает и чего не хватает для близости. Сравни ожидания и назови точки согласия и различия. Учитывай числа жизненного пути только для совместимости, если они даны. Договорённости о работе. Поддержка в споре. Кармическая связь — только метафора повторяющегося урока, без судьбы и прошлых жизней. Для будущего сформулируй условие и возможное направление через «если» и «может». Не утверждай, что знаешь чувства людей. Без процентов, обещаний брака или расставания.' : '');
        try {
            return $this->structured($input, $system, $labels, $pair ? 490 : 320,
                function (string $raw) use ($fields, $labels, $numbers, $cards) {
                    $parts = json_decode($raw ?? '', true, flags: JSON_THROW_ON_ERROR);
                    if (! is_array($parts) || count($parts) !== count($fields)) {
                        return null;
                    }
                    $ordered = [];
                    foreach ($fields as $index => $field) {
                        $part = $parts[$labels[$index]] ?? null;
                        if (is_string($part)) {
                            if ($numbers && $field === 'Совместимость') {
                                foreach ($numbers as $number) {
                                    $part = preg_replace('/(?<!\\d)'.$number.'(?!\\d)/u', 'это число', $part);
                                }
                            }
                            foreach (isset($cards[$field]) ? [$cards[$field]] : $cards as $card) {
                                $name = explode('. ', $card, 2)[1];
                                $part = preg_replace('/^'.preg_quote($name, '/').'\\s*[-—:]\\s*/iu', '', trim($part));
                                $part = preg_replace('/\\b'.preg_quote($name, '/').'\\b/iu', 'этот образ', $part);
                            }
                            $part = preg_replace('/^этот образ/u', 'Этот образ', $part);
                        }
                        if (! is_string($part) || mb_strlen(trim($part)) < 12 || mb_strlen($part) > 320
                            || preg_match('/[\d%\r\n]|процент|прошл\w* жизн|гарантир|точно будет|неизбеж|вы расстанетесь|вступите в брак|\b(?:он[а]?|партн[её]р|второй человек) (?:точно |тайно )?(?:любит|чувствует|влюбл|скрывает|испытывает)|вы поженитесь|вас жд[её]т/iu', $part)
                            || $this->changesResult($part)
                            || ($field === 'Вопрос' ? ! preg_match('/^[^?]+\?$/uD', trim($part)) : str_contains($part, '?'))) {
                            return null;
                        }
                        $ordered[$field] = trim($part);
                    }

                    return count(array_unique($ordered)) === count($fields) ? $ordered : null;
                });
        } catch (Throwable) {
            return null;
        }
    }

    private function generate(string $type, array $result, ?string $topic = null): ?string
    {
        $instructions = 'На русском языке предложи возможный смысл символов с учётом позиций. '
                    .'В interpretation дай 2–4 коротких предложения с точками, в question один вопрос для самоанализа. '
                    .'Не называй карты, животных и числа. Без предсказаний, обещаний событий, медицинских, юридических и финансовых советов.';
        $reading = compact('type', 'result');
        if ($type === 'Расклад на три карты' && isset(DailyCard::TOPICS[$topic])) {
            $reading['topic'] = DailyCard::TOPICS[$topic];
            $instructions .= ' Свяжи трактовку с выбранной темой.';
        }
        $input = json_encode($reading, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $schema = [
            'type' => 'object',
            'properties' => ['interpretation' => ['type' => 'string'], 'question' => ['type' => 'string']],
            'required' => ['interpretation', 'question'],
            'additionalProperties' => false,
        ];

        if (config('tarot.provider') === 'cloud') {
            return $this->structured($reading, $instructions, ['interpretation', 'question'], 200,
                fn (string $raw) => $this->validateText($raw));
        }

        if (config('tarot.provider') === 'ollama') {
            $fields = ['смысл', 'размышление', 'вопрос'];
            $raw = $this->local($input, 'Ты пишешь по-русски для дневника. Объясни символику результата с учётом позиций. '
                        .'Смысл — одно короткое предложение о теме символа. Размышление — одно предложение о том, как это проявляется в повседневной жизни. '
                        .'Вопрос — один конкретный вопрос для самоанализа от первого лица. Не повторяй названия и числа. '
                        .'Без предсказаний, обещаний, медицинских, юридических и финансовых советов.', $fields);

            return $raw === null ? null : $this->validateText($raw, $result);
        }

        $config = config('tarot.openai');
        $response = Http::withoutRedirecting()->withToken($config['key'])->connectTimeout(3)
            ->timeout(max(1, min(12, $config['timeout'])))
            ->post('https://api.openai.com/v1/responses', [
                'model' => $config['model'],
                'store' => false,
                'tools' => [],
                'max_output_tokens' => max(64, min(600, $config['max_tokens'])),
                'instructions' => $instructions,
                'input' => $input,
                'text' => ['format' => [
                    'type' => 'json_schema', 'name' => 'reading', 'strict' => true,
                    'schema' => $schema,
                ]],
            ]);

        if (! $response->successful() || $response->json('status') !== 'completed') {
            return null;
        }
        foreach ($response->json('output', []) as $item) {
            if (($item['type'] ?? null) !== 'message') {
                continue;
            }
            $part = $item['content'][0] ?? [];
            if (($part['type'] ?? null) !== 'output_text') {
                return null;
            }

            return $this->validateText($part['text']);
        }

        return null;
    }

    private function validateText(string $json, array $localResult = []): ?string
    {
        $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if ($localResult) {
            $parts = [];
            foreach (['смысл', 'размышление'] as $field) {
                $part = rtrim(trim($data[$field] ?? ''), '.');
                if (mb_strlen($part) < 12) {
                    return null;
                }
                $parts[] = $part.'.';
            }
            $body = implode(' ', $parts);
            $question = trim($data['вопрос'] ?? '');
        } else {
            $body = trim($data['interpretation'] ?? '');
            $question = trim($data['question'] ?? '');
        }
        $text = $body."\n\n".$question;
        if (str_contains($body, "\n\n") || mb_strlen($body) < 35) {
            return null;
        }
        // Replace only verified subjects. Any unrelated card or number still fails validation.
        foreach ($localResult as $symbol) {
            if (is_int($symbol)) {
                $text = preg_replace('/(?<!\d)'.$symbol.'(?!\d)/u', 'это число', $text);

                continue;
            }
            $name = preg_replace('/^(?:0|[IVX]+)\. /', '', $symbol);
            $text = preg_replace('/\b'.preg_quote($name, '/').'\b/u', 'этот образ', $text);
        }
        $text = preg_replace('/(^|[.!?]\s+|[\r\n]+)эт(от образ|о число)/u', '$1Эт$2', $text);
        [$body, $question] = explode("\n\n", $text, 2);
        if (mb_strlen($text) > 900 || ! preg_match('/^(?:[^.!?]+\.\s*){2,4}$/uD', $body)
            || ! preg_match('/^[^.!?]+\?$/uD', $question) || $this->changesResult($text)
            || preg_match('/\d|\b(?:будет|будут|случится|произойд[её]т|сбудется|гарантирую|предстоит|жд[её]т)\b/ui', $text)) {
            return null;
        }

        return $text;
    }
}
