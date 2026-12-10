<?php

declare(strict_types=1);

use Lsr\Core\Routing\Tests\Mockup\Controllers\DummyController;

$this->get('/secured/users', [DummyController::class, 'action'])
    ->middleware($this->serviceRef('middleware.auth'))
    ->name('secured-users');
