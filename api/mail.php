<?php
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/mailer.php';
$action = $_GET['action'] ?? '';

if ($action === 'unsub') {
  $e = strtolower(trim((string) ($_GET['e'] ?? '')));
  $t = (string) ($_GET['t'] ?? '');
  header('Content-Type: text/html; charset=utf-8');
  if ($e !== '' && hash_equals(substr(hash_hmac('sha256', $e, mail_secret()), 0, 24), $t)) {
    db()->prepare('INSERT OR IGNORE INTO email_unsub (email) VALUES (?)')->execute([$e]);
    $msg = 'You are unsubscribed. We will not send you updates again.';
  } else { $msg = 'This link is not valid.'; }
  echo '<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><body style="margin:0;background:#0A1428;color:#fff;font:18px Georgia,serif;display:grid;place-items:center;min-height:100vh;text-align:center;padding:24px"><div><p style="color:#C9A96A;letter-spacing:.2em;text-transform:uppercase;font:600 12px Arial">Qamaras Apartments</p><p>' . htmlspecialchars($msg) . '</p><p><a style="color:#C9A96A" href="https://qamaras.co.za">Back to the site</a></p></div></body>';
  exit;
}

require_admin();
$in = read_json();
$sample = ['name' => 'Aisha Khan', 'apartment' => 'Apartment 3', 'number' => '3', 'check_in' => '2027-01-10', 'check_out' => '2027-01-15', 'headline' => 'Sunset market on the promenade this Saturday', 'body' => "A small local market is setting up near Sea Point this Saturday from 16:00, with food stalls and live music. It is a ten minute drive from Qamaras, and a lovely way to see the sunset.", 'cta_label' => 'See the Cape Town guide', 'cta_url' => 'https://qamaras.co.za/explore', 'email' => 'guest@example.com'];

switch ($action) {
  case 'catalogue': json_out(array_map(fn($k, $v) => ['key' => $k, 'name' => $v[0], 'desc' => $v[1]], array_keys(mail_catalogue()), array_values(mail_catalogue())));
  case 'preview': {
    $k = (string) ($_GET['t'] ?? 'welcome');
    [$s, $h] = mail_render($k, array_merge($sample, $in['vars'] ?? []));
    json_out(['subject' => $s, 'html' => $h]);
  }
  case 'audience': {
    $rows = db()->query("SELECT lower(email) AS email, guest_name AS name, marketing_ok, created_at, a.name AS apartment, 'check-in' AS source FROM check_ins c LEFT JOIN apartments a ON a.id = c.apartment_id WHERE email IS NOT NULL AND email <> '' ORDER BY c.created_at DESC")->fetchAll();
    $unsub = array_column(db()->query('SELECT email FROM email_unsub')->fetchAll(), 'email');
    foreach ($rows as &$r) { $r['unsubscribed'] = in_array($r['email'], $unsub, true); $r['marketing_ok'] = (int) $r['marketing_ok']; }
    $log = db()->query('SELECT to_email, template, subject, ok, created_at FROM email_log ORDER BY created_at DESC LIMIT 40')->fetchAll();
    json_out(['contacts' => $rows, 'log' => $log]);
  }
  case 'send': {
    $key = (string) ($in['template'] ?? 'weekend');
    $vars = (array) ($in['vars'] ?? []);
    $mode = (string) ($in['mode'] ?? 'test');
    if ($mode === 'test') {
      $to = (string) (current_admin()['email'] ?? '');
      if (!filter_var($to, FILTER_VALIDATE_EMAIL)) fail('Your admin email is not valid.');
      [$s, $h, $t] = mail_render($key, array_merge($sample, $vars, ['email' => $to]));
      json_out(['ok' => send_html($to, '[TEST] ' . $s, $h, $t, $key), 'sent' => 1, 'to' => $to]);
    }
    if ($mode === 'list') {
      $sent = 0; $out = [];
      foreach ((array) ($in['recipients'] ?? []) as $r) {
        $to = strtolower(trim((string) ($r['email'] ?? '')));
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) { $out[] = "$to invalid"; continue; }
        [$s, $h, $t] = mail_render($key, array_merge($vars, ['name' => (string) ($r['name'] ?? ''), 'email' => null]));
        $ok = send_html($to, $s, $h, $t, $key); if ($ok) $sent++; $out[] = "$to " . ($ok ? 'sent' : 'failed');
      }
      json_out(['ok' => true, 'sent' => $sent, 'detail' => $out]);
    }
    // broadcast: opted-in, not unsubscribed, deduplicated
    $rows = db()->query("SELECT lower(c.email) AS email, c.guest_name AS name, a.name AS apartment FROM check_ins c LEFT JOIN apartments a ON a.id = c.apartment_id WHERE c.marketing_ok = 1 AND c.email <> '' ORDER BY c.created_at DESC")->fetchAll();
    $seen = []; $sent = 0; $skipped = 0;
    foreach ($rows as $r) {
      if (isset($seen[$r['email']]) || mail_is_unsub($r['email'])) { $skipped++; continue; }
      $seen[$r['email']] = 1;
      if ($sent >= 200) break;
      [$s, $h, $t] = mail_render($key, array_merge($vars, ['name' => $r['name'], 'apartment' => $r['apartment'], 'email' => $r['email']]));
      if (send_html($r['email'], $s, $h, $t, $key)) $sent++;
    }
    json_out(['ok' => true, 'sent' => $sent, 'skipped' => $skipped]);
  }
  default: fail('Unknown action', 404);
}
