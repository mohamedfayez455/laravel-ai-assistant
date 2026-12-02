<?php

declare(strict_types=1);

namespace Fixtures\TrickyShop\Support;

// A class whose name merely contains "Gate" — it is NOT the Gate facade and must
// not be mistaken for authorization.
class GateKeeper
{
    public static function check(): bool
    {
        return true;
    }
}
