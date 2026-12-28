# Prenotazioni · Osteria Enoteca Dvor

Sistema di prenotazione tavoli di **prenota.osteriadvor.com**. Contiene la pagina per i clienti, l'area staff e le email di conferma con il file calendario.

## Cosa c'è qui

| File | A cosa serve |
|---|---|
| `index.html` | Pagina clienti e area staff (`/#staff`): «Oggi» con cruscotto di sala e arrivi, «Calendario», «+ Nuova», «Marketing» con i lead; dietro l'ingranaggio ⚙ interruttore dell'assistente, regole, lista nera ed eventi |
| `api.php` | Server: prenotazioni, eventi, impostazioni, email |
| `db.php` | Collegamento al database MySQL/MariaDB (le tabelle si creano da sole) |
| `email-logo.png` | Logo nelle email |
| `mailing.php` | Campagne email: template a blocchi, destinatari, coda di invio, aperture, clic, disiscrizioni, rimbalzi |
| `evento.php` | La pagina pubblica di ogni evento (il link da condividere) e l'elenco degli eventi in JSON per `eventi.html` del sito |
| `m.php` | I link delle email promozionali (apertura, clic, disiscrizione) e il modulo di iscrizione per il sito |
| `strumenti/campagne.php` | Manda la coda delle campagne (da cron, ogni minuto) |
| `strumenti/rimbalzi.php` | Legge i rimbalzi dal registro di Postfix (da cron come root, ogni 10 minuti) |
| `prossime.php` | Prossime prenotazioni per il widget dell'iPhone: tutte quelle da oggi in poi (anche le ore già passate di oggi, servono per i totali), solo giorno, ora e persone, senza login e senza dati dei clienti |
| `push.php` | Notifiche push all'area staff (chiavi VAPID e cifratura, senza librerie esterne) |
| `sw.js`, `staff.webmanifest`, `icone/` | Area staff installabile come app (iPhone, Android, computer) |
| `config.example.php` | Modello della configurazione |
| `seed/` | Eventi e impostazioni iniziali, usati solo al primo avvio |
| `strumenti/installa.sh` | Prima installazione sul VPS |
| `strumenti/aggiorna.sh` | Scarica l'ultima versione da GitHub e attiva il cron dei promemoria |
| `strumenti/sito-eventi.php` | Collega `eventi.html` del sito principale agli eventi dell'area staff, mette la striscia «Cancellato» sugli eventi annullati e aggiunge l'avviso a comparsa (lo lancia `aggiorna.sh`) |
| `waitlist.php` | Eventi «Sold out» e lista d'attesa: blocco delle prenotazioni, iscrizioni, email e avvisi allo staff (usato da `api.php`) |
| `strumenti/sito/avviso-eventi.js` | Avviso a comparsa sul sito principale quando un evento è annullato (copiato sul sito da `sito-eventi.php`) |
| `assistente-sito.json` | Il testo del sito osteriadvor.com (menù, vini, servizi) che l'assistente consulta. Lo legge il server: la pagina non lo scarica più |
| `strumenti/miniature.php` | Copie piccole (640 px, in `uploads/t/`) delle locandine già caricate, per le schede degli eventi (lo lancia `aggiorna.sh`). Le nuove immagini le fa da solo il caricamento, che riduce anche l'originale a 1600 px |
| `strumenti/nginx-prenota.conf`, `strumenti/nginx-prenota-intestazioni.conf` | Regole di nginx: compressione, intestazioni di sicurezza, `.git` e file interni non leggibili dal browser. `aggiorna.sh` le copia in `/etc/nginx/` e le aggancia al blocco di prenota in `nginx.conf`, dopo `nginx -t` (se il controllo fallisce rimette com'era) |
| `strumenti/vai-live.php` | Cancella le prenotazioni di prova rimaste dai test e mette la copertina di San Martino (lo lancia `aggiorna.sh`) |
| `strumenti/promemoria.php` | Manda i promemoria via email prima dell'arrivo (da cron) |
| `strumenti/database.sh` | Crea il database MySQL e ci copia i vecchi file JSON |
| `strumenti/importa-json.php` | Solo l'importazione dei file JSON nel database |

**Mai su GitHub:** `config.php` (password, dati email e database) e le prenotazioni restano solo sul server, nel database MySQL `prenota_dvor`.

## Accesso staff e account

- **Titolare:** entra con nome utente `admin` (o lasciandolo vuoto) e la password `staff_password` di `config.php`. Cambiando quella password in `config.php`, tutti gli accessi admin già aperti escono.
- **Altri account:** dall'area staff, ⚙ **Altro → Account staff**, un amministratore crea un account per persona (nome utente, nome da mostrare, password, ruolo Staff o Amministratore). Gli amministratori possono modificarli ed eliminarli; ognuno può cambiare la propria password in «Il tuo account».
- **Resta dentro:** l'accesso è salvato nel browser del dispositivo e si rinnova a ogni apertura della pagina. Chiudere la scheda, il browser o l'app dalla schermata Home non fa uscire. Si esce con «Esci dall'area staff», dopo 90 giorni senza aprire la pagina, oppure quando la password di quell'account cambia o l'account viene eliminato.
- Gli account stanno nel database (tabella `docs`, raccolta `staffusers`), con la password cifrata. La pagina non può leggerli.

## App staff e notifiche

L'area staff si installa come app e manda una notifica a ogni nuova prenotazione dal sito o dall'assistente (le prenotazioni prese a mano dallo staff non avvisano).

- **iPhone e iPad (iOS 16.4 o più recente):** apri `https://prenota.osteriadvor.com/#staff` in **Safari**, tocca **Condividi → «Aggiungi alla schermata Home»**. Apri l'app **Dvor Staff** dalla schermata Home ed entra con il tuo nome utente (l'app ha un accesso suo, separato da Safari). Poi **Altro → Notifiche e app → Attiva le notifiche** e consenti. Su iPhone le notifiche arrivano solo all'app sulla schermata Home, non a Safari.
- **Android e computer:** dall'area staff, **Altro → Notifiche e app → Attiva le notifiche**. Chrome propone anche «Installa come app».
- **Manda una prova** controlla che le notifiche arrivino su quel dispositivo. Si può scegliere di ricevere anche spostamenti, modifiche e disdette fatte dai clienti.
- Ogni dispositivo si iscrive per conto suo. «Esci dall'area staff» o «Disattiva su questo dispositivo» lo tolgono; un account eliminato non riceve più nulla.
- Iscrizioni nel database (tabella `docs`, raccolta `pushsubs`); le chiavi VAPID si creano da sole al primo uso (raccolta `pushkeys`). Serve l'estensione `openssl` di PHP (c'è già) e che il server possa uscire su HTTPS verso i servizi di notifica (Apple, Google, Mozilla).
- **Se non arrivano:** su iPhone, Impostazioni → Notifiche → Dvor Staff → Consenti notifiche; in modalità «Full immersion»/Non disturbare restano in silenzio. Gli errori del servizio di notifiche finiscono nel log PHP con `dvor push:`.

## Database

Prenotazioni, eventi, impostazioni e lista nera stanno in MySQL/MariaDB, quello che Virtualmin ha già sul VPS. Quando due clienti prenotano gli ultimi posti nello stesso momento, il server blocca la giornata per un istante. Così solo il primo passa, e il secondo vede subito le alternative. Lo staff può sempre aggiungere tavoli a mano anche oltre i posti.

Tabelle (create da sole al primo avvio):

| Tabella | Contenuto |
|---|---|
| `bookings` | Una riga per prenotazione: data, ora, persone, stato e tutti i dati |
| `docs` | Eventi, impostazioni, aperture straordinarie, lista nera |
| `rate_hits` | Limite di richieste per IP |
| `day_locks` | Blocco per giornata durante il controllo dei posti |
| `leads` | Un ospite per riga (stesso telefono o stessa email = un solo lead), per il marketing |
| `mail_sends` | Una riga per destinatario di ogni campagna: esito, apertura, clic, disiscrizione, rimbalzo |
| `mail_events` | I clic sui link delle campagne (per il report dei link) |

## Marketing (lead)

Nell'area staff, scheda **Marketing**:

- **Da soli:** ogni prenotazione (dal sito, dall'assistente, al telefono, su WhatsApp, di persona) aggiorna il lead dell'ospite con data, ora, persone, esito (venuto, no show, annullata), menù degustazione, evento, campagna di provenienza (`utm_source`, `utm_campaign`, `gclid`, `fbclid`) e consenso marketing.
- **Consenso (GDPR):** nel modulo dell'ospite c'è la casella facoltativa «Voglio ricevere novità…», non spuntata. Nel modulo «+ Nuova» lo staff la spunta solo se l'ospite ha detto di sì. Sul singolo lead si può cambiare (per esempio «No, non contattare») o eliminarlo, se qualcuno chiede di cancellare i suoi dati.
- **Importare i clienti passati:** file Excel `.xlsx` o CSV (anche righe incollate dal foglio). Le colonne si riconoscono da sole e si possono correggere prima di importare. Chi c'è già viene completato, non doppiato.
- **Esportare:** Excel (CSV con tutti i dati), Meta Ads (pubblico personalizzato) e Google Ads (Customer Match), sempre sui lead filtrati. Nei file per Meta e Google vanno solo i lead con consenso, a meno di spuntare l'opzione apposita; chi ha detto no resta sempre fuori.
- **Gruppi pronti:** abituali, venuti una volta, da riconquistare (6 mesi), con prenotazione in arrivo, nuovi, compleanno nei prossimi 30 giorni, menù degustazione, eventi, no show.

Al primo avvio della nuova versione la tabella `leads` si crea e si riempie da sola con le prenotazioni già nel database. Il pulsante «Ricalcola dalle prenotazioni» rifà lo stesso passaggio senza doppiare nulla.

## Campagne email (come Mailchimp)

Area staff → **Marketing → Campagne email**.

- **Nuova campagna:** si parte da un modello pronto (invito a un evento, novità di stagione, ci manchi, compleanno, newsletter, pagina bianca) o da un template salvato. Oppure dalla pagina Contatti, «✉ Email a questi lead», con i filtri scelti.
- **Destinatari:** un gruppo (gli stessi dei Contatti, più «hanno aperto negli ultimi 90 giorni», «ricevono ma non aprono», «non hanno ancora ricevuto campagne»), un tag, la lingua dell'ospite e l'origine. Partono **solo a chi ha il consenso marketing «sì»**, non si è disiscritto e non ha l'email rimbalzata; la pagina dice quanti e chi resta fuori.
- **Contenuto:** blocchi titolo, testo (**grassetto**, *corsivo*, [link](https://…)), immagine, pulsante, «Prenota» e evento (foto, data e descrizione dall'evento, nella lingua dell'ospite). `{{nome}}` mette il nome: «Ciao {{nome}},» diventa «Ciao Mario,» e, se il nome manca, «Ciao,» senza spazi vuoti. `{{nome|amico}}` mette «amico» al posto del nome mancante (non si aggiunge al nome). Anteprima dal vivo da computer e telefono in 5 lingue, prova a uno o più indirizzi. Le bozze si salvano da sole.
- **Scrivi con Claude:** nell'editor scrivi in due righe cosa vuoi dire (per esempio «San Martino, menù a 60 €, posti limitati»), scegli tono e lingua: Claude scrive titolo, testi, anteprima e 5 oggetti tra cui scegliere, usando gli eventi in programma e quello che c'è già nell'email. Le foto restano, «Torna a prima» annulla. Non inventa prezzi o date: dove manca un dato mette un segnaposto tra [parentesi]. Usa `anthropic_api_key` e il modello `campaign_model` di config.php (se manca, `anthropic_model`).
- **Invio:** adesso o programmato (giorno e ora). Solo gli **amministratori** inviano; lo staff prepara e prova. Partono `campaign_per_minute` email al minuto (config.php, 40 se manca) da `strumenti/campagne.php`, che `aggiorna.sh` mette in cron ogni minuto (`/etc/cron.d/dvor-campagne`); mentre la pagina è aperta manda anche lei. Pausa, ripresa e «Ferma qui».
- **Report:** consegnate, aperture, clic (anche per link), disiscritti, rimbalzi, errori, aperture ora per ora nelle prime 48 ore, prenotazioni arrivate dopo (dal link con `utm_campaign` e da qualsiasi destinatario entro 14 giorni), elenco dei destinatari scaricabile, «Nuova campagna a chi non l'ha aperta».
- **Disiscrizione:** link in fondo a ogni email e intestazione `List-Unsubscribe` con un tocco (Gmail, Apple Mail). Chi si disiscrive passa a consenso «no» e un'importazione di liste vecchie non lo rimette dentro. Le email delle prenotazioni continuano ad arrivare.
- **Rimbalzi:** `strumenti/rimbalzi.php` legge `/var/log/maillog` (o `'maillog'` in config.php) ogni 10 minuti come root. Un'email rimbalzata non riceve più campagne finché l'indirizzo non cambia.
- **Modulo di iscrizione per il sito:** `https://prenota.osteriadvor.com/m.php?iscriviti=embed&lang=it` dentro un iframe (il codice da copiare è nella pagina Campagne email). Doppio consenso: l'iscritto conferma dal link che riceve via email.
- **Privacy:** le aperture si contano con un'immagine di 1 pixel e i clic passano da `m.php`; va scritto nell'informativa privacy del sito. Le aperture sono indicative (Apple Mail le apre da solo).

### Prepararlo con lo script (consigliato)

Come root sul VPS:

```bash
bash /home/*/domains/prenota.osteriadvor.com/public_html/strumenti/database.sh
```

Lo script fa tre cose:
1. Crea il database `prenota_dvor` intestato al server virtuale, così entra nei backup di Virtualmin.
2. Crea l'utente `prenota_dvor` e ne scrive la password in `config.php`.
3. Copia nel database le prenotazioni, gli eventi e le impostazioni dei vecchi file JSON di `prenota-data`. I file restano lì come copia, e rilanciarlo non duplica nulla.

### Oppure a mano da Virtualmin

1. **Virtualmin → prenota.osteriadvor.com → Modifica database → Crea un nuovo database**: nome `prenota_dvor`, tipo MySQL.
2. Nella stessa pagina, scheda **Accesso/Password**, annota utente e password MySQL del server virtuale.
3. In `config.php` compila la sezione `db` (vedi `config.example.php`):
   ```php
   'db' => ['host' => 'localhost', 'name' => 'prenota_dvor', 'user' => '…', 'pass' => '…'],
   ```
4. Importa i vecchi dati: `sudo -u <utente> php strumenti/importa-json.php` dalla cartella `public_html`.

PHP deve avere l'estensione `pdo_mysql` (in Virtualmin c'è già; altrimenti `dnf install php-mysqlnd`).

## Bambini 6–11 anni

- **Una sola fascia: bambini dai 6 agli 11 anni.** Occupano una sedia come un adulto, quindi sono già contati in «Persone» e nei posti della sala; il numero dei bambini serve solo come informazione. I bambini sotto i 6 anni li gestisce la sala: l'ospite lo scrive nelle note.
- **Ospite:** nel modulo, dopo nome e contatti, «Di cui bambini (6–11 anni)» (da 0 a persone − 1: almeno un adulto per tavolo). Si cambia anche da «Modifica» della propria prenotazione. L'assistente capisce frasi come «2 adulti e 2 bambini di 8 e 10 anni».
- **Staff:** «di cui bambini 6–11» in «+ Nuova» e in «✎ Modifica». In «Oggi» il dettaglio «2 adulti + 2 bambini» e l'etichetta 🧒, nel Calendario la colonna persone e il totale dei bambini a pranzo e a cena.
- **Email e notifiche:** conferma, promemoria e modifiche all'ospite («4 persone (2 adulti + 2 bambini 6–11 anni)», in 5 lingue), copia allo staff e notifica push.
- **Eventi:** campo facoltativo «Prezzo bambini 6–11 anni» (testo libero, es. «30 €»). Compare nella pagina dell'evento, nella pagina di prenotazione e nel blocco evento delle campagne email; in `evento.php?json=1` è `priceKids`.
- Nel database è il campo `kids` della prenotazione (dentro `data`); le prenotazioni vecchie valgono 0.

## Recensioni Google e Tripadvisor (WhatsApp)

Dopo la visita si chiede una recensione, una sola volta, solo a chi ha detto sì.

- **Il consenso:** nel modulo c'è la casella «Dopo la visita potete scrivermi una volta su WhatsApp per chiedermi un parere» (campo `feedbackOk`). C'è anche in «+ Nuova». In cassa lo staff la spunta da **Oggi → In cassa: chi dice sì?** o dalla scheda dell'ospite, e se manca aggiunge il numero. Viene salvato chi l'ha spuntata e quando (`feedbackSrc: "cassa"`, `feedbackAt`, `feedbackBy`).
- **Chi compare in «Recensioni da chiedere»:** gli ospiti segnati come arrivati negli ultimi 25 giorni (la legge vuole la recensione entro 30 giorni dalla visita), con il consenso e il numero, a cui non è ancora stato scritto. Dopo l'invio la prenotazione riceve `reviewAsk` ed esce dall'elenco.
- **L'invio:** se in `config.php` ci sono `wa_bot_url` e `wa_bot_key`, il messaggio parte dal numero WhatsApp di Dvor tramite il bot (`POST /api/messages`, modello Meta `recensione_dvor`, una sola variabile: il nome). L'id `review-<id prenotazione>` non deve mai cambiare, perché il bot lo usa per non mandare due volte. Il bot rifiuta da solo chi ha scritto STOP. Senza le due chiavi si apre WhatsApp sul telefono dello staff con il testo già pronto.
- **Impostazioni:** ⚙ → Recensioni Google contiene il link per scrivere su Google, il link della scheda Tripadvisor, il nome del modello e i testi per l'apertura da telefono (`settings/review`).
- **Regole (Google e legge italiana 2026):** si chiede a tutti allo stesso modo, senza sconti né regali in cambio e senza filtrare i clienti contenti, entro 30 giorni dalla visita.

## Eventi: link unico e pagina Eventi del sito

Ogni evento creato in ⚙ **Altro → Eventi** ha da subito:

- **La sua pagina:** `https://prenota.osteriadvor.com/evento.php?e=nome-evento-2026` (il nome viene dal titolo italiano e dall'anno, e non cambia più, anche se poi cambi il titolo). Foto, data, ora, prezzo, descrizione, pulsanti «Prenota il tuo posto» e «Tutti gli eventi», condivisione su WhatsApp e Facebook. Con `&l=en` è in inglese. WhatsApp, Facebook e Instagram mostrano l'anteprima con foto e titolo.
- **«Copia link»** accanto all'evento, nell'area staff. Dal menù si sceglie il link «per email», «per Instagram», «per Facebook», «per WhatsApp» o «per volantino / QR»: ha già `utm_source`, `utm_medium` e `utm_campaign`, così nei Contatti si vede da dove arriva ogni prenotazione.
- **«Prenota il tuo posto»** apre la pagina di prenotazione con il giorno dell'evento già scelto (`/?evento=nome-evento-2026`) e porta con sé i parametri utm.
- **Nelle campagne email** il blocco «Evento» porta alla pagina dell'evento.
- **Sul sito:** `dvor-aggiorna` collega da solo `eventi.html` del sito principale (stesso server; `strumenti/sito-eventi.php`, con una copia della pagina di prima in `backup-prenota`). Da lì `https://www.osteriadvor.com/eventi.html` legge anche `evento.php?json=1` e mostra da sola ogni evento nuovo (entro un minuto). Gli eventi che sul sito ci sono già (stessa data, titolo simile, in `data/events.json` del sito) restano come sono lì: dall'area staff prendono solo il link di prenotazione e i campi che lì sono vuoti.
- **Anteprima breve:** nel modulo dell'evento c'è «Anteprima breve» (italiano e inglese, al massimo 160 caratteri). Compare sotto il titolo nelle schede della pagina di prenotazione, della home e di `eventi.html`, in grande sulla pagina dell'evento e nelle anteprime di WhatsApp e Facebook. Nelle schede di `eventi.html` la descrizione intera si apre con «Leggi tutto». Se è vuota resta tutto come prima.
- **Locandina con più immagini:** nel modulo dell'evento puoi scegliere più immagini insieme (fino a 12), cambiarne l'ordine con ‹ › e toglierle con ✕. La prima è la copertina (anteprima, email, WhatsApp). La pagina dell'evento, la pagina di prenotazione, `eventi.html` e la home del sito le fanno scorrere tutte, ognuna intera (senza tagli). Se un evento c'è già sul sito con una sola immagine, prende la serie dell'area staff. Gli eventi vecchi con una sola immagine restano come sono.

Gli eventi creati prima di questa versione tengono come link il loro nome di sempre (per esempio `natale-2026`). Anche il vecchio codice dell'evento continua a funzionare nel link.

**Foto di copertina.** La pagina rimpicciolisce da sola ogni foto sotto i 900 KB prima di caricarla, così passa anche con il limite di nginx di 1 MB. Per caricare file più grandi (GIF animate, locandine pesanti) alza il limite in Virtualmin: **Configurazione server web → Modifica direttive** del sito `prenota`, aggiungi `client_max_body_size 12m;` nel blocco `server { … }` e riavvia nginx (`systemctl reload nginx`). PHP prende già 10 MB da `.user.ini`.

## Prima installazione (VPS Contabo + Virtualmin)

1. In Virtualmin crea il sub-server `prenota.osteriadvor.com` e attiva SSL (Let's Encrypt).
2. Sul VPS, come root:
   ```bash
   curl -sO https://raw.githubusercontent.com/jackcalci-rgb/prenotazioni/main/strumenti/installa.sh
   bash installa.sh
   ```
   Lo script scarica il codice e copia la configurazione email dalla prova su profumidistria.com. Poi crea il database MySQL e mostra il DNS da controllare.
3. Controlla `config.php` (`staff_password`, `notify_to`, `reply_to`).

## Aggiornare

**La prima volta** (anche se la cartella era stata copiata a mano), come root sul VPS:

```bash
curl -fsSL https://raw.githubusercontent.com/jackcalci-rgb/prenotazioni/main/strumenti/aggiorna.sh -o /tmp/dvor-aggiorna.sh && bash /tmp/dvor-aggiorna.sh
```

**Dalla seconda volta in poi** basta:

```bash
dvor-aggiorna
```

Cosa fa, in ordine:

1. Copia il database in `../backup-prenota/` (fuori dalla parte pubblica, tiene le ultime 15). Se la copia non riesce, si ferma e non cambia nulla.
2. Scarica l'ultima versione da GitHub e mostra le novità.
3. Controlla che i file PHP siano a posto e che la pagina risponda. Se qualcosa non va, rimette da sola la versione di prima.
4. Lancia i passi che si possono ripetere: `database.sh` se `config.php` non ha ancora il database, `vai-live.php` (cancella solo le prenotazioni di prova, mai quelle vere) e il cron dei promemoria.

Non tocca mai `config.php`, le immagini caricate in `uploads/` e il registro email. Se la cartella non era ancora collegata a GitHub, la collega e salva prima una copia dei file in `../backup-prenota/file-prima-di-git.tar.gz`.

**Tornare indietro** alla versione di prima dell'ultimo aggiornamento (il database resta com'è):

```bash
dvor-aggiorna indietro
```

**Rimettere una copia del database** (solo se serve davvero, sovrascrive le prenotazioni attuali):

```bash
zcat /home/*/domains/prenota.osteriadvor.com/backup-prenota/database-AAAAMMGG-HHMMSS.sql.gz | mysql prenota_dvor
```

## Assistente (chatbot)

Dall'area staff, ⚙ → **Assistente**: un pulsante lo spegne e lo riaccende. Spento, gli ospiti prenotano dal calendario scegliendo giorno e orario, e il server rifiuta le richieste al chatbot. Serve la chiave `anthropic_api_key` in `config.php`; senza chiave l'assistente resta spento e il pulsante lo segnala.

## Orari settimanali

Dall'area staff, ⚙ → **Regole e offerte → Orari settimanali**: una riga per giorno con gli orari di arrivo prenotabili, per esempio `12:00-15:00, 19:00-21:30` (vuoto = chiuso, ogni 30 minuti). Si salvano con «Salva regole e orari» in `settings/main.windows` e valgono subito per la pagina, per l'assistente e per il bot WhatsApp, che legge le stesse impostazioni. Finché non si salvano restano gli orari di sempre.

## Chiudere una giornata (ferie, chiusure)

- **Un giorno:** Calendario → apri il giorno → **Chiudi giornata** (si può scrivere un motivo, solo per voi) e conferma. Per riaprire: **Riapri la giornata**.
- **Più giorni:** Calendario → **Chiudi giornate (ferie, chiusure)**: dal, al, motivo → **Chiudi questi giorni** e conferma. Sotto c'è l'elenco delle giornate chiuse in arrivo, ognuna con **Riapri**. Al massimo 62 giorni per volta.
- **Cosa fa:** pranzo e cena spariscono dalla pagina di prenotazione e dall'assistente (il giorno risulta «Chiuso»), anche se c'è un evento che apre quel giorno. Il server rifiuta le nuove prenotazioni e gli spostamenti dei clienti verso quel giorno (`closed_day`, 409) da qualsiasi canale: sito, assistente, bot WhatsApp o altro, qualunque `source` mandino e anche con un accesso staff. Passa solo l'area staff quando lo staff aggiunge un tavolo a mano («+ Nuova» e lista d'attesa mandano `staffOverride: true`). Le prenotazioni già fatte restano: lo staff le vede nel giorno e avvisa gli ospiti se serve. Dallo staff («+ Nuova», ✎ Modifica) si può ancora aggiungere un tavolo a mano, con un avviso.
- **Dove sta:** `overrides/<data>` con `day: true`, `state: "closed"` (così chi legge solo lo stato della cena la vede chiusa), `note`, `by`, `at`; se la cena era stata aperta o chiusa a mano, lo stato di prima è in `prev` e torna alla riapertura. Si legge senza login con `{"op":"getdoc","path":"overrides/AAAA-MM-GG"}`: è il controllo da fare per chi propone date da fuori (per esempio il bot WhatsApp): se `day` è `true`, quel giorno non va proposto né a pranzo né a cena. Il bot deve anche gestire la risposta `closed_day` di `add`.

## Modificare una prenotazione

- **Staff:** ogni prenotazione, nel Calendario e in «Oggi», ha il tasto **✎ Modifica**. Si cambiano giorno, ora, persone, nome, telefono, email, lingua, menù, note e stato (anche per riattivare un'annullata). La finestra avvisa se si supera la capienza o se l'orario è fuori dagli arrivi online, ma lascia salvare. La casella «Avvisa l'ospite via email» manda la mail «Spostata» o «Modificata» con il calendario aggiornato; tolta la spunta, l'ospite non riceve nulla.
- **Cliente:** in «Le tue prenotazioni» ha **✎ Modifica** e **Annulla**. Può cambiare giorno, orario, persone (fino a 20), menù e note fino all'ora della prenotazione. Vede solo gli orari ancora liberi per il nuovo numero di persone, e il server ricontrolla i posti prima di salvare. Riceve l'email «Spostata» o «Modificata», e lo staff riceve la copia a `notify_to`.
- **Da qualsiasi telefono:** ogni email all'ospite (conferma, ricevuta, spostata, modificata, promemoria) ha il pulsante **Modifica o annulla**, con un link personale firmato (`?gestisci=…`). Così il cliente gestisce la prenotazione anche da un dispositivo diverso da quello con cui ha prenotato.

## Email

- **Invio:** le email partono dal Postfix del VPS (`smtp_host` `127.0.0.1`, porta 25).
- **Messaggi automatici:** «Prenotazione confermata», «Prenotazione ricevuta» (per le cene in attesa), «Spostata», «Modificata» e «Annullata», ognuna con Google Calendar, Outlook e il file `dvor.ics`.
- **Promemoria:** 4 ore prima dell'arrivo parte all'ospite un'email «Promemoria» (le ore si cambiano dall'⚙, 0 = nessun promemoria). Non parte per chi ha prenotato o spostato dopo l'inizio della finestra, per le cene ancora in attesa e per i tavoli già arrivati. La manda `strumenti/promemoria.php`, che `aggiorna.sh` mette in cron ogni 15 minuti (`/etc/cron.d/dvor-promemoria`). Prova a mano: `sudo -u <utente> php strumenti/promemoria.php`.
- **Copia allo staff:** va a `notify_to`.
- **Se un'email non arriva:**
  - `tail prenota-data/mail.log` dice se è partita dal programma.
  - `grep <email> /var/log/maillog | tail` mostra la risposta del destinatario (`status=sent` oppure il motivo del rifiuto).
- **DNS necessario:** SPF con l'IP del VPS, DKIM (selettore `202409`), DMARC, reverse DNS `mail.osteriadvor.com` e in Postfix `smtp_helo_name = mail.osteriadvor.com`.
- **Conferme fuori da Spam e Promozioni:** le email automatiche non contengono promozioni (eventi, «scopri il sito»). Le campagne partono da un mittente diverso, `camp_from` in `config.php` (es. `novita@news.osteriadvor.com`): così Gmail non confonde le newsletter con le conferme. Per un sottodominio servono in DNS l'SPF del sottodominio e la stessa chiave DKIM su `202409._domainkey.<sottodominio>`, e il sottodominio va aggiunto a `/etc/dkim-domains.txt`.

## Annullare un evento

Area staff, ⚙ **Eventi**: accanto all'evento c'è **Annulla evento** (due clic, il secondo conferma). Succede questo:

- sull'evento compare una **striscia rossa «Cancellato»**: nella pagina di prenotazione, nella pagina dell'evento (`evento.php`), su `eventi.html` e sulla home del sito; il pulsante «Prenota» sparisce;
- il pranzo e la cena che l'evento apriva **non si possono più prenotare** (se era un giorno di chiusura, il calendario torna a dire «Chiuso»);
- sul sito principale compare un **avviso a comparsa** «Evento annullato», una volta per visita, fino al giorno dell'evento;
- le prenotazioni già fatte per quel giorno restano: l'area staff dice quante sono, e si annullano dal Calendario (il cliente riceve l'email di annullamento).

**Ripristina evento** toglie la striscia; pranzo e cena si riaprono da **Modifica**. Nel modulo c'è anche la casella «Evento cancellato».

## Evento sold out e lista d'attesa

Area staff, ⚙ **Eventi**: accanto all'evento c'è il pulsante rosso **Sold out** (c'è anche la casella nel modulo). Succede questo:

- sull'evento compare la **striscia rossa «Sold out»**: nella pagina di prenotazione, nella pagina dell'evento (`evento.php`), su `eventi.html` e sulla home del sito;
- i clienti **non possono più prenotare** il servizio dell'evento (la cena di una cena a tema, pranzo e cena se è «tutto il giorno»); il resto della giornata resta prenotabile. Lo staff può sempre aggiungere tavoli a mano;
- al posto del modulo i clienti trovano **«Iscriviti alla lista d'attesa»**: nome, telefono, email, persone e note. Ricevono un'email «Sei in lista d'attesa» (5 lingue) e lo staff riceve email e notifica;
- **se qualcuno disdice** una prenotazione di quel servizio, lo staff riceve un'email «Posto liberato» con la lista in ordine di iscrizione (e la notifica sul telefono, se attiva per le modifiche);
- in ⚙ Eventi, **Lista d'attesa (N)** mostra le persone in ordine, con telefono ed email. **Dai il posto** crea la prenotazione (il cliente riceve la conferma), **Contattato** segna che l'hai chiamato, **Togli** lo cancella dalla lista.

**Togli sold out** riapre le prenotazioni dal sito. Se c'è gente in lista, compare **✉ Avvisa la lista**: manda a tutti l'email «Si sono liberati dei posti» con il link per prenotare (chi prima arriva).

Il sito principale si aggiorna da solo con `aggiorna.sh` (lancia `strumenti/sito-eventi.php`, che aggiunge la striscia «Sold out» e il pulsante «Lista d'attesa» a `eventi.html` e alla home).

## Assistente: cosa manda la pagina

La pagina manda al server solo la conversazione dell'ospite (modo `chat` o `nudge`, lingua, messaggi, risultati del controllo posti). Le istruzioni dell'assistente, l'elenco degli strumenti, gli orari e gli eventi li scrive il server (`aiRequest()` in `api.php`), e la risposta di `site_info` la prende da `assistente-sito.json`. Così la chiave Anthropic non si può usare come chatbot generico. Limiti: 40 richieste ogni 10 minuti per indirizzo e `ai_daily` (in `config.php`, di solito 2000) richieste in 24 ore per tutti gli ospiti insieme; oltre, la pagina invita a usare il modulo.

