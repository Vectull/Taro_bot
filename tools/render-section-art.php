<?php
declare(strict_types=1);

require_once __DIR__.'/render-mystic-art.php';

function sparkConstellation(Engraving $a, array $nodes): void
{
    $a->path($nodes, 'shade');
    foreach ($nodes as $i => [$x, $y]) {
        $a->star($x, $y, $i === 0 ? 13 : 7);
    }
}

function sectionScene(string $theme): Engraving
{
    $a = new Engraving(760, 316, (int) crc32('section/'.$theme));
    frame($a);
    $a->orbit(380, 157, 241, 97, 0, 360, 'dark', -10);
    $a->orbit(380, 157, 241, 107, 0, 360, 'shade', 10);
    sparkConstellation($a, [[96,130],[139,106],[181,137],[195,183]]);
    sparkConstellation($a, [[664,186],[621,210],[579,179],[565,133]]);
    switch ($theme) {
        case 'numerology':
            $a->oval(380,157,101,109,'shade','paper');
            $a->oval(380,157,87,94,'gold');
            foreach ([[380,89,'I'],[442,120,'V'],[442,185,'IX'],[380,221,'III'],[317,185,'VI'],[317,120,'IV']] as [$x,$y,$n]) {
                $a->oval($x,$y,22,21,'shade','dark');
                $a->numeral($n,$x,$y-9);
            }
            $a->star(380,157,33,8);
            break;
        case 'personal-year':
            $a->rectangle(285,91,475,242,'gold','dark');
            $a->rectangle(292,98,468,235,'shade','paper');
            $a->rectangle(292,98,468,133,'gold','shade');
            foreach ([318,367,416,461] as $x) {
                $a->oval($x,94,5,11,'light','dark');
            }
            foreach ([319,359,399,439] as $x) {
                foreach ([149,179,213] as $y) {
                    $a->oval($x,$y,12,10,'shade');
                }
            }
            $a->rays(399,179,20,39,12);
            $a->star(399,179,28,8);
            $a->star(380,70,17);
            break;
        case 'profile':
            $a->oval(380,157,89,108,'gold','paper');
            $a->oval(380,157,81,101,'shade');
            $a->oval(380,157,67,84,'shade','purple');
            $a->oval(380,132,27,34,'light','shade');
            $a->path([[320,203],[329,181],[347,170],[359,164],[380,172],[401,164],[413,170],[431,181],[440,203],[425,219],[335,219]],'gold',true,'shade');
            $a->star(380,71,16);
            break;
        case 'journal':
            $a->path([[380,111],[258,86],[235,190],[359,230],[380,220],[401,230],[525,190],[502,86]],'gold',true,'dark');
            $a->path([[380,112],[268,91],[249,187],[359,210],[380,220]],'light',true,'shade');
            $a->path([[380,112],[492,91],[511,187],[401,210],[380,220]],'light',true,'shade');
            foreach ([0,11,22,33] as $d) {
                $a->curve([[278,121+$d],[317,118+$d],[337,130+$d],[364,141+$d]],'paper');
                $a->curve([[396,141+$d],[424,130+$d],[442,118+$d],[481,121+$d]],'paper');
            }
            $a->path([[389,119],[395,169],[409,157],[413,113]],'light',true,'purple');
            $a->star(380,69,21);
            break;

    }
    return $a;
}

function sectionArtMain(bool $scenesOnly = false): void
{
    if (! extension_loaded('gd')) {
        fwrite(STDERR,"Run this tool with PHP CLI and GD.\n");
        exit(1);
    }
    $output = dirname(__DIR__).'/resources/tarot/mystic';
    foreach (['numerology','personal-year','profile','journal'] as $name) {
        sectionScene($name)->present("$output/$name.png");
    }
    if ($scenesOnly) {
        return;
    }
    if (! is_dir($output.'/totems') && ! mkdir($output.'/totems', 0777, true)) {
        throw new RuntimeException('Cannot create totem art directory');
    }
    for ($i = 1; $i <= 9; $i++) {
        $a = new Engraving(320,480,65192+$i);
        frame($a);
        $a->oval(160,239,111,159,'shade');
        $a->oval(160,239,117,166,'dark');
        $a->rays(160,71,14,27,12,'shade');
        $a->star(160,71,14);
        $a->star(160,420,9);
        bough($a,128,406,75,351,7);
        bough($a,192,406,245,351,7);
        totemIcon($a, $i);
        $a->present(sprintf('%s/totems/%02d.png',$output,$i));
    }
}

function animalEye(Engraving $a, int $x, int $y, int $size = 6): void
{
    $a->oval($x,$y,$size,$size,'ivory','paper');
    $a->oval($x,$y-1,2,2,'ivory','ivory');
}
function animalWave(Engraving $a, int $y = 343): void
{
    foreach ([0,11,22] as $off) {
        $a->curve([[57,$y+$off],[111,$y+$off-30],[189,$y+$off+25],[263,$y+$off-15]],$off ? 'shade' : 'gold');
    }
}
function totemIcon(Engraving $a, int $id): void
{
    // Draw the nine animals as recognizable silhouettes, not generic signs.
    switch ($id) {
        case 1: // Falcon: spread flight feathers and profile with hooked beak.
            $a->path([[163,204],[124,177],[62,131],[74,169],[91,191],[77,179],[96,211],[121,227],[110,223],[140,250],[147,283],[134,315],[160,307],[169,322],[179,293],[183,251],[214,233],[242,201],[226,209],[249,181],[257,151],[205,187],[183,197],[179,174],[155,168],[146,179],[137,188],[150,187],[155,193]],'light',true,'shade');
            foreach ([0,1,2,3] as $i) {
                $a->line(91+$i*8,169+$i*17,147,226+$i*7,'paper');
                $a->line(238-$i*9,174+$i*15,181,225+$i*6,'paper');
            }
            $a->path([[155,217],[164,254],[169,292],[175,248],[176,214]],'light');
            animalEye($a,157,179,4);
            break;
        case 2: // Swan: arched neck, soft broad wings, pond.
            $a->path([[255,252],[235,279],[207,301],[151,309],[108,301],[72,275],[58,244],[99,269],[124,273],[145,264],[151,228],[143,202],[156,164],[173,142],[194,140],[212,157],[221,166],[207,173],[190,165],[181,169],[179,193],[186,223],[188,254],[199,271],[224,261]],'light',true,'shade');
            $a->curve([[96,270],[124,226],[165,242],[179,274]],'light');
            $a->curve([[107,276],[141,258],[160,264],[172,281]],'paper');
            $a->curve([[114,286],[143,271],[155,277],[168,286]],'paper');
            $a->path([[206,154],[221,166],[207,172],[199,160]],'light',true,'gold');
            animalEye($a,198,154,4);
            animalWave($a,325);
            break;
        case 3: // Fox: tall pointed ears and curved cheek ruff.
            $a->path([[167,326],[132,310],[93,269],[74,222],[79,147],[91,122],[128,157],[147,180],[173,180],[191,156],[228,120],[241,145],[247,220],[228,268],[194,312]],'light',true,'shade');
            $a->path([[92,148],[125,169],[132,195],[97,181]],'gold',true,'paper');
            $a->path([[229,147],[196,170],[187,196],[224,181]],'gold',true,'paper');
            $a->path([[88,234],[125,257],[159,282],[171,326],[127,306],[102,280]],'light',true,'gold');
            $a->path([[232,234],[197,256],[164,284],[171,326],[201,304],[218,279]],'light',true,'gold');
            $a->path([[113,229],[139,239],[146,250],[118,247]],'ivory',true,'paper');
            $a->path([[211,226],[184,236],[177,248],[204,245]],'ivory',true,'paper');
            $a->oval(167,299,14,9,'light','paper');
            break;
        case 4: // Bear: round ears, broad jaw, blunt muzzle.
            $a->oval(103,173,29,30,'light','shade');
            $a->oval(217,173,29,30,'light','shade');
            $a->oval(101,174,16,16,'gold','paper');
            $a->oval(219,174,16,16,'gold','paper');
            $a->path([[87,240],[90,200],[111,173],[150,157],[182,157],[220,175],[237,202],[239,242],[227,277],[205,301],[178,314],[142,314],[113,298],[93,274]],'light',true,'shade');
            $a->oval(164,263,44,37,'light','gold');
            $a->oval(164,252,19,10,'paper','paper');
            $a->curve([[143,275],[153,283],[171,287],[184,274]],'paper');
            animalEye($a,135,222,6);
            animalEye($a,193,222,6);
            break;
        case 5: // Dolphin: beak, dorsal fin, lit arc and tail flukes.
            $a->path([[72,230],[94,203],[123,184],[151,176],[163,152],[183,138],[181,152],[182,173],[211,178],[234,191],[245,208],[261,210],[268,219],[256,228],[236,227],[208,222],[170,223],[135,245],[115,274],[123,279],[127,297],[112,292],[101,283],[91,296],[74,300],[82,285],[93,274],[90,260],[76,252],[66,237]],'light',true,'shade');
            $a->path([[187,218],[180,241],[155,260],[160,238],[168,226]],'gold',true,'paper');
            $a->curve([[96,262],[114,217],[159,200],[211,208]],'gold');
            $a->curve([[101,265],[145,226],[190,220],[235,224]],'ivory');
            animalEye($a,229,203,5);
            animalWave($a,333);
            break;
        case 6: // Stag: branching antlers and tapered face.
            foreach ([-1,1] as $side) {
                $branch = static fn($x,$y)=>[160+$side*$x,$y];
                $a->path([$branch(34,220),$branch(55,172),$branch(58,149),$branch(54,116)],'light');
                $a->path([$branch(57,156),$branch(79,142),$branch(92,112)],'gold');
                $a->path([$branch(57,173),$branch(81,168),$branch(108,150)],'gold');
                $a->path([$branch(55,186),$branch(36,164),$branch(33,140)],'light');
                $a->path([$branch(43,229),$branch(77,213),$branch(63,251),$branch(37,254)],'light',true,'shade');
            }
            $a->path([[109,237],[127,211],[160,204],[194,211],[211,236],[188,275],[181,309],[161,324],[139,309],[131,275]],'light',true,'shade');
            $a->path([[145,306],[176,306],[161,325]],'gold',true,'paper');
            animalEye($a,134,242,5);
            animalEye($a,187,242,5);
            break;
        case 7: // Owl: broad facial disk, circular eyes and patterned wings.
            $a->path([[89,306],[82,255],[86,197],[106,163],[131,173],[160,162],[187,174],[214,163],[235,195],[241,255],[228,311],[189,335],[132,335]],'light',true,'shade');
            $a->oval(126,221,35,38,'light','gold');
            $a->oval(194,221,35,38,'light','gold');
            animalEye($a,126,220,16);
            animalEye($a,194,220,16);
            $a->path([[146,239],[174,239],[160,268]],'light',true,'paper');
            foreach ([102,125,148,171,194,217] as $x) {
                $a->orbit($x,282,10,14,10,174,'paper');
                $a->orbit($x,304,10,14,10,174,'light');
            }
            $a->line(77,349,240,349);
            break;
        case 8: // Tiger: muscular cheeks, conspicuous forehead and cheek stripes.
            $a->oval(102,169,28,28,'light','gold');
            $a->oval(219,169,28,28,'light','gold');
            $a->oval(103,169,15,12,'shade','paper');
            $a->oval(218,169,15,12,'shade','paper');
            $a->path([[80,233],[100,187],[135,168],[183,168],[219,187],[242,233],[232,271],[208,302],[163,321],[116,303],[92,272]],'light',true,'gold');
            foreach ([-1,1] as $side) {
                $stripe = static fn($x,$y)=>[160+$side*$x,$y];
                foreach ([[[17,174],[28,197],[21,226]],[[58,187],[54,210],[42,217]],[[72,228],[62,246],[45,244]],[[70,263],[55,271],[43,262]],[[55,291],[42,288],[37,279]]] as $points) {
                    $a->path(array_map(fn($p)=>$stripe(...$p),$points),'paper',true,'paper');
                }
            }
            $a->oval(143,276,24,17,'ivory','light');
            $a->oval(178,276,24,17,'ivory','light');
            $a->path([[145,261],[176,261],[161,275]],'paper',true,'paper');
            animalEye($a,129,231,7);
            animalEye($a,191,231,7);
            break;
        case 9: // Whale: rounded rostrum, baleen grooves, tail and spout.
            $a->path([[59,256],[55,235],[60,214],[78,198],[103,193],[133,197],[163,211],[192,225],[220,222],[229,212],[232,190],[247,194],[260,174],[263,190],[254,211],[242,221],[239,241],[223,255],[195,266],[162,280],[123,284],[82,275]],'light',true,'shade');
            $a->path([[158,257],[178,262],[140,294],[124,298],[139,277]],'gold',true,'paper');
            $a->curve([[59,242],[86,242],[120,254],[151,256]],'light');
            $a->curve([[63,254],[89,260],[114,271],[141,268]],'gold');
            $a->curve([[69,261],[94,266],[113,276],[132,274]],'gold');
            $a->curve([[94,185],[110,159],[100,142],[70,147]],'light');
            $a->curve([[95,184],[111,147],[135,135],[153,151]],'light');
            animalEye($a,105,230,5);
            animalWave($a,330);
            break;
    }
}

sectionArtMain(in_array('--scenes-only', $argv, true));
