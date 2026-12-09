<?php

declare(strict_types=1);

namespace Fixtures\WriteShop\Models;

use Laravel\Sanctum\PersonalAccessToken;

// Parent chain leaves the index at a vendor class we cannot judge.
class Token extends PersonalAccessToken {}
