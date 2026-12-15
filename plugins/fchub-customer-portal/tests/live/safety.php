<?php

declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require '/var/www/html/wp-load.php';
$model = new FluentCart\App\Models\ScheduledAction();
if ($model->getTable() !== 'fct_scheduled_actions') throw new RuntimeException('Native queue table changed.');
try {
    (new FluentCart\App\Hooks\Scheduler\JobRunner())->addQueue(['action' => 'portal_guard_probe', 'group' => 'portal']);
    throw new RuntimeException('Native queue write escaped the guard.');
} catch (RuntimeException $error) {
    if ($error->getMessage() !== 'Unexpected scheduler persistence.') throw $error;
}
echo "Native JobRunner queue write rejected before persistence.\n";
