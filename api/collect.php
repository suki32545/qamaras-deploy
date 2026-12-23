<?php
// First-party analytics collector. No IP stored. Respects Do Not Track. Always answers 204.
require __DIR__ . '/bootstrap.php';

function done(): void { http_response_code(204); exit; }

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') done();
if (($_SERVER['HTTP_DNT'] ?? '') === '1') done();
$ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
if ($ua === '' || preg_match('/bot|crawl|spider|slurp|facebookexternalhit|headless|lighthouse|pingdom|uptime|monitor|curl|wget|python|preview/i', $ua)) done();

$raw = file_get_contents('php://input');
if (!$raw || strlen($raw) > 20000) done();
$in = json_decode($raw, true);
if (!is_array($in)) done();
$events = isset($in['events']) && is_array($in['events']) ? array_slice($in['events'], 0, 10) : [$in];

function clean($v, int $n = 200): ?string {
  if ($v === null || $v === '') return null;
  return mb_substr(trim((string) $v), 0, $n);
}

// device / browser / os from UA (coarse on purpose)
$device = preg_match('/ipad|tablet/i', $ua) ? 'Tablet' : (preg_match('/mobi|iphone|android/i', $ua) ? 'Mobile' : 'Desktop');
$browser = preg_match('/edg\//i', $ua) ? 'Edge' : (preg_match('/opr\/|opera/i', $ua) ? 'Opera' : (preg_match('/samsungbrowser/i', $ua) ? 'Samsung' : (preg_match('/chrome|crios/i', $ua) ? 'Chrome' : (preg_match('/firefox|fxios/i', $ua) ? 'Firefox' : (preg_match('/safari/i', $ua) ? 'Safari' : 'Other')))));
$os = preg_match('/iphone|ipad|ios/i', $ua) ? 'iOS' : (preg_match('/android/i', $ua) ? 'Android' : (preg_match('/windows/i', $ua) ? 'Windows' : (preg_match('/mac os/i', $ua) ? 'macOS' : (preg_match('/linux/i', $ua) ? 'Linux' : 'Other'))));

function section_of(string $path): array {
  $p = '/' . trim(parse_url($path, PHP_URL_PATH) ?: '/', '/');
  if ($p === '/') return ['home', null];
  if ($p === '/apartments') return ['apartments', null];
  if (preg_match('#^/apartments/([a-z0-9-]+)#', $p, $m)) return ['apartment', $m[1]];
  if (strpos($p, '/book') === 0) return ['book', null];
  if ($p === '/cape-town') return ['ct-hub', null];
  if (preg_match('#^/cape-town/([a-z0-9-]+)#', $p, $m)) return ['guide', $m[1]];
  if (preg_match('#^/explore/([a-z0-9-]+)#', $p, $m)) return ['explore', $m[1]];
  if ($p === '/guide') return ['stay-guide', null];
  if ($p === '/check-in') return ['onboarding', null];
  if ($p === '/traveller-tools') return ['tools', null];
  if (in_array($p, ['/terms', '/privacy-policy', '/house-rules'], true)) return ['legal', ltrim($p, '/')];
  if ($p === '/about') return ['about', null];
  if ($p === '/contact') return ['contact', null];
  return ['other', ltrim($p, '/')];
}

function channel_of(?string $medium, ?string $source, ?string $click, ?string $domain): string {
  $m = strtolower((string) $medium); $s = strtolower((string) $source); $d = strtolower((string) $domain);
  if ($click === 'gclid' || in_array($m, ['cpc', 'ppc', 'paid', 'paidsearch'], true)) {
    return (preg_match('/facebook|instagram|meta|tiktok/', $s)) ? 'Paid social' : 'Paid search';
  }
  if ($click === 'fbclid' && $m !== '' && $m !== 'social') return 'Paid social';
  if (in_array($m, ['paid_social', 'paid-social', 'paidsocial'], true)) return 'Paid social';
  if ($m === 'email') return 'Email';
  if ($m === 'social' || $click === 'fbclid') return 'Organic social';
  if ($m === 'whatsapp' || $s === 'whatsapp') return 'Messaging';
  if ($d === '' && $m === '') return 'Direct';
  if (preg_match('/google\.|bing\.|duckduckgo|yahoo|ecosia|brave/', $d)) return 'Organic search';
  if (preg_match('/facebook|instagram|t\.co|twitter|x\.com|tiktok|linkedin|pinterest|youtube/', $d)) return 'Organic social';
  if (preg_match('/airbnb|booking\.com|lekkeslaap|expedia|tripadvisor/', $d)) return 'Booking platforms';
  if (preg_match('/whatsapp|wa\.me/', $d)) return 'Messaging';
  return $d === '' ? 'Direct' : 'Referral';
}

$tz = new DateTimeZone('Africa/Johannesburg');
$now = new DateTime('now', $tz);
$ins = db()->prepare('INSERT INTO events (ts, day, hour, dow, vid, sid, type, name, path, section, item, referrer, ref_domain, channel, utm_source, utm_medium, utm_campaign, utm_term, utm_content, click_id, landing, device, browser, os, lang, tz, is_new, value, props) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');

foreach ($events as $e) {
  if (!is_array($e)) continue;
  $vid = clean($e['vid'] ?? null, 64); $sid = clean($e['sid'] ?? null, 64);
  $type = clean($e['type'] ?? 'event', 20); $name = clean($e['name'] ?? '', 60);
  if (!$vid || !$sid || !$name || !preg_match('/^[A-Za-z0-9_-]+$/', $vid . $sid)) continue;
  $path = clean($e['path'] ?? '/', 300) ?: '/';
  if (preg_match('#^/(admin|auth)#', $path)) continue;
  [$section, $item] = section_of($path);
  if ($section === 'apartment' || $section === 'book') {
    // allow an explicit apartment on events like availability_check
  }
  $props = isset($e['props']) && is_array($e['props']) ? $e['props'] : [];
  if (!empty($props['apartment']) && !$item && $section === 'book') $item = clean($props['apartment'], 40);
  $a = isset($e['attr']) && is_array($e['attr']) ? $e['attr'] : [];
  $refDomain = clean($a['ref_domain'] ?? null, 120);
  $channel = channel_of(clean($a['utm_medium'] ?? null), clean($a['utm_source'] ?? null), clean($a['click_id'] ?? null, 12), $refDomain);
  $pj = $props ? mb_substr(json_encode($props, JSON_UNESCAPED_UNICODE), 0, 1500) : null;
  $ins->execute([
    $now->format('c'), $now->format('Y-m-d'), (int) $now->format('G'), (int) $now->format('w'),
    $vid, $sid, $type, $name, $path, $section, $item,
    clean($a['referrer'] ?? null, 300), $refDomain, $channel,
    clean($a['utm_source'] ?? null, 80), clean($a['utm_medium'] ?? null, 80), clean($a['utm_campaign'] ?? null, 120),
    clean($a['utm_term'] ?? null, 120), clean($a['utm_content'] ?? null, 120), clean($a['click_id'] ?? null, 12),
    clean($a['landing'] ?? null, 300), $device, $browser, $os,
    clean($e['lang'] ?? null, 12), clean($e['tz'] ?? null, 60), !empty($e['is_new']) ? 1 : 0,
    isset($e['value']) && is_numeric($e['value']) ? (float) $e['value'] : null, $pj,
  ]);
}
done();
