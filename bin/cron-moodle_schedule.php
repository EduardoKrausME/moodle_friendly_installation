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

$id = (string) $job["id"];
if (!preg_match('/^job_[a-f0-9]{13}$/D', $id)) {
    throw new RuntimeException("Invalid Moodle cron schedule job ID.");
}

$logfile = app_config_path("/data/logs") . "/cron-schedule-{$id}.log";
JobManager::updateJob($id, static function(array $job) use ($logfile): array {
    $job["log_file"] = $logfile;
    return $job;
});

$logdir = dirname($logfile);
if (!is_dir($logdir) && !mkdir($logdir, 0750, true) && !is_dir($logdir)) {
    throw new RuntimeException("Could not create Moodle cron schedule log directory.");
}

$log = static function(string $message) use ($logfile): void {
    $line = "[" . date("c") . "] " . $message . "\n";
    if (file_put_contents($logfile, $line, FILE_APPEND | LOCK_EX) !== strlen($line)) {
        throw new RuntimeException("Could not write Moodle cron schedule log.");
    }
    JobManager::fixLogPermissions($logfile);
};

try {
    $log("Starting Moodle cron schedule configuration.");
    $domain = $job["domain"] ?? null;
    $interval = $job["interval"] ?? null;
    if (!is_string($domain) || !is_int($interval)) {
        throw new RuntimeException("Invalid Moodle cron schedule parameters.");
    }
    $log("Domain: {$domain}; requested interval: {$interval} minute(s).");
    $schedule = CronSchedule::apply($domain, $interval);
    [$fields, $guard] = CronSchedule::schedule($schedule["interval"], $schedule["phase"]);
    $log("Verified cron schedule: {$fields}; interval: {$schedule["interval"]} minute(s); phase: {$schedule["phase"]}.");
    if ($guard !== "") {
        $log("Schedule uses an absolute-minute guard for exact spacing.");
    }
    $log("Moodle cron schedule configuration completed.");
    JobManager::markDone($id, ["cron_phase" => $schedule["phase"]]);
    echo "Moodle cron schedule updated: {$domain} ({$interval} minutes).\n";
} catch (Throwable $error) {
    try {
        $log("ERROR: " . $error->getMessage());
    } catch (Throwable $logerror) {
        fwrite(STDERR, $logerror->getMessage() . "\n");
    }
    throw $error;
}
