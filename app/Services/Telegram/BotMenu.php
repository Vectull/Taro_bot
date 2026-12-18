<?php

namespace App\Services\Telegram;

use App\Services\Tarot\BirthNumber;
use App\Services\Tarot\DailyCard;
use App\Services\Tarot\Interpreter;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;

class BotMenu
{
    private const MENU = [
        'daily_card' => '🔮 Карта дня',
        'spread' => 'Расклад на три карты',
        'number' => 'Нумерология',
        'totem' => 'Тотем',
        'pair' => 'Прогноз для пары',
        'journal' => 'Дневник',
        'profile' => 'Профиль',
    ];

    private const INPUTS = [
        'name' => 'Введи имя (до 60 символов).',
        'birth' => 'Введи дату рождения в формате ДД.ММ.ГГГГ.',
        'zone' => 'Введи часовой пояс IANA, например Asia/Vladivostok или Europe/Moscow.',
    ];

    public function __construct(
        private TelegramClient $telegram,
        private DailyCard $cards,
        private BirthNumber $numbers,
        private Interpreter $interpreter,
    ) {}

    private function send(int $id, string $text, array $buttons = self::MENU): void
    {
        while (mb_strlen($text) > 4000) {
            $this->telegram->sendMessage($id, mb_substr($text, 0, 4000));
            $text = mb_substr($text, 4000);
        }
        $rows = [];
        foreach ($buttons as $action => $label) {
            if ($action === 'spread' && in_array(config('tarot.provider'), ['ollama', 'cloud'], true)) {
                $action .= ':'.bin2hex(random_bytes(8));
            }
            $rows[] = [['text' => $label, 'callback_data' => $action]];
        }
        $this->telegram->sendMessage($id, $text, ['reply_markup' => ['inline_keyboard' => $rows]]);
    }

    private function save(string $path, array $profile): void
    {
        $disk = Storage::disk('local');
        $ok = $profile
            ? $disk->put($path, Crypt::encryptString(json_encode($profile, JSON_THROW_ON_ERROR)))
            : $disk->delete($path);
        if (! $ok) {
            throw new \RuntimeException('Не удалось обновить профиль.');
        }
    }

    private function valid(string $field, string $value, array $profile): bool
    {
        if ($field === 'birth') {
            $date = DateTimeImmutable::createFromFormat('!d.m.Y', $value);

            return $date && $date->format('d.m.Y') === $value && $date->format('Y') !== '0000'
                && $date->format('Y-m-d') <= now($profile['zone'] ?? config('tarot.timezone'))->toDateString();
        }

        return match ($field) {
            'zone' => in_array($value, DateTimeZone::listIdentifiers(), true),
            'name' => mb_strlen($value) <= 60 && preg_match('/^[^\p{C}]+$/uD', $value),
            default => false,
        };
    }

    public function handle(int $id, string $action, ?string $input = null): void
    {
        $path = 'profiles/'.hash_hmac('sha256', (string) $id, config('app.key'));
        // Serialize profile edits and forecast saves so deletion cannot be undone by a late reply.
        Cache::lock('edit:'.$path, 60)->block(50, fn () => $this->dispatch($path, $id, $action, $input));
    }

    private function dispatch(string $path, int $id, string $action, ?string $input): void
    {
        $stored = Storage::disk('local')->get($path);
        $profile = $stored === null ? [] : json_decode(Crypt::decryptString($stored), true, flags: JSON_THROW_ON_ERROR);
        $pending = $profile['pending'] ?? null;
        $cancel = ['menu' => 'Отмена'];

        if (isset($profile['noteFor'])) {
            $key = $profile['noteFor'];
            unset($profile['noteFor']);
            if ($input !== null && ! str_starts_with(trim($input), '/')) {
                if (trim($input) === '' || mb_strlen($input) > 800) {
                    $this->send($id, 'Введи заметку длиной от 1 до 800 символов.', $cancel);

                    return;
                }
                if (isset($profile['journal'][$key])) {
                    $profile['notes'][$key] = trim($input);
                }
                $input = null;
                $action = 'open:'.$key;
            }
            $this->save($path, $profile);
        }
        if (isset($profile['draft']) && $input !== null && ! str_starts_with(trim($input), '/')) {
            $this->pairInput($id, $path, $profile, trim($input));

            return;
        }
        if (str_starts_with($action, 'pair')) {
            unset($profile['pending']);
            $this->pairAction($id, $path, $profile, $action);

            return;
        }
        if (isset($profile['draft'])) {
            unset($profile['draft']);
            $this->save($path, $profile);
        }

        if ($input !== null) {
            $value = trim($input);
            if (preg_match('/^\/start(?:@[a-z0-9_]+)?(?:\s|$)/i', $value)) {
                $action = 'menu';
            } elseif ($pending === 'year_input') {
                if (! preg_match('/^[1-9]\d{3}$/D', $value)) {
                    $this->send($id, 'Укажи год четырьмя цифрами.', $cancel);

                    return;
                }
                $action = 'years:'.$value;
            } elseif (! $pending || $value === '' || str_starts_with($value, '/')) {
                if (! str_starts_with($value, '/')) {
                    $this->send($id, 'Выбери раздел в меню.');
                }

                return;
            } else {
                $field = in_array($pending, ['number', 'totem'], true) ? 'birth' : $pending;
                if (! $this->valid($field, $value, $profile)) {
                    $this->send($id, 'Проверь данные. '.self::INPUTS[$field], $cancel);

                    return;
                }
                $profile[$field] = $value;
                if ($field !== $pending) {
                    unset($profile['pending']);
                    $this->save($path, $profile);
                    $this->send($id, 'Дата сохранена. Нажми кнопку для разбора.', [
                        $pending => self::MENU[$pending], ...($pending === 'number' ? ['years' => 'Личный год'] : []), 'menu' => 'Меню',
                    ]);

                    return;
                }
                $action = 'profile';
            }
        }

        unset($profile['pending']);
        if ($action === 'delete') {
            $this->save($path, []);
            $this->send($id, 'Профиль удалён. Карта дня считается по Москве.');

            return;
        }
        if (preg_match('/^years(?::([1-9]\d{3}|choose|input))?$/D', $action, $year)) {
            $this->yearMenu($id, $path, $profile, $year[1] ?? null);

            return;
        }
        if (isset(self::INPUTS[$action]) || (in_array($action, ['number', 'totem'], true) && ! isset($profile['birth']))) {
            if ($action === 'number') {
                $cancel = ['years' => 'Личный год'] + $cancel;
            }
            $profile['pending'] = $action;
            $this->save($path, $profile);
            $this->send($id, (self::INPUTS[$action] ?? self::INPUTS['birth']).' Данные сохранятся в профиле.', $cancel);

            return;
        }
        if ($pending) {
            $this->save($path, $profile);
        }

        $zone = $profile['zone'] ?? null;
        $notice = $zone ? "Часовой пояс: {$zone}" : 'Карта дня считается по Москве (Europe/Moscow).';
        if ($action === 'profile') {
            $this->send($id, "Профиль\nИмя: ".($profile['name'] ?? '—')
                ."\nДата рождения: ".($profile['birth'] ?? '—')."\n".$notice, [
                    'name' => 'Имя (по желанию)', 'birth' => 'Дата рождения',
                    'zone' => 'Часовой пояс', 'delete' => 'Удалить профиль', 'menu' => 'Меню',
                ]);

            return;
        }

        if (preg_match('/^journal(?::(\d{1,6}))?$/D', $action, $page)) {
            $this->journal($id, $profile, (int) ($page[1] ?? 1));

            return;
        }
        if (preg_match('/^spread:([a-f0-9]{16})$/D', $action, $match)) {
            $action = 'spread';
        }
        if ($action === 'spread') {
            $result = $this->cards->spread($id, $match[1] ?? 'legacy', $zone ?? config('tarot.timezone'));
            if (isset($result['id'])) {
                Cache::add($this->resultKey($path, $result['id']), $result, 172800);
            }
            $this->send($id, $result['text'], $this->resultButtons($result) + self::MENU);

            return;
        }
        if (preg_match('/^(act|focus|save|open|note|remove):([a-f0-9]{24})$/D', $action, $parts)) {
            $this->resultAction($id, $path, $profile, $parts[1], $parts[2]);

            return;
        }
        $message = match ($action) {
            'menu' => "Выбери раздел.\n".$notice,
            'daily_card' => $this->cards->messageFor($id, $zone)."\n\n".$notice,
            'number', 'totem' => $this->numbers->message($id, $profile['birth'], $action === 'totem'),
            default => null,
        };
        if ($message !== null) {
            $this->send($id, $message, $action === 'number' ? ['years' => 'Личный год'] + self::MENU : self::MENU);
        }
    }

    private function pairAction(int $id, string $path, array $profile, string $action): void
    {
        if (in_array($action, ['pair_self', 'pair_two'], true)) {
            $profile['draft'] = ['self' => $action === 'pair_self'];
            $this->save($path, $profile);
            $this->send($id, ($action === 'pair_self' ? 'Твоё имя' : 'Имя первого человека').' или псевдоним?', ['pair' => 'Отмена']);

            return;
        }
        if (str_starts_with($action, 'pair_skip:')) {
            if (isset($profile['draft']['skip']) && $action === 'pair_skip:'.$profile['draft']['skip']) {
                $this->pairInput($id, $path, $profile, null);
            }

            return;
        }
        unset($profile['draft']);
        if ($action === 'pair_add') {
            $this->save($path, $profile);
            $this->send($id, 'Кто участвует в раскладе?', [
                'pair_self' => 'Я и другой человек', 'pair_two' => 'Два человека', 'pair' => 'Отмена',
            ]);

            return;
        }
        $pair = $profile['pair'] ?? null;
        if ($pair && $action === 'pair_delete:'.$pair['key']) {
            $this->purgePair($profile);
            $this->save($path, $profile);
            $this->send($id, 'Пара и сохранённый прогноз удалены.');

            return;
        }
        if (! $pair) {
            $this->save($path, $profile);
            $this->send($id, 'Сохранённой пары нет.', ['pair_add' => 'Добавить пару', 'menu' => 'Меню']);

            return;
        }
        if ($action === 'pair_new:'.$pair['key']) {
            $pair['key'] = bin2hex(random_bytes(10));
            unset($pair['reading']);
            $action = 'pair_read:'.$pair['key'];
        }
        $reading = $action === 'pair_read:'.$pair['key'];
        if ($reading && ! isset($pair['reading'])) {
            $numbers = [];
            if ($pair['firstDate'] && $pair['secondDate']) {
                $numbers = [$this->numbers->lifePath($pair['firstDate']), $this->numbers->lifePath($pair['secondDate'])];
            }
            $pair['reading'] = $this->cards->reading(true, $numbers, $profile['zone'] ?? config('tarot.timezone'));
        }
        $profile['pair'] = $pair;
        $this->save($path, $profile);
        $this->showPair($id, $pair, $reading);
    }

    private function showPair(int $id, array $pair, bool $reading): void
    {
        $names = ($pair['self'] ? 'Я · ' : '').$pair['first'].' и '.$pair['second'];
        $buttons = ['pair_read:'.$pair['key'] => 'Общий прогноз'];
        if (isset($pair['reading'])) {
            $buttons['pair_new:'.$pair['key']] = 'Новый расклад';
        }
        $result = $pair['reading'] ?? null;
        if ($reading && is_array($result)) {
            $buttons = $this->resultButtons($result) + $buttons;
        }
        $this->send($id, $names."\n\n".($reading ? ($result['text'] ?? $result) : 'Пара сохранена.'), $buttons + [
            'pair_add' => 'Изменить пару', 'pair_delete:'.$pair['key'] => 'Удалить пару', 'menu' => 'Меню',
        ]);
    }

    private function pairInput(int $id, string $path, array $profile, ?string $value): void
    {
        $draft = $profile['draft'];
        $field = array_values(array_diff(['first', 'second', 'firstDate', 'secondDate'], array_keys($draft)))[0];
        $date = str_ends_with($field, 'Date');
        $cancel = ['pair' => 'Отмена'];
        if ($value !== null && ($value === '' || ! $this->valid($date ? 'birth' : 'name', $value, $profile))) {
            $this->send($id, 'Проверь данные. '.self::INPUTS[$date ? 'birth' : 'name'],
                $date ? ['pair_skip:'.$draft['skip'] => 'Пропустить'] + $cancel : $cancel);

            return;
        }
        $draft[$field] = $value;
        unset($draft['skip']);
        if ($field === 'secondDate') {
            $draft['key'] = bin2hex(random_bytes(10));
            unset($profile['draft']);
            $this->purgePair($profile);
            $profile['pair'] = $draft;
            $this->save($path, $profile);
            $this->showPair($id, $draft, false);

            return;
        }
        if ($field === 'first') {
            $text = 'Имя или псевдоним второго человека?';
            $buttons = $cancel;
        } else {
            $draft['skip'] = bin2hex(random_bytes(8));
            $name = $field === 'second' ? $draft['first'] : $draft['second'];
            $text = "$name · дата рождения (ДД.ММ.ГГГГ) по желанию. Для совместимости нужны обе даты.";
            $buttons = ['pair_skip:'.$draft['skip'] => 'Пропустить'] + $cancel;
        }
        $profile['draft'] = $draft;
        $this->save($path, $profile);
        $this->send($id, $text, $buttons);
    }

    private function resultKey(string $path, string $key): string
    {
        return "result:$path:$key";
    }

    private function resultButtons(array $result): array
    {
        if (! isset($result['id'])) {
            return [];
        }
        $key = $result['id'];

        return ["act:$key" => 'Что я могу сделать?', "focus:$key" => 'На что обратить внимание?', "save:$key" => 'Сохранить в дневник'];
    }

    private function resultAction(int $id, string $path, array $profile, string $action, string $key): void
    {
        $current = ($profile['pair']['reading']['id'] ?? null) === $key;
        $cacheKey = $this->resultKey($path, $key);
        $entry = $profile['journal'][$key] ?? null;
        if (in_array($action, ['open', 'note', 'remove'], true)) {
            $this->entryAction($id, $path, $profile, $action, $key);

            return;
        }
        $result = $entry ?? ($current ? $profile['pair']['reading'] : Cache::get($cacheKey));
        if (! $result) {
            $this->send($id, 'Расклад недоступен. Открой его из дневника или сделай новый.');

            return;
        }

        if ($action === 'save') {
            if (! $entry) {
                $profile['journal'][$key] = $result;
                $this->save($path, $profile);
            }
            $this->send($id, $entry ? 'Уже в дневнике.' : 'Сохранено в дневнике.', [
                "open:$key" => 'Открыть запись', 'journal' => 'Дневник', 'menu' => 'Меню',
            ]);

            return;
        }
        $answer = $result['answers'][$action] ?? null;
        if ($answer === null) {
            $answer = $this->interpreter->clarify($action, $result['cards'], $result['numbers']);
            if ($answer !== null) {
                $result['answers'][$action] = $answer;
                if ($current) {
                    $profile['pair']['reading'] = $result;
                } elseif (! $result['pair'] && Cache::has($cacheKey)) {
                    Cache::put($cacheKey, $result, 172800);
                }
                if ($entry) {
                    $profile['journal'][$key] = $result;
                }
                if ($current || $entry) {
                    $this->save($path, $profile);
                }
            }
        }
        $this->send($id, $answer ?? 'Уточнение недоступно. Нажми кнопку ещё раз.', $this->resultButtons($result) + ['menu' => 'Меню']);
    }

    private function purgePair(array &$profile): void
    {
        unset($profile['pair']);
        foreach ($profile['journal'] ?? [] as $key => $entry) {
            if ($entry['pair']) {
                $this->forgetEntry($profile, $key);
            }
        }
    }

    private function forgetEntry(array &$profile, string $key): void
    {
        unset($profile['journal'][$key], $profile['notes'][$key]);
        foreach (['journal', 'notes'] as $field) {
            if (empty($profile[$field])) {
                unset($profile[$field]);
            }
        }
    }

    private function journal(int $id, array $profile, int $page): void
    {
        $entries = $profile['journal'] ?? [];
        if (! $entries) {
            $this->send($id, 'Дневник пуст. Под раскладом нажми «Сохранить в дневник».');

            return;
        }
        uasort($entries, fn ($a, $b) => $b['created'] <=> $a['created']);
        $pages = (int) ceil(count($entries) / 5);
        $page = max(1, min($page, $pages));
        $buttons = [];
        foreach (array_slice($entries, ($page - 1) * 5, 5, true) as $key => $entry) {
            $buttons["open:$key"] = $entry['date'].' · '.($entry['pair'] ? 'Прогноз пары' : 'Три карты').' · '.reset($entry['cards']);
        }
        if ($page > 1) {
            $buttons['journal:'.($page - 1)] = '← Новее';
        }
        if ($page < $pages) {
            $buttons['journal:'.($page + 1)] = 'Старее →';
        }
        $this->send($id, "Дневник · $page из $pages", $buttons + ['menu' => 'Меню']);
    }

    private function entryAction(int $id, string $path, array $profile, string $action, string $key): void
    {
        $entry = $profile['journal'][$key] ?? null;
        $back = ['journal' => 'Дневник', 'menu' => 'Меню'];
        if (! $entry) {
            $this->send($id, 'Запись недоступна.', $back);

            return;
        }
        if ($action === 'remove') {
            $this->forgetEntry($profile, $key);
            $this->save($path, $profile);
            $this->send($id, 'Запись удалена.', $back);

            return;
        }
        if ($action === 'note') {
            $profile['noteFor'] = $key;
            $this->save($path, $profile);
            $this->send($id, 'Пришли личную заметку до 800 символов.', ["open:$key" => 'Отмена']);

            return;
        }
        $text = $entry['date']."\n".$entry['text'];
        foreach ($entry['answers'] as $answer) {
            $text .= "\n\n".$answer;
        }
        $note = $profile['notes'][$key] ?? null;
        if ($note !== null) {
            $text .= "\n\nЛичная заметка\n".$note;
        }
        $buttons = $this->resultButtons($entry);
        unset($buttons["save:$key"]);
        $this->send($id, $text, $buttons + [
            "note:$key" => $note === null ? 'Добавить заметку' : 'Изменить заметку',
            "remove:$key" => 'Удалить запись',
        ] + $back);
    }

    private function yearMenu(int $id, string $path, array $profile, ?string $choice): void
    {
        $current = now($profile['zone'] ?? config('tarot.timezone'))->year;
        if (! isset($profile['birth'])) {
            $this->save($path, $profile);
            $this->send($id, 'Для расчёта личного года укажи дату рождения в профиле.', [
                'profile' => 'Профиль', 'birth' => 'Указать дату рождения', 'menu' => 'Меню',
            ]);

            return;
        }
        if ($choice === 'input') {
            $profile['pending'] = 'year_input';
            $this->save($path, $profile);
            $this->send($id, 'Введи год четырьмя цифрами.', ['years' => 'Отмена']);

            return;
        }
        $year = $choice === null || $choice === 'choose' ? $current : (int) $choice;
        $buttons = ["years:$year" => "Рассчитать · $year"];
        if ($year > 1000) {
            $buttons['years:'.($year - 1)] = '← '.($year - 1);
        }
        if ($year < 9999) {
            $buttons['years:'.($year + 1)] = ($year + 1).' →';
        }
        $buttons += ['years:input' => 'Другой год', 'menu' => 'Меню'];
        if ($choice === null || $choice === 'choose') {
            $text = "Личный год · выбери год. Текущий год — $current.";
        } else {
            $profile['years'] ??= [];
            $text = $this->numbers->personalYear($profile['birth'], $year, $profile['years']);
        }
        $this->save($path, $profile);
        $this->send($id, $text, $buttons);
    }
}
