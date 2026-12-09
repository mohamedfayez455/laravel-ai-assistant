<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Gate;

Gate::before(fn ($user) => true);
