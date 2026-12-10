<?php

declare(strict_types=1);

use Lsr\Core\Routing\Tests\Mockup\Controllers\DummyController;

$GLOBALS['route-module-loads']['api'] = ($GLOBALS['route-module-loads']['api'] ?? 0) + 1;

$this->post('/api/games', [DummyController::class, 'action'])->name('api-games');
