<?php

declare(strict_types=1);

namespace Worlds;

/**
 * One world with everything that belongs to it. There are three ways to keep a Java world: since 26.1 all dimensions lie in dimensions/ (new);
 * before that the nether was in DIM-1 inside the world (old), and Bukkit, Spigot and Paper gave it a folder of its own beside the world (split).
 */
final readonly class World
{
    public const array PLAYERS = ['playerdata', 'stats', 'advancements', 'players'];

    /**
     * @param  'new'|'old'|'split'|'bedrock'  $layout
     * @param  list<string>  $folders  all of its folders in the server, its own first
     * @param  array<string, string>  $dimensions  overworld, nether, end or the name of another one => the folder with its region files
     */
    private function __construct(
        public string $folder,
        public string $layout,
        public array $folders,
        public array $dimensions,
    ) {}

    /**
     * All worlds of a server.
     *
     * @return list<self>
     */
    public static function all(Files $files): array
    {
        $root = $files->in('');
        $worlds = [];
        foreach ($root as $name => $facts) {
            $name = (string) $name;
            if ($facts['folder'] && Names::maybeWorld($name) && ! self::belongs($name, $root) && count($worlds) < 100) {
                $worlds[] = self::at($files, $name, $root);
            }
        }
        if ($root['worlds']['folder'] ?? false) {
            foreach ($files->in('worlds') as $name => $facts) {
                if ($facts['folder'] && isset(($inside = $files->in("worlds/$name"))['level.dat'], $inside['db'])) {
                    $worlds[] = new self("worlds/$name", 'bedrock', ["worlds/$name"], ['overworld' => "worlds/$name/db"]);
                }
            }
        }

        return array_values(array_filter($worlds));
    }

    /** One world by the name of its folder, or null. Only what really is a world in the folder of the server is found. */
    public static function find(Files $files, string $folder): ?self
    {
        if (str_starts_with($folder, 'worlds/')) {
            return array_find(self::all($files), fn (self $world): bool => $world->folder === $folder);
        }
        if (str_contains($folder, '/') || ! Names::maybeWorld($folder)) {
            return null;
        }
        $root = $files->in('');

        return ($root[$folder]['folder'] ?? false) && ! self::belongs($folder, $root) ? self::at($files, $folder, $root) : null;
    }

    /** @param array<string, array{folder: bool}> $root */
    private static function belongs(string $name, array $root): bool
    {
        return preg_match('/^(.+)_(nether|the_end)$/', $name, $part) === 1 && ($root[$part[1]]['folder'] ?? false);
    }

    /** @param array<string, array{folder: bool}> $root */
    private static function at(Files $files, string $name, array $root): ?self
    {
        $inside = $files->in($name);
        if (! isset($inside['level.dat']) || isset($inside['db'])) {
            return null;
        }
        $dimensions = [];
        $spaces = ($inside['dimensions']['folder'] ?? false) ? $files->in("$name/dimensions") : [];
        $game = isset($spaces['minecraft']) ? $files->in("$name/dimensions/minecraft") : [];
        $new = isset($game['overworld']);
        foreach ($new ? ['overworld' => 'overworld', 'nether' => 'the_nether', 'end' => 'the_end'] : [] as $dimension => $folder) {
            if (isset($game[$folder])) {
                $dimensions[$dimension] = "$name/dimensions/minecraft/$folder";
            }
        }
        $folders = [$name];
        if (! $new) {
            $dimensions['overworld'] = $name;
            foreach (['nether' => ['DIM-1', '_nether'], 'end' => ['DIM1', '_the_end']] as $dimension => [$folder, $tail]) {
                if (($root[$name.$tail]['folder'] ?? false) && isset($files->in($name.$tail)[$folder])) {
                    $dimensions[$dimension] = "$name$tail/$folder";
                } elseif (isset($inside[$folder])) {
                    $dimensions[$dimension] = "$name/$folder";
                }
            }
        }
        foreach (['_nether', '_the_end'] as $tail) {
            if ($root[$name.$tail]['folder'] ?? false) {
                $folders[] = $name.$tail;
            }
        }
        // Worlds of data packs, mods and plugins.
        foreach (array_slice(array_keys($spaces), 0, 20) as $space) {
            foreach (array_keys($space === 'minecraft' ? $game : $files->in("$name/dimensions/$space")) as $folder) {
                if ($space !== 'minecraft' || ! in_array($folder, ['overworld', 'the_nether', 'the_end'], true)) {
                    $dimensions["$space:$folder"] = "$name/dimensions/$space/$folder";
                }
            }
        }

        return new self($name, $new ? 'new' : (count($folders) > 1 ? 'split' : 'old'), $folders, array_slice($dimensions, 0, 40, true));
    }

    /** The files with the facts of this world, as far as they are there. @return array<string, string> */
    public function read(Files $files): array
    {
        $all = ['level.dat' => $files->text("$this->folder/level.dat")];
        if ($this->layout === 'new') {
            $there = $files->in("$this->folder/data/minecraft");
            $paper = $files->in($this->folder.'/'.Level::PAPER.'data/minecraft');
            foreach (Level::BESIDE as $path) {
                $at = isset($there[basename($path)]) ? $path : (isset($paper[basename($path)]) ? Level::PAPER.$path : null);
                if ($at !== null) {
                    $all[$at] = $files->text("$this->folder/$at");
                }
            }
            $all += $this->own($files, 'overworld');
        }

        return $all;
    }

    /** Paper's own values of one dimension, where the world has them. @return array<string, string> */
    private function own(Files $files, string $dimension): array
    {
        $at = "dimensions/minecraft/$dimension/".Level::OWN;

        return isset($files->in(dirname("$this->folder/$at"))[basename($at)]) ? [$at => $files->text("$this->folder/$at")] : [];
    }

    /**
     * Paper keeps rules, difficulty and game mode for the Nether and the End apart from the overworld's.
     *
     * @return list<array<string, string>> the files of each of the two that has its own, level.dat included
     */
    public function others(Files $files): array
    {
        $all = [];
        foreach ($this->layout === 'new' ? ['the_nether', 'the_end'] : [] as $dimension) {
            $own = $this->own($files, $dimension);
            if ($own === []) {
                continue;
            }
            $rules = "dimensions/minecraft/$dimension/".Level::BESIDE['rules'];
            if (isset($files->in(dirname("$this->folder/$rules"))[basename($rules)])) {
                $own[$rules] = $files->text("$this->folder/$rules");
            }
            $all[] = ['level.dat' => $files->text("$this->folder/level.dat")] + $own;
        }

        return $all;
    }

    /** @return array<string, mixed>|null null when level.dat is damaged */
    public function facts(Files $files): ?array
    {
        try {
            if ($this->layout === 'bedrock') {
                return Level::bedrock($files->text("$this->folder/level.dat")) + ['open' => []];
            }
            $level = new Level($this->read($files));

            return $level->facts() + ['open' => $level->open()];
        } catch (Damaged) {
            return null;
        }
    }

    /** What has to go so that a part of the world is made new. @return list<string> */
    public function part(string $part, Files $files): array
    {
        if ($part !== 'players') {
            return isset($this->dimensions[$part]) ? [$this->dimensions[$part]] : [];
        }
        $inside = $files->in($this->folder);

        return array_values(array_map(fn (string $name): string => "$this->folder/$name", array_filter(self::PLAYERS, fn (string $name): bool => $inside[$name]['folder'] ?? false)));
    }
}
