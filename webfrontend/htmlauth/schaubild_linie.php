<?php
/** Schaubild der Linie: was gezeigt und eingestellt wird. Zeichnen und Pruefen macht schaubild.php. */
if (!function_exists('hp_config')) {
    require_once basename(dirname(__DIR__)) === 'plugins' ? dirname(__DIR__, 3) . '/html/plugins/' . basename(__DIR__) . '/hp_lib.php' : dirname(__DIR__) . '/html/hp_lib.php';
}
if (PHP_SAPI !== 'cli' && realpath((string) $_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)) { http_response_code(403); exit; }

if (!function_exists('hp_schaubild')) {

function hp_schaubild()
{
    $c = hp_config(false);
    $geraete = hp_geraete($c);
    $gesucht = hp_geraete_stand();
    $letzte = hp_letzte();
    $wann = isset($letzte['zeit']) && is_int($letzte['zeit']) ? $letzte['zeit'] : null;
    $ergebnis = array();
    foreach ($wann !== null && isset($letzte['ziele']) && is_array($letzte['ziele']) ? $letzte['ziele'] : array() as $z) {
        if (is_array($z) && isset($z['name'], $z['grund']) && is_string($z['grund'])) { $ergebnis[(string) $z['name']] = $z['grund']; }
    }
    $standard = (string) $c['sprechen_geraet'];
    $karten = array();
    $namen = array();
    foreach ($geraete as $g) {
        $name = $g['name'];
        $namen[$name] = $name;
        $da = !empty($g['da']);
        $kennwort = !empty($g['kennwort']);
        $offen = !$kennwort && isset($g['kopplung']) && in_array((string) $g['kopplung'], array('NotNeeded', 'Optional'), true);
        $gesehen = isset($g['gesehen']) && (int) $g['gesehen'] > 0 ? (int) $g['gesehen'] : ($da && $gesucht > 0 ? $gesucht : null);
        $werte = array(array(hp_t('TEST.SP_ZUGRIFF'), hp_t($kennwort ? 'TEST.ZUGRIFF_KENNWORT' : ($offen ? 'TEST.ZUGRIFF_OK' : 'TEST.ZUGRIFF_NEIN'))),
            array(hp_t('TEST.SP_GESEHEN'), $gesehen === null ? '–' : date('d.m.Y H:i', $gesehen)));
        if (isset($g['modell']) && is_string($g['modell']) && $g['modell'] !== '') { $werte[] = array(hp_t('TEST.SP_MODELL'), $g['modell']); }
        if (isset($ergebnis[$name])) { $werte[] = array(hp_t('BILD.LETZTE'), date('d.m. H:i', $wann) . ' · ' . hp_schaubild_grund($ergebnis[$name])); }
        if ($name === $standard) { $werte[] = array(hp_t('EINST.L_STANDARD'), hp_t('ALLG.JA')); }
        $karten[] = array('name' => $name, 'lage' => !$da ? 'weg' : ($offen ? 'an' : 'warn'), 'text' => hp_t(!$da ? 'BILD.FEHLT' : ($offen ? 'BILD.BEREIT' : 'BILD.GESPERRT')), 'werte' => $werte);
    }
    $grenze = (int) $c['sprechen_stunde'];
    $f = hp_paths()['datadir'] . '/bremse.json';
    $b = is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;
    $ab = time() - 3600;
    $zahl = count(array_filter(is_array($b) && isset($b['stunde']) && is_array($b['stunde']) ? $b['stunde'] : array(), function ($t) use ($ab) { return is_int($t) && $t > $ab; }));
    $teile = array(
        array('art' => 'karten', 'id' => 'wiedergabe', 'titel' => hp_t('BILD.T_WIEDERGABE'), 'text' => $gesucht > 0 ? sprintf(hp_t('BILD.X_WIEDERGABE'), date('d.m.Y H:i', $gesucht)) : '', 'karten' => $karten, 'leer' => hp_t('BILD.LEER')),
        array('art' => 'ring', 'id' => 'ansagen', 'titel' => hp_t('BILD.T_ANSAGEN'), 'text' => hp_t('BILD.X_ANSAGEN'), 'leer' => hp_t('BILD.X_ANSAGEN'), 'ringe' => array(
            array('name' => hp_t('BILD.STUNDE'), 'wert' => $zahl, 'min' => 0, 'max' => max(1, $grenze), 'stellen' => 0, 'einheit' => '', 'unter' => sprintf(hp_t('BILD.HOECHSTENS'), $grenze),
                'art' => $zahl >= $grenze ? 'schlecht' : ($zahl >= 0.8 * $grenze ? 'warn' : 'gut')))));
    $laut = (int) $c['laut'];
    $regler = array(
        array('id' => 'laut', 'einstellung' => true, 'art' => 'ganz', 'name' => hp_t('BILD.R_LAUT'), 'wert' => $laut >= 1 ? $laut : null, 'min' => 1, 'max' => 100, 'einheit' => '%', 'hilfe' => hp_t($laut >= 1 ? 'BILD.H_LAUT' : 'BILD.H_LAUT_FREI')),
        array('id' => 'laut_max', 'einstellung' => true, 'art' => 'ganz', 'name' => hp_t('BILD.R_LAUT_MAX'), 'wert' => (int) $c['laut_max'], 'min' => 1, 'max' => 100, 'einheit' => '%'));
    if ($namen) {
        $regler[] = array('id' => 'sprechen_geraet', 'einstellung' => true, 'art' => 'auswahl', 'name' => hp_t('EINST.L_STANDARD'), 'wert' => $standard !== '' ? $standard : null, 'werte' => $namen);
    }
    return array('stand' => null, 'hinweis' => (string) $c['sprechen_ein'] === '1' ? '' : hp_t('EINST.Z_AUS'), 'teile' => $teile, 'regler' => $regler);
}

function hp_schaubild_grund($grund)
{
    if ($grund === '-') { return hp_t('GRUND.GESENDET'); }
    $s = 'GRUND.' . preg_replace('/[^A-Z_].*\z/s', '', $grund);
    $t = hp_t($s);
    return $t === $s ? $grund : $t;
}

function hp_schaubild_einstellen($id, $wert)
{
    if (!in_array($id, array('laut', 'laut_max', 'sprechen_geraet'), true)) { return hp_t('EINST.F_WERT'); }
    if (hp_upgrade_laeuft()) { return hp_schaubild_grund('AKTUALISIERUNG'); }
    $f = hp_wert_pruefen($id, (string) $wert);
    if ($f !== '') { return hp_t($f); }
    $c = hp_config();
    $c[$id] = (string) $wert;
    return hp_config_speichern($c) ? true : hp_t('EINST.F_SPEICHERN');
}

function hp_schaubild_speichern($block)
{
    $c = hp_config();
    $c['schaubild_takt'] = (string) $block['takt'];
    $c['schaubild_steuern'] = (string) $block['steuern'];
    return hp_config_speichern($c) ? true : hp_t('EINST.F_SPEICHERN');
}

}
return array(
    't' => 'hp_t',
    'titel' => 'HomePod4Lox',
    'bild' => 'hp_schaubild',
    'cfg' => function () { $c = hp_config(false); return array('schaubild' => array('takt' => $c['schaubild_takt'], 'steuern' => $c['schaubild_steuern'])); },
    'speichern' => 'hp_schaubild_speichern',
    'einstellen' => 'hp_schaubild_einstellen',
);
