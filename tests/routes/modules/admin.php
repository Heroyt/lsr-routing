<?php

declare(strict_types=1);

use Lsr\Core\Routing\Tests\Mockup\Controllers\DummyController;

$GLOBALS['route-module-loads']['admin'] = ($GLOBALS['route-module-loads']['admin'] ?? 0) + 1;

$this->get('/admin', [DummyController::class, 'action'])->name('admin-dashboard');
$this->get('/admin/users/{id}', [DummyController::class, 'action'])->name('admin-user');
$this->group('/admin/reports')->get('/daily', [DummyController::class, 'action']);
