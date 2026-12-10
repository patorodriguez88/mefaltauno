<?php
// Sincroniza con WePoint el stock y el estado de los pedidos en curso. Para el cron de cPanel (cada 15 minutos, por ejemplo):
//   curl -s "https://www.mefaltauno.com.ar/cron/wepoint-stock.php?token=WEPOINT_CRON_TOKEN"
// o por línea de comandos: php cron/wepoint-stock.php
require dirname(__DIR__) . '/inc/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    $t = (string)($_GET['token'] ?? '');
    if (!defined('WEPOINT_CRON_TOKEN') || WEPOINT_CRON_TOKEN === '' || !hash_equals(WEPOINT_CRON_TOKEN, $t)) {
        http_response_code(403);
        exit('No autorizado.');
    }
    header('Content-Type: text/plain; charset=utf-8');
}
try {
    $r = wepoint_sincronizar_stock();
    echo date('Y-m-d H:i:s') . " STOCK OK · actualizados {$r['actualizados']} · sin coincidencia " . count($r['no_encontrados']) . " · sin SKU {$r['sin_sku']} · por publicar {$r['nuevos']}\n";
    // Pedidos sin pagar: antes de repartir, así lo que se libera pasa a quien lo espera
    $sp = pedidos_impagos();
    if ($sp['avisados'] || $sp['cancelados'] || $sp['errores']) echo date('Y-m-d H:i:s') . " SIN PAGAR · avisados {$sp['avisados']} · cancelados {$sp['cancelados']}"
        . ($sp['errores'] ? ' · errores: ' . implode(' | ', $sp['errores']) : '') . "\n";
    $v = reservas_vencer();
    $a = reservas_asignar();
    echo date('Y-m-d H:i:s') . " RESERVAS · vencidas $v · nuevas $a\n";
    // Campañas de marketing en curso: la próxima tanda si ya pasó el intervalo
    require_once dirname(__DIR__) . '/inc/vistas.php';
    require_once dirname(__DIR__) . '/inc/marketing.php';
    $m = campanas_procesar_todas();
    if ($m) echo date('Y-m-d H:i:s') . " MARKETING · $m mails enviados\n";
    // Respaldo de los avisos de Mercado Pago: pedidos pendientes cuyo pago ya se aprobó
    if (mp_activo()) {
        $mp = mp_revisar_pendientes();
        echo date('Y-m-d H:i:s') . " MERCADO PAGO · revisados {$mp['revisados']} · confirmados {$mp['confirmados']}" . ($mp['errores'] ? ' · errores: ' . implode(' | ', $mp['errores']) : '') . "\n";
    }
    // Pedidos pagados que WePoint rechazó (sin stock posicionado todavía): se reintentan en cada pasada
    $t = wepoint_reintentar_trabados();
    if ($t['intentados']) echo date('Y-m-d H:i:s') . " TRABADOS · reintentados {$t['intentados']} · enviados " . count($t['enviados'])
        . ($t['siguen'] ? ' · siguen: ' . implode(' | ', $t['siguen']) : '') . "\n";
    $p = wepoint_sincronizar_pedidos();
    echo date('Y-m-d H:i:s') . " PEDIDOS OK · revisados {$p['revisados']} · actualizados {$p['actualizados']}" . ($p['errores'] ? ' · errores: ' . implode(' | ', $p['errores']) : '') . "\n";
} catch (Exception $e) {
    http_response_code(500);
    echo date('Y-m-d H:i:s') . ' ERROR · ' . $e->getMessage() . "\n";
}
