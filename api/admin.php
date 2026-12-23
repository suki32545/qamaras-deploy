<?php
require __DIR__ . '/bootstrap.php';

start_session();

$action = $_GET['action'] ?? ($_POST['action'] ?? '');
$in = read_json();

switch ($action) {

  /* ---------- auth ---------- */

  case 'setup_status': {
    $count = (int) db()->query('SELECT COUNT(*) AS c FROM admins')->fetch()['c'];
    json_out(['needsSetup' => $count === 0]);
  }

  case 'setup': {
    // Creates the FIRST owner account only; refused once any admin exists.
    $count = (int) db()->query('SELECT COUNT(*) AS c FROM admins')->fetch()['c'];
    if ($count > 0) fail('Setup already completed.', 403);
    $email = strtolower(trim((string) ($in['email'] ?? '')));
    $password = (string) ($in['password'] ?? '');
    $name = trim((string) ($in['name'] ?? ''));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) fail('Valid email required.');
    if (strlen($password) < 8) fail('Password must be at least 8 characters.');
    $id = uuid4();
    $st = db()->prepare('INSERT INTO admins (id, email, name, password_hash) VALUES (?, ?, ?, ?)');
    $st->execute([$id, $email, $name, password_hash($password, PASSWORD_DEFAULT)]);
    session_regenerate_id(true);
    $_SESSION['admin_id'] = $id;
    json_out(['ok' => true]);
  }

  case 'login': {
    $email = strtolower(trim((string) ($in['email'] ?? '')));
    $password = (string) ($in['password'] ?? '');
    $st = db()->prepare('SELECT id, password_hash FROM admins WHERE email = ?');
    $st->execute([$email]);
    $row = $st->fetch();
    if (!$row || !password_verify($password, $row['password_hash'])) {
      fail('Incorrect email or password.', 401);
    }
    session_regenerate_id(true);
    $_SESSION['admin_id'] = $row['id'];
    json_out(['ok' => true]);
  }

  case 'logout': {
    $_SESSION = [];
    session_destroy();
    json_out(['ok' => true]);
  }

  case 'me': {
    $admin = current_admin();
    json_out(['isAdmin' => $admin !== null, 'admin' => $admin]);
  }

  /* ---------- bookings ---------- */

  case 'bookings': {
    require_admin();
    $rows = db()->query(
      'SELECT b.*, a.name AS apartment_name, a.slug AS apartment_slug
       FROM bookings b LEFT JOIN apartments a ON a.id = b.apartment_id
       ORDER BY b.created_at DESC'
    )->fetchAll();
    foreach ($rows as &$r) {
      $r['apartment'] = ['name' => $r['apartment_name'], 'slug' => $r['apartment_slug']];
      unset($r['apartment_name'], $r['apartment_slug']);
    }
    json_out($rows);
  }

  case 'booking_status': {
    require_admin();
    $id = (string) ($in['id'] ?? '');
    $status = (string) ($in['status'] ?? '');
    if (!in_array($status, ['confirmed', 'declined', 'cancelled'], true)) fail('Bad status');
    $st = db()->prepare('SELECT id, apartment_id, check_in, check_out FROM bookings WHERE id = ?');
    $st->execute([$id]);
    $booking = $st->fetch();
    if (!$booking) fail('Booking not found', 404);

    if ($status === 'confirmed' && isset($in['quoted_total']) && $in['quoted_total'] !== null) {
      db()->prepare('UPDATE bookings SET status = ?, quoted_total = ? WHERE id = ?')
        ->execute([$status, (float) $in['quoted_total'], $id]);
    } else {
      db()->prepare('UPDATE bookings SET status = ? WHERE id = ?')->execute([$status, $id]);
    }

    if ($status === 'confirmed') {
      db()->prepare('INSERT INTO blocked_dates (id, apartment_id, start_date, end_date, reason) VALUES (?, ?, ?, ?, ?)')
        ->execute([uuid4(), $booking['apartment_id'], $booking['check_in'], $booking['check_out'], 'Booking ' . substr($id, 0, 8)]);
    } elseif ($status === 'cancelled') {
      db()->prepare('DELETE FROM blocked_dates WHERE apartment_id = ? AND start_date = ? AND end_date = ?')
        ->execute([$booking['apartment_id'], $booking['check_in'], $booking['check_out']]);
    }
    json_out(['ok' => true]);
  }

  /* ---------- blocked dates ---------- */

  case 'blocks': {
    require_admin();
    $rows = db()->query(
      'SELECT bd.*, a.name AS apartment_name, a.slug AS apartment_slug
       FROM blocked_dates bd LEFT JOIN apartments a ON a.id = bd.apartment_id
       ORDER BY bd.start_date ASC'
    )->fetchAll();
    foreach ($rows as &$r) {
      $r['apartment'] = ['name' => $r['apartment_name'], 'slug' => $r['apartment_slug']];
      unset($r['apartment_name'], $r['apartment_slug']);
    }
    json_out($rows);
  }

  case 'block_create': {
    require_admin();
    foreach (['apartment_id', 'start_date', 'end_date', 'reason'] as $k) {
      if (empty($in[$k])) fail("Missing $k");
    }
    db()->prepare('INSERT INTO blocked_dates (id, apartment_id, start_date, end_date, reason) VALUES (?, ?, ?, ?, ?)')
      ->execute([uuid4(), (string) $in['apartment_id'], (string) $in['start_date'], (string) $in['end_date'], mb_substr((string) $in['reason'], 0, 200)]);
    json_out(['ok' => true]);
  }

  case 'block_delete': {
    require_admin();
    db()->prepare('DELETE FROM blocked_dates WHERE id = ?')->execute([(string) ($in['id'] ?? '')]);
    json_out(['ok' => true]);
  }

  /* ---------- rates ---------- */

  case 'rates': {
    require_admin();
    $rows = db()->query(
      'SELECT r.*, a.name AS apartment_name FROM rates r LEFT JOIN apartments a ON a.id = r.apartment_id ORDER BY r.start_date ASC'
    )->fetchAll();
    foreach ($rows as &$r) {
      $r['apartment'] = $r['apartment_name'] ? ['name' => $r['apartment_name']] : null;
      unset($r['apartment_name']);
    }
    json_out($rows);
  }

  case 'rate_create': {
    require_admin();
    foreach (['start_date', 'end_date', 'nightly_rate'] as $k) {
      if (!isset($in[$k]) || $in[$k] === '') fail("Missing $k");
    }
    db()->prepare('INSERT INTO rates (id, apartment_id, start_date, end_date, nightly_rate, label) VALUES (?, ?, ?, ?, ?, ?)')
      ->execute([
        uuid4(),
        !empty($in['apartment_id']) ? (string) $in['apartment_id'] : null,
        (string) $in['start_date'],
        (string) $in['end_date'],
        (float) $in['nightly_rate'],
        isset($in['label']) ? mb_substr((string) $in['label'], 0, 120) : null,
      ]);
    json_out(['ok' => true]);
  }

  case 'rate_delete': {
    require_admin();
    db()->prepare('DELETE FROM rates WHERE id = ?')->execute([(string) ($in['id'] ?? '')]);
    json_out(['ok' => true]);
  }

  case 'base_rate': {
    require_admin();
    if (empty($in['id']) || !isset($in['base_rate'])) fail('id and base_rate required');
    db()->prepare('UPDATE apartments SET base_rate = ? WHERE id = ?')
      ->execute([(float) $in['base_rate'], (string) $in['id']]);
    json_out(['ok' => true]);
  }

  /* ---------- content ---------- */

  case 'guides_admin': {
    require_admin();
    json_out(array_map('guide_out', db()->query('SELECT * FROM guides ORDER BY sort_order ASC')->fetchAll()));
  }

  case 'guide_update': {
    require_admin();
    $id = (string) ($in['id'] ?? '');
    if ($id === '') fail('id required');
    $allowed = ['title', 'excerpt', 'content', 'hero_image', 'category', 'featured'];
    $sets = [];
    $vals = [];
    foreach ($allowed as $k) {
      if (array_key_exists($k, $in)) {
        $sets[] = "$k = ?";
        $vals[] = $k === 'featured' ? (int) !!$in[$k] : (string) $in[$k];
      }
    }
    if (!$sets) fail('Nothing to update');
    $vals[] = $id;
    db()->prepare('UPDATE guides SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($vals);
    json_out(['ok' => true]);
  }

  case 'directory_admin': {
    require_admin();
    json_out(db()->query('SELECT * FROM directory_items ORDER BY sort_order ASC')->fetchAll());
  }

  case 'directory_update': {
    require_admin();
    $id = (string) ($in['id'] ?? '');
    if ($id === '') fail('id required');
    $allowed = ['name', 'category', 'walk_time_minutes', 'note', 'maps_url', 'is_active'];
    $sets = [];
    $vals = [];
    foreach ($allowed as $k) {
      if (array_key_exists($k, $in)) {
        $sets[] = "$k = ?";
        if ($k === 'is_active') $vals[] = (int) !!$in[$k];
        elseif ($k === 'walk_time_minutes') $vals[] = $in[$k] === null ? null : (int) $in[$k];
        else $vals[] = $in[$k] === null ? null : (string) $in[$k];
      }
    }
    if (!$sets) fail('Nothing to update');
    $vals[] = $id;
    db()->prepare('UPDATE directory_items SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($vals);
    json_out(['ok' => true]);
  }

  /* ---------- apartments (admin dropdowns) ---------- */

  case 'apartments_admin': {
    require_admin();
    json_out(db()->query('SELECT id, name, slug, base_rate FROM apartments ORDER BY sort_order ASC')->fetchAll());
  }

  /* ---------- wi-fi (welcome cards + guest guide) ---------- */

  case 'min_nights_get': {
    require_admin();
    $mn = (int) (setting_get('min_nights') ?: 3);
    json_out(['min_nights' => ($mn >= 1 && $mn <= 60) ? $mn : 3]);
  }

  case 'min_nights_set': {
    require_admin();
    $n = (int) ($in['min_nights'] ?? 0);
    if ($n < 1 || $n > 60) fail('Minimum nights must be between 1 and 60.');
    setting_set('min_nights', (string) $n);
    json_out(['ok' => true, 'min_nights' => $n]);
  }

  case 'wifi_all': {
    require_admin();
    $out = [];
    foreach (['apartment-1', 'apartment-2', 'apartment-3', 'apartment-4'] as $slug) {
      $raw = setting_get('wifi:' . $slug);
      $v = $raw ? json_decode($raw, true) : null;
      if (is_array($v)) $out[$slug] = ['ssid' => (string) ($v['ssid'] ?? ''), 'password' => (string) ($v['password'] ?? '')];
    }
    json_out($out);
  }

  case 'wifi_set': {
    require_admin();
    $slug = trim((string) ($in['slug'] ?? ''));
    if (!preg_match('/^apartment-[1-4]$/', $slug)) fail('valid apartment slug required');
    $ssid = trim((string) ($in['ssid'] ?? ''));
    $pass = (string) ($in['password'] ?? '');
    if ($ssid === '' || strlen($ssid) > 64 || strlen($pass) > 128) fail('invalid Wi-Fi details');
    setting_set('wifi:' . $slug, json_encode(['ssid' => $ssid, 'password' => $pass]));
    json_out(['ok' => true]);
  }

  case 'inventory_all': {
    require_admin();
    $out = [];
    foreach (['apartment-2', 'apartment-3', 'apartment-4'] as $slug) {
      $raw = setting_get('inventory:' . $slug);
      $v = $raw ? json_decode($raw, true) : null;
      if (is_array($v)) $out[$slug] = $v;
    }
    json_out($out);
  }

  case 'inventory_set': {
    require_admin();
    $slug = trim((string) ($in['slug'] ?? ''));
    if (!preg_match('/^apartment-[1-4]$/', $slug)) fail('valid apartment slug required');
    $qty = [];
    foreach ((array) ($in['qty'] ?? []) as $k => $n) {
      if (!preg_match('/^[a-z0-9-]{1,40}$/', (string) $k)) continue;
      $qty[$k] = max(0, min(999, (int) $n));
    }
    $custom = [];
    foreach ((array) ($in['custom'] ?? []) as $c) {
      if (!is_array($c) || count($custom) >= 40) continue;
      $label = trim((string) ($c['label'] ?? ''));
      if ($label === '') continue;
      $custom[] = [
        'id' => preg_match('/^[a-z0-9-]{1,40}$/', (string) ($c['id'] ?? '')) ? $c['id'] : 'c-' . bin2hex(random_bytes(4)),
        'group' => mb_substr(trim((string) ($c['group'] ?? 'Home & cleaning')), 0, 40) ?: 'Home & cleaning',
        'label' => mb_substr($label, 0, 120),
        'qty' => max(0, min(999, (int) ($c['qty'] ?? 1))),
      ];
    }
    setting_set('inventory:' . $slug, json_encode(['qty' => (object) $qty, 'custom' => $custom]));
    json_out(['ok' => true]);
  }

  /* ---------- check-ins ---------- */

  case 'checkins': {
    require_admin();
    $rows = db()->query(
      'SELECT c.*, a.name AS apartment_name, a.slug AS apartment_slug
       FROM check_ins c LEFT JOIN apartments a ON a.id = c.apartment_id
       ORDER BY c.created_at DESC'
    )->fetchAll();
    foreach ($rows as &$r) {
      $r['apartment'] = ['name' => $r['apartment_name'], 'slug' => $r['apartment_slug']];
      unset($r['apartment_name'], $r['apartment_slug']);
    }
    json_out($rows);
  }

  /* ---------- users ---------- */

  case 'users': {
    require_admin();
    json_out(db()->query('SELECT id, email, name, created_at FROM admins ORDER BY created_at ASC')->fetchAll());
  }

  case 'user_create': {
    require_admin();
    $email = strtolower(trim((string) ($in['email'] ?? '')));
    $password = (string) ($in['password'] ?? '');
    $name = trim((string) ($in['name'] ?? ''));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) fail('Valid email required.');
    if (strlen($password) < 8) fail('Password must be at least 8 characters.');
    $st = db()->prepare('SELECT COUNT(*) AS c FROM admins WHERE email = ?');
    $st->execute([$email]);
    if ((int) $st->fetch()['c'] > 0) fail('That email already has an account.');
    db()->prepare('INSERT INTO admins (id, email, name, password_hash) VALUES (?, ?, ?, ?)')
      ->execute([uuid4(), $email, $name, password_hash($password, PASSWORD_DEFAULT)]);
    json_out(['ok' => true]);
  }

  case 'user_delete': {
    $me = require_admin();
    $id = (string) ($in['id'] ?? '');
    if ($id === '') fail('id required');
    if ($id === $me['id']) fail('You cannot remove your own account.');
    $count = (int) db()->query('SELECT COUNT(*) AS c FROM admins')->fetch()['c'];
    if ($count <= 1) fail('At least one owner account must remain.');
    db()->prepare('DELETE FROM admins WHERE id = ?')->execute([$id]);
    json_out(['ok' => true]);
  }

  /* ---------- channel sync (iCal) ---------- */

  case 'ical_list': {
    require_admin();
    $apartments = db()->query('SELECT id, name, slug FROM apartments ORDER BY sort_order ASC')->fetchAll();
    $feeds = db()->query('SELECT * FROM ical_feeds')->fetchAll();
    $base = 'https://' . ($_SERVER['HTTP_HOST'] ?? 'qamaras.co.za');
    $out = [];
    foreach ($apartments as $a) {
      $out[] = [
        'apartment' => $a,
        'export_url' => $base . '/api/ics.php?apartment=' . rawurlencode($a['slug']) . '&t=' . ical_token((string) $a['id']),
        'feeds' => array_values(array_filter($feeds, fn($f) => $f['apartment_id'] === $a['id'])),
      ];
    }
    json_out($out);
  }

  case 'ical_create': {
    require_admin();
    $apartmentId = (string) ($in['apartment_id'] ?? '');
    $url = trim((string) ($in['url'] ?? ''));
    $source = in_array($in['source'] ?? '', ['booking.com', 'airbnb', 'other'], true) ? $in['source'] : 'other';
    if ($apartmentId === '' || !preg_match('~^https://~i', $url)) fail('A valid https:// calendar link is required.');
    $id = uuid4();
    db()->prepare('INSERT INTO ical_feeds (id, apartment_id, source, url) VALUES (?, ?, ?, ?)')
      ->execute([$id, $apartmentId, $source, mb_substr($url, 0, 1000)]);
    $st = db()->prepare('SELECT * FROM ical_feeds WHERE id = ?');
    $st->execute([$id]);
    $status = sync_ical_feed($st->fetch());
    json_out(['ok' => true, 'id' => $id, 'status' => $status]);
  }

  case 'ical_delete': {
    require_admin();
    $id = (string) ($in['id'] ?? '');
    if ($id === '') fail('id required');
    db()->prepare("DELETE FROM blocked_dates WHERE reason LIKE ?")->execute(['ical:' . $id . '%']);
    db()->prepare('DELETE FROM ical_feeds WHERE id = ?')->execute([$id]);
    json_out(['ok' => true]);
  }

  case 'ical_sync': {
    require_admin();
    $feeds = db()->query('SELECT * FROM ical_feeds')->fetchAll();
    $results = [];
    foreach ($feeds as $f) {
      $results[] = ['id' => $f['id'], 'source' => $f['source'], 'status' => sync_ical_feed($f)];
    }
    json_out(['ok' => true, 'results' => $results]);
  }

  case 'net_test': {
    require_admin();
    [$body, $info] = fetch_url('https://www.gstatic.com/generate_204');
    json_out(['outbound' => $body !== null || str_contains($info, '204'), 'detail' => $info]);
  }

  default:
    fail('Unknown action', 404);
}
