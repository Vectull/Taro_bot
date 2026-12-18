<?php

namespace App\Services\Tarot;

class BirthNumber
{
    public const SYMBOLS = [
        1 => 'Сокол', 2 => 'Лебедь', 3 => 'Лиса',
        4 => 'Медведь', 5 => 'Дельфин', 6 => 'Олень',
        7 => 'Сова', 8 => 'Тигр', 9 => 'Кит',
    ];

    public function __construct(private Interpreter $interpreter) {}

    private function steps(string $date): array
    {
        $steps = [$date];
        $digits = str_replace('.', '', $date);
        do {
            $number = array_sum(str_split($digits));
            $steps[] = $number;
            $digits = (string) $number;
        } while ($number > 9);

        return $steps;
    }

    public function lifePath(string $date): int
    {
        $steps = $this->steps($date);

        return end($steps);
    }

    public function personalYear(string $birth, int $year, array &$answers): string
    {
        $digits = str_replace('.', '', substr($birth, 0, 5)).$year;
        $steps = $this->steps($digits);
        $number = end($steps);
        $key = "$year-$number";
        $text = "Личный год · $year\n".implode('+', str_split($digits)).' = '.implode(' → ', array_slice($steps, 1));
        $answer = $answers[$key] ?? $this->interpreter->personalYear($year, $number);
        if ($answer !== null) {
            $answers[$key] = $answer;
        }

        return $text."\n\n".($answer ?? 'Трактовка сейчас недоступна.');
    }

    public function message(int $id, string $date, bool $totem): string
    {
        return $this->reading($id, $date, $totem)['text'];
    }

    /** @return array{number: int, text: string} */
    public function reading(int $id, string $date, bool $totem): array
    {
        $steps = $this->steps($date);
        $number = end($steps);
        if ($totem) {
            $animal = self::SYMBOLS[$number];

            return ['number' => $number, 'text' => "Тотем · авторский символ\n{$number} → {$animal}\n\n"
                .$this->interpreter->explain($id, 'Тотем', ['животное' => $animal])];
        }

        return ['number' => $number, 'text' => "Нумерология\n".implode(' → ', $steps)."\n\n"
            .$this->interpreter->explain($id, 'Нумерология', ['число' => $number])];
    }
}
