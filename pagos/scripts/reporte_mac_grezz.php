<?php
declare(strict_types=1);

/*
 * REPORTE: SERVICIOS CUYA IP/MAC NO APARECE O NO COINCIDE CON GREZZ
 *
 * Solo lectura (Grezz, plataforma de Jamileth y ubb_pagos). No cambia nada.
 *
 * Para cada servicio de la plataforma y cada servicio que reporta Grezz,
 * compara el usuario PPPoE, la IP y la MAC de Grezz con las de
 * integracion_winbox (plataforma), con la misma regla que usa la suspensión
 * automática (redCoincideConPlataforma). Un servicio solo se puede cortar
 * solo si coincide. La clasificación está en includes/relacion_grezz.php.
 *
 * Además de un motivo, cada servicio con problema recibe un caso de revisión
 * manual (acuerdo con Grezz): DEBE (no hacer nada), PAGO (avisar a Grezz) o
 * EQUIPO (lo revisa el ingeniero y Jamileth lo asigna). La misma lista se ve
 * en la página Revisión manual (revision_grezz.php).
 *
 * Uso:
 *   php reporte_mac_grezz.php            (resumen por motivo y por caso)
 *   php reporte_mac_grezz.php --csv      (CSV para Excel: los que tienen problema)
 *   php reporte_mac_grezz.php --csv --todos
 *   php reporte_mac_grezz.php --csv --motivo=SIN_RELACION,NO_EN_GREZZ
 *   php reporte_mac_grezz.php --csv --caso=PAGO
 */

require_once __DIR__ . '/../includes/entorno_cli.php';
require_once __DIR__ . '/../includes/conciliacion.php';
require_once __DIR__ . '/../includes/relacion_grezz.php';

$csv = false;
$todos = false;
$soloMotivos = null;
$soloCasos = null;

foreach (array_slice($argv, 1) as $opcion) {
    if ($opcion === '--csv') {
        $csv = true;
    } elseif ($opcion === '--todos') {
        $todos = true;
    } elseif (str_starts_with($opcion, '--motivo=')) {
        $soloMotivos = array_values(array_filter(array_map('trim', explode(',', strtoupper(substr($opcion, 9))))));
    } elseif (str_starts_with($opcion, '--caso=')) {
        $soloCasos = array_values(array_filter(array_map('trim', explode(',', strtoupper(substr($opcion, 7))))));
    } else {
        fwrite(STDERR, "Opción desconocida: $opcion\n");
        exit(1);
    }
}

foreach ([[$soloMotivos, MOTIVOS_RELACION_GREZZ, 'Motivo'], [$soloCasos, CASOS_REVISION_GREZZ, 'Caso']] as [$lista, $validos, $nombre]) {
    if ($lista !== null) {
        $desconocidos = array_diff($lista, array_keys($validos));
        if (!$lista || $desconocidos) {
            fwrite(STDERR, "$nombre desconocido: " . implode(', ', $desconocidos ?: ['(vacío)'])
                . "\nVálidos: " . implode(', ', array_keys($validos)) . "\n");
            exit(1);
        }
    }
}

// En CSV, nada más que el CSV debe salir (la conexión imprime el entorno).
if ($csv) {
    ob_start();
}

$pagos = conectarPagosCli();
$plataforma = conectarPlataformaCli();

$todas = clasificarRelacionGrezz($pagos, $plataforma);
if ($todas === null) {
    if ($csv) {
        ob_end_clean();
    }
    fwrite(STDERR, "ERROR: Grezz no respondió. No se generó el reporte.\n");
    exit(1);
}

$filas = array_values(array_filter($todas, function (array $f) use ($soloMotivos, $soloCasos, $todos): bool {
    if ($soloMotivos !== null && !in_array($f['motivo'], $soloMotivos, true)) {
        return false;
    }
    if ($soloCasos !== null && !in_array($f['caso'], $soloCasos, true)) {
        return false;
    }
    return $soloMotivos !== null || $soloCasos !== null || $todos || $f['motivo'] !== 'COINCIDE';
}));

if ($csv) {
    ob_end_clean();
    $salida = fopen('php://output', 'w');
    escribirCsvRelacionGrezz($filas, $salida);
    fclose($salida);
    exit(0);
}

$conteo = [];
$porTipo = [];
$deben = [];
$casos = [];
foreach ($todas as $f) {
    $m = $f['motivo'];
    $conteo[$m] = ($conteo[$m] ?? 0) + 1;
    $tipo = $f['tipo_grezz'] !== '' ? $f['tipo_grezz'] : 'SIN_TIPO';
    $porTipo[$m][$tipo] = ($porTipo[$m][$tipo] ?? 0) + 1;
    if ($f['adeudo_vencido'] !== '') {
        $deben[$m] = ($deben[$m] ?? 0) + 1;
    }
    if ($f['caso'] !== '') {
        $casos[$f['caso']] = ($casos[$f['caso']] ?? 0) + 1;
    }
}

$enPlataforma = count(array_filter($todas, fn($f) => $f['id_cliente'] !== ''));
$enGrezz = count(array_filter($todas, fn($f) => $f['motivo'] !== 'NO_EN_GREZZ'));
echo "Servicios revisados: " . count($todas) . " (plataforma $enPlataforma, Grezz $enGrezz)\n\n";

foreach (MOTIVOS_RELACION_GREZZ as $clave => $texto) {
    if (isset($conteo[$clave])) {
        $tipos = $porTipo[$clave] ?? [];
        ksort($tipos);
        printf(
            "%-22s %4d  %s%s\n%27s%s\n",
            $clave,
            $conteo[$clave],
            $texto,
            $clave !== 'COINCIDE' ? ' (' . ($deben[$clave] ?? 0) . ' con adeudo vencido)' : '',
            '',
            implode(', ', array_map(fn($t, $n) => "$t $n", array_keys($tipos), $tipos))
        );
    }
}

echo "\nRevisión manual (acuerdo con Grezz):\n";
foreach (CASOS_REVISION_GREZZ as $clave => $c) {
    printf("%-8s %4d  %s → %s\n", $clave, $casos[$clave] ?? 0, $c['titulo'], $c['que_hacer']);
}
echo "\nPara la lista completa: php reporte_mac_grezz.php --csv > archivo.csv\n";
echo "Solo un caso:           php reporte_mac_grezz.php --csv --caso=PAGO > pago.csv\n";
