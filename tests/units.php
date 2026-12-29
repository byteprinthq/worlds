<?php
// What reads and calculates. First: python tests/worlds.py <folder>. Then: php tests/units.php <folder>
spl_autoload_register(fn (string $c) => str_starts_with($c, 'Worlds\\') && is_file($f = dirname(__DIR__).'/php/'.substr($c, 7).'.php') ? require $f : null);
if (is_file('/app/vendor/autoload.php')) { require '/app/vendor/autoload.php'; }
use Worlds\{Chunk, Colours, Damaged, Nbt, Region};

$at = rtrim($argv[1] ?? '', '/');
$wrong = $asked = 0;
$is = function (string $name, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) { $wrong++; echo "WRONG $name: wanted ".json_encode($want).', got '.json_encode($got)."\n"; }
};
$throws = function (string $name, callable $do, string $what = Damaged::class) use (&$wrong, &$asked): void {
    $asked++;
    try { $do(); } catch (Throwable $x) { if ($x instanceof $what) { return; } echo get_class($x).': '.$x->getMessage().' '; }
    $wrong++; echo "WRONG $name: was not refused\n";
};

// NBT: what is read and written again is the same, byte by byte.
foreach (['world/level.dat', 'skyblock/level.dat', 'adventure map/level.dat', 'world/data/minecraft/weather.dat', 'world/data/minecraft/game_rules.dat'] as $file) {
    $raw = file_get_contents("$at/$file");
    $is("same bytes $file", bin2hex(gzdecode($raw)), bin2hex(Nbt::write(Nbt::read($raw), false)));
}
$old = Nbt::read(file_get_contents("$at/adventure map/level.dat"));
$is('name', 'Lost Harbour', Nbt::string(Nbt::get($old, 'Data', 'LevelName')));
$is('mode', 2, Nbt::number(Nbt::get($old, 'Data', 'GameType')));
$is('seed', 2024, Nbt::number(Nbt::get($old, 'Data', 'WorldGenSettings', 'seed')));
$new = Nbt::read(file_get_contents("$at/world/level.dat"));
$is('spawn', [12, 71, -40], Nbt::ints(Nbt::get($new, 'Data', 'spawn', 'pos')));
$is('negative seed', -4172144997902289642, Nbt::number(Nbt::get(Nbt::read(file_get_contents("$at/world/data/minecraft/world_gen_settings.dat")), 'data', 'seed')));
$is('not there', null, Nbt::get($new, 'Data', 'LevelName', 'x'));
$is('set', true, Nbt::set($old, ['Data', 'Difficulty'], 1));
$is('set is there', 1, Nbt::number(Nbt::get(Nbt::read(Nbt::write($old)), 'Data', 'Difficulty')));
$is('set too large', false, Nbt::set($old, ['Data', 'Difficulty'], 300));
$is('set other type', false, Nbt::set($old, ['Data', 'Difficulty'], 'easy'));
$is('set nothing', false, Nbt::set($old, ['Data', 'Nothing'], 1));
$is('negative ints', [-1, 5, -2147483648], Nbt::ints(Nbt::ofInts([-1, 5, -2147483648])));
$rock = Nbt::bedrock(file_get_contents("$at/worlds/Bedrock level/level.dat"));
$is('bedrock name', 'Bedrock level', Nbt::string(Nbt::get($rock, 'LevelName')));
$is('bedrock seed', 7, Nbt::number(Nbt::get($rock, 'RandomSeed')));
$raw = file_get_contents("$at/world/level.dat");
$throws('cut', fn () => Nbt::read(substr($raw, 0, 200)));
$throws('empty', fn () => Nbt::read(''));
$throws('text', fn () => Nbt::read('hello world'));
$throws('bomb', fn () => Nbt::read(gzencode(str_repeat("\0", 20_000_000))));
$throws('deep', fn () => Nbt::read("\x0a\0\0".str_repeat("\x0a\0\0", 100)));
$throws('endless list', fn () => Nbt::read("\x0a\0\0\x09\0\1a\1\x7f\xff\xff\xff"));
$throws('negative length', fn () => Nbt::read("\x0a\0\0\x07\0\1a\xff\xff\xff\xf0\0"));
$throws('lists in lists', fn () => Nbt::read("\x0a\0\0\x09\0\1a".str_repeat("\x09\0\0\0\1", 200)));
$throws('unknown tag', fn () => Nbt::read("\x0a\0\0\x33\0\1a\0"));
$throws('bedrock length', fn () => Nbt::bedrock("\0\0\0\0\xff\0\0\0abc"));

// Region files.
$look = Region::look("$at/odd/r.0.0.mca");
$is('chunks', 64, $look['chunks']);
$is('broken one is unsure', 1, $look['unsure']);
$is('longest', 6300, $look['longest']);
$times = array_values(unpack('N*', $look['times']));
$is('times', [0, 100, Region::UNSURE, Region::NONE], [$times[0], $times[1], $times[5], $times[64]]);
$is('picture size', Region::SIDE ** 2, strlen($look['picture']));
$is('picture of a chunk that is not there', "\0", $look['picture'][Region::SIDE ** 2 - 1]);
$is('picture of one that is', true, ord($look['picture'][0]) > 0);
$look = Region::look("$at/odd/r.1.0.mca", false);
$is('gzip, and a sign that says it was visited counts as visited', [8, 0, 777], [$look['chunks'], $look['unsure'], $look['longest']]);
$look = Region::look("$at/odd/r.2.0.mca");
$is('not packed', [8, 0, 5], [$look['chunks'], $look['unsure'], $look['longest']]);
$look = Region::look("$at/odd/r.3.0.mca");
$is('LZ4 is unsure', [8, 8, 0], [$look['chunks'], $look['unsure'], $look['longest']]);
file_put_contents("$at/short.mca", str_repeat('x', 100));
$is('damaged file is unsure', 1, Region::look("$at/short.mca")['unsure']);
file_put_contents("$at/short.mca", '');
$is('empty file', [0, 0], array_slice(array_values(Region::look("$at/short.mca")), 0, 2));
file_put_contents("$at/short.mca", random_bytes(300000));
$is('noise is unsure', true, Region::look("$at/short.mca")['unsure'] > 0);
unlink("$at/short.mca");
$file = fopen("$at/world/dimensions/minecraft/the_nether/region/r.0.0.mca", 'rb'); $head = fread($file, 4096);
fseek($file, (unpack('N', $head)[1] >> 8) * 4096); $n = unpack('N', fread($file, 5))[1];
$above = Chunk::above(gzuncompress(fread($file, $n - 1)));
$is('block and height', ['minecraft:netherrack', 100], $above[0]);
$is('columns', 16, count($above));
$is('colours', [0, 0, true, true], [Colours::of('', 1), Colours::of('minecraft:cave_air', 1), Colours::of('minecraft:water', 1) !== Colours::of('minecraft:sand', 1), Colours::of('mod:thing', 1) * 3 < strlen(Colours::table())]);
$start = microtime(true); $look = Region::look("$at/world/dimensions/minecraft/overworld/region/r.0.0.mca");
printf("One full region: %.2f s\n", microtime(true) - $start);
file_put_contents("$at/picture.png", Colours::png(str_split($look['picture'], Region::SIDE)));
$size = getimagesize("$at/picture.png"); $is('png', [Region::SIDE, Region::SIDE, 'image/png'], [$size[0], $size[1], $size['mime']]);

if (is_file(__DIR__.'/units-files.php')) { require __DIR__.'/units-files.php'; }
// The queue of a panel may take 128 MB, and with many extensions it holds 80 before it begins.
exec(PHP_BINARY.' -d memory_limit=128M '.__DIR__.'/memory.php '.escapeshellarg(dirname((string) (new ReflectionClass(\Worlds\Entries::class))->getFileName())).' 2>&1', $memory, $ended);
$is('a large zip in a queue that is nearly full: '.implode(' ', $memory), 0, $ended);

echo $wrong ? "$wrong of $asked wrong\n" : "All $asked right\n";
exit($wrong ? 1 : 0);
