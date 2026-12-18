<?php

namespace App\Services\Tarot;

use Random\Randomizer;
use RuntimeException;

class DailyCard
{
    public const POSITIONS = ['Ситуация', 'Что мешает', 'На что обратить внимание'];

    public const TOPICS = [
        'love' => 'Любовь',
        'work' => 'Работа',
        'choice' => 'Сложный выбор',
    ];

    public const PAIR = ['Любовь', 'Совместимость', 'Деловые отношения', 'Эмоциональная связь', 'Кармическая связь', 'Будущее'];

    private array $cards;

    public function __construct(private Interpreter $interpreter)
    {
        $this->cards = require resource_path('tarot/major_arcana.php');
    }

    public function messageFor(int $userId, ?string $zone = null): string
    {
        return $this->dailyReading($userId, $zone)['text'];
    }

    /** @return array{card: string, text: string} */
    public function dailyReading(int $userId, ?string $zone = null): array
    {
        $key = (string) config('app.key');
        if ($key === '') {
            throw new RuntimeException('Выполни php artisan key:generate.');
        }

        $day = now($zone ?? config('tarot.timezone'));
        $hash = hash_hmac('sha256', "daily-card:v1:{$userId}:".$day->toDateString(), $key);
        $name = $this->cards[hexdec(substr($hash, 0, 7)) % count($this->cards)];

        return ['card' => $name, 'text' => '🌙 Карта дня · '.$day->format('d.m.Y')."\n".$name."\n\n"
            .$this->interpreter->explain($userId, 'Карта дня', ['карта' => $name], $day->toDateString())];
    }

    public function deal(): array
    {
        return $this->draw(range(1, 6));
    }

    private function draw(array $positions): array
    {
        $cards = (new Randomizer)->shuffleArray($this->cards);

        return array_combine($positions, array_slice($cards, 0, count($positions)));
    }

    public function pairReading(array $numbers, string $zone): array
    {
        return $this->reading($this->draw(self::PAIR), $numbers, $zone);
    }

    public function selectedReading(array $cards, string $zone, int $userId, ?string $topic = null): array
    {
        if (array_keys($cards) !== self::POSITIONS || count(array_unique($cards)) !== 3 || array_diff($cards, $this->cards)) {
            throw new \InvalidArgumentException('Invalid spread');
        }

        return $this->reading($cards, [], $zone, $userId, $topic);
    }

    private function reading(array $cards, array $numbers, string $zone, ?int $userId = null, ?string $topic = null): array
    {
        $pair = array_keys($cards) === self::PAIR;

        $remote = ! $pair && config('tarot.provider') === 'openai';
        $parts = $remote ? null : $this->interpreter->positions($cards, $numbers, $topic);
        $fallback = $remote
            ? $this->interpreter->explain($userId, 'Расклад на три карты', $cards, topic: $topic)
            : 'Трактовка сейчас недоступна.';
        $title = self::TOPICS[$topic] ?? 'Твой расклад';

        return [
            'id' => bin2hex(random_bytes(12)),
            'created' => now()->format('U.u'),
            'date' => now($zone)->format('d.m.Y H:i'),
            'interpreted' => $remote ? ! in_array($fallback, ['Трактовка сейчас недоступна.', 'Дневной лимит трактовок исчерпан.'], true) : $parts !== null,
            'pair' => $pair,
            'cards' => $cards,
            'numbers' => $numbers,
            'text' => $this->render($cards, $parts, $fallback, $numbers, self::TOPICS[$topic] ?? null),
            ...($pair ? [] : [
                'topic' => $topic,
                'summary' => $this->render($cards, null, $parts
                    ? 'Вывод: '.$parts['Вывод']."\n\n".$parts['Вопрос'] : $fallback, [], $title),
            ]),
            'answers' => [],
        ];
    }

    private function render(array $cards, ?array $parts, string $fallback, array $numbers = [], ?string $title = null): string
    {
        $text = $title ?? (count($cards) === 3 ? 'Расклад на три карты' : 'Общий прогноз для пары');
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
