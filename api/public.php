<?php
require __DIR__ . '/bootstrap.php';

$action = $_GET['action'] ?? '';

switch ($action) {
  case 'apartments': {
    $rows = db()->query('SELECT * FROM apartments WHERE is_active = 1 ORDER BY sort_order ASC')->fetchAll();
    json_out(array_map('apartment_out', $rows));
  }

  case 'apartment': {
    $slug = trim((string) ($_GET['slug'] ?? ''));
    if ($slug === '') fail('slug required');
    $st = db()->prepare('SELECT * FROM apartments WHERE slug = ? AND is_active = 1');
    $st->execute([$slug]);
    $row = $st->fetch();
    json_out($row ? apartment_out($row) : null);
  }

  case 'blocked': {
    $id = trim((string) ($_GET['apartment_id'] ?? ''));
    if ($id === '') fail('apartment_id required');
    sync_stale_feeds($id); // refresh channel calendars when older than 3 h (best effort)
    $st = db()->prepare('SELECT start_date, end_date, reason FROM blocked_dates WHERE apartment_id = ?');
    $st->execute([$id]);
    json_out($st->fetchAll());
  }

  case 'guides': {
    $rows = db()->query('SELECT * FROM guides ORDER BY sort_order ASC')->fetchAll();
    json_out(array_map('guide_out', $rows));
  }

  case 'guide': {
    $slug = trim((string) ($_GET['slug'] ?? ''));
    if ($slug === '') fail('slug required');
    $st = db()->prepare('SELECT * FROM guides WHERE slug = ?');
    $st->execute([$slug]);
    $row = $st->fetch();
    json_out($row ? guide_out($row) : null);
  }

  case 'directory': {
    $rows = db()->query('SELECT id, name, category, walk_time_minutes, note, maps_url FROM directory_items WHERE is_active = 1 ORDER BY sort_order ASC')->fetchAll();
    json_out($rows);
  }

  case 'wifi': {
    $slug = trim((string) ($_GET['slug'] ?? ''));
    if ($slug === '' || !preg_match('/^[a-z0-9-]{1,40}$/', $slug)) fail('slug required');
    $raw = setting_get('wifi:' . $slug);
    $v = $raw ? json_decode($raw, true) : null;
    header('Cache-Control: no-store');
    json_out(is_array($v) ? ['ssid' => (string) ($v['ssid'] ?? ''), 'password' => (string) ($v['password'] ?? '')] : null);
  }

  case 'inventory': {
    $slug = trim((string) ($_GET['slug'] ?? ''));
    if (!preg_match('/^apartment-[1-4]$/', $slug)) fail('slug required');
    $raw = setting_get('inventory:' . $slug);
    $v = $raw ? json_decode($raw, true) : null;
    header('Cache-Control: no-store');
    json_out(is_array($v) ? $v : null);
  }

  case 'settings': {
    $mn = (int) (setting_get('min_nights') ?: 3);
    if ($mn < 1 || $mn > 60) $mn = 3;
    header('Cache-Control: no-store');
    json_out(['min_nights' => $mn]);
  }

  default:
    fail('Unknown action', 404);
}
