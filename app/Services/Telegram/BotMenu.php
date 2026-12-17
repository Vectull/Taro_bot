<?php

namespace App\Services\Telegram;

use App\Services\Tarot\BirthNumber;
use App\Services\Tarot\DailyCard;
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
    ) {}

    private function send(int $id, string $text, array $buttons = self::MENU): void
    {
        $rows = [];
        foreach ($buttons as $action => $label) {
            if ($action === 'spread' && config('tarot.provider') === 'ollama') {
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
                        $pending => self::MENU[$pending], 'menu' => 'Меню',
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
        if (isset(self::INPUTS[$action]) || (in_array($action, ['number', 'totem'], true) && ! isset($profile['birth']))) {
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

        if (preg_match('/^spread:([a-f0-9]{16})$/D', $action, $match)) {
            $action = 'spread';
        }
        $message = match ($action) {
            'menu' => "Выбери раздел.\n".$notice,
            'daily_card' => $this->cards->messageFor($id, $zone)."\n\n".$notice,
            'spread' => $this->cards->spread($id, $match[1] ?? 'legacy'),
            'number', 'totem' => $this->numbers->message($id, $profile['birth'], $action === 'totem'),
            default => null,
        };
        if ($message !== null) {
            $this->send($id, $message);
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
            unset($profile['pair']);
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
            $pair['reading'] = $this->cards->reading(true, $numbers);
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
        $this->send($id, $names."\n\n".($reading ? $pair['reading'] : 'Пара сохранена.'), $buttons + [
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
}
