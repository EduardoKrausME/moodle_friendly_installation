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

    /** Read the effective on-disk schedule; never claim a queued change is applied. */
    public static function read(string $domain): ?array {
        if (!self::validDomain($domain)) {
            return null;
        }
        $file = self::path($domain);
        clearstatcache(true, $file);
        if (is_link($file) || !is_file($file) || !is_readable($file)
            || fileowner($file) !== 0 || (fileperms($file) & 0022) !== 0) {
            return null;
        }
        $content = file_get_contents($file);
        return is_string($content) ? self::parse($domain, $content) : null;
    }

    /** Called only by the existing root runner, with a validated queued interval. */
    public static function apply(string $domain, int $interval): array {
        if (!in_array($interval, self::INTERVALS, true)) {
            throw new InvalidArgumentException("Invalid cron interval.");
        }
        $current = self::read($domain);
        if ($current === null) {
            throw new RuntimeException("Moodle cron file is missing, unsafe or not managed by this installer.");
        }
        if ($current["interval"] === $interval) {
            return $current;
        }
        $phase = self::randomPhase($interval);
        $content = self::render($domain, $current["user"], $current["php"], $interval, $phase);
        $file = self::path($domain);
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
        clearstatcache(true, $file);
        $updated = self::read($domain);
        if ($updated === null || $updated["interval"] !== $interval || $updated["phase"] !== $phase) {
            throw new RuntimeException("Cannot verify updated Moodle cron file.");
        }
        return $updated;
    }
}
