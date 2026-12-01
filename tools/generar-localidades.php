<?php
// Arma los datos del formulario de dirección de "Mis datos" (cuenta.php):
//   data/localidades-cordoba.json  → localidades de Córdoba y, por código postal, sus localidades (la principal primero)
//   data/cp-provincias.json        → código postal → provincias (para detectar otra provincia)
//
// Fuentes (bajarlas y pasar las rutas):
//   1. Localidades oficiales de Córdoba (Georef, datos.gob.ar):
//      https://apis.datos.gob.ar/georef/api/localidades?provincia=14&max=2000&campos=nombre,centroide&formato=json
//   2. Códigos postales de Argentina (GeoNames, CC-BY 4.0): https://download.geonames.org/export/zip/AR.zip → AR.txt
//
// Uso: php tools/generar-localidades.php georef-cordoba.json AR.txt

if ($argc < 3) exit("Uso: php tools/generar-localidades.php <georef-cordoba.json> <geonames AR.txt>\n");

const PROVINCIAS = [
    'Buenos Aires' => 'Buenos Aires', 'Catamarca' => 'Catamarca', 'Chaco' => 'Chaco', 'Chubut' => 'Chubut',
    'Cordoba' => 'Córdoba', 'Corrientes' => 'Corrientes', 'Entre Rios' => 'Entre Ríos', 'Formosa' => 'Formosa',
    'Jujuy' => 'Jujuy', 'La Pampa' => 'La Pampa', 'La Rioja' => 'La Rioja', 'Mendoza' => 'Mendoza', 'Misiones' => 'Misiones',
    'Neuquen' => 'Neuquén', 'Rio Negro' => 'Río Negro', 'Salta' => 'Salta', 'San Juan' => 'San Juan', 'San Luis' => 'San Luis',
    'Santa Cruz' => 'Santa Cruz', 'Santa Fe' => 'Santa Fe', 'Santiago Del Estero' => 'Santiago del Estero',
    'Tierra Del Fuego' => 'Tierra del Fuego', 'Tucuman' => 'Tucumán',
];

function norm(string $s): string {
    $s = preg_replace('/\(.*$/u', '', $s);   // "SAN CARLOS (CORDOBA-DPTO.CAPITAL)" → "SAN CARLOS"
    $s = mb_strtolower(trim($s));
    $s = strtr($s, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
    return trim(preg_replace('/[^a-z0-9]+/', ' ', $s));
}

function km(float $la1, float $ln1, float $la2, float $ln2): float {
    $r = M_PI / 180;
    $h = sin(($la2 - $la1) * $r / 2) ** 2 + cos($la1 * $r) * cos($la2 * $r) * sin(($ln2 - $ln1) * $r / 2) ** 2;
    return 2 * 6371 * asin(sqrt($h));
}

$georef = json_decode(file_get_contents($argv[1]), true)['localidades'] ?? [];
if (!$georef) exit("No hay localidades en {$argv[1]}\n");
$locs = [];
foreach ($georef as $l) {
    $n = trim($l['nombre']);
    $k = norm($n);
    if (isset($locs[$k])) continue;
    $locs[$k] = ['n' => $n, 'lat' => (float)$l['centroide']['lat'], 'lng' => (float)$l['centroide']['lon'], 'cp' => []];
}

$cp_prov = [];
foreach (file($argv[2], FILE_IGNORE_NEW_LINES) as $fila) {
    $c = explode("\t", $fila);
    if (count($c) < 11 || !preg_match('/^\d{4}$/', $c[1])) continue;
    [, $cp, $lugar, $prov] = $c;
    $prov = PROVINCIAS[$prov] ?? null;
    if (!$prov) continue;
    $cp_prov[$cp][$prov] = true;
    if ($prov !== 'Córdoba') continue;
    // A qué localidad va el lugar: lo dice el paréntesis ("LA QUEBRADA (LA FALDA-DPTO.PUNILLA)",
    // "SAN CARLOS (CORDOBA-DPTO.CAPITAL)"), si no el nombre igual, y si no la más cercana a menos de 5 km.
    // Las coordenadas de GeoNames con precisión 3 son un promedio de la zona: no sirven para eso.
    $k = null;
    $mismo_nombre = false;
    if (preg_match('/\(([^()]*)/u', $lugar, $m)) {
        if (preg_match('/DPTO\.?\s*CAPITAL/iu', $m[1])) $k = 'cordoba';
        else {
            $p = norm(preg_replace('/-.*$/u', '', $m[1]));
            if (isset($locs[$p])) $k = $p;
        }
    }
    if ($k === null && isset($locs[norm($lugar)])) { $k = norm($lugar); $mismo_nombre = true; }
    if ($k === null && $c[11] !== '3') {
        $mejor = 5.0;
        foreach ($locs as $kk => $l) {
            $d = km((float)$c[9], (float)$c[10], $l['lat'], $l['lng']);
            if ($d < $mejor) { $mejor = $d; $k = $kk; }
        }
    }
    if ($k === null) continue;
    // Orden dentro del código: primero la localidad que lleva el nombre exacto (la que da nombre al código),
    // después la que junta más lugares (la ciudad suma sus barrios)
    $locs[$k]['cp'][$cp] = ($locs[$k]['cp'][$cp] ?? 0) + ($mismo_nombre ? 1000 : 1);
}
// La ciudad de Córdoba usa del 5000 al 5023 (GeoNames reparte algunos entre barrios)
for ($i = 5000; $i <= 5023; $i++) { $locs['cordoba']['cp'][(string)$i] = 10000; $cp_prov[(string)$i]['Córdoba'] = true; }
// GeoNames no trae la Ciudad de Buenos Aires: sus códigos van del 1000 al 1499
for ($i = 1000; $i <= 1499; $i++) $cp_prov[(string)$i]['Ciudad Autónoma de Buenos Aires'] = true;

$col = class_exists('Collator') ? new Collator('es_AR') : null;
$nombres = array_column($locs, 'n');
usort($nombres, fn($a, $b) => $col ? $col->compare($a, $b) : strcmp(norm($a), norm($b)));
$por_cp = [];
foreach ($locs as $l) foreach ($l['cp'] as $cp => $peso) $por_cp[(string)$cp][$l['n']] = $peso;
ksort($por_cp);
foreach ($por_cp as $cp => $ls) { arsort($ls); $por_cp[$cp] = array_keys($ls); }
$salida = ['localidades' => $nombres, 'por_cp' => $por_cp];
ksort($cp_prov);
$cp_prov = array_map(fn($p) => array_keys($p), $cp_prov);

$dir = dirname(__DIR__) . '/data';
file_put_contents("$dir/localidades-cordoba.json", json_encode($salida, JSON_UNESCAPED_UNICODE));
file_put_contents("$dir/cp-provincias.json", json_encode($cp_prov, JSON_UNESCAPED_UNICODE));
$sin = count(array_filter($locs, fn($l) => !$l['cp']));
echo count($nombres) . " localidades de Córdoba ($sin sin código postal), " . count($cp_prov) . " códigos postales.\n";
