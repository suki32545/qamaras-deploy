<?php
// Admin-only analytics reporting. GET ?action=report|live
require __DIR__ . '/bootstrap.php';
require_admin();
header('Cache-Control: no-store');

$action = $_GET['action'] ?? 'report';
$pdo = db();
$tz = new DateTimeZone('Africa/Johannesburg');
$today = (new DateTime('now', $tz))->format('Y-m-d');

function q(PDO $pdo, string $sql, array $p = []): array { $s = $pdo->prepare($sql); $s->execute($p); return $s->fetchAll(PDO::FETCH_ASSOC); }
function one(PDO $pdo, string $sql, array $p = []) { $r = q($pdo, $sql, $p); return $r ? array_values($r[0])[0] : 0; }
function valid_day(?string $d, string $fallback): string { return ($d && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) ? $d : $fallback; }

if ($action === 'live') {
  $since5 = (new DateTime('-5 minutes', $tz))->format('c');
  $since30 = (new DateTime('-30 minutes', $tz))->format('c');
  json_out([
    'active_5' => (int) one($pdo, "SELECT COUNT(DISTINCT vid) FROM events WHERE ts >= ?", [$since5]),
    'active_30' => (int) one($pdo, "SELECT COUNT(DISTINCT vid) FROM events WHERE ts >= ?", [$since30]),
    'pages' => q($pdo, "SELECT path, COUNT(DISTINCT vid) AS visitors FROM events WHERE ts >= ? AND type='page' GROUP BY path ORDER BY visitors DESC LIMIT 8", [$since30]),
    'recent' => q($pdo, "SELECT ts, type, name, path, channel, device FROM events WHERE ts >= ? ORDER BY id DESC LIMIT 25", [$since30]),
  ]);
}

if ($action !== 'report') fail('Unknown action', 404);

$to = valid_day($_GET['to'] ?? null, $today);
$from = valid_day($_GET['from'] ?? null, (new DateTime('-27 days', $tz))->format('Y-m-d'));
if ($from > $to) { $t = $from; $from = $to; $to = $t; }
$apt = preg_match('/^apartment-[1-4]$/', (string) ($_GET['apartment'] ?? '')) ? $_GET['apartment'] : '';
$channel = mb_substr((string) ($_GET['channel'] ?? ''), 0, 40);
$device = in_array($_GET['device'] ?? '', ['Mobile', 'Desktop', 'Tablet'], true) ? $_GET['device'] : '';

function build_where(string $from, string $to, string $apt, string $channel, string $device): array {
  $w = 'day BETWEEN ? AND ?'; $p = [$from, $to];
  if ($channel !== '') { $w .= ' AND channel = ?'; $p[] = $channel; }
  if ($device !== '') { $w .= ' AND device = ?'; $p[] = $device; }
  if ($apt !== '') { $w .= " AND sid IN (SELECT sid FROM events WHERE day BETWEEN ? AND ? AND section='apartment' AND item = ?)"; array_push($p, $from, $to, $apt); }
  return [$w, $p];
}

function kpis(PDO $pdo, string $from, string $to, string $apt, string $channel, string $device): array {
  [$w, $p] = build_where($from, $to, $apt, $channel, $device);
  $sess = q($pdo, "SELECT sid, COUNT(*) AS n, SUM(CASE WHEN type='page' THEN 1 ELSE 0 END) AS pages,
      CAST(strftime('%s', MAX(ts)) AS INTEGER) - CAST(strftime('%s', MIN(ts)) AS INTEGER) AS dur
    FROM events WHERE $w GROUP BY sid", $p);
  $sessions = count($sess); $pages = 0; $bounce = 0; $dur = 0;
  foreach ($sess as $s) { $pages += (int) $s['pages']; if ((int) $s['n'] <= 1) $bounce++; $dur += max(0, (int) $s['dur']); }
  $visitors = (int) one($pdo, "SELECT COUNT(DISTINCT vid) FROM events WHERE $w", $p);
  $newv = (int) one($pdo, "SELECT COUNT(DISTINCT vid) FROM events WHERE $w AND is_new = 1", $p);
  $cnt = fn(string $n) => (int) one($pdo, "SELECT COUNT(*) FROM events WHERE $w AND name = ?", array_merge($p, [$n]));
  return [
    'visitors' => $visitors, 'sessions' => $sessions, 'pageviews' => $pages,
    'new_visitors' => $newv, 'returning' => max(0, $visitors - $newv),
    'bounce_rate' => $sessions ? round($bounce / $sessions * 100, 1) : 0,
    'pages_per_session' => $sessions ? round($pages / $sessions, 2) : 0,
    'avg_duration' => $sessions ? (int) round($dur / $sessions) : 0,
    'requests' => $cnt('booking_request'), 'availability_checks' => $cnt('availability_check'),
    'whatsapp' => $cnt('whatsapp_click'), 'calls' => $cnt('phone_click'),
  ];
}

[$w, $p] = build_where($from, $to, $apt, $channel, $device);
$out = ['from' => $from, 'to' => $to, 'filters' => ['apartment' => $apt, 'channel' => $channel, 'device' => $device]];
$out['kpis'] = kpis($pdo, $from, $to, $apt, $channel, $device);

if (($_GET['compare'] ?? '') === '1') {
  $days = (int) round((strtotime($to) - strtotime($from)) / 86400) + 1;
  $pto = date('Y-m-d', strtotime($from . ' -1 day'));
  $pfrom = date('Y-m-d', strtotime($from . ' -' . $days . ' days'));
  $out['previous'] = ['from' => $pfrom, 'to' => $pto, 'kpis' => kpis($pdo, $pfrom, $pto, $apt, $channel, $device)];
}

$out['daily'] = q($pdo, "SELECT day, COUNT(DISTINCT vid) AS visitors, COUNT(DISTINCT sid) AS sessions,
    SUM(CASE WHEN type='page' THEN 1 ELSE 0 END) AS pageviews,
    SUM(CASE WHEN name='booking_request' THEN 1 ELSE 0 END) AS requests
  FROM events WHERE $w GROUP BY day ORDER BY day", $p);
$out['heatmap'] = q($pdo, "SELECT dow, hour, COUNT(*) AS n FROM events WHERE $w AND type='page' GROUP BY dow, hour", $p);
$out['top_pages'] = q($pdo, "SELECT path, COUNT(*) AS views, COUNT(DISTINCT vid) AS visitors FROM events WHERE $w AND type='page' GROUP BY path ORDER BY views DESC LIMIT 15", $p);
$out['landing'] = q($pdo, "SELECT landing AS path, COUNT(DISTINCT sid) AS sessions,
    COUNT(DISTINCT CASE WHEN name='booking_request' THEN sid END) AS requests
  FROM events WHERE $w AND landing IS NOT NULL GROUP BY landing ORDER BY sessions DESC LIMIT 10", $p);
$out['channels'] = q($pdo, "SELECT COALESCE(channel,'Direct') AS channel, COUNT(DISTINCT sid) AS sessions, COUNT(DISTINCT vid) AS visitors,
    COUNT(DISTINCT CASE WHEN name='availability_check' THEN sid END) AS checks,
    COUNT(DISTINCT CASE WHEN name='booking_request' THEN sid END) AS requests
  FROM events WHERE $w GROUP BY channel ORDER BY sessions DESC", $p);
$out['sources'] = q($pdo, "SELECT COALESCE(utm_source, ref_domain, '(direct)') AS source, COUNT(DISTINCT sid) AS sessions,
    COUNT(DISTINCT CASE WHEN name='booking_request' THEN sid END) AS requests
  FROM events WHERE $w GROUP BY source ORDER BY sessions DESC LIMIT 12", $p);
$out['campaigns'] = q($pdo, "SELECT utm_campaign AS campaign, COALESCE(utm_source,'') AS source, COALESCE(utm_medium,'') AS medium,
    COUNT(DISTINCT sid) AS sessions,
    COUNT(DISTINCT CASE WHEN name='availability_check' THEN sid END) AS checks,
    COUNT(DISTINCT CASE WHEN name='booking_request' THEN sid END) AS requests
  FROM events WHERE $w AND utm_campaign IS NOT NULL GROUP BY utm_campaign, utm_source, utm_medium ORDER BY sessions DESC LIMIT 20", $p);
$bk = q($pdo, "SELECT COALESCE(utm_campaign,'') AS campaign, COUNT(*) AS enquiries,
    SUM(CASE WHEN status='confirmed' THEN 1 ELSE 0 END) AS confirmed,
    SUM(CASE WHEN status='confirmed' THEN COALESCE(quoted_total,0) ELSE 0 END) AS revenue
  FROM bookings WHERE substr(created_at,1,10) BETWEEN ? AND ? AND utm_campaign IS NOT NULL GROUP BY utm_campaign", [$from, $to]);
$byc = []; foreach ($bk as $r) $byc[$r['campaign']] = $r;
foreach ($out['campaigns'] as &$c) { $b = $byc[$c['campaign']] ?? null; $c['enquiries'] = (int) ($b['enquiries'] ?? 0); $c['confirmed'] = (int) ($b['confirmed'] ?? 0); $c['revenue'] = (float) ($b['revenue'] ?? 0); }
unset($c);
foreach (['device' => 'device', 'browser' => 'browser', 'os' => 'os', 'lang' => 'lang', 'tz' => 'tz'] as $key => $col) {
  $out[$key . 's'] = q($pdo, "SELECT COALESCE($col,'unknown') AS label, COUNT(DISTINCT vid) AS visitors FROM events WHERE $w GROUP BY $col ORDER BY visitors DESC LIMIT 8", $p);
}

// Apartments
$aptRows = q($pdo, "SELECT item AS slug, COUNT(*) AS views, COUNT(DISTINCT vid) AS visitors FROM events WHERE $w AND section='apartment' AND type='page' GROUP BY item", $p);
$per = [];
foreach (['apartment-2', 'apartment-3', 'apartment-4'] as $slug) $per[$slug] = ['slug' => $slug, 'views' => 0, 'visitors' => 0, 'checks' => 0, 'requests' => 0, 'enquiries' => 0, 'confirmed' => 0, 'revenue' => 0];
foreach ($aptRows as $r) if (isset($per[$r['slug']])) { $per[$r['slug']]['views'] = (int) $r['views']; $per[$r['slug']]['visitors'] = (int) $r['visitors']; }
foreach (q($pdo, "SELECT json_extract(props,'$.apartment') AS slug, name, COUNT(*) AS n FROM events WHERE $w AND name IN ('availability_check','booking_request') GROUP BY slug, name", $p) as $r) {
  if (!isset($per[$r['slug']])) continue;
  $per[$r['slug']][$r['name'] === 'availability_check' ? 'checks' : 'requests'] = (int) $r['n'];
}
foreach (q($pdo, "SELECT a.slug AS slug, COUNT(*) AS enquiries, SUM(CASE WHEN b.status='confirmed' THEN 1 ELSE 0 END) AS confirmed,
    SUM(CASE WHEN b.status='confirmed' THEN COALESCE(b.quoted_total,0) ELSE 0 END) AS revenue
  FROM bookings b JOIN apartments a ON a.id=b.apartment_id WHERE substr(b.created_at,1,10) BETWEEN ? AND ? GROUP BY a.slug", [$from, $to]) as $r) {
  if (!isset($per[$r['slug']])) continue;
  $per[$r['slug']]['enquiries'] = (int) $r['enquiries']; $per[$r['slug']]['confirmed'] = (int) $r['confirmed']; $per[$r['slug']]['revenue'] = (float) $r['revenue'];
}
$out['apartments'] = array_values($per);

// Guides and content
$out['guides'] = q($pdo, "SELECT section, item, COUNT(*) AS views, COUNT(DISTINCT vid) AS visitors FROM events WHERE $w AND type='page' AND section IN ('guide','explore') GROUP BY section, item ORDER BY views DESC LIMIT 25", $p);
$out['content_sections'] = q($pdo, "SELECT section, COUNT(*) AS views, COUNT(DISTINCT vid) AS visitors FROM events WHERE $w AND type='page' GROUP BY section ORDER BY views DESC", $p);
$out['guide_assisted'] = [
  'guide_sessions' => (int) one($pdo, "SELECT COUNT(DISTINCT sid) FROM events WHERE $w AND section IN ('guide','ct-hub')", $p),
  'guide_sessions_with_request' => (int) one($pdo, "SELECT COUNT(DISTINCT sid) FROM events WHERE $w AND name='booking_request' AND sid IN (SELECT sid FROM events WHERE day BETWEEN ? AND ? AND section IN ('guide','ct-hub'))", array_merge($p, [$from, $to])),
];

// Funnel
$out['funnel'] = [
  ['step' => 'Sessions', 'n' => (int) one($pdo, "SELECT COUNT(DISTINCT sid) FROM events WHERE $w", $p)],
  ['step' => 'Viewed an apartment', 'n' => (int) one($pdo, "SELECT COUNT(DISTINCT sid) FROM events WHERE $w AND section='apartment'", $p)],
  ['step' => 'Opened booking page', 'n' => (int) one($pdo, "SELECT COUNT(DISTINCT sid) FROM events WHERE $w AND section='book'", $p)],
  ['step' => 'Checked dates', 'n' => (int) one($pdo, "SELECT COUNT(DISTINCT sid) FROM events WHERE $w AND name='availability_check'", $p)],
  ['step' => 'Sent a request', 'n' => (int) one($pdo, "SELECT COUNT(DISTINCT sid) FROM events WHERE $w AND name='booking_request'", $p)],
];
$out['events'] = q($pdo, "SELECT name, COUNT(*) AS n, COUNT(DISTINCT vid) AS visitors FROM events WHERE $w AND type <> 'page' GROUP BY name ORDER BY n DESC", $p);
$out['demand'] = q($pdo, "SELECT substr(json_extract(props,'$.checkIn'),1,7) AS month, COUNT(*) AS n FROM events WHERE $w AND name='availability_check' AND json_extract(props,'$.checkIn') IS NOT NULL GROUP BY month ORDER BY month", $p);
$out['stay_length'] = q($pdo, "SELECT CAST(json_extract(props,'$.nights') AS INTEGER) AS nights, COUNT(*) AS n FROM events WHERE $w AND name='availability_check' AND json_extract(props,'$.nights') IS NOT NULL GROUP BY nights ORDER BY nights LIMIT 15", $p);
$out['has_data'] = (int) one($pdo, "SELECT COUNT(*) FROM events") > 0;
json_out($out);
