<?php
/* Osteria Dvor · prenotazioni · API
   Archivio nel database MySQL/MariaDB (vedi db.php), email di conferma con file calendario, accesso staff con password. */
declare(strict_types=1);
if (!is_file(__DIR__ . '/config.php')) { header('Content-Type: application/json'); http_response_code(500); echo '{"error":{"code":"no_config","message":"Manca config.php: copia config.example.php in config.php e compilalo"}}'; exit; }
$C = require __DIR__ . '/config.php';
date_default_timezone_set($C['timezone'] ?? 'Europe/Rome');
$C['_logo_cid'] = is_file(__DIR__ . '/email-logo.png') ? 'dvor-logo@osteriadvor' : '';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
set_exception_handler(function (Throwable $e) {
  error_log('dvor api: ' . $e->getMessage());
  http_response_code(500); echo json_encode(['error' => ['code' => $e instanceof PDOException ? 'db_error' : 'server_error', 'message' => 'Errore del server, riprova tra poco']]);
});

const COLLS = ['bookings', 'events', 'overrides', 'settings', 'blacklist', 'waitlist'];
const STAFF_ONLY = ['blacklist', 'waitlist']; // staff only, also for reading
const GUEST_FIELDS = ['date', 'time', 'party', 'status', 'createdAt', 'source'];
const GUEST_UPDATABLE = ['status', 'cancelledAt', 'date', 'time', 'movedAt', 'retained', 'party', 'kids', 'notes', 'menuCarta', 'menuTasting', 'pending', 'editedAt'];
const GUEST_MAX_PARTY = 20; // same limit as the guest form; bigger tables go through the staff
/* children aged 6-11: they take a seat like an adult, so they are counted in `party`; `kids` only says how many of them are children.
   At least one adult per table. Under 6 is handled by the staff in the room (the guest writes it in the notes). */
function kidsFor($kids, int $party): int { return max(0, min(max(0, $party - 1), (int)$kids)); }
/* «4 persone (2 adulti + 2 bambini 6–11)» in the booking's language, for emails, calendar and notifications */
function partyText(array $b, bool $long = true): string {
  $t = L($b); $p = (int)($b['party'] ?? 0); $k = kidsFor($b['kids'] ?? 0, $p);
  if (!$k) return $p . ' ' . $t['people'];
  $a = $p - $k; $w = $t['kidw']; // [adult, adults, child, children, age]
  $txt = $w[0] === '' ? $w[1] . ': ' . $a . ', ' . $w[3] . ($long ? ' ' . $w[4] : '') . ': ' . $k // Slovenian: no plural forms to get wrong
    : $a . ' ' . $w[$a === 1 ? 0 : 1] . ' + ' . $k . ' ' . $w[$k === 1 ? 2 : 3] . ($long ? ' ' . $w[4] : '');
  return $p . ' ' . $t['people'] . ' (' . $txt . ')';
}

function out($x, int $code = 200): void { http_response_code($code); echo json_encode($x, JSON_UNESCAPED_UNICODE); exit; }
function fail(string $code, string $msg, int $http = 400): void { out(['error' => ['code' => $code, 'message' => $msg]], $http); }

/* ---------- storage: MySQL / MariaDB ----------
   bookings: one row per booking, with date, time, party and status as columns for the seat check; the whole document stays in `data`.
   docs: events, overrides, settings, blacklist as documents. Tables are created on first start. */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/push.php';
require_once __DIR__ . '/mailing.php';
require_once __DIR__ . '/waitlist.php';
function dataDir(): string { global $C; $d = $C['data_dir'] ?? (__DIR__ . '/data'); if (!is_dir($d)) mkdir($d, 0750, true); return $d; } // only for mail.log
function db(): PDO {
  static $pdo = null; global $C;
  if ($pdo) return $pdo;
  try { $pdo = dbConnect($C); dbInstall($pdo); }
  catch (PDOException $e) { error_log('dvor db: ' . $e->getMessage()); fail('db_error', 'Database non raggiungibile: controlla la sezione db di config.php', 500); }
  return $pdo;
}
/* runs $fn in a transaction; rows read with FOR UPDATE stay locked until it ends. Retried if two requests collide (deadlock). */
function tx(callable $fn) {
  $pdo = db();
  for ($try = 1; ; $try++) {
    $pdo->beginTransaction();
    try { $r = $fn($pdo); $pdo->commit(); return $r; }
    catch (Throwable $e) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      if ($try < 4 && $e instanceof PDOException && in_array($e->errorInfo[1] ?? 0, [1213, 1205], true)) { usleep(random_int(20000, 120000)); continue; }
      throw $e;
    }
  }
}
function load(string $coll, array $where = []): array {
  if ($coll !== 'bookings') {
    $q = db()->prepare('SELECT id, data FROM docs WHERE coll = ? ORDER BY n'); $q->execute([$coll]);
  } else {
    $sql = 'SELECT id, data FROM bookings'; $args = []; $cond = [];
    foreach ($where as $w) { // the date filter goes to the database, the rest is checked by matches()
      if (is_array($w) && count($w) === 3 && $w[0] === 'date' && is_string($w[2]) && in_array($w[1], ['==', '>=', '<=', '>', '<'], true)) { $cond[] = 'bdate ' . ($w[1] === '==' ? '=' : $w[1]) . ' ?'; $args[] = $w[2]; }
    }
    if ($cond) $sql .= ' WHERE ' . implode(' AND ', $cond);
    $q = db()->prepare($sql . ' ORDER BY n'); $q->execute($args);
  }
  $rows = [];
  foreach ($q->fetchAll(PDO::FETCH_NUM) as [$id, $data]) { $x = json_decode((string)$data, true); $rows[$id] = is_array($x) ? $x : []; }
  return $rows;
}
function getDoc(string $coll, string $id, bool $forUpdate = false): ?array {
  $q = db()->prepare(($coll === 'bookings' ? 'SELECT data FROM bookings WHERE id = ?' : 'SELECT data FROM docs WHERE coll = ? AND id = ?') . ($forUpdate ? ' FOR UPDATE' : ''));
  $q->execute($coll === 'bookings' ? [$id] : [$coll, $id]);
  $d = $q->fetchColumn();
  if ($d === false) return null;
  $x = json_decode((string)$d, true); return is_array($x) ? $x : [];
}
function putDoc(string $coll, string $id, array $doc): void { dbPut(db(), $coll, $id, $doc); }
function delDoc(string $coll, string $id): void {
  $q = db()->prepare($coll === 'bookings' ? 'DELETE FROM bookings WHERE id = ?' : 'DELETE FROM docs WHERE coll = ? AND id = ?');
  $q->execute($coll === 'bookings' ? [$id] : [$coll, $id]);
}
/* merge a few fields into a booking that may have changed meanwhile (email outcome after sending) */
function patchDoc(string $coll, string $id, array $fields, array $drop = []): void {
  tx(function () use ($coll, $id, $fields, $drop) {
    $d = getDoc($coll, $id, true); if ($d === null) return;
    $d = array_merge($d, $fields); foreach ($drop as $k) unset($d[$k]);
    putDoc($coll, $id, $d);
  });
}

/* ---------- seats: the server has the last word, so two guests cannot take the same last seats ---------- */
function settingsMain(): array {
  return array_merge(['seats' => 74, 'weekdayPct' => 50, 'weekendPct' => 100, 'overflowPct' => 10, 'holdMin' => 120, 'reminderHours' => 4], getDoc('settings', 'main') ?? []);
}
/* same rule as the page: a share of the seats (weekday or weekend) plus the overflow share */
function capFor(string $date, array $st): int {
  $we = in_array((int)date('w', strtotime($date)), [0, 6], true);
  $seats = (int)$st['seats'] ?: 74; $pct = (int)($we ? $st['weekendPct'] : $st['weekdayPct']) ?: 100;
  return max(1, (int)round($seats * $pct / 100)) + (int)round($seats * (int)$st['overflowPct'] / 100);
}
/* call inside tx(): locks the day, then counts the guests at the table at that time */
function seatsLeft(string $date, string $time, string $exceptId = ''): int {
  $pdo = db();
  $pdo->prepare('INSERT IGNORE INTO day_locks (d) VALUES (?)')->execute([$date]);
  $pdo->prepare('SELECT d FROM day_locks WHERE d = ? FOR UPDATE')->execute([$date]);
  $st = settingsMain(); $hold = (int)$st['holdMin'] ?: 120;
  $q = $pdo->prepare("SELECT btime, party FROM bookings WHERE bdate = ? AND status <> 'cancelled' AND id <> ?"); $q->execute([$date, $exceptId]);
  $toMin = fn($t) => (int)substr($t, 0, 2) * 60 + (int)substr($t, 3, 2);
  $t0 = $toMin($time); $used = 0;
  foreach ($q->fetchAll(PDO::FETCH_NUM) as [$t, $p]) { $m = $toMin((string)$t); if ($m < $t0 + $hold && $t0 < $m + $hold) $used += (int)$p; }
  return capFor($date, $st) - $used;
}
function newId(): string { return bin2hex(random_bytes(10)); }
function splitPath(string $p): array {
  $a = explode('/', $p);
  if (count($a) !== 2 || !in_array($a[0], COLLS, true) || !preg_match('/^[A-Za-z0-9_-]{1,64}$/', $a[1])) fail('bad_path', 'Percorso non valido');
  return $a;
}
function checkColl(string $c): void { if (!in_array($c, COLLS, true)) fail('bad_path', 'Raccolta non valida'); }

/* ---------- who is calling ----------
   Staff accounts: the owner logs in as «admin» with staff_password from config.php; the other accounts live in the
   database (docs, coll «staffusers», never readable from the page) with their own password, created by an admin.
   Token: u.<user>.<ver>.<exp>.<signature>, valid STAFF_DAYS and renewed on every page load, so a phone or tablet in daily
   use stays logged in. Changing a password or deleting an account raises ver and logs out that account everywhere. */
const STAFF_DAYS = 90;
function staffSign(string $u, int $ver, int $exp): string { global $C; return hash_hmac('sha256', "staff2|$u|$ver|$exp", $C['secret']); }
function staffToken(array $u): string { $exp = time() + STAFF_DAYS * 86400; return 'u.' . $u['username'] . '.' . (int)$u['ver'] . '.' . $exp . '.' . staffSign($u['username'], (int)$u['ver'], $exp); }
function staffUser(string $username): ?array {
  global $C;
  if ($username === 'admin') {
    if (($C['staff_password'] ?? 'CAMBIAMI') === 'CAMBIAMI') return null;
    /* the owner's ver follows staff_password: changing it in config.php logs out the old admin sessions */
    return ['username' => 'admin', 'name' => (string)($C['staff_owner_name'] ?? 'Titolare'), 'role' => 'admin', 'ver' => hexdec(substr(hash_hmac('sha256', $C['staff_password'], $C['secret']), 0, 7)), 'owner' => true];
  }
  $u = getDoc('staffusers', $username);
  return $u === null || !empty($u['disabled']) ? null : $u + ['username' => $username, 'ver' => 1, 'role' => 'staff'];
}
function staffMe(array $C): ?array {
  $t = $_SERVER['HTTP_X_STAFF_TOKEN'] ?? '';
  if (preg_match('/^u\.([a-z0-9._-]{2,32})\.(\d+)\.(\d+)\.([a-f0-9]{64})$/', $t, $m)) {
    if ((int)$m[3] < time() || !hash_equals(staffSign($m[1], (int)$m[2], (int)$m[3]), $m[4])) return null;
    $u = staffUser($m[1]);
    return $u && (int)$u['ver'] === (int)$m[2] ? $u : null;
  }
  /* tokens from before the staff accounts (one shared password): still valid as admin until they expire */
  if (preg_match('/^([a-f0-9]{64})\.(\d+)$/', $t, $m) && (int)$m[2] >= time() && hash_equals(hash_hmac('sha256', 'staff|' . $m[2], $C['secret']), $m[1])) return staffUser('admin');
  return null;
}
function staffPublic(array $u): array { return ['username' => $u['username'], 'name' => (string)($u['name'] ?? $u['username']), 'role' => $u['role'] === 'admin' ? 'admin' : 'staff', 'owner' => !empty($u['owner']), 'createdAt' => (string)($u['createdAt'] ?? ''), 'lastLogin' => (string)($u['lastLogin'] ?? '')]; }
function staffCleanName(string $u): string { return strtolower(trim($u)); }
function clientId(): string { $c = $_SERVER['HTTP_X_CLIENT_ID'] ?? ''; return preg_match('/^[A-Za-z0-9_-]{8,64}$/', $c) ? $c : ''; }
/* manage link in the guest emails (?gestisci=id.key): opens the booking from any phone or computer, not only the one used to book */
function manageKey(string $id): string { global $C; return substr(hash_hmac('sha256', 'manage|' . $id, $C['secret']), 0, 32); }
function manageUrl(array $b, array $C): string {
  $u = rtrim((string)($C['booking_url'] ?? ''), '/'); if ($u === '' || empty($b['id'])) return '';
  return $u . '/?gestisci=' . rawurlencode($b['id'] . '.' . manageKey($b['id']));
}
/* ---------- one public page per event (evento.php?e=slug): the link to share in campaigns, on social and on the website ---------- */
function eventSlug(string $id, array $ev): string { $s = (string)($ev['slug'] ?? ''); return preg_match('/^[a-z0-9][a-z0-9-]{0,79}$/', $s) ? $s : $id; }
function eventPageUrl(array $C, string $id, array $ev): string { return rtrim((string)($C['booking_url'] ?? ''), '/') . '/evento.php?e=' . rawurlencode(eventSlug($id, $ev)); }
function eventBookUrl(array $C, string $id, array $ev): string { return rtrim((string)($C['booking_url'] ?? ''), '/') . '/?evento=' . rawurlencode(eventSlug($id, $ev)); }
function eventFind(string $key): ?array {
  if ($key === '' || !preg_match('/^[A-Za-z0-9_-]{1,80}$/', $key)) return null;
  $all = load('events');
  if (isset($all[$key])) return [$key, $all[$key]];
  foreach ($all as $id => $ev) if (eventSlug((string)$id, $ev) === $key) return [(string)$id, $ev];
  return null;
}
/* «Pranzo di Natale» on 2026-12-25 → pranzo-di-natale-2026; unique among all events, past ones included */
function eventNewSlug(array $ev, string $selfId): string {
  $t = (string)($ev['title_it'] ?? '') ?: (string)($ev['title_en'] ?? '');
  $t = strtr(mb_strtolower($t), ['à'=>'a','á'=>'a','â'=>'a','ä'=>'a','è'=>'e','é'=>'e','ê'=>'e','ë'=>'e','ì'=>'i','í'=>'i','î'=>'i','ï'=>'i','ò'=>'o','ó'=>'o','ô'=>'o','ö'=>'o','ù'=>'u','ú'=>'u','û'=>'u','ü'=>'u','č'=>'c','ć'=>'c','š'=>'s','ž'=>'z','đ'=>'d','ß'=>'ss','ñ'=>'n','ç'=>'c','’'=>'',"'"=>'']);
  $t = trim((string)preg_replace('/[^a-z0-9]+/', '-', $t), '-');
  $t = rtrim(substr($t, 0, 60), '-') ?: 'evento';
  $y = preg_match('/^(\d{4})-/', (string)($ev['date'] ?? ''), $m) ? $m[1] : date('Y');
  if (!str_ends_with($t, $y)) $t .= '-' . $y;
  $taken = [];
  foreach (load('events') as $id => $x) if ((string)$id !== $selfId) { $taken[(string)$id] = true; $taken[eventSlug((string)$id, $x)] = true; }
  $s = $t; for ($i = 2; isset($taken[$s]); $i++) $s = "$t-$i";
  return $s;
}
/* the link never changes once the event exists: the staff form does not send the slug, so it is kept here */
function eventKeepSlug(string $id, array $data, ?array $old): array {
  if (!empty($old['slug'])) $data['slug'] = $old['slug'];
  elseif ($old !== null && !preg_match('/^[a-f0-9]{20}$/', $id)) unset($data['slug']); // old events with a readable id (natale-2026): the id is the link
  else $data['slug'] = eventNewSlug($data, $id);
  return $data;
}

/* ids whose manage key the browser sends in X-Manage-Keys (comma separated id.key) */
function managedIds(): array {
  static $ids = null; if ($ids !== null) return $ids;
  $ids = [];
  foreach (array_slice(explode(',', (string)($_SERVER['HTTP_X_MANAGE_KEYS'] ?? '')), 0, 30) as $k) {
    if (preg_match('/^([A-Za-z0-9_-]{1,64})\.([a-f0-9]{32})$/', trim($k), $m) && hash_equals(manageKey($m[1]), $m[2])) $ids[$m[1]] = true;
  }
  return $ids;
}
function ownsBooking(array $doc, string $id, string $cid): bool { return ($cid !== '' && ($doc['createdBy'] ?? '') === $cid) || isset(managedIds()[$id]); }
function rateLimit(string $key, int $max, int $windowSec): void {
  $ip = $_SERVER['REMOTE_ADDR'] ?? 'x'; $k = $key . '|' . $ip; $now = time();
  $pdo = db();
  if (random_int(1, 50) === 1) $pdo->prepare('DELETE FROM rate_hits WHERE ts < ?')->execute([$now - 86400]);
  $q = $pdo->prepare('SELECT COUNT(*) FROM rate_hits WHERE k = ? AND ts > ?'); $q->execute([$k, $now - $windowSec]);
  $over = (int)$q->fetchColumn() >= $max;
  if (!$over) $pdo->prepare('INSERT INTO rate_hits (k, ts) VALUES (?, ?)')->execute([$k, $now]);
  if ($over) fail('rate_limited', 'Troppe richieste, riprova tra poco', 429);
}

/* ---------- queries ---------- */
function matches(array $doc, array $where): bool {
  foreach ($where as $w) {
    [$f, $op, $v] = $w; $x = $doc[$f] ?? null;
    $ok = match ($op) { '==' => $x === $v, '!=' => $x !== $v, '>=' => $x !== null && $x >= $v, '<=' => $x !== null && $x <= $v, '>' => $x !== null && $x > $v, '<' => $x !== null && $x < $v, default => false };
    if (!$ok) return false;
  }
  return true;
}
function redact(array $doc, bool $staff, string $cid, string $id = ''): array {
  if ($staff || ownsBooking($doc, $id, $cid)) return $doc;
  return array_intersect_key($doc, array_flip(GUEST_FIELDS));
}

/* ---------- email ---------- */
function ymdParts(string $date, string $time, int $holdMin): array {
  $tz = new DateTimeZone(date_default_timezone_get());
  $s = new DateTime("$date $time:00", $tz); $e = (clone $s)->modify("+$holdMin minutes");
  return [$s, $e];
}
function calLinks(array $b, array $C): array {
  [$s, $e] = ymdParts($b['date'], $b['time'], (int)$C['hold_min']);
  $title = 'Osteria Dvor · ' . $b['party'] . ' ' . L($b)['people'];
  $addr = 'Osteria Enoteca Dvor, Via Castello 5, 34070 San Floriano del Collio (GO)';
  $det = "Tel. +39 0481 090740 · WhatsApp +39 392 388 3900\nhttps://www.osteriadvor.com";
  return [
    'google' => 'https://calendar.google.com/calendar/render?action=TEMPLATE&text=' . rawurlencode($title) . '&dates=' . $s->format('Ymd\THis') . '/' . $e->format('Ymd\THis') . '&ctz=' . rawurlencode(date_default_timezone_get()) . '&location=' . rawurlencode($addr) . '&details=' . rawurlencode($det),
    'outlook' => 'https://outlook.live.com/calendar/0/deeplink/compose?path=%2Fcalendar%2Faction%2Fcompose&rru=addevent&subject=' . rawurlencode($title) . '&startdt=' . $s->format('Y-m-d\TH:i:s') . '&enddt=' . $e->format('Y-m-d\TH:i:s') . '&location=' . rawurlencode($addr) . '&body=' . rawurlencode($det),
  ];
}
function icsFor(array $b, array $C, string $method = 'PUBLISH', bool $cancel = false, bool $tentative = false): string {
  [$s, $e] = ymdParts($b['date'], $b['time'], (int)$C['hold_min']);
  $s->setTimezone(new DateTimeZone('UTC')); $e->setTimezone(new DateTimeZone('UTC'));
  $esc = fn($t) => str_replace(["\\", ";", ",", "\n"], ["\\\\", "\\;", "\\,", "\\n"], $t);
  $lines = [
    'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Osteria Dvor//Prenotazioni//IT', 'CALSCALE:GREGORIAN', 'METHOD:' . $method,
    'BEGIN:VEVENT',
    'UID:' . $b['id'] . '@osteriadvor.com',
    'DTSTAMP:' . gmdate('Ymd\THis\Z'),
    'DTSTART:' . $s->format('Ymd\THis\Z'),
    'DTEND:' . $e->format('Ymd\THis\Z'),
    'SEQUENCE:' . (int)($b['seq'] ?? 0),
    'SUMMARY:' . $esc('Osteria Dvor · ' . $b['party'] . ' ' . (L($b)['people'])),
    'LOCATION:' . $esc('Osteria Enoteca Dvor, Via Castello 5, 34070 San Floriano del Collio (GO), Italia'),
    'DESCRIPTION:' . $esc(($b['eventTitle'] ?? '' ? $b['eventTitle'] . "\n" : '') . "Tel. +39 0481 090740 · WhatsApp +39 392 388 3900\nhttps://www.osteriadvor.com"),
    'STATUS:' . ($cancel ? 'CANCELLED' : ($tentative ? 'TENTATIVE' : 'CONFIRMED')),
    'BEGIN:VALARM', 'ACTION:DISPLAY', 'DESCRIPTION:Osteria Dvor', 'TRIGGER:-PT3H', 'END:VALARM',
    'END:VEVENT', 'END:VCALENDAR',
  ];
  $outL = [];
  foreach ($lines as $l) { while (strlen($l) > 74) { $cut = 74; while ($cut > 0 && (ord($l[$cut]) & 0xC0) === 0x80) $cut--; $outL[] = substr($l, 0, $cut); $l = ' ' . substr($l, $cut); } $outL[] = $l; }
  return implode("\r\n", $outL) . "\r\n";
}
function L(array $b): array {
  static $T = [
    'it' => ['people' => 'persone', 'kidw' => ['adulto', 'adulti', 'bambino', 'bambini', '6–11 anni'], 'loc' => 'it_IT', 'ok' => 'Prenotazione confermata', 'rec' => 'Prenotazione ricevuta', 'mod' => 'Prenotazione modificata', 'body_mod' => 'abbiamo aggiornato la tua prenotazione:', 'manage' => 'Modifica o annulla', 'moved' => 'Prenotazione spostata', 'canc' => 'Prenotazione annullata',
      'rem' => 'Promemoria', 'body_rem' => 'ti ricordiamo la tua prenotazione da Dvor:',
      'hi' => 'Ciao {n},', 'body_ok' => 'la tua prenotazione da Dvor è confermata:', 'body_rec' => 'abbiamo ricevuto la tua prenotazione da Dvor:', 'pending' => 'Ti confermiamo la cena via email il giorno prima.',
      'body_moved' => 'abbiamo spostato la tua prenotazione:', 'body_canc' => 'la tua prenotazione è stata annullata:',
      'add' => 'Aggiungila al tuo calendario', 'ics' => 'Oppure apri il file allegato (Apple, Outlook e altri calendari).', 'where' => 'Ci trovi in Via Castello 5, San Floriano del Collio (GO).',
      'change' => 'Per modifiche o disdette: tel. +39 0481 090740, WhatsApp +39 392 388 3900.', 'bye' => 'A presto!', 'at' => 'alle', 'tast' => 'Menù degustazione', 'carta' => 'Alla carta', 'disc' => 'Sconto del {p}% sul conto'],
    'en' => ['people' => 'guests', 'kidw' => ['adult', 'adults', 'child', 'children', 'aged 6–11'], 'loc' => 'en_GB', 'ok' => 'Booking confirmed', 'rec' => 'Booking received', 'mod' => 'Booking updated', 'body_mod' => 'we have updated your booking:', 'manage' => 'Change or cancel', 'moved' => 'Booking moved', 'canc' => 'Booking cancelled',
      'rem' => 'Reminder', 'body_rem' => 'a reminder of your table at Dvor:',
      'hi' => 'Hello {n},', 'body_ok' => 'your table at Dvor is confirmed:', 'body_rec' => 'we have received your booking at Dvor:', 'pending' => 'We will confirm the dinner by email the day before.',
      'body_moved' => 'we have moved your booking:', 'body_canc' => 'your booking has been cancelled:',
      'add' => 'Add it to your calendar', 'ics' => 'Or open the attached file (Apple, Outlook and other calendars).', 'where' => 'Find us at Via Castello 5, San Floriano del Collio (GO), Italy.',
      'change' => 'To change or cancel: tel. +39 0481 090740, WhatsApp +39 392 388 3900.', 'bye' => 'See you soon!', 'at' => 'at', 'tast' => 'Tasting menu', 'carta' => 'À la carte', 'disc' => '{p}% off your bill'],
    'de' => ['people' => 'Personen', 'kidw' => ['Erwachsener', 'Erwachsene', 'Kind', 'Kinder', '6–11 Jahre'], 'loc' => 'de_DE', 'ok' => 'Reservierung bestätigt', 'rec' => 'Reservierung erhalten', 'mod' => 'Reservierung geändert', 'body_mod' => 'wir haben Ihre Reservierung aktualisiert:', 'manage' => 'Ändern oder stornieren', 'moved' => 'Reservierung verschoben', 'canc' => 'Reservierung storniert',
      'rem' => 'Erinnerung', 'body_rem' => 'wir erinnern Sie an Ihre Reservierung im Dvor:',
      'hi' => 'Hallo {n},', 'body_ok' => 'Ihr Tisch im Dvor ist bestätigt:', 'body_rec' => 'wir haben Ihre Reservierung im Dvor erhalten:', 'pending' => 'Das Abendessen bestätigen wir am Vortag per E-Mail.',
      'body_moved' => 'wir haben Ihre Reservierung verschoben:', 'body_canc' => 'Ihre Reservierung wurde storniert:',
      'add' => 'Zum Kalender hinzufügen', 'ics' => 'Oder öffnen Sie die angehängte Datei (Apple, Outlook und andere Kalender).', 'where' => 'Sie finden uns in der Via Castello 5, San Floriano del Collio (GO), Italien.',
      'change' => 'Änderungen oder Stornierung: Tel. +39 0481 090740, WhatsApp +39 392 388 3900.', 'bye' => 'Bis bald!', 'at' => 'um', 'tast' => 'Degustationsmenü', 'carta' => 'À la carte', 'disc' => '{p}% Rabatt auf die Rechnung'],
    'sl' => ['people' => 'oseb', 'kidw' => ['', 'odrasli', '', 'otroci', '6–11 let'], 'loc' => 'sl_SI', 'ok' => 'Rezervacija potrjena', 'rec' => 'Rezervacija prejeta', 'mod' => 'Rezervacija spremenjena', 'body_mod' => 'vašo rezervacijo smo posodobili:', 'manage' => 'Spremeni ali prekliči', 'moved' => 'Rezervacija prestavljena', 'canc' => 'Rezervacija preklicana',
      'rem' => 'Opomnik', 'body_rem' => 'spominjamo vas na vašo rezervacijo v Dvoru:',
      'hi' => 'Pozdravljeni {n},', 'body_ok' => 'vaša miza v Dvoru je potrjena:', 'body_rec' => 'prejeli smo vašo rezervacijo v Dvoru:', 'pending' => 'Večerjo vam potrdimo po e-pošti dan prej.',
      'body_moved' => 'vašo rezervacijo smo prestavili:', 'body_canc' => 'vaša rezervacija je preklicana:',
      'add' => 'Dodajte v koledar', 'ics' => 'Ali odprite priloženo datoteko (Apple, Outlook in drugi koledarji).', 'where' => 'Najdete nas na Via Castello 5, San Floriano del Collio (GO), Italija.',
      'change' => 'Za spremembe ali odpoved: tel. +39 0481 090740, WhatsApp +39 392 388 3900.', 'bye' => 'Se vidimo!', 'at' => 'ob', 'tast' => 'Degustacijski meni', 'carta' => 'À la carte', 'disc' => '{p}% popusta na račun'],
    'nl' => ['people' => 'personen', 'kidw' => ['volwassene', 'volwassenen', 'kind', 'kinderen', '6–11 jaar'], 'loc' => 'nl_NL', 'ok' => 'Reservering bevestigd', 'rec' => 'Reservering ontvangen', 'mod' => 'Reservering gewijzigd', 'body_mod' => 'we hebben je reservering bijgewerkt:', 'manage' => 'Wijzigen of annuleren', 'moved' => 'Reservering verplaatst', 'canc' => 'Reservering geannuleerd',
      'rem' => 'Herinnering', 'body_rem' => 'een herinnering aan je reservering bij Dvor:',
      'hi' => 'Hallo {n},', 'body_ok' => 'je tafel bij Dvor is bevestigd:', 'body_rec' => 'we hebben je reservering bij Dvor ontvangen:', 'pending' => 'We bevestigen het diner de dag ervoor per e-mail.',
      'body_moved' => 'we hebben je reservering verplaatst:', 'body_canc' => 'je reservering is geannuleerd:',
      'add' => 'Zet het in je agenda', 'ics' => 'Of open het bijgevoegde bestand (Apple, Outlook en andere agenda\'s).', 'where' => 'Je vindt ons op Via Castello 5, San Floriano del Collio (GO), Italië.',
      'change' => 'Wijzigen of annuleren: tel. +39 0481 090740, WhatsApp +39 392 388 3900.', 'bye' => 'Tot snel!', 'at' => 'om', 'tast' => 'Proeverijmenu', 'carta' => 'À la carte', 'disc' => '{p}% korting op de rekening'],
  ];
  return $T[$b['lang'] ?? 'it'] ?? $T['it'];
}
function dayLabel(array $b): string {
  $t = L($b);
  if (class_exists('IntlDateFormatter')) {
    $f = new IntlDateFormatter($t['loc'], IntlDateFormatter::FULL, IntlDateFormatter::NONE, date_default_timezone_get(), null, 'EEEE d MMMM y');
    return $f->format(new DateTime($b['date']));
  }
  return (new DateTime($b['date']))->format('d/m/Y');
}
function LX(array $b): array {
  static $X = [
    'it' => ['site' => 'Scopri menù, vini ed eventi', 'tip' => 'Se puoi, arriva qualche minuto prima: il panorama sul Collio dal nostro giardino merita una sosta.',
      'occasion' => 'Festeggi qualcosa? Rispondi a questa email e prepariamo una piccola sorpresa per la tua tavola.',
      'diet' => 'Allergie o esigenze particolari? Scrivici in risposta, la cucina si organizza per tempo.',
      'events' => 'Serate a tema, San Martino, il pranzo di Natale: scopri i prossimi eventi sul nostro sito.',
      'thanks' => 'Grazie per averci scelto. Non vediamo l\'ora di accoglierti da Dvor.',
      'canc_more' => 'Ci dispiace non vederti questa volta. La tua tavola ti aspetta quando vuoi: prenota di nuovo in un minuto.',
      'book_again' => 'Prenota di nuovo', 'footer' => 'Cucina di confine e friulana nel cuore del Collio'],
    'en' => ['site' => 'Explore our menu, wines and events', 'tip' => 'If you can, arrive a few minutes early: the view over the Collio from our garden is worth a pause.',
      'occasion' => 'Celebrating something? Reply to this email and we will prepare a little surprise for your table.',
      'diet' => 'Allergies or special requests? Reply to this email so the kitchen can plan ahead.',
      'events' => 'Themed evenings, St Martin\'s feast, Christmas lunch: see our upcoming events on our website.',
      'thanks' => 'Thank you for choosing us. We look forward to welcoming you at Dvor.',
      'canc_more' => 'We are sorry not to see you this time. Your table is waiting whenever you like: book again in a minute.',
      'book_again' => 'Book again', 'footer' => 'Border and Friulian cuisine in the heart of the Collio'],
    'de' => ['site' => 'Speisekarte, Weine und Veranstaltungen entdecken', 'tip' => 'Wenn möglich, kommen Sie ein paar Minuten früher: der Blick über den Collio aus unserem Garten lohnt sich.',
      'occasion' => 'Gibt es etwas zu feiern? Antworten Sie auf diese E-Mail und wir bereiten eine kleine Überraschung vor.',
      'diet' => 'Allergien oder besondere Wünsche? Antworten Sie auf diese E-Mail, damit sich die Küche vorbereiten kann.',
      'events' => 'Themenabende, Martinsfest, Weihnachtsessen: entdecken Sie unsere nächsten Veranstaltungen auf unserer Website.',
      'thanks' => 'Danke, dass Sie uns gewählt haben. Wir freuen uns auf Ihren Besuch im Dvor.',
      'canc_more' => 'Schade, dass es diesmal nicht klappt. Ihr Tisch wartet, wann immer Sie möchten: in einer Minute neu reservieren.',
      'book_again' => 'Erneut reservieren', 'footer' => 'Grenz- und friaulische Küche im Herzen des Collio'],
    'sl' => ['site' => 'Odkrijte jedilnik, vina in dogodke', 'tip' => 'Če lahko, pridite nekaj minut prej: razgled na Brda z našega vrta je vreden postanka.',
      'occasion' => 'Kaj praznujete? Odgovorite na to sporočilo in pripravili bomo majhno presenečenje.',
      'diet' => 'Alergije ali posebne želje? Odgovorite na to sporočilo, da se kuhinja pravočasno pripravi.',
      'events' => 'Tematski večeri, martinovanje, božično kosilo: oglejte si prihajajoče dogodke na naši spletni strani.',
      'thanks' => 'Hvala, da ste nas izbrali. Veselimo se vašega obiska v Dvoru.',
      'canc_more' => 'Škoda, da se tokrat ne vidimo. Vaša miza vas čaka, kadar želite: ponovno rezervirajte v minuti.',
      'book_again' => 'Ponovno rezerviraj', 'footer' => 'Obmejna in furlanska kuhinja v srcu Brd'],
    'nl' => ['site' => 'Ontdek ons menu, wijnen en evenementen', 'tip' => 'Kom als het kan een paar minuten eerder: het uitzicht over de Collio vanuit onze tuin is de moeite waard.',
      'occasion' => 'Iets te vieren? Beantwoord deze e-mail en we bereiden een kleine verrassing voor.',
      'diet' => 'Allergieën of speciale wensen? Beantwoord deze e-mail zodat de keuken zich kan voorbereiden.',
      'events' => 'Themaavonden, Sint-Maarten, kerstlunch: bekijk onze komende evenementen op onze website.',
      'thanks' => 'Bedankt dat je voor ons kiest. We kijken ernaar uit je bij Dvor te verwelkomen.',
      'canc_more' => 'Jammer dat we je deze keer niet zien. Je tafel wacht wanneer je wilt: reserveer opnieuw in een minuut.',
      'book_again' => 'Opnieuw reserveren', 'footer' => 'Grens- en Friulische keuken in het hart van de Collio'],
  ];
  return $X[$b['lang'] ?? 'it'] ?? $X['it'];
}
/* kind: ok | rec | moved | canc | rem (reminder a few hours before, without calendar) */
function guestMail(array $b, array $C, string $kind): array {
  $t = L($b); $x = LX($b); $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
  $site = rtrim($C['site_url'] ?? 'https://www.osteriadvor.com', '/');
  $bookUrl = $C['booking_url'] ?? '';
  $day = dayLabel($b); $when = "$day {$t['at']} {$b['time']}";
  $lines = [partyText($b)];
  if (!empty($b['menuTasting'])) $lines[] = $t['tast'] . ': ' . (int)$b['menuTasting'];
  if (!empty($b['menuCarta'])) $lines[] = $t['carta'] . ': ' . (int)$b['menuCarta'];
  if (!empty($b['discount']) && $kind !== 'canc') $lines[] = str_replace('{p}', (string)(int)$b['discount'], $t['disc']);
  if (!empty($b['eventTitle'])) $lines[] = '✦ ' . $b['eventTitle'];
  $intro = $t['body_' . $kind] ?? $t['body_ok'];
  $hi = str_replace('{n}', $b['name'] ?? '', $t['hi']);
  $subject = $t[$kind] . ' · Osteria Dvor · ' . $day . ' ' . $b['time'];
  $l = calLinks($b, $C);
  $care = $kind === 'canc' ? [$x['canc_more']] : ($kind === 'rem' ? [$x['tip'], $x['diet']] : [$x['tip'], $x['occasion'], $x['diet']]); // no promo (events) in transactional mail: Gmail files it under Promotions
  $cal = $kind !== 'canc' && $kind !== 'rem';
  $manage = $kind !== 'canc' ? manageUrl($b, $C) : '';

  /* plain text */
  $txt = "$hi\n\n$intro\n\n$when\n" . implode("\n", $lines) . "\n";
  if ($kind === 'rec') $txt .= "\n" . $t['pending'] . "\n";
  if ($cal) $txt .= "\n{$t['add']}:\nGoogle Calendar: {$l['google']}\nOutlook: {$l['outlook']}\n{$t['ics']}\n";
  $txt .= "\n" . implode("\n", $care) . "\n";
  if ($kind === 'canc' && $bookUrl) $txt .= "{$x['book_again']}: $bookUrl\n";
  if ($manage) $txt .= "\n{$t['manage']}: $manage\n";
  $txt .= "\n{$t['where']}\n{$t['change']}\n\n" . ($kind === 'canc' ? $t['bye'] : $x['thanks']) . "\nOsteria Enoteca Dvor\n";

  /* html: tables and inline styles, readable in Gmail, Outlook, Apple Mail */
  $wine = '#7a1f2b'; $ink = '#2b211a'; $muted = '#6a5645'; $cream = '#f6efe4'; $paper = '#fffaf2'; $line = '#e5d8c4';
  $btn = fn($href, $label, $solid = false) => '<a href="' . $h($href) . '" style="display:inline-block;margin:4px 6px 4px 0;padding:11px 18px;border:1px solid ' . $wine . ';border-radius:6px;background:' . ($solid ? $wine : 'transparent') . ';color:' . ($solid ? '#ffffff' : $wine) . ';text-decoration:none;font-family:Helvetica,Arial,sans-serif;font-size:14px">' . $h($label) . '</a>';
  $logo = !empty($C['_logo_cid']) ? '<img src="cid:' . $C['_logo_cid'] . '" width="220" alt="DVOR" style="display:block;margin:0 auto;width:220px;max-width:70%;height:auto;border:0">' : '<div style="font-size:30px;letter-spacing:.2em;text-align:center">DVOR</div>';
  $html = '<!doctype html><html lang="' . $h($b['lang'] ?? 'it') . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="color-scheme" content="light only"><title>' . $h($subject) . '</title></head>'
    . '<body style="margin:0;padding:0;background:' . $cream . '">'
    . '<div style="display:none;max-height:0;overflow:hidden">' . $h($when . ' · ' . $lines[0]) . '</div>'
    . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:' . $cream . '"><tr><td align="center" style="padding:28px 12px">'
    . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:580px;background:' . $paper . ';border:1px solid ' . $line . ';border-top:4px solid ' . $wine . ';border-radius:8px;font-family:Georgia,\'Times New Roman\',serif;color:' . $ink . '">'
    . '<tr><td style="padding:30px 28px 8px">' . $logo
    . '<div style="text-align:center;font-family:Helvetica,Arial,sans-serif;font-size:11px;letter-spacing:.22em;text-transform:uppercase;color:' . $muted . ';margin-top:10px">Osteria Enoteca · San Floriano del Collio</div></td></tr>'
    . '<tr><td style="padding:18px 28px 0"><h1 style="margin:0 0 14px;font-weight:normal;font-size:26px;line-height:1.25;color:' . ($kind === 'canc' ? $muted : $wine) . '">' . $h($t[$kind]) . '</h1>'
    . '<p style="margin:0 0 6px;font-size:16px;line-height:1.55">' . $h($hi) . '</p><p style="margin:0;font-size:16px;line-height:1.55">' . $h($intro) . '</p></td></tr>'
    . '<tr><td style="padding:18px 28px"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#ffffff;border:1px solid ' . $line . ';border-left:4px solid ' . $wine . ';border-radius:6px"><tr><td style="padding:16px 18px">'
    . '<div style="font-size:21px;line-height:1.3;' . ($kind === 'canc' ? 'text-decoration:line-through;color:' . $muted : '') . '">' . $h($when) . '</div>'
    . '<div style="margin-top:6px;font-family:Helvetica,Arial,sans-serif;font-size:14px;line-height:1.6;color:' . $muted . '">' . implode('<br>', array_map($h, $lines)) . '</div>'
    . '</td></tr></table>'
    . ($kind === 'rec' ? '<p style="margin:12px 0 0;font-size:15px;line-height:1.5">' . $h($t['pending']) . '</p>' : '')
    . '</td></tr>'
    . ($cal ? '<tr><td style="padding:0 28px 6px"><div style="font-family:Helvetica,Arial,sans-serif;font-size:12px;letter-spacing:.14em;text-transform:uppercase;color:' . $muted . ';margin-bottom:6px">' . $h($t['add']) . '</div>'
      . $btn($l['google'], 'Google Calendar') . $btn($l['outlook'], 'Outlook')
      . '<p style="margin:6px 0 0;font-family:Helvetica,Arial,sans-serif;font-size:12px;color:' . $muted . '">' . $h($t['ics']) . '</p></td></tr>' : '')
    . ($manage ? '<tr><td style="padding:10px 28px 0">' . $btn($manage, '✎ ' . $t['manage']) . '</td></tr>' : '')
    . '<tr><td style="padding:18px 28px 4px"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-top:1px solid ' . $line . '"><tr><td style="padding-top:16px">'
    . implode('', array_map(fn($p) => '<p style="margin:0 0 10px;font-size:15px;line-height:1.55">' . $h($p) . '</p>', $care))
    . '</td></tr></table></td></tr>'
    . ($kind === 'canc' && $bookUrl ? '<tr><td style="padding:6px 28px 24px">' . $btn($bookUrl, $x['book_again'], true) . '</td></tr>' : '<tr><td style="height:12px;font-size:0;line-height:0">&nbsp;</td></tr>')
    . '<tr><td style="padding:0 28px 26px"><p style="margin:0;font-size:16px;line-height:1.55">' . $h($kind === 'canc' ? $t['bye'] : $x['thanks']) . '</p><p style="margin:6px 0 0;font-size:16px;color:' . $wine . '">Osteria Enoteca Dvor</p></td></tr>'
    . '</table>'
    . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:580px"><tr><td style="padding:16px 12px;text-align:center;font-family:Helvetica,Arial,sans-serif;font-size:12px;line-height:1.7;color:' . $muted . '">'
    . $h($x['footer']) . '<br>Via Castello 5, 34070 San Floriano del Collio (GO)<br>'
    . '<a href="tel:+390481090740" style="color:' . $muted . '">+39 0481 090740</a> · <a href="https://wa.me/393923883900" style="color:' . $muted . '">WhatsApp +39 392 388 3900</a><br>'
    . '<a href="' . $h($site) . '" style="color:' . $wine . '">' . $h(preg_replace('#^https?://#', '', $site)) . '</a>'
    . '</td></tr></table>'
    . '</td></tr></table></body></html>';
  $ics = $kind === 'rem' ? '' : icsFor($b, $C, $kind === 'canc' ? 'CANCEL' : 'PUBLISH', $kind === 'canc', $kind === 'rec');
  return ['subject' => $subject, 'text' => $txt, 'html' => $html, 'ics' => $ics, 'logo' => !empty($C['_logo_cid'])];
}
/* sender address: campaigns pass fromEmail (config camp_from), so marketing does not share the address of the booking confirmations */
function mailFrom(array $C, array $m): string { $f = trim((string)($m['fromEmail'] ?? '')); return filter_var($f, FILTER_VALIDATE_EMAIL) ? $f : (string)$C['mail_from']; }
function encHeader(string $s): string { return preg_match('/[^\x20-\x7E]/', $s) ? '=?UTF-8?B?' . base64_encode($s) . '?=' : $s; }
function buildMime(array $C, string $to, array $m): array {
  $b1 = 'b1_' . bin2hex(random_bytes(8)); $b2 = 'b2_' . bin2hex(random_bytes(8)); $b3 = 'b3_' . bin2hex(random_bytes(8));
  $from = mailFrom($C, $m);
  $headers = [
    'From: ' . encHeader((string)($m['fromName'] ?? $C['mail_from_name'])) . ' <' . $from . '>',
    'Reply-To: ' . ($C['reply_to'] ?: $C['mail_from']),
    'MIME-Version: 1.0',
    'Date: ' . date('r'),
    'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . (explode('@', $from)[1] ?? 'localhost') . '>',
  ];
  foreach ((array)($m['headers'] ?? []) as $x) $headers[] = $x; // campaigns: List-Unsubscribe
  $logoFile = __DIR__ . '/email-logo.png';
  $withLogo = !empty($m['logo']) && is_file($logoFile);
  $body = '';
  if (!empty($m['ics'])) {
    $headers[] = "Content-Type: multipart/mixed; boundary=\"$b1\"";
    $body .= "--$b1\r\nContent-Type: multipart/alternative; boundary=\"$b2\"\r\n\r\n";
  } else {
    $headers[] = "Content-Type: multipart/alternative; boundary=\"$b2\"";
  }
  $body .= "--$b2\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($m['text'])) . "\r\n";
  if (!empty($m['html'])) {
    $htmlPart = "Content-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($m['html'])) . "\r\n";
    if ($withLogo) {
      $body .= "--$b2\r\nContent-Type: multipart/related; boundary=\"$b3\"\r\n\r\n"
        . "--$b3\r\n$htmlPart"
        . "--$b3\r\nContent-Type: image/png; name=\"dvor-logo.png\"\r\nContent-ID: <" . $C['_logo_cid'] . ">\r\nContent-Disposition: inline; filename=\"dvor-logo.png\"\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode((string)file_get_contents($logoFile))) . "\r\n"
        . "--$b3--\r\n";
    } else {
      $body .= "--$b2\r\n$htmlPart";
    }
  }
  $body .= "--$b2--\r\n";
  if (!empty($m['ics'])) {
    $body .= "--$b1\r\nContent-Type: text/calendar; charset=UTF-8; method=" . (str_contains($m['ics'], 'METHOD:CANCEL') ? 'CANCEL' : 'PUBLISH') . "; name=\"dvor.ics\"\r\nContent-Disposition: attachment; filename=\"dvor.ics\"\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($m['ics'])) . "\r\n--$b1--\r\n";
  }
  return [$headers, $body];
}
function smtpSend(array $C, string $to, string $subject, array $headers, string $body, string $from = ''): void {
  $from = $from ?: (string)$C['mail_from'];
  $host = $C['smtp_host']; $port = (int)$C['smtp_port']; $secure = $C['smtp_secure'];
  $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
  $s = @stream_socket_client(($secure === 'ssl' ? 'ssl://' : 'tcp://') . "$host:$port", $en, $es, 20, STREAM_CLIENT_CONNECT, $ctx);
  if (!$s) throw new RuntimeException("SMTP connessione fallita a $host:$port ($en $es)");
  stream_set_timeout($s, 20);
  $read = function () use ($s) { $r = ''; while (($l = fgets($s, 1024)) !== false) { $r .= $l; if (strlen($l) < 4 || $l[3] === ' ') break; } return $r; };
  $cmd = function (string $c, array $okCodes) use ($s, $read) { if ($c !== '') fwrite($s, $c . "\r\n"); $r = $read(); if (!in_array((int)substr($r, 0, 3), $okCodes, true)) throw new RuntimeException('SMTP: ' . trim($r)); return $r; };
  $cmd('', [220]);
  $ehloHost = explode('@', $C['mail_from'])[1] ?? 'localhost';
  $cmd("EHLO $ehloHost", [250]);
  if ($secure === 'tls') {
    $cmd('STARTTLS', [220]);
    if (!stream_socket_enable_crypto($s, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) throw new RuntimeException('SMTP: STARTTLS fallito');
    $cmd("EHLO $ehloHost", [250]);
  }
  if ($C['smtp_user'] !== '') {
    $cmd('AUTH LOGIN', [334]); $cmd(base64_encode($C['smtp_user']), [334]); $cmd(base64_encode($C['smtp_pass']), [235]);
  }
  $cmd('MAIL FROM:<' . $from . '>', [250]);
  $cmd('RCPT TO:<' . $to . '>', [250, 251]);
  $cmd('DATA', [354]);
  $msg = implode("\r\n", array_merge(['To: <' . $to . '>', 'Subject: ' . encHeader($subject)], $headers)) . "\r\n\r\n" . $body;
  $msg = preg_replace('/^\./m', '..', str_replace(["\r\n", "\n"], ["\n", "\r\n"], $msg));
  $cmd($msg . "\r\n.", [250]);
  $cmd('QUIT', [221, 250]);
  fclose($s);
}
function sendMail(array $C, string $to, array $m): void {
  if (!filter_var($to, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Email non valida');
  [$headers, $body] = buildMime($C, $to, $m);
  if (($C['mail_method'] ?? 'smtp') === 'mail') {
    if (!mail($to, encHeader($m['subject']), $body, implode("\r\n", $headers), '-f' . mailFrom($C, $m))) throw new RuntimeException('mail() fallita');
  } else {
    smtpSend($C, $to, $m['subject'], $headers, $body, mailFrom($C, $m));
  }
}
function logMail(string $line): void { @file_put_contents(dataDir() . '/mail.log', date('c') . ' ' . $line . "\n", FILE_APPEND); }
/* a guest marked no-show before, matched by phone (last 9 digits) or email */
function blacklisted(array $b): ?array {
  $p = preg_replace('/\D/', '', (string)($b['phone'] ?? '')); $p = strlen($p) >= 6 ? substr($p, -9) : '';
  $e = strtolower(trim((string)($b['email'] ?? '')));
  if ($p === '' && $e === '') return null;
  foreach (load('blacklist') as $x) {
    $xp = preg_replace('/\D/', '', (string)($x['phone'] ?? '')); $xp = strlen($xp) >= 6 ? substr($xp, -9) : '';
    if (($p !== '' && $xp === $p) || ($e !== '' && strtolower(trim((string)($x['email'] ?? ''))) === $e)) return $x;
  }
  return null;
}
function notifyStaff(array $C, array $b, string $what): void {
  if (empty($C['notify_to'])) return;
  $bl = blacklisted($b);
  if ($bl) $what = '⚠ LISTA NERA (' . (int)($bl['count'] ?? 1) . ' no show) · ' . $what;
  $k = kidsFor($b['kids'] ?? 0, (int)$b['party']);
  $txt = "$what\n\n{$b['date']} {$b['time']} · {$b['party']} persone" . ($k ? ' (' . ((int)$b['party'] - $k) . ' adulti + ' . $k . ' bambini 6–11)' : '') . "\n{$b['name']} · {$b['phone']} · {$b['email']}\n"
    . 'Menù: carta ' . (int)($b['menuCarta'] ?? 0) . ', degustazione ' . (int)($b['menuTasting'] ?? 0) . "\n"
    . (!empty($b['notes']) ? "Note: {$b['notes']}\n" : '') . (!empty($b['discount']) ? "Sconto {$b['discount']}%\n" : '') . (!empty($b['eventTitle']) ? "Evento: {$b['eventTitle']}\n" : '');
  foreach (array_filter(array_map('trim', explode(',', (string)$C['notify_to']))) as $to) {
    try { sendMail($C, $to, ['subject' => "$what · {$b['date']} {$b['time']} · {$b['party']} pers." . ($k ? " ($k bamb.)" : '') . " · {$b['name']}", 'text' => $txt]); logMail("staff ok $what {$b['id']} $to"); }
    catch (Throwable $e) { logMail("staff ERR {$b['id']} $to " . $e->getMessage()); }
  }
}
function mailGuest(array $C, array &$b, string $kind): bool {
  if (empty($b['email']) || ($b['source'] ?? '') === 'test' || !empty($b['example'])) return false;
  try { sendMail($C, $b['email'], guestMail($b, $C, $kind)); $b['emailSentAt'] = date('c'); $b['emailKind'] = $kind; unset($b['emailError']); logMail("guest ok $kind {$b['id']}"); return true; }
  catch (Throwable $e) { $b['emailError'] = $e->getMessage(); logMail("guest ERR $kind {$b['id']} " . $e->getMessage()); return false; }
}

/* ---------- reminder: one email a few hours before the table (settings: reminderHours, 0 = off), run by strumenti/promemoria.php from cron ---------- */
function sendReminders(array $C): array {
  $hours = (float)(settingsMain()['reminderHours'] ?? 4); $sent = []; $now = time();
  if ($hours <= 0) return $sent;
  $today = date('Y-m-d'); $until = date('Y-m-d', $now + (int)ceil($hours * 3600) + 86400);
  $over = load('overrides');
  foreach (load('bookings', [['date', '>=', $today], ['date', '<=', $until]]) as $id => $b) {
    if (($b['status'] ?? '') === 'cancelled' || ($b['reminderFor'] ?? '') === ($b['date'] ?? '') . ' ' . ($b['time'] ?? '') || !empty($b['arrival']) || empty($b['email'])) continue;
    if (($b['source'] ?? '') === 'test' || !empty($b['example'])) continue;
    $start = strtotime(($b['date'] ?? '') . ' ' . ($b['time'] ?? '')); if (!$start) continue;
    $from = $start - (int)round($hours * 3600);
    if ($now < $from || $now >= $start) continue;
    $made = strtotime((string)($b['movedAt'] ?? $b['createdAt'] ?? '')); if ($made && $made > $from) continue; // booked or moved within the window: the confirmation is enough
    if (!empty($b['pending']) && ($b['emailKind'] ?? '') !== 'ok' && (($over[$b['date']]['state'] ?? '') !== 'open')) continue; // dinner not confirmed yet
    $b['id'] = $id; $for = $b['date'] . ' ' . $b['time']; // a booking moved to another day gets a new reminder
    try { sendMail($C, $b['email'], guestMail($b, $C, 'rem')); patchDoc('bookings', $id, ['reminderSentAt' => date('c'), 'reminderFor' => $for], ['reminderError', 'reminderTries']); logMail("guest ok rem $id"); $sent[] = "$id {$b['date']} {$b['time']}"; }
    catch (Throwable $e) { // retried at the next runs, at most 3 tries
      $tries = (int)($b['reminderTries'] ?? 0) + 1;
      patchDoc('bookings', $id, ['reminderTries' => $tries, 'reminderError' => $e->getMessage()] + ($tries >= 3 ? ['reminderFor' => $for] : []));
      logMail("guest ERR rem $id " . $e->getMessage());
    }
  }
  return $sent;
}

/* ---------- validation ---------- */
function cleanBooking(array $x, bool $staff = false): array {
  $s = fn($v, $n = 200) => mb_substr(trim((string)$v), 0, $n);
  $b = [
    'date' => $s($x['date'] ?? '', 10), 'time' => $s($x['time'] ?? '', 5), 'party' => (int)($x['party'] ?? 0),
    'name' => $s($x['name'] ?? '', 120), 'phone' => $s($x['phone'] ?? '', 40), 'email' => $s($x['email'] ?? '', 160),
    'eventTitle' => $s($x['eventTitle'] ?? '', 200), 'menuCarta' => max(0, (int)($x['menuCarta'] ?? 0)), 'menuTasting' => max(0, (int)($x['menuTasting'] ?? 0)),
    'discount' => max(0, min(50, (int)($x['discount'] ?? 0))), 'notes' => $s($x['notes'] ?? '', 1000), 'lang' => preg_match('/^[a-z]{2}$/', (string)($x['lang'] ?? '')) ? $x['lang'] : 'it',
    'status' => 'active', 'offer' => $s($x['offer'] ?? '', 300), 'insight' => $s($x['insight'] ?? '', 500),
    'createdAt' => date('c'), 'source' => in_array($x['source'] ?? '', $staff ? ['assistant', 'form', 'phone', 'whatsapp', 'walkin'] : ['assistant', 'form'], true) ? $x['source'] : 'form',
    'pending' => !empty($x['pending']),
  ];
  $b['kids'] = kidsFor($x['kids'] ?? 0, $b['party']);
  if (isset($x['marketing'])) $b['marketing'] = !empty($x['marketing']); // guest form: the marketing consent box; staff form: only when ticked
  if (is_array($x['utm'] ?? null)) { // campaign that brought the guest to the page (utm_*, gclid, fbclid)
    $u = [];
    foreach (['source', 'medium', 'campaign', 'content', 'term', 'gclid', 'fbclid', 'ref'] as $k) if (is_scalar($x['utm'][$k] ?? null) && trim((string)$x['utm'][$k]) !== '') $u[$k] = $s($x['utm'][$k], 200);
    if ($u) $b['utm'] = $u;
  }
  if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $b['date']) || !preg_match('/^\d{2}:\d{2}$/', $b['time'])) fail('bad_request', 'Data o ora non valida');
  if ($b['party'] < 1 || $b['party'] > 74) fail('bad_request', 'Numero di persone non valido');
  if (in_array($b['source'], ['phone', 'whatsapp', 'walkin'], true)) { // taken by the staff: only the name is required
    if ($b['name'] === '') fail('bad_request', 'Il nome è obbligatorio');
    if ($b['email'] !== '' && !filter_var($b['email'], FILTER_VALIDATE_EMAIL)) fail('bad_request', 'Email non valida');
    return $b;
  }
  if (($b['name'] === '' || $b['phone'] === '' || !filter_var($b['email'], FILTER_VALIDATE_EMAIL))) fail('bad_request', 'Nome, telefono ed email sono obbligatori');
  return $b;
}

/* what a guest may change on their own booking: cancel or take back, move, people, menus, notes. Returns null when something is not valid */
function guestEdit(array $d, array $old): ?array {
  if (isset($d['status']) && !in_array($d['status'], ['active', 'cancelled'], true)) return null;
  if (array_key_exists('date', $d) && !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$d['date'])) return null;
  if (array_key_exists('time', $d) && !preg_match('/^\d{2}:\d{2}$/', (string)$d['time'])) return null;
  if (array_key_exists('party', $d)) { $d['party'] = (int)$d['party']; if ($d['party'] < 1 || ($d['party'] > GUEST_MAX_PARTY && $d['party'] > (int)($old['party'] ?? 0))) return null; }
  $p = (int)($d['party'] ?? $old['party'] ?? 0);
  if (array_key_exists('kids', $d) || array_key_exists('party', $d)) $d['kids'] = kidsFor($d['kids'] ?? $old['kids'] ?? 0, $p); // fewer people: never more children than seats
  foreach (['menuCarta', 'menuTasting'] as $k) if (array_key_exists($k, $d)) $d[$k] = max(0, min($p, (int)$d[$k]));
  if (array_key_exists('notes', $d)) $d['notes'] = mb_substr(trim((string)$d['notes']), 0, 1000);
  if (array_key_exists('pending', $d)) $d['pending'] = !empty($d['pending']);
  foreach (['cancelledAt', 'movedAt', 'editedAt'] as $k) if (array_key_exists($k, $d)) $d[$k] = date('c');
  if (array_key_exists('retained', $d)) $d['retained'] = !empty($d['retained']);
  return $d;
}
/* staff edits: free, but date, time and people must stay readable for the seat count */
function staffEditOk(array $d): bool {
  if (array_key_exists('date', $d) && !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$d['date'])) return false;
  if (array_key_exists('time', $d) && !preg_match('/^\d{2}:\d{2}$/', (string)$d['time'])) return false;
  if (array_key_exists('party', $d) && ((int)$d['party'] < 1 || (int)$d['party'] > 200)) return false;
  if (array_key_exists('kids', $d) && ((int)$d['kids'] < 0 || (int)$d['kids'] >= max(1, (int)($d['party'] ?? 200)))) return false;
  if (!empty($d['email']) && !filter_var($d['email'], FILTER_VALIDATE_EMAIL)) return false;
  return true;
}

if (defined('DVOR_NO_REQUEST')) return; // included by a command-line tool (strumenti/promemoria.php)

/* ---------- request ---------- */
$me = staffMe($C); $staff = $me !== null; $cid = clientId();

if (($_GET['op'] ?? '') === 'upload') {
  if (!$staff) fail('not_granted', 'Solo staff', 403);
  $f = $_FILES['file'] ?? null;
  $limit = ini_get('upload_max_filesize');
  if (!$f) fail('bad_request', "Immagine troppo grande per il server (limite PHP: $limit)", 413); // post_max_size exceeded: PHP drops the whole body
  $err = (int)$f['error'];
  if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) fail('bad_request', "Immagine troppo grande per il server (limite PHP: $limit)", 413);
  if ($err === UPLOAD_ERR_PARTIAL || $err === UPLOAD_ERR_NO_FILE) fail('bad_request', 'Caricamento interrotto, riprova');
  if ($err !== UPLOAD_ERR_OK) fail('server_error', 'Il server non riesce a ricevere file (errore PHP ' . $err . ')', 500);
  if ($f['size'] > 8 * 1024 * 1024) fail('bad_request', 'Immagine troppo grande (max 8 MB)', 413);
  $types = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];
  $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
  if (!isset($types[$mime])) fail('bad_request', 'Formato non supportato (' . $mime . '): usa JPG, PNG, WEBP o GIF');
  $name = bin2hex(random_bytes(12)) . '.' . $types[$mime];
  $dir = __DIR__ . '/uploads';
  if (!is_dir($dir)) @mkdir($dir, 0755, true);
  if (!is_dir($dir) || !is_writable($dir)) fail('server_error', 'La cartella uploads non è scrivibile sul server', 500);
  if (!move_uploaded_file($f['tmp_name'], "$dir/$name")) fail('server_error', 'Immagine non salvata sul server', 500);
  @chmod("$dir/$name", 0644);
  out(['id' => $name, 'url' => 'uploads/' . $name]);
}

$in = json_decode((string)file_get_contents('php://input'), true) ?: [];
$op = $in['op'] ?? ($_GET['op'] ?? '');

switch ($op) {
  case 'info':
    $key = !empty($C['anthropic_api_key']);
    $res = ['ai' => $key && empty(settingsMain()['botOff']), 'aiKey' => $key, 'staff' => $staff];
    if ($staff) { $res['me'] = staffPublic($me); $res['token'] = staffToken($me); } // renewed at every visit: in daily use the session never runs out
    out($res);

  case 'login': {
    usleep(400000);
    rateLimit('login', 20, 600); // the whole staff may share one Wi-Fi address
    $name = staffCleanName((string)($in['username'] ?? '')); $pw = $in['password'] ?? null;
    if ($name === '') $name = 'admin'; // the old login had only the password
    $u = is_string($pw) && preg_match('/^[a-z0-9._-]{2,32}$/', $name) ? staffUser($name) : null;
    $ok = $u && (!empty($u['owner']) ? hash_equals((string)$C['staff_password'], $pw) : password_verify($pw, (string)($u['hash'] ?? '')));
    if (!$ok) fail('denied', 'Nome utente o password errati', 403);
    if (empty($u['owner'])) patchDoc('staffusers', $name, ['lastLogin' => date('c')]);
    out(['token' => staffToken($u), 'me' => staffPublic($u)]);
  }

  /* staff accounts: everyone can change their own password, only an admin manages the accounts */
  case 'staff_password': {
    if (!$staff) fail('not_granted', 'Solo staff', 403);
    if (!empty($me['owner'])) fail('bad_request', "La password del titolare si cambia in config.php (staff_password)");
    $old = $in['old'] ?? null; $new = $in['new'] ?? null;
    if (!is_string($old) || !password_verify($old, (string)($me['hash'] ?? ''))) fail('denied', 'La password attuale non è corretta', 403);
    if (!is_string($new) || mb_strlen($new) < 6) fail('bad_request', 'La nuova password deve avere almeno 6 caratteri');
    $u = tx(function () use ($me, $new) {
      $u = getDoc('staffusers', $me['username'], true); if ($u === null) return null;
      $u['hash'] = password_hash($new, PASSWORD_DEFAULT); $u['ver'] = (int)($u['ver'] ?? 1) + 1;
      putDoc('staffusers', $me['username'], $u); return $u + ['username' => $me['username'], 'role' => 'staff'];
    });
    if ($u === null) fail('not_found', 'Account non trovato', 404);
    out(['ok' => true, 'token' => staffToken($u)]); // this device stays in, the others log in again
  }
  case 'staff_list': {
    if (!$staff || $me['role'] !== 'admin') fail('not_granted', 'Solo un amministratore', 403);
    $list = [staffPublic(staffUser('admin'))];
    foreach (load('staffusers') as $id => $u) if (empty($u['disabled'])) $list[] = staffPublic($u + ['username' => (string)$id, 'role' => 'staff']);
    out(['users' => $list]);
  }
  case 'staff_save': {
    if (!$staff || $me['role'] !== 'admin') fail('not_granted', 'Solo un amministratore', 403);
    $name = staffCleanName((string)($in['username'] ?? ''));
    if (!preg_match('/^[a-z0-9._-]{2,32}$/', $name)) fail('bad_request', 'Nome utente: da 2 a 32 lettere minuscole, numeri, punto, trattino');
    if ($name === 'admin') fail('bad_request', "«admin» è il titolare: la sua password si cambia in config.php");
    $label = mb_substr(trim((string)($in['name'] ?? '')), 0, 60);
    $role = ($in['role'] ?? '') === 'admin' ? 'admin' : 'staff';
    $pw = $in['password'] ?? '';
    if (!is_string($pw) || ($pw !== '' && mb_strlen($pw) < 6)) fail('bad_request', 'La password deve avere almeno 6 caratteri');
    $isNew = !empty($in['create']);
    $res = tx(function () use ($name, $label, $role, $pw, $isNew) {
      $u = getDoc('staffusers', $name, true);
      if ($isNew && $u !== null && empty($u['disabled'])) return 'exists';
      if (!$isNew && ($u === null || !empty($u['disabled']))) return 'missing';
      if ($isNew) { if ($pw === '') return 'nopw'; $u = ['createdAt' => date('c'), 'ver' => (int)($u['ver'] ?? 0) + 1]; }
      $u['name'] = $label !== '' ? $label : $name; $u['role'] = $role;
      if ($pw !== '') { $u['hash'] = password_hash($pw, PASSWORD_DEFAULT); if (!$isNew) $u['ver'] = (int)($u['ver'] ?? 1) + 1; }
      putDoc('staffusers', $name, $u); return 'ok';
    });
    if ($res === 'exists') fail('exists', 'Esiste già un account con questo nome utente', 409);
    if ($res === 'missing') fail('not_found', 'Account non trovato', 404);
    if ($res === 'nopw') fail('bad_request', 'Scegli una password per il nuovo account');
    out(['ok' => true]);
  }
  case 'staff_delete': {
    if (!$staff || $me['role'] !== 'admin') fail('not_granted', 'Solo un amministratore', 403);
    $name = staffCleanName((string)($in['username'] ?? ''));
    if ($name === 'admin' || !preg_match('/^[a-z0-9._-]{2,32}$/', $name)) fail('bad_request', 'Questo account non si può eliminare');
    if ($name === $me['username']) fail('bad_request', 'Non puoi eliminare il tuo stesso account');
    /* the row stays, disabled and with a higher ver, so an old token cannot come back if the name is reused */
    tx(function () use ($name) { $u = getDoc('staffusers', $name, true); if ($u === null) return; putDoc('staffusers', $name, ['disabled' => true, 'ver' => (int)($u['ver'] ?? 1) + 1]); });
    out(['ok' => true]);
  }

  /* push notifications to this staff device (the page sends the browser's subscription; see push.php) */
  case 'push_key': {
    if (!$staff) fail('not_granted', 'Solo staff', 403);
    out(['key' => pushKeys()['pub']]);
  }
  case 'push_sub': {
    if (!$staff) fail('not_granted', 'Solo staff', 403);
    $s = pushValidSub($in['sub'] ?? null); if ($s === null) fail('bad_request', 'Iscrizione alle notifiche non valida');
    $id = pushId($s['endpoint']); $old = getDoc('pushsubs', $id) ?? [];
    $s += ['user' => $me['username'], 'device' => mb_substr(trim((string)($in['device'] ?? '')), 0, 60), 'createdAt' => (string)($old['createdAt'] ?? date('c')), 'seenAt' => date('c'),
      'news' => array_key_exists('news', $in) ? !empty($in['news']) : ($old['news'] ?? true),
      'changes' => array_key_exists('changes', $in) ? !empty($in['changes']) : ($old['changes'] ?? false)];
    putDoc('pushsubs', $id, $s);
    out(['ok' => true, 'news' => $s['news'], 'changes' => $s['changes']]);
  }
  case 'push_unsub': {
    $ep = (string)($in['endpoint'] ?? ''); // also without login: «Esci» forgets this device
    if ($ep !== '') delDoc('pushsubs', pushId($ep));
    out(['ok' => true]);
  }
  case 'push_test': {
    if (!$staff) fail('not_granted', 'Solo staff', 403);
    rateLimit('pushtest', 10, 600);
    $id = pushId((string)($in['endpoint'] ?? '')); $s = getDoc('pushsubs', $id);
    if ($s === null) fail('not_found', 'Questo dispositivo non è iscritto alle notifiche', 404);
    $code = pushSendMany([$id => $s], ['title' => 'Prova riuscita', 'body' => 'Le notifiche delle nuove prenotazioni arrivano su questo dispositivo.', 'tag' => 'prova', 'url' => './#staff'], $C)[$id] ?? 0;
    pushCleanup([$id => $code]);
    if ($code < 200 || $code >= 300) fail('push_failed', ($code ? 'Il servizio di notifiche ha risposto ' . $code : 'Il servizio di notifiche non risponde') . ': disattiva e riattiva le notifiche', 502);
    out(['ok' => true]);
  }

  case 'get': {
    $coll = (string)($in['coll'] ?? ''); checkColl($coll);
    if (in_array($coll, STAFF_ONLY, true) && !$staff) fail('not_granted', 'Solo staff', 403);
    $where = is_array($in['where'] ?? null) ? $in['where'] : [];
    $rows = load($coll, $where); $res = [];
    foreach ($rows as $id => $doc) {
      if (!matches($doc, $where)) continue;
      $res[] = ['id' => (string)$id, 'data' => $coll === 'bookings' ? redact($doc, $staff, $cid, (string)$id) : $doc];
    }
    $lim = (int)($in['limit'] ?? 0); if ($lim > 0) $res = array_slice($res, 0, $lim);
    out(['docs' => $res]);
  }

  case 'getdoc': {
    [$coll, $id] = splitPath((string)($in['path'] ?? ''));
    if (in_array($coll, STAFF_ONLY, true) && !$staff) fail('not_granted', 'Solo staff', 403);
    $doc = getDoc($coll, $id);
    if ($doc === null) out(['exists' => false]);
    out(['exists' => true, 'data' => $coll === 'bookings' ? redact($doc, $staff, $cid, $id) : $doc]);
  }

  case 'add': {
    $coll = (string)($in['coll'] ?? ''); checkColl($coll);
    $data = is_array($in['data'] ?? null) ? $in['data'] : [];
    if ($coll === 'bookings') {
      $b = cleanBooking($data, $staff); $b['createdBy'] = $cid;
      $manual = in_array($b['source'], ['phone', 'whatsapp', 'walkin'], true);
      if (!$manual) rateLimit('book', 12, 3600);
      /* event marked «Sold out» by the staff: no more bookings from the site, the guest joins the waiting list instead */
      if (!$manual && soldOutEvent($b['date'], $b['time'])) fail('sold_out', 'Questo evento è sold out: iscriviti alla lista d\'attesa', 409);
      $id = newId();
      /* guests are checked against the seats inside the transaction; the staff can always add a table by hand */
      $full = tx(function () use ($id, $b, $manual) {
        if (!$manual && seatsLeft($b['date'], $b['time']) < $b['party']) return true;
        putDoc('bookings', $id, $b); return false;
      });
      if ($full) fail('slot_full', 'Questo orario si è appena riempito: scegli un altro orario', 409);
      $b['id'] = $id;
      if (!$manual || (!empty($data['sendMail']) && $b['email'] !== '')) {
        mailGuest($C, $b, $b['pending'] ? 'rec' : 'ok');
        patchDoc('bookings', $id, array_intersect_key($b, array_flip(['emailSentAt', 'emailKind', 'emailError'])));
      }
      if (!$manual) { notifyStaff($C, $b, 'Nuova prenotazione'); pushStaff($C, $b, 'Nuova prenotazione', 'new'); }
      out(['id' => $id, 'key' => manageKey($id)]);
    }
    if (!$staff) fail('not_granted', 'Solo staff', 403);
    $id = newId();
    if ($coll === 'events') $data = eventKeepSlug($id, $data, null);
    putDoc($coll, $id, $data);
    out(['id' => $id]);
  }

  case 'set':
  case 'update': {
    [$coll, $id] = splitPath((string)($in['path'] ?? ''));
    $data = is_array($in['data'] ?? null) ? $in['data'] : [];
    if ($coll !== 'bookings') {
      if (!$staff) fail('not_granted', 'Solo staff', 403);
      tx(function () use ($coll, $id, $data, $op) {
        $old = getDoc($coll, $id, true);
        $doc = $op === 'set' ? $data : array_merge($old ?? [], $data);
        if ($coll === 'events') $doc = eventKeepSlug($id, $doc, $old);
        putDoc($coll, $id, $doc);
      });
      out(['ok' => true]);
    }
    $res = tx(function () use ($id, $data, $staff, $cid, $op) {
      $old = getDoc('bookings', $id, true); if ($old === null) return ['err' => 'not_found'];
      if (!$staff) {
        if (!ownsBooking($old, $id, $cid)) return ['err' => 'not_granted'];
        if (($old['date'] ?? '') < date('Y-m-d') || !empty($old['arrival'])) return ['err' => 'too_late']; // past or already seated
        $data = guestEdit(array_intersect_key($data, array_flip(GUEST_UPDATABLE)), $old);
        if ($data === null) return ['err' => 'bad_request'];
      } elseif (!staffEditOk($data)) return ['err' => 'bad_request'];
      $new = $op === 'set' && $staff ? $data : array_merge($old, $data);
      if (isset($new['kids'])) $new['kids'] = kidsFor($new['kids'], (int)($new['party'] ?? 0)); // checked against the people actually saved
      /* a guest who moves the table, adds people, or takes back a cancelled one, needs free seats at the new time */
      $moved = ($old['date'] ?? '') !== ($new['date'] ?? '') || ($old['time'] ?? '') !== ($new['time'] ?? '');
      $back = ($old['status'] ?? '') === 'cancelled' && ($new['status'] ?? '') !== 'cancelled';
      $more = (int)($new['party'] ?? 0) > (int)($old['party'] ?? 0);
      if (!$staff && ($new['status'] ?? '') !== 'cancelled' && ($moved || $back || $more)) {
        if ($new['date'] < date('Y-m-d') || strtotime($new['date'] . ' ' . $new['time']) < time()) return ['err' => 'bad_request'];
        if (seatsLeft($new['date'], $new['time'], $id) < (int)($new['party'] ?? 0)) return ['err' => 'slot_full'];
        if (soldOutEvent((string)$new['date'], (string)$new['time'])) return ['err' => 'sold_out'];
      }
      putDoc('bookings', $id, $new);
      return ['old' => $old, 'new' => $new];
    });
    if (isset($res['err'])) {
      if ($res['err'] === 'sold_out') fail('sold_out', 'Questo evento è sold out: iscriviti alla lista d\'attesa', 409);
      if ($res['err'] === 'slot_full') fail('slot_full', 'Non ci sono abbastanza posti a quell\'ora: scegli un altro orario', 409);
      if ($res['err'] === 'bad_request') fail('bad_request', 'Dati non validi: controlla data, ora e persone');
      if ($res['err'] === 'too_late') fail('too_late', 'Questa prenotazione non si può più modificare online: chiamaci al +39 0481 090740', 403);
      fail($res['err'], 'Non consentito', $res['err'] === 'not_found' ? 404 : 403);
    }
    $old = $res['old']; $b = $res['new']; $b['id'] = $id; $kind = ''; $what = '';
    $diff = fn(array $keys) => (bool)array_filter($keys, fn($k) => (string)($old[$k] ?? '') !== (string)($b[$k] ?? ''));
    if (($old['status'] ?? '') !== 'cancelled' && ($b['status'] ?? '') === 'cancelled') { $kind = 'canc'; $what = 'Prenotazione annullata'; }
    elseif (($old['status'] ?? '') === 'cancelled' && ($b['status'] ?? '') !== 'cancelled') { $kind = !empty($b['pending']) ? 'rec' : 'ok'; $what = 'Prenotazione riattivata'; }
    elseif (($b['status'] ?? '') !== 'cancelled' && $diff(['date', 'time'])) { $kind = 'moved'; $what = 'Prenotazione spostata'; }
    elseif (($b['status'] ?? '') !== 'cancelled' && $diff(['party', 'kids', 'menuCarta', 'menuTasting', 'name', 'email'])) { $kind = 'mod'; $what = 'Prenotazione modificata'; }
    elseif (!$staff && $diff(['notes'])) $what = 'Note modificate'; // nothing for the guest's email, but the staff should know
    if ($kind === 'canc') waitOnCancel($C, $b); // a place freed up on a sold-out event: the staff gets the waiting list
    if ($what !== '' && !$staff) { notifyStaff($C, $b, $what . ' dal cliente'); pushStaff($C, $b, ucfirst(str_replace('Prenotazione ', '', $what)), 'change'); }
    /* staff edits: the guest is told only when the staff asks for it (box in the edit window) */
    if ($kind !== '' && (!$staff || !array_key_exists('mail', $in) || !empty($in['mail']))) {
      if ($kind !== 'canc') $b['seq'] = (int)($old['seq'] ?? 0) + 1;
      mailGuest($C, $b, $kind);
      patchDoc('bookings', $id, array_intersect_key($b, array_flip(['emailSentAt', 'emailKind', 'emailError', 'seq'])));
    }
    out(['ok' => true]);
  }

  case 'delete': {
    [$coll, $id] = splitPath((string)($in['path'] ?? ''));
    if (!$staff) fail('not_granted', 'Solo staff', 403);
    delDoc($coll, $id);
    out(['ok' => true]);
  }

  /* ---------- sold-out events: waiting list ---------- */
  case 'waitlist_join': waitJoin($C, $in);
  case 'waitlist_notify': {
    if (!$staff) fail('not_granted', 'Solo staff', 403);
    waitNotifyAll($C, $in);
  }

  case 'resend': {
    if (!$staff) fail('not_granted', 'Solo staff', 403);
    $id = (string)($in['id'] ?? ''); $b = preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) ? getDoc('bookings', $id) : null;
    if ($b === null) fail('not_found', 'Prenotazione non trovata', 404);
    $b['id'] = $id;
    $kind = ($b['status'] ?? '') === 'cancelled' ? 'canc' : (!empty($in['confirm']) || empty($b['pending']) ? 'ok' : 'rec');
    $ok = mailGuest($C, $b, $kind);
    patchDoc('bookings', $id, array_intersect_key($b, array_flip(['emailSentAt', 'emailKind', 'emailError'])), isset($b['emailError']) ? [] : ['emailError']);
    if (!$ok) fail('mail_failed', $b['emailError'] ?? 'Invio non riuscito', 502);
    out(['ok' => true]);
  }

  /* ---------- marketing: guest list for retargeting, staff only ---------- */
  case 'leads_list': {
    if (!$staff) fail('not_granted', 'Solo staff', 403);
    $res = [];
    $mail = campLeadMail(db()); // campaign emails per lead: received, opened, clicked
    foreach (db()->query('SELECT id, data FROM leads ORDER BY n DESC')->fetchAll(PDO::FETCH_NUM) as [$id, $data]) { $x = json_decode((string)$data, true); if (is_array($x)) $res[] = ['id' => (string)$id, 'data' => $x, 'mail' => $mail[(string)$id] ?? null]; }
    out(['leads' => $res]);
  }

  case 'leads_import': {
    if (!$staff) fail('not_granted', 'Solo staff', 403);
    $rows = is_array($in['rows'] ?? null) ? array_slice($in['rows'], 0, 500) : [];
    $label = mb_substr(trim((string)($in['label'] ?? '')), 0, 120); $all = !empty($in['consentAll']);
    $n = tx(function (PDO $pdo) use ($rows, $label, $all) {
      $n = ['new' => 0, 'updated' => 0, 'skipped' => 0];
      foreach ($rows as $r) $n[is_array($r) ? leadImport($pdo, $r, $label, $all) : 'skipped']++;
      return $n;
    });
    out($n);
  }

  case 'leads_update': {
    if (!$staff) fail('not_granted', 'Solo staff', 403);
    $id = (string)($in['id'] ?? ''); $f = is_array($in['data'] ?? null) ? $in['data'] : [];
    if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id)) fail('bad_path', 'Lead non valido');
    $ok = tx(function (PDO $pdo) use ($id, $f) {
      $q = $pdo->prepare('SELECT data FROM leads WHERE id = ? FOR UPDATE'); $q->execute([$id]);
      $d = $q->fetchColumn(); if ($d === false) return false;
      $L = json_decode((string)$d, true) ?: [];
      foreach (['name' => 120, 'phone' => 40, 'email' => 160, 'city' => 80, 'notes' => 1000] as $k => $max) if (array_key_exists($k, $f)) $L[$k] = mb_substr(trim((string)$f[$k]), 0, $max);
      if (array_key_exists('name', $f)) unset($L['firstName'], $L['lastName']);
      if (array_key_exists('birthday', $f)) $L['birthday'] = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$f['birthday']) ? (string)$f['birthday'] : '';
      if (is_array($f['tags'] ?? null)) $L['tags'] = array_values(array_unique(array_filter(array_map(fn($t) => mb_substr(trim((string)$t), 0, 40), $f['tags']))));
      if (in_array($f['consent'] ?? null, ['yes', 'no', ''], true) && $f['consent'] !== ($L['consent'] ?? '')) { $L['consent'] = $f['consent']; $L['consentAt'] = date('c'); $L['consentSource'] = 'staff'; }
      leadSave($pdo, $id, $L); return true;
    });
    if (!$ok) fail('not_found', 'Lead non trovato', 404);
    out(['ok' => true]);
  }

  /* consent for many leads at once (the filtered ones on the Contatti page). «Sì» needs the staff to confirm where it was collected;
     whoever unsubscribed from an email stays out unless keepUnsub is false and the staff says they asked again. */
  case 'leads_consent': {
    if (!$staff) fail('not_granted', 'Solo staff', 403);
    $ids = array_values(array_filter(is_array($in['ids'] ?? null) ? array_slice($in['ids'], 0, 20000) : [], fn($x) => is_string($x) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $x)));
    $to = $in['consent'] ?? null; if (!in_array($to, ['yes', 'no', ''], true)) fail('bad_request', 'Consenso non valido');
    $src = mb_substr(trim((string)($in['source'] ?? '')), 0, 160);
    if ($to === 'yes' && ($src === '' || empty($in['confirm']))) fail('bad_request', 'Per il «sì» scrivi dove è stato raccolto il consenso e conferma');
    $who = (string)($me['name'] ?? $me['username'] ?? 'staff');
    $n = tx(function (PDO $pdo) use ($ids, $to, $src, $who) {
      $n = ['changed' => 0, 'same' => 0, 'unsub' => 0, 'missing' => 0];
      $q = $pdo->prepare('SELECT data FROM leads WHERE id = ? FOR UPDATE');
      foreach ($ids as $id) {
        $q->execute([$id]); $d = $q->fetchColumn(); if ($d === false) { $n['missing']++; continue; }
        $L = json_decode((string)$d, true) ?: [];
        if (($L['consent'] ?? '') === $to) { $n['same']++; continue; }
        if ($to === 'yes' && !empty($L['unsubAt'])) { $n['unsub']++; continue; } // unsubscribed from an email: only they can come back
        $L['consent'] = $to; $L['consentAt'] = date('c'); $L['consentSource'] = 'staff, in blocco (' . $who . ')' . ($src !== '' ? ': ' . $src : '');
        leadSave($pdo, $id, $L); $n['changed']++;
      }
      return $n;
    });
    out($n);
  }

  case 'leads_delete': {
    if (!$staff) fail('not_granted', 'Solo staff', 403);
    $ids = array_values(array_filter(is_array($in['ids'] ?? null) ? $in['ids'] : [], fn($x) => is_string($x) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $x)));
    if ($ids) db()->prepare('DELETE FROM leads WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')')->execute($ids);
    out(['deleted' => count($ids)]);
  }

  case 'leads_rebuild': {
    if (!$staff) fail('not_granted', 'Solo staff', 403);
    out(['bookings' => tx(fn(PDO $pdo) => leadRebuild($pdo))]);
  }

  /* ---------- email campaigns (mailing.php): everyone in the staff prepares and tests, only an admin sends ---------- */
  case 'camp_list': {
    if (!$staff) fail('not_granted', 'Solo staff', 403);
    $st = campStats(); $res = [];
    foreach (load('campaigns') as $id => $c) { unset($c['blocks']); $res[] = ['id' => (string)$id, 'data' => $c, 'stats' => $st[$id] ?? null]; }
    $tpl = []; foreach (load('mtemplates') as $id => $t) $tpl[] = ['id' => (string)$id, 'data' => $t];
    $pend = db()->query("SELECT COUNT(*) FROM mail_sends WHERE status = 'queued'")->fetchColumn();
    out(['campaigns' => $res, 'templates' => $tpl, 'queued' => (int)$pend, 'admin' => ($me['role'] ?? '') === 'admin', 'rate' => (int)($C['campaign_per_minute'] ?? 40),
      'from' => (string)($C['mail_from_name'] ?? ''), 'fromEmail' => (string)(($C['camp_from'] ?? '') ?: ($C['mail_from'] ?? '')), 'replyTo' => (string)($C['reply_to'] ?? ''), 'base' => campBase($C), 'ai' => !empty($C['anthropic_api_key'])]);
  }

  case 'camp_get': {
    if (!$staff) fail('not_granted', 'Solo staff', 403);
    $id = (string)($in['id'] ?? ''); if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id)) fail('bad_path', 'Campagna non valida');
    $c = getDoc('campaigns', $id); if ($c === null) fail('not_found', 'Campagna non trovata', 404);
    $res = ['id' => $id, 'data' => $c, 'stats' => campStats($id)[$id] ?? null];
    if (!empty($in['report']) && !in_array($c['status'] ?? 'draft', ['draft', 'scheduled'], true)) $res['report'] = campReport($id, $c);
    out($res);
  }

  case 'camp_save': {
    if (!$staff) fail('not_granted', 'Solo staff', 403);
    $id = (string)($in['id'] ?? ''); $data = campClean(is_array($in['data'] ?? null) ? $in['data'] : []);
    if ($id !== '' && !preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id)) fail('bad_path', 'Campagna non valida');
    $res = tx(function () use ($id, $data, $me) {
      $old = $id !== '' ? getDoc('campaigns', $id, true) : null;
      if ($old && !in_array($old['status'] ?? 'draft', ['draft', 'scheduled'], true)) return null; // already going out: the content stays as sent
      $id = $id !== '' ? $id : newId();
      $c = array_merge($old ?? ['status' => 'draft', 'createdAt' => date('c'), 'createdBy' => (string)($me['name'] ?? $me['username'] ?? '')], $data, ['updatedAt' => date('c')]);
      if ($c['name'] === '') $c['name'] = $c['subject'] !== '' ? $c['subject'] : 'Campagna del ' . date('d/m/Y');
      putDoc('campaigns', $id, $c); return ['id' => $id, 'data' => $c];
    });
    if ($res === null) fail('bad_request', 'La campagna è già partita e non si può più modificare: duplicala per farne una nuova');
    out($res);
  }

  case 'camp_delete': {
    if (!$staff) fail('not_granted', 'Solo staff', 403);
    $id = (string)($in['id'] ?? ''); if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id)) fail('bad_path', 'Campagna non valida');
    $c = getDoc('campaigns', $id); if ($c === null) out(['ok' => true]);
    $st = $c['status'] ?? 'draft';
    if ($st === 'sending') fail('bad_request', 'Metti in pausa l\'invio prima di eliminarla');
    if (!in_array($st, ['draft', 'scheduled'], true) && ($me['role'] ?? '') !== 'admin') fail('not_granted', 'Solo un amministratore elimina una campagna già inviata', 403);
    tx(function (PDO $pdo) use ($id) {
      delDoc('campaigns', $id);
      $pdo->prepare('DELETE FROM mail_events WHERE campaign = ?')->execute([$id]);
      $pdo->prepare('DELETE FROM mail_sends WHERE campaign = ?')->execute([$id]);
    });
    out(['ok' => true]);
  }

  case 'camp_audience': {
    if (!$staff) fail('not_granted', 'Solo staff', 403);
    $a = campAudience(campCleanAudience($in['audience'] ?? []));
    out(['count' => count($a['list']), 'matched' => $a['matched'], 'excluded' => $a['excluded'],
      'sample' => array_map(fn($x) => ['id' => $x[0], 'email' => $x[1], 'name' => $x[2]['name'], 'lang' => $x[2]['lang']], array_slice($a['list'], 0, 8))]);
  }

  case 'camp_preview': {
    if (!$staff) fail('not_granted', 'Solo staff', 403);
    $c = campClean(is_array($in['data'] ?? null) ? $in['data'] : []);
    $lang = preg_match('/^(it|en|de|sl|nl)$/', (string)($in['lang'] ?? '')) ? (string)$in['lang'] : 'it';
    $r = ['name' => (string)($in['name'] ?? 'Maria Rossi'), 'firstName' => '', 'email' => 'ospite@esempio.it', 'lang' => $lang];
    $C['_logo_url'] = 'email-logo.png';
    $m = campRender($c, $r, $C, CAMP_TEST, true);
    out(['subject' => $m['subject'], 'html' => str_replace('<head>', '<head><base target="_blank">', $m['html']), 'text' => $m['text']]);
  }

  case 'camp_test': {
    if (!$staff) fail('not_granted', 'Solo staff', 403);
    rateLimit('camp_test', 30, 600);
    $c = campClean(is_array($in['data'] ?? null) ? $in['data'] : []);
    $to = array_slice(array_values(array_filter(array_map(fn($x) => strtolower(trim((string)$x)), is_array($in['to'] ?? null) ? $in['to'] : []), fn($x) => filter_var($x, FILTER_VALIDATE_EMAIL))), 0, 5);
    if (!$to) fail('bad_request', 'Scrivi almeno un indirizzo email valido');
    $lang = preg_match('/^(it|en|de|sl|nl)$/', (string)($in['lang'] ?? '')) ? (string)$in['lang'] : 'it';
    $ok = []; $err = [];
    foreach ($to as $e) {
      $m = campRender($c, ['name' => (string)($me['name'] ?? ''), 'firstName' => '', 'email' => $e, 'lang' => $lang], $C, CAMP_TEST);
      $m['subject'] = '[Prova] ' . $m['subject'];
      try { sendMail($C, $e, $m); $ok[] = $e; logMail("camp test ok $e"); } catch (Throwable $x) { $err[] = "$e: " . $x->getMessage(); logMail("camp test ERR $e " . $x->getMessage()); }
    }
    out(['sent' => $ok, 'errors' => $err]);
  }

  case 'camp_send': { // now, or at a given time
    if (!$staff) fail('not_granted', 'Solo staff', 403);
    if (($me['role'] ?? '') !== 'admin') fail('not_granted', 'Solo un amministratore può inviare le campagne', 403);
    $id = (string)($in['id'] ?? ''); if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id)) fail('bad_path', 'Campagna non valida');
    $c = getDoc('campaigns', $id); if ($c === null) fail('not_found', 'Campagna non trovata', 404);
    if (trim((string)($c['subject'] ?? '')) === '' || !array_filter((array)($c['blocks'] ?? []), fn($b) => in_array($b['t'] ?? '', ['text', 'heading', 'image', 'event'], true))) fail('bad_request', 'Mancano l\'oggetto o il contenuto');
    $at = trim((string)($in['at'] ?? ''));
    if ($at !== '') {
      $t = strtotime($at); if (!$t || $t < time() - 60) fail('bad_request', 'Scegli un giorno e un\'ora nel futuro');
      $ok = tx(function () use ($id, $t) { $c = getDoc('campaigns', $id, true); if (!$c || !in_array($c['status'] ?? 'draft', ['draft', 'scheduled'], true)) return false; $c['status'] = 'scheduled'; $c['scheduledAt'] = date('c', $t); putDoc('campaigns', $id, $c); return true; });
      if (!$ok) fail('bad_request', 'La campagna è già partita');
      out(['ok' => true, 'scheduledAt' => date('c', $t)]);
    }
    $n = campStart($id);
    if ($n < 0) fail('bad_request', 'La campagna è già partita');
    out(['ok' => true, 'total' => $n, 'run' => campRun($C, 12)]);
  }

  case 'camp_unschedule': {
    if (!$staff) fail('not_granted', 'Solo staff', 403);
    $id = (string)($in['id'] ?? ''); if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id)) fail('bad_path', 'Campagna non valida');
    tx(function () use ($id) { $c = getDoc('campaigns', $id, true); if ($c && ($c['status'] ?? '') === 'scheduled') { $c['status'] = 'draft'; unset($c['scheduledAt']); putDoc('campaigns', $id, $c); } });
    out(['ok' => true]);
  }

  case 'camp_pause':
  case 'camp_resume':
  case 'camp_stop': { // stop: what is still in the queue is not sent
    if (!$staff) fail('not_granted', 'Solo staff', 403);
    if ($op !== 'camp_pause' && ($me['role'] ?? '') !== 'admin') fail('not_granted', 'Solo un amministratore', 403);
    $id = (string)($in['id'] ?? ''); if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id)) fail('bad_path', 'Campagna non valida');
    tx(function (PDO $pdo) use ($id, $op) {
      $c = getDoc('campaigns', $id, true); if (!$c) return;
      $st = $c['status'] ?? '';
      if ($op === 'camp_pause' && $st === 'sending') $c['status'] = 'paused';
      elseif ($op === 'camp_resume' && $st === 'paused') $c['status'] = 'sending';
      elseif ($op === 'camp_stop' && in_array($st, ['sending', 'paused'], true)) {
        $pdo->prepare("UPDATE mail_sends SET status = 'skipped', error = 'invio fermato' WHERE campaign = ? AND status = 'queued'")->execute([$id]);
        $c['status'] = 'sent'; $c['sentAt'] = date('c'); $c['stopped'] = true;
      } else return;
      putDoc('campaigns', $id, $c);
    });
    out(['ok' => true]);
  }

  case 'camp_run': { // the page keeps the queue moving while it is open; cron does the same every minute
    if (!$staff) fail('not_granted', 'Solo staff', 403);
    out(campRun($C, 15));
  }

  case 'camp_ai': {
    if (!$staff) fail('not_granted', 'Solo staff', 403);
    rateLimit('camp_ai', 30, 600);
    try { out(campAi($C, $in, load('events'))); } catch (RuntimeException $e) { fail('upstream', $e->getMessage(), 502); }
  }

  case 'tpl_save': {
    if (!$staff) fail('not_granted', 'Solo staff', 403);
    $id = (string)($in['id'] ?? ''); if ($id !== '' && !preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id)) fail('bad_path', 'Template non valido');
    $c = campClean(is_array($in['data'] ?? null) ? $in['data'] : []); unset($c['audience']);
    $id = $id ?: newId(); $c['name'] = $c['name'] ?: 'Template'; $c['updatedAt'] = date('c');
    putDoc('mtemplates', $id, $c); out(['id' => $id, 'data' => $c]);
  }

  case 'tpl_delete': {
    if (!$staff) fail('not_granted', 'Solo staff', 403);
    $id = (string)($in['id'] ?? ''); if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id)) delDoc('mtemplates', $id);
    out(['ok' => true]);
  }

  case 'lead_mail': { // campaign emails of one guest, for the lead card
    if (!$staff) fail('not_granted', 'Solo staff', 403);
    $id = (string)($in['id'] ?? ''); if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id)) fail('bad_path', 'Lead non valido');
    $q = db()->prepare('SELECT campaign, status, sent_at, opened_at, clicked_at, unsub_at FROM mail_sends WHERE lead_id = ? ORDER BY n DESC LIMIT 50'); $q->execute([$id]);
    $camps = load('campaigns'); $res = [];
    foreach ($q->fetchAll(PDO::FETCH_NUM) as $r) $res[] = ['campaign' => (string)$r[0], 'name' => (string)($camps[$r[0]]['name'] ?? ''), 'status' => (string)$r[1], 'sent' => (int)$r[2], 'opened' => (int)$r[3], 'clicked' => (int)$r[4], 'unsub' => (int)$r[5]];
    out(['mails' => $res]);
  }

  case 'claude': {
    if (empty($C['anthropic_api_key'])) fail('not_granted', 'Assistente non configurato', 403);
    if (!empty(settingsMain()['botOff'])) fail('not_granted', 'Assistente spento dallo staff', 403); // ⚙ → Assistente
    rateLimit('ai', 40, 600);
    $body = [
      'model' => $C['anthropic_model'] ?: 'claude-haiku-5-5',
      'max_tokens' => 1024,
      'messages' => $in['messages'] ?? [],
    ];
    if (!empty($in['system'])) $body['system'] = (string)$in['system'];
    if (!empty($in['tools'])) $body['tools'] = $in['tools'];
    if (strlen(json_encode($body)) > 200000) fail('bad_request', 'Richiesta troppo grande');
    $ch = curl_init('https://api.anthropic.com/v1/messages');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
      CURLOPT_HTTPHEADER => ['content-type: application/json', 'x-api-key: ' . $C['anthropic_api_key'], 'anthropic-version: 2023-06-01'],
      CURLOPT_POSTFIELDS => json_encode($body)]);
    $res = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    if ($res === false) fail('upstream', 'Assistente non raggiungibile', 502);
    http_response_code($code ?: 502); echo $res; exit;
  }

  default:
    fail('bad_request', 'Operazione sconosciuta');
}
