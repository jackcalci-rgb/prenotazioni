<?php
/* Osteria Dvor · prenotazioni · evento «Sold out» e lista d'attesa
   Usato da api.php. Lo staff mette la spunta «Sold out» su un evento: i clienti non possono più prenotare il pranzo o la cena
   di quell'evento, e al posto del modulo trovano la lista d'attesa (nome, telefono, email, persone, note).
   Le iscrizioni sono documenti della raccolta «waitlist» (solo staff). Quando una prenotazione di quel servizio viene annullata,
   lo staff riceve email e notifica con la lista in ordine di iscrizione; con «Dai il posto» crea la prenotazione e il cliente
   riceve la conferma. Se lo staff toglie il sold out, può avvisare tutta la lista con un clic. */
declare(strict_types=1);

const WAIT_DINNER_FROM = 18 * 60; // same as DINNER_FROM in index.html

function waitSvc(string $time): string { return preg_match('/^(\d{2}):(\d{2})$/', $time, $m) && (int)$m[1] * 60 + (int)$m[2] >= WAIT_DINNER_FROM ? 'dinner' : 'lunch'; }
/* the services an event fills: all day = both, otherwise the lunch/dinner it opens plus the one of its start time */
function eventServices(array $ev): array {
  if (!empty($ev['allDay'])) return ['lunch', 'dinner'];
  $s = [];
  if (!empty($ev['openLunch'])) $s[] = 'lunch';
  if (!empty($ev['openDinner'])) $s[] = 'dinner';
  if (preg_match('/^\d{2}:\d{2}$/', (string)($ev['time'] ?? ''))) $s[] = waitSvc((string)$ev['time']);
  return $s ? array_values(array_unique($s)) : ['lunch', 'dinner'];
}
/* the sold-out event that closes this date and time to guests, or null */
function soldOutEvent(string $date, string $time): ?array {
  foreach (load('events') as $id => $ev) {
    if (($ev['date'] ?? '') !== $date || empty($ev['soldOut']) || !empty($ev['cancelled'])) continue;
    if (in_array(waitSvc($time), eventServices($ev), true)) return [(string)$id, $ev];
  }
  return null;
}
/* the people still waiting for a table on an event, in the order they joined */
function waitList(string $eventId, bool $onlyWaiting = true): array {
  $out = [];
  foreach (load('waitlist') as $id => $w) {
    if (($w['eventId'] ?? '') !== $eventId) continue;
    if ($onlyWaiting && !in_array($w['status'] ?? 'waiting', ['waiting', 'contacted', 'notified'], true)) continue; // still without a table
    $w['id'] = (string)$id; $out[] = $w;
  }
  usort($out, fn($a, $b) => strcmp((string)($a['createdAt'] ?? ''), (string)($b['createdAt'] ?? '')));
  return $out;
}
function waitPhone(string $p): string { $p = preg_replace('/\D/', '', $p); return strlen($p) >= 6 ? substr($p, -9) : ''; }

/* ---------- email to the guest: «sei in lista d'attesa» (join) and «ci sono di nuovo posti» (open) ---------- */
function waitText(string $lang): array {
  static $T = [
    'it' => ['join' => 'Sei in lista d\'attesa', 'open' => 'Si sono liberati dei posti', 'hi' => 'Ciao {n},',
      'body_join' => 'ti abbiamo messo in lista d\'attesa per questo evento, che al momento è sold out:',
      'body_open' => 'buone notizie: per questo evento si sono liberati dei posti e le prenotazioni sono di nuovo aperte. Chi prenota per primo trova posto:',
      'more_join' => 'Se qualcuno disdice ti contattiamo noi, in ordine di iscrizione. Non serve fare altro.', 'more_open' => 'Prenota il tuo tavolo dal pulsante qui sotto.',
      'people' => 'persone', 'book' => 'Prenota ora', 'leave' => 'Non ti interessa più? Rispondi a questa email e ti togliamo dalla lista.', 'bye' => 'A presto!'],
    'en' => ['join' => 'You are on the waiting list', 'open' => 'Places are available again', 'hi' => 'Hello {n},',
      'body_join' => 'we have put you on the waiting list for this event, which is currently sold out:',
      'body_open' => 'good news: places have opened up for this event and bookings are open again. First come, first served:',
      'more_join' => 'If someone cancels, we will contact you, in the order people joined the list. You do not need to do anything else.', 'more_open' => 'Book your table with the button below.',
      'people' => 'guests', 'book' => 'Book now', 'leave' => 'No longer interested? Reply to this email and we will take you off the list.', 'bye' => 'See you soon!'],
    'de' => ['join' => 'Sie stehen auf der Warteliste', 'open' => 'Wieder Plätze frei', 'hi' => 'Hallo {n},',
      'body_join' => 'wir haben Sie auf die Warteliste für diese Veranstaltung gesetzt, die derzeit ausgebucht ist:',
      'body_open' => 'gute Nachrichten: für diese Veranstaltung sind wieder Plätze frei und Reservierungen sind wieder möglich. Wer zuerst kommt:',
      'more_join' => 'Wenn jemand absagt, melden wir uns bei Ihnen, in der Reihenfolge der Anmeldung. Sie müssen nichts weiter tun.', 'more_open' => 'Reservieren Sie Ihren Tisch über die Schaltfläche unten.',
      'people' => 'Personen', 'book' => 'Jetzt reservieren', 'leave' => 'Kein Interesse mehr? Antworten Sie auf diese E-Mail und wir streichen Sie von der Liste.', 'bye' => 'Bis bald!'],
    'sl' => ['join' => 'Ste na čakalni listi', 'open' => 'Spet so prosta mesta', 'hi' => 'Pozdravljeni {n},',
      'body_join' => 'uvrstili smo vas na čakalno listo za ta dogodek, ki je trenutno razprodan:',
      'body_open' => 'dobra novica: za ta dogodek so se sprostila mesta in rezervacije so spet odprte. Kdor prej pride:',
      'more_join' => 'Če kdo odpove, vas pokličemo po vrstnem redu prijav. Ničesar vam ni treba storiti.', 'more_open' => 'Rezervirajte mizo s spodnjim gumbom.',
      'people' => 'oseb', 'book' => 'Rezerviraj zdaj', 'leave' => 'Vas ne zanima več? Odgovorite na to sporočilo in vas odstranimo s seznama.', 'bye' => 'Se vidimo!'],
    'nl' => ['join' => 'Je staat op de wachtlijst', 'open' => 'Er zijn weer plaatsen vrij', 'hi' => 'Hallo {n},',
      'body_join' => 'we hebben je op de wachtlijst gezet voor dit evenement, dat op dit moment is uitverkocht:',
      'body_open' => 'goed nieuws: voor dit evenement zijn weer plaatsen vrij en je kunt weer reserveren. Wie het eerst komt:',
      'more_join' => 'Als iemand annuleert, nemen we contact met je op, in volgorde van inschrijving. Je hoeft verder niets te doen.', 'more_open' => 'Reserveer je tafel met de knop hieronder.',
      'people' => 'personen', 'book' => 'Nu reserveren', 'leave' => 'Geen interesse meer? Beantwoord deze e-mail en we halen je van de lijst.', 'bye' => 'Tot snel!'],
  ];
  return $T[$lang] ?? $T['it'];
}
function waitMail(array $w, array $ev, string $evId, array $C, string $kind): array {
  $t = waitText((string)($w['lang'] ?? 'it')); $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
  $en = ($w['lang'] ?? 'it') !== 'it' && !empty($ev['title_en']);
  $title = (string)($en ? $ev['title_en'] : ($ev['title_it'] ?? ''));
  $b = ['date' => (string)$ev['date'], 'lang' => (string)($w['lang'] ?? 'it')];
  $when = dayLabel($b) . (!empty($ev['allDay']) ? '' : (!empty($ev['time']) ? ' · ' . $ev['time'] : ''));
  $hi = str_replace('{n}', (string)($w['name'] ?? ''), $t['hi']);
  $intro = $t['body_' . $kind]; $more = $t['more_' . $kind];
  $party = (int)($w['party'] ?? 1) . ' ' . $t['people'];
  $book = eventBookUrl($C, $evId, $ev) . '&lang=' . rawurlencode((string)($w['lang'] ?? 'it'));
  $subject = $t[$kind] . ' · ' . $title . ' · Osteria Dvor';
  $txt = "$hi\n\n$intro\n\n✦ $title\n$when\n$party\n\n$more\n" . ($kind === 'open' ? "{$t['book']}: $book\n" : '') . "\n{$t['leave']}\n\n{$t['bye']}\nOsteria Enoteca Dvor\nTel. +39 0481 090740 · WhatsApp +39 392 388 3900\n";
  $wine = '#7a1f2b'; $muted = '#6a5645'; $cream = '#f6efe4'; $paper = '#fffaf2'; $line = '#e5d8c4';
  $logo = !empty($C['_logo_cid']) ? '<img src="cid:' . $C['_logo_cid'] . '" width="220" alt="DVOR" style="display:block;margin:0 auto;width:220px;max-width:70%;height:auto;border:0">' : '<div style="font-size:30px;letter-spacing:.2em;text-align:center">DVOR</div>';
  $html = '<!doctype html><html lang="' . $h($b['lang']) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="color-scheme" content="light only"><title>' . $h($subject) . '</title></head>'
    . '<body style="margin:0;padding:0;background:' . $cream . '"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:' . $cream . '"><tr><td align="center" style="padding:28px 12px">'
    . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:580px;background:' . $paper . ';border:1px solid ' . $line . ';border-top:4px solid ' . $wine . ';border-radius:8px;font-family:Georgia,\'Times New Roman\',serif;color:#2b211a">'
    . '<tr><td style="padding:30px 28px 8px">' . $logo . '</td></tr>'
    . '<tr><td style="padding:18px 28px 0"><h1 style="margin:0 0 14px;font-weight:normal;font-size:26px;line-height:1.25;color:' . $wine . '">' . $h($t[$kind]) . '</h1>'
    . '<p style="margin:0 0 6px;font-size:16px;line-height:1.55">' . $h($hi) . '</p><p style="margin:0;font-size:16px;line-height:1.55">' . $h($intro) . '</p></td></tr>'
    . '<tr><td style="padding:18px 28px"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#ffffff;border:1px solid ' . $line . ';border-left:4px solid ' . $wine . ';border-radius:6px"><tr><td style="padding:16px 18px">'
    . '<div style="font-size:21px;line-height:1.3">✦ ' . $h($title) . '</div>'
    . '<div style="margin-top:6px;font-family:Helvetica,Arial,sans-serif;font-size:14px;line-height:1.6;color:' . $muted . '">' . $h($when) . '<br>' . $h($party) . '</div>'
    . '</td></tr></table></td></tr>'
    . '<tr><td style="padding:0 28px 8px"><p style="margin:0 0 12px;font-size:15px;line-height:1.55">' . $h($more) . '</p>'
    . ($kind === 'open' ? '<a href="' . $h($book) . '" style="display:inline-block;padding:11px 18px;border-radius:6px;background:' . $wine . ';color:#fff;text-decoration:none;font-family:Helvetica,Arial,sans-serif;font-size:14px">' . $h($t['book']) . '</a>' : '')
    . '<p style="margin:14px 0 0;font-family:Helvetica,Arial,sans-serif;font-size:13px;color:' . $muted . '">' . $h($t['leave']) . '</p></td></tr>'
    . '<tr><td style="padding:14px 28px 26px"><p style="margin:0;font-size:16px">' . $h($t['bye']) . '</p><p style="margin:6px 0 0;font-size:16px;color:' . $wine . '">Osteria Enoteca Dvor</p>'
    . '<p style="margin:10px 0 0;font-family:Helvetica,Arial,sans-serif;font-size:12px;color:' . $muted . '">Via Castello 5, San Floriano del Collio (GO) · +39 0481 090740 · WhatsApp +39 392 388 3900</p></td></tr>'
    . '</table></td></tr></table></body></html>';
  return ['subject' => $subject, 'text' => $txt, 'html' => $html, 'logo' => !empty($C['_logo_cid'])];
}
function waitStaffMail(array $C, string $subject, string $txt): void {
  foreach (array_filter(array_map('trim', explode(',', (string)($C['notify_to'] ?? '')))) as $to) {
    try { sendMail($C, $to, ['subject' => $subject, 'text' => $txt]); logMail("staff ok wait $to"); }
    catch (Throwable $e) { logMail("staff ERR wait $to " . $e->getMessage()); }
  }
}
function waitLine(int $i, array $w): string {
  return ($i + 1) . '. ' . ($w['name'] ?? '') . ' · ' . (int)($w['party'] ?? 1) . ' pers. · ' . ($w['phone'] ?? '') . ' · ' . ($w['email'] ?? '') . (!empty($w['notes']) ? ' · ' . $w['notes'] : '');
}
/* a booking of a sold-out service was cancelled: the staff gets the waiting list, in order */
function waitOnCancel(array $C, array $b): void {
  $so = soldOutEvent((string)($b['date'] ?? ''), (string)($b['time'] ?? '')); if (!$so) return;
  [$evId, $ev] = $so; $list = waitList($evId); if (!$list) return;
  $title = (string)($ev['title_it'] ?? 'evento');
  $txt = "Si è liberato un posto per «$title» (sold out): {$b['name']} ha annullato {$b['party']} posti ({$b['date']} {$b['time']}).\n\n"
    . "Lista d'attesa, in ordine di iscrizione:\n" . implode("\n", array_map(fn($w, $i) => waitLine($i, $w), $list, array_keys($list)))
    . "\n\nChiama il primo della lista. Nell'area staff, ⚙ Eventi → Lista d'attesa → «Dai il posto» crea la prenotazione e il cliente riceve la conferma via email.\n"
    . "Se preferisci riaprire le prenotazioni a tutti, togli la spunta «Sold out» e premi «Avvisa la lista».\n";
  waitStaffMail($C, "Posto liberato · $title · " . count($list) . ' in lista d\'attesa', $txt);
  pushStaff($C, ['id' => 'w' . $evId, 'date' => (string)$ev['date'], 'time' => (string)($b['time'] ?? ''), 'party' => (int)($b['party'] ?? 0), 'name' => 'Lista d\'attesa: ' . count($list) . ' in attesa', 'eventTitle' => $title], 'Posto liberato (sold out)', 'change');
}

/* ---------- requests ---------- */
function waitJoin(array $C, array $in): void {
  $s = fn($v, $n = 200) => mb_substr(trim((string)$v), 0, $n);
  $found = eventFind((string)($in['event'] ?? ''));
  if (!$found) fail('not_found', 'Evento non trovato', 404);
  [$evId, $ev] = $found;
  if (!empty($ev['cancelled'])) fail('cancelled', 'Questo evento è stato cancellato', 409);
  if (empty($ev['soldOut'])) fail('not_sold_out', 'Per questo evento si può ancora prenotare', 409);
  if ((string)($ev['date'] ?? '') < date('Y-m-d')) fail('too_late', 'Questo evento si è già svolto', 409);
  $w = [
    'eventId' => $evId, 'eventTitle' => $s($ev['title_it'] ?? '', 200), 'date' => (string)$ev['date'],
    'name' => $s($in['name'] ?? '', 120), 'phone' => $s($in['phone'] ?? '', 40), 'email' => $s($in['email'] ?? '', 160),
    'party' => max(1, min(GUEST_MAX_PARTY, (int)($in['party'] ?? 1))), 'notes' => $s($in['notes'] ?? '', 500),
    'lang' => preg_match('/^(it|en|de|sl|nl)$/', (string)($in['lang'] ?? '')) ? (string)$in['lang'] : 'it',
    'status' => 'waiting', 'createdAt' => date('c'),
  ];
  if ($w['name'] === '' || $w['phone'] === '' || !filter_var($w['email'], FILTER_VALIDATE_EMAIL)) fail('bad_request', 'Nome, telefono ed email sono obbligatori');
  rateLimit('wait', 8, 3600);
  /* the same person twice on the same event: the entry is updated and keeps its place */
  $res = tx(function () use ($w, $evId) {
    $mail = strtolower($w['email']); $ph = waitPhone($w['phone']);
    foreach (waitList($evId) as $x) {
      if (strtolower((string)($x['email'] ?? '')) === $mail || ($ph !== '' && waitPhone((string)($x['phone'] ?? '')) === $ph)) {
        $id = $x['id']; unset($x['id']);
        putDoc('waitlist', $id, array_merge($x, array_diff_key($w, ['createdAt' => 1]), ['editedAt' => date('c')]));
        return ['id' => $id, 'dup' => true];
      }
    }
    $id = newId(); putDoc('waitlist', $id, $w); return ['id' => $id, 'dup' => false];
  });
  $pos = 0; foreach (waitList($evId) as $i => $x) if ($x['id'] === $res['id']) $pos = $i + 1;
  if (!$res['dup']) {
    try { sendMail($C, $w['email'], waitMail($w, $ev, $evId, $C, 'join')); logMail("guest ok wait {$res['id']}"); }
    catch (Throwable $e) { logMail("guest ERR wait {$res['id']} " . $e->getMessage()); }
    waitStaffMail($C, "Lista d'attesa · {$w['eventTitle']} · {$w['party']} pers. · {$w['name']}",
      "Nuova iscrizione alla lista d'attesa (posizione $pos) per «{$w['eventTitle']}» del {$w['date']}.\n\n{$w['name']} · {$w['party']} persone\n{$w['phone']} · {$w['email']}\n" . ($w['notes'] !== '' ? "Note: {$w['notes']}\n" : '')
      . "\nLa lista è nell'area staff, ⚙ Eventi.\n");
    pushStaff($C, ['id' => 'w' . $res['id'], 'date' => $w['date'], 'time' => (string)($ev['time'] ?? ''), 'party' => $w['party'], 'name' => $w['name'], 'eventTitle' => $w['eventTitle']], 'Lista d\'attesa', 'new');
  }
  out(['ok' => true, 'position' => $pos, 'again' => $res['dup']]);
}
/* sold out switched off: everybody still waiting gets «ci sono di nuovo posti», with the booking link */
function waitNotifyAll(array $C, array $in): void {
  $found = eventFind((string)($in['event'] ?? ''));
  if (!$found) fail('not_found', 'Evento non trovato', 404);
  [$evId, $ev] = $found;
  if (!empty($ev['soldOut'])) fail('still_sold_out', 'Prima togli la spunta «Sold out», altrimenti i clienti non possono prenotare', 409);
  $sent = 0; $err = 0;
  foreach (waitList($evId) as $w) {
    $id = $w['id']; unset($w['id']);
    try { sendMail($C, (string)$w['email'], waitMail($w, $ev, $evId, $C, 'open')); $w['notifiedAt'] = date('c'); $w['status'] = 'notified'; $sent++; logMail("guest ok waitopen $id"); }
    catch (Throwable $e) { $w['notifyError'] = $e->getMessage(); $err++; logMail("guest ERR waitopen $id " . $e->getMessage()); }
    putDoc('waitlist', $id, $w);
  }
  out(['ok' => true, 'sent' => $sent, 'failed' => $err]);
}
