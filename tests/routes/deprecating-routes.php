<?php

declare(strict_types=1);

use Lsr\Core\Routing\Tests\Mockup\Controllers\DummyController;
use Lsr\Core\Routing\Tests\Mockup\DeprecatingMiddleware;

$this->get('/deprecating', [DummyController::class, 'action'])
    ->middleware(new DeprecatingMiddleware())
    ->name('deprecating');
