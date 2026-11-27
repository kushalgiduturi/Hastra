<?php
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) { http_response_code(404); exit(); }

// Schema facts ("does table X / column Y exist yet?") are checked on almost
// every request, because features create their tables on first use and stay
// dark until a migration has run. Each check is an information_schema query,
// which on a managed database (TiDB Cloud) is one of the slower round trips a
// page makes.
//
// The answer only ever changes from "no" to "yes": migrations add tables and
// columns, nothing removes them. So a "yes" is remembered across requests in
// APCu (shared by all Apache workers in the container, cleared when it
// restarts) for an hour, and within the request in a static array when APCu
// is not installed (local XAMPP). A "no" is never cached across requests, so
// a table created a moment later is picked up on the next request.
//
// $refresh = true always re-probes; callers use it right after a migration.
if (!function_exists('astra_schema_fact')) {
function astra_schema_fact(string $key, callable $probe, bool $refresh = false): bool {
    static $known = [];
    $scope = (defined('DB_HOST') ? DB_HOST : '') . '/' . (defined('DB_NAME') ? DB_NAME : '');
    $ckey  = 'hastra_schema:' . $scope . ':' . $key;
    $apcu  = function_exists('apcu_enabled') && apcu_enabled();

    if (!$refresh) {
        if (isset($known[$ckey])) return true;
        if ($apcu && apcu_fetch($ckey) === true) { $known[$ckey] = true; return true; }
    }
    $yes = (bool) $probe();
    if ($yes) {
        $known[$ckey] = true;
        if ($apcu) apcu_store($ckey, true, 3600);
    } else {
        unset($known[$ckey]);
    }
    return $yes;
}
}
