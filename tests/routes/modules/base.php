<?php

declare(strict_types=1);

use Lsr\Core\Routing\Tests\Mockup\Controllers\DummyController;

$GLOBALS['route-module-loads']['base'] = ($GLOBALS['route-module-loads']['base'] ?? 0) + 1;

$this->get('/', [DummyController::class, 'action'])->name('module-home');
$this->get('/{page}', [DummyController::class, 'action'])->name('module-page');
