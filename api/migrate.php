<?php
/**
 * One-time content import: pulls the public content (apartments, guides,
 * directory, rates, blocked dates) from the old Supabase project into the
 * local SQLite database. Safe to re-run with ?force=1 (replaces content
 * tables; never touches bookings, check-ins or admin accounts).
 *
 * After a successful run this file can be deleted from the server.
 */
require __DIR__ . '/bootstrap.php';

const SB_URL = 'https://micoilrndqgwfamkanmg.supabase.co';
const SB_KEY = 'sb_publishable_otjrWY5ZWTd328-aa0ouug_hNxlY195';

function sb_fetch(string $table, string $query = 'select=*'): array {
  $url = SB_URL . '/rest/v1/' . $table . '?' . $query;
  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 30,
    CURLOPT_HTTPHEADER => ['apikey: ' . SB_KEY, 'Authorization: Bearer ' . SB_KEY],
  ]);
  $body = curl_exec($ch);
  $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
  curl_close($ch);
  if ($body === false || $code >= 400) {
    throw new RuntimeException("Fetch failed for $table (HTTP $code)");
  }
  $data = json_decode($body, true);
  if (!is_array($data)) throw new RuntimeException("Bad JSON for $table");
  return $data;
}

$pdo = db();
$existing = (int) $pdo->query('SELECT COUNT(*) AS c FROM apartments')->fetch()['c'];
if ($existing > 0 && empty($_GET['force'])) {
  json_out(['ok' => false, 'message' => "Content already present ($existing apartments). Add ?force=1 to re-import."]);
}

$report = [];
try {
  $pdo->beginTransaction();

  // Apartments
  $rows = sb_fetch('apartments', 'select=*&order=sort_order.asc');
  $pdo->exec('DELETE FROM apartments');
  $st = $pdo->prepare('INSERT INTO apartments (id, slug, name, tagline, description, max_guests, bedrooms, beds, bathrooms, base_rate, featured_image, gallery, amenities, sort_order, is_active) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
  foreach ($rows as $r) {
    $st->execute([
      (string) $r['id'], (string) $r['slug'], (string) $r['name'],
      (string) ($r['tagline'] ?? ''), (string) ($r['description'] ?? ''),
      (int) ($r['max_guests'] ?? 6), (int) ($r['bedrooms'] ?? 2), (int) ($r['beds'] ?? 3), (int) ($r['bathrooms'] ?? 2),
      (float) ($r['base_rate'] ?? 5400), $r['featured_image'] ?? null,
      json_encode($r['gallery'] ?? []), json_encode($r['amenities'] ?? []),
      (int) ($r['sort_order'] ?? 0), !empty($r['is_active']) ? 1 : 0,
    ]);
  }
  $report['apartments'] = count($rows);

  // Guides
  $rows = sb_fetch('guides', 'select=*&order=sort_order.asc');
  $pdo->exec('DELETE FROM guides');
  $st = $pdo->prepare('INSERT INTO guides (id, slug, title, category, excerpt, content, hero_image, distance_from_qamaras, best_for, price_level, featured, sort_order) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
  foreach ($rows as $r) {
    $st->execute([
      (string) $r['id'], (string) $r['slug'], (string) $r['title'], (string) $r['category'],
      (string) ($r['excerpt'] ?? ''), (string) ($r['content'] ?? ''), $r['hero_image'] ?? null,
      (string) ($r['distance_from_qamaras'] ?? ''), (string) ($r['best_for'] ?? ''), (string) ($r['price_level'] ?? ''),
      !empty($r['featured']) ? 1 : 0, (int) ($r['sort_order'] ?? 0),
    ]);
  }
  $report['guides'] = count($rows);

  // Directory
  $rows = sb_fetch('directory_items', 'select=*&order=sort_order.asc');
  $pdo->exec('DELETE FROM directory_items');
  $st = $pdo->prepare('INSERT INTO directory_items (id, name, category, walk_time_minutes, note, maps_url, is_active, sort_order) VALUES (?,?,?,?,?,?,?,?)');
  foreach ($rows as $r) {
    $st->execute([
      (string) $r['id'], (string) $r['name'], (string) ($r['category'] ?? ''),
      isset($r['walk_time_minutes']) ? (int) $r['walk_time_minutes'] : null,
      $r['note'] ?? null, $r['maps_url'] ?? null,
      !empty($r['is_active']) ? 1 : 0, (int) ($r['sort_order'] ?? 0),
    ]);
  }
  $report['directory_items'] = count($rows);

  // Rates
  $rows = sb_fetch('rates', 'select=*');
  $pdo->exec('DELETE FROM rates');
  $st = $pdo->prepare('INSERT INTO rates (id, apartment_id, start_date, end_date, nightly_rate, label) VALUES (?,?,?,?,?,?)');
  foreach ($rows as $r) {
    $st->execute([
      (string) $r['id'], $r['apartment_id'] ?? null,
      (string) $r['start_date'], (string) $r['end_date'],
      (float) $r['nightly_rate'], $r['label'] ?? null,
    ]);
  }
  $report['rates'] = count($rows);

  // Blocked dates
  $rows = sb_fetch('blocked_dates', 'select=*');
  $pdo->exec('DELETE FROM blocked_dates');
  $st = $pdo->prepare('INSERT INTO blocked_dates (id, apartment_id, start_date, end_date, reason) VALUES (?,?,?,?,?)');
  foreach ($rows as $r) {
    $st->execute([
      (string) $r['id'], (string) $r['apartment_id'],
      (string) $r['start_date'], (string) $r['end_date'], (string) ($r['reason'] ?? 'booking'),
    ]);
  }
  $report['blocked_dates'] = count($rows);

  $pdo->commit();
} catch (Throwable $e) {
  if ($pdo->inTransaction()) $pdo->rollBack();
  json_out(['ok' => false, 'error' => $e->getMessage()], 500);
}

json_out(['ok' => true, 'imported' => $report, 'note' => 'You can delete api/migrate.php now.']);
