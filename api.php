<?php
/**
 * API dell'app "Spese di viaggio" (app personale, NON aziendale).
 * Un solo viaggio. Dati in un file JSON fuori dalla document root, con numero di versione:
 * chi salva su una versione vecchia riceve 409 e i dati aggiornati, cosi' nessuno cancella le modifiche degli altri.
 * Ogni versione salvata resta anche in versioni/ (le ultime VERSIONI_TENUTE) per poter tornare indietro.
 */
declare(strict_types=1);
error_reporting(E_ALL & ~E_DEPRECATED);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

const MAX_BYTES = 1048576;
const VERSIONI_TENUTE = 200;
$dir = getenv('SPESE_DATI') ?: '/var/lib/speseviaggio';

function esci(int $code, array $body): never {
    http_response_code($code);
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
    exit;
}

$hashFile = $dir . '/chiave.hash';
if (!is_file($hashFile)) {
    error_log('speseviaggio: manca ' . $hashFile);
    esci(500, ['errore' => 'password del viaggio non configurata sul server']);
}
// una impronta per riga: ognuno entra con la sua parola (oggi il proprio nome), senza distinguere maiuscole e minuscole
$hashes = array_values(array_filter(array_map('trim', file($hashFile) ?: [])));
$chiave = mb_strtolower(trim((string) ($_SERVER['HTTP_X_VIAGGIO_CHIAVE'] ?? '')));
$entra = false;
foreach ($hashes as $h) {
    if ($chiave !== '' && password_verify($chiave, $h)) { $entra = true; break; }
}
if (!$entra) {
    usleep(800000); // rallenta chi prova le password a raffica
    esci(401, ['errore' => 'password del viaggio errata']);
}

$file = $dir . '/viaggio.json';
$lock = fopen($dir . '/viaggio.lock', 'c');
if ($lock === false) {
    error_log('speseviaggio: lock non apribile in ' . $dir);
    esci(500, ['errore' => 'server: lock non apribile']);
}

function leggi(string $file): array {
    if (!is_file($file)) {
        return ['versione' => 0, 'aggiornato' => null, 'dati' => null];
    }
    $j = json_decode((string) file_get_contents($file), true);
    if (!is_array($j) || !isset($j['versione'])) {
        error_log('speseviaggio: file dati illeggibile ' . $file);
        esci(500, ['errore' => 'server: file dati illeggibile']);
    }
    return $j;
}

$metodo = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($metodo === 'GET') {
    flock($lock, LOCK_SH);
    $s = leggi($file);
    flock($lock, LOCK_UN);
    esci(200, $s);
}
if ($metodo !== 'POST') {
    esci(405, ['errore' => 'metodo non ammesso']);
}

$raw = file_get_contents('php://input', false, null, 0, MAX_BYTES + 1);
if ($raw === false || strlen($raw) > MAX_BYTES) {
    esci(413, ['errore' => 'dati troppo grandi']);
}
$in = json_decode($raw, true);
if (!is_array($in) || !array_key_exists('base', $in) || !is_int($in['base']) || !isset($in['dati']) || !is_array($in['dati'])) {
    esci(400, ['errore' => 'richiesta non valida']);
}
$d = $in['dati'];
foreach (['persone', 'spese', 'versamenti'] as $k) {
    if (!isset($d[$k]) || !is_array($d[$k])) {
        esci(400, ['errore' => 'manca o non e\' un elenco: ' . $k]);
    }
}
if (count($d['persone']) < 1) {
    esci(400, ['errore' => 'serve almeno un partecipante']);
}

flock($lock, LOCK_EX);
$s = leggi($file);
if ($in['base'] !== (int) $s['versione']) {
    flock($lock, LOCK_UN);
    esci(409, $s);
}
$nuovo = ['versione' => (int) $s['versione'] + 1, 'aggiornato' => date('c'), 'dati' => $d];
$json = json_encode($nuovo, JSON_UNESCAPED_UNICODE);
if ($json === false) {
    flock($lock, LOCK_UN);
    esci(400, ['errore' => 'dati non codificabili']);
}
$tmp = $file . '.tmp';
if (file_put_contents($tmp, $json) === false || !rename($tmp, $file)) {
    flock($lock, LOCK_UN);
    error_log('speseviaggio: scrittura non riuscita in ' . $dir);
    esci(500, ['errore' => 'server: scrittura non riuscita']);
}
$dv = $dir . '/versioni';
if (!is_dir($dv) && !mkdir($dv, 0750)) {
    error_log('speseviaggio: cartella versioni non creata');
} elseif (file_put_contents(sprintf('%s/v%06d.json', $dv, $nuovo['versione']), $json) === false) {
    error_log('speseviaggio: copia della versione ' . $nuovo['versione'] . ' non scritta');
} else {
    $vs = glob($dv . '/v*.json') ?: [];
    if (count($vs) > VERSIONI_TENUTE) {
        sort($vs);
        foreach (array_slice($vs, 0, count($vs) - VERSIONI_TENUTE) as $v) {
            unlink($v);
        }
    }
}
flock($lock, LOCK_UN);
esci(200, ['versione' => $nuovo['versione'], 'aggiornato' => $nuovo['aggiornato']]);
