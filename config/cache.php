<?php
/**
 * Lightweight two-tier cache: in-request static memory (L1) + APCu (L2).
 * Gracefully degrades to L1-only when APCu is unavailable (e.g., PHP CLI).
 * 100% PHP 7.4 compatible.
 */

if (!defined('WIPIC_CACHE_LOADED')) {
    define('WIPIC_CACHE_LOADED', true);
}

/**
 * In-request L1 cache storage.
 * @return array
 */
function &_cacheL1Store(): array
{
    static $store = [];
    return $store;
}

/**
 * Whether APCu is available and enabled in the current SAPI.
 */
function cacheApcuAvailable(): bool
{
    static $available = null;
    if ($available === null) {
        $available = function_exists('apcu_fetch')
            && function_exists('apcu_store')
            && function_exists('apcu_enabled')
            && apcu_enabled();
    }
    return $available;
}

/**
 * Namespace prefix bound to DB_PATH to prevent cross-DB/cross-site collisions.
 */
function cachePrefix(): string
{
    $dbPath = defined('DB_PATH') ? DB_PATH : (__DIR__ . '/../data/images.db');
    return 'wipic:' . substr(md5($dbPath), 0, 8) . ':';
}

/**
 * Get value from cache.
 * Sets $found = true on hit, false on miss.
 *
 * @param string $key
 * @param bool   $found
 * @return mixed
 */
function cacheGet(string $key, &$found = false)
{
    $fullKey = cachePrefix() . $key;
    $l1 = &_cacheL1Store();

    if (array_key_exists($fullKey, $l1)) {
        $found = true;
        return $l1[$fullKey];
    }

    if (cacheApcuAvailable()) {
        $ok = false;
        $val = apcu_fetch($fullKey, $ok);
        if ($ok) {
            $l1[$fullKey] = $val;
            $found = true;
            return $val;
        }
    }

    $found = false;
    return null;
}

/**
 * Store value in L1 + APCu (L2).
 *
 * @param string $key
 * @param mixed  $value
 * @param int    $ttl Seconds (0 = no expiry)
 */
function cacheSet(string $key, $value, int $ttl = 60): bool
{
    $fullKey = cachePrefix() . $key;
    $l1 = &_cacheL1Store();
    $l1[$fullKey] = $value;

    if (cacheApcuAvailable()) {
        return (bool)@apcu_store($fullKey, $value, $ttl);
    }

    return true;
}

/**
 * Delete key from L1 + APCu (L2).
 */
function cacheDelete(string $key): void
{
    $fullKey = cachePrefix() . $key;
    $l1 = &_cacheL1Store();
    unset($l1[$fullKey]);

    if (cacheApcuAvailable()) {
        @apcu_delete($fullKey);
    }
}

/**
 * Clear in-request L1 cache (useful for CLI tests or after DB reset).
 */
function cacheClearRequest(): void
{
    $l1 = &_cacheL1Store();
    $l1 = [];
}

/**
 * Fetch cached value or compute via $loader and store.
 *
 * @param string   $key
 * @param int      $ttl
 * @param callable $loader
 * @return mixed
 */
function cacheRemember(string $key, int $ttl, callable $loader)
{
    $found = false;
    $val = cacheGet($key, $found);
    if ($found) {
        return $val;
    }

    $val = $loader();
    cacheSet($key, $val, $ttl);
    return $val;
}

/**
 * Get current monotonic version number for a cache namespace.
 */
function cacheGetVersion(string $namespace): int
{
    $verKey = 'ver:' . $namespace;
    $found = false;
    $ver = cacheGet($verKey, $found);
    if ($found && is_int($ver) && $ver > 0) {
        return $ver;
    }

    $initial = 1;
    cacheSet($verKey, $initial, 0);
    return $initial;
}

/**
 * Atomically bump a cache namespace version to invalidate all derived keys.
 */
function cacheBumpVersion(string $namespace): int
{
    $verKey = 'ver:' . $namespace;
    $fullKey = cachePrefix() . $verKey;
    $l1 = &_cacheL1Store();

    if (cacheApcuAvailable()) {
        $ok = false;
        $next = apcu_inc($fullKey, 1, $ok);
        if ($ok && is_int($next)) {
            $l1[$fullKey] = $next;
            return $next;
        }
        $next = isset($l1[$fullKey]) ? ((int)$l1[$fullKey] + 1) : 2;
        @apcu_store($fullKey, $next, 0);
        $l1[$fullKey] = $next;
        return $next;
    }

    $next = isset($l1[$fullKey]) ? ((int)$l1[$fullKey] + 1) : 2;
    $l1[$fullKey] = $next;
    return $next;
}
