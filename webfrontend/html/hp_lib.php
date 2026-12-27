<?php
/**
 * HomePod4Lox - Bibliothek (Oberflaeche und Endpunkt). Kein Dauerdienst: der Endpunkt legt einen Auftrag ab und startet
 * bin/hp_ausgabe.py --lauf; ohne Auftrag laeuft nichts. Der unangemeldete Endpunkt legt keine Konfiguration an.
 * Ansagetexte stehen nur im Auftrag (data/warteschlange, 0600), nie im Protokoll. Adressen nur in data/geraete.json (0600).
 * Praefix 'hp_', weil LBWeb::lbheader() SDK-Globale setzt ($cfg, $p). PHP 7.4, 8.4, 8.5.
 */

if (!function_exists('hp_e')) {
    function hp_e($s)
    {
        return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    }
}

/* 0.9.6: Das gemeinsame Sicherungsmodul (Abschrift von Werkzeuge/gemeinsam/sicherung.php, Auftrag des Hausherrn
 * 12.11.2026): Einstellungen sichern und zurueckspielen nach denselben Regeln wie in den anderen Linien. Es legt beim
 * Laden nur Funktionen an und antwortet bei direktem Aufruf mit 403. Die Beschreibung dieser Linie steht in
 * hp_sicherung_beschreibung(). */
require_once __DIR__ . '/sicherung.php';
require_once __DIR__ . '/schaubild.php';
require_once __DIR__ . '/gesund.php';

/* Feste Groessen an EINER Stelle. */
define('HP_TEXT_MAX', 1000);
define('HP_GLEICH_S', 30);            // gleicher Text an dasselbe Ziel: nicht wiederholen
define('HP_SCHLANGE_MAX', 20);        // Auftraege in der Warteschlange
define('HP_PROBE_S', 1.5);            // Erreichbarkeit je Geraet
define('HP_PROBE_GESAMT_S', 4.0);     // und insgesamt; danach entscheidet der Lauf
define('HP_SUCHE_FRIST_S', 6);        // Geraetesuche vom Knopf
define('HP_SUCHE_ANSTOSS_S', 300);    // Geraetesuche im Hintergrund hoechstens alle 5 min
define('HP_WARTET_S', 1200);          // Healthcheck: ein Auftrag liegt laenger als LAUF_MAX_S in hp_ausgabe.py
define('HP_LOG_MAX', 262144);
define('HP_LOG_REST', 1500);
define('HP_MARKE_MAX_S', 3600);       // Upgrade-Marke: aelter zaehlt nicht

/* Der Installer ersetzt nur in bestimmten Dateien; die Wurzel wird gemessen, nicht verdrahtet. */
function hp_wurzel_ermitteln()
{
    $d = __DIR__;
    for ($i = 0; $i < 8; $i++) {
        if (is_dir($d . '/config/plugins') && is_dir($d . '/webfrontend') && is_file($d . '/config/system/general.json')) {
            return $d;
        }
        $eltern = dirname($d);
        if ($eltern === $d) { break; }
        $d = $eltern;
    }
    return '';
}

function hp_lbhome()
{
    $h = getenv('LBHOMEDIR');
    if ($h && is_dir($h . '/config/plugins') && is_dir($h . '/data/plugins') && is_file($h . '/config/system/general.json')) {
        return rtrim($h, '/');
    }
    return hp_wurzel_ermitteln();
}

/**
 * Pfade der Anlage nur, wenn diese Bibliothek dort installiert liegt oder LBHOMEDIR UND LBPPLUGINDIR ausdruecklich gesetzt
 * sind (Pruefwerkzeuge). Sonst Archivmodus: alles im eigenen Ordner.
 */
function hp_paths()
{
    static $p = null;
    if ($p !== null) {
        return $p;
    }
    $home = hp_lbhome();
    $dir = basename(dirname(__FILE__));
    $lbp = basename(rtrim((string) getenv('LBPPLUGINDIR'), '/'));
    $lbp_gilt = ($lbp !== '' && !in_array($lbp, array('.', '..', '/', 'html', 'htmlauth', 'bin', 'plugins', 'webfrontend'), true));
    if ($lbp_gilt) {
        $dir = $lbp;
    } elseif (in_array($dir, array('', '.', '/', 'html', 'bin', 'plugins'), true)) {
        $dir = 'homepod4lox';
    }
    if ($home !== '') {
        $soll = @realpath($home . '/webfrontend/html/plugins/' . basename(__DIR__));
        $ist = @realpath(__DIR__);
        $installiert = ($soll !== false && $ist !== false && $soll === $ist);
        $ausdruecklich = $lbp_gilt && $home === rtrim((string) getenv('LBHOMEDIR'), '/');
        if (!$installiert && !$ausdruecklich) {
            $home = '';
        }
    }
    if ($home !== '') {
        $p = array(
            'home'      => $home,
            'plugin'    => $dir,
            'configdir' => $home . '/config/plugins/' . $dir,
            'config'    => $home . '/config/plugins/' . $dir . '/homepod4lox.cfg',
            'zweit'     => $home . '/config/plugins/' . $dir . '.backup.cfg',
            'datadir'   => $home . '/data/plugins/' . $dir,
            'marke'     => $home . '/data/plugins/' . $dir . '.upgrade_laeuft',
            'venv'      => $home . '/data/plugins/' . $dir . '.venv',
            'bindir'    => $home . '/bin/plugins/' . $dir,
            'logdir'    => $home . '/log/plugins/' . $dir,
            'log'       => $home . '/log/plugins/' . $dir . '/homepod4lox.log',
            'lang'      => $home . '/templates/plugins/' . $dir . '/lang',
        );
    } else {
        $basis = dirname(dirname(__DIR__));
        $p = array(
            'home'      => '',
            'plugin'    => $dir,
            'configdir' => $basis . '/config',
            'config'    => $basis . '/config/homepod4lox.cfg',
            'zweit'     => $basis . '/config/homepod4lox.backup.cfg',
            'datadir'   => $basis . '/data',
            'marke'     => $basis . '/data.upgrade_laeuft',
            'venv'      => $basis . '/data.venv',
            'bindir'    => $basis . '/bin',
            'logdir'    => $basis . '/log',
            'log'       => $basis . '/log/homepod4lox.log',
            'lang'      => $basis . '/templates/lang',
        );
    }
    return $p;
}

/* ==================================================================
 * Sprache
 * ================================================================== */

function hp_sprache()
{
    $s = 'de';
    if (class_exists('LBSystem', false) && method_exists('LBSystem', 'lblanguage')) {
        $s = LBSystem::lblanguage();
    } elseif (getenv('LBLANG')) {
        $s = getenv('LBLANG');
    }
    $s = strtolower(substr((string) $s, 0, 2));
    return in_array($s, array('de', 'en'), true) ? $s : 'en';
}

function hp_t($schluessel)
{
    static $texte = null;
    if ($texte === null) {
        $pfad = hp_paths()['lang'];
        if (!is_dir($pfad)) {
            $pfad = dirname(dirname(__DIR__)) . '/templates/lang';
        }
        $texte = @parse_ini_file($pfad . '/language_' . hp_sprache() . '.ini', true, INI_SCANNER_RAW);
        if (!is_array($texte)) {
            $texte = array();
        }
        $rueck = @parse_ini_file($pfad . '/language_en.ini', true, INI_SCANNER_RAW);
        if (is_array($rueck)) {
            $texte = array_replace_recursive($rueck, $texte);
        }
        foreach ($texte as $ab => $paare) {
            if (!is_array($paare)) {
                continue;
            }
            foreach ($paare as $s => $w) {
                $texte[$ab][$s] = trim((string) $w, '"');
            }
        }
    }
    $teile = array_pad(explode('.', (string) $schluessel, 2), 2, '');
    return isset($texte[$teile[0]][$teile[1]]) ? $texte[$teile[0]][$teile[1]] : (string) $schluessel;
}

/* ==================================================================
 * Protokoll
 * ================================================================== */

function hp_log($text)
{
    $p = hp_paths();
    if (!is_dir($p['logdir'])) {
        @mkdir($p['logdir'], 0775, true);
    }
    clearstatcache(true, $p['log']);
    if (is_file($p['log']) && filesize($p['log']) > HP_LOG_MAX) {
        $rest = array_slice(file($p['log'], FILE_IGNORE_NEW_LINES) ?: array(), -HP_LOG_REST);
        @file_put_contents($p['log'], implode("\n", $rest) . "\n");
    }
    @file_put_contents($p['log'], date('Y-m-d H:i:s') . ' INFO    ' . $text . "\n", FILE_APPEND);
}

/** Fehlerausgabe der Hintergrundlaeufe: liegt auf der Ramdisk, deshalb gekappt. */
function hp_lauf_err_kappen()
{
    $f = hp_paths()['logdir'] . '/lauf.err';
    clearstatcache(true, $f);
    if (is_file($f) && filesize($f) > HP_LOG_MAX) {
        $rest = array_slice(file($f, FILE_IGNORE_NEW_LINES) ?: array(), -HP_LOG_REST);
        @file_put_contents($f, implode("\n", $rest) . "\n");
    }
}

function hp_lauf_err_ende($anzahl)
{
    $f = hp_paths()['logdir'] . '/lauf.err';
    if (!is_file($f) || !is_readable($f)) {
        return array();
    }
    $z = file($f, FILE_IGNORE_NEW_LINES);
    return is_array($z) ? array_slice($z, -$anzahl) : array();
}

function hp_log_ende($anzahl)
{
    $f = hp_paths()['log'];
    if (!is_file($f) || !is_readable($f)) {
        return array();
    }
    $z = file($f, FILE_IGNORE_NEW_LINES);
    return is_array($z) ? array_slice($z, -$anzahl) : array();
}

/* ==================================================================
 * Konfiguration: Zeilen schluessel="wert" wie Chromecast 4 Lox NG, damit das Sprachmodul das Sprechtoken lesen kann
 * ================================================================== */

function hp_vorgaben()
{
    return array(
        'sprechen_ein'    => '1',       // ab Werk ein (Entscheidung des Hausherrn 01.11.2026); ohne Geraet geschieht nichts
        'sprechtoken'     => '',
        'sprechen_geraet' => '',
        'sprechen_stunde' => '60',
        'laut'            => '-1',      // -1: Lautstaerke des HomePod nicht verstellen
        'laut_max'        => '100',
        'quelle'          => 'lokal',   // lokal (espeak-ng) oder google
        'sprache'         => 'de',
        'vorlauf_ms'      => '500',
        'verfall_s'       => '120',
        'alle_airplay'    => '0',       // andere AirPlay-Lautsprecher anbieten
        'schaubild_takt'    => '10',
        'schaubild_steuern' => '0',
        'aktionstoken'    => '',
    );
}

/** Formular- und Sicherungspruefung: '' oder der Sprachschluessel der Beanstandung. Nie zurechtbiegen. */
function hp_wert_pruefen($k, $w)
{
    if (!is_string($w)) {
        return 'EINST.F_WERT';
    }
    switch ($k) {
        case 'sprechen_ein':
        case 'alle_airplay':
        case 'schaubild_steuern':
            return ($w === '0' || $w === '1') ? '' : 'EINST.F_WERT';
        case 'schaubild_takt':
            return (preg_match('/^[0-9]{1,2}\z/', $w) && (int) $w >= 5 && (int) $w <= 60) ? '' : 'SCHAUBILD.BLOCK_TAKT';
        case 'sprechen_stunde':
            return (preg_match('/^[0-9]{2,3}\z/', $w) && (int) $w >= 10 && (int) $w <= 240) ? '' : 'EINST.F_STUNDE';
        case 'laut':
            // Wie im Sprachmodul: 0 waere stumm und meldete trotzdem OK=1.
            return ($w === '-1' || (preg_match('/^[0-9]{1,3}\z/', $w) && (int) $w >= 1 && (int) $w <= 100)) ? '' : 'EINST.F_LAUT';
        case 'laut_max':
            return (preg_match('/^[0-9]{1,3}\z/', $w) && (int) $w >= 1 && (int) $w <= 100) ? '' : 'EINST.F_LAUT_MAX';
        case 'quelle':
            return in_array($w, array('lokal', 'google'), true) ? '' : 'EINST.F_QUELLE';
        case 'sprache':
            return preg_match('/^[a-z]{2,3}(-[a-z0-9]{1,8})?\z/', $w) ? '' : 'EINST.F_SPRACHE';
        case 'vorlauf_ms':
            return (preg_match('/^[0-9]{1,4}\z/', $w) && (int) $w <= 3000) ? '' : 'EINST.F_VORLAUF';
        case 'verfall_s':
            return (preg_match('/^[0-9]{2,3}\z/', $w) && (int) $w >= 30 && (int) $w <= 600) ? '' : 'EINST.F_VERFALL';
        case 'sprechen_geraet':
            return ($w === '' || hp_geraetename_ok($w)) ? '' : 'EINST.F_GERAET';
        case 'sprechtoken':
            return ($w === '' || hp_token_taugt($w)) ? '' : 'EINST.F_TOKEN';
        case 'aktionstoken':
            return ($w === '' || preg_match('/^[a-f0-9]{32,128}\z/', $w)) ? '' : 'EINST.F_WERT';
    }
    return 'EINST.F_WERT';
}

function hp_geraetename_ok($w)
{
    return is_string($w) && $w !== '' && strlen($w) <= 200 && preg_match('//u', $w) === 1 && !preg_match('/[\x00-\x1F\x7F"]/', $w)
        && trim($w) === $w;
}

function hp_token_taugt($t)
{
    return is_string($t) && preg_match('/^[A-Za-z0-9_-]{16,128}\z/', $t) === 1;
}

/** Rein: Zeilen zu Feld. Fremdes wird ignoriert; was fehlt, ergaenzt der Aufrufer aus den Vorgaben. */
function hp_cfg_aus_text($roh)
{
    $aus = array();
    if (!is_string($roh)) {
        return $aus;
    }
    foreach (preg_split('/\r?\n/', $roh) as $z) {
        if (preg_match('/^\s*([a-z_]+)\s*=\s*"?(.*?)"?\s*\z/', $z, $t)) {
            $aus[$t[1]] = $t[2];
        }
    }
    return $aus;
}

function hp_cfg_als_text(array $cfg)
{
    $z = array('# HomePod4Lox - Einstellungen. Bitte ueber die Oberflaeche aendern. Enthaelt Token: Rechte 0600.');
    foreach (array_keys(hp_vorgaben()) as $k) {
        $z[] = $k . '="' . str_replace(array('"', "\r", "\n"), '', (string) (isset($cfg[$k]) ? $cfg[$k] : '')) . '"';
    }
    return implode("\n", $z) . "\n";
}

/** ok, leer (Datei fehlt oder traegt nichts), kaputt (Zeichen, aber kein Schluessel), zweitschrift (eben wiederhergestellt). */
function hp_config_lage($setzen = null)
{
    static $lage = 'ok';
    if ($setzen !== null) {
        $lage = $setzen;
    }
    return $lage;
}

/**
 * Lesen und vervollstaendigen; ein fehlerhafter Wert wird durch die Vorgabe ersetzt und das gemeldet (hp_config_lage).
 * $heilen=false schreibt nichts (unangemeldeter Endpunkt).
 */
function hp_config($heilen = true)
{
    $p = hp_paths();
    $vorg = hp_vorgaben();
    $roh = is_file($p['config']) ? @file_get_contents($p['config']) : '';
    $roh = $roh === false ? '' : $roh;
    $w = hp_cfg_aus_text($roh);
    $traegt = array_intersect_key($w, $vorg);
    hp_config_lage($traegt ? 'ok' : (trim($roh) === '' ? 'leer' : 'kaputt'));
    $zweit = is_file($p['zweit']) ? (string) @file_get_contents($p['zweit']) : '';
    $anfang = strlen($roh) < strlen($zweit) && strncmp($zweit, $roh, strlen($roh)) === 0;
    if (((empty($traegt['aktionstoken']) && empty($traegt['sprechtoken'])) || $anfang) && $heilen && $zweit !== '') {
        // Selbstheilung nach Inhalt: nur wenn die Zweitschrift wirklich Einstellungen traegt
        $z = hp_cfg_aus_text($zweit);
        if (array_intersect_key($z, $vorg) && (!empty($z['aktionstoken']) || !empty($z['sprechtoken']))) {
            $traegt = array_intersect_key($z, $vorg);
            hp_config_lage('zweitschrift');
            hp_log('Konfiguration aus der Zweitschrift wiederhergestellt.');
            hp_config_speichern($traegt + $vorg, false);     // Heilung: ausdruecklich, kein "Dateiwert behalten"
        }
    }
    $cfg = $vorg;
    foreach ($vorg as $k => $v) {
        if (isset($traegt[$k]) && hp_wert_pruefen($k, $traegt[$k]) === '') {
            $cfg[$k] = $traegt[$k];
        } elseif ($k === 'aktionstoken' && isset($traegt[$k]) && is_string($traegt[$k]) && $traegt[$k] !== '') {
            /* 0.9.10 (Lade-Beanstandungen, Regeln/05): ein vorhandenes Aktionstoken bleibt, auch ein formwidriges - es
             * wird gemeldet (hp_lade_beanstandungen()). Bis 0.9.9 galt hier die Vorgabe '', und hp_config_vervollstaendigen()
             * wuerfelte beim naechsten Oeffnen ein neues: jede Adresse im Miniserver bekam 403. */
            $cfg[$k] = $traegt[$k];
        }
    }
    return $cfg;
}

function hp_datei_schreiben($pfad, $inhalt, $rechte = 0600)
{
    $tmp = $pfad . '.neu' . getmypid();
    // Rechte VOR dem Inhalt: die Zweitschrift liegt in einem Ordner, den alle lesen duerfen.
    if (@file_put_contents($tmp, '') === false) {
        return false;
    }
    if (!@chmod($tmp, $rechte) || @file_put_contents($tmp, $inhalt, LOCK_EX) !== strlen($inhalt)) {
        @unlink($tmp);
        return false;
    }
    if (!@rename($tmp, $pfad)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

function hp_config_speichern(array $cfg, $lade_behalten = true)
{
    $p = hp_paths();
    /* 0.9.10 (Lade-Beanstandungen, Regeln/05, Entscheidung des Hausherrn "Dateiwert behalten"): ein beim Laden
     * beanstandetes Feld, das der neue Stand nicht geaendert hat, behaelt seinen gespeicherten Wert. Nicht beim
     * Zurueckspielen, nicht bei der Heilung aus der Zweitschrift und nicht beim Knopf "Angezeigte Werte uebernehmen". */
    if ($lade_behalten) { $cfg = hp_lade_behalten($cfg); }
    if (!is_dir($p['configdir']) && !@mkdir($p['configdir'], 0700, true)) {
        return false;
    }
    $text = hp_cfg_als_text($cfg);
    if (!hp_datei_schreiben($p['config'], $text)) {
        return false;
    }
    hp_datei_schreiben($p['zweit'], $text);
    return true;
}

function hp_token_erzeugen()
{
    return bin2hex(random_bytes(16));
}

/**
 * Beide Token entstehen einmal, nur in der angemeldeten Oberflaeche und in postinstall.sh, nie am Endpunkt.
 *
 * Seit 0.9.4 (Regeln/05 "Die Konfiguration wird vervollstaendigt, nicht nur ergaenzt"): danach werden fehlende
 * Schluessel EINMAL mit ihrer Vorgabe als Zeile schluessel="wert" an homepod4lox.cfg angehaengt. Bis 0.9.3 ergaenzte
 * hp_config() sie nur im Speicher. Bauform BLE-Scanner 1.3.40: die Zeilen der Datei bleiben unveraendert stehen,
 * auch fremde und solche mit einem Wert, den hp_config() verwirft; kein Neubau ueber hp_cfg_als_text().
 * - Nur mit LoxBerry-Wurzel, nicht waehrend einer Aktualisierung (hp_upgrade_laeuft()), nur wenn die Datei ein
 *   gueltiges, nicht leeres aktionstoken traegt (eine Datei ohne ist Sache des ersten Speicherns bzw. der
 *   Selbstheilung), nur wenn etwas fehlt - damit bleibt es bei einem Schreibvorgang.
 * - Lese-Regel: ein FEHLENDES sprechtoken heisst "nie gesetzt", und die Oberflaeche erzeugt es (oben); ein leeres
 *   hiesse "bewusst geleert". Es wird deshalb nie als leere Zeile nachgetragen.
 * - Geschrieben wie beim Speichern: hp_datei_schreiben(), 0600, Zweitschrift mit demselben Inhalt. Eine
 *   Protokollzeile mit den Namen, nie Werte.
 * $token_erzeugen = false (bin/hp_vervollstaendigen.php aus postupgrade.sh): kein Token entsteht, nur der Nachtrag.
 * $ergebnis: array('stand' => ohne_wurzel|token|ruht|ohne_datei|ohne_merkwort|vollstaendig|ergaenzt|fehler,
 *                  'schluessel' => array(...)).
 */
function hp_config_vervollstaendigen(array $cfg, $token_erzeugen = true, &$ergebnis = null)
{
    $ergebnis = array('stand' => 'ohne_wurzel', 'schluessel' => array());
    $p = hp_paths();
    if ($p['home'] === '') {
        return $cfg;
    }
    $roh = is_file($p['config']) ? hp_cfg_aus_text((string) @file_get_contents($p['config'])) : array();
    $neu = false;
    /* Begruendete Abweichung von Regeln/05 "neu nur, wenn der Schluessel fehlt" (Entscheidung des Hausherrn
     * 24.11.2026, Lade-Beanstandungen Punkt 1): ein LEERES Token erzeugt hier ein neues, weil das Formularmerkmal
     * (hp_formtoken()) am Token haengt. Ein vorhandenes, auch formwidriges Token bleibt (hp_config()). */
    if ($token_erzeugen && (string) $cfg['aktionstoken'] === '') {
        $cfg['aktionstoken'] = hp_token_erzeugen();
        $neu = true;
    }
    if ($token_erzeugen && !array_key_exists('sprechtoken', $roh)) {
        $cfg['sprechtoken'] = hp_token_erzeugen();
        $neu = true;
    }
    if ($neu) {
        // hp_cfg_als_text() schreibt jeden Schluessel der Vorgaben: danach fehlt keiner mehr.
        hp_config_speichern($cfg);
        $ergebnis = array('stand' => 'token', 'schluessel' => array());
        return $cfg;
    }
    if (hp_upgrade_laeuft()) {
        $ergebnis = array('stand' => 'ruht', 'schluessel' => array());
        return $cfg;
    }
    clearstatcache(true, $p['config']);
    if (!is_file($p['config'])) {
        $ergebnis = array('stand' => 'ohne_datei', 'schluessel' => array());
        return $cfg;
    }
    $text = @file_get_contents($p['config']);
    $da = is_string($text) ? hp_cfg_aus_text($text) : array();
    if (!isset($da['aktionstoken']) || $da['aktionstoken'] === '') {
        $ergebnis = array('stand' => 'ohne_merkwort', 'schluessel' => array());
        return $cfg;
    }
    $fehlend = array();
    foreach (hp_vorgaben() as $k => $w) {
        if (!array_key_exists($k, $da) && $k !== 'sprechtoken') {
            $fehlend[$k] = $w;
        }
    }
    if (!$fehlend) {
        $ergebnis = array('stand' => 'vollstaendig', 'schluessel' => array());
        return $cfg;
    }
    $eol = (strpos($text, "\r\n") !== false) ? "\r\n" : "\n";
    if ($text !== '' && substr($text, -1) !== "\n") {
        $text .= $eol;
    }
    foreach ($fehlend as $k => $w) {
        $text .= $k . '="' . str_replace(array('"', "\r", "\n"), '', (string) $w) . '"' . $eol;
    }
    if (!hp_datei_schreiben($p['config'], $text)) {
        hp_log('Konfiguration NICHT vervollstaendigt: homepod4lox.cfg liess sich nicht schreiben ('
            . count($fehlend) . ' fehlende Schluessel).');
        $ergebnis = array('stand' => 'fehler', 'schluessel' => array_keys($fehlend));
        return $cfg;
    }
    hp_datei_schreiben($p['zweit'], $text);
    hp_log('Konfiguration vervollstaendigt - ' . count($fehlend) . ' fehlende Vorgaben in homepod4lox.cfg geschrieben: '
        . implode(', ', array_keys($fehlend)));
    $ergebnis = array('stand' => 'ergaenzt', 'schluessel' => array_keys($fehlend));
    return $cfg;
}

function hp_formtoken(array $cfg)
{
    $t = trim((string) $cfg['aktionstoken']);
    return $t === '' ? '' : hash_hmac('sha256', 'formular-v1', $t);
}

function hp_fassung()
{
    $p = hp_paths();
    foreach (array($p['home'] !== '' ? $p['home'] . '/config/plugins/' . $p['plugin'] . '/plugin.cfg' : '',
                   dirname(dirname(__DIR__)) . '/plugin.cfg') as $f) {
        if ($f !== '' && is_file($f) && preg_match('/^VERSION=(.+)$/m', (string) @file_get_contents($f), $t)) {
            return trim($t[1]);
        }
    }
    if ($p['home'] !== '') {
        $db = $p['home'] . '/data/system/plugindatabase.json';
        $d = is_file($db) ? json_decode((string) @file_get_contents($db), true) : null;
        if (is_array($d) && isset($d['plugins']) && is_array($d['plugins'])) {
            foreach ($d['plugins'] as $e) {
                if (is_array($e) && isset($e['folder'], $e['version']) && $e['folder'] === $p['plugin']) {
                    return (string) $e['version'];
                }
            }
        }
    }
    return '';
}

/* ==================================================================
 * Geraete und Bibliothek
 * ================================================================== */

function hp_geraete_alle()
{
    $f = hp_paths()['datadir'] . '/geraete.json';
    $d = is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;
    return (is_array($d) && isset($d['geraete']) && is_array($d['geraete'])) ? $d['geraete'] : array();
}

function hp_geraete_stand()
{
    $f = hp_paths()['datadir'] . '/geraete.json';
    $d = is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;
    return (is_array($d) && isset($d['stand'])) ? (int) $d['stand'] : 0;
}

/** Die Geraete, die das Plugin anbietet: HomePods, mit dem Haken auch andere AirPlay-Lautsprecher. */
function hp_geraete(array $cfg)
{
    $aus = array();
    foreach (hp_geraete_alle() as $g) {
        if (!is_array($g) || empty($g['id']) || !isset($g['name']) || !is_string($g['name'])) {
            continue;
        }
        if (!empty($g['homepod']) || (string) $cfg['alle_airplay'] === '1') {
            $aus[] = $g;
        }
    }
    return $aus;
}

function hp_name_klein($s)
{
    $s = trim((string) $s);
    return function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
}

/**
 * Rein: Ziel(e) zu einem Namen. Rueckgabe array('ziele'=>Liste, 'fehlt'=>Name|'') Ein Name mit Komma wird zuerst als Ganzes
 * gesucht. Unbekannt: nie ein Rueckfall auf "alle".
 */
function hp_ziele_finden($wunsch, array $geraete)
{
    $wunsch = trim((string) $wunsch);
    if (hp_name_klein($wunsch) === 'alle') {
        return array('ziele' => $geraete, 'fehlt' => '');
    }
    $index = array();
    foreach ($geraete as $g) {
        $index[hp_name_klein($g['name'])] = $g;
    }
    $k = hp_name_klein($wunsch);
    if (isset($index[$k])) {
        return array('ziele' => array($index[$k]), 'fehlt' => '');
    }
    $ziele = array();
    foreach (explode(',', $wunsch) as $teil) {
        $k = hp_name_klein($teil);
        if ($k === '') {
            continue;
        }
        if (!isset($index[$k])) {
            return array('ziele' => array(), 'fehlt' => trim($teil));
        }
        $ziele[$index[$k]['id']] = $index[$k];
    }
    return array('ziele' => array_values($ziele), 'fehlt' => $ziele ? '' : $wunsch);
}

/** Eigene Quotierung: escapeshellarg streicht unter PHP 7.4 mit LC_CTYPE=C alles ausser ASCII. */
function hp_shell_arg($s)
{
    return "'" . str_replace("'", "'\\''", (string) $s) . "'";
}

function hp_python()
{
    return hp_paths()['venv'] . '/bin/python3';
}

/** Liegt die Bibliothek da? Nur der Blick auf die Platte; geladen wird sie im Reiter Test. */
function hp_bibliothek_da()
{
    if (!is_file(hp_python())) {
        return false;
    }
    return (bool) glob(hp_paths()['venv'] . '/lib/python*/site-packages/pyatv/__init__.py');
}

function hp_upgrade_laeuft()
{
    $m = hp_paths()['marke'];
    if (!is_file($m)) {
        return false;
    }
    $t = trim((string) @file_get_contents($m));
    $jetzt = time();
    // preg_match statt der ctype-Funktion seit 0.9.5 (Regeln/03: ctype ist nicht garantiert geladen; ohne sie galt die
    // Marke unter PHP 7.4 nie, und unter PHP 8 endete jeder Aufruf bei liegender Marke mit "undefined function").
    return preg_match('/^[0-9]+\z/', $t) === 1 && $jetzt - (int) $t >= -300 && $jetzt - (int) $t <= HP_MARKE_MAX_S;
}

function hp_umgebung()
{
    $p = hp_paths();
    return 'env LBHOMEDIR=' . hp_shell_arg($p['home']) . ' LBPPLUGINDIR=' . hp_shell_arg($p['plugin']) . ' PYTHONIOENCODING=utf-8 ';
}

/** Lauf im Hintergrund starten: eigene Sitzung, nichts haengt am Webserver. true: gestartet. */
function hp_hintergrund($argumente)
{
    $p = hp_paths();
    if ($p['home'] === '' || !function_exists('exec') || !is_file(hp_python())) {
        return false;
    }
    if (!is_dir($p['logdir'])) {
        @mkdir($p['logdir'], 0775, true);
    }
    hp_lauf_err_kappen();
    $befehl = 'nohup setsid nice -n 5 ' . hp_umgebung() . hp_shell_arg(hp_python()) . ' -B '
        . hp_shell_arg($p['bindir'] . '/hp_ausgabe.py') . ' ' . $argumente
        . ' >/dev/null 2>>' . hp_shell_arg($p['logdir'] . '/lauf.err') . ' </dev/null &';
    $aus = array();
    $rc = 1;
    @exec($befehl, $aus, $rc);
    return $rc === 0;
}

/** Geraete im Hintergrund neu suchen, hoechstens alle 5 Minuten: etwa, wenn der HomePod eine neue Adresse bekam. */
function hp_suche_anstossen()
{
    $f = hp_paths()['datadir'] . '/suche_anstoss';
    $t = is_file($f) ? (int) @filemtime($f) : 0;
    if (time() - $t < HP_SUCHE_ANSTOSS_S) {
        return false;
    }
    @touch($f);
    return hp_hintergrund('--suchen --frist ' . (int) HP_SUCHE_FRIST_S);
}

/** Blockierend mit Frist (Knoepfe im Reiter Test). Rueckgabe array(Rueckgabewert, erste Zeile). */
function hp_ausgabe_warten($argumente, $frist)
{
    $p = hp_paths();
    if ($p['home'] === '' || !function_exists('exec') || !is_file(hp_python())) {
        return array(127, 'BIBLIOTHEK;OK=0;GRUND=BIBLIOTHEK_FEHLT');
    }
    $aus = array();
    $rc = 1;
    @exec('timeout -k 3 ' . (int) $frist . ' ' . hp_umgebung() . hp_shell_arg(hp_python()) . ' -B '
        . hp_shell_arg($p['bindir'] . '/hp_ausgabe.py') . ' ' . $argumente . ' 2>/dev/null', $aus, $rc);
    return array($rc, isset($aus[0]) ? (string) $aus[0] : '');
}

/** Rein: Feldzeile KOPF;A=1;B=2 zu Feld. */
function hp_felder($zeile)
{
    $aus = array();
    foreach (explode(';', (string) $zeile) as $t) {
        $g = explode('=', $t, 2);
        if (count($g) === 2) {
            $aus[$g[0]] = $g[1];
        }
    }
    return $aus;
}

function hp_lauf_aktiv()
{
    $f = hp_paths()['datadir'] . '/lauf.sperre';
    if (!is_file($f)) {
        return false;
    }
    $h = @fopen($f, 'a');
    if (!$h) {
        return false;
    }
    $frei = @flock($h, LOCK_EX | LOCK_NB);
    if ($frei) {
        flock($h, LOCK_UN);
    }
    fclose($h);
    return !$frei;
}

function hp_letzte()
{
    $f = hp_paths()['datadir'] . '/letzte.json';
    $d = is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;
    return is_array($d) ? $d : array();
}

/* ==================================================================
 * Endpunkt
 * ================================================================== */

function hp_ist_lokal($wer)
{
    return in_array($wer, array('127.0.0.1', '::1'), true);
}

function hp_zeile($kopf, array $f)
{
    $t = array($kopf);
    foreach ($f as $k => $v) {
        $t[] = $k . '=' . str_replace(array(';', "\r", "\n"), ' ', (string) $v);
    }
    return implode(';', $t);
}

/** Rein: darf in dieser Stunde noch gesprochen werden, ist der Text gleich? $stand wird fortgeschrieben. Rueckgabe GRUND|''. */
function hp_bremse(array &$stand, $schluessel, $grenze, $jetzt)
{
    $st = (isset($stand['stunde']) && is_array($stand['stunde'])) ? $stand['stunde'] : array();
    $gl = (isset($stand['gleich']) && is_array($stand['gleich'])) ? $stand['gleich'] : array();
    $st = array_values(array_filter($st, function ($t) use ($jetzt) { return is_int($t) && $jetzt - $t < 3600; }));
    $gl = array_filter($gl, function ($t) use ($jetzt) { return is_int($t) && $jetzt - $t < HP_GLEICH_S; });
    $stand['stunde'] = $st;
    $stand['gleich'] = $gl;
    if (isset($gl[$schluessel])) {
        return 'UNVERAENDERT';
    }
    if (count($st) >= $grenze) {
        return 'STUNDENGRENZE';
    }
    $stand['stunde'][] = $jetzt;
    $stand['gleich'][$schluessel] = $jetzt;
    return '';
}

/** Eine nicht eingereihte Ansage zaehlt nicht: sonst antwortete die Wiederholung OK=1 UNVERAENDERT, und nichts wuerde gesprochen. */
function hp_bremse_vergessen($datei, $schluessel, $zeit)
{
    $h = @fopen($datei, 'c+');
    if (!$h) {
        return;
    }
    flock($h, LOCK_EX);
    $stand = json_decode((string) stream_get_contents($h), true);
    if (is_array($stand)) {
        unset($stand['gleich'][$schluessel]);
        if (isset($stand['stunde']) && is_array($stand['stunde'])) {
            $i = array_search($zeit, $stand['stunde'], true);
            if ($i !== false) {
                array_splice($stand['stunde'], $i, 1);
            }
        }
        ftruncate($h, 0);
        rewind($h);
        fwrite($h, (string) json_encode($stand));
        fflush($h);
    }
    flock($h, LOCK_UN);
    fclose($h);
}

/** Die Erreichbarkeit der Ziele. Rein bis auf $probe (Adresse, Port, Frist -> bool). Rueckgabe array(erreichbar, Zahl offline). */
function hp_ziele_proben(array $ziele, $probe, $gesamt = HP_PROBE_GESAMT_S)
{
    $da = array();
    $weg = 0;
    $beginn = microtime(true);
    foreach ($ziele as $g) {
        if (microtime(true) - $beginn >= $gesamt) {
            $da[] = $g;     // Budget verbraucht: nicht als ausgefallen melden, was niemand gemessen hat - der Lauf entscheidet
            continue;
        }
        $a = isset($g['adresse']) ? (string) $g['adresse'] : '';
        $port = isset($g['port']) ? (int) $g['port'] : 0;
        if ($a !== '' && $port > 0 && call_user_func($probe, $a, $port, HP_PROBE_S)) {
            $da[] = $g;
        } else {
            $weg++;
        }
    }
    return array($da, $weg);
}

function hp_tcp_probe($adresse, $port, $frist)
{
    if (filter_var($adresse, FILTER_VALIDATE_IP) === false) {
        return false;
    }
    $h = @fsockopen(strpos($adresse, ':') !== false ? '[' . $adresse . ']' : $adresse, (int) $port, $en, $es, (float) $frist);
    if (!$h) {
        return false;
    }
    fclose($h);
    return true;
}

/** Auftrag ablegen (0600, atomar). Rueckgabe GRUND|''. */
function hp_auftrag_ablegen(array $auftrag, &$datei = null)
{
    $d = hp_paths()['datadir'] . '/warteschlange';
    if (!is_dir($d) && !@mkdir($d, 0700, true)) {
        return 'ORDNER';
    }
    $liste = glob($d . '/*.json');
    if (is_array($liste) && count($liste) >= HP_SCHLANGE_MAX) {
        return 'WARTESCHLANGE_VOLL';
    }
    $js = json_encode($auftrag, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($js === false) {
        return 'SCHREIBFEHLER';
    }
    $uhr = explode(' ', microtime());
    $name = sprintf('%012d%06d_%s.json', (int) $uhr[1], min(999999, (int) ((float) $uhr[0] * 1000000)), bin2hex(random_bytes(4)));
    $datei = $d . '/' . $name;
    return hp_datei_schreiben($datei, $js) ? '' : 'SCHREIBFEHLER';
}

/**
 * Sprechen: dieselben Pruefungen und Antworten fuer Endpunkt und Testansage. Rueckgabe array(HTTP, Felder).
 * Der Text steht in keiner Antwort und in keinem Protokoll.
 */
function hp_sprechen(array $par, array $cfg, $probe = 'hp_tcp_probe')
{
    if (hp_upgrade_laeuft()) {
        return array(503, array('OK' => 0, 'GRUND' => 'AKTUALISIERUNG'));
    }
    if (hp_config_lage() === 'kaputt') {
        return array(503, array('OK' => 0, 'GRUND' => 'KONFIGURATION'));
    }
    if ((string) $cfg['sprechen_ein'] !== '1') {
        return array(409, array('OK' => 0, 'GRUND' => 'SPRECHEN_AUS'));
    }
    if (!isset($par['text'])) {
        return array(400, array('OK' => 0, 'GRUND' => 'TEXT_FEHLT'));
    }
    if (isset($par['ssml']) && $par['ssml'] !== '0') {
        return array(400, array('OK' => 0, 'GRUND' => 'SSML'));
    }
    $text = (string) $par['text'];
    if (preg_match('//u', $text) !== 1 || preg_match('/[\x00-\x1F\x7F]/', $text)) {
        return array(400, array('OK' => 0, 'GRUND' => 'TEXT'));
    }
    $text = trim($text);
    if ($text === '' || $text === '0') {
        return array(200, array('OK' => 1, 'UEBERSPRUNGEN' => 1, 'GRUND' => 'TEXT_NULL'));
    }
    $laenge = function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
    if ($laenge > HP_TEXT_MAX) {
        return array(400, array('OK' => 0, 'GRUND' => 'TEXT'));
    }
    if (strpbrk($text, '<>') !== false) {
        return array(400, array('OK' => 0, 'GRUND' => 'SSML_OHNE_SCHALTER'));
    }
    $laut = (int) $cfg['laut'];
    if (isset($par['laut']) && $par['laut'] !== '') {
        if (!preg_match('/^[0-9]{1,3}\z/', $par['laut']) || (int) $par['laut'] < 1 || (int) $par['laut'] > 100) {
            return array(400, array('OK' => 0, 'GRUND' => 'LAUT'));
        }
        $laut = (int) $par['laut'];
    }
    if ($laut >= 0) {
        $laut = min($laut, (int) $cfg['laut_max']);
    }
    if (isset($par['dringend']) && !in_array($par['dringend'], array('0', '1'), true)) {
        return array(400, array('OK' => 0, 'GRUND' => 'DRINGEND'));
    }
    $wunsch = isset($par['geraet']) ? (string) $par['geraet'] : '';
    if ($wunsch !== '' && (strlen($wunsch) > 2000 || preg_match('//u', $wunsch) !== 1 || preg_match('/[\x00-\x1F\x7F]/', $wunsch))) {
        return array(400, array('OK' => 0, 'GRUND' => 'GERAET'));
    }
    $wunsch = trim($wunsch);
    if ($wunsch === '') {
        $wunsch = (string) $cfg['sprechen_geraet'];
    }
    $geraete = hp_geraete($cfg);
    if ($wunsch === '') {
        return array(400, array('OK' => 0, 'GRUND' => 'KEIN_GERAET'));
    }
    if (!$geraete) {
        return array(404, array('OK' => 0, 'GRUND' => 'KEINE_GERAETE'));
    }
    $f = hp_ziele_finden($wunsch, $geraete);
    if ($f['fehlt'] !== '' || !$f['ziele']) {
        return array(404, array('OK' => 0, 'GRUND' => 'GERAET_UNBEKANNT', 'NAME' => $f['fehlt']));
    }
    if (!hp_bibliothek_da()) {
        return array(503, array('OK' => 0, 'GRUND' => 'BIBLIOTHEK_FEHLT'));
    }
    // Was die letzte Suche ueber den Zugriff weiss: gesperrte Ziele fallen heraus, und das wird gesagt.
    $frei = array();
    $gesperrt = '';
    foreach ($f['ziele'] as $g) {
        if (isset($g['kopplung']) && !in_array($g['kopplung'], array('NotNeeded', 'Optional'), true)) {
            $gesperrt = (string) $g['name'];
            continue;
        }
        if (!empty($g['kennwort'])) {
            $gesperrt = (string) $g['name'];
            continue;
        }
        $frei[] = $g;
    }
    if (!$frei) {
        hp_suche_anstossen();     // die Einstellung am HomePod kann sich geaendert haben
        return array(409, array('OK' => 0, 'GRUND' => 'KOPPLUNG_NOETIG', 'NAME' => $gesperrt));
    }
    list($da, $weg) = hp_ziele_proben($frei, $probe);
    if (!$da) {
        hp_suche_anstossen();     // vielleicht nur eine neue Adresse
        return array(503, array('OK' => 0, 'OFFLINE' => $weg, 'GRUND' => 'GERAETE_OFFLINE'));
    }
    if ($weg > 0) {
        hp_suche_anstossen();     // ein Teil fehlt: auch der kann nur umgezogen sein, sonst bliebe er bis zur naechsten Suche draussen
    }
    $ids = array();
    foreach ($da as $g) {
        $ids[] = $g['id'];
    }
    sort($ids);
    $schluessel = hash('sha256', implode(',', $ids) . '|' . $laut . '|' . $text);
    $sf = hp_paths()['datadir'] . '/bremse.json';
    $d = hp_paths()['datadir'];
    if (!is_dir($d) && !@mkdir($d, 0700, true)) {
        return array(503, array('OK' => 0, 'GRUND' => 'ORDNER'));
    }
    $h = @fopen($sf, 'c+');
    if (!$h) {
        return array(503, array('OK' => 0, 'GRUND' => 'SCHREIBFEHLER'));
    }
    flock($h, LOCK_EX);
    $stand = json_decode((string) stream_get_contents($h), true);
    $stand = is_array($stand) ? $stand : array();
    $bremse_zeit = time();
    $bremse = hp_bremse($stand, $schluessel, (int) $cfg['sprechen_stunde'], $bremse_zeit);
    ftruncate($h, 0);
    rewind($h);
    fwrite($h, (string) json_encode($stand));
    fflush($h);
    flock($h, LOCK_UN);
    fclose($h);
    @chmod($sf, 0600);
    if ($bremse === 'UNVERAENDERT') {
        return array(200, array('OK' => 1, 'GERAETE' => 0, 'UNVERAENDERT' => 1, 'GRUND' => 'UNVERAENDERT'));
    }
    if ($bremse === 'STUNDENGRENZE') {
        return array(429, array('OK' => 0, 'GRUND' => 'STUNDENGRENZE'));
    }
    $ziele = array();
    foreach ($da as $g) {
        $ziele[] = array('id' => (string) $g['id'], 'name' => (string) $g['name'], 'adresse' => (string) (isset($g['adresse']) ? $g['adresse'] : ''));
    }
    // 0.9.2 (HP-1): der Lauf streicht den Merker, wenn er nichts gesprochen hat (bin/hp_ausgabe.py, bremse_vergessen).
    $fehler = hp_auftrag_ablegen(array('id' => bin2hex(random_bytes(8)), 'zeit' => time(), 'verfall_s' => (int) $cfg['verfall_s'],
        'schluessel' => $schluessel, 'bremse_zeit' => $bremse_zeit, 'text' => $text, 'laut' => $laut, 'quelle' => (string) $cfg['quelle'], 'sprache' => (string) $cfg['sprache'],
        'vorlauf_ms' => (int) $cfg['vorlauf_ms'], 'ziele' => $ziele), $auftrag_datei);
    if ($fehler !== '') {
        hp_bremse_vergessen($sf, $schluessel, $bremse_zeit);
        return array(503, array('OK' => 0, 'GRUND' => $fehler));
    }
    if (!hp_hintergrund('--lauf')) {
        // Nicht liegen lassen: sonst spraeche der naechste Lauf diese Ansage zusaetzlich zur Wiederholung.
        @unlink($auftrag_datei);
        hp_bremse_vergessen($sf, $schluessel, $bremse_zeit);
        return array(503, array('OK' => 0, 'GRUND' => 'BIBLIOTHEK_FEHLT'));
    }
    return array(200, array('OK' => 1, 'GERAETE' => count($da), 'UNVERAENDERT' => 0, 'OFFLINE' => $weg + (count($f['ziele']) - count($frei)), 'GRUND' => 'EINGEREIHT'));
}

/** Die Fakten fuer den Healthcheck (gesund.php); nur aus Dateien, ohne Selbstheilung. */
function hp_gesund_lage()
{
    $p = hp_paths();
    $cfg = hp_config(false);
    $lage = hp_config_lage();
    $ein = (string) $cfg['sprechen_ein'] === '1';
    $n = count(hp_geraete($cfg));
    $b = array(gesund_b_konfig($lage === 'kaputt'), $ein ? null : gesund_b_aus());
    if (!hp_bibliothek_da()) { $b[] = array($ein && $n > 0 ? 3 : 4, hp_t('GESUND.BIBLIOTHEK')); }
    if ($n === 0) { $b[] = gesund_b_einrichten(hp_t('GESUND.KEINE_GERAETE')); }
    $l = hp_letzte();
    if ($ein && $n > 0) {
        if ($lage !== 'kaputt' && !hp_token_taugt((string) $cfg['sprechtoken'])) { $b[] = gesund_b_fehlt(array(hp_t('EINST.L_TOKEN'))); }
        $wartet = max(array_merge(array(-1), array_map('gesund_dateialter', (array) glob($p['datadir'] . '/warteschlange/*.json'))));
        if ($wartet > max(HP_WARTET_S, (int) $cfg['verfall_s'])) { $b[] = array(4, sprintf(hp_t('GESUND.WARTET'), gesund_dauer($wartet))); }
        if (isset($l['zeit']) && empty($l['ok'])) {
            $g = isset($l['grund']) && preg_match('/^[A-Z_]{1,40}\z/', (string) $l['grund']) ? (string) $l['grund'] : '-';
            $text = hp_t('GRUND.' . $g);
            $b[] = array(4, sprintf(hp_t('GESUND.LETZTE_FEHL'), gesund_dauer(time() - (int) $l['zeit']), $text === 'GRUND.' . $g ? hp_t('GESUND.UNBEKANNT') : $text));
        } elseif (isset($l['zeit'])) {
            $stumm = array();
            foreach (isset($l['ziele']) && is_array($l['ziele']) ? $l['ziele'] : array() as $z) {
                if (is_array($z) && isset($z['grund'], $z['name']) && $z['grund'] !== '-') { $stumm[] = $z['name']; }
            }
            if ($stumm) { $b[] = array(4, sprintf(hp_t('GESUND.NICHT_ALLE'), gesund_aufzaehlung($stumm))); }
        }
    }
    return array('bereit' => $ein && $n > 0, 'befunde' => $b,
        'gut' => gesund_gut('', -1, sprintf(hp_t(isset($l['zeit']) ? 'GESUND.OK' : 'GESUND.OK_NEU'), $n)),
        'mqtt' => '', 'haken' => null);
}

/** ?aktion=status: lesend, ohne Netz. '-' heisst: nicht bekannt. */
function hp_status(array $cfg)
{
    $l = hp_letzte();
    $hat = isset($l['zeit']);
    return array('OK' => 1, 'SPRECHEN' => (string) $cfg['sprechen_ein'] === '1' ? 1 : 0, 'DIENST' => hp_bibliothek_da() ? 1 : 0,
        'GERAETE' => count(hp_geraete($cfg)), 'ERREICHBAR' => '-', 'LETZTE_OK' => $hat ? (int) $l['ok'] : '-',
        'LETZTE_ALTER' => $hat ? max(0, time() - (int) $l['zeit']) : '-',
        'LETZTE_GRUND' => $hat ? (string) $l['grund'] : '-', 'GRUND' => '-');
}

/** Geraeteliste fuer andere Plugins: nur Namen, nie Adressen. */
function hp_geraete_zeilen(array $cfg)
{
    $g = hp_geraete($cfg);
    $z = array(hp_zeile('GERAET', array('OK' => 1, 'ANZAHL' => count($g), 'GRUND' => '-')));
    foreach ($g as $e) {
        $z[] = hp_zeile('GERAET', array('NAME' => $e['name'], 'MODELL' => isset($e['modell']) ? $e['modell'] : '-',
            'KOPPLUNG' => isset($e['kopplung']) ? $e['kopplung'] : '-'));
    }
    return $z;
}

/* ==================================================================
 * Sicherung: die ganze Konfiguration samt beiden Token; die Geraeteliste entsteht durch Suchen neu
 * ================================================================== */

/**
 * 0.9.6: Die Beschreibung dieser Linie fuer das gemeinsame Sicherungsmodul (sicherung.php).
 *
 * Kennzeichen 'HomePod4Lox': so schreibt es der Sichern-Knopf seit 0.9.0 (gemessen 12.11.2026 an 0.9.0 bis 0.9.6).
 * Jede Sicherung dieser Linie traegt es; einen Uebersetzer fuer Dateien ohne Kennzeichen braucht die Linie nicht,
 * eine solche Datei wird wie bis 0.9.5 abgewiesen.
 *
 * Inhalt: beide Token. Das Sprechtoken ist das Token des EIGENEN Endpunkts (webfrontend/html/index.php vergleicht
 * token mit sprechtoken) - also das Aktionstoken dieses Plugins fuer andere Plugins, kein uebernommenes fremdes;
 * das Aktionstoken ist das Merkwort der Oberflaeche (daraus hp_formtoken()). Ein Sprechtoken eines anderen Plugins
 * fuehrt diese Linie nicht. Jeder Schluessel von hp_vorgaben() muss in der Datei stehen, ausgenommen die beiden
 * schaubild_*: fehlen sie, bleibt der geltende Wert. Jeder Wert geht durch hp_wert_pruefen(), wie im Formular.
 * Einen dauernd laufenden Dienst gibt es nicht: die naechste Ansage arbeitet mit den zurueckgespielten Werten.
 */
function hp_sicherung_beschreibung()
{
    $p = hp_paths();
    return array(
        'kennzeichen'  => 'HomePod4Lox',
        'hinweis'      => hp_t('SICH.KOPF_HINWEIS'),
        'fassung'      => 'hp_fassung',
        'vorgaben'     => hp_vorgaben(),
        'schluessel'   => array('schaubild_takt' => array('fehlt' => 'behalten'), 'schaubild_steuern' => array('fehlt' => 'behalten')),
        'pruefen'      => function ($k, $w) {
            $f = hp_wert_pruefen($k, $w);
            return $f === '' ? '' : $k . ': ' . hp_t($f);
        },
        // 0.9.7 (Modul 1.2.9, Bauform vom 15.11.2026): das Modul sieht die geltende Konfiguration ungefiltert -
        // hp_config() liefert nur die Vorgabenschluessel; was die Datei sonst traegt, haengt hier an, damit das
        // Zurueckspielen es beim Namen nennt, statt es still wegfallen zu lassen.
        'jetzt'        => function () {
            $q = hp_paths();
            $w = is_file($q['config']) ? hp_cfg_aus_text((string) @file_get_contents($q['config'])) : array();
            return hp_config(false) + $w;
        },
        'speichern'    => function ($neu) { return hp_config_speichern($neu, false); },     // 0.9.10: ausdruecklich
        'zweitschrift' => function () { $q = hp_paths(); return array($q['config'], $q['zweit']); },
        'nachziehen'   => function () { return array(hp_t('SICH.M_DIENST')); },
        'log'          => 'hp_log',
        't'            => 'hp_t',
        // Die Seite maskiert jede Meldung bei der Ausgabe (hp_e); hier nicht ein zweites Mal.
        'e'            => function ($s) { return (string) $s; },
        'home'         => $p['home'],
        'ordner'       => $p['plugin'],
    );
}

/* ==================================================================
 * Lade-Beanstandungen (0.9.10; Regeln/05, Sicherungsmodul 1.3.0)
 *
 * hp_config() setzt fuer einen ungueltigen gespeicherten Wert die Vorgabe ein. Das bleibt - aber jede solche Ersetzung
 * wird gemeldet (Reiter Test rot, Seite gelb, einmal ins Protokoll) und nie in die Datei zurueckgeschrieben. Bis 0.9.9
 * still, und das Oeffnen der Oberflaeche schrieb ein neues Aktionstoken samt aller Vorgaben in die Datei.
 * ================================================================== */

/** Die rohen Werte der Textkonfiguration (Zeilen schluessel="wert"), null = keine Datei. Schreibt nichts. */
function hp_lade_roh()
{
    $p = hp_paths();
    clearstatcache(true, $p['config']);
    return is_file($p['config']) ? hp_cfg_aus_text((string) @file_get_contents($p['config'])) : null;
}

/** Die Beschreibung fuer die Lade-Beanstandungen. $maskiert = true: Namen, Werte und Pruefsaetze werden maskiert (der
 *  gelbe Kasten gibt sie unmittelbar aus); false: roh wie beim Zurueckspielen (die Tabelle des Reiters Test maskiert). */
function hp_lade_b($maskiert = true)
{
    $b = hp_sicherung_beschreibung();
    $b['geheim'] = array('sprechtoken');      // nie mit Wert; aktionstoken ist es immer
    if ($maskiert) {
        $b['e'] = 'hp_e';
        $pr = $b['pruefen'];
        $b['pruefen'] = function ($k, $w) use ($pr) { $t = $pr($k, $w); return $t === '' ? '' : hp_e($t); };
    }
    return $b;
}

/** Die Lade-Beanstandungen: rohe Dateiwerte gegen den verwendeten Stand ($cfg, sonst hp_config(false)). */
function hp_lade_beanstandungen($cfg = null, $maskiert = true)
{
    $d = hp_lade_roh();
    if ($d === null) { return array(); }
    return sicherung_lade_beanstandungen(hp_lade_b($maskiert), $d, is_array($cfg) ? $cfg : hp_config(false));
}

/** Vor dem Schreiben: jedes beanstandete Feld, das $cfg nicht geaendert hat, bekommt seinen Dateiwert zurueck. */
function hp_lade_behalten(array $cfg)
{
    $d = hp_lade_roh();
    if ($d === null) { return $cfg; }
    $v = hp_config(false);
    list($cfg, ) = sicherung_lade_behalten($cfg, $d, $v, sicherung_lade_beanstandungen(hp_lade_b(false), $d, $v));
    return $cfg;
}

/** Einmal je Aenderung ins Protokoll (nur Namen und Gruende, nie Werte). */
function hp_lade_melden(array $beanst)
{
    $d = hp_paths()['datadir'];
    if ($d === '' || !is_dir($d)) { return; }
    if (sicherung_lade_melden_faellig($beanst, $d . '/lade_beanstandungen.merk')) {
        hp_log(sicherung_lade_protokollzeile($beanst));
    }
}

/** Die Sicherungsdatei (0.9.6: gebaut vom gemeinsamen Modul); '' wenn sie sich nicht bilden laesst. */
function hp_sicherung_datei(array $cfg)
{
    return sicherung_json(sicherung_bauen(hp_sicherung_beschreibung(), $cfg));
}

/* Einmalmeldung nach dem POST: Datei 0600, beim folgenden GET gelesen UND geloescht. */
function hp_einmal_schreiben(array $inhalt, array $cfg)
{
    $js = json_encode(array('zeit' => time()) + $inhalt, JSON_UNESCAPED_UNICODE);
    if ($js === false) {
        return;
    }
    foreach (array((string) $cfg['aktionstoken'], (string) $cfg['sprechtoken']) as $g) {
        if (strlen($g) >= 4) {
            $js = str_replace($g, '***', $js);
        }
    }
    $d = hp_paths()['datadir'];
    if (!is_dir($d)) {
        @mkdir($d, 0700, true);
    }
    hp_datei_schreiben($d . '/einmalmeldung.json', $js);
}

function hp_einmal_lesen()
{
    $f = hp_paths()['datadir'] . '/einmalmeldung.json';
    if (!is_file($f)) {
        return null;
    }
    $d = json_decode((string) @file_get_contents($f), true);
    @unlink($f);
    return (is_array($d) && isset($d['zeit']) && time() - (int) $d['zeit'] <= 120) ? $d : null;
}

/** Zusammenfassung fuer den Kopf des ersten Reiters. */
function hp_zusammenfassung(array $cfg, array $geraete)
{
    if ((string) $cfg['sprechen_ein'] !== '1') {
        return hp_t('EINST.Z_AUS');
    }
    if (!hp_bibliothek_da()) {
        return hp_t('EINST.Z_OHNE_BIBLIOTHEK');
    }
    if (!$geraete) {
        return hp_t('EINST.Z_OHNE_GERAET');
    }
    if ((string) $cfg['sprechen_geraet'] === '') {
        return sprintf(hp_t('EINST.Z_OHNE_STANDARD'), count($geraete));
    }
    return sprintf(hp_t('EINST.Z_BEREIT'), count($geraete), (string) $cfg['sprechen_geraet']);
}
