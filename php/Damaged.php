<?php

declare(strict_types=1);

namespace Worlds;

use RuntimeException;

/** A file is not what it says it is, or larger than anything the game writes. */
final class Damaged extends RuntimeException
{
    /** A broken file of a world is no failure of the extension: the panel writes nothing down. */
    public function report(): bool
    {
        return true;
    }
}
