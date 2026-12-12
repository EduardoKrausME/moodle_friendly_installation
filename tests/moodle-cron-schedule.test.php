<?php

declare(strict_types=1);

use app\CronSchedule;

require_once __DIR__ . "/../public/app/CronSchedule.php";

function checkCron(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$domain = "example.test";
$command = "www-data /usr/bin/php8.4 /home/example.test/moodle/admin/cli/cron.php >/dev/null 2>&1";
checkCron(CronSchedule::parse($domain, "* * * * * {$command}\n")["interval"] === 1, "Legacy cron");
checkCron(CronSchedule::parse("example-other.test", "* * * * * {$command}\n") === null, "Wrong site");
checkCron(CronSchedule::parse($domain, "* * * * * {$command}\n* * * * * root /bin/true\n") === null, "Custom cron");
checkCron(CronSchedule::parse($domain, "* * * * * root /usr/bin/php /home/example.test/moodle/admin/cli/cron.php >/dev/null 2>&1\n") === null, "Root command");
checkCron(!CronSchedule::validDomain("../etc/passwd"), "Unsafe domain");

foreach (CronSchedule::INTERVALS as $interval) {
    $phases = $interval <= 5 ? [0] : range(0, $interval - 1);
    foreach ($phases as $phase) {
        $content = CronSchedule::render($domain, "www-data", "/usr/bin/php8.4", $interval, $phase);
        $expected = ["interval" => $interval, "phase" => $phase, "user" => "www-data", "php" => "/usr/bin/php8.4"];
        checkCron(CronSchedule::parse($domain, $content) === $expected, "Round trip: {$interval}/{$phase}");
        checkCron(CronSchedule::parse($domain, str_replace(">/dev/null", ">/tmp/log", $content)) === null, "Modified command");
    }
    $random = CronSchedule::randomPhase($interval);
    checkCron($random >= 0 && $random < $interval && ($interval > 5 || $random === 0), "Random phase range");
}

checkCron(CronSchedule::schedule(1, 0)[0] === "* * * * *", "Every minute");
checkCron(CronSchedule::schedule(5, 0)[0] === "*/5 * * * *", "Every five minutes");
checkCron(CronSchedule::schedule(10, 3)[0] === "3,13,23,33,43,53 * * * *", "Ten minutes");
checkCron(CronSchedule::schedule(20, 17)[0] === "17,37,57 * * * *", "Twenty minutes");
checkCron(CronSchedule::schedule(30, 22)[0] === "22,52 * * * *", "Thirty minutes");
checkCron(CronSchedule::schedule(60, 37)[0] === "37 * * * *", "Hourly");
checkCron(CronSchedule::schedule(120, 77)[0] === "17 1,3,5,7,9,11,13,15,17,19,21,23 * * *", "Two hours");
checkCron(CronSchedule::schedule(360, 203)[0] === "23 3,9,15,21 * * *", "Six hours");
checkCron(CronSchedule::schedule(1440, 1439)[0] === "59 23 * * *", "Daily");

[$fields, $guard] = CronSchedule::schedule(50, 17);
checkCron($fields === "* * * * *" && str_contains($guard, 'date +\%s') && str_contains($guard, '\% 50'), "Cron percent escaping");
// Simulate cron's unescaping, substitute an absolute timestamp, and exercise
// the real shell arithmetic across midnight.
$guard = str_replace('\%', '%', $guard);
$last = null;
for ($minute = 1430; $minute < 1650; $minute++) {
    $shell = str_replace('$(/usr/bin/date +%s)', (string) ($minute * 60), $guard) . " true";
    exec($shell, $output, $status);
    checkCron(($status === 0) === ($minute % 50 === 17), "Fifty minute guard: {$minute}");
    if ($status === 0) {
        checkCron($last === null || $minute - $last === 50, "Fifty minute spacing");
        $last = $minute;
    }
}

try {
    CronSchedule::schedule(15, 0);
    throw new RuntimeException("Invalid interval accepted");
} catch (InvalidArgumentException $e) {
    // Expected.
}

// Exercise persistent cache handling without modifying the real system crontab.
$dir = sys_get_temp_dir() . "/moodle-cron-cache-" . bin2hex(random_bytes(8));
checkCron(mkdir($dir, 0700), "Create test directory");
$file = $dir . "/cron";
$cache = $dir . "/schedule.json";
$readFile = new ReflectionMethod(CronSchedule::class, "readFile");
$writeCache = new ReflectionMethod(CronSchedule::class, "writeCache");
$invalidate = new ReflectionMethod(CronSchedule::class, "invalidateCacheFile");
try {
    $initial = ["interval" => 10, "phase" => 3, "user" => "www-data", "php" => "/usr/bin/php8.4"];
    $writeCache->invoke(null, $cache, ["ino" => 1], $initial);
    checkCron(is_file($cache), "Persistent cache written");
    $saved = json_decode(file_get_contents($cache), true);
    checkCron($saved["schedule"] === $initial && $saved["expires"] > time(), "Cache envelope");
    $invalidate->invoke(null, $cache);
    checkCron(!file_exists($cache), "Cache deleted");
    $invalidate->invoke(null, $cache);

    // The real reader accepts only root-owned files. CI runs this fixture as root.
    if (function_exists("posix_geteuid") && posix_geteuid() === 0) {
        file_put_contents($file, CronSchedule::render($domain, "www-data", "/usr/bin/php8.4", 10, 3));
        chmod($file, 0644);
        checkCron($readFile->invoke(null, $domain, $file, $cache) === $initial, "Cold cache");
        checkCron(is_file($cache), "Reader populated cache");
        $saved = json_decode(file_get_contents($cache), true);
        $saved["expires"] = time() + 30;
        file_put_contents($cache, json_encode($saved));
        checkCron($readFile->invoke(null, $domain, $file, $cache) === $initial, "Warm cache");
        checkCron(json_decode(file_get_contents($cache), true)["expires"] === $saved["expires"], "Cache hit did not rewrite");
        $saved["expires"] = time() - 1;
        file_put_contents($cache, json_encode($saved));
        checkCron($readFile->invoke(null, $domain, $file, $cache) === $initial, "Expired cache");
        checkCron(json_decode(file_get_contents($cache), true)["expires"] > time(), "Expired cache refreshed");

        file_put_contents($cache, "{invalid");
        checkCron($readFile->invoke(null, $domain, $file, $cache) === $initial, "Corrupt cache rebuilt");
        $saved = json_decode(file_get_contents($cache), true);
        $saved["schedule"]["interval"] = 60;
        file_put_contents($cache, json_encode($saved));
        checkCron($readFile->invoke(null, $domain, $file, null) === $initial, "Uncached privileged read");

        file_put_contents($dir . "/new", CronSchedule::render($domain, "www-data", "/usr/bin/php8.4", 20, 17));
        chmod($dir . "/new", 0644);
        rename($dir . "/new", $file);
        checkCron($readFile->invoke(null, $domain, $file, $cache)["interval"] === 20, "Atomic replacement invalidates fingerprint");
        chmod($file, 0666);
        checkCron($readFile->invoke(null, $domain, $file, $cache) === null && !file_exists($cache), "Unsafe source invalidates cache");
        unlink($file);
        checkCron($readFile->invoke(null, $domain, $file, $cache) === null, "Missing source");
    }
} finally {
    foreach (glob($dir . "/*") ?: [] as $fixture) {
        unlink($fixture);
    }
    rmdir($dir);
}

echo "Moodle cron schedule tests OK\n";
