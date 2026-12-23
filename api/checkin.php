<?php
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/mailer.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') fail('POST only', 405);

$in = read_json();

$slug = trim((string) ($in['apartment_slug'] ?? ''));
$name = trim((string) ($in['guest_name'] ?? ''));
if ($slug === '' || $name === '') fail('apartment_slug and guest_name required');
if (empty($in['deposit_acknowledged']) || empty($in['rules_accepted'])) {
  fail('Please confirm the acknowledgements.');
}

$email = strtolower(trim((string) ($in['email'] ?? '')));
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) fail('Please enter a valid email address.');

$st = db()->prepare('SELECT id, name FROM apartments WHERE slug = ?');
$st->execute([$slug]);
$apartment = $st->fetch();
if (!$apartment) fail('Apartment not found.');

$id = uuid4();
$st = db()->prepare(
  'INSERT INTO check_ins (id, apartment_id, guest_name, items_total, items_verified, flagged, note, deposit_acknowledged, rules_accepted)
   VALUES (?, ?, ?, ?, ?, ?, ?, 1, 1)'
);
$st->execute([
  $id,
  $apartment['id'],
  mb_substr($name, 0, 120),
  max(0, (int) ($in['items_total'] ?? 0)),
  max(0, (int) ($in['items_verified'] ?? 0)),
  isset($in['flagged']) && trim((string) $in['flagged']) !== '' ? mb_substr(trim((string) $in['flagged']), 0, 2000) : null,
  isset($in['note']) && trim((string) $in['note']) !== '' ? mb_substr(trim((string) $in['note']), 0, 2000) : null,
]);

try {
  db()->prepare('UPDATE check_ins SET email = ?, marketing_ok = ? WHERE id = ?')->execute([mb_substr($email, 0, 255), !empty($in['marketing_ok']) ? 1 : 0, $id]);
  preg_match('/(\d+)$/', $slug, $m);
  [$subj, $html, $txt] = mail_render('welcome', ['name' => $name, 'apartment' => $apartment['name'], 'number' => $m[1] ?? '', 'email' => !empty($in['marketing_ok']) ? $email : null]);
  if (send_html($email, $subj, $html, $txt, 'welcome')) db()->prepare("UPDATE check_ins SET welcome_sent_at = datetime('now') WHERE id = ?")->execute([$id]);
} catch (Throwable $e) { /* never block check-in */ }

json_out(['ok' => true, 'id' => $id]);
