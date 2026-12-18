<?php

namespace App\Services\Tarot;

use Illuminate\Support\Facades\Cache;
use Random\Randomizer;
use RuntimeException;

class DailyCard
{
    public const POSITIONS = ['Ситуация', 'Что мешает', 'На что обратить внимание'];

    public const PAIR = ['Любовь', 'Совместимость', 'Деловые отношения', 'Эмоциональная связь', 'Кармическая связь', 'Будущее'];

    private array $cards;

    public function __construct(private Interpreter $interpreter)
    {
        $this->cards = require resource_path('tarot/major_arcana.php');
    }

    public function messageFor(int $userId, ?string $zone = null): string
    {
        $key = (string) config('app.key');
        if ($key === '') {
            throw new RuntimeException('Выполни php artisan key:generate.');
        }

        $day = now($zone ?? config('tarot.timezone'));
        $hash = hash_hmac('sha256', "daily-card:v1:{$userId}:".$day->toDateString(), $key);
        $name = $this->cards[hexdec(substr($hash, 0, 7)) % count($this->cards)];

        return '🔮 Карта дня · '.$day->format('d.m.Y')."\n".$name."\n\n"
            .$this->interpreter->explain($userId, 'Карта дня', ['карта' => $name], $day->toDateString());
    }

    public function spread(int $userId, string $ticket, string $zone): array
    {
        $key = 'spread:'.hash_hmac('sha256', "$userId:$ticket", config('app.key'));
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }
        if (is_string($cached)) {
            return ['text' => $cached];
        }
        $result = $this->reading(false, [], $zone, $userId);
        if (in_array(config('tarot.provider'), ['ollama', 'cloud'], true)) {
            Cache::put($key, $result, $ticket === 'legacy' ? 60 : 172800);
        }

        return $result;
    }

    private function draw(array $positions): array
    {
        $cards = (new Randomizer)->shuffleArray($this->cards);

        return array_combine($positions, array_slice($cards, 0, count($positions)));
    }

    public function reading(bool $pair, array $numbers, string $zone, ?int $userId = null): array
    {
        $cards = $this->draw($pair ? self::PAIR : self::POSITIONS);

        $remote = ! $pair && config('tarot.provider') === 'openai';
        $parts = $remote ? null : $this->interpreter->positions($cards, $numbers);
        $fallback = $remote ? $this->interpreter->explain($userId, 'Расклад на три карты', $cards) : 'Трактовка сейчас недоступна.';

        return [
            'id' => bin2hex(random_bytes(12)),
            'created' => now()->format('U.u'),
            'date' => now($zone)->format('d.m.Y H:i'),
            'pair' => $pair,
            'cards' => $cards,
            'numbers' => $numbers,
            'text' => $this->render($cards, $parts, $fallback, $numbers),
            'answers' => [],
        ];
    }

    private function render(array $cards, ?array $parts, string $fallback, array $numbers = []): string
    {
        $text = count($cards) === 3 ? 'Расклад на три карты' : 'Общий прогноз для пары';
        if ($parts && count($cards) === 6) {
            $text .= "\nКармическая связь здесь — метафора повторяющихся тем. Будущее описано как один из возможных сценариев.";
        }
        foreach ($cards as $position => $card) {
            $text .= "\n\n{$position}: {$card}";
            if ($position === 'Совместимость' && $numbers) {
                $text .= "\nЧисла жизненного пути: ".implode(' и ', $numbers);
            }
            if ($parts) {
                $text .= "\n".$parts[$position];
            }
        }

        return $text."\n\n".($parts ? 'Вывод: '.$parts['Вывод']."\n\n".$parts['Вопрос'] : $fallback);
    }
}
