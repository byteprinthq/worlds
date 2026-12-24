<?php

declare(strict_types=1);

namespace Worlds;

/** The lines for the console of a running server. Every word in them is one we chose, a number, or a rule the world itself names. */
final class Commands
{
    /**
     * @param  array<string, mixed>  $wishes  checked already
     * @param  array<string, bool|int>  $rules  the rules of the world
     * @param  bool  $split  each dimension has rules of its own (Bukkit, Spigot and Paper before 26.1)
     * @return list<string>
     */
    public static function for(array $wishes, array $rules, bool $split): array
    {
        $lines = [];
        if (isset($wishes['difficulty']) && in_array($wishes['difficulty'], Level::DIFFICULTIES, true)) {
            $lines[] = "difficulty {$wishes['difficulty']}";
        }
        if (isset($wishes['mode']) && in_array($wishes['mode'], Level::MODES, true)) {
            $lines[] = "defaultgamemode {$wishes['mode']}";
        }
        if (isset($wishes['time'])) {
            $lines[] = 'time set '.(int) $wishes['time'];
        }
        if (isset($wishes['weather']) && in_array($wishes['weather'], ['clear', 'rain', 'thunder'], true)) {
            $lines[] = "weather {$wishes['weather']}";
        }
        if (isset($wishes['spawn'])) {
            $lines[] = 'setworldspawn '.implode(' ', array_map(intval(...), array_values($wishes['spawn'])));
        }
        foreach ($wishes['rules'] ?? [] as $name => $value) {
            $name = (string) $name;
            if (! Names::rule($name) || ! array_key_exists($name, $rules) || is_bool($rules[$name]) !== is_bool($value)) {
                throw new Refused('rule', $name);
            }
            $line = "gamerule $name ".(is_bool($value) ? ($value ? 'true' : 'false') : (int) $value);
            $lines[] = $line;
            foreach ($split ? ['the_nether', 'the_end'] : [] as $dimension) {
                $lines[] = "execute in minecraft:$dimension run $line";
            }
        }

        return $lines;
    }
}
