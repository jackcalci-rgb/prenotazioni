<?php
/* Osteria Dvor · la pagina pubblica di ogni evento e l'elenco per il sito
   evento.php?e=natale-2026        pagina dell'evento: il link unico da usare in email, social, WhatsApp, QR code
                                   (con anteprima per WhatsApp e Facebook; i parametri utm_* passano al pulsante «Prenota»)
   evento.php?e=natale-2026&l=en   la stessa pagina in inglese
   evento.php?json=1               tutti gli eventi in JSON, per la pagina eventi.html del sito (letta anche da un altro dominio) */
declare(strict_types=1);
const DVOR_NO_REQUEST = true;
require __DIR__ . '/api.php';
header_remove('Content-Type');

$site = rtrim((string)($C['site_url'] ?? 'https://www.osteriadvor.com'), '/');
$base = rtrim((string)($C['booking_url'] ?? ''), '/');
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
/* le immagini della locandina: images = tutte, in ordine (la prima è la copertina); i vecchi eventi hanno solo imageId */
function evImgs(string $base, array $ev): array {
  $ids = is_array($ev['images'] ?? null) && $ev['images'] ? $ev['images'] : [$ev['imageId'] ?? ''];
  $out = [];
  foreach ($ids as $i) { $i = (string)$i; if (preg_match('/^[A-Za-z0-9_-]{1,64}\.(jpg|jpeg|png|webp|gif)$/', $i)) $out[] = $base . '/uploads/' . $i; }
  return array_values(array_unique($out));
}
function evImg(string $base, array $ev): string { return evImgs($base, $ev)[0] ?? ''; }

/* ---------- the list for the website ---------- */
if (isset($_GET['json'])) {
  header('Content-Type: application/json; charset=utf-8');
  header('Access-Control-Allow-Origin: *'); // public data, read by www.osteriadvor.com/eventi.html
  header('Cache-Control: public, max-age=60');
  $list = [];
  foreach (load('events') as $id => $ev) {
    $id = (string)$id;
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($ev['date'] ?? '')) || trim((string)($ev['title_it'] ?? '') . (string)($ev['title_en'] ?? '')) === '' || !empty($ev['hidden'])) continue;
    $list[] = [
      'id' => eventSlug($id, $ev), 'date' => $ev['date'], 'time' => !empty($ev['allDay']) ? '' : (string)($ev['time'] ?? ''), 'allDay' => !empty($ev['allDay']),
      'title_it' => (string)($ev['title_it'] ?? ''), 'title_en' => (string)($ev['title_en'] ?? ''),
      'desc_it' => (string)($ev['desc_it'] ?? ''), 'desc_en' => (string)($ev['desc_en'] ?? ''),
      'summary_it' => (string)($ev['summary_it'] ?? ''), 'summary_en' => (string)($ev['summary_en'] ?? ''),
      'price' => (string)($ev['price'] ?? ''), 'priceKids' => (string)($ev['priceKids'] ?? ''), 'flyer' => evImg($base, $ev), 'flyer2' => evImgs($base, $ev)[1] ?? '', 'flyers' => evImgs($base, $ev),
      'link' => eventBookUrl($C, $id, $ev), 'page' => eventPageUrl($C, $id, $ev), 'source' => 'prenota', 'cancelled' => !empty($ev['cancelled']), 'soldOut' => !empty($ev['soldOut']) && empty($ev['cancelled']),
    ];
  }
  usort($list, fn($a, $b) => strcmp($a['date'] . $a['time'], $b['date'] . $b['time']));
  echo json_encode($list, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  exit;
}

/* ---------- the page of one event ---------- */
$l = (string)($_GET['l'] ?? $_GET['lang'] ?? '');
if (!preg_match('/^(it|en|de|sl|nl)$/', $l)) $l = strtolower(substr((string)($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? 'it'), 0, 2));
$lang = $l === 'it' || !preg_match('/^(en|de|sl|nl)$/', $l) ? 'it' : 'en'; // the event form has Italian and English
$T = [
  'it' => ['kidsP' => 'Bambini 6–11 anni:', 'book' => 'Prenota il tuo posto', 'all' => 'Tutti gli eventi', 'at' => 'ore', 'allDay' => 'tutto il giorno', 'past' => 'Questo evento si è già svolto.', 'share' => 'Condividi', 'copy' => 'Copia link', 'copied' => 'Link copiato',
    'so' => 'Sold out', 'soText' => 'I posti per questo evento sono esauriti. Iscriviti alla lista d\'attesa: se qualcuno disdice ti contattiamo noi, in ordine di iscrizione.', 'wait' => 'Iscriviti alla lista d\'attesa',
    'canc' => 'Cancellato', 'cancText' => 'Questo evento è stato cancellato. Ci scusiamo per il disagio: per informazioni chiamaci o scrivici su WhatsApp.', 'nf' => 'Evento non trovato', 'nfText' => 'Questo evento non c\'è più o il link non è completo. Trovi tutti i prossimi appuntamenti sul nostro sito.', 'event' => 'Evento', 'call' => 'Per informazioni', 'other' => 'English'],
  'en' => ['kidsP' => 'Children aged 6–11:', 'book' => 'Book your place', 'all' => 'All events', 'at' => 'at', 'allDay' => 'all day', 'past' => 'This event has already taken place.', 'share' => 'Share', 'copy' => 'Copy link', 'copied' => 'Link copied',
    'so' => 'Sold out', 'soText' => 'This event is fully booked. Join the waiting list: if someone cancels, we will contact you, in the order people joined.', 'wait' => 'Join the waiting list',
    'canc' => 'Cancelled', 'cancText' => 'This event has been cancelled. We apologise for the inconvenience: for information, call us or message us on WhatsApp.', 'nf' => 'Event not found', 'nfText' => 'This event is no longer available or the link is incomplete. You can find all our upcoming events on our website.', 'event' => 'Event', 'call' => 'Information', 'other' => 'Italiano'],
][$lang];

$found = eventFind((string)($_GET['e'] ?? ''));
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: public, max-age=60');
header('Referrer-Policy: strict-origin-when-cross-origin');
if (!$found) http_response_code(404);

/* campaign parameters go on to the booking page, which saves them with the booking */
$keep = [];
foreach ($_GET as $k => $v) if (is_string($v) && preg_match('/^(utm_(source|medium|campaign|content|term)|gclid|fbclid)$/', (string)$k)) $keep[$k] = mb_substr($v, 0, 120);
$qs = $keep ? '&' . http_build_query($keep) : '';

if ($found) {
  [$id, $ev] = $found;
  $pick = fn($k) => trim((string)($ev[$k . '_' . $lang] ?? '')) ?: trim((string)($ev[$k . '_it'] ?? '') ?: (string)($ev[$k . '_en'] ?? ''));
  $title = $pick('title'); $desc = $pick('desc'); $sum = $pick('summary'); $imgs = evImgs($base, $ev); $img = $imgs[0] ?? ''; $slug = eventSlug($id, $ev);
  $ts = strtotime((string)$ev['date'] . ' 12:00');
  $WD = $lang === 'it' ? ['domenica', 'lunedì', 'martedì', 'mercoledì', 'giovedì', 'venerdì', 'sabato'] : ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
  $MO = $lang === 'it' ? ['gennaio', 'febbraio', 'marzo', 'aprile', 'maggio', 'giugno', 'luglio', 'agosto', 'settembre', 'ottobre', 'novembre', 'dicembre'] : ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
  $day = $ts ? $WD[(int)date('w', $ts)] . ' ' . date('j', $ts) . ' ' . $MO[(int)date('n', $ts) - 1] . ' ' . date('Y', $ts) : (string)$ev['date'];
  $day = mb_strtoupper(mb_substr($day, 0, 1)) . mb_substr($day, 1);
  $when = $day . (!empty($ev['allDay']) ? ' · ' . $T['allDay'] : (!empty($ev['time']) ? ' · ' . $T['at'] . ' ' . $ev['time'] : ''));
  $past = (string)$ev['date'] < date('Y-m-d');
  $canc = !empty($ev['cancelled']);
  $so = !$canc && !empty($ev['soldOut']); // sold out: red «Sold out» band, the button leads to the waiting list
  $canon = eventPageUrl($C, $id, $ev) . ($lang === 'en' ? '&l=en' : '');
  $book = eventBookUrl($C, $id, $ev) . '&lang=' . $lang . $qs . ($so ? '&attesa=1' : '');
  $allUrl = $site . '/eventi.html#ev-' . $slug;
  $short = trim((string)preg_replace('/\s+/', ' ', $sum !== '' ? $sum : $desc)); if (mb_strlen($short) > 200) $short = rtrim(mb_substr($short, 0, 195)) . '…';
  $metaDesc = trim(($canc ? $T['canc'] . ' · ' : ($so ? $T['so'] . ' · ' : '')) . $when . '. ' . (!empty($ev['price']) ? $ev['price'] . '. ' : '') . (trim((string)($ev['priceKids'] ?? '')) !== '' ? $T['kidsP'] . ' ' . trim((string)$ev['priceKids']) . '. ' : '') . $short);
  $pageTitle = $title . ' · Osteria Enoteca Dvor';
  $ld = ['@context' => 'https://schema.org', '@type' => 'Event', 'name' => $title, 'startDate' => $ev['date'] . (!empty($ev['time']) && empty($ev['allDay']) ? 'T' . $ev['time'] . ':00' : ''),
    'eventStatus' => $canc ? 'https://schema.org/EventCancelled' : 'https://schema.org/EventScheduled', 'eventAttendanceMode' => 'https://schema.org/OfflineEventAttendanceMode', 'description' => $desc ?: null, 'url' => $canon,
    'location' => ['@type' => 'Place', 'name' => 'Osteria Enoteca Dvor', 'address' => ['@type' => 'PostalAddress', 'streetAddress' => 'Via Castello 5', 'addressLocality' => 'San Floriano del Collio', 'postalCode' => '34070', 'addressCountry' => 'IT']],
    'organizer' => ['@type' => 'Organization', 'name' => 'Osteria Enoteca Dvor', 'url' => $site]];
  if ($imgs) $ld['image'] = $imgs;
  if (!empty($ev['price']) && !$canc) $ld['offers'] = ['@type' => 'Offer', 'description' => $ev['price'], 'url' => eventBookUrl($C, $id, $ev), 'availability' => $so ? 'https://schema.org/SoldOut' : 'https://schema.org/InStock'];
  $ld = array_filter($ld, fn($v) => $v !== null);
} else {
  $title = $T['nf']; $pageTitle = $T['nf'] . ' · Osteria Enoteca Dvor'; $metaDesc = $T['nfText']; $canon = ''; $img = ''; $imgs = [];
}

$paras = '';
if ($found) foreach (preg_split('/\n+/', $desc) as $p) if (trim($p) !== '') $paras .= '<p>' . $h(trim($p)) . '</p>';
$otherUrl = $found ? eventPageUrl($C, $id, $ev) . ($lang === 'it' ? '&l=en' : '&l=it') . $qs : '';
?><!doctype html>
<html lang="<?= $lang ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title><?= $h($pageTitle) ?></title>
<meta name="description" content="<?= $h($metaDesc) ?>">
<?php if ($found): ?>
<link rel="canonical" href="<?= $h($canon) ?>">
<meta property="og:type" content="website">
<meta property="og:site_name" content="Osteria Enoteca Dvor">
<meta property="og:locale" content="<?= $lang === 'it' ? 'it_IT' : 'en_GB' ?>">
<meta property="og:title" content="<?= $h($title) ?>">
<meta property="og:description" content="<?= $h($metaDesc) ?>">
<meta property="og:url" content="<?= $h($canon) ?>">
<?php if ($img): ?><meta property="og:image" content="<?= $h($img) ?>">
<meta name="twitter:image" content="<?= $h($img) ?>"><?php endif ?>
<meta name="twitter:card" content="<?= $img ? 'summary_large_image' : 'summary' ?>">
<meta name="twitter:title" content="<?= $h($title) ?>">
<meta name="twitter:description" content="<?= $h($metaDesc) ?>">
<script type="application/ld+json"><?= json_encode($ld, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?></script>
<?php else: ?>
<meta name="robots" content="noindex">
<?php endif ?>
<meta name="theme-color" content="#120E0C">
<link rel="icon" type="image/png" href="<?= $h($site) ?>/images/favicon.png">
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Bricolage+Grotesque:opsz,wght@12..96,400..700&family=Cormorant+Garamond:ital,wght@0,400;0,500;1,400&family=Newsreader:opsz,wght@6..72,400;6..72,500;6..72,600&display=swap" rel="stylesheet">
<style>
:root{--bg:#120E0C;--alt:#1C1613;--ink:#F3EDE4;--muted:#BDB1A5;--line:#33291F;--line2:#56483C;--gold:#DDBB86;--fill:#C81E1E;--fill-hi:#E23A34;--on-fill:#fff;
  --display:"Bricolage Grotesque","Helvetica Neue",Arial,sans-serif;--serif:"Cormorant Garamond","Iowan Old Style",Georgia,serif;--sans:"Newsreader",Georgia,"Times New Roman",serif;color-scheme:dark}
*{box-sizing:border-box}
html{-webkit-text-size-adjust:100%}
body{margin:0;background:var(--bg);color:var(--ink);font:400 1.0625rem/1.8 var(--sans);-webkit-font-smoothing:antialiased}
a{color:inherit}
header{display:flex;align-items:center;justify-content:space-between;gap:1rem;padding:1rem 16px;max-width:1180px;margin:0 auto;border-bottom:1px solid var(--line)}
.mark{display:block;line-height:0}.mark img{height:44px;width:auto}
.nav{display:flex;gap:1.4rem;font-size:.95rem}
.nav a{text-decoration:none;color:var(--muted)}.nav a:hover{color:var(--gold)}
main{max-width:1180px;margin:0 auto;padding:3rem 16px 4rem}
.ev{display:grid;grid-template-columns:minmax(0,5fr) minmax(0,6fr);gap:2.6rem;align-items:start;border:1px solid color-mix(in srgb,var(--gold) 60%,transparent);border-radius:24px;padding:1.6rem;background:var(--bg)}
.ev.noimg{grid-template-columns:1fr;max-width:760px;margin:0 auto}
.pic img{display:block;width:100%;height:auto;background:var(--alt);border-radius:12px}
/* più immagini: si scorrono col dito o con le frecce */
.car{position:relative}
.trk{display:flex;overflow-x:auto;scroll-snap-type:x mandatory;scrollbar-width:none;-webkit-overflow-scrolling:touch}
.trk::-webkit-scrollbar{display:none}
.sl{flex:0 0 100%;scroll-snap-align:start;display:flex;align-items:center;justify-content:center;background:var(--alt);border-radius:12px;overflow:hidden}
.arr{position:absolute;top:50%;transform:translateY(-50%);width:2.6rem;height:2.6rem;border-radius:50%;border:0;background:rgba(19,16,14,.55);color:#fff;font-size:1.6rem;line-height:1;cursor:pointer}
.arr.p{left:.6rem}.arr.n{right:.6rem}.arr[hidden]{display:none}
.dots{display:flex;gap:.5rem;justify-content:center;padding:.7rem 0 .2rem}
.dot{width:.7rem;height:.7rem;border-radius:50%;border:1px solid var(--gold);background:transparent;padding:0;cursor:pointer}
.dot.on{background:var(--gold)}
.caps{display:inline-block;font-size:.76rem;letter-spacing:.22em;text-transform:uppercase;font-weight:500}
.cd{margin-left:.9rem;color:var(--gold);font-size:.8rem;letter-spacing:.18em;text-transform:uppercase}
h1{font-family:var(--display);font-weight:600;font-size:clamp(2.1rem,4.4vw,3.2rem);line-height:1.05;letter-spacing:-.035em;margin:1rem 0 .7rem;text-wrap:balance}
.dt{font-size:1.05rem;color:var(--gold);letter-spacing:.04em;margin:0 0 1.2rem}
.lead{font-size:1.15rem;line-height:1.6;margin:0 0 1rem}
.desc{color:var(--muted);line-height:1.8}.desc p{margin:0 0 .9rem}
.pr{display:inline-block;border:1px solid var(--line2);border-radius:999px;padding:.3rem .9rem;margin:.4rem 0 1rem;font-size:.95rem}
.bt{display:flex;gap:.8rem;flex-wrap:wrap;margin-top:1.2rem}
.btn{display:inline-block;padding:.8rem 1.7rem;border:1px solid var(--line2);border-radius:999px;color:var(--ink);background:transparent;text-decoration:none;font:600 1rem/1.4 var(--sans);cursor:pointer;transition:background .2s,color .2s,border-color .2s}
.btn.fill{background:var(--fill);border-color:var(--fill);color:var(--on-fill)}
.btn:hover{border-color:var(--gold);color:var(--gold)}
.btn.fill:hover{background:var(--fill-hi);border-color:var(--fill-hi);color:#fff}
.past{color:var(--muted);font-style:italic;margin:.6rem 0 0}
/* evento sold out: stessa striscia rossa, senza barrare il titolo */
.ev.so{position:relative;overflow:hidden}
.ev.so .btn.fill{background:#B3261E;border-color:#B3261E}
.snote{border-left:3px solid #B3261E;padding:.4rem 0 .4rem .9rem;margin:0 0 1.2rem;color:var(--ink)}
/* evento cancellato: striscia rossa in diagonale */
.ev.canc{position:relative;overflow:hidden}
.rib{position:absolute;z-index:3;top:2.1rem;left:-4.2rem;width:17rem;transform:rotate(-35deg);background:#B3261E;color:#fff;text-align:center;font:500 .85rem/2.5 var(--sans);letter-spacing:.3em;text-transform:uppercase;box-shadow:0 3px 12px rgba(0,0,0,.3);pointer-events:none}
.ev.canc .pic img{filter:grayscale(.55)}
.ev.canc h1{text-decoration:line-through;text-decoration-color:#B3261E;text-decoration-thickness:2px}
.cnote{border-left:3px solid #B3261E;padding:.4rem 0 .4rem .9rem;margin:0 0 1.2rem;color:var(--ink)}
@media (max-width:820px){.rib{top:1.4rem;left:-3.6rem;width:13rem;font-size:.75rem;line-height:2.2}}
.share{display:flex;gap:1rem;flex-wrap:wrap;align-items:center;margin-top:1.8rem;padding-top:1.2rem;border-top:1px solid var(--line);font-size:.8rem;letter-spacing:.12em;text-transform:uppercase;color:var(--muted)}
.share a,.share button{color:var(--ink);background:none;border:0;border-bottom:1px solid var(--gold);padding:0;font:inherit;letter-spacing:inherit;text-transform:inherit;cursor:pointer;text-decoration:none}
footer{max-width:1180px;margin:0 auto;padding:2rem 16px 3rem;border-top:1px solid var(--line);color:var(--muted);font-size:.9rem;text-align:center}
footer a{text-decoration:none;border-bottom:1px solid var(--line)}
@media (max-width:820px){.ev{grid-template-columns:1fr;gap:1.4rem;padding:1rem}.nav .hide{display:none}main{padding-top:1.6rem}}
</style>
</head>
<body>
<header>
  <a class="mark" href="<?= $h($site) ?>/" aria-label="Osteria Enoteca Dvor"><img src="<?= $h($site) ?>/images/logo-light.png" width="1067" height="248" alt="Dvor"></a>
  <nav class="nav"><a class="hide" href="<?= $h($site) ?>/eventi.html"><?= $h($T['all']) ?></a><?php if ($found): ?><a href="<?= $h($otherUrl) ?>" hreflang="<?= $lang === 'it' ? 'en' : 'it' ?>"><?= $h($T['other']) ?></a><?php endif ?></nav>
</header>
<main>
<?php if ($found): ?>
  <article class="ev<?= $img ? '' : ' noimg' ?><?= $canc ? ' canc' : '' ?><?= $so ? ' so' : '' ?>">
    <?php if ($canc): ?><span class="rib"><?= $h($T['canc']) ?></span><?php elseif ($so): ?><span class="rib"><?= $h($T['so']) ?></span><?php endif ?>
    <?php if (count($imgs) > 1): ?><div class="pic car" id="car"><div class="trk"><?php foreach ($imgs as $k => $u): ?><div class="sl"><img src="<?= $h($u) ?>" alt="<?= $h($title) ?> (<?= $k + 1 ?>/<?= count($imgs) ?>)"<?= $k ? ' loading="lazy"' : '' ?>></div><?php endforeach ?></div>
      <button class="arr p" type="button" aria-label="‹" hidden>&lsaquo;</button><button class="arr n" type="button" aria-label="›">&rsaquo;</button>
      <div class="dots"><?php foreach ($imgs as $k => $u): ?><button class="dot<?= $k ? '' : ' on' ?>" type="button" aria-label="<?= $k + 1 ?>/<?= count($imgs) ?>"></button><?php endforeach ?></div></div>
    <?php elseif ($img): ?><div class="pic"><img src="<?= $h($img) ?>" alt="<?= $h($title) ?>"></div><?php endif ?>
    <div>
      <span class="caps"><?= $h($T['event']) ?></span><?php if (!$past && !$canc): ?><span class="cd" id="cd" data-date="<?= $h($ev['date']) ?>"></span><?php endif ?>
      <h1><?= $h($title) ?></h1>
      <p class="dt"><?= $h($when) ?></p>
      <?php if ($canc): ?><p class="cnote"><?= $h($T['cancText']) ?></p><?php endif ?>
      <?php if ($so && !$past): ?><p class="snote"><?= $h($T['soText']) ?></p><?php endif ?>
      <?php if ($sum !== ''): ?><p class="lead"><?= $h($sum) ?></p><?php endif ?>
      <div class="desc"><?= $paras ?></div>
      <?php if (!empty($ev['price'])): ?><span class="pr"><?= $h($ev['price']) ?></span><?php endif ?>
      <?php if (trim((string)($ev['priceKids'] ?? '')) !== ''): ?><span class="pr"><?= $h($T['kidsP'] . ' ' . trim((string)$ev['priceKids'])) ?></span><?php endif ?>
      <div class="bt">
        <?php if (!$past && !$canc): ?><a class="btn fill" href="<?= $h($book) ?>"><?= $h($so ? $T['wait'] : $T['book']) ?></a><?php endif ?>
        <a class="btn" href="<?= $h($allUrl) ?>"><?= $h($T['all']) ?></a>
      </div>
      <?php if ($past): ?><p class="past"><?= $h($T['past']) ?></p><?php endif ?>
      <div class="share"><span><?= $h($T['share']) ?>:</span>
        <a href="https://wa.me/?text=<?= rawurlencode($title . ' · ' . $canon) ?>" target="_blank" rel="noopener">WhatsApp</a>
        <a href="https://www.facebook.com/sharer/sharer.php?u=<?= rawurlencode($canon) ?>" target="_blank" rel="noopener">Facebook</a>
        <button type="button" id="cp" data-url="<?= $h($canon) ?>" data-done="<?= $h($T['copied']) ?>"><?= $h($T['copy']) ?></button>
      </div>
    </div>
  </article>
<?php else: ?>
  <article class="ev noimg">
    <div>
      <h1><?= $h($T['nf']) ?></h1>
      <p class="desc"><?= $h($T['nfText']) ?></p>
      <div class="bt"><a class="btn fill" href="<?= $h($site) ?>/eventi.html"><?= $h($T['all']) ?></a></div>
    </div>
  </article>
<?php endif ?>
</main>
<footer>Osteria Enoteca Dvor · Via Castello 5, San Floriano del Collio (GO) · <?= $h($T['call']) ?>: <a href="tel:+390481090740">+39 0481 090740</a> · <a href="https://wa.me/393923883900">WhatsApp</a> · <a href="<?= $h($site) ?>/">osteriadvor.com</a></footer>
<script>
(function(){
  var c=document.getElementById("cd");
  if(c){var t=new Intl.DateTimeFormat("en-CA",{timeZone:"Europe/Rome"}).format(new Date()),n=Math.round((Date.parse(c.getAttribute("data-date")+"T00:00:00Z")-Date.parse(t+"T00:00:00Z"))/864e5),it=document.documentElement.lang==="it";
    c.textContent=n===0?(it?"Oggi":"Today"):n===1?(it?"Domani":"Tomorrow"):(it?"Tra "+n+" giorni":"In "+n+" days")}
  var b=document.getElementById("cp");
  if(b)b.addEventListener("click",function(){var u=b.getAttribute("data-url");
    if(navigator.share){navigator.share({title:document.title,url:u}).catch(function(){});return}
    (navigator.clipboard?navigator.clipboard.writeText(u):Promise.reject()).then(function(){b.textContent=b.getAttribute("data-done")},function(){prompt("",u)})});
  var w=document.getElementById("car");
  if(w){var tr=w.querySelector(".trk"),ds=w.querySelectorAll(".dot"),pv=w.querySelector(".arr.p"),nx=w.querySelector(".arr.n"),n=ds.length,cur=0;
    var go=function(k){k=Math.max(0,Math.min(n-1,k));tr.scrollTo({left:k*tr.clientWidth,behavior:"smooth"})};
    var upd=function(){cur=Math.round(tr.scrollLeft/Math.max(1,tr.clientWidth));ds.forEach(function(d,k){d.className="dot"+(k===cur?" on":"")});pv.hidden=cur===0;nx.hidden=cur===n-1};
    ds.forEach(function(d,k){d.addEventListener("click",function(){go(k)})});
    pv.addEventListener("click",function(){go(cur-1)});nx.addEventListener("click",function(){go(cur+1)});
    tr.addEventListener("scroll",function(){clearTimeout(tr._t);tr._t=setTimeout(upd,60)})}
})();
</script>
<script src="analytics.js" defer></script>
</body>
</html>
