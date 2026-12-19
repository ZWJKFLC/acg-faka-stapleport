<?php
declare(strict_types=1);

use App\Pay\Stapleport\Impl\Scanner;

if (PHP_SAPI !== 'cli') exit;
date_default_timezone_set('Asia/Shanghai');
require dirname(__DIR__, 3) . '/kernel/Console.php';

try {
    $lock = fopen(BASE_PATH . '/runtime/stapleport-scan.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        throw new RuntimeException();
    }
    $counts = Scanner::run($argv[1] ?? '');
    echo json_encode($counts, JSON_THROW_ON_ERROR) . PHP_EOL;
    exit($counts['errors'] ? 1 : 0);
} catch (Throwable) {
    fwrite(STDERR, "Check the shop HTTPS origin, host bootstrap, database and scanner lock.\n");
    exit(1);
}
