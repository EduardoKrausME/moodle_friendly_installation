<?php

use app\AppManager;
use app\Auth;
use app\CronSchedule;
use app\JobManager;
use app\ResourceUsageManager;
use app\SiteManager;

require_once __DIR__ . "/app/bootstrap.php";
Auth::requireLogin();

$domain = isset($_GET["domain"]) && is_string($_GET["domain"]) ? $_GET["domain"] : "";
$site = SiteManager::details($domain);

if ($site == null) {
    http_response_code(404);
    render_header(t("details.not_found_title"));
    echo render_app_template("page/details-not-found");
    render_footer();
    exit;
}

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    validate_csrf();
    $action = isset($_POST["action"]) && is_string($_POST["action"]) ? $_POST["action"] : "";

    if ($action === "admin_login") {
        if (empty($site["moodle_enabled"])) {
            http_response_code(403);
            exit("Moodle is disabled.");
        }

        // Sign only when clicked, after validating the panel session and CSRF.
        header("Cache-Control: no-store");
        header("Referrer-Policy: no-referrer");
        redirect_to(SiteManager::adminSsoUrl($site));
    }

    if ($action == "toggle_flag") {
        $flag = isset($_POST["flag"]) && is_string($_POST["flag"]) ? $_POST["flag"] : "";
        $enabled = !empty($_POST["enabled"]) && $_POST["enabled"] == "1";
        $value = isset($_POST["value"]) && is_string($_POST["value"]) ? $_POST["value"] : null;
        $result = SiteManager::setFeatureFlag($site, $flag, $enabled, $value);
        $_SESSION["flash"] = $result["message"] ?? t("details.action_done");
        redirect_to("/details.php?domain=" . urlencode($domain));
    }

    if ($action == "toggle_moodle") {
        $enabled = isset($_POST["enabled"]) && $_POST["enabled"] === "1";
        $message = isset($_POST["message"]) && is_string($_POST["message"]) ? $_POST["message"] : null;
        $result = SiteManager::setMoodleEnabled($site, $enabled, $message);
        $_SESSION["flash"] = $result["message"] ?? t("details.action_done");
        redirect_to("/details.php?domain=" . urlencode($domain));
    }

    if ($action === "configure_cron") {
        $interval = $_POST["cron_interval"] ?? null;
        if (!is_string($interval) || !in_array($interval, array_map("strval", CronSchedule::INTERVALS), true)
            || empty($site["installation_complete"]) || CronSchedule::read($domain) === null) {
            $_SESSION["flash"] = t("cron_schedule.invalid");
        } else {
            try {
                $job = JobManager::createCronScheduleJob($domain, (int) $interval);
                $_SESSION["flash"] = t("cron_schedule.queued", ["id" => $job["id"]]);
            } catch (Throwable $e) {
                $_SESSION["flash"] = t("cron_schedule.queue_failed");
            }
        }
        redirect_to("/details.php?domain=" . urlencode($domain));
    }

    if ($action == "refresh_resources") {
        $job = JobManager::createResourceUsageJob($site);
        $_SESSION["flash"] = t("resources.queued", ["id" => $job["id"]]);
        redirect_to("/details.php?domain=" . urlencode($domain));
    }

    // Compatibility with the previous debug form/action names.
    if ($action == "enable_debug" || $action == "disable_debug") {
        $result = SiteManager::setDebugMode($site, $action == "enable_debug");
        $_SESSION["flash"] = $result["message"] ?? t("details.action_done");
        redirect_to("/details.php?domain=" . urlencode($domain));
    }
}

$config += $site["moodle_config"] ?? [];
$diagnostics = $site["diagnostics"] ?? [];
$stats = $site["database_stats"] ?? ["connected" => false, "items" => [], "error" => ""];
$featureflags = $diagnostics["feature_flags"] ?? [];
$resources = ResourceUsageManager::snapshot($domain);
$resourcejob = JobManager::activeJob("resource_usage", $domain);
$site["course_identity"] = SiteManager::courseIdentity($site);
$flash = flash_message();

render_header($site["course_identity"]["fullname"]);
echo render_app_template(
    "page/details",
    details_page_context($site, $config, $diagnostics, $stats, $featureflags, $resources, $resourcejob, $flash)
);
render_footer();

/**
 * Function details_page_context
 *
 * @param array $site
 * @param array $config
 * @param array $diagnostics
 * @param array $stats
 * @param array $featureflags
 * @param array $resources
 * @param array|null $resourcejob
 * @param string|null $flash
 * @return array
 * @throws \Random\RandomException
 */
function details_page_context(
    array $site,
    array $config,
    array $diagnostics,
    array $stats,
    array $featureflags,
    array $resources,
    ?array $resourcejob,
    ?string $flash
): array {
    $statsconnected = !empty($stats["connected"]);
    $statsitems = is_array($stats["items"] ?? null) ? $stats["items"] : [];

    $domain = $site["domain"] ?? "";
    $siteidentity = is_array($site["course_identity"] ?? null) ? $site["course_identity"] : [];
    $appsettings = AppManager::getSettings($site);
    $appfiles = AppManager::buildFiles($domain);
    $wwwroot = "";
    if (!empty($config["wwwroot"])) {
        $wwwroot = $config["wwwroot"];
    }
    $cron = CronSchedule::read($domain);
    $cronjob = null;
    foreach (JobManager::all() as $job) {
        if (($job["type"] ?? "") === "cron_schedule" && ($job["domain"] ?? "") === $domain) {
            $cronjob = $job;
            break;
        }
    }
    $cronpending = in_array($cronjob["status"] ?? "", ["pending", "running"], true);
    $cronoptions = [];
    foreach (CronSchedule::INTERVALS as $interval) {
        $cronoptions[] = [
            "value" => $interval,
            "label" => $interval < 60
                ? t("cron_schedule.minutes", ["count" => $interval])
                : ($interval === 60 ? t("cron_schedule.minutes", ["count" => 60])
                    : t("cron_schedule.hours", ["count" => intdiv($interval, 60)])),
            "selected" => ($cron["interval"] ?? null) === $interval,
        ];
    }

    return [
        "domain" => $domain,
        "has_site_identity" => !empty($siteidentity["available"]),
        "site_fullname" => $siteidentity["fullname"] ?? "",
        "site_shortname" => $siteidentity["shortname"] ?? "",
        "moodle_branch" => $site["moodle_branch"] ?? "",
        "moodle_status_badge" => status_badge((string) ($site["status"] ?? "active")),
        "moodle_is_enabled" => !empty($site["moodle_enabled"]),
        "moodle_is_disabled" => empty($site["moodle_enabled"]),
        "moodle_disabled_message" => $site["moodle_disabled_message"] ?? "",
        "moodle_status_csrf_token" => csrf_token(),
        "url" => $site["url"] ?? "",
        "sso_url" => $site["sso_url"] ?? "",
        "moodle_users_url" => "/moodle_users.php?domain=" . rawurlencode($domain),
        "moodle_courses_url" => "/moodle_courses.php?domain=" . rawurlencode($domain),
        "app_exist" => file_exists("../app-MoodleMobile-V2/config.xml"),
        "app_manage_url" => "/app_manager.php?domain=" . urlencode($domain),
        "app_preview_url" => "/app-preview/preview.php?package_name=" . urlencode($appsettings["package_name"]) .
            "&wwwroot=" . urlencode($wwwroot) .
            "&domain=" . urlencode($domain),
        "app_package_uid" => $appsettings["package_uid"] ?? "",
        "app_package_name" => $appsettings["package_name"] ?? "",
        "app_has_files" => !empty($appfiles),
        "app_files" => $appfiles,
        "has_flash" => $flash != null && $flash != "",
        "flash" => $flash,
        "stats_warning" => !$statsconnected,
        "stats_error" => $stats["error"] ?? t("details.unknown_error"),
        "csrf_token" => csrf_token(),
        "stat_boxes" => [
            [
                "card_class" => "is-users",
                "icon" => "icon-users",
                "label" => t("details.users"),
                "value" => $statsconnected ? details_format_count($statsitems["users"] ?? 0) : "-",
                "description" => t("details.users_description"),
            ],
            [
                "card_class" => "is-sites",
                "icon" => "icon-layers",
                "label" => t("details.courses"),
                "value" => $statsconnected ? details_format_count($statsitems["courses"] ?? 0) : "-",
                "description" => t("details.courses_description"),
            ],
            [
                "card_class" => "is-active",
                "icon" => "icon-activity",
                "label" => t("details.enrolments"),
                "value" => $statsconnected ? details_format_count($statsitems["enrolments"] ?? 0) : "-",
                "description" => t("details.enrolments_description"),
            ],
            [
                "card_class" => "is-online",
                "icon" => "icon-check",
                "label" => t("details.active_enrolments"),
                "value" => $statsconnected ? details_format_count($statsitems["active_enrolments"] ?? 0) : "-",
                "description" => t("details.active_enrolments_description"),
            ],
        ],
        "diagnostic_rows" => [
            details_diagnostic_row("NGINX", $diagnostics["nginx"] ?? []),
            details_diagnostic_row("HTTPD / Apache", $diagnostics["httpd"] ?? []),
            details_diagnostic_row("DNS", $diagnostics["dns"] ?? []),
            details_diagnostic_row("SSL", $diagnostics["ssl"] ?? []),
        ],
        "feature_flags" => details_feature_flags($featureflags),
        "has_feature_flags" => !empty($featureflags),
        "resources" => details_resource_usage($resources, $resourcejob),
        "should_refresh" => $resourcejob !== null || $cronpending,
        "cron_available" => $cron !== null && !empty($site["installation_complete"]),
        "cron_pending" => $cronpending,
        "cron_can_save" => $cron !== null && !empty($site["installation_complete"]) && !$cronpending,
        "cron_options" => $cronoptions,
        "cron_has_job" => $cronjob !== null,
        "cron_job_url" => $cronjob === null ? "" : "/jobs.php?job=" . rawurlencode($cronjob["id"]),
        "cron_job_badge" => $cronjob === null ? "" : status_badge($cronjob["status"]),
        "file_rows" => [
            details_info_row("Base", $site["base_dir"] ?? ""),
            details_info_row("Moodle", $site["moodle_dir"] ?? ""),
            details_info_row("Webroot", $site["webroot"] ?? ""),
            details_info_row("Moodledata", $site["dataroot"] ?? ""),
            details_info_row("config.php", $site["config_file"] ?? ""),
        ],
        "config_rows" => [
            details_info_row("wwwroot", $config["wwwroot"] ?? ""),
            details_info_row("dbtype", $config["dbtype"] ?? ""),
            details_info_row("dbhost", $config["dbhost"] ?? ""),
            details_info_row("dbname", $config["dbname"] ?? ""),
            details_info_row("dbuser", $config["dbuser"] ?? ""),
            details_info_row("prefix", $config["prefix"] ?? "mdl_"),
            details_info_row("dbcollation", $config["dbcollation"] ?? ""),
            details_info_row("sslproxy", $config["sslproxy"] ?? "", false),
        ],
    ];
}

/**
 * Builds the resource usage section.
 *
 * @param array $snapshot
 * @param array|null $activejob
 * @return array
 */
function details_resource_usage(array $snapshot, ?array $activejob): array {
    $hassnapshot = !empty($snapshot["collected_at"]);
    $collectedat = "";
    if ($hassnapshot) {
        $timestamp = strtotime((string) $snapshot["collected_at"]);
        $collectedat = $timestamp ? date("d/m/Y H:i:s", $timestamp) : (string) $snapshot["collected_at"];
    }

    $items = [
        [
            "card_class" => "is-storage",
            "icon" => "icon-storage",
            "label" => t("resources.moodle_code"),
            "value" => ResourceUsageManager::formatBytes((int) ($snapshot["moodle_code_bytes"] ?? 0)),
        ],
        [
            "card_class" => "is-memory",
            "icon" => "icon-layers",
            "label" => t("resources.moodledata"),
            "value" => ResourceUsageManager::formatBytes((int) ($snapshot["moodledata_bytes"] ?? 0)),
        ],
        [
            "card_class" => "is-load",
            "icon" => "icon-database",
            "label" => t("resources.database"),
            "value" => ResourceUsageManager::formatBytes((int) ($snapshot["database_bytes"] ?? 0)),
        ],
        [
            "card_class" => "is-environment",
            "icon" => "icon-check",
            "label" => t("resources.site_total"),
            "value" => ResourceUsageManager::formatBytes((int) ($snapshot["total_bytes"] ?? 0)),
        ],
    ];

    return [
        "has_snapshot" => $hassnapshot,
        "has_active_job" => $activejob !== null,
        "active_job_id" => $activejob["id"] ?? "",
        "active_job_url" => !empty($activejob["id"]) ? "/jobs.php?job=" . rawurlencode($activejob["id"]) : "",
        "is_stale" => $hassnapshot && ResourceUsageManager::isStale($snapshot),
        "collected_at" => $collectedat,
        "duration" => number_format(
            (float) ($snapshot["duration_seconds"] ?? 0), 2, t("decimal_separator"), t("thousands_separator")
        ),
        "items" => $items,
        "server_percent" => (string) ($snapshot["filesystem_used_percent"] ?? 0),
        "server_percent_style" => "width: " . min(100, max(0, (float) ($snapshot["filesystem_used_percent"] ?? 0))) . "%",
        "database_tables" => (int) ($snapshot["database_tables"] ?? 0),
        "has_database_error" => !empty($snapshot["database_error"]),
        "database_error" => $snapshot["database_error"] ?? "",
        "csrf_token" => csrf_token(),
    ];
}

/**
 * Function details_info_row
 *
 * @param string $label
 * @param mixed $value
 * @param bool $code
 * @return array
 */
function details_info_row(string $label, mixed $value, bool $code = true): array {
    return [
        "label" => $label,
        "value" => details_value($value),
        "is_code" => $code,
        "is_plain" => !$code,
    ];
}

/**
 * Function details_diagnostic_row
 *
 * @param string $label
 * @param array $item
 * @return array
 */
function details_diagnostic_row(string $label, array $item): array {
    $resolvedips = !empty($item["resolved_ips"]) && is_array($item["resolved_ips"])
        ? implode(", ", $item["resolved_ips"])
        : "";
    $serverips = !empty($item["server_ips"]) && is_array($item["server_ips"])
        ? implode(", ", $item["server_ips"])
        : "";

    return [
        "label" => $label,
        "badge_html" => status_badge(($item["status"] ?? "muted"), ($item["label"] ?? "-")),
        "message" => $item["message"] ?? "",
        "has_path" => !empty($item["path"]),
        "path" => $item["path"] ?? "",
        "has_resolved_ips" => $resolvedips != "",
        "resolved_ips" => $resolvedips,
        "has_server_ips" => $serverips != "",
        "server_ips" => $serverips,
        "has_valid_to" => !empty($item["valid_to"]),
        "valid_to" => $item["valid_to"] ?? "",
        "has_issuer" => !empty($item["issuer"]),
        "issuer" => $item["issuer"] ?? "",
    ];
}

/**
 * Function details_feature_flags
 *
 * @param array $featureflags
 * @return array
 * @throws \Random\RandomException
 */
function details_feature_flags(array $featureflags): array {
    $items = [];

    foreach ($featureflags as $flag => $item) {
        if (!is_array($item)) {
            continue;
        }

        $enabled = !empty($item["enabled"]);
        $buttonclass = $enabled ? "button secondary" : (!empty($item["dangerous"]) ? "button warning" : "button");
        $buttonlabel = $enabled ? t("actions.disable") : t("actions.enable");

        $items[] = [
            "flag" => $flag,
            "label" => $item["label"] ?? $flag,
            "control_class" => "flag-control {$item["class"]}",
            "status_badge_html" => status_badge(($item["status"] ?? "muted"), ($item["status_label"] ?? "-")),
            "description" => $item["description"] ?? "",
            "has_path" => !empty($item["path"]),
            "path" => $item["path"] ?? "",
            "value" => $item["value"] ?? "",
            "enabled_value" => $enabled ? "0" : "1",
            "button_class" => $buttonclass,
            "button_label" => $buttonlabel,
            "csrf_token" => csrf_token(),
        ];
    }

    return $items;
}

/**
 * Function details_value
 *
 * @param mixed $value
 * @return string
 */
function details_value(mixed $value): string {
    if (is_bool($value)) {
        return $value ? t("details.yes") : t("details.no");
    }
    if ($value == null || $value == "") {
        return "-";
    }
    return $value;
}

/**
 * Function details_format_count
 *
 * @param mixed $value
 * @return string
 */
function details_format_count(mixed $value): string {
    return number_format($value, 0, t("decimal_separator"), t("thousands_separator"));
}
