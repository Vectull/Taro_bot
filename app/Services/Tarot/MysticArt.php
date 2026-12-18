<?php

namespace App\Services\Tarot;

class MysticArt
{
    private const IDS = [
        '0' => 0, 'I' => 1, 'II' => 2, 'III' => 3, 'IV' => 4, 'V' => 5, 'VI' => 6,
        'VII' => 7, 'VIII' => 8, 'IX' => 9, 'X' => 10, 'XI' => 11, 'XII' => 12,
        'XIII' => 13, 'XIV' => 14, 'XV' => 15, 'XVI' => 16, 'XVII' => 17,
        'XVIII' => 18, 'XIX' => 19, 'XX' => 20, 'XXI' => 21,
    ];

    public function scene(string $name): ?string
    {
        if (! in_array($name, ['general', 'love', 'work', 'choice', 'deck', 'pair', 'numerology', 'personal-year', 'profile', 'journal'], true)) {
            return null;
        }

        return $this->load(resource_path("tarot/mystic/$name.png"));
    }

    public function totem(int $id): ?string
    {
        if (! isset(BirthNumber::SYMBOLS[$id])) {
            return null;
        }

        return $this->load(resource_path(sprintf('tarot/mystic/totems/%02d.png', $id)));
    }

    public function face(string $card): ?string
    {
        // Use the canonical Roman numeral, not a Russian label or the position in an array.
        $id = self::IDS[explode('. ', $card, 2)[0]] ?? null;

        return $id === null ? null : $this->load(resource_path(sprintf('tarot/mystic/cards/%02d.png', $id)));
    }

    public function collage(array $cards): ?string
    {
        if (count($cards) !== 3 || ! function_exists('imagecreatetruecolor') || ! (imagetypes() & IMG_PNG)) {
            return null;
        }
        $portraits = [];
        foreach ($cards as $card) {
            $png = $this->face($card);
            if ($png === null || ($image = @imagecreatefromstring($png)) === false) {
                return null;
            }
            $portraits[] = $image;
        }
        $canvas = imagecreatetruecolor(960, 554);
        $background = imagecolorallocate($canvas, 40, 23, 45);
        $border = imagecolorallocate($canvas, 164, 125, 86);
        imagefill($canvas, 0, 0, $background);
        imagerectangle($canvas, 12, 12, 947, 541, $border);
        foreach ($portraits as $i => $portrait) {
            $width = min(285, (int) round(imagesx($portrait) * 484 / imagesy($portrait)));
            $height = (int) round(imagesy($portrait) * $width / imagesx($portrait));
            imagecopyresampled($canvas, $portrait, $i * 310 + (int) ((340 - $width) / 2), (int) ((554 - $height) / 2),
                0, 0, $width, $height, imagesx($portrait), imagesy($portrait));
        }
        ob_start();
        try {
            return imagepng($canvas) ? (ob_get_contents() ?: null) : null;
        } finally {
            ob_end_clean();
        }
    }

    private function load(string $path): ?string
    {
        if (! is_readable($path)) {
            return null;
        }
        $bytes = @file_get_contents($path);

        return is_string($bytes) && str_starts_with($bytes, "\x89PNG\r\n\x1A\n") ? $bytes : null;
    }
}
