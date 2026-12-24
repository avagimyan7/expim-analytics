<?php

// Пересоздаёт database/app.sqlite из schema.sql и seed.json.
require __DIR__ . '/../vendor/autoload.php';

$path = __DIR__ . '/../database/app.sqlite';
@unlink($path);
App\Ledger::open($path)->install(__DIR__ . '/../database/schema.sql', __DIR__ . '/../database/seed.json');
echo "База создана: database/app.sqlite\n";
