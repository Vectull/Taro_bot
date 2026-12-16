<?php

namespace App\Services\Tarot;

use Random\Randomizer;
use RuntimeException;

class DailyCard
{
    public const POSITIONS = ['Ситуация', 'Что мешает', 'На что обратить внимание'];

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

    public function spread(int $userId): string
    {
        $cards = (new Randomizer)->shuffleArray($this->cards);
        $result = array_combine(self::POSITIONS, array_slice($cards, 0, 3));
        $text = "Расклад на три карты\n";
        foreach ($result as $position => $card) {
            $text .= "\n{$position}: {$card}";
        }

        return $text."\n\n".$this->interpreter->explain($userId, 'Расклад на три карты', $result);
    }
}
