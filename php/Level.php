<?php

declare(strict_types=1);

namespace Worlds;

/**
 * What level.dat and the files beside it say about a world, and careful changes to them. Since 26.1 a part of it lies in files of its own;
 * since 1.21.9 and 1.21.11 some names are others. Whatever is not where we know it is left out: it is neither shown nor changed.
 */
final class Level
{
    public const array DIFFICULTIES = ['peaceful', 'easy', 'normal', 'hard'];

    public const array MODES = ['survival', 'creative', 'adventure', 'spectator'];

    /** Files of a world since 26.1 that hold what was in level.dat before. */
    public const array BESIDE = ['rules' => 'data/minecraft/game_rules.dat', 'weather' => 'data/minecraft/weather.dat', 'made' => 'data/minecraft/world_gen_settings.dat'];

    /** Paper since 26 keeps these files with the overworld, not beside level.dat (seen on Paper 26.4.1). */
    public const string PAPER = 'dimensions/minecraft/overworld/';

    /** Paper since 26 overrules level.dat with this, one for each dimension: difficulty, hardcore, game mode and spawn. */
    public const string OWN = 'data/paper/level_overrides.dat';

    private const string MAIN = 'level.dat';

    /** @var array<string, array{0: int, 1: mixed}> */
    private array $files = [];

    /** @var array<string, true> */
    private array $changed = [];

    /** @var array<string, string> where a file came from, when that is not its usual place */
    private array $from = [];

    /** @param array<string, string> $raw path inside the world => what is in the file; level.dat has to be there */
    public function __construct(array $raw)
    {
        foreach ($raw as $path => $bytes) {
            if (preg_match('~^dimensions/minecraft/(?:overworld|the_nether|the_end)/(.+)$~D', $path, $part) === 1) {
                $at = $part[1];
                $this->from[$at] = $path;
                $path = $at;
            }
            $this->files[$path] = Nbt::read($bytes);
        }
        if (Nbt::get($this->files[self::MAIN] ?? null, 'Data') === null) {
            throw new Damaged('There is no Data in it.');
        }
    }

    /** @return array<string, mixed> */
    public static function bedrock(string $bytes): array
    {
        $root = Nbt::bedrock($bytes);
        $version = Nbt::get($root, 'lastOpenedWithVersion');
        $played = Nbt::number(Nbt::get($root, 'LastPlayed'));

        return [
            'name' => Nbt::string(Nbt::get($root, 'LevelName')),
            'version' => $version !== null && $version[0] === Nbt::LIST && $version[1][0] === Nbt::INT ? implode('.', array_slice($version[1][1], 0, 4)) : null,
            'data_version' => null,
            'seed' => self::seed(Nbt::number(Nbt::get($root, 'RandomSeed'))),
            'played' => $played,
            'difficulty' => self::DIFFICULTIES[Nbt::number(Nbt::get($root, 'Difficulty')) ?? -1] ?? null,
            'mode' => self::MODES[Nbt::number(Nbt::get($root, 'GameType')) ?? -1] ?? null,
            'hardcore' => (bool) Nbt::number(Nbt::get($root, 'IsHardcore')),
            'spawn' => null, 'time' => null, 'weather' => null, 'rules' => [], 'flat' => false,
        ];
    }

    /** @return array<string, mixed> */
    public function facts(): array
    {
        $data = Nbt::get($this->files[self::MAIN], 'Data');
        $version = Nbt::get($data, 'Version');
        $played = Nbt::number(Nbt::get($data, 'LastPlayed'));
        $time = Nbt::number(Nbt::get($data, 'DayTime'));
        $seed = $this->at($this->ways('seed'));
        $spawn = ($way = $this->way('spawn')) === null ? null : $this->spawn($way);
        $difficulty = $this->at($this->ways('difficulty'));

        return [
            'name' => Nbt::string(Nbt::get($data, 'LevelName')),
            'version' => Nbt::string(Nbt::get($version, 'Name')),
            'data_version' => Nbt::number(Nbt::get($version, 'Id')) ?? Nbt::number(Nbt::get($data, 'DataVersion')),
            'seed' => self::seed(Nbt::number($seed)),
            'played' => $played === null ? null : intdiv($played, 1000),
            'difficulty' => Nbt::string($difficulty) ?? self::DIFFICULTIES[Nbt::number($difficulty) ?? -1] ?? null,
            'mode' => self::MODES[Nbt::number($this->at($this->ways('mode'))) ?? -1] ?? null,
            'hardcore' => (bool) Nbt::number($this->at($this->ways('hardcore'))),
            'spawn' => $spawn,
            'time' => $time === null ? null : (($time % 24000) + 24000) % 24000,
            'weather' => $this->weather(),
            'rules' => array_map(fn (array $rule): bool|int => $rule['value'], $this->rules()),
            'flat' => $this->flat(),
        ];
    }

    /**
     * @param  array{difficulty?: string, mode?: string, hardcore?: bool, time?: int, weather?: string, spawn?: list<int>, rules?: array<string, bool|int>}  $wishes
     */
    public function change(array $wishes): void
    {
        $mode = array_search($wishes['mode'] ?? null, self::MODES, true);
        if ($mode !== false) {
            foreach ($this->all('mode') as $way) {
                $this->set($way, $mode);
            }
        }
        if (isset($wishes['difficulty'])) {
            foreach ($this->all('difficulty') as $way) {
                $this->set($way, $this->at([$way])[0] === Nbt::STRING ? $wishes['difficulty'] : (int) array_search($wishes['difficulty'], self::DIFFICULTIES, true));
            }
        }
        if (isset($wishes['hardcore'])) {
            foreach ($this->all('hardcore') as $way) {
                $this->set($way, (int) $wishes['hardcore']);
            }
        }
        if (isset($wishes['time'])) {
            // The number of days that went by stays.
            $now = Nbt::number($this->at([[self::MAIN, 'Data', 'DayTime']]));
            $this->set($now === null ? null : [self::MAIN, 'Data', 'DayTime'], intdiv(max(0, $now ?? 0), 24000) * 24000 + $wishes['time']);
        }
        if (isset($wishes['weather'])) {
            $this->setWeather($wishes['weather']);
        }
        if (isset($wishes['spawn'])) {
            $this->setSpawn($wishes['spawn']);
        }
        $rules = $this->rules();
        foreach ($wishes['rules'] ?? [] as $name => $value) {
            $rule = $rules[$name] ?? throw new Refused('rule', (string) $name);
            if (is_bool($rule['value']) !== is_bool($value)) {
                throw new Refused('rule', (string) $name);
            }
            $this->set($rule['way'], $rule['type'] === Nbt::STRING ? (is_bool($value) ? ($value ? 'true' : 'false') : (string) $value) : (int) $value);
        }
    }

    /** Without what the world remembers of the fight, the dragon is there again when the End is made new. */
    public function forgetDragon(): void
    {
        if (isset($this->files[self::MAIN][1]['Data'][1]['DragonFight'])) {
            unset($this->files[self::MAIN][1]['Data'][1]['DragonFight']);
            $this->changed[self::MAIN] = true;
        }
    }

    /** @return array<string, string> the files that are different now */
    public function written(): array
    {
        $all = [];
        foreach (array_keys($this->changed) as $path) {
            $all[$this->from[$path] ?? $path] = Nbt::write($this->files[$path]);
        }

        return $all;
    }

    /** What can be changed while the server is off. @return list<string> */
    public function open(): array
    {
        return array_keys(array_filter([
            'mode' => $this->way('mode') !== null,
            'difficulty' => $this->way('difficulty') !== null,
            'hardcore' => $this->way('hardcore') !== null,
            'time' => $this->at([[self::MAIN, 'Data', 'DayTime']]) !== null,
            'weather' => $this->weather() !== null,
            'spawn' => $this->way('spawn') !== null,
            'rules' => $this->rules() !== [],
        ]));
    }

    /** @return list<list<string>> places where a fact can stand, the first one that is there counts */
    private function ways(string $what): array
    {
        $data = [self::MAIN, 'Data'];
        $own = [self::OWN, 'data'];

        return match ($what) {
            'seed' => [[self::BESIDE['made'], 'data', 'seed'], [...$data, 'WorldGenSettings', 'seed'], [...$data, 'RandomSeed']],
            'difficulty' => [[...$own, 'difficulty_settings', 'difficulty'], [...$data, 'difficulty_settings', 'difficulty'], [...$data, 'Difficulty']],
            'hardcore' => [[...$own, 'difficulty_settings', 'hardcore'], [...$data, 'difficulty_settings', 'hardcore'], [...$data, 'hardcore']],
            'mode' => [[...$own, 'game_type'], [...$data, 'GameType']],
            'spawn' => [[...$own, 'spawn', 'pos'], [...$data, 'spawn', 'pos'], [...$data, 'SpawnX']],
        };
    }

    /** @return list<string>|null */
    private function way(string $what): ?array
    {
        return array_find($this->ways($what), fn (array $way): bool => $this->at([$way]) !== null);
    }

    /** Every place that holds the fact now: a change goes into each. @return list<list<string>> */
    private function all(string $what): array
    {
        $all = array_values(array_filter($this->ways($what), fn (array $way): bool => $this->at([$way]) !== null));

        return $all !== [] ? $all : throw new Refused('not_here');
    }

    /** @param list<list<string>> $ways */
    private function at(array $ways): ?array
    {
        foreach ($ways as $way) {
            $tag = Nbt::get($this->files[array_shift($way)] ?? null, ...$way);
            if ($tag !== null) {
                return $tag;
            }
        }

        return null;
    }

    /** @param list<string>|null $way */
    private function set(?array $way, int|string $value): void
    {
        $file = $way === null ? null : array_shift($way);
        if ($file === null || ! isset($this->files[$file]) || ! Nbt::set($this->files[$file], $way, $value)) {
            throw new Refused('not_here');
        }
        $this->changed[$file] = true;
    }

    /** A seed is larger than what a browser counts exactly, so it travels as text. */
    private static function seed(?int $seed): ?string
    {
        return $seed === null ? null : (string) $seed;
    }

    /** @param list<string> $way @return list<int>|null */
    private function spawn(array $way): ?array
    {
        if (end($way) === 'pos') {
            $all = Nbt::ints($this->at([$way]));

            return $all !== null && count($all) === 3 ? $all : null;
        }
        $all = array_map(fn (string $axis): ?int => Nbt::number($this->at([[self::MAIN, 'Data', "Spawn$axis"]])), ['X', 'Y', 'Z']);

        return in_array(null, $all, true) ? null : $all;
    }

    /** @param list<int> $spawn */
    private function setSpawn(array $spawn): void
    {
        $ways = $this->all('spawn');
        if ($ways[0][0] === self::OWN) {
            $this->files[self::OWN][1]['data'][1]['spawn'][1]['pos'] = Nbt::ofInts($spawn);
            $this->changed[self::OWN] = true;
            array_shift($ways);
        }
        if ($ways === []) {
            return;
        }
        if (end($ways[0]) === 'pos') {
            $this->files[self::MAIN][1]['Data'][1]['spawn'][1]['pos'] = Nbt::ofInts($spawn);
            $this->changed[self::MAIN] = true;

            return;
        }
        foreach (['X', 'Y', 'Z'] as $n => $axis) {
            $this->set([self::MAIN, 'Data', "Spawn$axis"], $spawn[$n]);
        }
    }

    /** @return array{0: list<string>, 1: array<string, string>} where the weather stands, and how its numbers are called there */
    private function sky(): array
    {
        return isset($this->files[self::BESIDE['weather']])
            ? [[self::BESIDE['weather'], 'data'], ['clear' => 'clear_weather_time', 'rain' => 'rain_time', 'thunder' => 'thunder_time']]
            : [[self::MAIN, 'Data'], ['clear' => 'clearWeatherTime', 'rain' => 'rainTime', 'thunder' => 'thunderTime']];
    }

    private function weather(): ?string
    {
        [$way, $names] = $this->sky();
        foreach (['raining', 'thundering', ...array_values($names)] as $name) {
            if (Nbt::number($this->at([[...$way, $name]])) === null) {
                return null;
            }
        }
        $rains = (bool) Nbt::number($this->at([[...$way, 'raining']]));

        return ! $rains ? 'clear' : (Nbt::number($this->at([[...$way, 'thundering']])) ? 'thunder' : 'rain');
    }

    private function setWeather(string $weather): void
    {
        if ($this->weather() === null) {
            throw new Refused('not_here');
        }
        [$way, $names] = $this->sky();
        $long = 12000;
        $this->set([...$way, 'raining'], (int) ($weather !== 'clear'));
        $this->set([...$way, 'thundering'], (int) ($weather === 'thunder'));
        $this->set([...$way, $names['clear']], $weather === 'clear' ? $long : 0);
        $this->set([...$way, $names['rain']], $weather === 'clear' ? 0 : $long);
        $this->set([...$way, $names['thunder']], $weather === 'clear' ? 0 : $long);
    }

    /** @return array<string, array{value: bool|int, type: int, way: list<string>}> */
    private function rules(): array
    {
        foreach ([[self::BESIDE['rules'], 'data'], [self::MAIN, 'Data', 'game_rules'], [self::MAIN, 'Data', 'GameRules']] as $way) {
            $tag = $this->at([$way]);
            if ($tag === null || $tag[0] !== Nbt::COMPOUND) {
                continue;
            }
            $all = [];
            foreach ($tag[1] as $name => [$type, $value]) {
                $name = (string) $name;
                $value = match (true) {
                    $type === Nbt::BYTE => (bool) $value,
                    $type === Nbt::INT => $value,
                    $type === Nbt::STRING && in_array($value, ['true', 'false'], true) => $value === 'true',
                    $type === Nbt::STRING && preg_match('/^-?\d{1,10}$/D', $value) === 1 => (int) $value,
                    default => null,
                };
                if ($value !== null && Names::rule($name)) {
                    $all[$name] = ['value' => $value, 'type' => $type, 'way' => [...$way, $name]];
                }
            }
            ksort($all);

            return $all;
        }

        return [];
    }

    private function flat(): bool
    {
        foreach ([[self::BESIDE['made'], 'data'], [self::MAIN, 'Data', 'WorldGenSettings']] as $way) {
            $kind = Nbt::string($this->at([[...$way, 'dimensions', 'minecraft:overworld', 'generator', 'type']]));
            if ($kind !== null) {
                return $kind === 'minecraft:flat';
            }
        }

        return false;
    }
}
