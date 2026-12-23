<?php
/**
 * Qamaras Apartments — PHP API bootstrap.
 * SQLite via PDO; the database file lives OUTSIDE the document root
 * in ~/qamaras_data/qamaras.sqlite so it is never web-readable.
 * To move to MySQL later: change DSN below, everything else stays.
 */

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');

const DB_DIR_NAME = 'qamaras_data';

function db(): PDO {
  static $pdo = null;
  if ($pdo !== null) return $pdo;

  $home = dirname($_SERVER['DOCUMENT_ROOT'] ?? dirname(__DIR__, 1));
  // Document root is /home/<user>/qamaras.co.za → data dir /home/<user>/qamaras_data
  $dir = $home . '/' . DB_DIR_NAME;
  if (!is_dir($dir)) {
    @mkdir($dir, 0750, true);
  }
  if (!is_dir($dir) || !is_writable($dir)) {
    // Fallback: keep inside the api folder but deny web access via .htaccess
    $dir = __DIR__ . '/data';
    if (!is_dir($dir)) @mkdir($dir, 0750, true);
    @file_put_contents($dir . '/.htaccess', "Require all denied\n");
  }

  $pdo = new PDO('sqlite:' . $dir . '/qamaras.sqlite');
  $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
  $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
  $pdo->exec('PRAGMA journal_mode = WAL');
  $pdo->exec('PRAGMA foreign_keys = ON');
  migrate_schema($pdo);
  return $pdo;
}

function migrate_schema(PDO $pdo): void {
  $pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS apartments (
  id TEXT PRIMARY KEY,
  slug TEXT UNIQUE NOT NULL,
  name TEXT NOT NULL,
  tagline TEXT DEFAULT '',
  description TEXT DEFAULT '',
  max_guests INTEGER DEFAULT 6,
  bedrooms INTEGER DEFAULT 2,
  beds INTEGER DEFAULT 3,
  bathrooms INTEGER DEFAULT 2,
  base_rate REAL DEFAULT 5400,
  featured_image TEXT,
  gallery TEXT DEFAULT '[]',
  amenities TEXT DEFAULT '[]',
  sort_order INTEGER DEFAULT 0,
  is_active INTEGER DEFAULT 1
);
CREATE TABLE IF NOT EXISTS bookings (
  id TEXT PRIMARY KEY,
  apartment_id TEXT NOT NULL,
  guest_name TEXT NOT NULL,
  email TEXT NOT NULL,
  phone TEXT NOT NULL,
  country TEXT,
  check_in TEXT NOT NULL,
  check_out TEXT NOT NULL,
  guests INTEGER NOT NULL,
  adults INTEGER NOT NULL,
  children INTEGER NOT NULL DEFAULT 0,
  message TEXT,
  status TEXT NOT NULL DEFAULT 'enquiry',
  quoted_total REAL,
  deposit_acknowledged INTEGER NOT NULL DEFAULT 0,
  rules_accepted INTEGER NOT NULL DEFAULT 0,
  created_at TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE TABLE IF NOT EXISTS blocked_dates (
  id TEXT PRIMARY KEY,
  apartment_id TEXT NOT NULL,
  start_date TEXT NOT NULL,
  end_date TEXT NOT NULL,
  reason TEXT DEFAULT 'booking'
);
CREATE TABLE IF NOT EXISTS rates (
  id TEXT PRIMARY KEY,
  apartment_id TEXT,
  start_date TEXT NOT NULL,
  end_date TEXT NOT NULL,
  nightly_rate REAL NOT NULL,
  label TEXT
);
CREATE TABLE IF NOT EXISTS guides (
  id TEXT PRIMARY KEY,
  slug TEXT UNIQUE NOT NULL,
  title TEXT NOT NULL,
  category TEXT NOT NULL,
  excerpt TEXT DEFAULT '',
  content TEXT DEFAULT '',
  hero_image TEXT,
  distance_from_qamaras TEXT DEFAULT '',
  best_for TEXT DEFAULT '',
  price_level TEXT DEFAULT '',
  featured INTEGER DEFAULT 0,
  sort_order INTEGER DEFAULT 0
);
CREATE TABLE IF NOT EXISTS directory_items (
  id TEXT PRIMARY KEY,
  name TEXT NOT NULL,
  category TEXT DEFAULT '',
  walk_time_minutes INTEGER,
  note TEXT,
  maps_url TEXT,
  is_active INTEGER DEFAULT 1,
  sort_order INTEGER DEFAULT 0
);
CREATE TABLE IF NOT EXISTS check_ins (
  id TEXT PRIMARY KEY,
  apartment_id TEXT NOT NULL,
  guest_name TEXT NOT NULL,
  items_total INTEGER NOT NULL,
  items_verified INTEGER NOT NULL,
  flagged TEXT,
  note TEXT,
  deposit_acknowledged INTEGER NOT NULL DEFAULT 0,
  rules_accepted INTEGER NOT NULL DEFAULT 0,
  created_at TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE TABLE IF NOT EXISTS admins (
  id TEXT PRIMARY KEY,
  email TEXT UNIQUE NOT NULL,
  name TEXT DEFAULT '',
  password_hash TEXT NOT NULL,
  created_at TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE TABLE IF NOT EXISTS settings (
  key TEXT PRIMARY KEY,
  value TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS ical_feeds (
  id TEXT PRIMARY KEY,
  apartment_id TEXT NOT NULL,
  source TEXT NOT NULL DEFAULT 'other',
  url TEXT NOT NULL,
  last_synced_at TEXT,
  last_status TEXT
);
CREATE TABLE IF NOT EXISTS events (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  ts TEXT NOT NULL,
  day TEXT NOT NULL,
  hour INTEGER NOT NULL,
  dow INTEGER NOT NULL,
  vid TEXT NOT NULL,
  sid TEXT NOT NULL,
  type TEXT NOT NULL,
  name TEXT NOT NULL,
  path TEXT,
  section TEXT,
  item TEXT,
  referrer TEXT,
  ref_domain TEXT,
  channel TEXT,
  utm_source TEXT,
  utm_medium TEXT,
  utm_campaign TEXT,
  utm_term TEXT,
  utm_content TEXT,
  click_id TEXT,
  landing TEXT,
  device TEXT,
  browser TEXT,
  os TEXT,
  lang TEXT,
  tz TEXT,
  is_new INTEGER DEFAULT 0,
  value REAL,
  props TEXT
);
CREATE INDEX IF NOT EXISTS ev_day ON events(day);
CREATE INDEX IF NOT EXISTS ev_ts ON events(ts);
CREATE INDEX IF NOT EXISTS ev_sid ON events(sid);
CREATE INDEX IF NOT EXISTS ev_vid ON events(vid);
CREATE INDEX IF NOT EXISTS ev_name ON events(type, name);
CREATE INDEX IF NOT EXISTS ev_item ON events(section, item);
SQL);
  // Booking attribution columns (added in place, safe to repeat)
  $have = [];
  foreach ($pdo->query("PRAGMA table_info(bookings)")->fetchAll() as $c) $have[$c['name']] = true;
  foreach (['vid', 'channel', 'utm_source', 'utm_medium', 'utm_campaign'] as $col) {
    if (!isset($have[$col])) $pdo->exec("ALTER TABLE bookings ADD COLUMN $col TEXT");
  }
  // Guest email capture at check-in + email log + unsubscribes
  $have = [];
  foreach ($pdo->query("PRAGMA table_info(check_ins)")->fetchAll() as $c) $have[$c['name']] = true;
  foreach (['email' => 'TEXT', 'marketing_ok' => 'INTEGER DEFAULT 0', 'welcome_sent_at' => 'TEXT'] as $col => $type) {
    if (!isset($have[$col])) $pdo->exec("ALTER TABLE check_ins ADD COLUMN $col $type");
  }
  $pdo->exec("CREATE TABLE IF NOT EXISTS email_log (id TEXT PRIMARY KEY, to_email TEXT NOT NULL, template TEXT NOT NULL, subject TEXT, ok INTEGER DEFAULT 1, created_at TEXT NOT NULL DEFAULT (datetime('now')))");
  $pdo->exec("CREATE TABLE IF NOT EXISTS email_unsub (email TEXT PRIMARY KEY, created_at TEXT NOT NULL DEFAULT (datetime('now')))");
}

function uuid4(): string {
  $d = random_bytes(16);
  $d[6] = chr((ord($d[6]) & 0x0f) | 0x40);
  $d[8] = chr((ord($d[8]) & 0x3f) | 0x80);
  return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4));
}

function json_out($data, int $status = 200): void {
  http_response_code($status);
  header('Content-Type: application/json; charset=utf-8');
  header('Cache-Control: no-store');
  echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  exit;
}

function fail(string $message, int $status = 400): void {
  json_out(['error' => $message], $status);
}

function read_json(): array {
  $raw = file_get_contents('php://input');
  if ($raw === false || $raw === '') return [];
  $data = json_decode($raw, true);
  return is_array($data) ? $data : [];
}

function start_session(): void {
  if (session_status() === PHP_SESSION_ACTIVE) return;
  session_name('qamaras_admin');
  session_set_cookie_params([
    'lifetime' => 60 * 60 * 24 * 14,
    'path' => '/',
    'secure' => !empty($_SERVER['HTTPS']),
    'httponly' => true,
    'samesite' => 'Lax',
  ]);
  session_start();
}

function current_admin(): ?array {
  start_session();
  if (empty($_SESSION['admin_id'])) return null;
  $st = db()->prepare('SELECT id, email, name FROM admins WHERE id = ?');
  $st->execute([$_SESSION['admin_id']]);
  $row = $st->fetch();
  return $row ?: null;
}

function require_admin(): array {
  $admin = current_admin();
  if (!$admin) fail('Not signed in', 401);
  return $admin;
}

/** Normalize an apartment row for JSON output. */
function apartment_out(array $r): array {
  $r['gallery'] = json_decode($r['gallery'] ?: '[]', true) ?: [];
  $r['amenities'] = json_decode($r['amenities'] ?: '[]', true) ?: [];
  $r['max_guests'] = (int) $r['max_guests'];
  $r['bedrooms'] = (int) $r['bedrooms'];
  $r['beds'] = (int) $r['beds'];
  $r['bathrooms'] = (int) $r['bathrooms'];
  $r['base_rate'] = (float) $r['base_rate'];
  $r['sort_order'] = (int) $r['sort_order'];
  $r['is_active'] = (bool) $r['is_active'];
  return $r;
}

function guide_out(array $r): array {
  $r['featured'] = (bool) $r['featured'];
  $r['sort_order'] = (int) $r['sort_order'];
  return $r;
}


/* ---------- settings & channel sync (Booking.com / Airbnb iCal) ---------- */

function setting_get(string $key): ?string {
  $st = db()->prepare('SELECT value FROM settings WHERE key = ?');
  $st->execute([$key]);
  $row = $st->fetch();
  return $row ? (string) $row['value'] : null;
}

function setting_set(string $key, string $value): void {
  db()->prepare('INSERT INTO settings (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value')
    ->execute([$key, $value]);
}

function site_salt(): string {
  $salt = setting_get('salt');
  if ($salt === null) {
    $salt = bin2hex(random_bytes(16));
    setting_set('salt', $salt);
  }
  return $salt;
}

/** Per-apartment token for the public iCal export URL. */
function ical_token(string $apartmentId): string {
  return substr(hash('sha256', site_salt() . '|ics|' . $apartmentId), 0, 20);
}

/** Fetch a URL with a short timeout; returns [body|null, info string]. */
function fetch_url(string $url): array {
  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_MAXREDIRS => 3,
    CURLOPT_TIMEOUT => 12,
    CURLOPT_CONNECTTIMEOUT => 8,
    CURLOPT_USERAGENT => 'Qamaras-Calendar-Sync/1.0 (+https://qamaras.co.za)',
  ]);
  $body = curl_exec($ch);
  $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
  $err = curl_error($ch);
  curl_close($ch);
  if ($body === false || $code >= 400 || $code === 0) {
    return [null, 'HTTP ' . $code . ($err ? " ($err)" : '')];
  }
  return [$body, 'HTTP ' . $code];
}

/** Parse VEVENT date ranges out of an ICS body. Returns [[start, end], ...] as Y-m-d. */
function parse_ics_ranges(string $ics): array {
  // Unfold wrapped lines (CRLF + space/tab continuation)
  $ics = preg_replace('/\r\n[ \t]/', '', $ics);
  $ranges = [];
  if (!preg_match_all('/BEGIN:VEVENT(.*?)END:VEVENT/s', $ics, $events)) return [];
  foreach ($events[1] as $ev) {
    $start = null; $end = null;
    if (preg_match('/DTSTART[^:]*:(\d{8})/', $ev, $m)) $start = $m[1];
    if (preg_match('/DTEND[^:]*:(\d{8})/', $ev, $m)) $end = $m[1];
    if ($start === null) continue;
    if ($end === null) $end = date('Ymd', strtotime($start . ' +1 day'));
    $fmt = fn(string $d) => substr($d, 0, 4) . '-' . substr($d, 4, 2) . '-' . substr($d, 6, 2);
    $ranges[] = [$fmt($start), $fmt($end)];
  }
  return $ranges;
}

/** Sync one feed row: fetch, parse, replace its blocked_dates. */
function sync_ical_feed(array $feed): string {
  [$body, $info] = fetch_url($feed['url']);
  $pdo = db();
  if ($body === null) {
    $pdo->prepare('UPDATE ical_feeds SET last_synced_at = datetime(\'now\'), last_status = ? WHERE id = ?')
      ->execute(['failed: ' . $info, $feed['id']]);
    return 'failed: ' . $info;
  }
  $ranges = parse_ics_ranges($body);
  $pdo->prepare("DELETE FROM blocked_dates WHERE reason LIKE ?")->execute(['ical:' . $feed['id'] . '%']);
  $st = $pdo->prepare('INSERT INTO blocked_dates (id, apartment_id, start_date, end_date, reason) VALUES (?, ?, ?, ?, ?)');
  foreach ($ranges as [$startDate, $endDate]) {
    $st->execute([uuid4(), $feed['apartment_id'], $startDate, $endDate, 'ical:' . $feed['id'] . ' (' . $feed['source'] . ')']);
  }
  $status = 'ok: ' . count($ranges) . ' blocks';
  $pdo->prepare('UPDATE ical_feeds SET last_synced_at = datetime(\'now\'), last_status = ? WHERE id = ?')
    ->execute([$status, $feed['id']]);
  return $status;
}

/** Sync feeds that haven't synced in $maxAgeSeconds. Best effort, capped. */
function sync_stale_feeds(?string $apartmentId = null, int $maxAgeSeconds = 10800, int $cap = 4): void {
  try {
    $sql = 'SELECT * FROM ical_feeds WHERE (last_synced_at IS NULL OR last_synced_at < datetime(\'now\', ?))';
    $args = ['-' . $maxAgeSeconds . ' seconds'];
    if ($apartmentId !== null) { $sql .= ' AND apartment_id = ?'; $args[] = $apartmentId; }
    $st = db()->prepare($sql . ' LIMIT ' . $cap);
    $st->execute($args);
    foreach ($st->fetchAll() as $feed) {
      sync_ical_feed($feed);
    }
  } catch (Throwable $e) {
    /* availability must still answer */
  }
}
