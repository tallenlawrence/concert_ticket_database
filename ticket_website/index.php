<?php
require_once 'db.php';
session_start();

/* ============================================================
   ACCESS CONTROL (roles: staff / manager)
   ------------------------------------------------------------
   - Staff and manager roles are selected directly by the password entered at login.
   - Manager = full access (uses the db.php connection).
   - Staff   = limited. Staff connects to MySQL as the limited user created at the
     bottom of the .sql file. What that user may read/write is set by a manager on
     the Permissions page (Admin tools), which runs GRANT / REVOKE on that user.
   ============================================================ */
define('MANAGER_PASS_SHA256', 'f8b6a971ee769eeb6134c9d6c18b07521fc6a2e1da7b1c7eb2f437d8c90027e3');
define('STAFF_PASS_SHA256', 'ab51b3e9fc4e8f168a13161af3deca3bfcab733d6fcaefb6cc9cc29500411664'); // Login password: Staff_pass_123
$STAFF_DB = ['user' => 'concert_staff', 'pass' => 'staff_pass_123'];

// Pages everyone can open. Managers also get the Admin tools (see the sidebar).
// Pages in the main menu. Managers always see all of them; staff only see the ones a manager turns on.
$STAFF_PAGES = ['events', 'members', 'rewards', 'employees', 'venues', 'artists'];
$ADMIN_PAGES = ['home', 'tables', 'permissions', 'triggers'];
// Which staff pages are on by default: none / read (view only) / write (view + add, edit, remove)
$DEFAULT_PAGES = ['events' => 'write', 'members' => 'write', 'rewards' => 'none', 'employees' => 'none', 'venues' => 'none', 'artists' => 'none'];
$PAGE_LEVELS = $DEFAULT_PAGES;   // replaced with the saved settings once the database is open

// Recommended staff access (used when the Permissions page is reset, and as a fallback if the
// staff database user is missing). 'read' = look only, 'write' = add / edit / remove rows.
$DEFAULT_ACCESS = [
    'reward_tier' => 'read',  'venue' => 'read',   'booking' => 'read',
    'concert' => 'write',     'concert_performer' => 'write', 'performer' => 'write',
    'ticket' => 'write',      'customer' => 'write',
    'employee' => 'none',
    'loyalty' => 'read',      'tier_summary' => 'read',       'event_tickets' => 'read',
];
// Columns staff can never update, even on a table they have write access to.
$STAFF_LOCKED_COLUMNS = ['customer' => ['tier_id']];
// Manager pages for Employees / Venues / Artists (one generic list + add/edit/remove page each).
// field types: text, int, dec (money), fk (pick from another table)
$ENT = [
    'employees' => [
        'table' => 'Employee', 'pk' => 'employee_id', 'label' => 'employee', 'plural' => 'Employees', 'order' => 'e.name',
        'select' => 'SELECT e.*, v.venue_name FROM Employee e JOIN Venue v ON v.venue_id = e.venue_id',
        'alias' => 'e', 'search' => ['e.name', 'e.role'], 'filter' => ['col' => 'e.venue_id', 'label' => 'Venue', 'kind' => 'venue'],
        'fields' => [
            ['name' => 'name', 'label' => 'Name', 'type' => 'text', 'max' => 100, 'req' => true],
            ['name' => 'role', 'label' => 'Role', 'type' => 'text', 'max' => 100, 'req' => true],
            ['name' => 'pay_per_concert', 'label' => 'Pay per concert ($)', 'type' => 'dec', 'req' => true, 'show' => 'money'],
            ['name' => 'venue_id', 'label' => 'Venue', 'type' => 'fk', 'req' => true, 'show' => 'venue_name'],
        ],
        'refs' => [],
    ],
    'venues' => [
        'table' => 'Venue', 'pk' => 'venue_id', 'label' => 'venue', 'plural' => 'Venues', 'order' => 'v.venue_name',
        'select' => 'SELECT v.* FROM Venue v',
        'alias' => 'v', 'search' => ['v.venue_name', 'v.city'], 'filter' => ['col' => 'v.state', 'label' => 'State', 'kind' => 'distinct'],
        'fields' => [
            ['name' => 'venue_name', 'label' => 'Venue name', 'type' => 'text', 'max' => 100, 'req' => true],
            ['name' => 'city', 'label' => 'City', 'type' => 'text', 'max' => 100, 'req' => false],
            ['name' => 'state', 'label' => 'State', 'type' => 'text', 'max' => 100, 'req' => false],
            ['name' => 'capacity', 'label' => 'Capacity', 'type' => 'int', 'req' => true],
            ['name' => 'fixed_cost', 'label' => 'Fixed cost ($)', 'type' => 'dec', 'req' => false, 'show' => 'money'],
        ],
        'counts' => [['n_events', 'Events', 'SELECT venue_id AS k, COUNT(*) AS c FROM Concert GROUP BY venue_id'],
                     ['n_employees', 'Employees', 'SELECT venue_id AS k, COUNT(*) AS c FROM Employee GROUP BY venue_id']],
        'refs' => [['Concert', 'venue_id', 'event(s)'], ['Employee', 'venue_id', 'employee(s)']],
    ],
    'artists' => [
        'table' => 'Performer', 'pk' => 'performer_id', 'label' => 'artist', 'plural' => 'Artists', 'order' => 'p.performer_name',
        'select' => 'SELECT p.* FROM Performer p',
        'alias' => 'p', 'search' => ['p.performer_name'], 'filter' => ['col' => 'p.genre', 'label' => 'Genre', 'kind' => 'distinct'],
        'fields' => [
            ['name' => 'performer_name', 'label' => 'Artist name', 'type' => 'text', 'max' => 100, 'req' => true],
            ['name' => 'genre', 'label' => 'Genre', 'type' => 'text', 'max' => 100, 'req' => false],
        ],
        'counts' => [['n_events', 'Events', 'SELECT performer_id AS k, COUNT(*) AS c FROM Concert_Performer GROUP BY performer_id']],
        'refs' => [['Concert_Performer', 'performer_id', 'event(s)']],
    ],
];
function entQs($q, $f) {
    $s = '';
    if ($q !== '') $s .= '&q=' . urlencode($q);
    if ($f !== '') $s .= '&f=' . urlencode($f);
    return $s;
}

// Relations each staff page must be able to READ (otherwise the page shows an "access limited" notice)
$PAGE_NEEDS = [
    'events'    => ['concert', 'venue', 'performer', 'concert_performer', 'ticket'],
    'members'   => ['customer', 'reward_tier', 'booking', 'ticket'],
    'rewards'   => ['reward_tier'],
    'employees' => ['employee', 'venue'],
    'venues'    => ['venue'],
    'artists'   => ['performer'],
];
// Relations a page needs WRITE access on for its add / edit / remove options
$PAGE_WRITE = [
    'events'    => ['concert', 'concert_performer', 'ticket'],
    'members'   => ['customer'],
    'rewards'   => ['reward_tier'],
    'employees' => ['employee'],
    'venues'    => ['venue'],
    'artists'   => ['performer'],
];
// Which pages use each relation (shown on the Permissions page)
$USED_BY = [
    'concert' => 'Events', 'venue' => 'Events, Venues, Employees', 'performer' => 'Events, Artists', 'concert_performer' => 'Events',
    'ticket' => 'Events, Members', 'event_tickets' => 'Events (View tickets)', 'customer' => 'Members',
    'reward_tier' => 'Members, Rewards', 'booking' => 'Members', 'employee' => 'Employees',
];
// Staff access levels read from the database: lowercase relation name => none|read|write
$ACCESS = [];

function isManager() { return ($_SESSION['role'] ?? 'staff') === 'manager'; }
function roleName()  { return isManager() ? 'manager' : 'staff'; }
function canRead($t) {
    global $ACCESS;
    return isManager() || (($ACCESS[strtolower($t)] ?? 'none') !== 'none');
}
function canWrite($t) {   // add + edit + remove rows
    global $ACCESS;
    return isManager() || (($ACCESS[strtolower($t)] ?? 'none') === 'write');
}
function canDelete() { return isManager(); }
// Page-level switches (set on the Permissions page) on top of the table permissions
function pageCanRead($p) {
    global $PAGE_LEVELS, $PAGE_NEEDS;
    return isManager() || (($PAGE_LEVELS[$p] ?? 'none') !== 'none' && !missingAccess($PAGE_NEEDS[$p] ?? ['-'], 'read'));
}
function pageCanWrite($p) {
    global $PAGE_LEVELS, $PAGE_WRITE;
    return isManager() || (pageCanRead($p) && ($PAGE_LEVELS[$p] ?? 'none') === 'write' && !missingAccess($PAGE_WRITE[$p] ?? ['-'], 'write'));
}
function loadPageLevels($conn) {
    global $DEFAULT_PAGES;
    $lv = $DEFAULT_PAGES;
    try {
        $conn->query("CREATE TABLE IF NOT EXISTS Staff_Page (page_name VARCHAR(30) PRIMARY KEY, access_level VARCHAR(5) NOT NULL)");
        foreach ($conn->query("SELECT page_name, access_level FROM Staff_Page")->fetch_all(MYSQLI_ASSOC) as $r) {
            if (isset($DEFAULT_PAGES[$r['page_name']]) && in_array($r['access_level'], ['none', 'read', 'write'], true)) $lv[$r['page_name']] = $r['access_level'];
        }
    } catch (mysqli_sql_exception $e) { /* keep the defaults */ }
    return $lv;
}
// What customers (members) may do on their side of the site. All on by default; set on the Permissions page.
$CUST_FEATURES = ['book' => 'Book tickets', 'bookings' => 'See their booking history', 'phone' => 'Change their phone number'];
$CUST_ON = ['book' => true, 'bookings' => true, 'phone' => true];
function custCan($f) { global $CUST_ON; return !empty($CUST_ON[$f]); }
function loadCustFeatures($conn) {
    global $CUST_FEATURES;
    $on = array_fill_keys(array_keys($CUST_FEATURES), true);
    try {
        foreach ($conn->query("SELECT page_name, access_level FROM Staff_Page WHERE page_name LIKE 'cust\\_%'")->fetch_all(MYSQLI_ASSOC) as $r) {
            $k = substr($r['page_name'], 5);
            if (isset($on[$k])) $on[$k] = ($r['access_level'] !== 'none');
        }
    } catch (mysqli_sql_exception $e) { /* keep the defaults */ }
    return $on;
}
function savePageLevels($conn, array $lv) {
    $conn->query("CREATE TABLE IF NOT EXISTS Staff_Page (page_name VARCHAR(30) PRIMARY KEY, access_level VARCHAR(5) NOT NULL)");
    $st = $conn->prepare("REPLACE INTO Staff_Page (page_name, access_level) VALUES (?, ?)");
    foreach ($lv as $name => $level) { $st->bind_param('ss', $name, $level); $st->execute(); }
}
// Names from $rels that the current user can't read / write
function missingAccess(array $rels, $mode) {
    $miss = [];
    foreach ($rels as $r) if (!($mode === 'write' ? canWrite($r) : canRead($r))) $miss[] = $r;
    return $miss;
}

if (!isset($_SESSION['role'])) $_SESSION['role'] = 'staff';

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
function listTriggers($conn) {
    $r = $conn->query("SELECT TRIGGER_NAME, ACTION_TIMING, EVENT_MANIPULATION, EVENT_OBJECT_TABLE, ACTION_STATEMENT
                       FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() ORDER BY TRIGGER_NAME");
    return $r->fetch_all(MYSQLI_ASSOC);
}

// Quote a table / column name for SQL
function bq($name) { return '`' . str_replace('`', '``', (string)$name) . '`'; }

// Pretty spelling for relation names (some servers store table names in lowercase)
function displayName($name) {
    static $known = ['Reward_Tier', 'Venue', 'Concert', 'Customer', 'Booking', 'Ticket', 'Performer',
                     'Concert_Performer', 'Employee', 'loyalty', 'tier_summary', 'event_tickets'];
    foreach ($known as $k) if (strcasecmp($k, $name) === 0) return $k;
    return $name;
}

// All tables and views in this database: [ ['name' => ..., 'type' => 'table'|'view'], ... ]
function listRelations($conn) {
    $out = [];
    $r = $conn->query("SELECT TABLE_NAME, TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_TYPE, TABLE_NAME");
    foreach ($r->fetch_all(MYSQLI_ASSOC) as $row) {
        if (in_array(strtolower($row['TABLE_NAME']), ['saved_query', 'staff_page'], true)) continue;   // left over from an older version
        $out[] = ['name' => $row['TABLE_NAME'], 'type' => $row['TABLE_TYPE'] === 'VIEW' ? 'view' : 'table'];
    }
    return $out;
}

// Primary key / foreign key facts about one table (keys are lowercase column names)
function keyInfo($conn, $table) {
    $info = ['pk' => [], 'fk' => [], 'refd' => []];
    $st = $conn->prepare("SELECT COLUMN_NAME, CONSTRAINT_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME
                          FROM information_schema.KEY_COLUMN_USAGE
                          WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = LOWER(?)");
    $st->bind_param("s", $table); $st->execute();
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        $c = strtolower($r['COLUMN_NAME']);
        if ($r['CONSTRAINT_NAME'] === 'PRIMARY') $info['pk'][$c] = true;
        elseif ($r['REFERENCED_TABLE_NAME'] !== null) $info['fk'][$c] = $r['REFERENCED_TABLE_NAME'] . '.' . $r['REFERENCED_COLUMN_NAME'];
    }
    $st = $conn->prepare("SELECT REFERENCED_COLUMN_NAME, TABLE_NAME
                          FROM information_schema.KEY_COLUMN_USAGE
                          WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_SCHEMA = DATABASE()
                            AND LOWER(REFERENCED_TABLE_NAME) = LOWER(?)");
    $st->bind_param("s", $table); $st->execute();
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $r) $info['refd'][strtolower($r['REFERENCED_COLUMN_NAME'])] = $r['TABLE_NAME'];
    return $info;
}

// Columns the Events / Members / Rewards pages read or write. Removing one would break the site.
$SITE_COLUMNS = [
    'concert'     => ['concert_date', 'start_time', 'sold_out'],
    'ticket'      => ['seat_type', 'seat_num', 'price', 'ticket_status'],
    'venue'       => ['venue_name', 'city', 'state', 'capacity', 'fixed_cost'],
    'performer'   => ['performer_name', 'genre'],
    'employee'    => ['name', 'role', 'pay_per_concert'],
    'customer'    => ['name', 'age', 'sex', 'contact_number'],
    'booking'     => ['booking_number', 'purchase_date', 'payment_method'],
    'reward_tier' => ['tier_name', 'threshold', 'perk'],
];

// Why a column may NOT be removed or renamed (empty string = it can be)
function columnLockReason($conn, $table, $col) {
    global $SITE_COLUMNS;
    $k = keyInfo($conn, $table);
    $c = strtolower($col);
    if (isset($k['pk'][$c]))   return 'it is part of the primary key.';
    if (isset($k['fk'][$c]))   return 'it is a foreign key (it points to ' . $k['fk'][$c] . ').';
    if (isset($k['refd'][$c])) return 'another table (' . $k['refd'][$c] . ') has a foreign key pointing at it.';
    if (in_array($c, $SITE_COLUMNS[strtolower($table)] ?? [], true)) return 'the Events / Members / Rewards pages use it.';
    return '';
}

// Split an ALTER TABLE statement into its comma-separated clauses (quote- and bracket-aware).
// Sets $err when the text has comments, extra statements or an unclosed quote.
function alterClauses($sql, &$err) {
    $err = '';
    $clauses = []; $cur = ''; $depth = 0; $q = '';
    $n = strlen($sql);
    for ($i = 0; $i < $n; $i++) {
        $ch = $sql[$i];
        if ($q !== '') {
            $cur .= $ch;
            if ($ch === '\\' && $q !== '`' && $i + 1 < $n) { $cur .= $sql[++$i]; continue; }
            if ($ch === $q) {
                if ($i + 1 < $n && $sql[$i + 1] === $q) $cur .= $sql[++$i];
                else $q = '';
            }
            continue;
        }
        if ($ch === "'" || $ch === '"' || $ch === '`') { $q = $ch; $cur .= $ch; continue; }
        if ($ch === '#' || ($ch === '-' && $i + 1 < $n && $sql[$i + 1] === '-') || ($ch === '/' && $i + 1 < $n && $sql[$i + 1] === '*')) {
            $err = 'Comments are not allowed in this box.'; return [];
        }
        if ($ch === ';') {
            if (trim(substr($sql, $i + 1)) !== '') { $err = 'Run one statement at a time.'; return []; }
            break;
        }
        if ($ch === '(') $depth++;
        if ($ch === ')') $depth--;
        if ($ch === ',' && $depth === 0) { $clauses[] = trim($cur); $cur = ''; continue; }
        $cur .= $ch;
    }
    if ($q !== '') { $err = 'A quote was never closed.'; return []; }
    $clauses[] = trim($cur);
    return $clauses;
}

// Check a hand-written ALTER TABLE for $table. Returns an error message, or '' when it is allowed.
// Primary keys and foreign keys can never be dropped (or renamed) from here.
function checkAlterSql($conn, $table, $sql) {
    $sql = trim($sql);
    if (!preg_match('/^ALTER\s+TABLE\s+(?:`((?:[^`]|``)+)`|([A-Za-z0-9_$]+))\s+(.+)$/is', $sql, $m)) {
        return 'The SQL must start with ALTER TABLE ' . bq($table) . ' followed by what to change.';
    }
    $named = $m[1] !== '' ? str_replace('``', '`', $m[1]) : $m[2];
    if (strcasecmp($named, $table) !== 0) return 'This box only changes ' . bq($table) . '. Use the box on that table\'s own page for other tables.';
    $err = '';
    $clauses = alterClauses($m[3], $err);
    if ($err !== '') return $err;

    $id = '(`(?:[^`]|``)+`|[A-Za-z0-9_$]+)';
    $unq = function ($x) { return $x !== '' && $x[0] === '`' ? str_replace('``', '`', substr($x, 1, -1)) : $x; };
    foreach ($clauses as $c) {
        $c = trim($c);
        if ($c === '') return 'There is nothing to change in that statement.';
        if (preg_match('/^DROP\s+PRIMARY\s+KEY\b/i', $c)) return 'Primary keys can\'t be removed.';
        if (preg_match('/^DROP\s+FOREIGN\s+KEY\b/i', $c)) return 'Foreign keys can\'t be removed.';
        if (preg_match('/^DROP\s+CONSTRAINT\s+' . $id . '/i', $c, $mm)) {
            $cn = $unq($mm[1]);
            $st = $conn->prepare("SELECT CONSTRAINT_TYPE FROM information_schema.TABLE_CONSTRAINTS
                                  WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = LOWER(?) AND CONSTRAINT_NAME = ?");
            $st->bind_param("ss", $table, $cn); $st->execute();
            $row = $st->get_result()->fetch_assoc();
            if ($row && in_array($row['CONSTRAINT_TYPE'], ['PRIMARY KEY', 'FOREIGN KEY'], true)) {
                return ($row['CONSTRAINT_TYPE'] === 'PRIMARY KEY' ? 'Primary' : 'Foreign') . ' keys can\'t be removed.';
            }
            continue;
        }
        if (preg_match('/^DROP\s+(?:INDEX|KEY)\s+' . $id . '/i', $c, $mm)) {
            if (strcasecmp($unq($mm[1]), 'PRIMARY') === 0) return 'Primary keys can\'t be removed.';
            continue;
        }
        if (preg_match('/^DROP\s+(?:CHECK|PARTITION)\b/i', $c)) continue;
        if (preg_match('/^DROP\s+(?:COLUMN\s+)?(?:IF\s+EXISTS\s+)?' . $id . '/i', $c, $mm)) {
            $col = $unq($mm[1]);
            $why = columnLockReason($conn, $table, $col);
            if ($why !== '') return 'Can\'t remove ' . bq($col) . ': ' . $why;
            continue;
        }
        if (preg_match('/^RENAME\s+(?:TO|AS)\b/i', $c)) return 'Renaming the table would break the site.';
        if (preg_match('/^RENAME\s+COLUMN\s+' . $id . '\s+TO\s+/i', $c, $mm)) {
            $why = columnLockReason($conn, $table, $unq($mm[1]));
            if ($why !== '') return 'Can\'t rename ' . bq($unq($mm[1])) . ': ' . $why;
            continue;
        }
        if (preg_match('/^CHANGE\s+(?:COLUMN\s+)?' . $id . '\s+' . $id . '/i', $c, $mm) && strcasecmp($unq($mm[1]), $unq($mm[2])) !== 0) {
            $why = columnLockReason($conn, $table, $unq($mm[1]));
            if ($why !== '') return 'Can\'t rename ' . bq($unq($mm[1])) . ': ' . $why;
        }
    }
    return '';
}

// What the staff database user can do on every table and view:
// lowercase name => ['level' => none|read|write, 'custom' => true when the grants don't match a level exactly]
function staffAccessDetail($conn, $user) {
    $grantee = "'" . $user . "'@'localhost'";
    $tp = []; $cp = [];
    $st = $conn->prepare("SELECT TABLE_NAME, PRIVILEGE_TYPE FROM information_schema.TABLE_PRIVILEGES WHERE GRANTEE = ? AND TABLE_SCHEMA = DATABASE()");
    $st->bind_param("s", $grantee); $st->execute();
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $r) $tp[strtolower($r['TABLE_NAME'])][$r['PRIVILEGE_TYPE']] = true;
    $st = $conn->prepare("SELECT TABLE_NAME, PRIVILEGE_TYPE FROM information_schema.COLUMN_PRIVILEGES WHERE GRANTEE = ? AND TABLE_SCHEMA = DATABASE()");
    $st->bind_param("s", $grantee); $st->execute();
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $r) $cp[strtolower($r['TABLE_NAME'])][$r['PRIVILEGE_TYPE']] = true;

    $out = [];
    foreach (listRelations($conn) as $rel) {
        $k = strtolower($rel['name']);
        $p = $tp[$k] ?? []; $c = $cp[$k] ?? [];
        $sel = isset($p['SELECT']);
        $upd = isset($p['UPDATE']) || isset($c['UPDATE']);
        $other = array_diff(array_keys($p), ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
        if ($sel && isset($p['INSERT']) && isset($p['DELETE']) && $upd) {
            $level = 'write'; $custom = count($p) + (isset($p['UPDATE']) ? 0 : 1) !== 4 || $other;
        } elseif ($sel) {
            $level = 'read'; $custom = count($p) !== 1 || $c;
        } else {
            $level = 'none'; $custom = $p || $c;
        }
        $out[$k] = ['level' => $level, 'custom' => (bool)$custom];
    }
    return $out;
}
function staffAccessLevels($conn, $user) {
    $out = [];
    foreach (staffAccessDetail($conn, $user) as $k => $d) $out[$k] = $d['level'];
    return $out;
}

// Set the staff database user's rights. $levels: relation name => none|read|write.
function applyStaffAccess($conn, $user, array $levels, array $isView) {
    global $STAFF_LOCKED_COLUMNS;
    $acct = bq($user) . '@' . bq('localhost');
    $db = bq($conn->query("SELECT DATABASE() AS d")->fetch_assoc()['d']);

    // 1. column-level rights are not removed by a table-level REVOKE, so remove them one by one
    $st = $conn->prepare("SELECT TABLE_NAME, COLUMN_NAME, PRIVILEGE_TYPE FROM information_schema.COLUMN_PRIVILEGES WHERE GRANTEE = ? AND TABLE_SCHEMA = DATABASE()");
    $grantee = "'" . $user . "'@'localhost'";
    $st->bind_param("s", $grantee); $st->execute();
    $touch = array_map('strtolower', array_keys($levels));
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        $priv = in_array($r['PRIVILEGE_TYPE'], ['SELECT', 'INSERT', 'UPDATE', 'REFERENCES'], true) ? $r['PRIVILEGE_TYPE'] : '';
        if ($priv === '' || !in_array(strtolower($r['TABLE_NAME']), $touch, true)) continue;
        try { $conn->query("REVOKE $priv (" . bq($r['COLUMN_NAME']) . ") ON $db." . bq($r['TABLE_NAME']) . " FROM $acct"); }
        catch (mysqli_sql_exception $e) { /* nothing to revoke */ }
    }

    // 2. every table and view: clear, then grant what was chosen
    foreach ($levels as $rel => $lvl) {
        $obj = "$db." . bq($rel);
        try { $conn->query("REVOKE ALL PRIVILEGES ON $obj FROM $acct"); }
        catch (mysqli_sql_exception $e) { /* nothing was granted */ }
        if ($lvl === 'read' || ($lvl === 'write' && !empty($isView[$rel]))) {
            $conn->query("GRANT SELECT ON $obj TO $acct");
        } elseif ($lvl === 'write') {
            $conn->query("GRANT SELECT, INSERT, DELETE ON $obj TO $acct");
            $locked = $STAFF_LOCKED_COLUMNS[strtolower($rel)] ?? [];
            if (!$locked) {
                $conn->query("GRANT UPDATE ON $obj TO $acct");
            } else {
                $cols = [];
                foreach (getCols($conn, $rel)[0] as $c) {
                    if (!in_array(strtolower($c['Field']), $locked, true)) $cols[] = bq($c['Field']);
                }
                if ($cols) $conn->query('GRANT UPDATE (' . implode(', ', $cols) . ") ON $obj TO $acct");
            }
        }
    }
}

// After a table's columns change, give staff UPDATE on the new columns (the Customer tier column stays locked)
function refreshStaffColumns($conn, $user, $table) {
    global $STAFF_LOCKED_COLUMNS;
    if (!isset($STAFF_LOCKED_COLUMNS[strtolower($table)])) return;
    try {
        $lv = staffAccessLevels($conn, $user)[strtolower($table)] ?? 'none';
        if ($lv === 'write') applyStaffAccess($conn, $user, [$table => 'write'], []);
    } catch (mysqli_sql_exception $e) { /* staff user missing: nothing to refresh */ }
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
    if (!in_array(strtolower($f), array_map('strtolower', $tables)) && !in_array(strtolower($f), ['saved_query', 'staff_page'], true)) $tables[] = $f;
}

// Staff talks to MySQL as the limited user, so the database enforces the limits too.
// Bootstrap + table discovery above ran on the db.php connection.
$dbWarn = '';
$rootConn = $conn;
// Persist the checkout price breakdown so booking history reflects the tier discount.
try {
    $pricingColumns = [
        'subtotal' => 'DECIMAL(10,2) NOT NULL DEFAULT 0.00',
        'discount_percent' => 'DECIMAL(5,2) NOT NULL DEFAULT 0.00',
        'discount_amount' => 'DECIMAL(10,2) NOT NULL DEFAULT 0.00',
        'total_amount' => 'DECIMAL(10,2) NOT NULL DEFAULT 0.00',
    ];
    foreach ($pricingColumns as $columnName => $columnDefinition) {
        $checkColumn = $rootConn->prepare("SELECT COUNT(*) AS n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Booking' AND COLUMN_NAME = ?");
        $checkColumn->bind_param('s', $columnName);
        $checkColumn->execute();
        if ((int)$checkColumn->get_result()->fetch_assoc()['n'] === 0) {
            $rootConn->query("ALTER TABLE Booking ADD COLUMN `{$columnName}` {$columnDefinition}");
        }
    }
} catch (Throwable $schemaError) {
    $dbWarn = 'Booking checkout pricing fields could not be prepared. Check that the database account can ALTER the Booking table.';
}
$PAGE_LEVELS = loadPageLevels($rootConn);
$CUST_ON = loadCustFeatures($rootConn);
$STAFF_PAGES[] = 'portal';
$DEFAULT_PAGES['portal'] = 'read';
$PAGE_NEEDS['portal'] = ['customer', 'reward_tier', 'booking', 'ticket', 'concert', 'venue'];
$PAGE_WRITE['portal'] = [];
if (($_SESSION['auth_mode'] ?? '') === 'staff') {
    try {
        $staffConn = new mysqli($host, $STAFF_DB['user'], $STAFF_DB['pass'], $dbname);
        $staffConn->set_charset('utf8mb4');
        $conn = $staffConn;
        $ACCESS = staffAccessLevels($rootConn, $STAFF_DB['user']);   // what the database really lets staff do
    } catch (mysqli_sql_exception $e) {
        $ACCESS = $DEFAULT_ACCESS;
        $dbWarn = 'Staff database user not found - only page-level limits are active. Re-import the .sql file to create it.';
    }
}
// Staff only sees the tables they are allowed to read
$tables = array_values(array_filter($tables, 'canRead'));

$defaultLanding = in_array($_SESSION['auth_mode'] ?? '', ['staff', 'manager'], true) ? 'events' : 'portal';

$page = $_GET['page'] ?? (isset($_GET['table']) ? 'tables' : $defaultLanding);

$authMode = $_SESSION['auth_mode'] ?? '';
if ($authMode === 'customer') {
    // Customer sessions may only open customer-facing pages.
    if (!in_array($page, ['portal', 'bookings', 'settings', 'checkout'], true)) $page = 'portal';
    if (($page === 'bookings' && !custCan('bookings')) || ($page === 'checkout' && !custCan('book'))) $page = 'portal';
} elseif (!in_array($authMode, ['staff', 'manager'], true)) {
    // New visitors always land on the combined customer/staff login screen.
    $page = 'portal';
} else {
    $allowedPages = isManager() ? array_merge($STAFF_PAGES, $ADMIN_PAGES) : $STAFF_PAGES;
    if (!in_array($page, array_merge($STAFF_PAGES, $ADMIN_PAGES), true)) $page = 'events';
    if (!in_array($page, $allowedPages, true)) go('index.php');
}
// Staff pages need some read access. Without it, show a notice instead of a broken page.
$navPage = $page;
$blockedFor = [];
if (in_array($_SESSION['auth_mode'] ?? '', ['staff', 'manager'], true) && !isManager() && in_array($page, $STAFF_PAGES, true) && !pageCanRead($page)) {
    // go to a page they can open; if there is none, show an empty page
    foreach ($STAFF_PAGES as $alt) {
        if ($alt !== $page && pageCanRead($alt)) go('index.php?page=' . $alt);
    }
    $page = 'blocked';
}
$evWrite  = pageCanWrite('events');
$memWrite = pageCanWrite('members');
$rwWrite  = pageCanWrite('rewards');
$tkOk     = canRead('event_tickets');
$mbOk     = canRead('concert') && canRead('venue') && canRead('ticket');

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
                          WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = LOWER(?) AND LOWER(COLUMN_NAME) = LOWER(?)");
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
            if (!canWrite('Performer')) continue;   // staff without write access can only pick existing artists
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

function normPhone($s) {
    return preg_replace('/\D+/', '', (string)$s);
}
function currentCustomerId() {
    return (int)($_SESSION['customer_id'] ?? 0);
}
function customerTierDiscountPercent($perk) {
    if (preg_match('/(\d+(?:\.\d+)?)\s*%/', (string)$perk, $match)) {
        return max(0.0, min(100.0, (float)$match[1]));
    }
    return 0.0;
}





/* ============================================================
   POST ACTIONS (redirect after post, messages via flash)
   ============================================================ */

// Data types the add-column form offers: type => kind (used to check the size and default value)
$COL_TYPES = ['INT' => 'int', 'BIGINT' => 'int', 'DECIMAL' => 'dec', 'DOUBLE' => 'dec', 'CHAR' => 'chr', 'VARCHAR' => 'chr',
              'TEXT' => 'txt', 'DATE' => 'date', 'TIME' => 'time', 'DATETIME' => 'dt', 'TIMESTAMP' => 'dt', 'BOOLEAN' => 'bool'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $do = $_POST['do'] ?? '';

    // Unauthenticated visitors may only submit one of the two login forms.
    // Customer sessions may only sign out; all staff actions require a staff/manager session.
    $mode = $_SESSION['auth_mode'] ?? '';
    $loginActions = ['customer_login', 'staff_login'];
    if ($mode === 'customer' && !in_array($do, ['customer_logout', 'customer_checkout_preview', 'customer_purchase', 'customer_update_phone'], true)) go('index.php?page=portal');
    if ($mode === 'customer' && in_array($do, ['customer_checkout_preview', 'customer_purchase'], true) && !custCan('book')) go('index.php?page=portal');
    if ($mode === 'customer' && $do === 'customer_update_phone' && !custCan('phone')) go('index.php?page=settings');
    if (!in_array($mode, ['staff', 'manager', 'customer'], true) && !in_array($do, $loginActions, true)) go('index.php');
    if (in_array($mode, ['staff', 'manager'], true) && in_array($do, $loginActions, true)) go('index.php');

    // Server-side permission gate (hiding buttons is not enough)
    $managerOnly = ['trigger_save', 'trigger_drop', 'table_create', 'table_drop',
                    'rec_create', 'rec_update', 'rec_delete',
                    'col_add', 'col_drop', 'table_sql',
                    'perm_save', 'perm_reset'];
    $deny = false;
    if (in_array($do, $managerOnly, true) && !isManager()) $deny = true;
    if (in_array($do, ['ev_save', 'ev_delete'], true) && !$evWrite) $deny = true;
    if (in_array($do, ['mem_save', 'mem_delete'], true) && !$memWrite) $deny = true;
    if (in_array($do, ['tier_save', 'tier_delete'], true) && !$rwWrite) $deny = true;
    if (in_array($do, ['ent_save', 'ent_delete'], true) && !pageCanWrite($_POST['ent'] ?? '')) $deny = true;
    if ($deny) go('index.php');   // no message: staff simply don't get those options

    {
        $back = 'index.php';
        try {
            switch ($do) {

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

                /* ---- employees / venues / artists (manager) ---- */
                case 'ent_save':
                case 'ent_delete':
                    $ek = $_POST['ent'] ?? '';
                    if (!isset($ENT[$ek])) { flash('err', 'Unknown page.'); break; }
                    $E = $ENT[$ek];
                    $back = 'index.php?page=' . $ek . entQs(trim($_POST['f_q'] ?? ''), trim($_POST['f_f'] ?? ''));
                    $id = (int)($_POST['id'] ?? 0);
                    $T = bq($E['table']); $PK = bq($E['pk']);
                    $Lab = ucfirst($E['label']);

                    if ($do === 'ent_delete') {
                        foreach ($E['refs'] as $ref) {
                            $st = $rootConn->prepare('SELECT COUNT(*) AS c FROM ' . bq($ref[0]) . ' WHERE ' . bq($ref[1]) . ' = ?');
                            $st->bind_param('i', $id); $st->execute();
                            $n = (int)$st->get_result()->fetch_assoc()['c'];
                            if ($n > 0) { flash('err', "$Lab #$id can't be removed: $n {$ref[2]} still use it."); break 2; }
                        }
                        $st = $conn->prepare("DELETE FROM $T WHERE $PK = ?");
                        $st->bind_param('i', $id); $st->execute();
                        flash('ok', "$Lab #$id removed.");
                        break;
                    }

                    $vals = [];
                    foreach ($E['fields'] as $f) {
                        $raw = trim($_POST[$f['name']] ?? '');
                        if ($raw === '') {
                            if ($f['req']) { flash('err', 'Please fill in: ' . $f['label'] . '.'); break 2; }
                            $vals[$f['name']] = null; continue;
                        }
                        if ($f['type'] === 'text') {
                            $len = function_exists('mb_strlen') ? mb_strlen($raw) : strlen($raw);
                            if ($len > $f['max']) { flash('err', $f['label'] . ' is too long (' . $f['max'] . ' characters max).'); break 2; }
                        } elseif ($f['type'] === 'int' || $f['type'] === 'fk') {
                            if (!ctype_digit($raw) || strlen($raw) > 9) { flash('err', $f['label'] . ' must be a whole number.'); break 2; }
                            if ($f['type'] === 'fk') {
                                $st = $conn->prepare('SELECT 1 FROM Venue WHERE venue_id = ?');
                                $iv = (int)$raw; $st->bind_param('i', $iv); $st->execute();
                                if (!$st->get_result()->fetch_assoc()) { flash('err', 'Please choose a venue.'); break 2; }
                            }
                        } elseif ($f['type'] === 'dec') {
                            if (!preg_match('/^\d{1,9}(\.\d{1,2})?$/', $raw)) { flash('err', $f['label'] . ' must be an amount like 250 or 250.50.'); break 2; }
                        }
                        $vals[$f['name']] = $raw;
                    }
                    $types = str_repeat('s', count($vals));
                    if ($id > 0) {
                        $st = $conn->prepare("SELECT 1 FROM $T WHERE $PK = ?");
                        $st->bind_param('i', $id); $st->execute();
                        if (!$st->get_result()->fetch_assoc()) { flash('err', "$Lab #$id no longer exists."); break; }
                        $set = implode(', ', array_map(function ($k) { return bq($k) . ' = ?'; }, array_keys($vals)));
                        $st = $conn->prepare("UPDATE $T SET $set WHERE $PK = ?");
                        $args = array_values($vals); $args[] = $id;
                        $st->bind_param($types . 'i', ...$args);
                        $st->execute();
                        flash('ok', "$Lab #$id updated.");
                    } else {
                        $names = array_map('bq', array_keys($vals));
                        $args = array_values($vals);
                        if (colIsAuto($conn, $E['table'], $E['pk'])) {
                            $newId = null;
                        } else {
                            $newId = nextId($conn, $E['table'], $E['pk'], 0);
                            array_unshift($names, $PK); array_unshift($args, $newId); $types = 's' . $types;
                        }
                        $st = $conn->prepare("INSERT INTO $T (" . implode(', ', $names) . ') VALUES (' . implode(', ', array_fill(0, count($names), '?')) . ')');
                        $st->bind_param($types, ...$args);
                        $st->execute();
                        flash('ok', "$Lab added" . ($newId ? " as #$newId." : " as #{$conn->insert_id}."));
                    }
                    break;

                /* ---- table structure (manager) ---- */
                case 'col_add':
                case 'col_drop':
                case 'table_sql':
                    $t = $_POST['table'] ?? '';
                    if (!in_array($t, $tables, true)) { flash('err', 'Unknown table.'); break; }
                    $back = 'index.php?page=tables&table=' . urlencode($t) . '#struct';
                    [$tcols] = getCols($conn, $t);

                    if ($do === 'col_add') {
                        $name = ident($_POST['col_name'] ?? '');
                        if ($name === null) { flash('err', 'Column name: use letters, numbers and underscores only, and don\'t start with a number.'); break; }
                        foreach ($tcols as $c) if (strcasecmp($c['Field'], $name) === 0) { flash('err', "Column `$name` already exists in $t."); break 2; }
                        $type = strtoupper(trim($_POST['col_type'] ?? ''));
                        if (!isset($COL_TYPES[$type])) { flash('err', 'Please pick a data type.'); break; }
                        $kind = $COL_TYPES[$type];
                        $size = trim($_POST['col_size'] ?? '');
                        $typeSql = $type;
                        if ($type === 'DECIMAL') {
                            if ($size === '') $size = '10,2';
                            if (!preg_match('/^(\d{1,2})(?:\s*,\s*(\d{1,2}))?$/', $size, $m) || (int)$m[1] < 1 || (int)$m[1] > 65 || (int)($m[2] ?? 0) > (int)$m[1]) {
                                flash('err', 'DECIMAL size must look like 10,2 (total digits, digits after the point). The decimals can\'t be more than the total.'); break;
                            }
                            $typeSql = 'DECIMAL(' . (int)$m[1] . ',' . (int)($m[2] ?? 0) . ')';
                        } elseif ($type === 'CHAR' || $type === 'VARCHAR') {
                            if ($size === '') $size = $type === 'CHAR' ? '1' : '255';
                            $max = $type === 'CHAR' ? 255 : 16000;
                            if (!ctype_digit($size) || (int)$size < 1 || (int)$size > $max) { flash('err', "$type size must be a whole number from 1 to $max."); break; }
                            $typeSql = $type . '(' . (int)$size . ')';
                        } elseif ($size !== '') {
                            flash('err', "$type doesn't take a size. Leave the size box empty."); break;
                        }
                        $nullable = isset($_POST['col_null']);
                        $defRaw = trim($_POST['col_default'] ?? '');
                        $defSql = ''; $bad = '';
                        if ($defRaw === '' || strcasecmp($defRaw, 'NULL') === 0) {
                            if ($nullable) $defSql = ' DEFAULT NULL';
                        } elseif ($kind === 'int') {
                            if (preg_match('/^-?\d{1,18}$/', $defRaw)) $defSql = " DEFAULT $defRaw"; else $bad = 'whole number';
                        } elseif ($kind === 'dec') {
                            if (preg_match('/^-?\d+(\.\d+)?$/', $defRaw)) $defSql = " DEFAULT $defRaw"; else $bad = 'number';
                        } elseif ($kind === 'chr') {
                            $len = function_exists('mb_strlen') ? mb_strlen($defRaw) : strlen($defRaw);
                            if ($len > (int)$size) $bad = "text of at most $size characters";
                            else $defSql = " DEFAULT '" . $conn->real_escape_string($defRaw) . "'";
                        } elseif ($kind === 'txt') {
                            flash('err', 'TEXT columns can\'t have a default value. Leave the default empty (NULL).'); break;
                        } elseif ($kind === 'date') {
                            $d = DateTime::createFromFormat('Y-m-d', $defRaw);
                            if ($d && $d->format('Y-m-d') === $defRaw) $defSql = " DEFAULT '$defRaw'"; else $bad = 'date like 2026-12-31';
                        } elseif ($kind === 'time') {
                            if (preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $defRaw)) $defSql = " DEFAULT '$defRaw'"; else $bad = 'time like 20:30:00';
                        } elseif ($kind === 'dt') {
                            $d = DateTime::createFromFormat('Y-m-d H:i:s', $defRaw);
                            if (strcasecmp($defRaw, 'CURRENT_TIMESTAMP') === 0) $defSql = ' DEFAULT CURRENT_TIMESTAMP';
                            elseif ($d && $d->format('Y-m-d H:i:s') === $defRaw) $defSql = " DEFAULT '$defRaw'";
                            else $bad = 'date and time like 2026-12-31 20:30:00 (or CURRENT_TIMESTAMP)';
                        } elseif ($kind === 'bool') {
                            $b = strtolower($defRaw);
                            if (in_array($b, ['0', 'false'], true)) $defSql = ' DEFAULT 0';
                            elseif (in_array($b, ['1', 'true'], true)) $defSql = ' DEFAULT 1';
                            else $bad = '0 or 1';
                        }
                        if ($bad !== '') { flash('err', "Default value for $type must be a $bad (or empty for NULL)."); break; }
                        $sql = 'ALTER TABLE ' . bq($t) . ' ADD COLUMN ' . bq($name) . ' ' . $typeSql . ($nullable ? ' NULL' : ' NOT NULL') . $defSql;
                        $conn->query($sql);
                        refreshStaffColumns($conn, $STAFF_DB['user'], $t);
                        flash('ok', "Column added. SQL run: $sql");

                    } elseif ($do === 'col_drop') {
                        $col = trim($_POST['col_name'] ?? '');
                        $found = null;
                        foreach ($tcols as $c) if (strcasecmp($c['Field'], $col) === 0) $found = $c['Field'];
                        if ($found === null) { flash('err', 'That column doesn\'t exist.'); break; }
                        $why = columnLockReason($conn, $t, $found);
                        if ($why !== '') { flash('err', 'Can\'t remove ' . bq($found) . ': ' . $why); break; }
                        if (count($tcols) <= 1) { flash('err', 'A table needs at least one column.'); break; }
                        $sql = 'ALTER TABLE ' . bq($t) . ' DROP COLUMN ' . bq($found);
                        $conn->query($sql);
                        refreshStaffColumns($conn, $STAFF_DB['user'], $t);
                        flash('ok', "Column removed. SQL run: $sql");

                    } else {
                        $sql = rtrim(trim($_POST['alter_sql'] ?? ''), "; \t\r\n");
                        $draftKey = strtolower($t);
                        $msg = checkAlterSql($conn, $t, $sql);
                        if ($msg !== '') {
                            $_SESSION['sql_draft'][$draftKey] = $sql;
                            flash('err', $msg);
                            break;
                        }
                        try {
                            $conn->query($sql);
                            unset($_SESSION['sql_draft'][$draftKey]);
                            refreshStaffColumns($conn, $STAFF_DB['user'], $t);
                            flash('ok', 'Table changed. SQL run: ' . $sql);
                        } catch (mysqli_sql_exception $e) {
                            $_SESSION['sql_draft'][$draftKey] = $sql;
                            flash('err', $e->getMessage());
                        }
                    }
                    break;

                /* ---- staff permissions (manager) ---- */
                case 'perm_save':
                case 'perm_reset':
                    $back = 'index.php?page=permissions';
                    $levels = []; $isView = [];
                    $posted = (isset($_POST['access']) && is_array($_POST['access'])) ? $_POST['access'] : [];
                    foreach (listRelations($conn) as $rel) {
                        $n = $rel['name']; $k = strtolower($n);
                        $isView[$n] = $rel['type'] === 'view';
                        if ($do === 'perm_reset') $lvl = $DEFAULT_ACCESS[$k] ?? 'none';
                        else {
                            $lvl = is_string($posted[$n] ?? null) ? $posted[$n] : 'none';
                            if (!in_array($lvl, ['none', 'read', 'write'], true)) $lvl = 'none';
                        }
                        if ($isView[$n] && $lvl === 'write') $lvl = 'read';   // views are read-only
                        $levels[$n] = $lvl;
                    }
                    $newPages = [];
                    $postedPg = (isset($_POST['pages']) && is_array($_POST['pages'])) ? $_POST['pages'] : [];
                    foreach ($STAFF_PAGES as $pg) {
                        if ($do === 'perm_reset') $newPages[$pg] = $DEFAULT_PAGES[$pg];
                        else {
                            $lv = is_string($postedPg[$pg] ?? null) ? $postedPg[$pg] : 'none';
                            $newPages[$pg] = in_array($lv, ['none', 'read', 'write'], true) ? $lv : 'none';
                        }
                    }
                    $custSave = [];
                    foreach ($CUST_FEATURES as $fk => $fl) {
                        $custSave['cust_' . $fk] = ($do === 'perm_reset' || isset($_POST['cust'][$fk])) ? 'write' : 'none';
                    }
                    applyStaffAccess($conn, $STAFF_DB['user'], $levels, $isView);
                    savePageLevels($conn, $newPages + $custSave);
                    flash('ok', $do === 'perm_reset' ? 'Staff permissions reset to the recommended defaults.' : 'Staff permissions saved.');
                    $lowLv = [];
                    foreach ($levels as $n => $lv) $lowLv[strtolower($n)] = $lv;
                    foreach ($newPages as $pg => $lv) {
                        if ($lv === 'none') continue;
                        $miss = [];
                        foreach ($PAGE_NEEDS[$pg] as $r) if (($lowLv[$r] ?? 'none') === 'none') $miss[] = displayName($r);
                        if ($miss) flash('err', 'Heads up: staff won\'t see the ' . ucfirst($pg) . ' page until they can read ' . implode(', ', $miss) . ' (Tables & views section).');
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
                    $st = $rootConn->prepare("SELECT COUNT(*) AS c FROM Customer WHERE tier_id = ?");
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
               
                case 'customer_checkout_preview':
                    $back = 'index.php?page=portal';
                    if (($_SESSION['auth_mode'] ?? '') !== 'customer' || currentCustomerId() < 1) {
                        flash('err', 'Please sign in as a customer before reserving tickets.');
                        break;
                    }
                    $concertId = (int)($_POST['concert_id'] ?? 0);
                    $ticketIds = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['ticket_ids'] ?? [])), fn($v) => $v > 0)));
                    if ($concertId < 1 || !$ticketIds) {
                        flash('err', 'Choose at least one available ticket.');
                        $back = $concertId > 0 ? 'index.php?page=portal&tickets=' . $concertId : 'index.php?page=portal';
                        break;
                    }
                    $marks = implode(',', array_fill(0, count($ticketIds), '?'));
                    $sql = "SELECT ticket_id FROM Ticket WHERE concert_id=? AND booking_id IS NULL AND ticket_status='Active' AND ticket_id IN ($marks)";
                    $st = $rootConn->prepare($sql);
                    $params = array_merge([$concertId], $ticketIds);
                    $st->bind_param('i' . str_repeat('i', count($ticketIds)), ...$params);
                    $st->execute();
                    $validIds = array_map('intval', array_column($st->get_result()->fetch_all(MYSQLI_ASSOC), 'ticket_id'));
                    sort($validIds); $sortedIds = $ticketIds; sort($sortedIds);
                    $st = $rootConn->prepare('SELECT concert_date FROM Concert WHERE concert_id=?');
                    $st->bind_param('i', $concertId); $st->execute(); $event = $st->get_result()->fetch_assoc();
                    if ($validIds !== $sortedIds || !$event || $event['concert_date'] < date('Y-m-d')) {
                        flash('err', 'Some selected tickets are no longer available. Please choose again.');
                        $back = 'index.php?page=portal&tickets=' . $concertId;
                        break;
                    }
                    $_SESSION['pending_customer_checkout'] = ['concert_id' => $concertId, 'ticket_ids' => $ticketIds];
                    $back = 'index.php?page=checkout';
                    break;

                case 'customer_purchase':
                    $back = 'index.php?page=checkout';
                    if (($_SESSION['auth_mode'] ?? '') !== 'customer' || currentCustomerId() < 1) {
                        flash('err', 'Please sign in as a customer before reserving tickets.');
                        break;
                    }
                    $pending = $_SESSION['pending_customer_checkout'] ?? [];
                    $concertId = (int)($pending['concert_id'] ?? 0);
                    $ticketIds = array_values(array_unique(array_filter(array_map('intval', (array)($pending['ticket_ids'] ?? [])), fn($v) => $v > 0)));
                    $payment = (string)($_POST['payment_method'] ?? '');
                    $allowedPayments = ['Card', 'CashApp', 'Paypal', 'Apple Pay', 'Visa', 'MasterCard'];
                    if ($concertId < 1 || !$ticketIds || !in_array($payment, $allowedPayments, true)) {
                        flash('err', 'Your checkout expired. Please select your tickets again and confirm a payment method.');
                        unset($_SESSION['pending_customer_checkout']);
                        $back = 'index.php?page=portal';
                        break;
                    }
                    // Demo checkout only: records the selected payment method, never charges it.
                    $lock = $rootConn->query("SELECT GET_LOCK('concert_customer_booking', 5) AS got_lock")->fetch_assoc();
                    if ((int)($lock['got_lock'] ?? 0) !== 1) {
                        flash('err', 'Ticket checkout is busy. Please try again.');
                        break;
                    }
                    try {
                        $rootConn->begin_transaction();
                        $marks = implode(',', array_fill(0, count($ticketIds), '?'));
                        $sql = "SELECT ticket_id, price FROM Ticket WHERE concert_id = ? AND booking_id IS NULL AND ticket_status = 'Active' AND ticket_id IN ($marks) FOR UPDATE";
                        $st = $rootConn->prepare($sql);
                        $params = array_merge([$concertId], $ticketIds);
                        $st->bind_param('i' . str_repeat('i', count($ticketIds)), ...$params);
                        $st->execute();
                        $selectedRows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
                        $available = array_map('intval', array_column($selectedRows, 'ticket_id'));
                        sort($available); $checkIds = $ticketIds; sort($checkIds);
                        if ($available !== $checkIds) throw new RuntimeException('One or more selected tickets are no longer available. Please refresh and try again.');
                        $st = $rootConn->prepare('SELECT concert_date FROM Concert WHERE concert_id = ?');
                        $st->bind_param('i', $concertId); $st->execute();
                        $event = $st->get_result()->fetch_assoc();
                        if (!$event || $event['concert_date'] < date('Y-m-d')) throw new RuntimeException('Tickets can only be reserved for upcoming events.');
                        $st = $rootConn->prepare('SELECT rt.perk FROM Customer c JOIN Reward_Tier rt ON rt.tier_id=c.tier_id WHERE c.customer_id=?');
                        $customerId = currentCustomerId();
                        $st->bind_param('i', $customerId); $st->execute();
                        $tierRow = $st->get_result()->fetch_assoc();
                        if (!$tierRow) throw new RuntimeException('Your customer account could not be found. Please sign in again.');
                        $discountPercent = customerTierDiscountPercent($tierRow['perk'] ?? '');
                        $subtotal = 0.0;
                        foreach ($selectedRows as $selectedRow) $subtotal += (float)$selectedRow['price'];
                        $discountAmount = round($subtotal * $discountPercent / 100, 2);
                        $totalAmount = max(0, round($subtotal - $discountAmount, 2));
                        $ids = $rootConn->query('SELECT COALESCE(MAX(booking_id), 43999) + 1 AS n FROM Booking')->fetch_assoc();
                        $nums = $rootConn->query('SELECT COALESCE(MAX(booking_number), 3001) + 1 AS n FROM Booking')->fetch_assoc();
                        $bookingId = (int)$ids['n']; $bookingNumber = (int)$nums['n'];
                        $st = $rootConn->prepare('INSERT INTO Booking (booking_id, booking_number, purchase_date, payment_method, customer_id, subtotal, discount_percent, discount_amount, total_amount) VALUES (?, ?, NOW(), ?, ?, ?, ?, ?, ?)');
                        $st->bind_param('iisidddd', $bookingId, $bookingNumber, $payment, $customerId, $subtotal, $discountPercent, $discountAmount, $totalAmount);
                        $st->execute();
                        $updateSql = "UPDATE Ticket SET booking_id = ? WHERE concert_id = ? AND booking_id IS NULL AND ticket_status = 'Active' AND ticket_id IN ($marks)";
                        $st = $rootConn->prepare($updateSql);
                        $updateParams = array_merge([$bookingId, $concertId], $ticketIds);
                        $st->bind_param('ii' . str_repeat('i', count($ticketIds)), ...$updateParams);
                        $st->execute();
                        if ($st->affected_rows !== count($ticketIds)) throw new RuntimeException('Some tickets could not be reserved. No booking was created.');
                        $rootConn->commit();
                        unset($_SESSION['pending_customer_checkout']);
                        flash('ok', 'Booking #' . $bookingNumber . ' confirmed. Total: $' . number_format($totalAmount, 2) . '. No payment was processed.');
                        $back = 'index.php?page=bookings';
                    } catch (Throwable $e) {
                        $rootConn->rollback();
                        flash('err', $e instanceof RuntimeException ? $e->getMessage() : 'Could not complete the booking. Please try again.');
                    } finally {
                        $rootConn->query("SELECT RELEASE_LOCK('concert_customer_booking')");
                    }
                    break;

case 'customer_update_phone':
    $back = 'index.php?page=settings';
    $cid = currentCustomerId();
    if ($cid <= 0) { $back = 'index.php?page=portal'; break; }
    $rawPhone = trim((string)($_POST['phone'] ?? ''));
    $digits = normPhone($rawPhone);
    if (strlen($digits) < 7 || strlen($digits) > 15 || strlen($rawPhone) > 20) {
        flash('err', 'Please enter a valid phone number (7 to 15 digits).');
        break;
    }
    // Is another account already using this number? (compare digits only, so formatting doesn't matter)
    $cleanCol = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(contact_number, ''), '-', ''), ' ', ''), '(', ''), ')', ''), '+', ''), '.', '')";
    $st = $rootConn->prepare("SELECT customer_id FROM Customer WHERE $cleanCol = ? AND customer_id <> ? LIMIT 1");
    $st->bind_param('si', $digits, $cid);
    $st->execute();
    if ($st->get_result()->fetch_assoc()) {
        flash('err', 'That phone number is already in use by another account.');
        break;
    }
    $st = $rootConn->prepare("UPDATE Customer SET contact_number = ? WHERE customer_id = ?");
    $st->bind_param('si', $rawPhone, $cid);
    $st->execute();
    flash('ok', 'Your phone number was updated. Use it the next time you log in.');
    break;

case 'customer_login':
    $back = 'index.php?page=portal';
    $digits = normPhone($_POST['phone'] ?? '');
    if (strlen($digits) < 7 || strlen($digits) > 15) {
        flash('err', 'Please enter a valid phone number.');
        break;
    }
    $cleanCol = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(contact_number, ''), '-', ''), ' ', ''), '(', ''), ')', ''), '+', ''), '.', '')";
    $st = $rootConn->prepare("SELECT customer_id, name FROM Customer WHERE $cleanCol = ?");
    $st->bind_param("s", $digits);
    $st->execute();
    $cust = $st->get_result()->fetch_assoc();
    if (!$cust) {
        sleep(1);
        flash('err', 'No customer found with that phone number.');
        break;
    }
    unset($_SESSION['role']);
    $_SESSION['auth_mode'] = 'customer';
    $_SESSION['customer_id'] = (int)$cust['customer_id'];
    session_regenerate_id(true);
    flash('ok', 'Signed in as ' . $cust['name'] . '.');
    break;

case 'staff_login':
    $back = 'index.php';
    $try = hash('sha256', (string)($_POST['staff_password'] ?? ''));
    unset($_SESSION['customer_id']);

    if (hash_equals(MANAGER_PASS_SHA256, $try)) {
        $_SESSION['role'] = 'manager';
        $_SESSION['auth_mode'] = 'manager';
        session_regenerate_id(true);
        flash('ok', 'Manager sign-in successful.');
    } elseif (hash_equals(STAFF_PASS_SHA256, $try)) {
        $_SESSION['role'] = 'staff';
        $_SESSION['auth_mode'] = 'staff';
        session_regenerate_id(true);
        flash('ok', 'Staff sign-in successful.');
    } else {
        sleep(1);
        flash('err', 'Incorrect staff or manager password.');
    }
    break;

case 'staff_logout':
    $back = 'index.php';
    unset($_SESSION['customer_id'], $_SESSION['auth_mode']);
    $_SESSION['role'] = 'staff';
    session_regenerate_id(true);
    flash('ok', 'Staff signed out.');
    break;

case 'customer_logout':
    $back = 'index.php?page=portal';
    unset($_SESSION['customer_id'], $_SESSION['auth_mode']);
    $_SESSION['role'] = 'staff';
    session_regenerate_id(true);
    flash('ok', 'Signed out of customer account.');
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


$navMain  = ['events' => 'Events', 'members' => 'Members', 'rewards' => 'Rewards', 'employees' => 'Employees', 'venues' => 'Venues', 'artists' => 'Artists'];
$navAdmin = ['home' => 'Overview', 'tables' => 'Tables', 'permissions' => 'Permissions', 'triggers' => 'Triggers'];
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
        <?php if (in_array($_SESSION['auth_mode'] ?? '', ['staff', 'manager'], true)): ?>
        <div class="body" style="padding:4px;">
            <?php foreach ($navMain as $k => $label): if (!pageCanRead($k)) continue; ?>
                <a href="index.php?page=<?= $k ?>" class="<?= $navPage === $k ? 'on' : '' ?>">&gt; <?= $label ?></a>
            <?php endforeach; ?>
            <?php if (isManager()): ?>
                <div class="navhead">Admin tools</div>
                <?php foreach ($navAdmin as $k => $label): ?>
                    <a href="index.php?page=<?= $k ?>" class="<?= $navPage === $k ? 'on' : '' ?>">&gt; <?= $label ?></a>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
        <div class="body">
            <div class="rolebadge <?= roleName() ?>"><?= strtoupper(roleName()) ?></div>
            <form method="post" action="index.php" style="margin-top:5px;"><input type="hidden" name="do" value="staff_logout"><button class="btn" style="width:100%;">Log out</button></form>
        </div>
        <?php elseif (($_SESSION['auth_mode'] ?? '') === 'customer'): ?>
        <div class="body" style="padding:4px;">
            <a href="index.php?page=portal" class="<?= $navPage === 'portal' ? 'on' : '' ?>">&gt; Dashboard</a>
            <?php if (custCan('bookings')): ?><a href="index.php?page=bookings" class="<?= $navPage === 'bookings' ? 'on' : '' ?>">&gt; Bookings</a><?php endif; ?>
            <a href="index.php?page=settings" class="<?= $navPage === 'settings' ? 'on' : '' ?>">&gt; Settings</a>
            <form method="post" action="index.php" style="margin:8px 4px 4px;"><input type="hidden" name="do" value="customer_logout"><button class="btn" style="width:100%;">Log out</button></form>
        </div>
        <?php else: ?>
        <div class="body">Customer and staff sign-in</div>
        <?php endif; ?>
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
    $editId = $evWrite ? (int)($_GET['edit'] ?? 0) : 0;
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
    $tkId = $tkOk ? (int)($_GET['tickets'] ?? 0) : 0;
    if ($tkId > 0) {
        $st = $conn->prepare("SELECT c.concert_id, c.concert_date, c.start_time, v.venue_name, v.city, v.state
                              FROM Concert c JOIN Venue v ON v.venue_id = c.venue_id WHERE c.concert_id = ?");
        $st->bind_param("i", $tkId); $st->execute();
        $tkEvent = $st->get_result()->fetch_assoc() ?: null;
    }
    // Manager-only revenue view for one event, using the existing SQL function.
    $revenueEvent = null; $eventRevenue = null; $revenueErr = '';
    $revenueId = isManager() ? (int)($_GET['revenue'] ?? 0) : 0;
    if ($revenueId > 0) {
        try {
            $st = $rootConn->prepare("SELECT c.concert_id, c.concert_date, c.start_time, v.venue_name, v.city, v.state
                                     FROM Concert c JOIN Venue v ON v.venue_id = c.venue_id
                                     WHERE c.concert_id = ?");
            $st->bind_param('i', $revenueId);
            $st->execute();
            $revenueEvent = $st->get_result()->fetch_assoc() ?: null;
            if ($revenueEvent) {
                $st = $rootConn->prepare("SELECT Get_Concert_Revenue(?) AS revenue");
                $st->bind_param('i', $revenueId);
                $st->execute();
                $revenueRow = $st->get_result()->fetch_assoc();
                $eventRevenue = $revenueRow['revenue'] ?? null;
            }
        } catch (mysqli_sql_exception $e) {
            $revenueErr = 'Could not calculate event revenue. Make sure the Get_Concert_Revenue function exists and the database user has permission to execute it: ' . $e->getMessage();
        }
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

<?php elseif ($revenueId > 0): ?>
    <div class="win"><h2>Revenue :: Event #<?= (int)$revenueId ?></h2><div class="body">
        <?php if ($revenueEvent): ?>
            <p class="desc"><b><?= h(date('D, M j, Y', strtotime($revenueEvent['concert_date']))) ?></b>
                at <?= h(date('g:i A', strtotime($revenueEvent['start_time']))) ?>
                &middot; <?= h($revenueEvent['venue_name']) ?>, <?= h($revenueEvent['city'] . ', ' . trim($revenueEvent['state'])) ?></p>
            <?php if ($revenueErr !== ''): ?><p class="msg err"><?= h($revenueErr) ?></p>
            <?php else: ?>
                <p style="font-size:1.35rem;margin:16px 0;"><b>Estimated event revenue:</b> $<?= h(number_format((float)$eventRevenue, 2)) ?></p>
                <p class="desc">Sum of the prices of <b>all tickets listed</b> for this event, including tickets that have not been sold.</p>
            <?php endif; ?>
        <?php else: ?>
            <p class="msg err"><?= h($revenueErr !== '' ? $revenueErr : 'Event not found.') ?></p>
        <?php endif; ?>
        <p><a class="btn" href="index.php?page=events<?= h($fq) ?>">Back to events</a></p>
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
                        <?php if ($tkOk): ?><a class="btn" href="index.php?page=events&tickets=<?= (int)$e['concert_id'] ?><?= h($fq) ?>">Tickets</a><?php endif; ?>
                        <?php if (isManager()): ?><a class="btn" href="index.php?page=events&amp;revenue=<?= (int)$e['concert_id'] ?><?= h($fq) ?>">Revenue</a><?php endif; ?>
                        <?php if ($evWrite): ?>
                        <a class="btn" href="index.php?page=events&edit=<?= (int)$e['concert_id'] ?><?= h($fq) ?>#form">Edit</a>
                        <form method="post" action="index.php" onsubmit="return confirm('Remove event #<?= (int)$e['concert_id'] ?>, its artist lineup and its unsold tickets?');">
                            <input type="hidden" name="do" value="ev_delete">
                            <input type="hidden" name="concert_id" value="<?= (int)$e['concert_id'] ?>">
                            <input type="hidden" name="f_state" value="<?= h($evState) ?>">
                            <input type="hidden" name="f_artist" value="<?= $evArtist ?>">
                            <button class="btn danger">Remove</button>
                        </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$events): ?><tr><td colspan="9">No events match.</td></tr><?php endif; ?>
        </table></div>
    </div></div>

    <?php if ($evWrite): ?>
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
        var canNew = <?= canWrite('Performer') ? 'true' : 'false' ?>;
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
            else if (canNew) addChip('new:' + v, v + ' (new)', 'new' + v.toLowerCase(), true);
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
    <?php endif; /* $evWrite */ ?>
<?php endif; /* end events list vs. ticket view */ ?>

<?php /* ===================== MEMBERS ===================== */ elseif ($page === 'members'):
    $mQ    = trim($_GET['q'] ?? '');
    $mTier = (int)($_GET['tier'] ?? 0);
    $mfq   = memFilterQs($mQ, $mTier);

    $tierList = $conn->query("SELECT tier_id, tier_name, threshold FROM Reward_Tier ORDER BY threshold")->fetch_all(MYSQLI_ASSOC);
    $baseTierId = $tierList ? (int)$tierList[0]['tier_id'] : 0;

    // ---- one member's bookings page ----
    $mbMember = null;
    $mbId = $mbOk ? (int)($_GET['bookings'] ?? 0) : 0;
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
    $mEditId = $memWrite ? (int)($_GET['edit'] ?? 0) : 0;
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
                        <?php if ($mbOk): ?><a class="btn" href="index.php?page=members&bookings=<?= (int)$m['customer_id'] ?><?= h($mfq) ?>">View bookings</a><?php endif; ?>
                        <?php if ($memWrite): ?>
                        <a class="btn" href="index.php?page=members&edit=<?= (int)$m['customer_id'] ?><?= h($mfq) ?>#form">Edit</a>
                        <form method="post" action="index.php" onsubmit="return confirm('Remove member #<?= (int)$m['customer_id'] ?> (<?= h(addslashes($m['name'])) ?>)?');">
                            <input type="hidden" name="do" value="mem_delete">
                            <input type="hidden" name="customer_id" value="<?= (int)$m['customer_id'] ?>">
                            <input type="hidden" name="f_q" value="<?= h($mQ) ?>">
                            <input type="hidden" name="f_tier" value="<?= $mTier ?>">
                            <button class="btn danger">Remove</button>
                        </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$members): ?><tr><td colspan="10">No members match.</td></tr><?php endif; ?>
        </table></div>
    </div></div>

    <?php if ($memWrite): ?>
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
    <?php endif; /* $memWrite */ ?>
<?php endif; /* end members list vs. bookings page */ ?>

<?php /* ===================== REWARDS (admin) ===================== */ elseif ($page === 'rewards'):
    $tiers = $conn->query("SELECT tier_id, tier_name, threshold, perk FROM Reward_Tier ORDER BY threshold")->fetch_all(MYSQLI_ASSOC);
    $memCnt = [];
    foreach ($rootConn->query("SELECT tier_id, COUNT(*) AS c FROM Customer GROUP BY tier_id")->fetch_all(MYSQLI_ASSOC) as $x) $memCnt[$x['tier_id']] = (int)$x['c'];
    foreach ($tiers as $i => $r) $tiers[$i]['members'] = $memCnt[$r['tier_id']] ?? 0;
    $tEditing = false;
    $tf = ['tier_id' => 0, 'tier_name' => '', 'threshold' => '', 'perk' => ''];
    $tEditId = $rwWrite ? (int)($_GET['edit'] ?? 0) : 0;
    if ($tEditId > 0) foreach ($tiers as $r) if ((int)$r['tier_id'] === $tEditId) { $tEditing = true; $tf = $r; }
    $tBase = $tEditing && (string)$tf['threshold'] === '0';
?>
    <div class="win"><h2>Reward Tiers :: <?= count($tiers) ?></h2><div class="body">
        <p class="desc">Members move up to the highest tier whose minimum they've reached as they buy tickets.</p>
        <div class="sunken"><table class="grid">
            <tr><th>#</th><th>Name</th><th>Minimum tickets</th><th>Benefits</th><th>Members</th><?php if ($rwWrite): ?><th>Actions</th><?php endif; ?></tr>
            <?php foreach ($tiers as $r): $isBase = (int)$r['threshold'] === 0; ?>
                <tr>
                    <td><?= (int)$r['tier_id'] ?></td>
                    <td><?= h($r['tier_name']) ?><?= $isBase ? ' <span class="badge past">base</span>' : '' ?></td>
                    <td><?= (int)$r['threshold'] ?></td>
                    <td class="wrap"><?= cell($r['perk']) ?></td>
                    <td><?= (int)$r['members'] ?></td>
                    <?php if ($rwWrite): ?><td class="act">
                        <a class="btn" href="index.php?page=rewards&edit=<?= (int)$r['tier_id'] ?>#form">Edit</a>
                        <?php if (!$isBase): ?>
                        <form method="post" action="index.php" onsubmit="return confirm('Remove the tier &quot;<?= h(addslashes($r['tier_name'])) ?>&quot;?');">
                            <input type="hidden" name="do" value="tier_delete">
                            <input type="hidden" name="tier_id" value="<?= (int)$r['tier_id'] ?>">
                            <button class="btn danger">Remove</button>
                        </form>
                        <?php endif; ?>
                    </td><?php endif; ?>
                </tr>
            <?php endforeach; ?>
            <?php if (!$tiers): ?><tr><td colspan="6">No tiers yet.</td></tr><?php endif; ?>
        </table></div>
    </div></div>

    <?php if ($rwWrite): ?>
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

    <?php endif; ?>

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
                        <a class="btn" href="index.php?page=tables&table=<?= urlencode($t) ?>#struct">Open</a>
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

    <?php if ($sel): ?>
    <?php
        [$scols, $spks] = getCols($conn, $sel);
        $kinfo = keyInfo($conn, $sel);
        $draftKey = strtolower($sel);
        $draftSql = $_SESSION['sql_draft'][$draftKey] ?? '';
        unset($_SESSION['sql_draft'][$draftKey]);
        $createRow = $conn->query('SHOW CREATE TABLE ' . bq($sel))->fetch_assoc();
        $createSql = $createRow['Create Table'] ?? '';
    ?>
    <div class="win" id="struct"><h2>Structure :: <?= h($sel) ?> :: <?= count($scols) ?> column(s)</h2><div class="body">
        <div class="sunken" style="max-height:none;"><table class="grid">
            <tr><th>#</th><th>Column</th><th>Data type</th><th>Allows NULL</th><th>Default</th><th>Key / notes</th><th>Action</th></tr>
            <?php foreach ($scols as $i => $c): $lc = strtolower($c['Field']); ?>
                <tr>
                    <td><?= $i + 1 ?></td>
                    <td><b><?= h($c['Field']) ?></b></td>
                    <td><?= h($c['Type']) ?></td>
                    <td><?= $c['Null'] === 'YES' ? 'yes' : 'no' ?></td>
                    <td><?= cell($c['Default']) ?></td>
                    <td>
                        <?php if (isset($kinfo['pk'][$lc])): ?><span class="badge" style="background:#ffe08a;">PK</span> <?php endif; ?>
                        <?php if (isset($kinfo['fk'][$lc])): ?><span class="badge" style="background:#bcd8ff;">FK &rarr; <?= h($kinfo['fk'][$lc]) ?></span> <?php endif; ?>
                        <?php if (isset($kinfo['refd'][$lc])): ?><span class="badge past">used by <?= h($kinfo['refd'][$lc]) ?></span> <?php endif; ?>
                        <?php if (stripos($c['Extra'], 'auto_increment') !== false): ?><span class="badge past">auto-increment</span><?php endif; ?>
                    </td>
                    <td class="act">
                        <form method="post" action="index.php" onsubmit="return confirm('Remove column <?= h(addslashes($c['Field'])) ?> and all the data in it?');">
                            <input type="hidden" name="do" value="col_drop">
                            <input type="hidden" name="table" value="<?= h($sel) ?>">
                            <input type="hidden" name="col_name" value="<?= h($c['Field']) ?>">
                            <button class="btn danger">Remove</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
        </table></div>
        <p class="hint" style="margin-left:0;">Primary keys and foreign keys (and columns another table points at, or that the Events / Members / Rewards pages use) can't be removed: trying shows an error.</p>
    </div></div>

    <div class="win"><h2>Add column :: <?= h($sel) ?></h2><div class="body">
        <form method="post" action="index.php" id="colForm">
            <input type="hidden" name="do" value="col_add">
            <input type="hidden" name="table" value="<?= h($sel) ?>">
            <div class="formgrid">
                <label class="field"><span>Name</span><input type="text" name="col_name" maxlength="64" placeholder="e.g. email" required></label>
                <label class="field"><span>Data type</span>
                    <select name="col_type" id="colType" style="width:100%;">
                        <?php foreach (array_keys($COL_TYPES) as $ty): ?><option><?= $ty ?></option><?php endforeach; ?>
                    </select>
                </label>
                <label class="field"><span>Size / precision</span><input type="text" name="col_size" id="colSize" placeholder=""></label>
                <label class="field"><span>Default value</span><input type="text" name="col_default" placeholder="blank = NULL"></label>
                <label class="field"><span>Allow NULL</span><input type="checkbox" name="col_null" value="1" checked> yes</label>
            </div>
            <button class="btn" type="submit">Add column</button>
            <span class="hint" id="colHint"></span>
        </form>
    </div></div>
    <script>
    (function () {
        var t = document.getElementById('colType'), sz = document.getElementById('colSize'), hint = document.getElementById('colHint');
        var info = {
            DECIMAL: ['10,2', 'size = total digits, digits after the point'],
            CHAR: ['1', 'size = number of characters (1-255)'],
            VARCHAR: ['255', 'size = max characters'],
            TEXT: ['', 'long text; no default value allowed'],
            DATE: ['', 'default like 2026-12-31'],
            TIME: ['', 'default like 20:30:00'],
            DATETIME: ['', 'default like 2026-12-31 20:30:00'],
            TIMESTAMP: ['', 'default like 2026-12-31 20:30:00 or CURRENT_TIMESTAMP'],
            BOOLEAN: ['', 'default 0 or 1']
        };
        function sync() {
            var v = t.value, i = info[v];
            var sized = (v === 'DECIMAL' || v === 'CHAR' || v === 'VARCHAR');
            sz.disabled = !sized;
            if (!sized) sz.value = '';
            sz.placeholder = sized ? i[0] : 'n/a';
            hint.textContent = i ? i[1] : '';
        }
        t.addEventListener('change', sync); sync();
    })();
    </script>

    <div class="win"><h2>SQL for this table :: <?= h($sel) ?></h2><div class="body">
        <form method="post" action="index.php">
            <input type="hidden" name="do" value="table_sql">
            <input type="hidden" name="table" value="<?= h($sel) ?>">
            <p class="desc">Change the structure with an ALTER TABLE statement for this table only, e.g.
                <code>ALTER TABLE <?= h(bq($sel)) ?> MODIFY COLUMN name VARCHAR(150), ADD COLUMN notes VARCHAR(200) NULL</code>.
                Dropping a primary key or foreign key (or the column behind one) is refused.</p>
            <textarea name="alter_sql" rows="3" spellcheck="false"><?= h($draftSql !== '' ? $draftSql : 'ALTER TABLE ' . bq($sel) . ' ') ?></textarea>
            <p><button class="btn" onclick="return confirm('Run this ALTER TABLE statement?');">Run SQL</button></p>
        </form>
        <details><summary>Current definition (SHOW CREATE TABLE)</summary><pre><?= h($createSql) ?></pre></details>
    </div></div>
    <?php endif; ?>

    <?php if ($sel) recordsPanel($conn, $sel, 'tables'); ?>

<?php /* ===================== EMPLOYEES / VENUES / ARTISTS (admin) ===================== */ elseif (isset($ENT[$page])):
    $E = $ENT[$page];
    $eQ = trim($_GET['q'] ?? ''); $eF = trim($_GET['f'] ?? '');
    $eqs = entQs($eQ, $eF);
    $venueOpts = $page === 'employees' ? $conn->query("SELECT venue_id, venue_name, city, state FROM Venue ORDER BY venue_name")->fetch_all(MYSQLI_ASSOC) : [];
    $entW = pageCanWrite($page);

    // filter dropdown
    $fOpts = [];   // [value, label]
    if ($E['filter']['kind'] === 'venue') {
        foreach ($venueOpts as $v) $fOpts[] = [(string)$v['venue_id'], $v['venue_name']];
    } else {
        $col = $E['filter']['col'];
        foreach ($conn->query("SELECT DISTINCT $col AS x FROM {$E['table']} {$E['alias']} WHERE $col IS NOT NULL AND $col <> '' ORDER BY x")->fetch_all(MYSQLI_ASSOC) as $r) $fOpts[] = [$r['x'], $r['x']];
    }

    // list
    $w = []; $pa = []; $ty = '';
    if ($eQ !== '') {
        $parts = [];
        foreach ($E['search'] as $c) { $parts[] = "$c LIKE ?"; $pa[] = '%' . $eQ . '%'; $ty .= 's'; }
        if (ctype_digit($eQ)) { $parts[] = $E['alias'] . '.' . $E['pk'] . ' = ?'; $pa[] = (int)$eQ; $ty .= 'i'; }
        $w[] = '(' . implode(' OR ', $parts) . ')';
    }
    if ($eF !== '') { $w[] = $E['filter']['col'] . ' = ?'; $pa[] = $eF; $ty .= 's'; }
    $sql = $E['select'] . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . ' ORDER BY ' . $E['order'];
    $st = $conn->prepare($sql);
    if ($pa) $st->bind_param($ty, ...$pa);
    $st->execute();
    $rowsE = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    foreach ($E['counts'] ?? [] as $c) {   // how many events / employees use each row (counted outside the staff limits)
        $map = [];
        foreach ($rootConn->query($c[2])->fetch_all(MYSQLI_ASSOC) as $x) $map[$x['k']] = (int)$x['c'];
        foreach ($rowsE as $i => $r) $rowsE[$i][$c[0]] = $map[$r[$E['pk']]] ?? 0;
    }

    // add / edit
    $rec = []; foreach ($E['fields'] as $f) $rec[$f['name']] = '';
    $rec[$E['pk']] = 0; $eEditing = false;
    $eEditId = $entW ? (int)($_GET['edit'] ?? 0) : 0;
    if ($eEditId > 0) {
        $st = $conn->prepare("SELECT * FROM {$E['table']} WHERE {$E['pk']} = ?");
        $st->bind_param('i', $eEditId); $st->execute();
        $hit = $st->get_result()->fetch_assoc();
        if ($hit) { $rec = $hit; $eEditing = true; }
    }
    $pkn = $E['pk'];
?>
    <div class="win"><h2>Find <?= h($E['plural']) ?></h2><div class="body">
        <form method="get" action="index.php" class="row">
            <input type="hidden" name="page" value="<?= h($page) ?>">
            <input type="text" name="q" value="<?= h($eQ) ?>" placeholder="search name / number" style="width:200px;">
            <span><?= h($E['filter']['label']) ?>:</span>
            <select name="f" onchange="this.form.submit()">
                <option value="">All</option>
                <?php foreach ($fOpts as $o): ?><option value="<?= h($o[0]) ?>" <?= (string)$o[0] === $eF ? 'selected' : '' ?>><?= h($o[1]) ?></option><?php endforeach; ?>
            </select>
            <button class="btn">Search</button>
            <a class="btn" href="index.php?page=<?= h($page) ?>">Clear</a>
        </form>
    </div></div>

    <div class="win"><h2><?= h($E['plural']) ?> :: <?= count($rowsE) ?> shown</h2><div class="body">
        <div class="sunken"><table class="grid">
            <tr><th>#</th>
                <?php foreach ($E['fields'] as $f): ?><th><?= h($f['label']) ?></th><?php endforeach; ?>
                <?php foreach ($E['counts'] ?? [] as $c): ?><th><?= h($c[1]) ?></th><?php endforeach; ?>
                <?php if ($entW): ?><th>Actions</th><?php endif; ?></tr>
            <?php foreach ($rowsE as $r): ?>
                <tr>
                    <td><?= (int)$r[$pkn] ?></td>
                    <?php foreach ($E['fields'] as $f):
                        $show = $f['show'] ?? '';
                        if ($show === 'money') $out = $r[$f['name']] === null ? '<i class="null">-</i>' : '$' . number_format((float)$r[$f['name']], 2);
                        elseif ($show !== '') $out = h($r[$show]);
                        else $out = cell($r[$f['name']]);
                        if ($f['type'] === 'int' && $r[$f['name']] !== null) $out = number_format((int)$r[$f['name']]); ?>
                        <td><?= $out ?></td>
                    <?php endforeach; ?>
                    <?php foreach ($E['counts'] ?? [] as $c): ?><td><?= (int)$r[$c[0]] ?></td><?php endforeach; ?>
                    <?php if ($entW): ?><td class="act">
                        <a class="btn" href="index.php?page=<?= h($page) ?>&edit=<?= (int)$r[$pkn] ?><?= h($eqs) ?>#form">Edit</a>
                        <form method="post" action="index.php" onsubmit="return confirm('Remove <?= h($E['label']) ?> #<?= (int)$r[$pkn] ?>?');">
                            <input type="hidden" name="do" value="ent_delete">
                            <input type="hidden" name="ent" value="<?= h($page) ?>">
                            <input type="hidden" name="id" value="<?= (int)$r[$pkn] ?>">
                            <input type="hidden" name="f_q" value="<?= h($eQ) ?>">
                            <input type="hidden" name="f_f" value="<?= h($eF) ?>">
                            <button class="btn danger">Remove</button>
                        </form>
                    </td><?php endif; ?>
                </tr>
            <?php endforeach; ?>
            <?php if (!$rowsE): ?><tr><td colspan="<?= count($E['fields']) + count($E['counts'] ?? []) + 2 ?>">Nothing matches.</td></tr><?php endif; ?>
        </table></div>
    </div></div>

    <?php if ($entW): ?>
    <div class="win" id="form"><h2><?= $eEditing ? 'Edit ' . h(ucfirst($E['label'])) . ' #' . (int)$rec[$pkn] : 'Add ' . h(ucfirst($E['label'])) ?></h2><div class="body">
        <details <?= $eEditing ? 'open' : '' ?>>
            <summary class="bigbtn"><?= $eEditing ? 'Editing ' . h($E['label']) . ' #' . (int)$rec[$pkn] : '+ Add new ' . h($E['label']) ?></summary>
            <form method="post" action="index.php">
                <input type="hidden" name="do" value="ent_save">
                <input type="hidden" name="ent" value="<?= h($page) ?>">
                <input type="hidden" name="id" value="<?= (int)$rec[$pkn] ?>">
                <input type="hidden" name="f_q" value="<?= h($eQ) ?>">
                <input type="hidden" name="f_f" value="<?= h($eF) ?>">
                <div class="formgrid">
                    <?php foreach ($E['fields'] as $f): ?>
                        <label class="field"><span><?= h($f['label']) ?><?= $f['req'] ? ' *' : '' ?></span>
                            <?php if ($f['type'] === 'fk'): ?>
                                <select name="<?= h($f['name']) ?>" style="width:100%;" <?= $f['req'] ? 'required' : '' ?>>
                                    <option value="">- choose a venue -</option>
                                    <?php foreach ($venueOpts as $v): ?>
                                        <option value="<?= (int)$v['venue_id'] ?>" <?= (string)$v['venue_id'] === (string)$rec[$f['name']] ? 'selected' : '' ?>><?= h($v['venue_name'] . ' (' . trim($v['city'] . ', ' . trim($v['state'])) . ')') ?></option>
                                    <?php endforeach; ?>
                                </select>
                            <?php else: ?>
                                <input type="text" name="<?= h($f['name']) ?>" value="<?= h($rec[$f['name']]) ?>"
                                       <?= $f['type'] === 'text' ? 'maxlength="' . (int)$f['max'] . '"' : 'inputmode="decimal"' ?> <?= $f['req'] ? 'required' : '' ?>>
                            <?php endif; ?>
                        </label>
                    <?php endforeach; ?>
                </div>
                <button class="btn" type="submit"><?= $eEditing ? 'Save changes' : 'Add ' . h($E['label']) ?></button>
                <?php if ($eEditing): ?><a class="btn" href="index.php?page=<?= h($page) ?><?= h($eqs) ?>">Cancel</a><?php endif; ?>
                <span class="hint">* required. The number is assigned automatically.</span>
            </form>
        </details>
    </div></div>
    <?php endif; ?>
<?php /* ===================== CUSTOMER PORTAL ===================== */ elseif (in_array($page, ['portal', 'bookings', 'settings', 'checkout'], true)):
    $cid = currentCustomerId();
    $custRow = null;
    if ($cid > 0) {
        $st = $rootConn->prepare(
            "SELECT c.customer_id, c.name, c.age, c.sex, c.contact_number,
                    rt.tier_name, rt.threshold, rt.perk
             FROM Customer c JOIN Reward_Tier rt ON rt.tier_id = c.tier_id
             WHERE c.customer_id = ?"
        );
        $st->bind_param("i", $cid); $st->execute();
        $custRow = $st->get_result()->fetch_assoc() ?: null;
        if (!$custRow) { unset($_SESSION['customer_id']); $cid = 0; }
    }
?>
<?php if (!$custRow): ?>
    <div class="win"><h2>Customer Login</h2><div class="body">
        <p class="desc">Customers: enter the phone number on your member account to view events, bookings, and tickets.</p>
        <form method="post" action="index.php" class="row">
            <input type="hidden" name="do" value="customer_login">
            <label>Phone number:<input type="text" name="phone" inputmode="tel" autocomplete="tel" placeholder="e.g. 8154043782" required style="width:220px;"></label>
            <button class="btn" type="submit">Customer log in</button>
        </form>
        <details style="margin-top:12px;"><summary class="bigbtn">Switch to Staff Login</summary>
            <p class="desc">Staff or manager: enter your password. Your access level will be selected automatically.</p>
            <form method="post" action="index.php" class="row"><input type="hidden" name="do" value="staff_login">
                <label>Staff / manager password:<input type="password" name="staff_password" autocomplete="current-password" required style="width:220px;"></label>
                <button class="btn" type="submit">Staff log in</button>
            </form>
        </details>
        <p class="hint">Phone-only sign-in does not verify ownership of the number. SMS verification is recommended before public launch.</p>
    </div></div>
<?php else:
    $st = $rootConn->prepare("SELECT COUNT(*) AS n FROM Ticket t JOIN Booking b ON b.booking_id=t.booking_id WHERE b.customer_id=?");
    $st->bind_param('i', $cid); $st->execute(); $heldCount = (int)$st->get_result()->fetch_assoc()['n'];
    $stNext = $rootConn->prepare("SELECT tier_name, threshold FROM Reward_Tier WHERE threshold > ? ORDER BY threshold ASC LIMIT 1");
    $stNext->bind_param('i', $heldCount); $stNext->execute(); $nextTier = $stNext->get_result()->fetch_assoc();
?>
    <div class="win"><h2>Welcome, <?= h($custRow['name']) ?></h2><div class="body">
        <p class="desc">Member #<?= (int)$custRow['customer_id'] ?> &middot; <?= h($custRow['contact_number'] ?? '-') ?> &middot; Reward tier: <b><?= h($custRow['tier_name']) ?></b> &middot; Tickets purchased: <b><?= $heldCount ?></b>
        <?php if ($nextTier): ?>&middot; <?= max(0, (int)$nextTier['threshold'] - $heldCount) ?> more for <?= h($nextTier['tier_name']) ?><?php else: ?>&middot; Top tier reached<?php endif; ?></p>
        <?php if (!empty($custRow['perk'])): ?><p class="desc">Your perk: <?= h($custRow['perk']) ?></p><?php endif; ?>
    </div></div>

    <?php if ($page === 'portal'):
        // Upcoming events this customer has already booked tickets for.
        $myUpcomingSql = "SELECT c.concert_id,c.concert_date,c.start_time,v.venue_name,v.city,v.state,
                                 GROUP_CONCAT(DISTINCT p.performer_name ORDER BY p.performer_name SEPARATOR ', ') AS artists,
                                 COUNT(DISTINCT t.ticket_id) AS my_ticket_count
                          FROM Booking b
                          JOIN Ticket t ON t.booking_id=b.booking_id
                          JOIN Concert c ON c.concert_id=t.concert_id
                          JOIN Venue v ON v.venue_id=c.venue_id
                          LEFT JOIN Concert_Performer cp ON cp.concert_id=c.concert_id
                          LEFT JOIN Performer p ON p.performer_id=cp.performer_id
                          WHERE b.customer_id=? AND c.concert_date>=CURDATE()
                          GROUP BY c.concert_id,c.concert_date,c.start_time,v.venue_name,v.city,v.state
                          ORDER BY c.concert_date,c.start_time";
        $stMine = $rootConn->prepare($myUpcomingSql);
        $stMine->bind_param('i', $cid); $stMine->execute();
        $myUpcomingEvents = $stMine->get_result()->fetch_all(MYSQLI_ASSOC);
        $myTicketsEventId = (int)($_GET['my_tickets'] ?? 0);
        $ticketEventId = (int)($_GET['tickets'] ?? 0);
        $viewingEventTickets = ($myTicketsEventId > 0 || $ticketEventId > 0);
        $myTicketsEvent = null; $myEventTickets = [];
        if ($myTicketsEventId > 0) {
            $stMineEvent = $rootConn->prepare("SELECT c.concert_id,c.concert_date,c.start_time,v.venue_name,v.city,v.state,
                    GROUP_CONCAT(DISTINCT p.performer_name ORDER BY p.performer_name SEPARATOR ', ') AS artists
                FROM Concert c JOIN Venue v ON v.venue_id=c.venue_id
                LEFT JOIN Concert_Performer cp ON cp.concert_id=c.concert_id
                LEFT JOIN Performer p ON p.performer_id=cp.performer_id
                WHERE c.concert_id=? AND c.concert_date>=CURDATE()
                GROUP BY c.concert_id,c.concert_date,c.start_time,v.venue_name,v.city,v.state");
            $stMineEvent->bind_param('i', $myTicketsEventId); $stMineEvent->execute();
            $myTicketsEvent = $stMineEvent->get_result()->fetch_assoc();
            if ($myTicketsEvent) {
                $stMineTickets = $rootConn->prepare("SELECT t.ticket_id,t.seat_type,t.seat_num,t.price,t.ticket_status,b.booking_number
                    FROM Ticket t JOIN Booking b ON b.booking_id=t.booking_id
                    WHERE b.customer_id=? AND t.concert_id=?
                    ORDER BY b.booking_number,t.ticket_id");
                $stMineTickets->bind_param('ii', $cid, $myTicketsEventId); $stMineTickets->execute();
                $myEventTickets = $stMineTickets->get_result()->fetch_all(MYSQLI_ASSOC);
            }
        }
        $artistQ = trim((string)($_GET['artist_q'] ?? ''));
        $cityQ = trim((string)($_GET['city_q'] ?? ''));
        $where = ['c.concert_date >= CURDATE()']; $params = []; $types = '';
        if ($artistQ !== '') { $where[] = 'EXISTS (SELECT 1 FROM Concert_Performer cp2 JOIN Performer p2 ON p2.performer_id=cp2.performer_id WHERE cp2.concert_id=c.concert_id AND p2.performer_name LIKE ?)'; $params[] = '%' . $artistQ . '%'; $types .= 's'; }
        if ($cityQ !== '') { $where[] = 'v.city LIKE ?'; $params[] = '%' . $cityQ . '%'; $types .= 's'; }
        $sql = "SELECT c.concert_id,c.concert_date,c.start_time,v.venue_name,v.city,v.state,
                       GROUP_CONCAT(DISTINCT p.performer_name ORDER BY p.performer_name SEPARATOR ', ') AS artists,
                       COUNT(DISTINCT CASE WHEN t.booking_id IS NULL AND t.ticket_status='Active' THEN t.ticket_id END) AS available_count
                FROM Concert c JOIN Venue v ON v.venue_id=c.venue_id
                LEFT JOIN Concert_Performer cp ON cp.concert_id=c.concert_id
                LEFT JOIN Performer p ON p.performer_id=cp.performer_id
                LEFT JOIN Ticket t ON t.concert_id=c.concert_id
                WHERE " . implode(' AND ', $where) . " GROUP BY c.concert_id,c.concert_date,c.start_time,v.venue_name,v.city,v.state
                ORDER BY c.concert_date,c.start_time";
        $st = $rootConn->prepare($sql); if ($params) $st->bind_param($types, ...$params); $st->execute();
        $upcoming = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    ?>
    <?php if (!$viewingEventTickets): ?>
    <div class="win"><h2>My Upcoming Events</h2><div class="body">
        <?php if ($myTicketsEventId > 0): ?>
            <p><a class="btn" href="index.php?page=portal">&lt; Back to dashboard</a></p>
            <?php if (!$myTicketsEvent || !$myEventTickets): ?>
                <p class="desc">No upcoming tickets were found for this event in your bookings.</p>
            <?php else: ?>
                <p class="desc"><b><?= h($myTicketsEvent['artists'] ?: 'Concert') ?></b> &middot; <?= h(date('D, M j, Y', strtotime($myTicketsEvent['concert_date']))) ?> at <?= h(date('g:i A', strtotime($myTicketsEvent['start_time']))) ?><br><?= h($myTicketsEvent['venue_name']) ?> &middot; <?= h($myTicketsEvent['city'] . ', ' . trim($myTicketsEvent['state'])) ?></p>
                <div class="sunken"><table class="grid"><tr><th>Booking #</th><th>Ticket #</th><th>Type</th><th>Seat</th><th>Price paid</th><th>Status</th></tr>
                    <?php foreach ($myEventTickets as $ownedTicket): ?>
                        <tr><td><?= (int)$ownedTicket['booking_number'] ?></td><td><?= (int)$ownedTicket['ticket_id'] ?></td><td><?= h($ownedTicket['seat_type']) ?></td><td><?= cell($ownedTicket['seat_num']) ?></td><td>$<?= h(number_format((float)$ownedTicket['price'], 2)) ?></td><td><?= h($ownedTicket['ticket_status']) ?></td></tr>
                    <?php endforeach; ?>
                </table></div>
            <?php endif; ?>
        <?php elseif (!$myUpcomingEvents): ?>
            <p class="desc">You don't have tickets for any upcoming events yet. Browse the events below to find your next show.</p>
        <?php else: ?>
            <?php foreach ($myUpcomingEvents as $myEvent): ?>
                <div class="win"><h2><?= h($myEvent['artists'] ?: 'Concert') ?> :: <?= h(date('D, M j, Y', strtotime($myEvent['concert_date']))) ?></h2><div class="body">
                    <p class="desc"><b><?= h($myEvent['venue_name']) ?></b> &middot; <?= h($myEvent['city'] . ', ' . trim($myEvent['state'])) ?> &middot; <?= h(date('g:i A', strtotime($myEvent['start_time']))) ?></p>
                    <p><b><?= (int)$myEvent['my_ticket_count'] ?> ticket(s) booked</b></p>
                    <a class="btn" href="index.php?page=portal&amp;my_tickets=<?= (int)$myEvent['concert_id'] ?>">View tickets</a>
                </div></div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div></div>
    <?php endif; ?>

    <div class="win"><h2>Discover Upcoming Events</h2><div class="body">
        <?php if (!$viewingEventTickets): ?>
        <form method="get" action="index.php" class="row" style="margin-bottom:8px;">
            <input type="hidden" name="page" value="portal">
            <label>Artist<input type="text" name="artist_q" value="<?= h($artistQ) ?>" placeholder="Search artist" style="width:180px;"></label>
            <label>City<input type="text" name="city_q" value="<?= h($cityQ) ?>" placeholder="Search city" style="width:180px;"></label>
            <button class="btn">Search events</button><a class="btn" href="index.php?page=portal">Clear</a>
        </form>
        <?php endif; ?>
        <?php if ($ticketEventId > 0):
            $st = $rootConn->prepare("SELECT c.concert_id,c.concert_date,c.start_time,v.venue_name,v.city,v.state,
                       GROUP_CONCAT(DISTINCT p.performer_name ORDER BY p.performer_name SEPARATOR ', ') AS artists
                FROM Concert c JOIN Venue v ON v.venue_id=c.venue_id
                LEFT JOIN Concert_Performer cp ON cp.concert_id=c.concert_id
                LEFT JOIN Performer p ON p.performer_id=cp.performer_id
                WHERE c.concert_id=? AND c.concert_date>=CURDATE()
                GROUP BY c.concert_id,c.concert_date,c.start_time,v.venue_name,v.city,v.state");
            $st->bind_param('i',$ticketEventId); $st->execute(); $ticketEvent = $st->get_result()->fetch_assoc();
            $availableTickets = [];
            if ($ticketEvent) {
                $stT = $rootConn->prepare("SELECT ticket_id,seat_type,seat_num,price FROM Ticket WHERE concert_id=? AND booking_id IS NULL AND ticket_status='Active' ORDER BY FIELD(seat_type,'Regular','VIP','Floor'),price,ticket_id");
                $stT->bind_param('i',$ticketEventId); $stT->execute(); $availableTickets = $stT->get_result()->fetch_all(MYSQLI_ASSOC);
            }
        ?>
            <p><a class="btn" href="index.php?page=portal<?= ($artistQ !== '' || $cityQ !== '') ? '&amp;artist_q='.urlencode($artistQ).'&amp;city_q='.urlencode($cityQ) : '' ?>">&lt; Back to events</a></p>
            <?php if (!$ticketEvent): ?>
                <div class="win"><h2>Event unavailable</h2><div class="body"><p>This event could not be found or is no longer upcoming.</p></div></div>
            <?php else: ?>
                <div class="win"><h2><?= h($ticketEvent['artists'] ?: 'Concert') ?> :: <?= h(date('D, M j, Y', strtotime($ticketEvent['concert_date']))) ?></h2><div class="body">
                    <p class="desc"><b><?= h($ticketEvent['venue_name']) ?></b> &middot; <?= h($ticketEvent['city'] . ', ' . trim($ticketEvent['state'])) ?> &middot; <?= h(date('g:i A', strtotime($ticketEvent['start_time']))) ?></p>
                    <?php if ($availableTickets): $canBook = custCan('book'); ?>
                    <?php if ($canBook): ?><form method="post" action="index.php">
                        <input type="hidden" name="do" value="customer_checkout_preview"><input type="hidden" name="concert_id" value="<?= $ticketEventId ?>"><?php endif; ?>
                        <div class="sunken"><table class="grid"><tr><?php if ($canBook): ?><th>Select</th><?php endif; ?><th>Ticket</th><th>Seat</th><th>Price</th></tr>
                        <?php foreach ($availableTickets as $ticket): ?><tr>
                            <?php if ($canBook): ?><td><input type="checkbox" name="ticket_ids[]" value="<?= (int)$ticket['ticket_id'] ?>"></td><?php endif; ?>
                            <td><?= h($ticket['seat_type']) ?></td><td><?= cell($ticket['seat_num']) ?></td><td>$<?= h(number_format((float)$ticket['price'],2)) ?></td>
                        </tr><?php endforeach; ?></table></div>
                        <?php if ($canBook): ?>
                        <div class="row" style="margin-top:8px;"><button class="btn" type="submit">Purchase selected tickets</button></div>
                        <p class="hint">You'll review your tier discount, order total, and intended payment method on the next page. No payment will be processed.</p>
                    </form><?php endif; ?>
                    <?php else: ?><p class="hint">This event is sold out. There are currently no available tickets.</p><?php endif; ?>
                </div></div>
            <?php endif; ?>
        <?php else: ?>
            <?php if (!$upcoming): ?><p>No upcoming events match your search.</p><?php endif; ?>
            <?php foreach ($upcoming as $ev): ?>
            <div class="win"><h2><?= h($ev['artists'] ?: 'Concert') ?> :: <?= h(date('D, M j, Y', strtotime($ev['concert_date']))) ?></h2><div class="body">
                <p class="desc"><b><?= h($ev['venue_name']) ?></b> &middot; <?= h($ev['city'] . ', ' . trim($ev['state'])) ?> &middot; <?= h(date('g:i A', strtotime($ev['start_time']))) ?></p>
                <p><b><?= (int)$ev['available_count'] > 0 ? (int)$ev['available_count'] . ' ticket(s) available' : 'Sold out' ?></b></p>
                <a class="btn" href="index.php?page=portal&amp;tickets=<?= (int)$ev['concert_id'] ?><?= ($artistQ !== '' || $cityQ !== '') ? '&amp;artist_q='.urlencode($artistQ).'&amp;city_q='.urlencode($cityQ) : '' ?>">View tickets</a>
            </div></div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div></div>
    <?php elseif ($page === 'checkout'):
        $pending = $_SESSION['pending_customer_checkout'] ?? [];
        $checkoutConcertId = (int)($pending['concert_id'] ?? 0);
        $checkoutTicketIds = array_values(array_unique(array_filter(array_map('intval', (array)($pending['ticket_ids'] ?? [])), fn($v) => $v > 0)));
        $checkoutEvent = null; $checkoutTickets = []; $checkoutSubtotal = 0.0;
        if ($checkoutConcertId > 0 && $checkoutTicketIds) {
            $st = $rootConn->prepare("SELECT c.concert_id,c.concert_date,c.start_time,v.venue_name,v.city,v.state,GROUP_CONCAT(DISTINCT p.performer_name ORDER BY p.performer_name SEPARATOR ', ') AS artists FROM Concert c JOIN Venue v ON v.venue_id=c.venue_id LEFT JOIN Concert_Performer cp ON cp.concert_id=c.concert_id LEFT JOIN Performer p ON p.performer_id=cp.performer_id WHERE c.concert_id=? AND c.concert_date>=CURDATE() GROUP BY c.concert_id,c.concert_date,c.start_time,v.venue_name,v.city,v.state");
            $st->bind_param('i',$checkoutConcertId); $st->execute(); $checkoutEvent = $st->get_result()->fetch_assoc();
            if ($checkoutEvent) {
                $marks = implode(',', array_fill(0, count($checkoutTicketIds), '?'));
                $st = $rootConn->prepare("SELECT ticket_id,seat_type,seat_num,price FROM Ticket WHERE concert_id=? AND booking_id IS NULL AND ticket_status='Active' AND ticket_id IN ($marks) ORDER BY ticket_id");
                $params = array_merge([$checkoutConcertId], $checkoutTicketIds);
                $st->bind_param('i' . str_repeat('i', count($checkoutTicketIds)), ...$params); $st->execute();
                $checkoutTickets = $st->get_result()->fetch_all(MYSQLI_ASSOC);
            }
        }
        if (!$checkoutEvent || count($checkoutTickets) !== count($checkoutTicketIds)) {
            unset($_SESSION['pending_customer_checkout']);
        } else {
            foreach ($checkoutTickets as $checkoutTicket) $checkoutSubtotal += (float)$checkoutTicket['price'];
        }
        $checkoutDiscountPercent = customerTierDiscountPercent($custRow['perk'] ?? '');
        $checkoutDiscountAmount = round($checkoutSubtotal * $checkoutDiscountPercent / 100, 2);
        $checkoutTotal = max(0, round($checkoutSubtotal - $checkoutDiscountAmount, 2));
    ?>
    <div class="win"><h2>Review Your Order</h2><div class="body">
        <?php if (!$checkoutEvent || count($checkoutTickets) !== count($checkoutTicketIds)): ?>
            <p class="desc">Your selected tickets are no longer available or your checkout has expired. Please return to the event list and select tickets again.</p>
            <a class="btn" href="index.php?page=portal">Browse events</a>
        <?php else: ?>
            <p class="desc"><b><?= h($checkoutEvent['artists'] ?: 'Concert') ?></b> &middot; <?= h(date('D, M j, Y',strtotime($checkoutEvent['concert_date']))) ?> at <?= h(date('g:i A',strtotime($checkoutEvent['start_time']))) ?><br><?= h($checkoutEvent['venue_name']) ?> &middot; <?= h($checkoutEvent['city'].', '.trim($checkoutEvent['state'])) ?></p>
            <div class="sunken"><table class="grid"><tr><th>Ticket</th><th>Seat</th><th>Price</th></tr>
                <?php foreach ($checkoutTickets as $checkoutTicket): ?><tr><td><?= h($checkoutTicket['seat_type']) ?></td><td><?= cell($checkoutTicket['seat_num']) ?></td><td>$<?= h(number_format((float)$checkoutTicket['price'],2)) ?></td></tr><?php endforeach; ?>
            </table></div>
            <div style="max-width:420px;margin:12px 0 4px auto;">
                <div class="row" style="justify-content:space-between;"><span>Subtotal</span><b>$<?= h(number_format($checkoutSubtotal,2)) ?></b></div>
                <div class="row" style="justify-content:space-between;"><span><?= h($custRow['tier_name']) ?> tier discount (<?= h(number_format($checkoutDiscountPercent,2)) ?>%)</span><b>−$<?= h(number_format($checkoutDiscountAmount,2)) ?></b></div>
                <hr><div class="row" style="justify-content:space-between;font-size:1.15em;"><b>Total due</b><b>$<?= h(number_format($checkoutTotal,2)) ?></b></div>
            </div>
            <p class="hint">Your reward-tier discount is calculated automatically from your member tier. This is a class-project demo: no payment is charged or card details collected.</p>
            <form method="post" action="index.php" style="margin-top:12px;">
                <input type="hidden" name="do" value="customer_purchase">
                <label>Confirm intended payment method
                    <select name="payment_method" required style="min-width:220px;"><option value="">Choose method</option><option>Card</option><option>Visa</option><option>MasterCard</option><option>Apple Pay</option><option>CashApp</option><option>Paypal</option></select>
                </label>
                <div class="row" style="margin-top:10px;"><button class="btn" type="submit" onclick="return confirm('Confirm this demo booking? No payment will be processed.');">Confirm booking</button><a class="btn" href="index.php?page=portal&amp;tickets=<?= $checkoutConcertId ?>">Back to tickets</a></div>
            </form>
        <?php endif; ?>
    </div></div>
    <?php elseif ($page === 'bookings'):
        $st = $rootConn->prepare("SELECT b.booking_id,b.booking_number,b.purchase_date,b.payment_method,
                    COUNT(t.ticket_id) AS ticket_count,CASE WHEN COALESCE(b.total_amount,0) > 0 THEN b.total_amount ELSE COALESCE(SUM(t.price),0) END AS total
             FROM Booking b LEFT JOIN Ticket t ON t.booking_id=b.booking_id
             WHERE b.customer_id=? GROUP BY b.booking_id,b.booking_number,b.purchase_date,b.payment_method
             ORDER BY b.purchase_date DESC,b.booking_id DESC");
        $st->bind_param('i',$cid); $st->execute(); $bookings = $st->get_result()->fetch_all(MYSQLI_ASSOC);
        $st = $rootConn->prepare("SELECT b.booking_number,b.purchase_date,t.ticket_id,t.seat_type,t.seat_num,t.price,t.ticket_status,
                    c.concert_date,c.start_time,v.venue_name,v.city,v.state,
                    GROUP_CONCAT(DISTINCT p.performer_name ORDER BY p.performer_name SEPARATOR ', ') AS artists
             FROM Booking b JOIN Ticket t ON t.booking_id=b.booking_id
             JOIN Concert c ON c.concert_id=t.concert_id JOIN Venue v ON v.venue_id=c.venue_id
             LEFT JOIN Concert_Performer cp ON cp.concert_id=c.concert_id LEFT JOIN Performer p ON p.performer_id=cp.performer_id
             WHERE b.customer_id=? GROUP BY b.booking_number,b.purchase_date,t.ticket_id,t.seat_type,t.seat_num,t.price,t.ticket_status,c.concert_date,c.start_time,v.venue_name,v.city,v.state
             ORDER BY b.purchase_date DESC,c.concert_date,t.ticket_id");
        $st->bind_param('i',$cid); $st->execute(); $history = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    ?>
    <div class="win"><h2>Booking History</h2><div class="body"><div class="sunken"><table class="grid">
        <tr><th>Booking #</th><th>Purchased</th><th>Payment method</th><th>Tickets</th><th>Total</th></tr>
        <?php foreach ($bookings as $b): ?><tr><td><?= (int)$b['booking_number'] ?></td><td><?= $b['purchase_date'] ? h(date('M j, Y g:i A',strtotime($b['purchase_date']))) : '-' ?></td><td><?= cell($b['payment_method']) ?></td><td><?= (int)$b['ticket_count'] ?></td><td>$<?= h(number_format((float)$b['total'],2)) ?></td></tr><?php endforeach; ?>
        <?php if (!$bookings): ?><tr><td colspan="5">You have no bookings yet.</td></tr><?php endif; ?>
    </table></div></div></div>
    <div class="win"><h2>Booked Tickets</h2><div class="body"><div class="sunken"><table class="grid">
        <tr><th>Booking #</th><th>Event</th><th>Date</th><th>Venue</th><th>Location</th><th>Ticket</th><th>Seat</th><th>Price</th><th>Status</th></tr>
        <?php foreach ($history as $t): ?><tr><td><?= (int)$t['booking_number'] ?></td><td><?= h($t['artists'] ?: 'Concert') ?></td><td><?= h(date('M j, Y',strtotime($t['concert_date']))) ?> <?= h(date('g:i A',strtotime($t['start_time']))) ?></td><td><?= h($t['venue_name']) ?></td><td><?= h($t['city'].', '.trim($t['state'])) ?></td><td><?= h($t['seat_type']) ?></td><td><?= cell($t['seat_num']) ?></td><td>$<?= h(number_format((float)$t['price'],2)) ?></td><td><?= h($t['ticket_status']) ?></td></tr><?php endforeach; ?>
        <?php if (!$history): ?><tr><td colspan="9">No booked tickets to display.</td></tr><?php endif; ?>
    </table></div></div></div>
    <?php else: ?>
    <div class="win"><h2>Settings</h2><div class="body">
        <p class="desc">Your phone number is what you use to log in. Current number: <b><?= h($custRow['contact_number'] ?? '-') ?></b></p>
        <?php if (custCan('phone')): ?>
        <form method="post" action="index.php" class="row">
            <input type="hidden" name="do" value="customer_update_phone">
            <label>New phone number:<input type="text" name="phone" inputmode="tel" autocomplete="tel" maxlength="20" placeholder="e.g. 815 404 3782" required style="width:220px;"></label>
            <button class="btn" type="submit">Change phone number</button>
        </form>
        <p class="hint">A number that another member already uses can't be taken.</p>
        <?php endif; ?>
    </div></div>
    <?php endif; ?>
<?php endif; ?>

<?php /* ===================== BLOCKED (staff: nothing to show) ===================== */ elseif ($page === 'blocked'): ?>

<?php /* ===================== PERMISSIONS (admin) ===================== */ elseif ($page === 'permissions'):
    $rels = listRelations($conn);
    $det = staffAccessDetail($conn, $STAFF_DB['user']);
    $staffExists = true;
    try {
        $st = $conn->prepare("SELECT COUNT(*) AS c FROM mysql.user WHERE User = ? AND Host = 'localhost'");
        $st->bind_param("s", $STAFF_DB['user']); $st->execute();
        $staffExists = (int)$st->get_result()->fetch_assoc()['c'] > 0;
    } catch (mysqli_sql_exception $e) { /* can't tell: assume it exists */ }
?>
    <?php if (!$staffExists): ?><div class="msg err">The staff database user <b><?= h($STAFF_DB['user']) ?></b> doesn't exist yet. Re-import the .sql file to create it, then set permissions here.</div><?php endif; ?>
    <div class="win"><h2>Staff permissions</h2><div class="body">
        <p class="desc">Choose which pages <b>staff</b> get and what customers can do, plus what staff can do with each table and view. <b>Read</b> = look only. <b>Read &amp; write</b> = add, edit and remove rows. Views are read-only. This sets the real MySQL permissions of <code><?= h($STAFF_DB['user']) ?></code>, so it applies everywhere. Managers always have full access.</p>
        <form method="post" action="index.php">
            <h3 style="margin:0 0 4px;">Pages</h3>
            <p class="desc">Which pages appear in the staff menu. <b>View only</b> hides the add / edit / remove options. A page also needs the table permissions listed under "Needs" (below).</p>
            <div class="sunken" style="max-height:none; margin-bottom:8px;"><table class="grid">
                <tr><th>Page</th><th>Hidden</th><th>View only</th><th>View &amp; edit</th><th>Needs (tables / views)</th><th>Status for staff</th></tr>
                <?php foreach ($STAFF_PAGES as $pg):
                    $pl = $PAGE_LEVELS[$pg] ?? 'none';
                    $missR = []; $missW = [];
                    foreach ($PAGE_NEEDS[$pg] as $r) if (($det[$r]['level'] ?? 'none') === 'none') $missR[] = displayName($r);
                    foreach ($PAGE_WRITE[$pg] as $r) if (($det[$r]['level'] ?? 'none') !== 'write') $missW[] = displayName($r); ?>
                    <tr>
                        <td><b><?= h(ucfirst($pg)) ?></b></td>
                        <td><input type="radio" name="pages[<?= h($pg) ?>]" value="none"  <?= $pl === 'none' ? 'checked' : '' ?>></td>
                        <td><input type="radio" name="pages[<?= h($pg) ?>]" value="read"  <?= $pl === 'read' ? 'checked' : '' ?>></td>
                        <td><input type="radio" name="pages[<?= h($pg) ?>]" value="write" <?= $pl === 'write' ? 'checked' : '' ?>></td>
                        <td class="wrap">read: <?= h(implode(', ', array_map('displayName', $PAGE_NEEDS[$pg]))) ?><br>edit: write on <?= h(implode(', ', array_map('displayName', $PAGE_WRITE[$pg]))) ?></td>
                        <td class="wrap">
                            <?php if ($pl === 'none'): ?><span class="hint" style="margin-left:0;">hidden</span>
                            <?php elseif ($missR): ?><b style="color:#a00000;">hidden: no read on <?= h(implode(', ', $missR)) ?></b>
                            <?php elseif ($pl === 'write' && $missW): ?><b style="color:#a06000;">view only: no write on <?= h(implode(', ', $missW)) ?></b>
                            <?php else: ?><b style="color:#006000;"><?= $pl === 'write' ? 'view &amp; edit' : 'view only' ?></b><?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </table></div>
            <h3 style="margin:0 0 4px;">Customers</h3>
            <p class="desc">What <b>customers</b> (members who log in with their phone number) can do. Everything is on by default. Their dashboard and event list are always available.</p>
            <div class="sunken" style="max-height:none; margin-bottom:8px; padding:4px 8px;">
                <?php foreach ($CUST_FEATURES as $fk => $fl): ?>
                    <div><label><input type="checkbox" name="cust[<?= h($fk) ?>]" value="1" <?= custCan($fk) ? 'checked' : '' ?>> <?= h($fl) ?></label></div>
                <?php endforeach; ?>
            </div>
            <h3 style="margin:0 0 4px;">Tables &amp; views</h3>
            <div class="sunken" style="max-height:none;"><table class="grid">
                <tr><th>Relation</th><th>Type</th><th>No access</th><th>Read</th><th>Read &amp; write</th><th>Used by</th></tr>
                <?php foreach ($rels as $rel):
                    $n = $rel['name']; $k = strtolower($n);
                    $d = $det[$k] ?? ['level' => 'none', 'custom' => false];
                    $isV = $rel['type'] === 'view'; ?>
                    <tr>
                        <td><b><?= h(displayName($n)) ?></b>
                            <?php if ($d['custom']): ?><span class="badge" style="background:#ffffa0;" title="Grants don't exactly match a level. Saving will reset them to the chosen level.">custom</span><?php endif; ?>
                            <?php if (isset($STAFF_LOCKED_COLUMNS[$k])): ?><br><span class="hint" style="margin-left:0;">column <?= h(implode(', ', $STAFF_LOCKED_COLUMNS[$k])) ?> is always read-only for staff</span><?php endif; ?>
                        </td>
                        <td><?= $isV ? 'view' : 'table' ?></td>
                        <td><input type="radio" name="access[<?= h($n) ?>]" value="none"  <?= $d['level'] === 'none' ? 'checked' : '' ?>></td>
                        <td><input type="radio" name="access[<?= h($n) ?>]" value="read"  <?= $d['level'] === 'read' ? 'checked' : '' ?>></td>
                        <td><input type="radio" name="access[<?= h($n) ?>]" value="write" <?= $d['level'] === 'write' && !$isV ? 'checked' : '' ?> <?= $isV ? 'disabled' : '' ?>></td>
                        <td><?= h($USED_BY[$k] ?? '-') ?></td>
                    </tr>
                <?php endforeach; ?>
            </table></div>
            <p>
                <button class="btn" name="do" value="perm_save">Save permissions</button>
                <button class="btn" name="do" value="perm_reset" onclick="return confirm('Reset staff permissions to the recommended defaults?');">Reset to defaults</button>
            </p>
        </form>
    </div></div>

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
