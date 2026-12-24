<?php

declare(strict_types=1);

namespace Worlds;

use RuntimeException;

/** Something cannot be done. The message is the word the page has a sentence for (resources/lang, "stops"), the detail a name for that sentence. */
final class Refused extends RuntimeException
{
    public function __construct(string $why, public readonly ?string $detail = null)
    {
        parent::__construct($why);
    }

    /** A "no" to a person is no failure of the extension: the panel writes nothing down. */
    public function report(): bool
    {
        return true;
    }
}
