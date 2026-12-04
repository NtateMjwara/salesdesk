<?php
/**
 * SalesDesk — what the database has, remembered (Dec 2026 speed audit, finding 11).
 *
 * Every feature checks that its migration has run before using its tables ("schema-readiness guards", CLAUDE.md:
 * sdBillingReady(), sdVipReady() …). Each check used to ask information_schema on every request: 2–7 queries a page,
 * and information_schema is one of the slower things to ask on shared hosting. Now one query reads every table and
 * column of this database, and the answer is kept for 10 minutes (sdCache(): APCu, or a file).
 *
 *   sdSchemaHas('cars', 'network_exclusive')        → the column exists
 *   sdSchemaHas('cron_runs')                        → the table exists
 *   sdSchemaHasTables('credit_accounts', 'credit_holds')
 *   sdSchemaColumnType('organization_members', 'status') → "enum('active','invited',…)"
 *
 * Running a migration (Admin → Database updates, the Database tool) clears it at once, so a feature switches on the
 * moment its migration has run. A change made outside the app (phpMyAdmin) shows within 10 minutes.
 */

declare(strict_types=1);

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/cache.php';

const SD_SCHEMA_TTL = 600;

function sdSchemaCacheKey(): string
{
    return 'schema_map_' . (defined('DB_NAME') ? DB_NAME : 'db');
}

/**
 * table => [column => column type for enum/set columns, '' for the rest]. Empty when the database can't be read
 * (nothing is remembered then, so the next request asks again).
 *
 * @return array<string, array<string, string>>
 */
function sdSchemaMap(): array
{
    static $map = null;
    if ($map !== null) {
        return $map;
    }
    try {
        $map = sdCache(sdSchemaCacheKey(), SD_SCHEMA_TTL, static function (): array {
            $out = [];
            $rows = Database::getInstance()->query("
                SELECT TABLE_NAME, COLUMN_NAME, DATA_TYPE, COLUMN_TYPE
                FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE()
            ")->fetchAll(PDO::FETCH_NUM);
            foreach ($rows as [$table, $column, $type, $full]) {
                $out[(string) $table][(string) $column] = in_array(strtolower((string) $type), ['enum', 'set'], true) ? (string) $full : '';
            }
            if (!$out) {
                throw new RuntimeException('information_schema returned no columns');   // never remember an empty map
            }
            return $out;
        });
    } catch (Throwable $e) {
        error_log('[SalesDesk schema] ' . $e->getMessage());
        $map = [];
    }
    return $map;
}

/** The table exists and has every column named. */
function sdSchemaHas(string $table, string ...$columns): bool
{
    $map = sdSchemaMap();
    if (!isset($map[$table])) {
        return false;
    }
    foreach ($columns as $c) {
        if (!array_key_exists($c, $map[$table])) {
            return false;
        }
    }
    return true;
}

/** Every table named exists. */
function sdSchemaHasTables(string ...$tables): bool
{
    $map = sdSchemaMap();
    foreach ($tables as $t) {
        if (!isset($map[$t])) {
            return false;
        }
    }
    return true;
}

/** An enum or set column's full type, e.g. "enum('active','invited')"; null for other columns or when missing. */
function sdSchemaColumnType(string $table, string $column): ?string
{
    $type = sdSchemaMap()[$table][$column] ?? null;
    return $type === null || $type === '' ? null : $type;
}

/** Forget the remembered schema: call after anything that changes tables or columns (migrations, the Database tool). */
function sdSchemaForget(): void
{
    sdCacheForget(sdSchemaCacheKey());
}
