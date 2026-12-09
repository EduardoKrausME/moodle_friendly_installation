#!/usr/bin/env php
<?php

error_reporting(E_ALL);
ini_set("display_errors", "On");

// Root cron runner. It executes requested app updates, panel-domain provisioning,
// one pending job per run, and checks app/plugin updates.

use app\AppUpdater;
use app\JobManager;
use app\JsonStorage;
use app\MoodlePluginManager;
use app\PanelConfigManager;
use app\PanelDomainManager;
use app\PostUpdateManager;
use app\ResourceUsageManager;

require_once __DIR__ . "/../public/app/bootstrap.php";
require_once __DIR__ . "/../public/app/MoodlePluginManager.php";

if (function_exists("posix_geteuid") && posix_geteuid() !== 0) {
    fwrite(STDERR, "This runner must be executed as root.\n");
    exit(1);
}

// Cron may omit sbin directories, which Certbot needs to locate NGINX.
// Set PATH for child processes even on installations with an older cron file.
putenv("PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin");

$lockpath = app_config_path("/data/runtime/runner.lock");
$lock = fopen($lockpath, "c");
if (!$lock) {
    fwrite(STDERR, "Cannot open runner lock.\n");
    exit(1);
}

if (!flock($lock, LOCK_EX | LOCK_NB)) {
    echo "Another runner is already active.\n";
    exit(0);
}

$job = null;

try {
    try {
        runPendingPostUpdates();
    } catch (Throwable $e) {
        // PostUpdateManager persists the failure and retries the pending migration.
        // A failed migration must not starve independent jobs or block a corrective update.
        fwrite(STDERR, $e->getMessage() . "\n");
    }

    if (AppUpdater::isInstallRequested()) {
        runRequestedSelfUpdate();
        exit(0);
    }

    try {
        $paneldomainjob = PanelDomainManager::runPendingAsRoot();
        if (is_array($paneldomainjob)) {
            echo "Panel domain: " . ($paneldomainjob["status"] ?? "unknown")
                . " - " . ($paneldomainjob["message"] ?? "") . "\n";
        }
    } catch (Throwable $e) {
        // Domain provisioning has its own state and must never prevent Moodle jobs
        // from running in the same minute.
        fwrite(STDERR, "Panel domain processing failed: {$e->getMessage()}\n");
    }

    // Check the active PHP-FPM pool on each root cron run. A PHP upgrade may
    // change the socket after the one-off post-update migration has completed.
    // Unchanged virtual hosts never cause an Apache reload.
    try {
        require_once __DIR__ . "/../public/app/PhpFpmSocketResolver.php";
        require_once __DIR__ . "/../public/app/ApachePhpFpmSocketUpdater.php";
        $updatedhosts = \app\ApachePhpFpmSocketUpdater::run();
        if ($updatedhosts !== []) {
            echo "PHP-FPM socket synchronized for " . count($updatedhosts) . " Moodle site(s).\n";
        }
    } catch (Throwable $e) {
        // A failing FPM health check must not prevent pending install/build jobs.
        fwrite(STDERR, "PHP-FPM socket reconciliation failed: {$e->getMessage()}\n");
    }

    try {
        ResourceUsageManager::scheduleDueCollections();
    } catch (Throwable $e) {
        fwrite(STDERR, "Resource scheduling failed: {$e->getMessage()}\n");
    }

    try {
        $retired = JobManager::retireServerControlJobs();
        if ($retired > 0) {
            echo "Retired {$retired} legacy server control job(s).\n";
        }
    } catch (Throwable $e) {
        // Legacy jobs are excluded from selection even if history cleanup fails.
        fwrite(STDERR, "Legacy job retirement failed: {$e->getMessage()}\n");
    }

    $job = JobManager::nextPendingJob();
    if ($job) {
        $jobscripts = [
            "install_moodle" => "cron-install_moodle.php",
            "restore_moodle" => "cron-restore_moodle.php",
            "app_build" => "cron-app_build.php",
            "resource_usage" => "cron-resource_usage.php",
            "plugin_upgrade" => "cron-plugin_upgrade.php",
            "cron_schedule" => "cron-moodle_schedule.php",
            "cleanup_failed_installation" => "cron-cleanup_failed_installation.php",
        ];
        $jobtype = $job["type"];
        if (!isset($jobscripts[$jobtype])) {
            throw new RuntimeException("Unsupported queued job type: {$jobtype}");
        }
        require_once __DIR__ . "/{$jobscripts[$jobtype]}";
    } else {
        runDailySelfUpdateCheck();
        runWeeklyPluginUpdateCheck();
    }
} catch (Throwable $e) {
    if (!empty($job["id"])) {
        JobManager::markFailed($job["id"], $e->getMessage());
    }
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
} finally {
    @flock($lock, LOCK_UN);
    @fclose($lock);
}

/**
 * Runs versioned post-update scripts.
 *
 * @return void
 */
function runPendingPostUpdates(): void {
    $result = PostUpdateManager::runPending();
    foreach ($result["executed"] ?? [] as $version) {
        echo "Post-update executed: {$version}\n";
    }
}

/**
 * Installs an update requested through the web panel.
 *
 * @return void
 * @throws \DateMalformedStringException
 * @throws \Random\RandomException
 */
function runRequestedSelfUpdate(): void {
    $statefile = PanelConfigManager::projectRoot() . "/data/update/cron-self-update.json";
    $state = JsonStorage::read($statefile);
    if (!is_array($state)) {
        $state = [];
    }

    $state["last_started_at"] = now_iso();
    $state["last_status"] = "installing_requested_update";
    $state["last_message"] = "Update running through the root CRON.";
    JsonStorage::write($statefile, $state);

    try {
        $result = AppUpdater::installRequested();

        // The update may have installed new versioned post-update scripts.
        runPendingPostUpdates();

        // Always repair public permissions after an update, even when that
        // version does not have a dedicated post-update migration.
        PostUpdateManager::repairPublicPermissions();

        $state["last_finished_at"] = now_iso();
        $state["last_status"] = empty($result["updated"]) ? "checked" : "updated";
        $state["last_message"] = $result["message"] ?? "OK";
        $state["latest_tag"] = $result["state"]["latest_tag"] ?? "";
        $state["installed_tag"] = $result["state"]["installed_tag"] ?? "";
        JsonStorage::write($statefile, $state);
        echo "Self-update: {$state["last_message"]}\n";
    } catch (Throwable $e) {
        $state["last_finished_at"] = now_iso();
        $state["last_status"] = "failed";
        $state["last_message"] = $e->getMessage();
        JsonStorage::write($statefile, $state);
        fwrite(STDERR, "Self-update failed: {$e->getMessage()}\n");
    }

    runSelfUpdatepermissons($statefile);
}

/**
 * Checks GitHub releases and records available updates at most once per day.
 *
 * The root runner can execute every minute, so this method stores a daily marker
 * in data/update/cron-self-update.json to avoid querying GitHub repeatedly.
 * Update errors are recorded, but they do not stop Moodle install/build jobs.
 *
 * @return void
 * @throws \DateMalformedStringException
 * @throws \Random\RandomException
 */
function runDailySelfUpdateCheck(): void {
    $statefile = PanelConfigManager::projectRoot() . "/data/update/cron-self-update.json";
    $today = (new DateTimeImmutable("now", new DateTimeZone("America/Sao_Paulo")))->format("Y-m-d");
    $state = JsonStorage::read($statefile);
    if (!is_array($state)) {
        $state = [];
    }

    if (($state["last_run_date"] ?? "") === $today) {
        return;
    }

    // Save the marker before the network call. If GitHub is offline, the cron
    // will not try again every minute and will check normally tomorrow.
    $state["last_run_date"] = $today;
    $state["last_started_at"] = now_iso();
    $state["last_status"] = "running";
    $state["last_message"] = "Checking GitHub release.";
    JsonStorage::write($statefile, $state);

    try {
        $result = AppUpdater::check();
        $state["last_finished_at"] = now_iso();
        $state["last_status"] = empty($result["update_available"]) ? "checked" : "update_available";
        $state["last_message"] = empty($result["update_available"]) ? "No update available." : "An update is available.";
        $state["latest_tag"] = $result["state"]["latest_tag"] ?? "";
        $state["installed_tag"] = $result["state"]["installed_tag"] ?? "";
        JsonStorage::write($statefile, $state);
        echo "Self-update check: {$state["last_message"]}\n";
    } catch (Throwable $e) {
        $state["last_finished_at"] = now_iso();
        $state["last_status"] = "failed";
        $state["last_message"] = $e->getMessage();
        JsonStorage::write($statefile, $state);
        fwrite(STDERR, "Self-update check failed: {$e->getMessage()}\n");
    }

    runSelfUpdatepermissons($statefile);
}

/**
 * Checks every Git-cloned Moodle plugin at most once every seven days.
 *
 * @return void
 */
function runWeeklyPluginUpdateCheck(): void {
    try {
        $state = MoodlePluginManager::checkAllSitesForUpdates(false);
        if (!empty($state["executed"])) {
            echo "Plugin update check: " . ($state["last_weekly_message"] ?? "OK") . "\n";
        }
    } catch (Throwable $e) {
        fwrite(STDERR, "Plugin update check failed: {$e->getMessage()}\n");
    }
}

function runSelfUpdatepermissons($statefile) {
    $dir = pathinfo($statefile, PATHINFO_DIRNAME);
    echo $dir;
    shell_exec("chmod -R 777 {$dir}");
}
