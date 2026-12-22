<?php
/* Osteria Dvor · prenotazioni · configurazione
   Compila questi valori sul server. Questo file non è leggibile dal browser. */
return [
  // Password del titolare: entra nell'area staff (pagina index.html#staff) con nome utente «admin» (o lasciandolo vuoto).
  // Gli altri account staff si creano dall'area staff, ⚙ Altro → Account staff.
  'staff_password' => 'CAMBIAMI',
  'staff_owner_name' => 'Titolare', // nome mostrato per l'account admin

  // Una frase segreta lunga a caso (serve per firmare l'accesso staff)
  'secret' => 'CAMBIAMI-con-una-frase-lunga-e-casuale',

  // Email: mittente e copia al ristorante
  'mail_from'      => 'prenotazioni@profumidistria.com',
  'mail_from_name' => 'Osteria Enoteca Dvor',
  'notify_to'      => 'prenotazioni@profumidistria.com', // copia allo staff di ogni prenotazione, spostamento e disdetta; più indirizzi separati da virgola
  'reply_to'       => 'info@osteriadvor.com',
  // Mittente delle campagne email (newsletter). Meglio un indirizzo diverso da mail_from,
  // es. 'novita@news.osteriadvor.com', così Gmail non mette le conferme in Promozioni. Vuoto = mail_from.
  'camp_from'      => '',

  // Link nelle email: sito del ristorante e pagina di prenotazione
  'site_url'    => 'https://www.osteriadvor.com',
  'booking_url' => 'https://prenotazioni.profumidistria.com',

  // Invio: 'smtp' (consigliato) oppure 'mail' (funzione mail() del server)
  'mail_method'   => 'smtp',
  'smtp_host'     => 'smtp.profumidistria.com',  // dal pannello dell'hosting
  'smtp_port'     => 465,                        // 465 = SSL, 587 = STARTTLS
  'smtp_secure'   => 'ssl',                      // 'ssl' oppure 'tls'
  'smtp_user'     => 'prenotazioni@profumidistria.com',
  'smtp_pass'     => '',

  // Campagne email: quante email al minuto (per non farsi segnare come spam) e dove Postfix scrive il registro (per i rimbalzi)
  'campaign_per_minute' => 40,
  'maillog' => '/var/log/maillog',

  // Database MySQL / MariaDB: in Virtualmin, Modifica database → Crea un nuovo database.
  // Utente e password sono quelli del server virtuale (o quelli indicati nella scheda «Accesso»).
  'db' => [
    'host' => 'localhost',
    'name' => 'prenota',
    'user' => '',
    'pass' => '',
  ],

  // Facoltativo: bot WhatsApp (Meta Cloud API, /opt/whatsapp-restaurant-server) per le richieste di recensione dall'area staff.
  // Indirizzo del bot (https://whatsapp.profumidistria.com, l'unico con certificato valido) e la sua BOOKING_API_KEY (da /opt/whatsapp-restaurant-server/.env). Vuoti = solo «Apri WhatsApp sul telefono».
  'wa_bot_url' => '',
  'wa_bot_key' => '',

  // Facoltativo: chat dello chef. Senza chiave la chat non compare.
  'anthropic_api_key' => '',
  'anthropic_model'   => 'claude-haiku-5-5',
  'ai_daily'          => 2000,                 // assistente: richieste massime in 24 ore per tutti gli ospiti insieme
  'campaign_model'    => 'claude-sonnet-5-5', // chi scrive le campagne email (Marketing → «Scrivi con Claude»): un modello che scrive meglio

  // Cartella del registro email (mail.log) e dei vecchi file JSON da importare. Meglio fuori dalla cartella pubblica.
  'data_dir' => __DIR__ . '/data',

  // Durata del tavolo nel file calendario (minuti)
  'hold_min' => 120,
  'timezone' => 'Europe/Rome',
];
