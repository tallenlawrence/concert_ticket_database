<?php
require_once 'db.php';
session_start();

/* ============================================================
   ACCESS CONTROL (roles: staff / manager)
   ------------------------------------------------------------
   - Everyone starts as STAFF. Switching to MANAGER needs the password.
   - Manager = full access (uses the db.php connection).
   - Staff   = limited. Besides the UI limits below, staff connects to MySQL
     as the limited user created at the bottom of the .sql file, so the
     database itself also refuses anything staff shouldn't do.
   To change staff permissions, edit $STAFF_TABLES here AND the GRANTs
   in the .sql file.
   ============================================================ */
define('MANAGER_PASS_SHA256', 'f8b6a971ee769eeb6134c9d6c18b07521fc6a2e1da7b1c7eb2f437d8c90027e3');
$STAFF_DB = ['user' => 'concert_staff', 'pass' => 'staff_pass_123'];

// Tables staff can see. 'r' = read only, 'rw' = read + add + edit (never delete).
// Anything not listed (e.g. Employee) is hidden from staff.
$STAFF_TABLES = [
    'Reward_Tier'       => 'r',
    'Venue'             => 'r',
    'Concert'           => 'r',
    'Performer'         => 'r',
    'Concert_Performer' => 'r',
    'Customer'          => 'rw',
    'Booking'           => 'rw',
    'Ticket'            => 'rw',
];
// Pages everyone can open. Managers also get the raw database tools (Admin tools in the sidebar).
$STAFF_PAGES = ['events', 'members'];
$ADMIN_PAGES = ['home', 'rewards', 'tables', 'queries', 'views', 'triggers'];

function isManager() { return ($_SESSION['role'] ?? 'staff') === 'manager'; }
function roleName()  { return isManager() ? 'manager' : 'staff'; }
function canRead($t) {
    global $STAFF_TABLES;
    return isManager() || isset($STAFF_TABLES[$t]);
}
function canWrite($t) {   // add + edit records
    global $STAFF_TABLES;
    return isManager() || (($STAFF_TABLES[$t] ?? '') === 'rw');
}
function canDelete() { return isManager(); }

if (!isset($_SESSION['role'])) $_SESSION['role'] = 'staff';

// Role switching (handled before anything touches the database)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['do'] ?? '', ['role_manager', 'role_staff'], true)) {
    if ($_POST['do'] === 'role_staff') {
        $_SESSION['role'] = 'staff';
        session_regenerate_id(true);
        $_SESSION['flash'][] = ['ok', 'Switched to STAFF.'];
    } else {
        $try = hash('sha256', (string)($_POST['password'] ?? ''));
        if (hash_equals(MANAGER_PASS_SHA256, $try)) {
            $_SESSION['role'] = 'manager';
            session_regenerate_id(true);
            $_SESSION['flash'][] = ['ok', 'Switched to MANAGER.'];
        } else {
            sleep(1);
            $_SESSION['flash'][] = ['err', 'Wrong manager password.'];
        }
    }
    header('Location: index.php');
    exit;
}

/* ============================================================
   HELPERS
   ============================================================ */
function h($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function cell($v) { return $v === null ? '<i class="null">NULL</i>' : h($v); }
function flash($type, $msg) { $_SESSION['flash'][] = [$type, $msg]; }
function go($url) { header("Location: $url"); exit; }
function ident($s) {
    $s = trim((string)$s);
    return preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/', $s) ? $s : null;
}
function getCols($conn, $t) {
    $cols = []; $pks = [];
    $m = $conn->query("SHOW COLUMNS FROM `$t`");
    while ($c = $m->fetch_assoc()) {
        $cols[] = $c;
        if ($c['Key'] === 'PRI') $pks[] = $c['Field'];
    }
    return [$cols, $pks];
}
function runSql($conn, $sql) {
    $out = ['h' => [], 'r' => [], 'err' => '', 'note' => ''];
    try {
        $res = $conn->query($sql);
        if ($res instanceof mysqli_result) {
            $out['h'] = array_column($res->fetch_fields(), 'name');
            $out['r'] = $res->fetch_all(MYSQLI_ASSOC);
            $res->free();
        } else {
            $out['note'] = "OK. Rows affected: " . $conn->affected_rows;
        }
        // flush extra result sets (needed after CALL)
        while ($conn->more_results()) {
            $conn->next_result();
            $x = $conn->store_result();
            if ($x) $x->free();
        }
    } catch (mysqli_sql_exception $e) {
        $out['err'] = $e->getMessage();
    }
    return $out;
}
function listViews($conn) {
    $r = $conn->query("SELECT TABLE_NAME FROM information_schema.VIEWS WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME");
    return array_column($r->fetch_all(MYSQLI_ASSOC), 'TABLE_NAME');
}
function listTriggers($conn) {
    $r = $conn->query("SELECT TRIGGER_NAME, ACTION_TIMING, EVENT_MANIPULATION, EVENT_OBJECT_TABLE, ACTION_STATEMENT
                       FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() ORDER BY TRIGGER_NAME");
    return $r->fetch_all(MYSQLI_ASSOC);
}
function getSavedQuery($conn, $id) {
    $st = $conn->prepare("SELECT * FROM Saved_Query WHERE query_id = ?");
    $st->bind_param("i", $id);
    $st->execute();
    return $st->get_result()->fetch_assoc();
}

/* ============================================================
   BOOTSTRAP: Saved_Query table (stores the saved queries)
   ============================================================ */
$conn->query("CREATE TABLE IF NOT EXISTS Saved_Query (
    query_id INT AUTO_INCREMENT PRIMARY KEY,
    label VARCHAR(150) NOT NULL,
    description VARCHAR(500),
    sql_text TEXT NOT NULL
)");

$seed = [
    ["Q1: Upcoming Shows at Gabe's",
     "Lists every future concert at Gabe's with date, start time and all performers in one comma-separated list. LEFT JOINs + GROUP_CONCAT.",
<<<'SQL'
SELECT 
    c.concert_id, 
    c.concert_date, 
    c.start_time, 
    GROUP_CONCAT(p.performer_name SEPARATOR ', ') AS performers
FROM Concert c
LEFT JOIN Concert_Performer o ON c.concert_id = o.concert_id
LEFT JOIN Performer p ON o.performer_id = p.performer_id
WHERE c.venue_id = 20005
AND c.concert_date > CURRENT_DATE
GROUP BY c.concert_id, c.concert_date, c.start_time;
SQL
    ],
    ["Q2: Tyler, the Creator Shows",
     "All upcoming concerts for Tyler, the Creator with venue name, state and city. Joins Concert, Concert_Performer and Venue.",
<<<'SQL'
SELECT c.concert_id, c.concert_date,
    v.venue_name, v.state, v.city
FROM Concert c
JOIN Concert_Performer p ON c.concert_id = p.concert_id
JOIN Venue v ON v.venue_id = c.venue_id
WHERE p.performer_id = 80014
AND c.concert_date > CURRENT_DATE;
SQL
    ],
    ["Q3: Booking #44002 Total",
     "Ticket count and total cost for booking 44002. Aggregate (COUNT, SUM) on Ticket.",
<<<'SQL'
SELECT COUNT(*) AS ticket_count, SUM(t.price) AS total_cost
FROM Ticket t
WHERE t.booking_id = 44002;
SQL
    ],
    ["Q4: Concert Sales & Revenue",
     "Tickets sold and total revenue per concert. Join + aggregate grouped by concert.",
<<<'SQL'
SELECT
    c.concert_id,
    c.concert_date,
    COUNT(t.ticket_id) AS tickets_sold,
    SUM(t.price) AS total_revenue
FROM Concert c
JOIN Ticket t ON c.concert_id = t.concert_id
GROUP BY c.concert_id, c.concert_date;
SQL
    ],
    ["Q5: Above-Average Buyers",
     "Customers who bought more tickets than average. Uses the loyalty view and a subquery.",
<<<'SQL'
SELECT
    customer_id,
    name,
    total_tick_bought,
    current_tier
FROM loyalty
WHERE total_tick_bought > (
    SELECT AVG(total_tick_bought)
    FROM loyalty
);
SQL
    ],
    ["Procedure: Get_Customer_Bookings",
     "Calls the stored procedure for one customer's bookings and tickets. Edit the ID in the SQL to change customer.",
     "CALL Get_Customer_Bookings(50042);"
    ],
    ["Function: Get_Concert_Revenue",
     "Calls the stored function for one concert's total ticket revenue. Edit the ID in the SQL to change concert.",
     "SELECT Get_Concert_Revenue(30043) AS total_revenue;"
    ],
];
$cnt = (int)$conn->query("SELECT COUNT(*) AS c FROM Saved_Query")->fetch_assoc()['c'];
if ($cnt === 0) {
    $st = $conn->prepare("INSERT INTO Saved_Query (label, description, sql_text) VALUES (?, ?, ?)");
    foreach ($seed as $s) {
        $st->bind_param("sss", $s[0], $s[1], $s[2]);
        $st->execute();
    }
}

/* ============================================================
   TABLE / VIEW LISTS
   ============================================================ */
$preferred = ['Reward_Tier', 'Venue', 'Concert', 'Customer', 'Booking', 'Ticket', 'Performer', 'Concert_Performer', 'Employee'];
$found = array_column(
    $conn->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME")->fetch_all(MYSQLI_ASSOC),
    'TABLE_NAME'
);
$foundLower = array_map('strtolower', $found);
$tables = [];
foreach ($preferred as $p) {
    if (in_array(strtolower($p), $foundLower)) $tables[] = $p;
}
foreach ($found as $f) {
    if (!in_array(strtolower($f), array_map('strtolower', $tables)) && strtolower($f) !== 'saved_query') $tables[] = $f;
}

// Staff only sees the tables they are allowed to read
$tables = array_values(array_filter($tables, 'canRead'));

// Staff talks to MySQL as the limited user, so the database enforces the limits too.
// Bootstrap + table discovery above ran on the db.php connection.
$dbWarn = '';
if (!isManager()) {
    try {
        $staffConn = new mysqli($host, $STAFF_DB['user'], $STAFF_DB['pass'], $dbname);
        $staffConn->set_charset('utf8mb4');
        $conn = $staffConn;
    } catch (mysqli_sql_exception $e) {
        $dbWarn = 'Staff database user not found - only page-level limits are active. Re-import the .sql file to create it.';
    }
}

$allowedPages = isManager() ? array_merge($STAFF_PAGES, $ADMIN_PAGES) : $STAFF_PAGES;
$page = $_GET['page'] ?? (isset($_GET['table']) ? 'tables' : 'events');
if (!in_array($page, array_merge($STAFF_PAGES, $ADMIN_PAGES), true)) $page = 'events';
if (!in_array($page, $allowedPages, true)) {
    flash('err', 'Manager access required for that page.');
    go('index.php');
}

/* ============================================================
   EVENTS HELPERS
   ============================================================ */
// Work with or without PHP's mbstring extension
function lc($s) { return function_exists('mb_strtolower') ? mb_strtolower($s) : strtolower($s); }
function cut100($s) { return preg_match('/^.{0,100}/us', $s, $m) ? $m[0] : substr($s, 0, 100); }
function memFilterQs($q, $tier) {
    $s = '';
    if ($q !== '')  $s .= '&q=' . urlencode($q);
    if ($tier > 0)  $s .= '&tier=' . (int)$tier;
    return $s;
}
function evFilterQs($state, $artist) {
    $q = '';
    if ($state !== '') $q .= '&state=' . urlencode($state);
    if ($artist > 0)   $q .= '&artist=' . (int)$artist;
    return $q;
}
// True when Concert.concert_id is AUTO_INCREMENT (the updated .sql file does this).
// If the database was made from the older .sql file we fall back to MAX+1.
function colIsAuto($conn, $table, $col) {
    $st = $conn->prepare("SELECT EXTRA FROM information_schema.COLUMNS
                          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
    $st->bind_param("ss", $table, $col);
    $st->execute();
    $r = $st->get_result()->fetch_assoc();
    return $r && stripos($r['EXTRA'], 'auto_increment') !== false;
}
function concertIdIsAuto($conn) { return colIsAuto($conn, 'Concert', 'concert_id'); }

// Ticket types the Events form manages (key => value stored in Ticket.seat_type)
$TICKET_TYPES = ['regular' => 'Regular', 'vip' => 'VIP', 'floor' => 'Floor'];
$TICKET_DEFAULT_PRICE = ['regular' => '45.00', 'vip' => '125.00', 'floor' => '25.00'];
function nextId($conn, $table, $col, $floor) {
    $r = $conn->query("SELECT COALESCE(MAX(`$col`), $floor) + 1 AS n FROM `$table`")->fetch_assoc();
    return (int)$r['n'];
}
// Turn the artist chips from the form into performer ids.
// Each token is either an existing id ("80014") or "new:Some Name".
function resolveArtists($conn, array $tokens) {
    $ids = [];
    foreach ($tokens as $tok) {
        $tok = trim((string)$tok);
        if ($tok === '') continue;
        if (ctype_digit($tok)) {
            $i = (int)$tok;
            $st = $conn->prepare("SELECT performer_id FROM Performer WHERE performer_id = ?");
            $st->bind_param("i", $i);
            $st->execute();
            if ($st->get_result()->fetch_assoc()) $ids[$i] = true;
        } elseif (strpos($tok, 'new:') === 0) {
            $name = cut100(trim(substr($tok, 4)));
            if ($name === '') continue;
            $st = $conn->prepare("SELECT performer_id FROM Performer WHERE LOWER(performer_name) = LOWER(?)");
            $st->bind_param("s", $name);
            $st->execute();
            $hit = $st->get_result()->fetch_assoc();
            if ($hit) {
                $ids[(int)$hit['performer_id']] = true;
            } else {
                $new = nextId($conn, 'Performer', 'performer_id', 80000);
                $st = $conn->prepare("INSERT INTO Performer (performer_id, performer_name) VALUES (?, ?)");
                $st->bind_param("is", $new, $name);
                $st->execute();
                $ids[$new] = true;
            }
        }
    }
    return array_keys($ids);
}

/* ============================================================
   POST ACTIONS (redirect after post, messages via flash)
   ============================================================ */
$adhoc = null; $adhocSql = ''; $adhocDesc = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $do = $_POST['do'] ?? '';

    // Server-side permission gate (hiding buttons is not enough)
    $managerOnly = ['query_run', 'query_save', 'query_delete', 'view_save', 'view_drop',
                    'trigger_save', 'trigger_drop', 'table_create', 'table_drop', 'rec_delete',
                    'tier_save', 'tier_delete'];
    $deny = false;
    if (in_array($do, $managerOnly, true) && !isManager()) $deny = true;
    if (in_array($do, ['rec_create', 'rec_update'], true) && !canWrite($_POST['table'] ?? '')) $deny = true;
    if ($deny) {
        flash('err', 'Permission denied: manager access required.');
        go('index.php');
    }

    if ($do === 'query_run') {
        // run without saving, rendered directly
        $adhocSql = trim($_POST['sql_text'] ?? '');
        $adhoc = runSql($conn, $adhocSql);
        $page = 'queries';
    } else {
        $back = 'index.php';
        try {
            switch ($do) {

                /* ---- saved queries ---- */
                case 'query_save':
                    $back = 'index.php?page=queries';
                    $id = (int)($_POST['query_id'] ?? 0);
                    $label = trim($_POST['label'] ?? '');
                    $desc = trim($_POST['description'] ?? '');
                    $sqlt = trim($_POST['sql_text'] ?? '');
                    if ($label === '' || $sqlt === '') { flash('err', 'Name and SQL are required.'); break; }
                    if ($id) {
                        $st = $conn->prepare("UPDATE Saved_Query SET label = ?, description = ?, sql_text = ? WHERE query_id = ?");
                        $st->bind_param("sssi", $label, $desc, $sqlt, $id);
                    } else {
                        $st = $conn->prepare("INSERT INTO Saved_Query (label, description, sql_text) VALUES (?, ?, ?)");
                        $st->bind_param("sss", $label, $desc, $sqlt);
                    }
                    $st->execute();
                    flash('ok', 'Query saved.');
                    break;

                case 'query_delete':
                    $back = 'index.php?page=queries';
                    $id = (int)($_POST['query_id'] ?? 0);
                    $st = $conn->prepare("DELETE FROM Saved_Query WHERE query_id = ?");
                    $st->bind_param("i", $id);
                    $st->execute();
                    flash('ok', 'Query deleted.');
                    break;

                /* ---- views ---- */
                case 'view_save':
                    $back = 'index.php?page=views';
                    $name = ident($_POST['name'] ?? '');
                    $sqlv = rtrim(trim($_POST['sql'] ?? ''), "; \t\r\n");
                    $editing = !empty($_POST['orig']);
                    if (!$name) { flash('err', 'View name must be letters, numbers and underscores.'); break; }
                    if (!preg_match('/^\s*(select|with|\()/i', $sqlv)) { flash('err', 'A view must be defined by a SELECT statement.'); break; }
                    $conn->query(($editing ? "CREATE OR REPLACE VIEW" : "CREATE VIEW") . " `$name` AS $sqlv");
                    flash('ok', "View `$name` " . ($editing ? 'updated.' : 'created.'));
                    break;

                case 'view_drop':
                    $back = 'index.php?page=views';
                    $name = ident($_POST['name'] ?? '');
                    if ($name && in_array(strtolower($name), array_map('strtolower', listViews($conn)))) {
                        $conn->query("DROP VIEW `$name`");
                        flash('ok', "View `$name` dropped.");
                    } else flash('err', 'Unknown view.');
                    break;

                /* ---- triggers ---- */
                case 'trigger_save':
                    $back = 'index.php?page=triggers';
                    $ddl = trim($_POST['ddl'] ?? '');
                    $ddl = trim(preg_replace('/^\s*DELIMITER\s+\S+\s*$/mi', '', $ddl));
                    $ddl = trim(preg_replace('/(\$\$|\/\/)\s*$/', '', $ddl));
                    if (!preg_match('/^CREATE\s+(DEFINER\s*=\s*\S+\s+)?TRIGGER\s+/i', $ddl)) {
                        flash('err', 'Statement must start with CREATE TRIGGER.');
                        break;
                    }
                    $orig = ident($_POST['orig'] ?? '');
                    $old = null;
                    if ($orig) {
                        $row = $conn->query("SHOW CREATE TRIGGER `$orig`")->fetch_assoc();
                        $old = $row['SQL Original Statement'] ?? null;
                        $conn->query("DROP TRIGGER IF EXISTS `$orig`");
                    }
                    try {
                        $conn->query($ddl);
                        flash('ok', 'Trigger saved.');
                    } catch (mysqli_sql_exception $e) {
                        if ($old) {
                            try { $conn->query($old); } catch (mysqli_sql_exception $e2) {}
                            flash('err', 'Trigger not saved (original restored): ' . $e->getMessage());
                        } else {
                            flash('err', 'Trigger not created: ' . $e->getMessage());
                        }
                    }
                    break;

                case 'trigger_drop':
                    $back = 'index.php?page=triggers';
                    $name = ident($_POST['name'] ?? '');
                    if ($name) { $conn->query("DROP TRIGGER IF EXISTS `$name`"); flash('ok', "Trigger `$name` dropped."); }
                    break;

                /* ---- tables ---- */
                case 'table_create':
                    $back = 'index.php?page=tables';
                    $ddl = trim($_POST['ddl'] ?? '');
                    if (!preg_match('/^\s*create\s+table\b/i', $ddl)) { flash('err', 'Statement must start with CREATE TABLE.'); break; }
                    $conn->query($ddl);
                    flash('ok', 'Table created.');
                    break;

                case 'table_drop':
                    $back = 'index.php?page=tables';
                    $t = $_POST['table'] ?? '';
                    if (in_array($t, $tables, true)) {
                        $conn->query("DROP TABLE `$t`");
                        flash('ok', "Table `$t` dropped.");
                    } else flash('err', 'Unknown table.');
                    break;

                /* ---- records ---- */
                case 'rec_create':
                case 'rec_update':
                case 'rec_delete':
                    $t = $_POST['table'] ?? '';
                    $ret = (($_POST['ret'] ?? '') === 'home') ? 'home' : 'tables';
                    if (!in_array($t, $tables, true)) { flash('err', 'Unknown table.'); break; }
                    $back = "index.php?page=$ret&table=" . urlencode($t);
                    [$cols, $pks] = getCols($conn, $t);

                    if ($do === 'rec_create') {
                        $names = []; $ph = []; $vals = []; $types = '';
                        foreach ($cols as $c) {
                            $v = trim($_POST[$c['Field']] ?? '');
                            $names[] = "`{$c['Field']}`"; $ph[] = '?';
                            $vals[] = ($v === '') ? null : $v; $types .= 's';
                        }
                        $st = $conn->prepare("INSERT INTO `$t` (" . implode(', ', $names) . ") VALUES (" . implode(', ', $ph) . ")");
                        $st->bind_param($types, ...$vals);
                        $st->execute();
                        flash('ok', "Record added to $t.");
                    } elseif ($do === 'rec_update') {
                        $set = []; $vals = []; $types = '';
                        foreach ($cols as $c) {
                            $v = trim($_POST[$c['Field']] ?? '');
                            $set[] = "`{$c['Field']}` = ?";
                            $vals[] = ($v === '') ? null : $v; $types .= 's';
                        }
                        $where = [];
                        foreach ($pks as $pk) { $where[] = "`$pk` = ?"; $vals[] = $_POST['orig_' . $pk] ?? ''; $types .= 's'; }
                        $st = $conn->prepare("UPDATE `$t` SET " . implode(', ', $set) . " WHERE " . implode(' AND ', $where));
                        $st->bind_param($types, ...$vals);
                        $st->execute();
                        flash('ok', "Record updated in $t.");
                    } else {
                        $where = []; $vals = []; $types = '';
                        foreach ($pks as $pk) { $where[] = "`$pk` = ?"; $vals[] = $_POST['pk_' . $pk] ?? ''; $types .= 's'; }
                        $st = $conn->prepare("DELETE FROM `$t` WHERE " . implode(' AND ', $where));
                        $st->bind_param($types, ...$vals);
                        $st->execute();
                        flash('ok', "Record deleted from $t.");
                    }
                    break;

                /* ---- events (staff + manager) ---- */
                case 'ev_save':
                    @set_time_limit(300);   // creating tickets for a very large venue can take a while
                    $fs = trim($_POST['f_state'] ?? ''); $fa = (int)($_POST['f_artist'] ?? 0);
                    $back = 'index.php?page=events' . evFilterQs($fs, $fa);
                    $id = (int)($_POST['concert_id'] ?? 0);
                    $date = trim($_POST['concert_date'] ?? '');
                    $time = trim($_POST['start_time'] ?? '');
                    $venue = (int)($_POST['venue_id'] ?? 0);

                    $d = DateTime::createFromFormat('Y-m-d', $date);
                    if (!$d || $d->format('Y-m-d') !== $date) { flash('err', 'Please pick a valid date.'); break; }
                    if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $time)) { flash('err', 'Please pick a valid start time.'); break; }
                    if (strlen($time) === 5) $time .= ':00';

                    $st = $conn->prepare("SELECT venue_id, capacity FROM Venue WHERE venue_id = ?");
                    $st->bind_param("i", $venue); $st->execute();
                    $venueRow = $st->get_result()->fetch_assoc();
                    if (!$venueRow) { flash('err', 'Please choose a venue.'); break; }

                    if ($id) {
                        $st = $conn->prepare("SELECT concert_id FROM Concert WHERE concert_id = ?");
                        $st->bind_param("i", $id); $st->execute();
                        if (!$st->get_result()->fetch_assoc()) { flash('err', 'That event no longer exists.'); break; }
                    }

                    $tokens = $_POST['artists'] ?? [];
                    if (!is_array($tokens)) $tokens = [];

                    // ---- ticket quantities (Regular / VIP / Floor) ----
                    $cur = [];
                    foreach ($TICKET_TYPES as $k => $label) $cur[$k] = ['total' => 0, 'sold' => 0];
                    $otherTickets = 0;
                    if ($id) {
                        $st = $conn->prepare("SELECT LOWER(seat_type) AS t, COUNT(*) AS total, SUM(booking_id IS NOT NULL) AS sold
                                              FROM Ticket WHERE concert_id = ? GROUP BY LOWER(seat_type)");
                        $st->bind_param("i", $id); $st->execute();
                        foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
                            if (isset($cur[$r['t']])) $cur[$r['t']] = ['total' => (int)$r['total'], 'sold' => (int)$r['sold']];
                            else $otherTickets += (int)$r['total'];   // some other seat type: left untouched
                        }
                    }
                    $want = []; $errTk = '';
                    foreach ($TICKET_TYPES as $k => $label) {
                        $qRaw = trim($_POST['qty_' . $k] ?? '');
                        $q = ($qRaw === '') ? $cur[$k]['total'] : (ctype_digit($qRaw) ? (int)$qRaw : -1);
                        if ($q < 0 || $q > 100000) { $errTk = "$label tickets must be a whole number."; break; }
                        if ($q < $cur[$k]['sold']) { $errTk = "$label tickets can't go below {$cur[$k]['sold']}: that many are already sold."; break; }
                        $price = trim($_POST['price_' . $k] ?? '');
                        if ($q > $cur[$k]['total']) {
                            if (!preg_match('/^\d{1,8}(\.\d{1,2})?$/', $price)) { $errTk = "Enter a price for the new $label tickets (like 45.00)."; break; }
                            $price = number_format((float)$price, 2, '.', '');
                        }
                        $want[$k] = ['q' => $q, 'price' => $price];
                    }
                    if ($errTk === '' && $venueRow['capacity'] !== null) {
                        $sumWanted = $otherTickets;
                        foreach ($want as $w) $sumWanted += $w['q'];
                        if ($sumWanted > (int)$venueRow['capacity']) {
                            $errTk = "That is $sumWanted tickets, but this venue holds only " . (int)$venueRow['capacity'] . ".";
                        }
                    }
                    if ($errTk !== '') { flash('err', $errTk); break; }

                    $conn->begin_transaction();
                    try {
                        if ($id) {
                            $st = $conn->prepare("UPDATE Concert SET concert_date = ?, start_time = ?, venue_id = ? WHERE concert_id = ?");
                            $st->bind_param("ssii", $date, $time, $venue, $id);
                            $st->execute();
                        } elseif (concertIdIsAuto($conn)) {
                            $st = $conn->prepare("INSERT INTO Concert (concert_date, start_time, venue_id) VALUES (?, ?, ?)");
                            $st->bind_param("ssi", $date, $time, $venue);
                            $st->execute();
                            $id = (int)$conn->insert_id;
                        } else {
                            $id = nextId($conn, 'Concert', 'concert_id', 30000);
                            $st = $conn->prepare("INSERT INTO Concert (concert_id, concert_date, start_time, venue_id) VALUES (?, ?, ?, ?)");
                            $st->bind_param("issi", $id, $date, $time, $venue);
                            $st->execute();
                        }

                        $artistIds = resolveArtists($conn, $tokens);
                        $st = $conn->prepare("DELETE FROM Concert_Performer WHERE concert_id = ?");
                        $st->bind_param("i", $id); $st->execute();
                        $st = $conn->prepare("INSERT INTO Concert_Performer (concert_id, performer_id) VALUES (?, ?)");
                        foreach ($artistIds as $pid) { $st->bind_param("ii", $id, $pid); $st->execute(); }

                        // create or remove tickets so each type matches the requested total
                        $ticketsChanged = false;
                        $autoT = colIsAuto($conn, 'Ticket', 'ticket_id');
                        $nextT = $autoT ? 0 : nextId($conn, 'Ticket', 'ticket_id', 62000);
                        foreach ($TICKET_TYPES as $k => $label) {
                            $q = $want[$k]['q']; $c = $cur[$k]['total'];
                            if ($q > $c) {
                                $n = $q - $c;
                                $price = $want[$k]['price'];                 // validated number
                                $seat = ($k === 'floor') ? "'FLOOR'" : 'NULL'; // floor = FLOOR, regular/vip = NULL
                                $cols = $autoT ? '(seat_type, seat_num, price, ticket_status, concert_id)'
                                               : '(ticket_id, seat_type, seat_num, price, ticket_status, concert_id)';
                                $rows = [];
                                for ($i = 0; $i < $n; $i++) {
                                    $rows[] = $autoT ? "('$label', $seat, $price, 'Active', $id)"
                                                     : '(' . ($nextT++) . ", '$label', $seat, $price, 'Active', $id)";
                                    if (count($rows) === 500 || $i === $n - 1) {
                                        $conn->query("INSERT INTO Ticket $cols VALUES " . implode(', ', $rows));
                                        $rows = [];
                                    }
                                }
                                $ticketsChanged = true;
                            } elseif ($q < $c) {
                                // only unsold tickets can be removed (the highest ids go first)
                                $conn->query("DELETE FROM Ticket WHERE concert_id = $id AND LOWER(seat_type) = '" . strtolower($label) . "'
                                              AND booking_id IS NULL ORDER BY ticket_id DESC LIMIT " . (int)($c - $q));
                                $ticketsChanged = true;
                            }
                        }
                        if ($ticketsChanged) {
                            // keep the sold-out flag in step with the tickets
                            $st = $conn->prepare("UPDATE Concert SET sold_out =
                                    ((SELECT COUNT(*) FROM Ticket WHERE concert_id = ?) > 0
                                     AND (SELECT COUNT(*) FROM Ticket WHERE concert_id = ? AND booking_id IS NULL) = 0)
                                  WHERE concert_id = ?");
                            $st->bind_param("iii", $id, $id, $id); $st->execute();
                        }

                        $conn->commit();
                        flash('ok', "Event #$id saved.");
                    } catch (Throwable $e) {
                        $conn->rollback();
                        flash('err', 'Could not save the event: ' . $e->getMessage());
                    }
                    break;

                case 'ev_delete':
                    $fs = trim($_POST['f_state'] ?? ''); $fa = (int)($_POST['f_artist'] ?? 0);
                    $back = 'index.php?page=events' . evFilterQs($fs, $fa);
                    $id = (int)($_POST['concert_id'] ?? 0);
                    $st = $conn->prepare("SELECT COUNT(*) AS c FROM Ticket WHERE concert_id = ? AND booking_id IS NOT NULL");
                    $st->bind_param("i", $id); $st->execute();
                    $nt = (int)$st->get_result()->fetch_assoc()['c'];
                    if ($nt > 0) {
                        flash('err', "Event #$id can't be removed: $nt ticket(s) are already sold.");
                        break;
                    }
                    $conn->begin_transaction();
                    try {
                        $st = $conn->prepare("DELETE FROM Ticket WHERE concert_id = ? AND booking_id IS NULL");
                        $st->bind_param("i", $id); $st->execute();
                        $st = $conn->prepare("DELETE FROM Concert_Performer WHERE concert_id = ?");
                        $st->bind_param("i", $id); $st->execute();
                        $st = $conn->prepare("DELETE FROM Concert WHERE concert_id = ?");
                        $st->bind_param("i", $id); $st->execute();
                        $conn->commit();
                        flash('ok', "Event #$id removed.");
                    } catch (Throwable $e) {
                        $conn->rollback();
                        flash('err', 'Could not remove the event: ' . $e->getMessage());
                    }
                    break;

                /* ---- reward tiers (manager only) ---- */
                case 'tier_save':
                    $back = 'index.php?page=rewards';
                    $id = (int)($_POST['tier_id'] ?? 0);
                    $name = trim($_POST['tier_name'] ?? '');
                    $thRaw = trim($_POST['threshold'] ?? '');
                    $perk = trim($_POST['perk'] ?? '');
                    if ($name === '') { flash('err', 'Please enter a tier name.'); break; }
                    if (strlen($name) > 100) { flash('err', 'That tier name is too long (100 characters max).'); break; }
                    if ($thRaw === '' || !ctype_digit($thRaw) || strlen($thRaw) > 7) { flash('err', 'Minimum tickets must be a whole number (0 or more).'); break; }
                    if (strlen($perk) > 250) { flash('err', 'The benefits text is too long (250 characters max).'); break; }
                    $th = (int)$thRaw;
                    $perkV = ($perk === '') ? null : $perk;

                    // no two tiers may share a name or a ticket minimum (the auto-upgrade trigger relies on this)
                    $st = $conn->prepare("SELECT tier_id FROM Reward_Tier WHERE LOWER(tier_name) = LOWER(?) AND tier_id <> ?");
                    $st->bind_param("si", $name, $id); $st->execute();
                    if ($st->get_result()->fetch_assoc()) { flash('err', 'A tier named "' . $name . '" already exists.'); break; }
                    $st = $conn->prepare("SELECT tier_name FROM Reward_Tier WHERE threshold = ? AND tier_id <> ?");
                    $st->bind_param("ii", $th, $id); $st->execute();
                    $clash = $st->get_result()->fetch_assoc();
                    if ($clash) { flash('err', '"' . $clash['tier_name'] . '" already starts at ' . $th . ' tickets. Each tier needs its own minimum.'); break; }

                    if ($id) {
                        $st = $conn->prepare("SELECT threshold FROM Reward_Tier WHERE tier_id = ?");
                        $st->bind_param("i", $id); $st->execute();
                        $old = $st->get_result()->fetch_assoc();
                        if (!$old) { flash('err', 'That tier no longer exists.'); break; }
                        if ((int)$old['threshold'] === 0 && $th !== 0) {
                            flash('err', 'The base tier must stay at 0 tickets, so every new member has a tier.');
                            break;
                        }
                        $st = $conn->prepare("UPDATE Reward_Tier SET tier_name = ?, threshold = ?, perk = ? WHERE tier_id = ?");
                        $st->bind_param("sisi", $name, $th, $perkV, $id);
                        $st->execute();
                    } elseif (colIsAuto($conn, 'Reward_Tier', 'tier_id')) {
                        $st = $conn->prepare("INSERT INTO Reward_Tier (tier_name, threshold, perk) VALUES (?, ?, ?)");
                        $st->bind_param("sis", $name, $th, $perkV);
                        $st->execute();
                        $id = (int)$conn->insert_id;
                    } else {
                        $id = nextId($conn, 'Reward_Tier', 'tier_id', 100);
                        $st = $conn->prepare("INSERT INTO Reward_Tier (tier_id, tier_name, threshold, perk) VALUES (?, ?, ?, ?)");
                        $st->bind_param("isis", $id, $name, $th, $perkV);
                        $st->execute();
                    }
                    flash('ok', 'Tier "' . $name . '" saved.');
                    break;

                case 'tier_delete':
                    $back = 'index.php?page=rewards';
                    $id = (int)($_POST['tier_id'] ?? 0);
                    $st = $conn->prepare("SELECT tier_name, threshold FROM Reward_Tier WHERE tier_id = ?");
                    $st->bind_param("i", $id); $st->execute();
                    $old = $st->get_result()->fetch_assoc();
                    if (!$old) { flash('err', 'That tier no longer exists.'); break; }
                    if ((int)$old['threshold'] === 0) { flash('err', 'The base tier (0 tickets) can\'t be removed: new members need it.'); break; }
                    $st = $conn->prepare("SELECT COUNT(*) AS c FROM Customer WHERE tier_id = ?");
                    $st->bind_param("i", $id); $st->execute();
                    $nm = (int)$st->get_result()->fetch_assoc()['c'];
                    if ($nm > 0) {
                        flash('err', '"' . $old['tier_name'] . '" can\'t be removed: ' . $nm . ' member(s) are on it. Move them to another tier first.');
                        break;
                    }
                    $st = $conn->prepare("DELETE FROM Reward_Tier WHERE tier_id = ?");
                    $st->bind_param("i", $id); $st->execute();
                    flash('ok', 'Tier "' . $old['tier_name'] . '" removed.');
                    break;

                /* ---- members (staff + manager) ---- */
                case 'mem_save':
                    $mq = trim($_POST['f_q'] ?? ''); $mt = (int)($_POST['f_tier'] ?? 0);
                    $back = 'index.php?page=members' . memFilterQs($mq, $mt);
                    $id = (int)($_POST['customer_id'] ?? 0);
                    $name = trim($_POST['name'] ?? '');
                    $ageRaw = trim($_POST['age'] ?? '');
                    $sex = trim($_POST['sex'] ?? '');
                    $phone = trim($_POST['contact_number'] ?? '');
                    $tier = (int)($_POST['tier_id'] ?? 0);

                    if ($name === '') { flash('err', 'Please enter the member\'s name.'); break; }
                    if (strlen($name) > 100) { flash('err', 'That name is too long (100 characters max).'); break; }
                    if ($ageRaw !== '' && (!ctype_digit($ageRaw) || (int)$ageRaw > 120)) { flash('err', 'Age must be a whole number from 0 to 120.'); break; }
                    if ($phone !== '' && !preg_match('/^[0-9+().\s-]{7,20}$/', $phone)) { flash('err', 'Phone number should be 7-20 characters: digits, spaces, + ( ) - only.'); break; }
                    $age    = ($ageRaw === '') ? null : (int)$ageRaw;
                    $sexV   = ($sex === '') ? null : cut100($sex);
                    $phoneV = ($phone === '') ? null : $phone;

                    // Only managers choose a reward tier. Staff can't change it on an existing member,
                    // and new members made by staff start at the base (lowest) tier.
                    if (isManager()) {
                        $st = $conn->prepare("SELECT tier_id FROM Reward_Tier WHERE tier_id = ?");
                        $st->bind_param("i", $tier); $st->execute();
                        if (!$st->get_result()->fetch_assoc()) { flash('err', 'Please choose a reward tier.'); break; }
                    } elseif (!$id) {
                        $r = $conn->query("SELECT tier_id FROM Reward_Tier ORDER BY threshold LIMIT 1")->fetch_assoc();
                        if (!$r) { flash('err', 'No reward tiers exist yet. Ask a manager to add one.'); break; }
                        $tier = (int)$r['tier_id'];
                    }

                    if ($id) {
                        $st = $conn->prepare("SELECT customer_id FROM Customer WHERE customer_id = ?");
                        $st->bind_param("i", $id); $st->execute();
                        if (!$st->get_result()->fetch_assoc()) { flash('err', 'That member no longer exists.'); break; }
                        if (isManager()) {
                            $st = $conn->prepare("UPDATE Customer SET name = ?, age = ?, sex = ?, contact_number = ?, tier_id = ? WHERE customer_id = ?");
                            $st->bind_param("sissii", $name, $age, $sexV, $phoneV, $tier, $id);
                        } else {
                            $st = $conn->prepare("UPDATE Customer SET name = ?, age = ?, sex = ?, contact_number = ? WHERE customer_id = ?");
                            $st->bind_param("sissi", $name, $age, $sexV, $phoneV, $id);
                        }
                        $st->execute();
                    } elseif (colIsAuto($conn, 'Customer', 'customer_id')) {
                        $st = $conn->prepare("INSERT INTO Customer (name, age, sex, contact_number, tier_id) VALUES (?, ?, ?, ?, ?)");
                        $st->bind_param("sissi", $name, $age, $sexV, $phoneV, $tier);
                        $st->execute();
                        $id = (int)$conn->insert_id;
                    } else {
                        $id = nextId($conn, 'Customer', 'customer_id', 50000);
                        $st = $conn->prepare("INSERT INTO Customer (customer_id, name, age, sex, contact_number, tier_id) VALUES (?, ?, ?, ?, ?, ?)");
                        $st->bind_param("isissi", $id, $name, $age, $sexV, $phoneV, $tier);
                        $st->execute();
                    }
                    flash('ok', "Member #$id saved.");
                    break;

                case 'mem_delete':
                    $mq = trim($_POST['f_q'] ?? ''); $mt = (int)($_POST['f_tier'] ?? 0);
                    $back = 'index.php?page=members' . memFilterQs($mq, $mt);
                    $id = (int)($_POST['customer_id'] ?? 0);
                    $st = $conn->prepare("SELECT COUNT(*) AS c FROM Booking WHERE customer_id = ?");
                    $st->bind_param("i", $id); $st->execute();
                    $nb = (int)$st->get_result()->fetch_assoc()['c'];
                    if ($nb > 0) {
                        flash('err', "Member #$id can't be removed: they have $nb booking(s) on file.");
                        break;
                    }
                    $st = $conn->prepare("DELETE FROM Customer WHERE customer_id = ?");
                    $st->bind_param("i", $id); $st->execute();
                    flash('ok', "Member #$id removed.");
                    break;

                default:
                    flash('err', 'Unknown action.');
            }
        } catch (mysqli_sql_exception $e) {
            flash('err', $e->getMessage());
        }
        go($back);
    }
}

/* ============================================================
   RENDER HELPERS
   ============================================================ */
function resultWin($title, $desc, $sql, $o) {
    echo '<div class="win" id="results"><h2>' . h($title) . '</h2><div class="body">';
    if ($desc) echo '<p class="desc">' . h($desc) . '</p>';
    if ($o['err']) echo '<div class="msg err">' . h($o['err']) . '</div>';
    elseif ($o['note']) echo '<div class="msg ok">' . h($o['note']) . '</div>';
    elseif ($o['h']) {
        echo '<div class="sunken"><table class="grid"><tr>';
        foreach ($o['h'] as $hd) echo '<th>' . h($hd) . '</th>';
        echo '</tr>';
        foreach ($o['r'] as $r) {
            echo '<tr>';
            foreach ($o['h'] as $hd) echo '<td>' . cell($r[$hd]) . '</td>';
            echo '</tr>';
        }
        if (!$o['r']) echo '<tr><td colspan="' . count($o['h']) . '">No rows.</td></tr>';
        echo '</table></div>';
    }
    echo '<details><summary>show SQL</summary><pre>' . h($sql) . '</pre></details></div></div>';
}

function queryList($conn, $ctx, $crud, $tbl) {
    $r = $conn->query("SELECT * FROM Saved_Query ORDER BY query_id");
    echo '<div class="sunken"><table class="grid"><tr><th>#</th><th>Name</th><th>Description</th><th>Actions</th></tr>';
    while ($q = $r->fetch_assoc()) {
        $id = (int)$q['query_id'];
        $extra = $tbl ? '&table=' . urlencode($tbl) : '';
        echo '<tr><td>' . $id . '</td><td>' . h($q['label']) . '</td><td class="wrap">' . h($q['description']) . '</td><td class="act">';
        echo '<a class="btn" href="index.php?page=' . $ctx . '&run=' . $id . $extra . '#results">Run</a> ';
        if ($crud && isManager()) {
            echo '<a class="btn" href="index.php?page=queries&edit=' . $id . '#form">Edit</a> ';
            echo '<form method="post" action="index.php" onsubmit="return confirm(\'Delete this query?\');">'
               . '<input type="hidden" name="do" value="query_delete"><input type="hidden" name="query_id" value="' . $id . '">'
               . '<button class="btn danger">Delete</button></form>';
        }
        echo '</td></tr>';
    }
    echo '</table></div>';
}

function recordsPanel($conn, $t, $ret) {
    [$cols, $pks] = getCols($conn, $t);
    $base = "index.php?page=$ret&table=" . urlencode($t);
    $edit = null;
    $mayWrite = canWrite($t);
    $mayDelete = canDelete();
    $showActions = $pks && ($mayWrite || $mayDelete);
    if ($mayWrite && $pks && isset($_GET['edit'])) {
        $w = []; $v = []; $ty = '';
        foreach ($pks as $pk) { $w[] = "`$pk` = ?"; $v[] = $_GET['pk_' . $pk] ?? ''; $ty .= 's'; }
        $st = $conn->prepare("SELECT * FROM `$t` WHERE " . implode(' AND ', $w));
        $st->bind_param($ty, ...$v);
        $st->execute();
        $edit = $st->get_result()->fetch_assoc();
    }
    ?>
    <?php if ($mayWrite): ?>
    <div class="win" id="rec">
        <h2><?= $edit ? 'Edit record' : 'Add new record' ?> :: <?= h($t) ?></h2>
        <div class="body">
            <form method="post" action="index.php">
                <input type="hidden" name="do" value="<?= $edit ? 'rec_update' : 'rec_create' ?>">
                <input type="hidden" name="table" value="<?= h($t) ?>">
                <input type="hidden" name="ret" value="<?= h($ret) ?>">
                <?php if ($edit): foreach ($pks as $pk): ?>
                    <input type="hidden" name="orig_<?= h($pk) ?>" value="<?= h($edit[$pk]) ?>">
                <?php endforeach; endif; ?>
                <div class="fields">
                    <?php foreach ($cols as $c): $f = $c['Field']; ?>
                        <label><span><?= h($f) ?><?= $c['Key'] === 'PRI' ? ' *' : '' ?></span>
                            <input type="text" name="<?= h($f) ?>" value="<?= $edit ? h($edit[$f]) : '' ?>" placeholder="<?= h($c['Type']) ?>">
                        </label>
                    <?php endforeach; ?>
                </div>
                <button class="btn" type="submit"><?= $edit ? 'Save changes' : 'Add record' ?></button>
                <?php if ($edit): ?><a class="btn" href="<?= h($base) ?>">Cancel</a><?php endif; ?>
                <span class="hint">* primary key. Blank = NULL.</span>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <?php $rows = $conn->query("SELECT * FROM `$t`"); ?>
    <div class="win">
        <h2><?= h($t) ?> :: <?= $rows->num_rows ?> row(s)<?= $mayWrite ? '' : ' :: read-only' ?></h2>
        <div class="body">
            <div class="sunken">
                <table class="grid">
                    <tr>
                        <?php foreach ($cols as $c): ?><th><?= h($c['Field']) ?></th><?php endforeach; ?>
                        <?php if ($showActions): ?><th>Actions</th><?php endif; ?>
                    </tr>
                    <?php while ($row = $rows->fetch_assoc()): ?>
                        <tr>
                            <?php foreach ($cols as $c): ?><td><?= cell($row[$c['Field']]) ?></td><?php endforeach; ?>
                            <?php if ($showActions): ?>
                                <td class="act">
                                    <?php
                                    $qs = $base . "&edit=1";
                                    foreach ($pks as $pk) $qs .= "&pk_" . urlencode($pk) . "=" . urlencode($row[$pk]);
                                    ?>
                                    <?php if ($mayWrite): ?><a class="btn" href="<?= h($qs) ?>#rec">Edit</a><?php endif; ?>
                                    <?php if ($mayDelete): ?>
                                    <form method="post" action="index.php" onsubmit="return confirm('Delete this record?');">
                                        <input type="hidden" name="do" value="rec_delete">
                                        <input type="hidden" name="table" value="<?= h($t) ?>">
                                        <input type="hidden" name="ret" value="<?= h($ret) ?>">
                                        <?php foreach ($pks as $pk): ?>
                                            <input type="hidden" name="pk_<?= h($pk) ?>" value="<?= h($row[$pk]) ?>">
                                        <?php endforeach; ?>
                                        <button class="btn danger">Delete</button>
                                    </form>
                                    <?php endif; ?>
                                </td>
                            <?php endif; ?>
                        </tr>
                    <?php endwhile; ?>
                </table>
            </div>
        </div>
    </div>
    <?php
}

$flashes = $_SESSION['flash'] ?? [];
unset($_SESSION['flash']);
$runId = (int)($_GET['run'] ?? 0);
$navMain  = ['events' => 'Events', 'members' => 'Members'];
$navAdmin = ['home' => 'Overview', 'rewards' => 'Rewards', 'tables' => 'Tables', 'queries' => 'Queries', 'views' => 'Views', 'triggers' => 'Triggers'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>ConcertTicketDB Manager</title>
<style>
    * { box-sizing: border-box; }
    body { margin: 0; background: #008080; color: #000; font: 12px/1.35 "Courier New", Courier, monospace; }
    .app { display: grid; grid-template-columns: 170px 1fr; gap: 8px; padding: 8px; align-items: start; }
    .win { background: #c0c0c0; border: 2px solid; border-color: #fff #404040 #404040 #fff; box-shadow: 1px 1px 0 #000; margin-bottom: 8px; }
    .win > h2 { margin: 0; padding: 2px 6px; background: linear-gradient(90deg, #000080, #1084d0); color: #fff; font-size: 12px; letter-spacing: .5px; }
    .win .body { padding: 6px; }
    .side { position: sticky; top: 8px; }
    .side a { display: block; padding: 3px 8px; color: #000; text-decoration: none; border: 1px solid transparent; }
    .side a:hover { border-color: #fff #404040 #404040 #fff; }
    .side a.on { background: #000080; color: #fff; }
    .sunken { background: #fff; border: 2px solid; border-color: #404040 #fff #fff #404040; overflow: auto; max-height: 420px; }
    table.grid { border-collapse: collapse; width: 100%; }
    .grid th, .grid td { border: 1px solid #a0a0a0; padding: 1px 6px; text-align: left; white-space: nowrap; vertical-align: top; }
    .grid td.wrap { white-space: normal; min-width: 240px; }
    .grid th { background: #c0c0c0; position: sticky; top: 0; }
    .grid tr:nth-child(even) td { background: #f0f0f0; }
    .act form { display: inline; }
    .btn, button { font: inherit; background: #c0c0c0; color: #000; border: 2px solid; border-color: #fff #404040 #404040 #fff; padding: 0 8px; cursor: pointer; text-decoration: none; display: inline-block; line-height: 1.4; }
    .btn:active, button:active { border-color: #404040 #fff #fff #404040; }
    .btn.danger { color: #a00000; }
    .navhead { margin: 6px 0 2px; padding: 1px 8px; font-size: 11px; color: #404040; border-top: 1px solid #808080; border-bottom: 1px solid #fff; text-transform: uppercase; }
    .chips { display: flex; flex-wrap: wrap; gap: 4px; margin-bottom: 4px; min-height: 22px; }
    .chip { background: #fff; border: 2px solid; border-color: #404040 #fff #fff #404040; padding: 0 4px 0 6px; display: inline-flex; gap: 6px; align-items: center; }
    .chip button { border: none; background: none; padding: 0 2px; font-weight: bold; color: #a00000; }
    .chip.new { background: #ffffc0; }
    .badge { display: inline-block; padding: 0 6px; border: 1px solid #000; font-weight: bold; }
    .badge.upcoming { background: #c8f7c8; }
    .badge.soldout { background: #ffc8c8; }
    .badge.past { background: #d8d8d8; color: #505050; }
    .artists span { display: inline-block; background: #e8e8ff; border: 1px solid #808080; padding: 0 4px; margin: 1px 2px 1px 0; }
    tr.pastrow td { color: #707070; }
    summary.bigbtn { font: inherit; background: #c0c0c0; border: 2px solid; border-color: #fff #404040 #404040 #fff; padding: 2px 10px; cursor: pointer; display: inline-block; font-weight: bold; margin: 0 0 6px; }
    .formgrid { display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 6px 14px; margin-bottom: 6px; }
    input[type=date], input[type=time] { font: inherit; background: #fff; border: 2px solid; border-color: #404040 #fff #fff #404040; padding: 1px 4px; width: 100%; }
    .rolebadge { text-align: center; font-weight: bold; padding: 2px; margin-bottom: 4px; border: 2px solid; border-color: #404040 #fff #fff #404040; background: #fff; }
    .rolebadge.manager { color: #a00000; }
    .rolebadge.staff { color: #006000; }
    input[type=text], input[type=number], input[type=password], select, textarea { font: inherit; background: #fff; border: 2px solid; border-color: #404040 #fff #fff #404040; padding: 1px 4px; width: 100%; }
    select { width: auto; min-width: 180px; }
    textarea { resize: vertical; }
    .fields { display: grid; grid-template-columns: repeat(auto-fill, minmax(170px, 1fr)); gap: 4px 10px; margin-bottom: 6px; }
    .fields span { display: block; font-weight: bold; }
    .msg { padding: 3px 8px; margin-bottom: 6px; border: 1px solid #000; }
    .msg.ok { background: #c8f7c8; }
    .msg.err { background: #ffc8c8; }
    .desc, .hint { color: #404040; margin: 0 0 6px; }
    .hint { margin-left: 8px; }
    .null { color: #888; }
    pre { background: #fff; border: 2px solid; border-color: #404040 #fff #fff #404040; padding: 4px; margin: 4px 0; overflow: auto; white-space: pre-wrap; }
    details summary { cursor: pointer; margin-top: 6px; }
    .row { display: flex; gap: 6px; align-items: center; flex-wrap: wrap; }
    .field { margin-bottom: 6px; } .field > span { display: block; font-weight: bold; }
    @media (max-width: 700px) { .app { grid-template-columns: 1fr; } .side { position: static; } }
</style>
</head>
<body>
<div class="app">

    <!-- SIDEBAR -->
    <div class="win side">
        <h2>ConcertDB.exe</h2>
        <div class="body" style="padding:4px;">
            <?php foreach ($navMain as $k => $label): ?>
                <a href="index.php?page=<?= $k ?>" class="<?= $page === $k ? 'on' : '' ?>">&gt; <?= $label ?></a>
            <?php endforeach; ?>
            <?php if (isManager()): ?>
                <div class="navhead">Admin tools</div>
                <?php foreach ($navAdmin as $k => $label): ?>
                    <a href="index.php?page=<?= $k ?>" class="<?= $page === $k ? 'on' : '' ?>">&gt; <?= $label ?></a>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>

        <h2 style="margin-top:4px;">Role</h2>
        <div class="body">
            <div class="rolebadge <?= roleName() ?>"><?= strtoupper(roleName()) ?></div>
            <form method="post" action="index.php">
                <?php if (isManager()): ?>
                    <input type="hidden" name="do" value="role_staff">
                    <button class="btn" style="width:100%;">Switch to Staff</button>
                <?php else: ?>
                    <input type="hidden" name="do" value="role_manager">
                    <input type="password" name="password" placeholder="manager password" autocomplete="off" style="margin-bottom:4px;">
                    <button class="btn" style="width:100%;">Switch to Manager</button>
                <?php endif; ?>
            </form>
        </div>
    </div>

    <!-- MAIN -->
    <div>
    <?php if ($dbWarn): ?><div class="msg err"><?= h($dbWarn) ?></div><?php endif; ?>
    <?php foreach ($flashes as $f): ?>
        <div class="msg <?= $f[0] === 'ok' ? 'ok' : 'err' ?>"><?= h($f[1]) ?></div>
    <?php endforeach; ?>

<?php /* ===================== EVENTS ===================== */ if ($page === 'events'):
    $evState  = trim($_GET['state'] ?? '');
    $evArtist = (int)($_GET['artist'] ?? 0);
    $fq = evFilterQs($evState, $evArtist);

    // dropdown data
    $stateList = array_column($conn->query("SELECT DISTINCT state FROM Venue WHERE state IS NOT NULL ORDER BY state")->fetch_all(MYSQLI_ASSOC), 'state');
    $perfList  = $conn->query("SELECT performer_id, performer_name FROM Performer ORDER BY performer_name")->fetch_all(MYSQLI_ASSOC);
    $venueList = $conn->query("SELECT venue_id, venue_name, city, state FROM Venue ORDER BY state, venue_name")->fetch_all(MYSQLI_ASSOC);
    $perfMap = [];
    foreach ($perfList as $p) $perfMap[lc($p['performer_name'])] = ['id' => (int)$p['performer_id'], 'name' => $p['performer_name']];

    // events (with optional filters)
    $where = []; $params = []; $types = '';
    if ($evState !== '') { $where[] = 'v.state = ?'; $params[] = $evState; $types .= 's'; }
    if ($evArtist > 0) {
        $where[] = 'EXISTS (SELECT 1 FROM Concert_Performer x WHERE x.concert_id = c.concert_id AND x.performer_id = ?)';
        $params[] = $evArtist; $types .= 'i';
    }
    $evSql = "SELECT c.concert_id, c.concert_date, c.start_time, c.sold_out,
                     v.venue_name, v.city, v.state,
                     (SELECT COUNT(*) FROM Ticket t WHERE t.concert_id = c.concert_id AND t.booking_id IS NOT NULL) AS sold,
                     (SELECT COUNT(*) FROM Ticket t2 WHERE t2.concert_id = c.concert_id) AS listed,
                     GROUP_CONCAT(p.performer_name ORDER BY p.performer_name SEPARATOR '|') AS artists
              FROM Concert c
              JOIN Venue v ON v.venue_id = c.venue_id
              LEFT JOIN Concert_Performer cp ON cp.concert_id = c.concert_id
              LEFT JOIN Performer p ON p.performer_id = cp.performer_id
              " . ($where ? 'WHERE ' . implode(' AND ', $where) : '') . "
              GROUP BY c.concert_id, c.concert_date, c.start_time, c.sold_out, v.venue_name, v.city, v.state
              ORDER BY c.concert_date, c.start_time";
    if ($params) {
        $st = $conn->prepare($evSql);
        $st->bind_param($types, ...$params);
        $st->execute();
        $events = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    } else {
        $events = $conn->query($evSql)->fetch_all(MYSQLI_ASSOC);
    }
    $totalEvents = (int)$conn->query("SELECT COUNT(*) AS c FROM Concert")->fetch_assoc()['c'];

    // add / edit form values
    $ev = ['concert_id' => 0, 'concert_date' => '', 'start_time' => '20:00', 'venue_id' => 0, 'artists' => []];
    $editing = false;
    $editId = (int)($_GET['edit'] ?? 0);
    if ($editId > 0) {
        $st = $conn->prepare("SELECT concert_id, concert_date, start_time, venue_id FROM Concert WHERE concert_id = ?");
        $st->bind_param("i", $editId); $st->execute();
        $row = $st->get_result()->fetch_assoc();
        if ($row) {
            $editing = true;
            $ev = ['concert_id' => (int)$row['concert_id'], 'concert_date' => $row['concert_date'],
                   'start_time' => substr($row['start_time'], 0, 5), 'venue_id' => (int)$row['venue_id'], 'artists' => []];
            $st = $conn->prepare("SELECT p.performer_id AS id, p.performer_name AS name
                                  FROM Concert_Performer cp JOIN Performer p ON p.performer_id = cp.performer_id
                                  WHERE cp.concert_id = ? ORDER BY p.performer_name");
            $st->bind_param("i", $editId); $st->execute();
            $ev['artists'] = $st->get_result()->fetch_all(MYSQLI_ASSOC);
        }
    }
    $today = strtotime('today');

    // ticket numbers shown in the add/edit form
    $tk = [];
    foreach ($TICKET_TYPES as $k => $label) $tk[$k] = ['total' => 0, 'sold' => 0, 'price' => $TICKET_DEFAULT_PRICE[$k]];
    if ($editing) {
        $st = $conn->prepare("SELECT LOWER(seat_type) AS t, COUNT(*) AS total, SUM(booking_id IS NOT NULL) AS sold, MAX(price) AS price
                              FROM Ticket WHERE concert_id = ? GROUP BY LOWER(seat_type)");
        $st->bind_param("i", $editId); $st->execute();
        foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
            if (isset($tk[$r['t']])) $tk[$r['t']] = ['total' => (int)$r['total'], 'sold' => (int)$r['sold'],
                                                     'price' => number_format((float)$r['price'], 2, '.', '')];
        }
    }

    // "View tickets" page for one event
    $tkEvent = null; $tkErr = '';
    $tkId = (int)($_GET['tickets'] ?? 0);
    if ($tkId > 0) {
        $st = $conn->prepare("SELECT c.concert_id, c.concert_date, c.start_time, v.venue_name, v.city, v.state
                              FROM Concert c JOIN Venue v ON v.venue_id = c.venue_id WHERE c.concert_id = ?");
        $st->bind_param("i", $tkId); $st->execute();
        $tkEvent = $st->get_result()->fetch_assoc() ?: null;
    }
    if ($tkEvent) {
        $tkAvail = $_GET['avail'] ?? 'all';
        if (!in_array($tkAvail, ['all', 'Sold', 'Available'], true)) $tkAvail = 'all';
        $tkType = lc($_GET['type'] ?? 'all');
        if (!in_array($tkType, ['all', 'regular', 'vip', 'floor'], true)) $tkType = 'all';
        $tkPerPage = 100;
        $tkPage = max(1, (int)($_GET['tpage'] ?? 1));
        $tkSummary = []; $tkRows = []; $tkCount = 0; $tkPages = 1;
        try {
            // totals per ticket type (uses the event_tickets view from the .sql file)
            $st = $conn->prepare("SELECT seat_type, COUNT(*) AS total, SUM(availability = 'Sold') AS sold, MIN(price) AS pmin, MAX(price) AS pmax
                                  FROM event_tickets WHERE concert_id = ?
                                  GROUP BY seat_type ORDER BY FIELD(LOWER(seat_type), 'regular', 'vip', 'floor'), seat_type");
            $st->bind_param("i", $tkId); $st->execute();
            $tkSummary = $st->get_result()->fetch_all(MYSQLI_ASSOC);

            $tw = 'concert_id = ?'; $tp = [$tkId]; $tt = 'i';
            if ($tkAvail !== 'all') { $tw .= ' AND availability = ?'; $tp[] = $tkAvail; $tt .= 's'; }
            if ($tkType !== 'all')  { $tw .= ' AND LOWER(seat_type) = ?'; $tp[] = $tkType; $tt .= 's'; }

            $st = $conn->prepare("SELECT COUNT(*) AS c FROM event_tickets WHERE $tw");
            $st->bind_param($tt, ...$tp); $st->execute();
            $tkCount = (int)$st->get_result()->fetch_assoc()['c'];
            $tkPages = max(1, (int)ceil($tkCount / $tkPerPage));
            $tkPage = min($tkPage, $tkPages);
            $off = ($tkPage - 1) * $tkPerPage;

            $st = $conn->prepare("SELECT * FROM event_tickets WHERE $tw
                                  ORDER BY FIELD(LOWER(seat_type), 'regular', 'vip', 'floor'), ticket_id
                                  LIMIT $tkPerPage OFFSET $off");
            $st->bind_param($tt, ...$tp); $st->execute();
            $tkRows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
        } catch (mysqli_sql_exception $e) {
            $tkErr = 'Could not read tickets (re-import the .sql file so the event_tickets view exists): ' . $e->getMessage();
        }
        $tkBase = 'index.php?page=events&tickets=' . $tkId . '&avail=' . urlencode($tkAvail) . '&type=' . urlencode($tkType) . $fq;
    }
?>
<?php if ($tkEvent): ?>
    <div class="win"><h2>Tickets :: Event #<?= (int)$tkEvent['concert_id'] ?></h2><div class="body">
        <p class="desc">
            <b><?= h(date('D, M j, Y', strtotime($tkEvent['concert_date']))) ?></b> at <?= h(date('g:i A', strtotime($tkEvent['start_time']))) ?>
            &middot; <?= h($tkEvent['venue_name']) ?>, <?= h($tkEvent['city'] . ', ' . trim($tkEvent['state'])) ?>
        </p>
        <a class="btn" href="index.php?page=events<?= h($fq) ?>">&lt; Back to events</a>
        <a class="btn" href="index.php?page=events&edit=<?= (int)$tkEvent['concert_id'] ?><?= h($fq) ?>#form">Edit event / ticket counts</a>
    </div></div>

    <?php if ($tkErr): ?><div class="msg err"><?= h($tkErr) ?></div><?php endif; ?>

    <div class="win"><h2>Ticket summary</h2><div class="body">
        <div class="sunken"><table class="grid">
            <tr><th>Type</th><th>Total</th><th>Sold</th><th>Available</th><th>Price</th></tr>
            <?php $sumT = 0; $sumS = 0; foreach ($tkSummary as $r): $sumT += (int)$r['total']; $sumS += (int)$r['sold']; ?>
                <tr>
                    <td><?= h($r['seat_type']) ?></td>
                    <td><?= (int)$r['total'] ?></td>
                    <td><?= (int)$r['sold'] ?></td>
                    <td><?= (int)$r['total'] - (int)$r['sold'] ?></td>
                    <td>$<?= h(number_format((float)$r['pmin'], 2)) ?><?= $r['pmin'] != $r['pmax'] ? ' - $' . h(number_format((float)$r['pmax'], 2)) : '' ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$tkSummary): ?><tr><td colspan="5">No tickets have been created for this event yet.</td></tr>
            <?php else: ?><tr><th>All</th><th><?= $sumT ?></th><th><?= $sumS ?></th><th><?= $sumT - $sumS ?></th><th></th></tr><?php endif; ?>
        </table></div>
    </div></div>

    <div class="win"><h2>All tickets :: <?= $tkCount ?> match</h2><div class="body">
        <form method="get" action="index.php" class="row" style="margin-bottom:6px;">
            <input type="hidden" name="page" value="events">
            <input type="hidden" name="tickets" value="<?= $tkId ?>">
            <input type="hidden" name="state" value="<?= h($evState) ?>">
            <input type="hidden" name="artist" value="<?= $evArtist ?>">
            <label>Show:
                <select name="avail" onchange="this.form.submit()">
                    <option value="all" <?= $tkAvail === 'all' ? 'selected' : '' ?>>All tickets</option>
                    <option value="Available" <?= $tkAvail === 'Available' ? 'selected' : '' ?>>Available only</option>
                    <option value="Sold" <?= $tkAvail === 'Sold' ? 'selected' : '' ?>>Sold only</option>
                </select>
            </label>
            <label>Type:
                <select name="type" onchange="this.form.submit()">
                    <option value="all" <?= $tkType === 'all' ? 'selected' : '' ?>>All types</option>
                    <?php foreach ($TICKET_TYPES as $k => $label): ?>
                        <option value="<?= $k ?>" <?= $tkType === $k ? 'selected' : '' ?>><?= h($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <button class="btn">Apply</button>
        </form>
        <div class="sunken"><table class="grid">
            <tr><th>Ticket #</th><th>Type</th><th>Seat</th><th>Price</th><th>Ticket status</th><th>Availability</th><th>Booking #</th><th>Booking ID</th></tr>
            <?php foreach ($tkRows as $r): $sold = $r['availability'] === 'Sold'; ?>
                <tr>
                    <td><?= (int)$r['ticket_id'] ?></td>
                    <td><?= h($r['seat_type']) ?></td>
                    <td><?= cell($r['seat_num']) ?></td>
                    <td>$<?= h(number_format((float)$r['price'], 2)) ?></td>
                    <td><?= h($r['ticket_status']) ?></td>
                    <td><span class="badge <?= $sold ? 'soldout' : 'upcoming' ?>"><?= h($r['availability']) ?></span></td>
                    <td><?= $sold ? h($r['booking_number']) : '-' ?></td>
                    <td><?= $sold ? h($r['booking_id']) : '-' ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$tkRows): ?><tr><td colspan="8">No tickets to show.</td></tr><?php endif; ?>
        </table></div>
        <?php if ($tkPages > 1): ?>
            <p class="desc" style="margin-top:6px;">
                Page <?= $tkPage ?> of <?= $tkPages ?>
                <?php if ($tkPage > 1): ?><a class="btn" href="<?= h($tkBase . '&tpage=' . ($tkPage - 1)) ?>">&lt; Prev</a><?php endif; ?>
                <?php if ($tkPage < $tkPages): ?><a class="btn" href="<?= h($tkBase . '&tpage=' . ($tkPage + 1)) ?>">Next &gt;</a><?php endif; ?>
            </p>
        <?php endif; ?>
    </div></div>

<?php else: ?>
    <div class="win"><h2>Find Events</h2><div class="body">
        <form method="get" action="index.php" class="row">
            <input type="hidden" name="page" value="events">
            <label>By state:
                <select name="state" onchange="this.form.submit()">
                    <option value="">All states</option>
                    <?php foreach ($stateList as $s): ?>
                        <option value="<?= h($s) ?>" <?= $s === $evState ? 'selected' : '' ?>><?= h(trim($s)) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>By artist:
                <select name="artist" onchange="this.form.submit()">
                    <option value="0">All artists</option>
                    <?php foreach ($perfList as $p): ?>
                        <option value="<?= (int)$p['performer_id'] ?>" <?= (int)$p['performer_id'] === $evArtist ? 'selected' : '' ?>><?= h($p['performer_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <button class="btn">Apply</button>
            <a class="btn" href="index.php?page=events">Clear filters</a>
        </form>
    </div></div>

    <div class="win"><h2>Events :: showing <?= count($events) ?> of <?= $totalEvents ?></h2><div class="body">
        <p class="desc">
            <?php if ($evState !== '' || $evArtist > 0): ?>
                Filtered
                <?php if ($evState !== ''): ?>by state <b><?= h(trim($evState)) ?></b><?php endif; ?>
                <?php if ($evState !== '' && $evArtist > 0): ?> and <?php endif; ?>
                <?php if ($evArtist > 0): foreach ($perfList as $p) if ((int)$p['performer_id'] === $evArtist) echo 'by artist <b>' . h($p['performer_name']) . '</b>'; endif; ?>.
            <?php else: ?>
                All events, soonest first.
            <?php endif; ?>
        </p>
        <div class="sunken"><table class="grid">
            <tr><th>#</th><th>Date</th><th>Time</th><th>Artists</th><th>Venue</th><th>Location</th><th>Tickets sold</th><th>Status</th><th>Actions</th></tr>
            <?php foreach ($events as $e):
                $ts = strtotime($e['concert_date']);
                $isPast = $ts < $today;
                $status = $isPast ? ['past', 'Past'] : ($e['sold_out'] ? ['soldout', 'Sold out'] : ['upcoming', 'Upcoming']);
            ?>
                <tr class="<?= $isPast ? 'pastrow' : '' ?>">
                    <td><?= (int)$e['concert_id'] ?></td>
                    <td><?= h(date('D, M j, Y', $ts)) ?></td>
                    <td><?= h(date('g:i A', strtotime($e['start_time']))) ?></td>
                    <td class="wrap artists">
                        <?php if ($e['artists'] === null || $e['artists'] === ''): ?><i class="null">none yet</i>
                        <?php else: foreach (explode('|', $e['artists']) as $a): ?><span><?= h($a) ?></span><?php endforeach; endif; ?>
                    </td>
                    <td><?= h($e['venue_name']) ?></td>
                    <td><?= h($e['city'] . ', ' . trim($e['state'])) ?></td>
                    <td><?= (int)$e['sold'] ?> / <?= (int)$e['listed'] ?></td>
                    <td><span class="badge <?= $status[0] ?>"><?= $status[1] ?></span></td>
                    <td class="act">
                        <a class="btn" href="index.php?page=events&tickets=<?= (int)$e['concert_id'] ?><?= h($fq) ?>">View tickets</a>
                        <a class="btn" href="index.php?page=events&edit=<?= (int)$e['concert_id'] ?><?= h($fq) ?>#form">Edit</a>
                        <form method="post" action="index.php" onsubmit="return confirm('Remove event #<?= (int)$e['concert_id'] ?>, its artist lineup and its unsold tickets?');">
                            <input type="hidden" name="do" value="ev_delete">
                            <input type="hidden" name="concert_id" value="<?= (int)$e['concert_id'] ?>">
                            <input type="hidden" name="f_state" value="<?= h($evState) ?>">
                            <input type="hidden" name="f_artist" value="<?= $evArtist ?>">
                            <button class="btn danger">Remove</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$events): ?><tr><td colspan="9">No events match.</td></tr><?php endif; ?>
        </table></div>
    </div></div>

    <div class="win" id="form"><h2><?= $editing ? 'Edit Event #' . (int)$ev['concert_id'] : 'Add Event' ?></h2><div class="body">
        <details <?= $editing ? 'open' : '' ?>>
            <summary class="bigbtn"><?= $editing ? 'Editing event #' . (int)$ev['concert_id'] : '+ Add new event' ?></summary>
            <form method="post" action="index.php" id="evForm">
                <input type="hidden" name="do" value="ev_save">
                <input type="hidden" name="concert_id" value="<?= (int)$ev['concert_id'] ?>">
                <input type="hidden" name="f_state" value="<?= h($evState) ?>">
                <input type="hidden" name="f_artist" value="<?= $evArtist ?>">

                <div class="formgrid">
                    <div class="field"><span>Date</span>
                        <input type="date" name="concert_date" value="<?= h($ev['concert_date']) ?>" required>
                    </div>
                    <div class="field"><span>Start time</span>
                        <input type="time" name="start_time" value="<?= h($ev['start_time']) ?>" step="900" required>
                    </div>
                    <div class="field"><span>Venue</span>
                        <select name="venue_id" required style="width:100%;">
                            <option value="">Choose a venue...</option>
                            <?php foreach ($venueList as $v): ?>
                                <option value="<?= (int)$v['venue_id'] ?>" <?= (int)$v['venue_id'] === $ev['venue_id'] ? 'selected' : '' ?>>
                                    <?= h($v['venue_name'] . ' - ' . $v['city'] . ', ' . trim($v['state'])) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="field"><span>Artists</span>
                    <div id="chips" class="chips"></div>
                    <div class="row">
                        <input type="text" id="artistInput" list="artistList" placeholder="Type to search artists, or a new name..." autocomplete="off" style="max-width:340px;">
                        <button type="button" class="btn" id="artistAdd">Add artist</button>
                    </div>
                    <datalist id="artistList">
                        <?php foreach ($perfList as $p): ?><option value="<?= h($p['performer_name']) ?>"></option><?php endforeach; ?>
                    </datalist>
                    <span class="hint" style="margin-left:0;">Pick an existing artist or type a new name (new artists are created automatically). Click a name's x to remove it.</span>
                </div>

                <div class="field"><span>Tickets available</span>
                    <table class="grid" style="width:auto;">
                        <tr><th>Type</th><th>Total tickets</th><?php if ($editing): ?><th>Already sold</th><?php endif; ?><th>Price each ($)</th></tr>
                        <?php foreach ($TICKET_TYPES as $k => $label): ?>
                            <tr>
                                <td><?= h($label) ?></td>
                                <td><input type="number" name="qty_<?= $k ?>" value="<?= (int)$tk[$k]['total'] ?>" min="<?= (int)$tk[$k]['sold'] ?>" step="1" style="width:100px;"></td>
                                <?php if ($editing): ?><td><?= (int)$tk[$k]['sold'] ?></td><?php endif; ?>
                                <td><input type="text" name="price_<?= $k ?>" value="<?= h($tk[$k]['price']) ?>" inputmode="decimal" style="width:90px;"></td>
                            </tr>
                        <?php endforeach; ?>
                    </table>
                    <span class="hint" style="margin-left:0;">
                        <?php if ($editing): ?>
                            Raise a total to create more tickets at the price shown; lower it to remove unsold tickets (sold ones can't be removed).
                        <?php else: ?>
                            Tickets are created with the event. Floor tickets get seat "FLOOR"; Regular and VIP seats are left empty (NULL).
                        <?php endif; ?>
                        The total can't exceed the venue's capacity.
                    </span>
                </div>

                <button class="btn" type="submit"><?= $editing ? 'Save changes' : 'Add event' ?></button>
                <?php if ($editing): ?><a class="btn" href="index.php?page=events<?= h($fq) ?>">Cancel</a><?php endif; ?>
                <span class="hint">Event # is assigned automatically.</span>
            </form>
        </details>
    </div></div>

    <script>
    (function () {
        var perf = <?= json_encode($perfMap, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        var initial = <?= json_encode($ev['artists'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        var chips = document.getElementById('chips');
        var input = document.getElementById('artistInput');
        var added = {};

        function addChip(token, label, key, isNew) {
            if (added[key]) return;
            added[key] = true;
            var chip = document.createElement('span');
            chip.className = 'chip' + (isNew ? ' new' : '');
            chip.appendChild(document.createTextNode(label));
            var x = document.createElement('button');
            x.type = 'button'; x.textContent = 'x'; x.title = 'Remove';
            var hid = document.createElement('input');
            hid.type = 'hidden'; hid.name = 'artists[]'; hid.value = token;
            x.onclick = function () { delete added[key]; chips.removeChild(chip); };
            chip.appendChild(x); chip.appendChild(hid);
            chips.appendChild(chip);
        }
        function addFromInput() {
            var v = input.value.trim();
            if (!v) return;
            var hit = perf[v.toLowerCase()];
            if (hit) addChip(String(hit.id), hit.name, 'id' + hit.id, false);
            else addChip('new:' + v, v + ' (new)', 'new' + v.toLowerCase(), true);
            input.value = '';
            input.focus();
        }
        document.getElementById('artistAdd').onclick = addFromInput;
        input.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); addFromInput(); } });
        input.addEventListener('change', function () { if (perf[input.value.trim().toLowerCase()]) addFromInput(); });
        document.getElementById('evForm').addEventListener('submit', function () { addFromInput(); });
        initial.forEach(function (a) { addChip(String(a.id), a.name, 'id' + a.id, false); });
    })();
    </script>
<?php endif; /* end events list vs. ticket view */ ?>

<?php /* ===================== MEMBERS ===================== */ elseif ($page === 'members'):
    $mQ    = trim($_GET['q'] ?? '');
    $mTier = (int)($_GET['tier'] ?? 0);
    $mfq   = memFilterQs($mQ, $mTier);

    $tierList = $conn->query("SELECT tier_id, tier_name, threshold FROM Reward_Tier ORDER BY threshold")->fetch_all(MYSQLI_ASSOC);
    $baseTierId = $tierList ? (int)$tierList[0]['tier_id'] : 0;

    // ---- one member's bookings page ----
    $mbMember = null;
    $mbId = (int)($_GET['bookings'] ?? 0);
    if ($mbId > 0) {
        $st = $conn->prepare("SELECT c.customer_id, c.name, c.age, c.sex, c.contact_number, rt.tier_name
                              FROM Customer c JOIN Reward_Tier rt ON rt.tier_id = c.tier_id WHERE c.customer_id = ?");
        $st->bind_param("i", $mbId); $st->execute();
        $mbMember = $st->get_result()->fetch_assoc() ?: null;
    }
    if ($mbMember) {
        $st = $conn->prepare("SELECT b.booking_id, b.booking_number, b.purchase_date, b.payment_method,
                                     COUNT(t.ticket_id) AS tickets, COALESCE(SUM(t.price), 0) AS total
                              FROM Booking b LEFT JOIN Ticket t ON t.booking_id = b.booking_id
                              WHERE b.customer_id = ?
                              GROUP BY b.booking_id, b.booking_number, b.purchase_date, b.payment_method
                              ORDER BY b.purchase_date DESC");
        $st->bind_param("i", $mbId); $st->execute();
        $mbBookings = $st->get_result()->fetch_all(MYSQLI_ASSOC);

        $st = $conn->prepare("SELECT t.ticket_id, t.seat_type, t.seat_num, t.price, t.ticket_status, b.booking_number,
                                     c.concert_id, c.concert_date, c.start_time, v.venue_name, v.city, v.state
                              FROM Booking b
                              JOIN Ticket t ON t.booking_id = b.booking_id
                              JOIN Concert c ON c.concert_id = t.concert_id
                              JOIN Venue v ON v.venue_id = c.venue_id
                              WHERE b.customer_id = ?
                              ORDER BY c.concert_date, c.start_time, t.ticket_id");
        $st->bind_param("i", $mbId); $st->execute();
        $mbTickets = $st->get_result()->fetch_all(MYSQLI_ASSOC);
        $mbSpent = 0.0; foreach ($mbBookings as $b) $mbSpent += (float)$b['total'];
    }

    // ---- members list (with optional search / tier filter) ----
    $mWhere = []; $mParams = []; $mTypes = '';
    if ($mQ !== '') {
        $like = '%' . addcslashes($mQ, '%_\\') . '%';
        $mWhere[] = '(c.name LIKE ? OR c.contact_number LIKE ? OR CAST(c.customer_id AS CHAR) LIKE ?)';
        array_push($mParams, $like, $like, $like); $mTypes .= 'sss';
    }
    if ($mTier > 0) { $mWhere[] = 'c.tier_id = ?'; $mParams[] = $mTier; $mTypes .= 'i'; }
    $mSql = "SELECT c.customer_id, c.name, c.age, c.sex, c.contact_number, c.tier_id, rt.tier_name,
                    (SELECT COUNT(*) FROM Booking b WHERE b.customer_id = c.customer_id) AS bookings,
                    (SELECT COUNT(*) FROM Booking b2 JOIN Ticket t ON t.booking_id = b2.booking_id
                      WHERE b2.customer_id = c.customer_id) AS tickets
             FROM Customer c
             JOIN Reward_Tier rt ON rt.tier_id = c.tier_id
             " . ($mWhere ? 'WHERE ' . implode(' AND ', $mWhere) : '') . "
             ORDER BY c.name, c.customer_id";
    if ($mParams) {
        $st = $conn->prepare($mSql);
        $st->bind_param($mTypes, ...$mParams); $st->execute();
        $members = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    } else {
        $members = $conn->query($mSql)->fetch_all(MYSQLI_ASSOC);
    }
    $totalMembers = (int)$conn->query("SELECT COUNT(*) AS c FROM Customer")->fetch_assoc()['c'];

    // ---- add / edit form values ----
    $mem = ['customer_id' => 0, 'name' => '', 'age' => '', 'sex' => '', 'contact_number' => '', 'tier_id' => $baseTierId];
    $mEditing = false;
    $mEditId = (int)($_GET['edit'] ?? 0);
    if ($mEditId > 0) {
        $st = $conn->prepare("SELECT customer_id, name, age, sex, contact_number, tier_id FROM Customer WHERE customer_id = ?");
        $st->bind_param("i", $mEditId); $st->execute();
        $row = $st->get_result()->fetch_assoc();
        if ($row) { $mEditing = true; $mem = $row; }
    }
    $sexOptions = ['Male', 'Female', 'Non-binary', 'Prefer not to say'];
    if ($mem['sex'] !== null && $mem['sex'] !== '' && !in_array($mem['sex'], $sexOptions, true)) $sexOptions[] = $mem['sex'];
?>
<?php if ($mbMember): ?>
    <div class="win"><h2>Member #<?= (int)$mbMember['customer_id'] ?> :: <?= h($mbMember['name']) ?></h2><div class="body">
        <p class="desc">
            Tier: <b><?= h($mbMember['tier_name']) ?></b>
            &middot; Phone: <?= $mbMember['contact_number'] === null ? '-' : h($mbMember['contact_number']) ?>
            &middot; Age: <?= $mbMember['age'] === null ? '-' : (int)$mbMember['age'] ?>
            &middot; <?= count($mbBookings) ?> booking(s), <?= count($mbTickets) ?> ticket(s), $<?= h(number_format($mbSpent, 2)) ?> total
        </p>
        <a class="btn" href="index.php?page=members<?= h($mfq) ?>">&lt; Back to members</a>
        <a class="btn" href="index.php?page=members&edit=<?= (int)$mbMember['customer_id'] ?><?= h($mfq) ?>#form">Edit member</a>
    </div></div>

    <div class="win"><h2>Bookings</h2><div class="body">
        <div class="sunken"><table class="grid">
            <tr><th>Booking #</th><th>Booking ID</th><th>Purchased</th><th>Payment</th><th>Tickets</th><th>Total</th></tr>
            <?php foreach ($mbBookings as $b): ?>
                <tr>
                    <td><?= h($b['booking_number']) ?></td>
                    <td><?= (int)$b['booking_id'] ?></td>
                    <td><?= $b['purchase_date'] === null ? '-' : h(date('M j, Y g:i A', strtotime($b['purchase_date']))) ?></td>
                    <td><?= cell($b['payment_method']) ?></td>
                    <td><?= (int)$b['tickets'] ?></td>
                    <td>$<?= h(number_format((float)$b['total'], 2)) ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$mbBookings): ?><tr><td colspan="6">This member has no bookings yet.</td></tr><?php endif; ?>
        </table></div>
    </div></div>

    <div class="win"><h2>Tickets</h2><div class="body">
        <div class="sunken"><table class="grid">
            <tr><th>Event #</th><th>Date</th><th>Time</th><th>Venue</th><th>Location</th><th>Type</th><th>Seat</th><th>Price</th><th>Status</th><th>Booking #</th></tr>
            <?php foreach ($mbTickets as $t): ?>
                <tr>
                    <td><?= (int)$t['concert_id'] ?></td>
                    <td><?= h(date('D, M j, Y', strtotime($t['concert_date']))) ?></td>
                    <td><?= h(date('g:i A', strtotime($t['start_time']))) ?></td>
                    <td><?= h($t['venue_name']) ?></td>
                    <td><?= h($t['city'] . ', ' . trim($t['state'])) ?></td>
                    <td><?= h($t['seat_type']) ?></td>
                    <td><?= cell($t['seat_num']) ?></td>
                    <td>$<?= h(number_format((float)$t['price'], 2)) ?></td>
                    <td><?= h($t['ticket_status']) ?></td>
                    <td><?= h($t['booking_number']) ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$mbTickets): ?><tr><td colspan="10">No tickets.</td></tr><?php endif; ?>
        </table></div>
    </div></div>

<?php else: ?>
    <div class="win"><h2>Find Members</h2><div class="body">
        <form method="get" action="index.php" class="row">
            <input type="hidden" name="page" value="members">
            <label>Search:
                <input type="text" name="q" value="<?= h($mQ) ?>" placeholder="name, phone or member #" style="width:220px;">
            </label>
            <label>Tier:
                <select name="tier" onchange="this.form.submit()">
                    <option value="0">All tiers</option>
                    <?php foreach ($tierList as $tr): ?>
                        <option value="<?= (int)$tr['tier_id'] ?>" <?= (int)$tr['tier_id'] === $mTier ? 'selected' : '' ?>><?= h($tr['tier_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <button class="btn">Search</button>
            <a class="btn" href="index.php?page=members">Clear</a>
        </form>
    </div></div>

    <div class="win"><h2>Members :: showing <?= count($members) ?> of <?= $totalMembers ?></h2><div class="body">
        <div class="sunken"><table class="grid">
            <tr><th>#</th><th>Name</th><th>Age</th><th>Sex</th><th>Phone</th><th>Tier</th><th>Tickets bought</th><th>Next tier</th><th>Bookings</th><th>Actions</th></tr>
            <?php foreach ($members as $m):
                $tk = (int)$m['tickets'];
                $nextTxt = 'Top tier';
                foreach ($tierList as $tr) {
                    if ((int)$tr['threshold'] > $tk) { $nextTxt = ((int)$tr['threshold'] - $tk) . ' more for ' . $tr['tier_name']; break; }
                }
            ?>
                <tr>
                    <td><?= (int)$m['customer_id'] ?></td>
                    <td><?= h($m['name']) ?></td>
                    <td><?= $m['age'] === null ? '<i class="null">-</i>' : (int)$m['age'] ?></td>
                    <td><?= cell($m['sex']) ?></td>
                    <td><?= cell($m['contact_number']) ?></td>
                    <td><span class="badge past"><?= h($m['tier_name']) ?></span></td>
                    <td><?= $tk ?></td>
                    <td><?= h($nextTxt) ?></td>
                    <td><?= (int)$m['bookings'] ?></td>
                    <td class="act">
                        <a class="btn" href="index.php?page=members&bookings=<?= (int)$m['customer_id'] ?><?= h($mfq) ?>">View bookings</a>
                        <a class="btn" href="index.php?page=members&edit=<?= (int)$m['customer_id'] ?><?= h($mfq) ?>#form">Edit</a>
                        <form method="post" action="index.php" onsubmit="return confirm('Remove member #<?= (int)$m['customer_id'] ?> (<?= h(addslashes($m['name'])) ?>)?');">
                            <input type="hidden" name="do" value="mem_delete">
                            <input type="hidden" name="customer_id" value="<?= (int)$m['customer_id'] ?>">
                            <input type="hidden" name="f_q" value="<?= h($mQ) ?>">
                            <input type="hidden" name="f_tier" value="<?= $mTier ?>">
                            <button class="btn danger">Remove</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$members): ?><tr><td colspan="10">No members match.</td></tr><?php endif; ?>
        </table></div>
    </div></div>

    <div class="win" id="form"><h2><?= $mEditing ? 'Edit Member #' . (int)$mem['customer_id'] : 'Add Member' ?></h2><div class="body">
        <details <?= $mEditing ? 'open' : '' ?>>
            <summary class="bigbtn"><?= $mEditing ? 'Editing member #' . (int)$mem['customer_id'] : '+ Add new member' ?></summary>
            <form method="post" action="index.php">
                <input type="hidden" name="do" value="mem_save">
                <input type="hidden" name="customer_id" value="<?= (int)$mem['customer_id'] ?>">
                <input type="hidden" name="f_q" value="<?= h($mQ) ?>">
                <input type="hidden" name="f_tier" value="<?= $mTier ?>">

                <div class="formgrid">
                    <div class="field"><span>Name</span>
                        <input type="text" name="name" value="<?= h($mem['name']) ?>" maxlength="100" required>
                    </div>
                    <div class="field"><span>Age</span>
                        <input type="number" name="age" value="<?= h($mem['age'] ?? '') ?>" min="0" max="120" step="1">
                    </div>
                    <div class="field"><span>Sex</span>
                        <select name="sex" style="width:100%;">
                            <option value="">-</option>
                            <?php foreach ($sexOptions as $so): ?>
                                <option <?= $so === $mem['sex'] ? 'selected' : '' ?>><?= h($so) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field"><span>Phone</span>
                        <input type="text" name="contact_number" value="<?= h($mem['contact_number'] ?? '') ?>" inputmode="tel" maxlength="20" placeholder="e.g. 815 404 3782">
                    </div>
                    <div class="field"><span>Reward tier</span>
                        <?php if (isManager()): ?>
                            <select name="tier_id" style="width:100%;" required>
                                <?php foreach ($tierList as $tr): ?>
                                    <option value="<?= (int)$tr['tier_id'] ?>" <?= (int)$tr['tier_id'] === (int)$mem['tier_id'] ? 'selected' : '' ?>>
                                        <?= h($tr['tier_name']) ?> (<?= (int)$tr['threshold'] ?>+ tickets)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        <?php else:
                            $shownTier = $tierList ? $tierList[0]['tier_name'] : '-';
                            if ($mEditing) foreach ($tierList as $tr) if ((int)$tr['tier_id'] === (int)$mem['tier_id']) $shownTier = $tr['tier_name'];
                        ?>
                            <input type="text" value="<?= h($shownTier) ?>" disabled>
                            <span class="hint" style="margin-left:0;"><?= $mEditing ? 'Only a manager can change a member\'s tier.' : 'New members start at the base tier.' ?></span>
                        <?php endif; ?>
                    </div>
                </div>

                <button class="btn" type="submit"><?= $mEditing ? 'Save changes' : 'Add member' ?></button>
                <?php if ($mEditing): ?><a class="btn" href="index.php?page=members<?= h($mfq) ?>">Cancel</a><?php endif; ?>
                <span class="hint">Member # is assigned automatically. Tiers also upgrade on their own as a member buys tickets.</span>
            </form>
        </details>
    </div></div>
<?php endif; /* end members list vs. bookings page */ ?>

<?php /* ===================== REWARDS (admin) ===================== */ elseif ($page === 'rewards'):
    $tiers = $conn->query("SELECT rt.tier_id, rt.tier_name, rt.threshold, rt.perk, COUNT(c.customer_id) AS members
                           FROM Reward_Tier rt LEFT JOIN Customer c ON c.tier_id = rt.tier_id
                           GROUP BY rt.tier_id, rt.tier_name, rt.threshold, rt.perk
                           ORDER BY rt.threshold")->fetch_all(MYSQLI_ASSOC);
    $tEditing = false;
    $tf = ['tier_id' => 0, 'tier_name' => '', 'threshold' => '', 'perk' => ''];
    $tEditId = (int)($_GET['edit'] ?? 0);
    if ($tEditId > 0) foreach ($tiers as $r) if ((int)$r['tier_id'] === $tEditId) { $tEditing = true; $tf = $r; }
    $tBase = $tEditing && (string)$tf['threshold'] === '0';
?>
    <div class="win"><h2>Reward Tiers :: <?= count($tiers) ?></h2><div class="body">
        <p class="desc">Members move up to the highest tier whose minimum they've reached as they buy tickets.</p>
        <div class="sunken"><table class="grid">
            <tr><th>#</th><th>Name</th><th>Minimum tickets</th><th>Benefits</th><th>Members</th><th>Actions</th></tr>
            <?php foreach ($tiers as $r): $isBase = (int)$r['threshold'] === 0; ?>
                <tr>
                    <td><?= (int)$r['tier_id'] ?></td>
                    <td><?= h($r['tier_name']) ?><?= $isBase ? ' <span class="badge past">base</span>' : '' ?></td>
                    <td><?= (int)$r['threshold'] ?></td>
                    <td class="wrap"><?= cell($r['perk']) ?></td>
                    <td><?= (int)$r['members'] ?></td>
                    <td class="act">
                        <a class="btn" href="index.php?page=rewards&edit=<?= (int)$r['tier_id'] ?>#form">Edit</a>
                        <?php if (!$isBase): ?>
                        <form method="post" action="index.php" onsubmit="return confirm('Remove the tier &quot;<?= h(addslashes($r['tier_name'])) ?>&quot;?');">
                            <input type="hidden" name="do" value="tier_delete">
                            <input type="hidden" name="tier_id" value="<?= (int)$r['tier_id'] ?>">
                            <button class="btn danger">Remove</button>
                        </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$tiers): ?><tr><td colspan="6">No tiers yet.</td></tr><?php endif; ?>
        </table></div>
    </div></div>

    <div class="win" id="form"><h2><?= $tEditing ? 'Edit Tier #' . (int)$tf['tier_id'] : 'Add Tier' ?></h2><div class="body">
        <details <?= $tEditing ? 'open' : '' ?>>
            <summary class="bigbtn"><?= $tEditing ? 'Editing tier #' . (int)$tf['tier_id'] : '+ Add new tier' ?></summary>
            <form method="post" action="index.php">
                <input type="hidden" name="do" value="tier_save">
                <input type="hidden" name="tier_id" value="<?= (int)$tf['tier_id'] ?>">
                <div class="formgrid">
                    <div class="field"><span>Tier name</span>
                        <input type="text" name="tier_name" value="<?= h($tf['tier_name']) ?>" maxlength="100" required>
                    </div>
                    <div class="field"><span>Minimum tickets</span>
                        <input type="number" name="threshold" value="<?= h($tf['threshold']) ?>" min="0" step="1" required <?= $tBase ? 'readonly' : '' ?>>
                        <?php if ($tBase): ?><span class="hint" style="margin-left:0;">The base tier stays at 0.</span><?php endif; ?>
                    </div>
                </div>
                <div class="field"><span>Benefits</span>
                    <input type="text" name="perk" value="<?= h($tf['perk'] ?? '') ?>" maxlength="250" placeholder="e.g. 10% off every ticket purchase">
                </div>
                <button class="btn" type="submit"><?= $tEditing ? 'Save changes' : 'Add tier' ?></button>
                <?php if ($tEditing): ?><a class="btn" href="index.php?page=rewards">Cancel</a><?php endif; ?>
                <span class="hint">Tier # is assigned automatically.</span>
            </form>
        </details>
    </div></div>

    <div class="win"><h2>Good to know</h2><div class="body">
        <p class="desc">
            Every tier needs its own minimum, and one tier must stay at 0 tickets (new members start there).
            A tier can't be removed while members are on it.
            Changing a minimum doesn't move existing members right away: they change tier the next time they buy tickets,
            or a manager can set it by hand on the Members page.
        </p>
    </div></div>

<?php /* ===================== OVERVIEW (admin) ===================== */ elseif ($page === 'home'):
    $sel = $_GET['table'] ?? '';
    if (!in_array($sel, $tables, true)) $sel = in_array('Concert', $tables) ? 'Concert' : ($tables[0] ?? '');
    $views = listViews($conn);
    $viewName = $_GET['view'] ?? '';
?>
    <div class="win"><h2>Saved Queries</h2><div class="body">
        <?php queryList($conn, 'home', false, $sel); ?>
    </div></div>
    <?php
    if ($runId && ($q = getSavedQuery($conn, $runId))) {
        resultWin($q['label'], $q['description'], $q['sql_text'], runSql($conn, $q['sql_text']));
    }
    ?>

    <div class="win"><h2>Saved Views</h2><div class="body">
        <div class="sunken"><table class="grid">
            <tr><th>View</th><th>Actions</th></tr>
            <?php foreach ($views as $v): ?>
                <tr><td><?= h($v) ?></td><td class="act"><a class="btn" href="index.php?page=home&view=<?= urlencode($v) ?>&table=<?= urlencode($sel) ?>#results">Open</a></td></tr>
            <?php endforeach; ?>
            <?php if (!$views): ?><tr><td colspan="2">No views.</td></tr><?php endif; ?>
        </table></div>
    </div></div>
    <?php
    if ($viewName && in_array(strtolower($viewName), array_map('strtolower', $views)) && ident($viewName)) {
        resultWin("View: $viewName", "Current contents of the view.", "SELECT * FROM `$viewName`;", runSql($conn, "SELECT * FROM `$viewName`"));
    }
    ?>

    <div class="win"><h2>Tables</h2><div class="body">
        <form method="get" action="index.php" class="row">
            <input type="hidden" name="page" value="home">
            <span>Select table:</span>
            <select name="table" onchange="this.form.submit()">
                <?php foreach ($tables as $t): ?><option <?= $t === $sel ? 'selected' : '' ?>><?= h($t) ?></option><?php endforeach; ?>
            </select>
            <button class="btn">Go</button>
        </form>
    </div></div>
    <?php if ($sel) recordsPanel($conn, $sel, 'home'); ?>

<?php /* ===================== TABLES ===================== */ elseif ($page === 'tables'):
    $sel = $_GET['table'] ?? '';
    if (!in_array($sel, $tables, true)) $sel = '';
?>
    <div class="win"><h2>All Tables</h2><div class="body">
        <div class="sunken"><table class="grid">
            <tr><th>Table</th><th>Columns</th><th>Rows</th><th>Actions</th></tr>
            <?php foreach ($tables as $t):
                $n = (int)$conn->query("SELECT COUNT(*) AS c FROM `$t`")->fetch_assoc()['c'];
                $nc = count(getCols($conn, $t)[0]); ?>
                <tr<?= $t === $sel ? ' style="background:#ffffa0"' : '' ?>>
                    <td><?= h($t) ?></td><td><?= $nc ?></td><td><?= $n ?></td>
                    <td class="act">
                        <a class="btn" href="index.php?page=tables&table=<?= urlencode($t) ?>#rec">Open</a>
                        <?php if (isManager()): ?>
                        <form method="post" action="index.php" onsubmit="return confirm('DROP table <?= h($t) ?> and all its data?');">
                            <input type="hidden" name="do" value="table_drop"><input type="hidden" name="table" value="<?= h($t) ?>">
                            <button class="btn danger">Drop</button>
                        </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
        </table></div>
    </div></div>

    <?php if (isManager()): ?>
    <div class="win"><h2>New Table</h2><div class="body">
        <form method="post" action="index.php">
            <input type="hidden" name="do" value="table_create">
            <p class="desc">Enter a full CREATE TABLE statement.</p>
            <textarea name="ddl" rows="5" placeholder="CREATE TABLE Example (id INT PRIMARY KEY, name VARCHAR(100));"></textarea>
            <p><button class="btn">Create Table</button></p>
        </form>
    </div></div>
    <?php endif; ?>

    <?php if ($sel) recordsPanel($conn, $sel, 'tables'); ?>

<?php /* ===================== QUERIES ===================== */ elseif ($page === 'queries'):
    $editQ = null;
    if (isManager() && isset($_GET['edit'])) $editQ = getSavedQuery($conn, (int)$_GET['edit']);
    if ($adhoc !== null) {
        $fv = ['query_id' => (int)($_POST['query_id'] ?? 0), 'label' => $_POST['label'] ?? '', 'description' => $_POST['description'] ?? '', 'sql_text' => $adhocSql];
    } elseif ($editQ) {
        $fv = $editQ;
    } else {
        $fv = ['query_id' => 0, 'label' => '', 'description' => '', 'sql_text' => ''];
    }
?>
    <div class="win"><h2>Saved Queries</h2><div class="body">
        <?php queryList($conn, 'queries', true, ''); ?>
    </div></div>
    <?php
    if ($adhoc !== null) {
        resultWin('Result (not saved)', '', $adhocSql, $adhoc);
    } elseif ($runId && ($q = getSavedQuery($conn, $runId))) {
        resultWin($q['label'], $q['description'], $q['sql_text'], runSql($conn, $q['sql_text']));
    }
    ?>
    <?php if (isManager()): ?>
    <div class="win" id="form"><h2><?= $fv['query_id'] ? 'Edit Query #' . (int)$fv['query_id'] : 'New Query' ?></h2><div class="body">
        <form method="post" action="index.php?page=queries">
            <input type="hidden" name="query_id" value="<?= (int)$fv['query_id'] ?>">
            <div class="field"><span>Name</span><input type="text" name="label" value="<?= h($fv['label']) ?>"></div>
            <div class="field"><span>Description</span><input type="text" name="description" value="<?= h($fv['description']) ?>"></div>
            <div class="field"><span>SQL</span><textarea name="sql_text" rows="8"><?= h($fv['sql_text']) ?></textarea></div>
            <button class="btn" name="do" value="query_save">Save</button>
            <button class="btn" name="do" value="query_run">Run only (don't save)</button>
            <?php if ($fv['query_id']): ?><a class="btn" href="index.php?page=queries">Cancel</a><?php endif; ?>
        </form>
    </div></div>
    <?php endif; ?>

<?php /* ===================== VIEWS ===================== */ elseif ($page === 'views'):
    $views = listViews($conn);
    $viewName = $_GET['view'] ?? '';
    $editV = isManager() ? ($_GET['edit'] ?? '') : '';
    $fvName = ''; $fvSql = ''; $fvOrig = '';
    if ($editV && in_array(strtolower($editV), array_map('strtolower', $views)) && ident($editV)) {
        $st = $conn->prepare("SELECT VIEW_DEFINITION FROM information_schema.VIEWS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
        $st->bind_param("s", $editV);
        $st->execute();
        $d = $st->get_result()->fetch_assoc();
        $fvName = $editV; $fvOrig = $editV; $fvSql = $d['VIEW_DEFINITION'] ?? '';
    }
?>
    <div class="win"><h2>All Views</h2><div class="body">
        <div class="sunken"><table class="grid">
            <tr><th>View</th><th>Actions</th></tr>
            <?php foreach ($views as $v): ?>
                <tr><td><?= h($v) ?></td><td class="act">
                    <a class="btn" href="index.php?page=views&view=<?= urlencode($v) ?>#results">Open</a>
                    <?php if (isManager()): ?>
                    <a class="btn" href="index.php?page=views&edit=<?= urlencode($v) ?>#form">Edit</a>
                    <form method="post" action="index.php" onsubmit="return confirm('Drop view <?= h($v) ?>?');">
                        <input type="hidden" name="do" value="view_drop"><input type="hidden" name="name" value="<?= h($v) ?>">
                        <button class="btn danger">Drop</button>
                    </form>
                    <?php endif; ?>
                </td></tr>
            <?php endforeach; ?>
            <?php if (!$views): ?><tr><td colspan="2">No views.</td></tr><?php endif; ?>
        </table></div>
    </div></div>
    <?php
    if ($viewName && in_array(strtolower($viewName), array_map('strtolower', $views)) && ident($viewName)) {
        resultWin("View: $viewName", "Current contents of the view.", "SELECT * FROM `$viewName`;", runSql($conn, "SELECT * FROM `$viewName`"));
    }
    ?>
    <?php if (isManager()): ?>
    <div class="win" id="form"><h2><?= $fvOrig ? 'Edit View: ' . h($fvOrig) : 'New View' ?></h2><div class="body">
        <form method="post" action="index.php">
            <input type="hidden" name="do" value="view_save">
            <input type="hidden" name="orig" value="<?= h($fvOrig) ?>">
            <div class="field"><span>View name</span><input type="text" name="name" value="<?= h($fvName) ?>" <?= $fvOrig ? 'readonly' : '' ?>></div>
            <div class="field"><span>SELECT statement</span><textarea name="sql" rows="8" placeholder="SELECT ... FROM ..."><?= h($fvSql) ?></textarea></div>
            <button class="btn"><?= $fvOrig ? 'Save changes' : 'Create view' ?></button>
            <?php if ($fvOrig): ?><a class="btn" href="index.php?page=views">Cancel</a><?php endif; ?>
        </form>
    </div></div>
    <?php endif; ?>

<?php /* ===================== TRIGGERS ===================== */ elseif ($page === 'triggers'):
    $trigs = listTriggers($conn);
    $editT = ident($_GET['edit'] ?? '');
    $ddlText = ''; $origT = '';
    if ($editT) {
        try {
            $row = $conn->query("SHOW CREATE TRIGGER `$editT`")->fetch_assoc();
            $ddlText = preg_replace('/DEFINER=`[^`]*`@`[^`]*`\s*/', '', $row['SQL Original Statement'] ?? '');
            $origT = $editT;
        } catch (mysqli_sql_exception $e) {}
    }
?>
    <div class="win"><h2>All Triggers</h2><div class="body">
        <div class="sunken"><table class="grid">
            <tr><th>Name</th><th>When</th><th>Table</th><th>Body</th><th>Actions</th></tr>
            <?php foreach ($trigs as $t): ?>
                <tr>
                    <td><?= h($t['TRIGGER_NAME']) ?></td>
                    <td><?= h($t['ACTION_TIMING'] . ' ' . $t['EVENT_MANIPULATION']) ?></td>
                    <td><?= h($t['EVENT_OBJECT_TABLE']) ?></td>
                    <td class="wrap"><details><summary>show</summary><pre><?= h($t['ACTION_STATEMENT']) ?></pre></details></td>
                    <td class="act">
                        <a class="btn" href="index.php?page=triggers&edit=<?= urlencode($t['TRIGGER_NAME']) ?>#form">Edit</a>
                        <form method="post" action="index.php" onsubmit="return confirm('Drop trigger <?= h($t['TRIGGER_NAME']) ?>?');">
                            <input type="hidden" name="do" value="trigger_drop"><input type="hidden" name="name" value="<?= h($t['TRIGGER_NAME']) ?>">
                            <button class="btn danger">Drop</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$trigs): ?><tr><td colspan="5">No triggers.</td></tr><?php endif; ?>
        </table></div>
    </div></div>

    <div class="win" id="form"><h2><?= $origT ? 'Edit Trigger: ' . h($origT) : 'New Trigger' ?></h2><div class="body">
        <form method="post" action="index.php">
            <input type="hidden" name="do" value="trigger_save">
            <input type="hidden" name="orig" value="<?= h($origT) ?>">
            <p class="desc">Paste the full CREATE TRIGGER statement. No DELIMITER lines needed. Editing drops and recreates the trigger; if the new version fails, the original is restored.</p>
            <textarea name="ddl" rows="12" placeholder="CREATE TRIGGER my_trigger&#10;BEFORE INSERT ON Booking&#10;FOR EACH ROW&#10;BEGIN&#10;    ...&#10;END"><?= h($ddlText) ?></textarea>
            <p><button class="btn"><?= $origT ? 'Save changes' : 'Create trigger' ?></button>
            <?php if ($origT): ?><a class="btn" href="index.php?page=triggers">Cancel</a><?php endif; ?></p>
        </form>
    </div></div>
<?php endif; ?>

    </div>
</div>
</body>
</html>
