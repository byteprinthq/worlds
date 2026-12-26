<?php
// The part of units.php about names, server.properties, archives, level.dat and what may be cleared.
use Worlds\{Commands, Entries, Files, Host, Kept, Level, Names, Nbt, Properties, Refused, Trim};

foreach (['world' => true, 'My world-2' => true, 'a' => true, '' => false, ' a' => false, 'a ' => false, '../x' => false, 'a/b' => false, 'plugins' => false, 'Logs' => false, 'x_nether' => false, 'x_the_end' => false, '.x' => false, "a\n" => false, 'ä' => false, 'a.b' => false, str_repeat('a', 48) => true, str_repeat('a', 49) => false] as $name => $want) { $is("name $name", $want, Names::good((string) $name)); }
foreach (['doDaylightCycle' => true, 'minecraft:advance_time' => true, 'a b' => false, "a\nstop" => false, "a\n" => false, 'a;b' => false, '' => false] as $name => $want) { $is("rule $name", $want, Names::rule($name)); }

$text = "#Minecraft server properties\n#Tue\nlevel-name=old\nmotd=\\u00a7aHi\\: there\nlevel-seed=\nempty\n";
$is('get', 'old', Properties::get($text, 'level-name'));
$is('get with signs', '§aHi: there', Properties::get($text, 'motd'));
$is('get empty', '', Properties::get($text, 'level-seed'));
$is('get none', null, Properties::get($text, 'pvp'));
$is('comment is no line', null, Properties::get("#level-name=x\n", 'level-name'));
$is('set', "#Minecraft server properties\n#Tue\nlevel-name=new one\nmotd=\\u00a7aHi\\: there\nlevel-seed=-5\nempty\nhardcore=true\n", Properties::set($text, ['level-name' => 'new one', 'level-seed' => '-5', 'hardcore' => 'true']));
$is('take away', "a=1\n", Properties::set("a=1\nb=2\n", ['b' => null]));
$is('no second line', "a=b=2\n", Properties::set('', ['a' => "b\n=2"]));
foreach (['Grüße \\ 世界', ' x', '-1', 'a=b:c#d!'] as $value) { $is("there and back $value", $value, Properties::get(Properties::set('', ['k' => $value]), 'k')); }
$is('windows lines', "a=2\r\nb=1\r\n", Properties::set("a=1\r\nb=1\r\n", ['a' => '2']));
$is('double lines', "a=3\n", Properties::set("a=1\na=2\n", ['a' => '3']));

$is('version vanilla', '1.21.4', Host::versionIn("[12:00:00] [Server thread/INFO]: Starting minecraft server version 1.21.4\n[x"));
$is('version snapshot', '26.4 Snapshot 3', Host::versionIn("Starting minecraft server version 26.4 Snapshot 3\n"));
$is('version none', null, Host::versionIn('Loading libraries'));
foreach ([['1.21.4', null, '1.20.1', null, 'newer'], ['1.9.4', null, '1.10.2', null, 'older'], ['24w14a', null, '1.21', null, 'unknown'], ['x', 10, 'y', 20, 'older'], ['26.4', null, '26.4', null, 'same'], [null, 5, '1.21', null, 'unknown']] as [$a, $b, $c, $d, $want]) { $is("compare $a $c", $want, Host::compare(['version' => $a, 'data_version' => $b], ['version' => $c, 'data_version' => $d])); }

$is('name of a copy', ['r.0.0 copy.mca', 'x copy.tar.gz', 'a copy', 'a copy 1'], [Files::copyName('r.0.0.mca', []), Files::copyName('x.tar.gz', []), Files::copyName('a', []), Files::copyName('a', ['a copy' => 1])]);

// Archives.
$dir = sys_get_temp_dir().'/worldx-archives'; @mkdir($dir);
$read = function (string $file, int $largest = 50_000_000): Entries {
    $kind = Entries::kind(file_get_contents($file, false, null, 0, 16)) ?? throw new Refused('archive');

    return Entries::read($kind, filesize($file), function (callable $take) use ($file): void { foreach (str_split(file_get_contents($file), 1000) as $part) { $take($part); } }, $largest);
};
$zip = function (array $files, ?callable $also = null) use ($dir): string {
    @unlink("$dir/a.zip"); $zip = new ZipArchive; $zip->open("$dir/a.zip", ZipArchive::CREATE);
    foreach ($files as $name => $body) { $zip->addFromString((string) $name, $body); }
    if ($also) { $also($zip); }
    $zip->close();

    return "$dir/a.zip";
};
$row = function (string $name, string $body = '', string $type = '0', string $front = ''): string {
    $head = str_pad($name, 100, "\0")."0000644\0"."0000000\0"."0000000\0".sprintf("%011o\0", strlen($body))."00000000000\0".'        '.$type.str_repeat("\0", 100)."ustar\0"."00".str_repeat("\0", 80).str_pad($front, 155, "\0");
    $head = str_pad($head, 512, "\0");
    $head = substr_replace($head, sprintf("%06o\0 ", array_sum(unpack('C*', $head))), 148, 8);

    return $head.str_pad($body, (int) ceil(strlen($body) / 512) * 512, "\0");
};
$tar = function (string $rows, bool $end = true) use ($dir): string { file_put_contents("$dir/a.tar.gz", gzencode($rows.($end ? str_repeat("\0", 1024) : ''))); return "$dir/a.tar.gz"; };
$refused = function (string $name, string $why, callable $do) use (&$wrong, &$asked): void {
    $asked++;
    try { $do(); $got = 'nothing'; } catch (Throwable $x) { $got = $x->getMessage(); }
    if ($got !== $why) { $wrong++; echo "WRONG $name: wanted $why, got $got\n"; }
};
$good = ['My map/level.dat' => 'x', 'My map/region/r.0.0.mca' => 'yy', 'readme.txt' => 'zzz'];
$is('zip', ['world' => 'My map', 'nether' => null, 'end' => null], $read($zip($good))->world());
// The node unpacks by the names of the table. libzip shows another one where an entry brings a second name along.
$second = function (string $path, string $name, string $shown): void {
    $bytes = file_get_contents($path);
    $end = strrpos($bytes, "PK\x05\x06");
    $at = strpos($bytes, $name, unpack('V', $bytes, $end + 16)[1]);
    $head = $at - 46;
    $extra = pack('vvCV', 0x7075, 5 + strlen($shown), 1, crc32($name)).$shown;
    $table = unpack('V', $bytes, $end + 12)[1] + strlen($extra);
    $bytes = substr_replace($bytes, pack('V', $table), $end + 12, 4);
    $bytes = substr_replace($bytes, pack('v', unpack('v', $bytes, $head + 30)[1] + strlen($extra)), $head + 30, 2);
    file_put_contents($path, substr_replace($bytes, $extra, $at + strlen($name), 0));
};
foreach (['../../x' => 'path', 'My map/evil.jar' => 'program'] as $name => $why) {
    $refused("a second name beside $name", $why, function () use ($zip, $good, $read, $second, $name): void {
        $path = $zip($good + [$name => 'y']);
        $second($path, $name, 'My map/ok.txt');
        $read($path)->world();
    });
}
$refused('a link made on a Mac', 'link', fn () => $read($zip($good + ['My map/l' => '/etc/passwd'], fn (ZipArchive $z) => $z->setExternalAttributesName('My map/l', 19, 0120777 << 16)))->world());
$refused('more entries than the table says', 'archive', function () use ($zip, $good, $read): void {
    $path = $zip($good);
    $bytes = file_get_contents($path);
    file_put_contents($path, substr_replace($bytes, pack('vv', 2, 2), strrpos($bytes, "PK\x05\x06") + 8, 4));
    $read($path)->world();
});
$is('zip size', 6, $read($zip($good))->size());
$is('zip last', ['readme.txt', 3], $read($zip($good))->last());
$is('zip open', '', $read($zip(['level.dat' => 'x', 'region/r.0.0.mca' => 'y']))->world()['world']);
$is('zip deep', 'a/b/c', $read($zip(['a/b/c/level.dat' => 'x', 'a/b/c/region/r.0.0.mca' => 'y']))->world()['world']);
$is('three folders', ['world' => 'm/w', 'nether' => 'm/w_nether', 'end' => 'm/w_the_end'], $read($zip(['m/w/level.dat' => 'x', 'm/w/region/r.0.0.mca' => 'y', 'm/w_nether/level.dat' => 'x', 'm/w_the_end/level.dat' => 'x']))->world());
$is('a backup inside is no second world', 'w', $read($zip(['w/level.dat' => 'x', 'w/region/r.0.0.mca' => 'y', 'w/old/level.dat' => 'x']))->world()['world']);
$refused('two worlds', 'many_worlds', fn () => $read($zip($good + ['other/level.dat' => 'x']))->world());
$refused('no world', 'no_world', fn () => $read($zip(['a.txt' => 'x']))->world());
$refused('world without regions', 'no_world', fn () => $read($zip(['w/level.dat' => 'x']))->world());
$refused('bedrock', 'bedrock', fn () => $read($zip(['level.dat' => 'x', 'db/CURRENT' => 'x', 'db/1.ldb' => 'x']))->world());
$refused('program', 'program', fn () => $read($zip($good + ['My map/run.sh' => 'x']))->world());
$is('program beside it does not matter', 'My map', $read($zip($good + ['tools/run.sh' => 'x']))->world()['world']);
foreach (['../x', '/etc/x', 'a/../../x', 'a\\b', "a\nb", 'C:/x', '..', "\xff\xfe"] as $bad) { $refused('zip path '.json_encode($bad, JSON_PARTIAL_OUTPUT_ON_ERROR), 'path', fn () => $read($zip($good + [$bad => 'x']))); }
$refused('zip link', 'link', fn () => $read($zip($good, function (ZipArchive $z): void { $z->addFromString('l', '/etc/passwd'); $z->setExternalAttributesName('l', ZipArchive::OPSYS_UNIX, 0120777 << 16); })));
$refused('zip password', 'locked', fn () => $read($zip($good, function (ZipArchive $z): void { $z->addFromString('s', 'x'); $z->setEncryptionName('s', ZipArchive::EM_AES_256, 'pw'); })));
$refused('zip bomb', 'too_large', fn () => $read($zip(['w/level.dat' => str_repeat('0', 2_000_000)]), 1_000_000));
// What the table claims is held against what really comes out.
$raw = fn (array $files): string => file_get_contents($zip($files));
$put = function (string $bytes) use ($dir): string { file_put_contents("$dir/lie.zip", $bytes); return "$dir/lie.zip"; };
$liar = $raw(['w/level.dat' => 'x', 'w/region/r.0.0.mca' => str_repeat('0', 3_000_000)]);
$table = strpos($liar, "PK\x01\x02", strpos($liar, "PK\x01\x02") + 4);
$is('the true size is there', 3_000_000, unpack('V', $liar, $table + 24)[1]);
$refused('zip that claims to be small', 'archive', fn () => $read($put(substr_replace($liar, pack('V', 10), $table + 24, 4))));
$refused('zip that claims to be larger', 'archive', fn () => $read($put(substr_replace($liar, pack('V', 3_000_001), $table + 24, 4))));
$refused('two names for the same bytes', 'archive', fn () => $read($put(substr_replace($liar, pack('V', 0), $table + 42, 4))));
$refused('way of packing nobody can count', 'archive', fn () => $read($put(substr_replace($liar, pack('v', 14), $table + 10, 2))));
$is('zip stored as it is', 9, $read($zip($good + ['s' => 'abc'], fn (ZipArchive $z) => $z->setCompressionName('s', ZipArchive::CM_STORE)))->size());
foreach (glob(rtrim($argv[1], "/")."/zips/*.zip") as $one) { $is(basename($one), ['w', 3_000_001], [$read($one)->world()['world'], $read($one)->size()]); }
$is('what this extension keeps is not a second world', 'w', $read($zip(['w/level.dat' => 'x', 'w/region/r.0.0.mca' => 'y', '.worlds/3/v/level.dat' => 'x']))->world()['world']);
file_put_contents("$dir/half.zip", substr(file_get_contents($zip($good)), 0, -30));
$refused('half a zip', 'archive', fn () => $read("$dir/half.zip"));
$rows = $row('w/', '', '5').$row('w/level.dat', 'x').$row('w/region/r.0.0.mca', str_repeat('y', 700));
$is('tar', 'w', $read($tar($rows))->world()['world']);
$is('tar size', 701, $read($tar($rows))->size());
$is('tar with ./', 'w', $read($tar($row('./w/level.dat', 'x').$row('./w/region/r.0.0.mca', 'y')))->world()['world']);
$is('tar with a long name', str_repeat('n', 120), $read($tar($row('././@LongLink', str_repeat('n', 120)."/level.dat\0", 'L').$row('n', 'x').$row('PaxHeader', ($l = strlen($p = ' path='.str_repeat('n', 120)."/region/r.0.0.mca\n") + 3).$p, 'x').$row('m', 'y')))->world()['world']);
$is('tar with a front part', 'front/w', $read($tar($row('w/level.dat', 'x', '0', 'front').$row('w/region/r.0.0.mca', 'y', '0', 'front')))->world()['world']);
foreach (['../x', '/x', 'a/../../x'] as $bad) { $refused("tar path $bad", 'path', fn () => $read($tar($rows.$row($bad, 'x')))); }
$refused('tar path in a long name', 'path', fn () => $read($tar($rows.$row('././@LongLink', "../../x\0", 'L').$row('fine', 'x'))));
foreach (['1', '2', '3', '6'] as $type) { $refused("tar type $type", 'link', fn () => $read($tar($rows.$row('l', '', $type)))); }
$refused('tar half', 'archive', fn () => $read($tar(substr($rows, 0, 1700), false)));
$refused('tar broken head', 'archive', fn () => $read($tar($rows.str_repeat('q', 512))));
file_put_contents("$dir/two.tar.gz", gzencode($rows).gzencode($row('../x', 'x').str_repeat("\0", 1024)));
$refused('a second archive behind the first', 'archive', fn () => $read("$dir/two.tar.gz"));
$refused('same file twice', 'path', fn () => $read($tar($rows.$row('w/level.dat', 'z'))));
$refused('tar bomb', 'too_large', fn () => $read($tar($row('big', str_repeat("\0", 3_000_000))), 1_000_000));
$refused('neither', 'archive', function () use ($dir, $read): void { file_put_contents("$dir/no", 'hello'); $read("$dir/no"); });
$refused('empty zip-like', 'archive', function () use ($dir, $read): void { file_put_contents("$dir/no", "PK\x03\x04"); $read("$dir/no"); });
exec('rm -rf '.escapeshellarg($dir));

// Level: all three ways, read and changed.
$files = fn (string $world, array $more = []): array => array_map(fn (string $path): string => file_get_contents("$at/$world/$path"), array_combine($all = ['level.dat', ...$more], $all));
$new = new Level($files('world', array_values(Level::BESIDE)));
$facts = $new->facts();
$is('new facts', ['world', '26.4.1', 4920, '-4172144997902289642', 'normal', 'survival', false, [12, 71, -40], null, 'clear', false], array_map(fn (string $k) => $facts[$k], ['name', 'version', 'data_version', 'seed', 'difficulty', 'mode', 'hardcore', 'spawn', 'time', 'weather', 'flat']));
$is('new rules', [true, 3, false], [$facts['rules']['minecraft:advance_time'], $facts['rules']['minecraft:random_tick_speed'], $facts['rules']['minecraft:keep_inventory']]);
$is('new open', ['mode', 'difficulty', 'hardcore', 'weather', 'spawn', 'rules'], $new->open());
$new->change(['difficulty' => 'hard', 'mode' => 'creative', 'hardcore' => true, 'weather' => 'thunder', 'spawn' => [-5, 200, 7], 'rules' => ['minecraft:keep_inventory' => true, 'minecraft:random_tick_speed' => 20]]);
$written = $new->written(); ksort($written);
$is('new written files', ['data/minecraft/game_rules.dat', 'data/minecraft/weather.dat', 'level.dat'], array_keys($written));
$again = (new Level($written + $files('world', array_values(Level::BESIDE))))->facts();
$is('new changed', ['hard', 'creative', true, 'thunder', [-5, 200, 7], true, 20, '-4172144997902289642'], [$again['difficulty'], $again['mode'], $again['hardcore'], $again['weather'], $again['spawn'], $again['rules']['minecraft:keep_inventory'], $again['rules']['minecraft:random_tick_speed'], $again['seed']]);
$refused('time is not where we know it', 'not_here', fn () => (new Level($files('world')))->change(['time' => 5]));
// Paper 26.4.1 keeps the three files with the overworld: they are read there and written back there.
$paper = ['level.dat' => $files('world')['level.dat']];
foreach (Level::BESIDE as $path) { $paper[Level::PAPER.$path] = file_get_contents("$at/world/$path"); }
$own = new Level($paper);
$facts = $own->facts();
$is('paper facts', ['-4172144997902289642', 'clear', true], [$facts['seed'], $facts['weather'], $facts['rules']['minecraft:advance_time'] ?? null]);
$own->change(['weather' => 'rain', 'rules' => ['minecraft:keep_inventory' => true]]);
$written = $own->written(); ksort($written);
$is('paper written where it was', [Level::PAPER.'data/minecraft/game_rules.dat', Level::PAPER.'data/minecraft/weather.dat'], array_values(array_filter(array_keys($written), fn (string $path): bool => $path !== 'level.dat')));
// The file Paper 26.4.1 wrote itself (difficulty easy, survival, spawn 0 65 0): it overrules level.dat, so it is shown and changed.
$over = $paper + [Level::PAPER.Level::OWN => file_get_contents(__DIR__.'/paper/level_overrides.dat')];
$own = new Level($over);
$facts = $own->facts();
$is('paper overrules', ['easy', 'survival', false, [0, 65, 0]], [$facts['difficulty'], $facts['mode'], $facts['hardcore'], $facts['spawn']]);
$own->change(['difficulty' => 'hard', 'mode' => 'creative', 'hardcore' => true, 'spawn' => [-5, 200, 7]]);
$written = $own->written();
$facts = (new Level($written + $over))->facts();
$is('paper overruling changed', ['hard', 'creative', true, [-5, 200, 7]], [$facts['difficulty'], $facts['mode'], $facts['hardcore'], $facts['spawn']]);
$is('level.dat changed too', ['hard', 'creative', true, [-5, 200, 7]], array_map(fn (string $k) => (new Level(['level.dat' => $written['level.dat']]))->facts()[$k], ['difficulty', 'mode', 'hardcore', 'spawn']));
$old = new Level($files('adventure map'));
$facts = $old->facts();
$is('old facts', ['Lost Harbour', '1.20.1', '2024', 'hard', 'adventure', true, [12, 71, -40], 14000, 'clear'], array_map(fn (string $k) => $facts[$k], ['name', 'version', 'seed', 'difficulty', 'mode', 'hardcore', 'spawn', 'time', 'weather']));
$old->change(['difficulty' => 'peaceful', 'time' => 6000, 'weather' => 'rain', 'spawn' => [1, 2, 3], 'rules' => ['keepInventory' => true, 'randomTickSpeed' => 0]]);
$raw = Nbt::read($old->written()['level.dat']);
$is('old rules stay text', ['true', '0'], [Nbt::string(Nbt::get($raw, 'Data', 'GameRules', 'keepInventory')), Nbt::string(Nbt::get($raw, 'Data', 'GameRules', 'randomTickSpeed'))]);
$is('the day stays', 30000, Nbt::number(Nbt::get($raw, 'Data', 'DayTime')));
$is('old changed', ['peaceful', 'rain', [1, 2, 3]], array_map(fn (string $k) => (new Level($old->written()))->facts()[$k], ['difficulty', 'weather', 'spawn']));
$refused('rule nobody knows', 'rule', fn () => $old->change(['rules' => ['stop' => true]]));
$refused('rule of another kind', 'rule', fn () => $old->change(['rules' => ['keepInventory' => 3]]));
$is('dragon is remembered', true, Nbt::get($raw, 'Data', 'DragonFight') !== null);
$old->forgetDragon();
$is('dragon is forgotten', null, Nbt::get(Nbt::read($old->written()['level.dat']), 'Data', 'DragonFight'));

$rules = ['keepInventory' => false, 'randomTickSpeed' => 3];
$is('commands', ['difficulty hard', 'defaultgamemode creative', 'time set 6000', 'weather rain', 'setworldspawn 1 64 -9', 'gamerule keepInventory true', 'gamerule randomTickSpeed 9'], Commands::for(['difficulty' => 'hard', 'mode' => 'creative', 'time' => 6000, 'weather' => 'rain', 'spawn' => [1, 64, -9], 'rules' => ['keepInventory' => true, 'randomTickSpeed' => 9]], $rules, false));
$is('commands for each dimension', 3, count(Commands::for(['rules' => ['keepInventory' => true]], $rules, true)));
$is('no words of others', [], Commands::for(['difficulty' => "hard\nstop", 'mode' => 'x', 'weather' => 'x'], $rules, false));
$refused('command for a rule that is not there', 'rule', fn () => Commands::for(['rules' => ["a\nstop" => true]], $rules, false));

$is('tickets', [[70, 5]], Trim::tickets(file_get_contents("$at/world/dimensions/minecraft/overworld/data/minecraft/chunk_tickets.dat")));
$is('forced chunks before', [[-1, 3]], Trim::tickets(Nbt::write([10, ['data' => [10, ['Forced' => [12, pack('J', (3 << 32) | 0xFFFFFFFF)]]]]])));
$refused('tickets we do not know', 'tickets', fn () => Trim::tickets(Nbt::write([10, ['data' => [10, ['other' => [9, [10, [[]]]]]]]])));
$refused('tickets broken', 'tickets', fn () => Trim::tickets('hello'));
