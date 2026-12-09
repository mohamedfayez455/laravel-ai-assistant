<?php

declare(strict_types=1);

use Fixtures\AdapterShop\Repositories\CardsRepository;
use Fixtures\AdapterShop\Repositories\GhostRepository;
use Fixtures\AdapterShop\Repositories\NotesRepository;

return [
    'repositories' => [
        'cards' => CardsRepository::class,
        'notes' => NotesRepository::class,
        'ghost' => GhostRepository::class,
    ],
];
