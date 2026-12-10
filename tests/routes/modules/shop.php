<?php

declare(strict_types=1);

use Lsr\Core\Routing\Tests\Mockup\Controllers\DummyController;

$this->get('/shop', [DummyController::class, 'action'])->name('shop-home');
$this->get('/elsewhere', [DummyController::class, 'action'])->name('module-outside');
