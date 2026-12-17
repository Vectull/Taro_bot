<?php

namespace App\Services\Telegram;

use App\Services\Tarot\BirthNumber;
use App\Services\Tarot\DailyCard;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;

class BotMenu
{
    private const MENU = [
        'daily_card' => '🔮 Карта дня',
        'spread' => 'Расклад на три карты',
        'number' => 'Нумерология',
        'totem' => 'Тотем',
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
        $stored = Storage::disk('local')->get($path);
        $profile = $stored === null ? [] : json_decode(Crypt::decryptString($stored), true, flags: JSON_THROW_ON_ERROR);
        $pending = $profile['pending'] ?? null;
        $cancel = ['menu' => 'Отмена'];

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
}
