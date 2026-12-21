<?php
/* Osteria Dvor · copie piccole (uploads/t/, 640 px) delle immagini già caricate, per le schede degli eventi.
   Le immagini originali non vengono toccate. Si può rilanciare: fa solo quelle che mancano. Lo lancia aggiorna.sh.
   Uso: php strumenti/miniature.php */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DVOR_NO_REQUEST', true);
require __DIR__ . '/../api.php';
if (!function_exists('imagecreatetruecolor')) { echo "PHP senza GD: niente copie piccole, la pagina usa le immagini grandi.\n"; exit(0); }
$dir = __DIR__ . '/../uploads'; $n = 0;
foreach (glob($dir . '/*.{jpg,jpeg,png,webp}', GLOB_BRACE) ?: [] as $f) {
  if (is_file($dir . '/t/' . basename($f))) continue;
  imgPrepare($f, false); if (is_file($dir . '/t/' . basename($f))) $n++;
}
echo "Copie piccole delle immagini: $n nuove.\n";
