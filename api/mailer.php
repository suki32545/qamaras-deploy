<?php
// Branded HTML emails for Qamaras. Table layout + inline styles for mail clients.
const MAIL_FROM = 'Qamaras Apartments <bookings@qamaras.co.za>';
const SITE_URL = 'https://qamaras.co.za';

function mail_secret(): string {
  $s = setting_get('mail_secret');
  if (!$s) { $s = bin2hex(random_bytes(16)); setting_set('mail_secret', $s); }
  return $s;
}
function unsub_url(string $email): string {
  return SITE_URL . '/api/mail.php?action=unsub&e=' . rawurlencode($email) . '&t=' . substr(hash_hmac('sha256', strtolower($email), mail_secret()), 0, 24);
}
function esc(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }

function mail_button(string $label, string $url): string {
  return '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:22px 0 6px"><tr><td style="border-radius:999px;background:#C9A96A;background-image:linear-gradient(135deg,#F3E1AE,#C9A96A 55%,#A8834A)"><a href="' . esc($url) . '" style="display:inline-block;padding:14px 28px;font:600 15px Arial,sans-serif;color:#0A1428;text-decoration:none;border-radius:999px">' . esc($label) . '</a></td></tr></table>';
}
function mail_p(string $t): string { return '<p style="margin:0 0 14px;font:16px/1.6 Georgia,serif;color:#2A3550">' . nl2br(esc($t)) . '</p>'; }
function mail_h(string $t): string { return '<h2 style="margin:22px 0 8px;font:600 13px Arial,sans-serif;letter-spacing:.16em;text-transform:uppercase;color:#A8834A">' . esc($t) . '</h2>'; }
function mail_list(array $items): string {
  $o = '<table role="presentation" cellpadding="0" cellspacing="0" width="100%">';
  foreach ($items as $i) $o .= '<tr><td style="width:18px;vertical-align:top;color:#C9A96A;font:16px/1.6 Arial">&#9670;</td><td style="padding-bottom:8px;font:16px/1.55 Georgia,serif;color:#2A3550">' . $i . '</td></tr>';
  return $o . '</table>';
}

function mail_shell(string $preheader, string $title, string $inner, ?string $unsubEmail = null): string {
  $unsub = $unsubEmail ? '<p style="margin:14px 0 0;font:12px/1.5 Arial,sans-serif;color:#8C97B0">You are getting this because you stayed with us and chose to hear from us. <a href="' . esc(unsub_url($unsubEmail)) . '" style="color:#8C97B0">Unsubscribe</a></p>' : '';
  return '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . esc($title) . '</title></head>'
  . '<body style="margin:0;background:#EEF1F7"><span style="display:none;max-height:0;overflow:hidden;opacity:0">' . esc($preheader) . '</span>'
  . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#EEF1F7"><tr><td align="center" style="padding:24px 12px">'
  . '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#fff;border-radius:18px;overflow:hidden">'
  . '<tr><td style="background:#0A1428;background-image:linear-gradient(160deg,#0F1F3D,#0A1428);padding:34px 30px;text-align:center"><img src="' . SITE_URL . '/icon-192.png" alt="Qamaras" width="64" height="64" style="display:block;margin:0 auto 12px;border:0;border-radius:14px"><div style="font:600 12px Arial,sans-serif;letter-spacing:.3em;text-transform:uppercase;color:#C9A96A">Qamaras Apartments</div><div style="margin-top:6px;font:13px Arial,sans-serif;color:#B8C4DD">Bantry Bay &middot; Cape Town</div></td></tr>'
  . '<tr><td style="height:3px;background:linear-gradient(90deg,#F3E1AE,#C9A96A,#A8834A)"></td></tr>'
  . '<tr><td style="padding:32px 30px 26px"><h1 style="margin:0 0 16px;font:400 28px/1.2 Georgia,serif;color:#0A1428">' . esc($title) . '</h1>' . $inner . '</td></tr>'
  . '<tr><td style="background:#F6F3EC;padding:22px 30px;text-align:center;font:13px/1.6 Arial,sans-serif;color:#5A6580">Qamaras Apartments &middot; Bantry Bay, Cape Town<br>WhatsApp <a href="https://wa.me/27647493169" style="color:#A8834A">+27 64 749 3169</a> &middot; <a href="mailto:bookings@qamaras.co.za" style="color:#A8834A">bookings@qamaras.co.za</a>' . $unsub . '</td></tr>'
  . '</table></td></tr></table></body></html>';
}

/** Template catalogue shown in admin. */
function mail_catalogue(): array {
  return [
    'welcome' => ['Welcome / thank you', 'Sent when a guest scans the QR code and accepts the stay terms.'],
    'booking_received' => ['Booking request received', 'Sent the moment someone sends a booking request.'],
    'booking_confirmed' => ['Booking confirmed', 'Send by hand once you confirm a stay.'],
    'pre_arrival' => ['Before you arrive', 'Day-before arrival details.'],
    'site_preview' => ['New website preview', 'A showcase email for family and friends: the apartments, photos and what the site does.'],
    'weekend' => ['Weekend / event update', 'Your custom message to guests in the house. Needs opt-in.'],
    'checkout' => ['Thank you for staying', 'After checkout: thanks, review and book-direct nudge.'],
  ];
}

/** Returns [subject, html, text]. $v keys: name, apartment, number, check_in, check_out, headline, body, cta_label, cta_url, email */
function mail_render(string $key, array $v): array {
  $name = trim((string) ($v['name'] ?? '')) ?: 'there';
  $first = explode(' ', $name)[0];
  $apt = (string) ($v['apartment'] ?? 'your apartment');
  $num = (string) ($v['number'] ?? '');
  $guide = SITE_URL . '/guide' . ($num !== '' ? '?apt=' . $num : '');
  $em = $v['email'] ?? null;
  $wa = 'https://wa.me/27647493169';
  switch ($key) {
    case 'welcome':
      $inner = mail_p("Salaams / hello $first,") . mail_p("Thank you for choosing Qamaras. We are so glad you are here, and we hope $apt feels like home from the first evening.")
        . mail_h('Everything in one place') . mail_p('Your stay guide has the Wi-Fi, house rules, nearby shops, the Cape Town guide and emergency contacts. Add it to your phone and it works like an app.')
        . mail_button('Open my stay guide', $guide)
        . mail_h('Good to know') . mail_list(['Check-out is at 10:00, and check-in from 14:00.', 'Qamaras is an alcohol-free property.', 'Your R2,000 breakage deposit is refunded 3&ndash;5 days after you leave, once the apartment is checked.', 'Anything not right? Message us on <a href="' . $wa . '" style="color:#A8834A">WhatsApp</a> and we will sort it quickly.'])
        . mail_p('Enjoy Bantry Bay, the sunsets, the promenade and the mountain behind you.') . mail_p('Warm regards' . "\n" . 'The Qamaras family');
      return ["Welcome to Qamaras, $first", mail_shell("Your stay guide, Wi-Fi and house notes", "Welcome, $first", $inner, $em), "Welcome to Qamaras, $first. Your stay guide: $guide"];
    case 'booking_received':
      $d = ($v['check_in'] ?? '') . ' to ' . ($v['check_out'] ?? '');
      $inner = mail_p("Salaams / hello $first,") . mail_p("Thank you. We have your request for $apt, $d. We will come back within 24 hours to confirm availability and your best rate. Better rates are often available for longer stays.")
        . mail_h('A few house notes') . mail_list(['A R2,000 refundable breakage deposit is payable on arrival and returned 3&ndash;5 days after departure.', 'Qamaras is an alcohol-free property.', 'Minimum stay is 3 nights.'])
        . mail_p('Need us sooner? Message us on WhatsApp and we will reply fast.') . mail_button('Chat on WhatsApp', $wa) . mail_p("Warm regards\nQamaras Apartments");
      return ['We have your request, Qamaras Apartments', mail_shell('We will reply within 24 hours', 'We have your request', $inner), "Thank you $first. We have your request for $apt, $d. We will reply within 24 hours."];
    case 'booking_confirmed':
      $d = ($v['check_in'] ?? '') . ' to ' . ($v['check_out'] ?? '');
      $inner = mail_p("Salaams / hello $first,") . mail_p("Wonderful news. Your stay is confirmed: $apt, $d.")
        . mail_h('Next steps') . mail_list(['We will send your arrival details the day before you check in.', 'Check-in from 14:00, check-out by 10:00.', 'R2,000 refundable breakage deposit is payable on arrival.', 'Scan the QR code in the apartment when you arrive, and your stay guide opens.'])
        . mail_button('Message us on WhatsApp', $wa) . mail_p("We cannot wait to host you.\nThe Qamaras family");
      return ["Your stay is confirmed, $apt", mail_shell('Your stay is confirmed', 'Your stay is confirmed', $inner), "Your stay is confirmed: $apt, $d."];
    case 'pre_arrival':
      $inner = mail_p("Salaams / hello $first,") . mail_p("You arrive tomorrow. Here is everything you need for $apt.")
        . mail_h('Arriving') . mail_list(['Check-in is from 14:00. Tell us your expected time on WhatsApp.', 'The address is Bantry Bay, Cape Town. We will send the exact pin and access details by WhatsApp.', 'Bring a copy of ID for each adult.'])
        . mail_h('On arrival') . mail_p('Scan the QR code inside the apartment. It opens your welcome page, the inventory and your stay guide with the Wi-Fi.')
        . mail_button('Message us on WhatsApp', $wa) . mail_p("See you soon.\nThe Qamaras family");
      return ['See you tomorrow, Qamaras', mail_shell('Your arrival details', 'See you tomorrow', $inner), "See you tomorrow at $apt. Check-in from 14:00."];
    case 'site_preview': {
      $img = fn($f) => SITE_URL . '/photos/' . $f;
      $card = function ($title, $tag, $colors, $photo, $url) {
        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 18px;border:1px solid #E6E0D2;border-radius:14px;overflow:hidden"><tr><td><a href="' . $url . '"><img src="' . $photo . '" alt="' . esc($title) . '" width="540" style="display:block;width:100%;height:auto;border:0"></a></td></tr><tr><td style="padding:16px 18px 18px"><div style="font:400 22px Georgia,serif;color:#0A1428">' . esc($title) . '</div><div style="margin:2px 0 8px;font:600 11px Arial,sans-serif;letter-spacing:.14em;text-transform:uppercase;color:#A8834A">' . esc($colors) . '</div><div style="font:15px/1.55 Georgia,serif;color:#2A3550">' . $tag . '</div><a href="' . $url . '" style="display:inline-block;margin-top:10px;font:600 14px Arial,sans-serif;color:#A8834A;text-decoration:none">View the apartment &rarr;</a></td></tr></table>';
      };
      $inner = mail_p("Salaams / hello $first,")
        . mail_p('Here is a first look at the new Qamaras website, before anyone else has seen it. It is built just for our apartments in Bantry Bay: simple to browse, easy to book, and looks after our guests from the day they arrive.')
        . mail_h('The apartments')
        . $card('Apartment 3', 'Two bedrooms with a sea-facing feel, bold orange accents against black and white.', 'Orange, black &amp; white', $img('apartment-3/lounge.jpg'), SITE_URL . '/apartments/apartment-3')
        . $card('Apartment 4', 'Soft pink, white and cream with warm browns and a touch of black. Light, calm and homely.', 'Pink, cream &amp; brown', $img('apartment-4/bedroom.jpg'), SITE_URL . '/apartments/apartment-4')
        . mail_p('The photos on the site are placeholders for now, and the real ones will replace them soon.')
        . mail_h('What the site does')
        . mail_list(['<strong>Easy booking.</strong> Guests pick dates and send a request in a minute, with a minimum stay of 3 nights.', '<strong>Scan and settle in.</strong> A QR code in each apartment opens the welcome page, the inventory, the house rules and the Wi-Fi.', '<strong>A local guide.</strong> A Cape Town guide for beaches, walks, food and the Atlantic Seaboard.', '<strong>Install as an app.</strong> Guests can add Qamaras to their phone like a normal app.', '<strong>Real reviews.</strong> 4.8 on Google and 5.0 on Airbnb, shown right at the top.', '<strong>Looks after itself.</strong> Calendars sync with Airbnb, and guests get a welcome email like this one.'])
        . mail_button('Open the website', SITE_URL)
        . mail_p("Have a look on your phone, click around, and tell us what you think. Anything that looks off, send it on WhatsApp.\n\nWarm regards\nSuhail");
      return ['A first look at the new Qamaras website', mail_shell('Our new website, before anyone else sees it', 'Our new website', $inner), "A first look at the new Qamaras website: " . SITE_URL];
    }
    case 'weekend':
      $h = trim((string) ($v['headline'] ?? '')) ?: 'This weekend in Cape Town';
      $b = trim((string) ($v['body'] ?? ''));
      $inner = mail_p("Salaams / hello $first,") . mail_p($b);
      if (!empty($v['cta_url'])) $inner .= mail_button((string) (($v['cta_label'] ?? '') ?: 'Find out more'), (string) $v['cta_url']);
      $inner .= mail_p("Enjoy,\nThe Qamaras family");
      return [$h, mail_shell($h, $h, $inner, $em), "$h\n\n$b"];
    case 'checkout':
      $inner = mail_p("Salaams / hello $first,") . mail_p("Thank you for staying with us at $apt. We hope the sea air, the sunsets and the apartment gave you a proper rest.")
        . mail_p('If you enjoyed your stay, a short review helps other travellers find us, and means a great deal to our family.')
        . mail_button('Visit Qamaras', SITE_URL) . mail_h('Coming back?') . mail_p('Book direct with us on WhatsApp for the best rate on your next stay, and for longer stays.')
        . mail_p("Your breakage deposit will be refunded within 3 to 5 days.\nWarm regards\nThe Qamaras family");
      return ["Thank you for staying with us, $first", mail_shell('Thank you, and see you again', "Thank you, $first", $inner, $em), "Thank you for staying at $apt."];
  }
  return ['', '', ''];
}

function mail_is_unsub(string $email): bool {
  $st = db()->prepare('SELECT 1 FROM email_unsub WHERE email = ?'); $st->execute([strtolower($email)]);
  return (bool) $st->fetchColumn();
}

function send_html(string $to, string $subject, string $html, string $text, string $template = 'custom'): bool {
  $b = 'qm' . bin2hex(random_bytes(8));
  $headers = 'From: ' . MAIL_FROM . "\r\nReply-To: bookings@qamaras.co.za\r\nMIME-Version: 1.0\r\nContent-Type: multipart/alternative; boundary=\"$b\"\r\n";
  $body = "--$b\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\n$text\r\n--$b\r\nContent-Type: text/html; charset=UTF-8\r\n\r\n$html\r\n--$b--";
  $ok = @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, $headers);
  try { db()->prepare('INSERT INTO email_log (id, to_email, template, subject, ok) VALUES (?,?,?,?,?)')->execute([uuid4(), $to, $template, $subject, $ok ? 1 : 0]); } catch (Throwable $e) {}
  return $ok;
}
