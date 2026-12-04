<?php
/**
 * db_manager.php — Lightweight database manager.
 * Place in the same directory as config.php (or adjust the require path).
 * IMPORTANT: Protect this file in production (IP restriction, .htaccess, or delete after use).
 */

require_once '../../includes/config.php';

// ─── ACCESS CONTROL (0014) ───────────────────────────────────────────────────
// This page had NO access check: anyone who found /app/admin/database could
// read, edit or drop tables. It also called session_start() before
// includes/session.php, so the SD_SESS login cookie was never read.
// Now: superadmins only, behind a fresh step-up code, and every change is
// refused unless the request comes from this site (the tool uses plain GET
// links for delete / drop / truncate, which a malicious page could trigger).
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/superadmin.php';
require_once '../../includes/assets.php';   // sdAsset(): the tool's CSS/JS are files since the strict CSP (Dec 2026)

applyCachePolicy('auth');
requireSuperadmin();
sdRequireStepUp('/app/admin/database', 'Confirm it’s you to open the database tool.');

$sdDbMutating = ['ajax_save_cell', 'delete_row', 'do_insert', 'do_add_column', 'do_drop_column',
                 'do_modify_column', 'do_drop_table', 'do_truncate', 'do_create_table', 'run_sql'];
if (in_array($_GET['action'] ?? '', $sdDbMutating, true)) {
    $fetchSite = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? '';
    $refHost   = parse_url($_SERVER['HTTP_REFERER'] ?? '', PHP_URL_HOST);
    $sameSite  = $fetchSite !== ''
        ? $fetchSite === 'same-origin'
        : ($refHost !== null && $refHost === ($_SERVER['HTTP_HOST'] ?? ''));
    if (!$sameSite) {
        http_response_code(403);
        exit('Refused: database changes must be made from the SalesDesk admin panel.');
    }
    writeAuditLog('database.' . $_GET['action'], 'database', 0, null,
        ['table' => $_GET['table'] ?? null], (int) $_SESSION['user_id']);
}


// ─── DATABASE CONNECTION ──────────────────────────────────────────────────────
function getDB(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET;
        $pdo = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    }
    return $pdo;
}

// ─── ROUTING ──────────────────────────────────────────────────────────────────
$action = $_GET['action'] ?? 'tables';
$table  = isset($_GET['table'])  ? preg_replace('/[^a-zA-Z0-9_]/', '', $_GET['table'])  : '';
$msg    = '';
$error  = '';

try {
    $pdo = getDB();
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action !== 'ajax_save_cell') {
        require_once __DIR__ . '/../../includes/schema.php';
        sdSchemaForget();   // tables or columns may change: readiness checks look again (Dec 2026 audit)
    }

    // ── AJAX: inline cell save ──────────────────────────────────────────────
    if ($action === 'ajax_save_cell' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $data = json_decode(file_get_contents('php://input'), true);
        $t    = preg_replace('/[^a-zA-Z0-9_]/', '', $data['table']);
        $col  = preg_replace('/[^a-zA-Z0-9_]/', '', $data['col']);
        $pkCol= preg_replace('/[^a-zA-Z0-9_]/', '', $data['pk_col']);
        $val  = $data['value'];
        $pk   = $data['pk_val'];
        $stmt = $pdo->prepare("UPDATE `$t` SET `$col` = ? WHERE `$pkCol` = ?");
        $stmt->execute([$val, $pk]);
        echo json_encode(['ok' => true, 'affected' => $stmt->rowCount()]);
        exit;
    }

    // ── DELETE ROW ──────────────────────────────────────────────────────────
    if ($action === 'delete_row' && $table && isset($_GET['pk_col'], $_GET['pk_val'])) {
        $pkCol = preg_replace('/[^a-zA-Z0-9_]/', '', $_GET['pk_col']);
        $stmt  = $pdo->prepare("DELETE FROM `$table` WHERE `$pkCol` = ?");
        $stmt->execute([$_GET['pk_val']]);
        $msg = "Row deleted successfully.";
        $action = 'browse';
    }

    // ── INSERT ROW ──────────────────────────────────────────────────────────
    if ($action === 'do_insert' && $table && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $cols = array_map(fn($c) => preg_replace('/[^a-zA-Z0-9_]/', '', $c), array_keys($_POST['cols']));
        $vals = array_values($_POST['cols']);
        $placeholders = implode(',', array_fill(0, count($cols), '?'));
        $colList = implode(',', array_map(fn($c) => "`$c`", $cols));
        $pdo->prepare("INSERT INTO `$table` ($colList) VALUES ($placeholders)")->execute($vals);
        $msg = "Row inserted successfully.";
        $action = 'browse';
    }

    // ── ALTER: ADD COLUMN ────────────────────────────────────────────────────
    if ($action === 'do_add_column' && $table && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $col      = preg_replace('/[^a-zA-Z0-9_]/', '', $_POST['col_name']);
        $type     = $_POST['col_type'];
        $null     = isset($_POST['col_null']) ? 'NULL' : 'NOT NULL';
        $default  = $_POST['col_default'] !== '' ? "DEFAULT '" . addslashes($_POST['col_default']) . "'" : '';
        $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$col` $type $null $default");
        $msg = "Column '$col' added.";
        $action = 'structure';
    }

    // ── ALTER: DROP COLUMN ───────────────────────────────────────────────────
    if ($action === 'do_drop_column' && $table && isset($_GET['col'])) {
        $col = preg_replace('/[^a-zA-Z0-9_]/', '', $_GET['col']);
        $pdo->exec("ALTER TABLE `$table` DROP COLUMN `$col`");
        $msg = "Column '$col' dropped.";
        $action = 'structure';
    }

    // ── ALTER: MODIFY COLUMN ─────────────────────────────────────────────────
    if ($action === 'do_modify_column' && $table && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $oldCol  = preg_replace('/[^a-zA-Z0-9_]/', '', $_POST['old_col']);
        $newCol  = preg_replace('/[^a-zA-Z0-9_]/', '', $_POST['new_col']);
        $type    = $_POST['col_type'];
        $null    = isset($_POST['col_null']) ? 'NULL' : 'NOT NULL';
        $default = $_POST['col_default'] !== '' ? "DEFAULT '" . addslashes($_POST['col_default']) . "'" : '';
        $pdo->exec("ALTER TABLE `$table` CHANGE `$oldCol` `$newCol` $type $null $default");
        $msg = "Column '$oldCol' modified.";
        $action = 'structure';
    }

    // ── DROP TABLE ──────────────────────────────────────────────────────────
    if ($action === 'do_drop_table' && $table) {
        $pdo->exec("DROP TABLE `$table`");
        $msg = "Table '$table' dropped.";
        $table  = '';
        $action = 'tables';
    }

    // ── TRUNCATE TABLE ──────────────────────────────────────────────────────
    if ($action === 'do_truncate' && $table) {
        $pdo->exec("TRUNCATE TABLE `$table`");
        $msg = "Table '$table' truncated.";
        $action = 'browse';
    }

    // ── CREATE TABLE ────────────────────────────────────────────────────────
    if ($action === 'do_create_table' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $tname = preg_replace('/[^a-zA-Z0-9_]/', '', $_POST['table_name']);
        $cols  = [];
        foreach ($_POST['col_name'] as $i => $cname) {
            $cname = preg_replace('/[^a-zA-Z0-9_]/', '', $cname);
            if (!$cname) continue;
            $type = $_POST['col_type'][$i];
            $pk   = isset($_POST['col_pk'][$i]) ? ' PRIMARY KEY AUTO_INCREMENT' : '';
            $null = isset($_POST['col_null'][$i]) ? 'NULL' : 'NOT NULL';
            $cols[] = "`$cname` $type $null$pk";
        }
        if ($tname && $cols) {
            $pdo->exec("CREATE TABLE `$tname` (" . implode(', ', $cols) . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $msg = "Table '$tname' created.";
        }
        $action = 'tables';
    }

    // ── RUN SQL ──────────────────────────────────────────────────────────────
    $sqlResult = null;
    $sqlError  = null;
    if ($action === 'run_sql' && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['sql'])) {
        $sql = trim($_POST['sql']);
        try {
            if (preg_match('/^\s*(SELECT|SHOW|DESCRIBE|EXPLAIN)/i', $sql)) {
                $stmt = $pdo->query($sql);
                $sqlResult = $stmt->fetchAll();
            } else {
                $affected = $pdo->exec($sql);
                $msg = "Query OK — $affected row(s) affected.";
            }
        } catch (PDOException $e) {
            $sqlError = $e->getMessage();
        }
    }

    // ─── FETCH DATA ────────────────────────────────────────────────────────
    $tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
    $columns = $rows = $primaryKey = [];
    $totalRows = 0;
    $page  = max(1, (int)($_GET['page'] ?? 1));
    $limit = 25;
    $offset= ($page - 1) * $limit;

    if ($table && in_array($table, $tables)) {
        $columns = $pdo->query("SHOW FULL COLUMNS FROM `$table`")->fetchAll();
        // detect primary key
        foreach ($columns as $col) {
            if ($col['Key'] === 'PRI') { $primaryKey = $col['Field']; break; }
        }
        if (in_array($action, ['browse', 'delete_row', 'do_insert', 'do_truncate', 'do_add_column', 'do_drop_column', 'do_modify_column'])) {
            $totalRows = (int)$pdo->query("SELECT COUNT(*) FROM `$table`")->fetchColumn();
            $rows = $pdo->query("SELECT * FROM `$table` LIMIT $limit OFFSET $offset")->fetchAll();
            if (!in_array($action, ['structure', 'insert'])) $action = 'browse';
        }
    }

    // Indexes for structure view
    $indexes = [];
    if ($table && in_array($action, ['structure'])) {
        $indexes = $pdo->query("SHOW INDEX FROM `$table`")->fetchAll();
    }

    // DB stats
    $dbStats = $pdo->query("SELECT 
        SUM(TABLE_ROWS) as total_rows,
        SUM(DATA_LENGTH + INDEX_LENGTH) as total_size
        FROM information_schema.TABLES 
        WHERE TABLE_SCHEMA = DATABASE()")->fetch();

} catch (PDOException $e) {
    $error = $e->getMessage();
}

// ─── HELPERS ──────────────────────────────────────────────────────────────────
function u(array $params): string {
    $base = array_filter($_GET, fn($k) => !in_array($k, array_keys($params)), ARRAY_FILTER_USE_KEY);
    return '?' . http_build_query(array_merge($base, $params));
}
function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function fmtBytes($b): string {
    if ($b >= 1073741824) return round($b/1073741824,2).' GB';
    if ($b >= 1048576)    return round($b/1048576,2).' MB';
    if ($b >= 1024)       return round($b/1024,2).' KB';
    return $b.' B';
}

// ─── RENDER ───────────────────────────────────────────────────────────────────
renderPage($action, $table, $tables, $columns, $rows, $primaryKey, $indexes, $totalRows, $page, $limit, $msg, $error, $sqlResult, $sqlError, $dbStats ?? []);

// ═════════════════════════════════════════════════════════════════════════════
// RENDER FUNCTIONS
// ═════════════════════════════════════════════════════════════════════════════

function renderLogin(?string $error): void { ?>
<!DOCTYPE html><html lang="en"><head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>DB Manager — Login</title>
<link rel="stylesheet" href="<?= sdAsset('/assets/css/fonts-app.css') ?>">
<link rel="stylesheet" href="<?= sdAsset('/assets/css/admin-database-login.css') ?>">
</head><body class="dbm-login">
<div class="card">
  <div class="logo">// DB_MANAGER</div>
  <h1><?= h(DB_NAME) ?></h1>
  <p>Enter the manager password to continue.</p>
  <form method="POST">
    <label>Password</label>
    <input type="password" name="dbm_password" autofocus>
    <button class="btn" type="submit">Authenticate →</button>
    <?php if ($error): ?><div class="err">⚠ <?= h($error) ?></div><?php endif; ?>
  </form>
</div>
</body></html>
<?php }

// ─────────────────────────────────────────────────────────────────────────────

function renderPage(string $action, string $table, array $tables, array $columns, array $rows, $primaryKey, array $indexes, int $totalRows, int $page, int $limit, string $msg, string $error, $sqlResult, $sqlError, array $dbStats): void {
$totalPages = $limit > 0 && $totalRows > 0 ? ceil($totalRows / $limit) : 1;
?>
<!DOCTYPE html><html lang="en"><head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>DB Manager — <?= h(DB_NAME) ?></title>
<link rel="stylesheet" href="<?= sdAsset('/assets/css/fonts-app.css') ?>">
<link rel="stylesheet" href="<?= sdAsset('/assets/css/admin-database.css') ?>">
<script src="<?= sdAsset('/assets/js/admin-database.js') ?>" defer></script>
</head>
<body>

<!-- ── SIDEBAR ──────────────────────────────────────────────── -->
<nav id="sidebar">
  <div class="sidebar-header">
    <div class="sidebar-logo">// db_manager</div>
    <div class="sidebar-db"><?= h(DB_NAME) ?></div>
    <div class="sidebar-meta"><?= h(DB_HOST) ?> · <?= count($tables) ?> tables · <?= fmtBytes((int)($dbStats['total_size'] ?? 0)) ?></div>
  </div>
  <div class="sidebar-actions">
    <a href="<?= u(['action'=>'tables','table'=>'']) ?>">Overview</a>
    <a href="<?= u(['action'=>'run_sql','table'=>'']) ?>">SQL</a>
    <a href="<?= u(['action'=>'create_table','table'=>'']) ?>">+ Table</a>
  </div>
  <div class="sidebar-search">
    <input type="text" id="tbl-search" placeholder="Search tables…">
  </div>
  <div id="table-list">
    <?php foreach ($tables as $t): ?>
    <a class="table-item <?= $t===$table?'active':'' ?>" href="<?= u(['table'=>$t,'action'=>'browse','page'=>1]) ?>"><?= h($t) ?></a>
    <?php endforeach; ?>
  </div>
  <div class="sidebar-footer">
    <span><?= h(DB_USER) ?>@<?= h(DB_HOST) ?></span>
    <a href="?logout=1">Sign out</a>
  </div>
</nav>

<!-- ── MAIN ─────────────────────────────────────────────────── -->
<div id="main">
  <!-- Topbar -->
  <div class="topbar">
    <div class="topbar-path">
      <span><?= h(DB_NAME) ?></span>
      <?php if ($table): ?> / <span><?= h($table) ?></span><?php endif; ?>
    </div>
    <?php if ($table): ?>
    <div class="tab-nav">
      <a class="<?= $action==='browse'?'active':'' ?>" href="<?= u(['action'=>'browse','page'=>1]) ?>">Browse</a>
      <a class="<?= $action==='structure'?'active':'' ?>" href="<?= u(['action'=>'structure']) ?>">Structure</a>
      <a class="<?= $action==='insert'?'active':'' ?>" href="<?= u(['action'=>'insert']) ?>">Insert</a>
      <a class="<?= $action==='run_sql'?'active':'' ?>" href="<?= u(['action'=>'run_sql','sql_table'=>$table]) ?>">SQL</a>
    </div>
    <?php endif; ?>
  </div>

  <!-- Content -->
  <div class="content">
    <?php if ($msg): ?><div class="alert alert-success">✓ <?= h($msg) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert alert-error">✗ <?= h($error) ?></div><?php endif; ?>

    <?php
    // ── Dispatch views
    if ($action === 'tables') renderOverview($tables, $dbStats, getDB());   // fix Dec 2026: $pdo isn't in this function's scope (the overview crashed)
    elseif ($action === 'browse' && $table) renderBrowse($table, $columns, $rows, $primaryKey, $totalRows, $page, $totalPages, $limit);
    elseif ($action === 'structure' && $table) renderStructure($table, $columns, $indexes);
    elseif ($action === 'insert' && $table) renderInsert($table, $columns);
    elseif ($action === 'run_sql') renderSQL($sqlResult, $sqlError, $table);
    elseif ($action === 'create_table') renderCreateTable();
    else renderOverview($tables, $dbStats, getDB());   // fix Dec 2026: $pdo isn't in this function's scope (the overview crashed)
    ?>
  </div>
</div>

<!-- ── MODALS ── -->
<div class="modal-bg" id="modal-confirm">
  <div class="modal">
    <h3 id="modal-title">Confirm Action</h3>
    <p id="modal-body" class="dbm-modal-body"></p>
    <div class="modal-actions">
      <button class="btn btn-secondary" type="button" data-close-modal="modal-confirm">Cancel</button>
      <a id="modal-confirm-btn" class="btn btn-danger">Confirm</a>
    </div>
  </div>
</div>

<div class="modal-bg" id="modal-modify">
  <div class="modal">
    <h3>Modify Column</h3>
    <form method="POST" action="<?= u(['action'=>'do_modify_column']) ?>">
      <input type="hidden" name="old_col" id="mod_old_col">
      <div class="form-grid">
        <div class="form-group"><label>Column Name</label><input name="new_col" id="mod_new_col" required></div>
        <div class="form-group"><label>Type</label>
          <select name="col_type" id="mod_col_type"><?= columnTypeOptions() ?></select>
        </div>
        <div class="form-group"><label>Default</label><input name="col_default" id="mod_col_default"></div>
      </div>
      <div class="checkbox-row"><input type="checkbox" name="col_null" id="mod_col_null"><label for="mod_col_null">Allow NULL</label></div>
      <div class="modal-actions">
        <button type="button" class="btn btn-secondary" data-close-modal="modal-modify">Cancel</button>
        <button type="submit" class="btn btn-primary">Save Changes</button>
      </div>
    </form>
  </div>
</div>

</body></html>
<?php }

// ─────────────────────────────────────────────────────────────────────────────

function renderOverview(array $tables, array $dbStats, PDO $pdo): void {
    $tableStats = $pdo->query("SELECT TABLE_NAME, TABLE_ROWS, DATA_LENGTH+INDEX_LENGTH as size, ENGINE, TABLE_COLLATION
        FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME")->fetchAll();
    ?>
    <div class="section-title">Database Overview</div>
    <div class="stats-grid">
      <div class="stat-card"><div class="stat-label">Tables</div><div class="stat-value"><?= count($tables) ?></div></div>
      <div class="stat-card"><div class="stat-label">Total Rows (est.)</div><div class="stat-value"><?= number_format((int)($dbStats['total_rows']??0)) ?></div></div>
      <div class="stat-card"><div class="stat-label">Database Size</div><div class="stat-value"><?= fmtBytes((int)($dbStats['total_size']??0)) ?></div></div>
      <div class="stat-card"><div class="stat-label">DB Name</div><div class="stat-value dbm-stat-sm"><?= h(DB_NAME) ?></div></div>
    </div>
    <div class="tbl-wrap">
    <table class="data">
      <thead><tr><th>Table</th><th>Rows (est.)</th><th>Size</th><th>Engine</th><th>Collation</th><th>Actions</th></tr></thead>
      <tbody>
      <?php foreach ($tableStats as $ts): ?>
      <tr>
        <td><a href="<?= u(['table'=>$ts['TABLE_NAME'],'action'=>'browse','page'=>1]) ?>" class="dbm-link"><?= h($ts['TABLE_NAME']) ?></a></td>
        <td><?= number_format((int)$ts['TABLE_ROWS']) ?></td>
        <td><?= fmtBytes((int)$ts['size']) ?></td>
        <td><?= h($ts['ENGINE']) ?></td>
        <td><?= h($ts['TABLE_COLLATION']) ?></td>
        <td>
          <div class="actions-col">
            <a class="btn btn-sm btn-secondary" href="<?= u(['table'=>$ts['TABLE_NAME'],'action'=>'structure']) ?>">Structure</a>
            <a class="btn btn-sm btn-secondary" href="<?= u(['table'=>$ts['TABLE_NAME'],'action'=>'insert']) ?>">Insert</a>
            <button class="btn btn-sm btn-danger" type="button" data-confirm-title="Truncate Table" data-confirm-body="Delete all rows from <?= h($ts['TABLE_NAME']) ?>? This cannot be undone." data-confirm-url="<?= u(['action'=>'do_truncate','table'=>$ts['TABLE_NAME']]) ?>">Truncate</button>
            <button class="btn btn-sm btn-danger" type="button" data-confirm-title="Drop Table" data-confirm-body="Permanently drop table <?= h($ts['TABLE_NAME']) ?>?" data-confirm-url="<?= u(['action'=>'do_drop_table','table'=>$ts['TABLE_NAME']]) ?>">Drop</button>
          </div>
        </td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
<?php }

// ─────────────────────────────────────────────────────────────────────────────

function renderBrowse(string $table, array $columns, array $rows, $primaryKey, int $totalRows, int $page, int $totalPages, int $limit): void { ?>
    <div class="dbm-head">
      <div class="section-title dbm-m0">
        <?= h($table) ?> — <span class="dbm-text2"><?= number_format($totalRows) ?> rows</span>
      </div>
      <a class="btn btn-primary btn-sm" href="<?= u(['action'=>'insert']) ?>">+ Insert Row</a>
    </div>
    <div class="tbl-wrap">
    <table class="data">
      <thead><tr>
        <?php if ($primaryKey): ?><th></th><?php endif; ?>
        <?php foreach ($columns as $col): ?><th><?= h($col['Field']) ?></th><?php endforeach; ?>
        <th>Actions</th>
      </tr></thead>
      <tbody>
      <?php foreach ($rows as $row):
        $pkVal = $primaryKey ? $row[$primaryKey] : null;
      ?>
      <tr>
        <?php if ($primaryKey): ?>
        <td><button class="save-row-btn btn btn-sm" type="button" data-save-row data-table="<?= h($table) ?>" data-pk-col="<?= h($primaryKey) ?>" data-pk-val="<?= h($pkVal) ?>">Save</button></td>
        <?php endif; ?>
        <?php foreach ($columns as $col):
          $val = $row[$col['Field']];
          $editable = $primaryKey && $col['Field'] !== $primaryKey ? 'contenteditable="true"' : '';
        ?>
        <td <?= $editable ?> data-col="<?= h($col['Field']) ?>">
          <?php if ($val === null): ?><span class="null-val">NULL</span>
          <?php else: echo h($val); endif; ?>
        </td>
        <?php endforeach; ?>
        <td>
          <?php if ($primaryKey && $pkVal !== null): ?>
          <div class="actions-col">
            <button class="btn btn-sm btn-danger" type="button" data-confirm-title="Delete Row" data-confirm-body="Delete row where <?= h($primaryKey) ?>=<?= h($pkVal) ?>?" data-confirm-url="<?= u(['action'=>'delete_row','pk_col'=>$primaryKey,'pk_val'=>$pkVal]) ?>">Delete</button>
          </div>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
    <?php if ($totalPages > 1): ?>
    <div class="pagination">
      <?php if ($page > 1): ?><a href="<?= u(['page'=>1]) ?>">«</a><a href="<?= u(['page'=>$page-1]) ?>">‹</a><?php endif; ?>
      <?php
      $range = range(max(1,$page-3), min($totalPages,$page+3));
      foreach ($range as $p):
      ?>
        <?php if ($p==$page): ?><span class="current"><?= $p ?></span>
        <?php else: ?><a href="<?= u(['page'=>$p]) ?>"><?= $p ?></a><?php endif; ?>
      <?php endforeach; ?>
      <?php if ($page < $totalPages): ?><a href="<?= u(['page'=>$page+1]) ?>">›</a><a href="<?= u(['page'=>$totalPages]) ?>">»</a><?php endif; ?>
      <span class="info">Page <?= $page ?> of <?= $totalPages ?> · <?= number_format($totalRows) ?> rows</span>
    </div>
    <?php endif; ?>
<?php }

// ─────────────────────────────────────────────────────────────────────────────

function renderStructure(string $table, array $columns, array $indexes): void { ?>
    <div class="dbm-head">
      <div class="section-title dbm-m0">Structure: <?= h($table) ?></div>
    </div>

    <div class="tbl-wrap dbm-mb-lg">
    <table class="data">
      <thead><tr><th>#</th><th>Field</th><th>Type</th><th>Null</th><th>Key</th><th>Default</th><th>Extra</th><th>Actions</th></tr></thead>
      <tbody>
      <?php foreach ($columns as $i => $col): ?>
      <tr>
        <td class="dbm-text3"><?= $i+1 ?></td>
        <td><?= h($col['Field']) ?></td>
        <td><?= h($col['Type']) ?></td>
        <td><?php if($col['Null']==='YES'):?><span class="badge badge-null">YES</span><?php else:?><span class="dbm-text3">NO</span><?php endif;?></td>
        <td>
          <?php if($col['Key']==='PRI') echo '<span class="badge badge-pk">PRI</span>';
          elseif($col['Key']==='UNI') echo '<span class="badge badge-uni">UNI</span>';
          elseif($col['Key']==='MUL') echo '<span class="badge badge-idx">IDX</span>'; ?>
        </td>
        <td><?= h($col['Default'] ?? '') ?></td>
        <td class="dbm-text3 dbm-small"><?= h($col['Extra']) ?></td>
        <td>
          <div class="actions-col">
            <button class="btn btn-sm btn-secondary" type="button" data-modify-col="<?= h($col['Field']) ?>" data-modify-type="<?= h($col['Type']) ?>" data-modify-default="<?= h($col['Default']??'') ?>" data-modify-null="<?= h($col['Null']) ?>">Edit</button>
            <?php if($col['Key']!=='PRI'):?>
            <button class="btn btn-sm btn-danger" type="button" data-confirm-title="Drop Column" data-confirm-body="Drop column &quot;<?= h($col['Field']) ?>&quot; from <?= h($table) ?>?" data-confirm-url="<?= u(['action'=>'do_drop_column','col'=>$col['Field']]) ?>">Drop</button>
            <?php endif;?>
          </div>
        </td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>

    <!-- Add column -->
    <div class="section-title">Add Column</div>
    <form method="POST" action="<?= u(['action'=>'do_add_column']) ?>">
      <div class="form-grid">
        <div class="form-group"><label>Column Name</label><input name="col_name" required></div>
        <div class="form-group"><label>Type</label><select name="col_type"><?= columnTypeOptions() ?></select></div>
        <div class="form-group"><label>Default Value</label><input name="col_default" value=""></div>
      </div>
      <div class="checkbox-row dbm-mb"><input type="checkbox" name="col_null" id="add_null"><label for="add_null">Allow NULL</label></div>
      <button type="submit" class="btn btn-primary">Add Column</button>
    </form>

    <?php if ($indexes): ?>
    <div class="section-title dbm-mt-lg">Indexes</div>
    <div class="tbl-wrap">
    <table class="data">
      <thead><tr><th>Key Name</th><th>Column</th><th>Non-Unique</th><th>Index Type</th></tr></thead>
      <tbody>
      <?php foreach ($indexes as $idx): ?>
      <tr>
        <td><?= h($idx['Key_name']) ?></td>
        <td><?= h($idx['Column_name']) ?></td>
        <td><?= $idx['Non_unique'] ? 'Yes' : '<span class="dbm-accent">No (Unique)</span>' ?></td>
        <td><?= h($idx['Index_type']) ?></td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
    <?php endif; ?>
<?php }

// ─────────────────────────────────────────────────────────────────────────────

function renderInsert(string $table, array $columns): void { ?>
    <div class="section-title">Insert Row into <?= h($table) ?></div>
    <form method="POST" action="<?= u(['action'=>'do_insert']) ?>">
      <div class="form-grid">
      <?php foreach ($columns as $col):
        if ($col['Extra'] === 'auto_increment') continue;
      ?>
        <div class="form-group">
          <label><?= h($col['Field']) ?> <span class="dbm-text3"><?= h($col['Type']) ?></span></label>
          <input name="cols[<?= h($col['Field']) ?>]" placeholder="<?= h($col['Null']==='YES'?'NULL':'') ?>">
        </div>
      <?php endforeach; ?>
      </div>
      <button type="submit" class="btn btn-primary">Insert Row</button>
    </form>
<?php }

// ─────────────────────────────────────────────────────────────────────────────

function renderSQL($result, $sqlError, string $table): void {
    $prefill = $table ? "SELECT * FROM `$table` LIMIT 100;" : "SELECT * FROM `" . DB_NAME . "`.`your_table` LIMIT 100;";
?>
    <div class="section-title">SQL Query</div>
    <form method="POST" action="<?= u(['action'=>'run_sql']) ?>">
      <div class="form-group dbm-mb-sm">
        <textarea name="sql" class="sql-editor form-group"><?= h($_POST['sql'] ?? $prefill) ?></textarea>
      </div>
      <button type="submit" class="btn btn-primary">Run Query ▶</button>
    </form>

    <?php if ($sqlError): ?>
      <div class="alert alert-error dbm-mt">✗ <?= h($sqlError) ?></div>
    <?php elseif (is_array($result) && count($result)): ?>
      <div class="dbm-count"><?= count($result) ?> row(s) returned</div>
      <div class="tbl-wrap">
      <table class="data">
        <thead><tr><?php foreach (array_keys($result[0]) as $k): ?><th><?= h($k) ?></th><?php endforeach; ?></tr></thead>
        <tbody>
        <?php foreach ($result as $row): ?>
          <tr><?php foreach ($row as $v): ?>
            <td><?= $v === null ? '<span class="null-val">NULL</span>' : h($v) ?></td>
          <?php endforeach; ?></tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      </div>
    <?php elseif (is_array($result) && count($result) === 0): ?>
      <div class="alert alert-success dbm-mt">Query returned 0 rows.</div>
    <?php endif; ?>
<?php }

// ─────────────────────────────────────────────────────────────────────────────

function renderCreateTable(): void { ?>
    <div class="section-title">Create New Table</div>
    <form method="POST" action="<?= u(['action'=>'do_create_table']) ?>">
      <div class="form-group dbm-narrow">
        <label>Table Name</label>
        <input name="table_name" required>
      </div>
      <div id="col-rows">
        <?php for ($i=0;$i<3;$i++): ?>
        <div class="col-edit-row">
          <div class="form-group"><label><?= $i===0?'Column Name':'' ?></label><input name="col_name[]" placeholder="column_name" <?= $i===0?'value="id"':'' ?>></div>
          <div class="form-group"><label><?= $i===0?'Type':'' ?></label><select name="col_type[]"><?= columnTypeOptions($i===0?'INT':'VARCHAR(255)') ?></select></div>
          <div class="form-group"><label><?= $i===0?'Nullable':'' ?></label>
            <div class="checkbox-row dbm-mt-check"><input type="checkbox" name="col_null[<?= $i ?>]" <?= $i!==0?'checked':'' ?>><label>NULL</label></div>
          </div>
          <div class="form-group"><label><?= $i===0?'Primary Key':'' ?></label>
            <div class="checkbox-row dbm-mt-check"><input type="checkbox" name="col_pk[<?= $i ?>]" <?= $i===0?'checked':'' ?>><label>PK / AI</label></div>
          </div>
          <div class="form-group"><label><?= $i===0?'&nbsp;':'' ?></label>
            <button type="button" class="btn btn-sm btn-danger dbm-mt0" data-remove-col-row>✕</button>
          </div>
        </div>
        <?php endfor; ?>
      </div>
      <button type="button" class="btn btn-secondary btn-sm dbm-mb-md" data-add-col-row>+ Add Column</button><br>
      <button type="submit" class="btn btn-primary">Create Table</button>
    </form>
<template id="col-row-tpl">
  <div class="col-edit-row">
    <div class="form-group"><input name="col_name[]" placeholder="column_name"></div>
    <div class="form-group"><select name="col_type[]"><?= columnTypeOptions() ?></select></div>
    <div class="form-group"><div class="checkbox-row dbm-mt-check"><input type="checkbox" name="col_null[]" checked><label>NULL</label></div></div>
    <div class="form-group"><div class="checkbox-row dbm-mt-check"><input type="checkbox" name="col_pk[]"><label>PK/AI</label></div></div>
    <div class="form-group"><button type="button" class="btn btn-sm btn-danger" data-remove-col-row>✕</button></div>
  </div>
</template>
<?php }

// ─────────────────────────────────────────────────────────────────────────────

function columnTypeOptions(string $selected = 'VARCHAR(255)'): string {
    $types = ['INT','BIGINT','TINYINT','SMALLINT','MEDIUMINT','FLOAT','DOUBLE','DECIMAL(10,2)',
              'VARCHAR(255)','VARCHAR(100)','VARCHAR(50)','CHAR(36)','TEXT','MEDIUMTEXT','LONGTEXT',
              'DATE','DATETIME','TIMESTAMP','TIME','YEAR',
              'BOOLEAN','JSON','BLOB','MEDIUMBLOB'];
    $out = '';
    foreach ($types as $t) {
        $sel = stripos($selected, $t) === 0 ? ' selected' : '';
        $out .= "<option value=\"$t\"$sel>$t</option>";
    }
    return $out;
}