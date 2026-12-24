<?php

declare(strict_types=1);

namespace Worlds;

/**
 * Reads and writes the format Minecraft keeps its facts in (NBT). A tag is [type, value]; a compound is a list of names with tags, a list is
 * [type of its items, values]. Numbers with a point and arrays stay the bytes they were, so that what was not changed is written back exactly.
 */
final class Nbt
{
    public const int BYTE = 1;

    public const int SHORT = 2;

    public const int INT = 3;

    public const int LONG = 4;

    public const int FLOAT = 5;

    public const int DOUBLE = 6;

    public const int BYTES = 7;

    public const int STRING = 8;

    public const int LIST = 9;

    public const int COMPOUND = 10;

    public const int INTS = 11;

    public const int LONGS = 12;

    /** Larger than any level.dat, small enough for the memory of the panel. */
    private const int LARGEST = 8_000_000;

    private const int DEEPEST = 64;

    private const int MOST = 200_000;

    private int $at = 0;

    private int $tags = 0;

    private function __construct(private readonly string $bytes, private readonly bool $little) {}

    /** @return array{0: int, 1: mixed} the outermost compound */
    public static function read(string $file, bool $little = false): array
    {
        $nbt = new self($little ? $file : self::open($file), $little);
        if ($nbt->byte() !== self::COMPOUND) {
            throw new Damaged('It does not start with a compound.');
        }
        $nbt->text();

        return [self::COMPOUND, $nbt->value(self::COMPOUND, 0)];
    }

    /** The first tag of Bedrock's level.dat follows eight bytes: a version and the length of the rest. */
    public static function bedrock(string $file): array
    {
        $length = strlen($file) >= 8 ? unpack('V', $file, 4)[1] : -1;
        if ($length !== strlen($file) - 8) {
            throw new Damaged('The length does not fit.');
        }

        return self::read(substr($file, 8), true);
    }

    public static function write(array $root, bool $packed = true): string
    {
        $bytes = "\x0a\x00\x00".self::bytes(self::COMPOUND, $root[1]);

        return $packed ? gzencode($bytes) : $bytes;
    }

    /** Unpacks gzip and zlib, never more than fits. */
    public static function open(string $file, int $largest = self::LARGEST): string
    {
        $way = match (true) {
            str_starts_with($file, "\x1f\x8b") => ZLIB_ENCODING_GZIP,
            str_starts_with($file, "\x78") => ZLIB_ENCODING_DEFLATE,
            default => null,
        };
        if ($way === null) {
            return strlen($file) <= $largest ? $file : throw new Damaged('Too large.');
        }
        $inflate = inflate_init($way);
        $bytes = '';
        foreach (str_split($file, 8192) as $part) {
            $more = @inflate_add($inflate, $part);
            if ($more === false) {
                throw new Damaged('It cannot be unpacked.');
            }
            $bytes .= $more;
            if (strlen($bytes) > $largest) {
                throw new Damaged('Too large.');
            }
            if (inflate_get_status($inflate) === ZLIB_STREAM_END) {
                return $bytes;
            }
        }
        throw new Damaged('It ends too early.');
    }

    /** A tag by its way: get($root, 'Data', 'Version', 'Id'). */
    public static function get(?array $tag, string ...$way): ?array
    {
        foreach ($way as $name) {
            $tag = $tag !== null && $tag[0] === self::COMPOUND ? ($tag[1][$name] ?? null) : null;
        }

        return $tag;
    }

    /** The value of a whole number. */
    public static function number(?array $tag): ?int
    {
        return $tag !== null && $tag[0] >= self::BYTE && $tag[0] <= self::LONG ? $tag[1] : null;
    }

    public static function string(?array $tag): ?string
    {
        return $tag !== null && $tag[0] === self::STRING ? mb_scrub($tag[1], 'UTF-8') : null;
    }

    /** @return list<int>|null */
    public static function ints(?array $tag): ?array
    {
        if ($tag === null || $tag[0] !== self::INTS) {
            return null;
        }

        return array_map(self::signed(...), array_values(unpack('N*', $tag[1]) ?: []));
    }

    /** @return list<int>|null */
    public static function longs(?array $tag): ?array
    {
        return $tag !== null && $tag[0] === self::LONGS ? array_values(unpack('J*', $tag[1]) ?: []) : null;
    }

    /** @param list<int> $all */
    public static function ofInts(array $all): array
    {
        return [self::INTS, pack('N*', ...$all)];
    }

    /** Changes one value and leaves its type as it is. False when it is not there. */
    public static function set(array &$root, array $way, int|string $value): bool
    {
        $tag = &$root;
        foreach ($way as $name) {
            if ($tag[0] !== self::COMPOUND || ! isset($tag[1][$name])) {
                return false;
            }
            $tag = &$tag[1][$name];
        }
        $range = match ($tag[0]) {
            self::BYTE => 127, self::SHORT => 32767, self::INT => 2_147_483_647, self::LONG => PHP_INT_MAX, default => null,
        };
        if ($tag[0] === self::STRING ? ! is_string($value) : ($range === null || ! is_int($value) || $value > $range || $value < -$range - 1)) {
            return false;
        }
        $tag[1] = $value;

        return true;
    }

    private function take(int $length): string
    {
        if ($length < 0 || $this->at + $length > strlen($this->bytes)) {
            throw new Damaged('It ends too early.');
        }
        $part = substr($this->bytes, $this->at, $length);
        $this->at += $length;

        return $part;
    }

    private function byte(): int
    {
        return ord($this->take(1));
    }

    private function int(): int
    {
        return self::signed(unpack($this->little ? 'V' : 'N', $this->take(4))[1]);
    }

    private function text(): string
    {
        return $this->take(unpack($this->little ? 'v' : 'n', $this->take(2))[1]);
    }

    private static function signed(int $x): int
    {
        return $x >= 0x80000000 ? $x - 0x100000000 : $x;
    }

    private function value(int $type, int $deep): mixed
    {
        if (++$this->tags > self::MOST || $deep > self::DEEPEST) {
            throw new Damaged('There is too much in it.');
        }
        switch ($type) {
            case self::BYTE:
                $x = $this->byte();

                return $x > 127 ? $x - 256 : $x;
            case self::SHORT:
                $x = unpack($this->little ? 'v' : 'n', $this->take(2))[1];

                return $x > 32767 ? $x - 65536 : $x;
            case self::INT:
                return $this->int();
            case self::LONG:
                return unpack($this->little ? 'P' : 'J', $this->take(8))[1];
            case self::FLOAT:
                return $this->take(4);
            case self::DOUBLE:
                return $this->take(8);
            case self::BYTES:
                return $this->take($this->int());
            case self::INTS:
                return $this->take($this->int() * 4);
            case self::LONGS:
                return $this->take($this->int() * 8);
            case self::STRING:
                return $this->text();
            case self::LIST:
                $of = $this->byte();
                $count = $this->int();
                if ($count > self::MOST || ($of === 0 && $count > 0)) {
                    throw new Damaged('A list is broken.');
                }
                $all = [];
                for ($n = 0; $n < $count; $n++) {
                    $all[] = $this->value($of, $deep + 1);
                }

                return [$of, $all];
            case self::COMPOUND:
                $all = [];
                while (($next = $this->byte()) !== 0) {
                    $name = $this->text();
                    $all[$name] = [$next, $this->value($next, $deep + 1)];
                }

                return $all;
            default:
                throw new Damaged('There is a tag nobody knows.');
        }
    }

    private static function bytes(int $type, mixed $value): string
    {
        switch ($type) {
            case self::BYTE:
                return chr($value & 255);
            case self::SHORT:
                return pack('n', $value & 65535);
            case self::INT:
                return pack('N', $value & 0xFFFFFFFF);
            case self::LONG:
                return pack('J', $value);
            case self::BYTES:
                return pack('N', strlen($value)).$value;
            case self::INTS:
                return pack('N', intdiv(strlen($value), 4)).$value;
            case self::LONGS:
                return pack('N', intdiv(strlen($value), 8)).$value;
            case self::STRING:
                return pack('n', strlen($value)).$value;
            case self::LIST:
                return chr($value[0]).pack('N', count($value[1])).implode('', array_map(fn (mixed $x): string => self::bytes($value[0], $x), $value[1]));
            case self::COMPOUND:
                $all = '';
                foreach ($value as $name => $tag) {
                    $all .= chr($tag[0]).pack('n', strlen((string) $name)).$name.self::bytes($tag[0], $tag[1]);
                }

                return $all."\0";
            default:
                return $value;
        }
    }
}
