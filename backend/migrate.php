<?php
declare(strict_types=1);

require_once __DIR__.'/src/Api.php';
require_once __DIR__.'/src/Database.php';

try {
    $db = new Recap\Database();
    $count = count($db->listRecaps());
    $dbName = getenv('MYSQL_DB') ?: 'recap_db';
    echo "Migration complete.\n";
    echo "Database : {$dbName}\n";
    echo "Tables   : recaps, todos\n";
    echo "Recaps   : {$count}\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Migration failed: '.$e->getMessage()."\n");
    exit(1);
}
