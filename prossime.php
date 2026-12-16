<?php
/* Osteria Dvor · prossime prenotazioni per il widget dell'iPhone (solo lettura, senza login)
   Dà soltanto giorno, ora e numero di persone: mai nomi, telefoni, email, note o codici. Le annullate non compaiono.
   Sono gli stessi dati che la pagina pubblica usa già per contare i posti liberi (GUEST_FIELDS in api.php).
   Voluto: di oggi ci sono tutte, anche quelle con l'ora già passata. Il widget ne ha bisogno per i totali del servizio
   e del giorno («19 coperti stasera»), e toglie da solo dall'elenco i tavoli passati da 30 minuti. Non filtrare per ora qui.
   Indirizzo:  https://prenota.osteriadvor.com/prossime.php */
declare(strict_types=1);
const DVOR_NO_REQUEST = true;
require __DIR__ . '/api.php'; // config, fuso orario, intestazioni JSON, db()
header('X-Robots-Tag: noindex');
if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) fail('bad_request', 'Solo lettura', 405);

const PROSSIME_MAX = 400; // il widget legge al massimo 512 KB: così restano circa 20 KB
$q = db()->prepare("SELECT bdate, btime, party FROM bookings WHERE bdate >= ? AND status <> 'cancelled' ORDER BY bdate, btime, n LIMIT " . PROSSIME_MAX);
$q->execute([date('Y-m-d')]);
out(['bookings' => array_map(
  fn(array $r) => ['date' => (string)$r[0], 'time' => (string)$r[1], 'guests' => (int)$r[2]],
  $q->fetchAll(PDO::FETCH_NUM)
)]);
