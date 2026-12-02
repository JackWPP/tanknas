<?php
/**
 * CLI dispatcher: promote queued heavy background jobs into free concurrency
 * slots. Run by guard.sh every 10 minutes as a safety net for lost wakeups
 * (e.g. a worker hard-crashed before its shutdown dispatch fired).
 */
declare(strict_types=1);

require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/jobs.php';

tn_job_dispatch();