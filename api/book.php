<?php
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/mailer.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') fail('POST only', 405);

$in = read_json();

$required = ['apartment_id', 'guest_name', 'email', 'phone', 'check_in', 'check_out', 'guests', 'adults'];
foreach ($required as $k) {
  if (!isset($in[$k]) || $in[$k] === '') fail("Missing field: $k");
}
if (empty($in['deposit_acknowledged']) || empty($in['rules_accepted'])) {
  fail('Please acknowledge the deposit and house rules.');
}
if (!filter_var($in['email'], FILTER_VALIDATE_EMAIL)) fail('Invalid email address.');
foreach (['check_in', 'check_out'] as $k) {
  if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $in[$k])) fail("Invalid date: $k");
}
if (strtotime((string) $in['check_out']) <= strtotime((string) $in['check_in'])) {
  fail('Check-out must be after check-in.');
}

$minNights = (int) (setting_get('min_nights') ?: 3);
if ($minNights < 1 || $minNights > 60) $minNights = 3;
$nightsReq = (int) round((strtotime((string) $in['check_out']) - strtotime((string) $in['check_in'])) / 86400);
if ($nightsReq < $minNights) {
  fail("Our minimum stay is $minNights nights. Please choose later check-out dates.");
}

$st = db()->prepare('SELECT id, name FROM apartments WHERE id = ? AND is_active = 1');
$st->execute([(string) $in['apartment_id']]);
$apartment = $st->fetch();
if (!$apartment) fail('Apartment not found.');

$id = uuid4();
$st = db()->prepare(
  'INSERT INTO bookings (id, apartment_id, guest_name, email, phone, country, check_in, check_out,
     guests, adults, children, message, status, quoted_total, deposit_acknowledged, rules_accepted)
   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \'enquiry\', ?, 1, 1)'
);
$st->execute([
  $id,
  $apartment['id'],
  mb_substr(trim((string) $in['guest_name']), 0, 120),
  mb_substr(trim((string) $in['email']), 0, 255),
  mb_substr(trim((string) $in['phone']), 0, 40),
  isset($in['country']) ? mb_substr(trim((string) $in['country']), 0, 80) : null,
  (string) $in['check_in'],
  (string) $in['check_out'],
  max(1, min(8, (int) $in['guests'])),
  max(1, min(8, (int) $in['adults'])),
  max(0, min(8, (int) ($in['children'] ?? 0))),
  isset($in['message']) ? mb_substr(trim((string) $in['message']), 0, 2000) : null,
  isset($in['quoted_total']) && $in['quoted_total'] !== null ? (float) $in['quoted_total'] : null,
]);
// Marketing attribution (best effort)
if (isset($in['attr']) && is_array($in['attr'])) {
  $a = $in['attr'];
  $cl = fn($k) => isset($a[$k]) && $a[$k] !== '' ? mb_substr((string) $a[$k], 0, 120) : null;
  $ch = 'Direct';
  $m = strtolower((string) ($cl('utm_medium') ?? '')); $rd = strtolower((string) ($cl('ref_domain') ?? ''));
  if (($cl('click_id') ?? '') === 'gclid' || in_array($m, ['cpc', 'ppc', 'paid'], true)) $ch = 'Paid';
  elseif ($m === 'email') $ch = 'Email';
  elseif ($rd !== '') $ch = preg_match('/google|bing|duckduckgo/', $rd) ? 'Organic search' : 'Referral';
  try {
    $up = db()->prepare('UPDATE bookings SET vid = ?, channel = ?, utm_source = ?, utm_medium = ?, utm_campaign = ? WHERE id = ?');
    $up->execute([$cl('vid'), $ch, $cl('utm_source'), $cl('utm_medium'), $cl('utm_campaign'), $id]);
  } catch (Throwable $e) { /* never block the enquiry */ }
}

// Best-effort notifications — the enquiry is saved regardless.
$owner = 'bookings@qamaras.co.za';
$fromHeader = "From: Qamaras Apartments <bookings@qamaras.co.za>\r\n";
$summary = sprintf(
  "New booking request — %s\n\nGuest: %s\nEmail: %s\nPhone: %s\nDates: %s to %s\nGuests: %d (%d adults, %d children)\nIndicative total: %s\nMessage: %s\n\nManage it at https://qamaras.co.za/admin",
  $apartment['name'],
  trim((string) $in['guest_name']),
  trim((string) $in['email']),
  trim((string) $in['phone']),
  (string) $in['check_in'],
  (string) $in['check_out'],
  (int) $in['guests'],
  (int) $in['adults'],
  (int) ($in['children'] ?? 0),
  isset($in['quoted_total']) && $in['quoted_total'] !== null ? 'R' . number_format((float) $in['quoted_total'], 0, '.', ' ') : '—',
  isset($in['message']) && trim((string) $in['message']) !== '' ? trim((string) $in['message']) : '—'
);
@mail($owner, 'Qamaras — new booking request (' . $apartment['name'] . ')', $summary, $fromHeader);

[$gs, $gh, $gt] = mail_render('booking_received', ['name' => trim((string) $in['guest_name']), 'apartment' => $apartment['name'], 'check_in' => (string) $in['check_in'], 'check_out' => (string) $in['check_out']]);
send_html(trim((string) $in['email']), $gs, $gh, $gt, 'booking_received');

json_out(['ok' => true, 'id' => $id]);
