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

    public function message(int $id, string $date, bool $totem): string
    {
        $steps = [$date];
        $digits = str_replace('.', '', $date);
        do {
            $number = array_sum(str_split($digits));
            $steps[] = $number;
            $digits = (string) $number;
        } while ($number > 9);

        if ($totem) {
            $animal = self::SYMBOLS[$number];

            return "Тотем · авторский символ\n{$number} → {$animal}\n\n"
                .$this->interpreter->explain($id, 'Тотем', ['животное' => $animal]);
        }

        return "Нумерология\n".implode(' → ', $steps)."\n\n"
            .$this->interpreter->explain($id, 'Нумерология', ['число' => $number]);
    }
}
