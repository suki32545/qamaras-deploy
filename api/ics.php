<?php
/**
 * Public iCal export per apartment, for Booking.com / Airbnb import.
 * URL shape: /api/ics.php?apartment=<slug>&t=<token>
 * Exports confirmed bookings and manual blocks (never ical-imported blocks,
 * so channels don't re-import their own events).
 */
require __DIR__ . '/bootstrap.php';

$slug = trim((string) ($_GET['apartment'] ?? ''));
$token = trim((string) ($_GET['t'] ?? ''));
if ($slug === '' || $token === '') { http_response_code(404); exit('Not found'); }

$st = db()->prepare('SELECT id, name FROM apartments WHERE slug = ?');
$st->execute([$slug]);
$apartment = $st->fetch();
if (!$apartment || !hash_equals(ical_token((string) $apartment['id']), $token)) {
  http_response_code(404);
  exit('Not found');
}

$st = db()->prepare(
  "SELECT start_date, end_date, reason FROM blocked_dates
   WHERE apartment_id = ? AND reason NOT LIKE 'ical:%'"
);
$st->execute([$apartment['id']]);
$blocks = $st->fetchAll();

$fmt = fn(string $d) => str_replace('-', '', $d);
$now = gmdate('Ymd\THis\Z');

$lines = [
  'BEGIN:VCALENDAR',
  'VERSION:2.0',
  'PRODID:-//Qamaras Apartments//Calendar Sync//EN',
  'CALSCALE:GREGORIAN',
];
foreach ($blocks as $i => $b) {
  $lines[] = 'BEGIN:VEVENT';
  $lines[] = 'UID:qamaras-' . substr(md5($apartment['id'] . $b['start_date'] . $b['end_date'] . $i), 0, 16) . '@qamaras.co.za';
  $lines[] = 'DTSTAMP:' . $now;
  $lines[] = 'DTSTART;VALUE=DATE:' . $fmt((string) $b['start_date']);
  $lines[] = 'DTEND;VALUE=DATE:' . $fmt((string) $b['end_date']);
  $lines[] = 'SUMMARY:Not available (Qamaras)';
  $lines[] = 'END:VEVENT';
}
$lines[] = 'END:VCALENDAR';

header('Content-Type: text/calendar; charset=utf-8');
header('Content-Disposition: inline; filename="qamaras-' . $slug . '.ics"');
header('Cache-Control: no-store');
echo implode("\r\n", $lines) . "\r\n";
