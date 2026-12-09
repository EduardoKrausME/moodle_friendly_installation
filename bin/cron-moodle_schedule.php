<?php

use app\CronSchedule;
use app\JobManager;

if (!isset($job) || !is_array($job) || ($job["type"] ?? "") !== "cron_schedule") {
    throw new RuntimeException("Invalid Moodle cron schedule job.");
}

$job = JobManager::markRunning((string) $job["id"]);
if ($job === null) {
    return;
}

$domain = $job["domain"] ?? null;
$interval = $job["interval"] ?? null;
if (!is_string($domain) || !is_int($interval)) {
    throw new RuntimeException("Invalid Moodle cron schedule parameters.");
}

$schedule = CronSchedule::apply($domain, $interval);
JobManager::markDone((string) $job["id"], ["cron_phase" => $schedule["phase"]]);
echo "Moodle cron schedule updated: {$domain} ({$interval} minutes).\n";
