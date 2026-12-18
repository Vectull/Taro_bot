<?php
declare(strict_types=1);

/*
 * Draws the original Mystic v3 tarot artwork, using no external artwork.
 * PHP CLI with GD is required only to regenerate:
 *   php tools/render-mystic-art.php
 */
final class Engraving
{
    /** @var GdImage */
    public $im;
    public array $palette = [];
    public float $scale = 1;
    public float $originX = 0;
    public float $originY = 0;

    public function __construct(public int $width, public int $height, int $seed)
    {
        $this->im = imagecreatetruecolor($width * 2, $height * 2);
        foreach ([
            'paper' => [27, 16, 33], 'purple' => [57, 32, 65], 'ink' => [34, 19, 41],
            'dark' => [92, 63, 67], 'shade' => [142, 99, 78],
            'gold' => [219, 170, 105], 'light' => [250, 212, 145], 'ivory' => [255, 232, 183],
        ] as $name => [$r, $g, $b]) {
            $this->palette[$name] = ($r << 16) | ($g << 8) | $b;
        }
        // Controlled celestial paper grain, seeded separately per image.
        mt_srand($seed);
        for ($y = 0; $y < $height * 2; $y++) {
            $lineGlow = 1 - abs($y / $height - 1);
            for ($x = 0; $x < $width * 2; $x++) {
                $glow = (1 - abs($x / $width - 1)) * $lineGlow;
                $grain = mt_rand(-3, 3);
                imagesetpixel($this->im, $x, $y, ((int) (25 + $glow * 22 + $grain) << 16)
                    | ((int) (14 + $glow * 15 + $grain) << 8)
                    | (int) (32 + $glow * 26 + $grain));
            }
        }
        imageantialias($this->im, true);
    }

    private function x(float $x): int { return (int) round(2 * ($this->originX + $this->scale * $x)); }
    private function y(float $y): int { return (int) round(2 * ($this->originY + $this->scale * $y)); }
    private function d(float $d): int { return max(1, (int) round(2 * $d * $this->scale)); }

    public function line(float $x, float $y, float $xx, float $yy, string $color = 'gold'): void
    {
        imageline($this->im, $this->x($x), $this->y($y), $this->x($xx), $this->y($yy), $this->palette[$color]);
    }

    public function path(array $points, string $color = 'gold', bool $close = false, ?string $fill = null): void
    {
        if ($fill !== null) {
            $coords = [];
            foreach ($points as [$x, $y]) {
                $coords[] = $this->x($x);
                $coords[] = $this->y($y);
            }
            imagefilledpolygon($this->im, $coords, $this->palette[$fill]);
        }
        if ($close) {
            $points[] = $points[0];
        }
        foreach ($points as $i => [$x, $y]) {
            if ($i > 0) {
                $this->line(...[$points[$i - 1][0], $points[$i - 1][1], $x, $y, $color]);
            }
        }
    }

    public function oval(float $x, float $y, float $rx, float $ry, string $color = 'gold', ?string $fill = null): void
    {
        if ($fill !== null) {
            imagefilledellipse($this->im, $this->x($x), $this->y($y), $this->d(2 * $rx), $this->d(2 * $ry), $this->palette[$fill]);
        }
        imageellipse($this->im, $this->x($x), $this->y($y), $this->d(2 * $rx), $this->d(2 * $ry), $this->palette[$color]);
    }

    public function orbit(float $x, float $y, float $rx, float $ry, float $start, float $end, string $color = 'gold', float $tilt = 0): void
    {
        $points = [];
        for ($i = 0; $i <= 85; $i++) {
            $a = deg2rad($start + ($end - $start) * $i / 85);
            $u = $rx * cos($a);
            $v = $ry * sin($a);
            $t = deg2rad($tilt);
            $points[] = [$x + $u * cos($t) - $v * sin($t), $y + $u * sin($t) + $v * cos($t)];
        }
        $this->path($points, $color);
    }

    public function curve(array $p, string $color = 'gold'): void
    {
        $points = [];
        for ($i = 0; $i <= 64; $i++) {
            $t = $i / 64;
            $u = 1 - $t;
            $coords = [];
            foreach ([0, 1] as $axis) {
                $coords[] = $u ** 3 * $p[0][$axis] + 3 * $u ** 2 * $t * $p[1][$axis]
                    + 3 * $u * $t ** 2 * $p[2][$axis] + $t ** 3 * $p[3][$axis];
            }
            $points[] = $coords;
        }
        $this->path($points, $color);
    }

    public function rectangle(float $x, float $y, float $xx, float $yy, string $color, ?string $fill = null): void
    {
        $this->path([[$x, $y], [$xx, $y], [$xx, $yy], [$x, $yy]], $color, true, $fill);
    }

    public function star(float $x, float $y, float $radius, int $n = 4, string $color = 'light'): void
    {
        $points = [];
        for ($i = 0; $i < $n * 2; $i++) {
            $a = M_PI * $i / $n - M_PI / 2;
            $r = $i % 2 ? $radius * .23 : $radius;
            $points[] = [$x + cos($a) * $r, $y + sin($a) * $r];
        }
        $this->path($points, $color, true, $radius >= 4 ? $color : null);
    }

    public function rays(float $x, float $y, float $near, float $far, int $n, string $color = 'shade'): void
    {
        for ($i = 0; $i < $n; $i++) {
            $a = 2 * M_PI * $i / $n;
            $f = $i % 2 ? ($near + $far) / 2 : $far;
            $this->line($x + cos($a) * $near, $y + sin($a) * $near, $x + cos($a) * $f, $y + sin($a) * $f, $color);
        }
    }

    public function numeral(string $s, int $x, int $y): void
    {
        // Original simple roman line lettering, no external font.
        $glyphs = [
            '0' => [[1,1],[9,1],[9,17],[1,17],[1,1]],
            'I' => [[1,1],[9,1],null,[5,1],[5,17],null,[1,17],[9,17]],
            'V' => [[1,1],[5,17],[9,1]],
            'X' => [[1,1],[9,17],null,[9,1],[1,17]],
        ];
        $x -= (int) (strlen($s) * 13 / 2);
        foreach (str_split($s) as $s) {
            $prev = null;
            foreach ($glyphs[$s] as $p) {
                if ($p !== null && $prev !== null) {
                    $this->line($x + $prev[0], $y + $prev[1], $x + $p[0], $y + $p[1], 'light');
                }
                $prev = $p;
            }
            $x += 13;
        }
    }

    public function present(string $filename): void
    {
        $out = imagecreatetruecolor($this->width, $this->height);
        imagecopyresampled($out, $this->im, 0, 0, 0, 0, $this->width, $this->height, $this->width * 2, $this->height * 2);
        if (! imagepng($out, $filename, 9)) {
            throw new RuntimeException("Cannot write artwork: $filename");
        }
    }
}

function frame(Engraving $a): void
{
    $w = $a->width;
    $h = $a->height;
    $a->path([[28,11],[$w-28,11],[$w-11,28],[$w-11,$h-28],[$w-28,$h-11],[28,$h-11],[11,$h-28],[11,28]], 'shade', true);
    $a->rectangle(19, 19, $w-19, $h-19, 'gold');
    $a->rectangle(25, 25, $w-25, $h-25, 'dark');
    foreach ([[30,30],[$w-30,30],[30,$h-30],[$w-30,$h-30]] as [$x, $y]) {
        $a->oval($x, $y, 11, 11, 'shade', 'paper');
        $a->star($x, $y, 8);
    }
    for ($i = 0; $i < 44; $i++) {
        $x = mt_rand(42, $w - 42);
        $y = mt_rand(41, $h - 41);
        $a->star($x, $y, $i % 6 === 0 ? 6 : 1, 4, $i % 6 === 0 ? 'gold' : 'shade');
    }
}

function crescent(Engraving $a, float $x, float $y, float $r = 48): void
{
    $outline = [];
    for ($i = 0; $i <= 70; $i++) {
        $t = deg2rad(40 + $i / 70 * 280);
        $outline[] = [$x + cos($t) * $r, $y + sin($t) * $r];
    }
    for ($i = 0; $i <= 70; $i++) {
        $t = deg2rad(320 - $i / 70 * 280);
        $outline[] = [$x + cos($t) * $r * .48 + $r * .4, $y + sin($t) * $r];
    }
    $a->path($outline, 'light', true, 'shade');
    for ($j = 0; $j < 11; $j++) {
        $a->orbit($x + $j * .9, $y, $r - $j - 4, $r - $j - 4, 117, 244, 'gold');
    }
}

function rose(Engraving $a, float $x, float $y, float $r = 35, int $n = 7): void
{
    $points = [];
    for ($i = 0; $i <= 180; $i++) {
        $t = 2 * M_PI * $i / 180;
        $k = $r * (.6 + .4 * cos($n * $t));
        $points[] = [$x + cos($t) * $k, $y + sin($t) * $k];
    }
    $a->path($points, 'light', true, 'dark');
    $a->oval($x, $y, $r * .24, $r * .24, 'gold', 'paper');
}

function bough(Engraving $a, int $x, int $y, int $xx, int $yy, int $leafCount = 6): void
{
    $a->line($x, $y, $xx, $yy, 'shade');
    $dx = $xx - $x;
    $dy = $yy - $y;
    $l = max(1, hypot($dx, $dy));
    for ($i = 1; $i <= $leafCount; $i++) {
        $t = $i / ($leafCount + 1);
        $p = [$x + $dx * $t, $y + $dy * $t];
        $s = $i % 2 ? 1 : -1;
        $q = [$p[0] + ($dx - $dy * $s) * 14 / $l, $p[1] + ($dy + $dx * $s) * 14 / $l];
        $u = [$p[0] + $dx * 10 / $l, $p[1] + $dy * 10 / $l];
        $a->path([$p, $q, $u], 'gold', true, 'dark');
    }
}

function chalice(Engraving $a, int $x, int $y, int $r): void
{
    $a->curve([[$x-$r,$y],[$x-$r*.8,$y+55],[$x+$r*.8,$y+55],[$x+$r,$y]], 'light');
    $a->orbit($x, $y, $r, 9, 0, 360, 'gold');
    $a->line($x, $y+40, $x, $y+70);
    $a->oval($x, $y+73, $r*.45, 5, 'gold', 'dark');
}

function stepstone(Engraving $a, int $x1, int $x2, int $y, int $h): void
{
    $a->path([[$x1,$y],[$x1+8,$y-$h],[$x2-8,$y-$h],[$x2,$y]], 'shade', true, 'dark');
}

function mountain(Engraving $a, int $y = 350): void
{
    for ($i = 0; $i < 8; $i++) {
        $d = $i * 3;
        $a->path([[45,$y+$d],[79,$y-47+$d],[118,$y-12+$d],[142,$y-60+$d],[194,$y-24+$d],[231,$y-48+$d],[275,$y+$d]], $i === 0 ? 'gold' : 'dark');
    }
}

function arcanaIntro(Engraving $a, string $id): void
{
    frame($a);
    $a->oval(160, 238, 116, 159, 'dark');
    $a->oval(160, 238, 111, 152, 'shade');
    $a->orbit(160, 238, 124, 167, 193, 344, 'dark');
    $a->orbit(160, 238, 124, 167, 12, 164, 'dark');
    $a->star(160, 70, 13);
    $a->oval(160, 429, 37, 23, 'shade', 'paper');
    $a->numeral($id, 160, 420);
    $a->line(47, 428, 111, 428, 'shade');
    $a->line(209, 428, 273, 428, 'shade');
    $a->star(91, 428, 4, 4, 'gold');
    $a->star(229, 428, 4, 4, 'gold');
}

function icon(Engraving $a, int $id): void
{
    // One recognizable motif for each existing Major Arcana ID.
    switch ($id) {
        case 0: // Fool: a cliff, traveller and light pack.
            mountain($a, 336);
            $a->oval(159, 179, 14, 14, 'light', 'dark');
            $a->path([[163,193],[132,258],[161,279],[182,254],[169,200]], 'gold', true, 'dark');
            $a->path([[142,266],[132,295],[107,316]]);
            $a->path([[163,270],[177,292],[167,308]]);
            $a->line(175, 229, 223, 173);
            $a->oval(224, 172, 12, 16, 'light', 'shade');
            $a->star(115, 150, 16);
            break;
        case 1: // Magician: infinity, raised wand and ceremonial table.
            $a->orbit(136, 158, 24, 16, 0, 360, 'gold', -25);
            $a->orbit(184, 158, 24, 16, 0, 360, 'gold', 25);
            $a->path([[147,285],[170,205],[176,193],[186,199],[172,230],[160,298]], 'light', true, 'shade');
            $a->star(184, 195, 21);
            $a->rectangle(86,314,234,329,'gold','dark');
            $a->line(94,329,94,350);
            $a->line(226,329,226,350);
            $a->oval(112,302,11,11,'gold');
            chalice($a,206,293,13);
            break;
        case 2: // High Priestess: two contrasting pillars, eye and veil.
            foreach ([91,229] as $idx => $x) {
                $a->rectangle($x-12, 176, $x+12, 335, 'gold', $idx ? 'shade' : 'paper');
                $a->rectangle($x-19, 170, $x+19, 177, 'gold', 'dark');
                $a->rectangle($x-19, 334, $x+19, 341, 'gold', 'dark');
            }
            $a->curve([[109,187],[126,237],[195,255],[210,187]],'shade');
            crescent($a,160,169,32);
            $a->curve([[125,246],[140,224],[180,224],[195,246]],'light');
            $a->curve([[125,246],[140,268],[180,268],[195,246]],'light');
            $a->oval(160,246,12,12,'light','shade');
            $a->star(160,246,5);
            break;
        case 3: // Empress: grain wreath, crown and harvest.
            bough($a,159,354,73,170,11);
            bough($a,161,354,247,170,11);
            rose($a,160,255,48);
            $a->path([[117,201],[109,162],[137,180],[161,150],[184,180],[211,162],[204,201]],'gold',true,'shade');
            $a->star(161,170,8);
            break;
        case 4: // Emperor: throne and ram-like armrests.
            $a->path([[116,310],[116,178],[132,156],[188,156],[204,178],[204,310]], 'gold',true,'dark');
            $a->rectangle(109,285,211,329,'gold','shade');
            $a->rectangle(99,326,221,342,'gold','dark');
            foreach ([96,224] as $x) {
                $a->orbit($x,278,23,22,10,360,'light');
                $a->orbit($x,278,14,13,35,320,'gold');
            }
            $a->path([[133,227],[130,194],[147,208],[160,190],[174,208],[191,194],[187,227]],'light',true,'shade');
            break;
        case 5: // Hierophant: crossed keys and triple crown.
            foreach ([1,-1] as $s) {
                $a->oval(160+33*$s, 287,18,18,'light','dark');
                $a->line(160+20*$s, 274, 160-42*$s, 217);
                $a->line(160-30*$s, 228, 160-14*$s, 210);
                $a->line(160-38*$s, 220, 160-23*$s, 204);
            }
            $a->path([[124,210],[135,180],[147,174],[151,155],[160,141],[169,155],[174,174],[186,180],[196,210]],'gold',true,'shade');
            foreach ([176,190,204] as $y) {
                $a->line(136,$y,184,$y,'light');
            }
            $a->star(160,137,9);
            break;
        case 6: // Lovers: two intertwined orbits and a common light.
            $a->orbit(135,235,60,78,0,360,'gold',-23);
            $a->orbit(185,235,60,78,0,360,'gold',23);
            $a->orbit(135,235,54,71,0,360,'shade',-23);
            $a->orbit(185,235,54,71,0,360,'shade',23);
            $a->star(160,229,32,8);
            $a->star(99,271,11);
            $a->star(222,198,12);
            break;
        case 7: // Chariot: wheels and canopy.
            $a->path([[103,259],[93,202],[227,202],[217,259],[194,278],[126,278]],'light',true,'shade');
            $a->path([[91,202],[111,164],[209,164],[229,202]],'gold',true,'dark');
            $a->star(160,229,21);
            foreach ([110,210] as $x) {
                $a->oval($x,300,30,30,'gold','paper');
                $a->rays($x,300,4,29,12,'gold');
                $a->oval($x,300,5,5,'light','shade');
            }
            break;
        case 8: // Strength: lion outline, mane, and the infinity above.
            rose($a,159,243,79,13);
            $a->oval(160,242,48,54,'gold','shade');
            $a->oval(133,223,13,13,'light','paper');
            $a->oval(187,223,13,13,'light','paper');
            $a->path([[145,250],[175,250],[160,263]],'light',true,'paper');
            $a->curve([[131,273],[149,299],[172,299],[189,273]],'light');
            $a->orbit(146,153,13,8,0,360,'gold',-25);
            $a->orbit(174,153,13,8,0,360,'gold',25);
            break;
        case 9: // Hermit: snow line and hand-carried lantern.
            mountain($a,356);
            $a->path([[106,265],[104,211],[122,176],[141,169],[161,191],[160,228],[188,318],[84,319]],'light',true,'dark');
            $a->path([[118,219],[124,191],[139,182],[151,204],[144,221]],'gold',true,'paper');
            foreach ([98,106,114,122] as $x) {
                $a->line($x,310,130,243,'shade');
            }
            $a->line(146,234,194,225);
            $a->oval(200,226,12,10,'gold');
            $a->path([[187,233],[213,233],[217,268],[183,268]],'light',true,'paper');
            $a->star(200,251,11);
            $a->rays(200,251,20,43,12);
            break;
        case 10: // Wheel of Fortune: layered spokes and four twinkling stations.
            foreach ([84,77,64,28,20] as $r) {
                $a->oval(160,238,$r,$r,$r%2 ? 'shade' : 'gold');
            }
            $a->rays(160,238,29,63,20,'gold');
            $a->star(160,238,19,8);
            foreach ([[160,143],[255,238],[160,333],[65,238]] as [$x,$y]){
                $a->star($x,$y,12);
            }
            break;
        case 11: // Justice: equal scales, steady centre.
            $a->path([[160,142],[173,171],[168,286],[160,312],[152,286],[147,171]], 'light',true,'shade');
            $a->line(111,205,209,205,'light');
            foreach ([109,211] as $x) {
                $a->path([[$x,205],[$x-31,263],[$x+31,263],[$x,205]],'gold');
                $a->orbit($x,263,31,16,0,180,'light');
            }
            $a->oval(160,319,39,7,'gold','dark');
            break;
        case 12: // Hanged Man: inverted silhouette and root.
            bough($a,88,157,226,157,8);
            $a->line(160,158,160,189);
            $a->path([[159,193],[168,225],[155,247],[143,226],[133,218],[125,223]],'light');
            $a->path([[153,246],[178,275],[163,305],[148,299],[139,278]],'gold',true,'shade');
            $a->path([[145,263],[122,271],[132,288],[149,284]],'light');
            $a->oval(157,315,14,14,'light','paper');
            $a->rays(157,315,20,34,14);
            break;
        case 13: // Death: scythe and white rose, transition instead of gore.
            $a->line(112,346,204,164,'light');
            $a->curve([[203,163],[171,153],[143,157],[109,184]],'light');
            $a->curve([[203,163],[173,169],[146,173],[109,184]],'gold');
            rose($a,172,267,51,7);
            bough($a,170,332,205,280,6);
            bough($a,159,334,122,293,6);
            break;
        case 14: // Temperance: two vessels joined by flowing water.
            chalice($a,118,184,30);
            chalice($a,200,234,33);
            foreach ([0,4,8,12] as $d) {
                $a->curve([[136,$d+185],[175,$d+186],[156,$d+258],[188,$d+242]],$d%8 ? 'shade' : 'light');
            }
            $a->star(151,149,14,6);
            break;
        case 15: // Devil: horns and linked chains.
            $a->path([[112,232],[87,178],[122,193],[142,158],[160,175],[180,158],[197,194],[233,178],[209,233],[191,267],[160,283],[129,267]],'gold',true,'dark');
            $a->path([[118,228],[146,237],[135,246]],'light',true,'shade');
            $a->path([[202,228],[174,237],[185,246]],'light',true,'shade');
            $a->star(160,211,17,5);
            for ($i = 0; $i < 9; $i++) {
                $a->orbit(70+$i*22,300+sin($i/8*M_PI)*25,16,10,0,360,'gold',$i%2 ? 40 : -40);
            }
            break;
        case 16: // Tower: crooked crown and lightning.
            $a->path([[122,334],[131,206],[143,202],[144,181],[162,183],[161,202],[173,202],[175,182],[191,184],[190,204],[201,206],[211,334]],'gold',true,'dark');
            $a->path([[146,334],[146,294],[156,282],[179,282],[188,294],[188,334]],'shade',true,'paper');
            $a->path([[216,133],[176,180],[211,178],[176,240],[234,176],[201,179]],'light',true,'shade');
            for ($i=0;$i<6;$i++) {
                $y=219+$i*14;
                $a->line(132,$y,201,$y,'shade');
                $x=$i%2 ? 167 : 150;
                $a->line($x,$y,$x,$y+13,'shade');
            }
            break;
        case 17: // Star: central eight-pointed star, quiet ripples.
            $a->oval(160,211,69,69,'shade');
            $a->rays(160,211,58,87,32,'shade');
            $a->star(160,211,66,8);
            foreach ([[98,171],[223,171],[84,222],[238,225],[110,268],[207,269]] as [$x,$y]) {
                $a->star($x,$y,9);
            }
            for ($i=0;$i<5;$i++) {
                $a->orbit(160,307+$i*6,20+$i*14,4+$i,13,167,'gold');
            }
            break;
        case 18: // Moon: crescent and mirrored towers framing the winding path.
            crescent($a,151,192,60);
            $a->star(185,170,14,4);
            foreach ([85,236] as $x) {
                $a->rectangle($x-14,270,$x+14,325,'gold','dark');
                $a->path([[$x-19,270],[$x,244],[$x+19,270]],'gold',true,'shade');
                $a->line($x,281,$x,302,'light');
            }
            foreach ([-6,0,8] as $d) {
                $a->curve([[$d+161,255],[$d+101,278],[$d+217,315],[$d+147,361]],$d ? 'dark' : 'gold');
            }
            break;
        case 19: // Sun: radiant disk rising over the landscape.
            mountain($a,353);
            $a->rays(160,206,53,98,38,'light');
            $a->oval(160,206,52,52,'light','shade');
            $a->oval(160,206,44,44,'gold');
            $a->oval(145,201,4,4,'light','light');
            $a->oval(175,201,4,4,'light','light');
            $a->orbit(160,217,14,10,4,170,'light');
            break;
        case 20: // Judgement: trumpet and ascending echoes.
            $a->path([[101,245],[109,237],[156,218],[199,177],[221,219],[168,218],[112,248]],'light',true,'shade');
            $a->oval(211,197,14,27,'light','paper');
            $a->orbit(212,197,43,44,-75,45,'gold');
            $a->orbit(212,197,69,63,-74,31,'shade');
            foreach ([[93,288],[150,299],[202,278]] as [$x,$y]) {
                $a->star($x,$y,13,4);
                $a->line($x,$y+15,$x,$y+36,'shade');
            }
            break;
        case 21: // World: wreath, full globe, four stations.
            $a->oval(160,237,65,66,'light','dark');
            $a->oval(160,237,29,66,'gold');
            $a->oval(160,237,65,23,'gold');
            $a->line(95,237,225,237,'shade');
            foreach ([[98,155],[222,155],[98,317],[222,317]] as [$x,$y]) {
                $a->star($x,$y,12,4,'light');
            }
            bough($a,160,356,64,192,11);
            bough($a,160,356,256,192,11);
            break;
    }
}

function miniBack(Engraving $a, int $x, int $y, int $tilt = 0): void
{
    // Transform points around each card's own centre; the cards are unnumbered.
    $rot = function (float $xx, float $yy) use ($x, $y, $tilt): array {
        $t = deg2rad($tilt);
        return [$x + $xx*cos($t)-$yy*sin($t), $y + $xx*sin($t)+$yy*cos($t)];
    };
    foreach ([[66,101,'shade','paper'],[61,96,'gold',null],[56,91,'shade',null]] as [$w,$h,$c,$fill]) {
        $a->path([$rot(-$w,-$h),$rot($w,-$h),$rot($w,$h),$rot(-$w,$h)],$c,true,$fill);
    }
    foreach ([[-43,-78],[43,-78],[-43,78],[43,78]] as [$u,$v]) {
        [$xx,$yy]=$rot($u,$v);
        $a->star($xx,$yy,9);
    }
    $a->oval($x,$y,43,43,'dark');
    $a->rays($x,$y,35,47,24);
    crescent($a,$x-3,$y,26);
    $a->star($x+17,$y-13,8);
}

function scene(string $key): Engraving
{
    $a = new Engraving(760, 316, (int) crc32($key));
    frame($a);
    $a->oval(380, 158, 241, 113, 'dark');
    $a->orbit(380, 158, 244, 115, 0, 360, 'shade', -8);
    $a->orbit(380, 158, 244, 115, 0, 360, 'dark', 8);
    foreach ([[100,157,-28],[660,157,28]] as [$x,$y,$t]) {
        $a->orbit($x,$y,58,14,0,360,'shade',$t);
        $a->star($x,$y,16);
    }
    if (in_array($key, ['love', 'work', 'choice', 'general'], true)) {
        // An unnumbered landscape illustration, not a clickable card grid.
        miniBack($a, 174, 166, -14);
        miniBack($a, 586, 166, 14);
    }
    switch ($key) {
        case 'deck':
            miniBack($a,321,161,-19);
            miniBack($a,439,161,19);
            miniBack($a,380,157,0);
            bough($a,224,242,207,169,6);
            bough($a,536,242,552,169,6);
            break;
        case 'love':
            foreach ([344,416] as $x) {
                $a->oval($x,154,89,89,'gold');
                $a->oval($x,154,80,80,'shade');
            }
            $a->star(380,154,52,8);
            rose($a,283,202,26);
            rose($a,477,202,26);
            break;
        case 'work':
            $a->oval(344,143,45,45,'light','dark');
            $a->oval(344,143,31,31,'gold','paper');
            $a->star(344,143,17);
            $a->path([[372,172],[478,213],[474,229],[457,224],[452,236],[438,231],[443,219],[429,215],[424,226],[406,218],[412,207],[364,184]],'light',true,'shade');
            foreach ([95,112,129] as $y) {
                $a->line(413,$y,484,$y,'shade');
            }
            break;
        case 'choice':
            $a->star(380,101,21);
            foreach ([-7,0,7] as $d) {
                $a->curve([[380+$d,259],[361+$d,224],[396+$d,182],[380+$d,157]],$d ? 'dark' : 'light');
                $a->curve([[380+$d,157],[361+$d,129],[306+$d,142],[272+$d,92]],$d ? 'dark' : 'gold');
                $a->curve([[380+$d,157],[407+$d,131],[451+$d,140],[491+$d,91]],$d ? 'dark' : 'gold');
            }
            break;
        case 'pair':
            crescent($a,337,154,71);
            $a->oval(419,154,66,66,'light','dark');
            $a->rays(419,154,52,65,32,'shade');
            $a->star(419,154,47,8);
            bough($a,302,236,262,190,6);
            bough($a,456,236,496,190,6);
            break;
        default:
            $p=[[266,172],[308,136],[354,177],[403,98],[435,158],[493,131]];
            $a->path($p,'gold');
            foreach ($p as $i=>[$x,$y]) {
                $a->star($x,$y,$i%3===0 ? 17 : 10);
            }
            $a->orbit(380,151,108,95,23,162,'dark');
    }
    return $a;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}

if (! extension_loaded('gd')) {
    fwrite(STDERR, "Run this tool with PHP CLI and GD.\n");
    exit(1);
}
$output = dirname(__DIR__).'/resources/tarot/mystic';
if (! is_dir($output.'/cards') && ! mkdir($output.'/cards', 0777, true)) {
    throw new RuntimeException('Cannot create artwork directory');
}
foreach (['deck', 'love', 'work', 'choice', 'general', 'pair'] as $name) {
    scene($name)->present("$output/$name.png");
}
echo "6 scenes rendered\n";
if (in_array('--scenes-only', $argv, true)) {
    exit(0);
}
$deck = ['0', 'I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII', 'XIII', 'XIV', 'XV', 'XVI', 'XVII',
    'XVIII', 'XIX', 'XX', 'XXI'];
foreach ($deck as $id => $mark) {
    $canvas = new Engraving(320, 480, 93012+$id);
    arcanaIntro($canvas, $mark);
    icon($canvas, $id);
    $canvas->present(sprintf('%s/cards/%02d.png', $output, $id));
}
echo count($deck)." arcana rendered\n";
