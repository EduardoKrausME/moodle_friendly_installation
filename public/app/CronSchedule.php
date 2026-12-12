<?php

namespace app;

use InvalidArgumentException;
use RuntimeException;

/** Manages only the dedicated, installer-owned cron file of each Moodle. */
class CronSchedule {
    public const INTERVALS = [1, 5, 10, 20, 30, 50, 60, 120, 360, 1440];

    public static function validDomain(string $domain): bool {
        return preg_match('/^(?=.{4,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D', $domain) === 1;
    }

    public static function path(string $domain): string {
        if (!self::validDomain($domain)) {
            throw new InvalidArgumentException("Invalid Moodle domain.");
        }
        return "/etc/cron.d/moodle-" . str_replace(".", "-", $domain);
    }

    /** Choose a fixed phase once per change; never randomize each invocation. */
    public static function randomPhase(int $interval): int {
        if (!in_array($interval, self::INTERVALS, true)) {
            throw new InvalidArgumentException("Invalid cron interval.");
        }
        return $interval <= 5 ? 0 : random_int(0, $interval - 1);
    }

    /** Returns the five cron fields and an optional shell guard. */
    public static function schedule(int $interval, int $phase): array {
        if (!in_array($interval, self::INTERVALS, true)
            || $phase < 0 || $phase >= $interval || ($interval <= 5 && $phase !== 0)) {
            throw new InvalidArgumentException("Invalid cron interval or phase.");
        }
        if ($interval === 1) {
            return ["* * * * *", ""];
        }
        if ($interval === 5) {
            return ["*/5 * * * *", ""];
        }
        if ($interval === 50) {
            // 50 does not divide 60 (or 1440). Gate on absolute minutes
            // to keep exact spacing across hours and midnight. Cron unescapes %.
            return ["* * * * *", 'test "$(( $(/usr/bin/date +\%s) / 60 \% 50 ))" -eq ' . $phase . ' && '];
        }
        if ($interval < 60) {
            $minutes = [];
            for ($minute = $phase; $minute < 60; $minute += $interval) {
                $minutes[] = $minute;
            }
            return [implode(",", $minutes) . " * * * *", ""];
        }
        $minute = $phase % 60;
        $hours = [];
        for ($hour = intdiv($phase, 60); $hour < 24; $hour += intdiv($interval, 60)) {
            $hours[] = $hour;
        }
        $hourfield = $interval === 60 ? "*" : implode(",", $hours);
        return ["{$minute} {$hourfield} * * *", ""];
    }

    /** Render from validated components, preserving the existing PHP CLI and user. */
    public static function render(string $domain, string $user, string $php, int $interval, int $phase): string {
        if (!self::validDomain($domain) || !preg_match('/^[a-z_][a-z0-9_-]*$/D', $user)
            || $user === "root" || !preg_match('~^/[A-Za-z0-9_./+-]+$~D', $php)) {
            throw new InvalidArgumentException("Invalid Moodle cron command.");
        }
        [$fields, $guard] = self::schedule($interval, $phase);
        return "# moodle-friendly-cron interval={$interval} phase={$phase}\n"
            . "{$fields} {$user} {$guard}{$php} /home/{$domain}/moodle/admin/cli/cron.php >/dev/null 2>&1\n";
    }

    /** Accept the original installer line or an exact schedule produced here. */
    public static function parse(string $domain, string $content): ?array {
        if (!self::validDomain($domain)) {
            return null;
        }
        $lines = explode("\n", rtrim($content, "\r\n"));
        $interval = 1;
        $phase = 0;
        if (count($lines) === 2 && preg_match('/^# moodle-friendly-cron interval=(\d{1,4}) phase=(\d{1,4})$/D', $lines[0], $metadata)) {
            $interval = (int) $metadata[1];
            $phase = (int) $metadata[2];
        } else if (count($lines) !== 1 || !str_starts_with($lines[0], "* * * * * ")) {
            return null;
        }
        $line = end($lines);
        $pattern = '~^(?:\S+ ){5}([a-z_][a-z0-9_-]*) (?:.* && )?(/[A-Za-z0-9_./+-]+) '
            . preg_quote("/home/{$domain}/moodle/admin/cli/cron.php", "~") . ' >/dev/null 2>&1$~D';
        if (!preg_match($pattern, $line, $matches)) {
            return null;
        }
        try {
            $expected = self::render($domain, $matches[1], $matches[2], $interval, $phase);
        } catch (InvalidArgumentException $e) {
            return null;
        }
        $expected = count($lines) === 1 ? explode("\n", $expected)[1] : rtrim($expected, "\n");
        if (implode("\n", $lines) !== $expected) {
            return null;
        }
        return ["interval" => $interval, "phase" => $phase, "user" => $matches[1], "php" => $matches[2]];
    }

    /** Cache only the panel's view; root must never trust web-writable data. */
    private const CACHE_TTL = 60;

    private static function cachePath(string $domain): ?string {
        $root = realpath(dirname(__DIR__, 2));
        if ($root === false) {
            return null;
        }
        $dir = $root . "/data/runtime";
        // Do not follow redirected runtime directories, especially when invalidating as root.
        if (realpath($dir) !== $dir) {
            return null;
        }
        return $dir . "/cron-schedule-" . hash("sha256", $domain) . ".json";
    }

    /** Read the effective schedule, reusing parsed values across panel requests. */
    public static function read(string $domain): ?array {
        if (!self::validDomain($domain)) {
            return null;
        }
        $cache = PHP_SAPI === "cli" || (function_exists("posix_geteuid") && posix_geteuid() === 0)
            ? null : self::cachePath($domain);
        return self::readFile($domain, self::path($domain), $cache);
    }

    private static function readFile(string $domain, string $file, ?string $cache): ?array {
        clearstatcache(true, $file);
        $stat = @lstat($file);
        if ($stat === false || ($stat["mode"] & 0170000) !== 0100000 || $stat["uid"] !== 0
            || ($stat["mode"] & 0022) !== 0 || !is_readable($file)) {
            self::invalidateCacheFile($cache);
            return null;
        }

        // An atomic replacement changes the inode, even within the same second.
        $fingerprint = array_intersect_key($stat, array_flip(["dev", "ino", "mode", "uid", "gid", "size", "mtime", "ctime"]));
        if ($cache !== null && !is_link($cache) && is_file($cache)) {
            $raw = @file_get_contents($cache);
            $saved = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($saved) && ($saved["fingerprint"] ?? null) === $fingerprint
                && is_int($saved["expires"] ?? null) && $saved["expires"] > time()
                && is_array($saved["schedule"] ?? null)) {
                $schedule = $saved["schedule"];
                if (is_int($schedule["interval"] ?? null) && in_array($schedule["interval"], self::INTERVALS, true)
                    && is_int($schedule["phase"] ?? null) && $schedule["phase"] >= 0
                    && $schedule["phase"] < $schedule["interval"]
                    && ($schedule["interval"] > 5 || $schedule["phase"] === 0)
                    && is_string($schedule["user"] ?? null) && is_string($schedule["php"] ?? null)) {
                    return $schedule;
                }
            }
        }

        $content = @file_get_contents($file);
        $schedule = is_string($content) ? self::parse($domain, $content) : null;
        if ($schedule === null) {
            self::invalidateCacheFile($cache);
        } else if ($cache !== null) {
            self::writeCache($cache, $fingerprint, $schedule);
        }
        return $schedule;
    }

    private static function writeCache(string $cache, array $fingerprint, array $schedule): void {
        // Cache failures must not prevent displaying a valid on-disk schedule.
        $json = json_encode(["fingerprint" => $fingerprint, "expires" => time() + self::CACHE_TTL, "schedule" => $schedule]);
        if ($json === false || !is_writable(dirname($cache))) {
            return;
        }
        $temporary = @tempnam(dirname($cache), ".cron-schedule-");
        if ($temporary === false) {
            return;
        }
        try {
            if (dirname($temporary) === dirname($cache) && @file_put_contents($temporary, $json) === strlen($json)) {
                @rename($temporary, $cache);
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    private static function invalidateCacheFile(?string $cache): void {
        if ($cache !== null) {
            @unlink($cache);
            clearstatcache(true, $cache);
        }
    }

    /** Called only by the existing root runner, with a validated queued interval. */
    public static function apply(string $domain, int $interval): array {
        if (!in_array($interval, self::INTERVALS, true)) {
            throw new InvalidArgumentException("Invalid cron interval.");
        }
        $file = self::path($domain);
        $current = self::readFile($domain, $file, null);
        if ($current === null) {
            throw new RuntimeException("Moodle cron file is missing, unsafe or not managed by this installer.");
        }
        if ($current["interval"] === $interval) {
            return $current;
        }
        $phase = self::randomPhase($interval);
        $content = self::render($domain, $current["user"], $current["php"], $interval, $phase);
        $temporary = tempnam(dirname($file), ".moodle-cron-");
        if ($temporary === false) {
            throw new RuntimeException("Cannot create temporary Moodle cron file.");
        }
        try {
            if (file_put_contents($temporary, $content) !== strlen($content)
                || !chmod($temporary, 0644) || !rename($temporary, $file)) {
                throw new RuntimeException("Cannot replace Moodle cron file.");
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
        self::invalidateCacheFile(self::cachePath($domain));
        clearstatcache(true, $file);
        $updated = self::readFile($domain, $file, null);
        if ($updated === null || $updated["interval"] !== $interval || $updated["phase"] !== $phase) {
            throw new RuntimeException("Cannot verify updated Moodle cron file.");
        }
        return $updated;
    }
}
