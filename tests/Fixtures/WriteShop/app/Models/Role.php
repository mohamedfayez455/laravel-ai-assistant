<?php

declare(strict_types=1);

namespace Fixtures\WriteShop\Models;

use Spatie\Permission\Models\Role as SpatieRole;

// Parent chain leaves the index at a vendor model (path contains \Models\).
class Role extends SpatieRole {}
