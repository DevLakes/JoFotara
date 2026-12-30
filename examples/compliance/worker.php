<?php

// Run every minute from cron. Sends pending documents to JoFotara and retries
// failed ones. Several copies may run at the same time.

use JBadarneh\JoFotara\Compliance\Support\Actor;

$engine = require __DIR__.'/bootstrap.php';
$result = $engine->outbox->run(new Actor('cron', [Actor::ROLE_WORKER]));

if ($failed = $engine->outbox->events('failed')) {
    fwrite(STDERR, count($failed)." event(s) need attention\n");
}
echo json_encode($result), "\n";
