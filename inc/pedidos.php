<?php
// Cambios de estado de un pedido. Los usan el panel (admin/pedido.php) y Mercado Pago (pago aprobado → confirmado).

// Cambia el estado de un pedido aplicando sus efectos (stock, "lo tengo") y avisa al cliente.
function pedido_cambiar_estado(int $id, string $nuevo, ?string $nota, bool $avisar, string $usuario): void {
    if (!isset(ESTADOS_PEDIDO[$nuevo])) throw new Exception('Estado inválido.');
    $db = db();
    $db->beginTransaction();
    $p = q("SELECT * FROM pedidos WHERE id=? FOR UPDATE", [$id])->fetch();
    if (!$p) { $db->rollBack(); throw new Exception('Pedido no encontrado.'); }
    $viejo = $p['estado'];
    if ($viejo === $nuevo && !$nota) { $db->rollBack(); return; }
    if ($viejo === 'cancelado' && $nuevo !== 'cancelado') { $db->rollBack(); throw new Exception($p['wepoint_orden_id']
        ? 'Un pedido cancelado no cambia de estado desde acá: si WePoint lo despachó igual, usá "Reabrir pedido".'
        : 'Un pedido cancelado no se puede reabrir: el stock ya se devolvió.'); }

    // Ya está en WePoint: primero se cancela allá. Si WePoint no puede (ya salió del depósito) o no responde, el
    // pedido no se cancela: si no, el depósito lo despacha igual y el stock de la web quedaría mal.
    $wp_msg = '';
    if ($nuevo === 'cancelado' && $viejo !== 'cancelado' && $p['wepoint_orden_id']) {
        try {
            $wp_msg = wepoint_cancelar_orden($id, (string)$nota);
        } catch (Exception $e) {
            $db->rollBack();
            throw new Exception('No se canceló: WePoint no pudo cancelar la orden (ref MFU-' . $id . '). ' . $e->getMessage()
                . ' Si ya salió del depósito, el pedido va camino al kiosco.');
        }
        q("UPDATE pedidos SET wepoint_estado='Cancelada' WHERE id=?", [$id]);
    }

    $lineas = q("SELECT item_id, cantidad, fisico FROM pedido_items WHERE pedido_id=? AND item_id IS NOT NULL", [$id])->fetchAll();
    if ($nuevo === 'cancelado' && $viejo !== 'cancelado') {
        // Vuelve al stock del depósito solo lo físico; lo de encargue nunca salió de ahí
        foreach ($lineas as $l) {
            q("UPDATE items SET stock = stock + ?, limite = IF(limite IS NULL, NULL, limite + ?) WHERE id=?", [$l['fisico'], $l['cantidad'], $l['item_id']]);
            registrar_movimiento((int)$l['item_id'], 'cancelacion', (int)$l['fisico'], ['pedido_id' => $id, 'cliente_id' => (int)$p['cliente_id'], 'usuario' => $usuario]);
        }
        if ($p['cupon_codigo']) q("UPDATE cupones SET usos = GREATEST(usos - 1, 0) WHERE codigo=?", [$p['cupon_codigo']]);
    }
    if ($nuevo === 'entregado' && $viejo !== 'entregado') {
        foreach ($lineas as $l) q("INSERT IGNORE INTO cliente_items (cliente_id, item_id, origen) VALUES (?,?,'compra')", [$p['cliente_id'], $l['item_id']]);
    }
    q("UPDATE pedidos SET estado=? WHERE id=?", [$nuevo, $id]);
    registrar_historial('pedido', $id, $nuevo, $nota, $usuario);
    if ($wp_msg !== '') registrar_historial('pedido', $id, $nuevo, 'WePoint: ' . $wp_msg, 'WePoint');
    $db->commit();
    // Pago confirmado → WePoint recibe la orden de venta para preparar el pedido.
    // Si tiene unidades por encargue que todavía no llegaron al depósito, la manda el operador cuando lleguen.
    // Los avisos de logística (Brihet, WePoint) son para el operador: cuando confirma Mercado Pago con el cliente
    // en la página, no se le muestran a él (el encargue ya se le avisó en el carrito y el checkout).
    $al_operador = es_admin();
    $encargue_pend = (int)q("SELECT COALESCE(SUM(encargue),0) FROM pedido_items WHERE pedido_id=? AND encargue>0 AND encargue_estado<>'recibido'", [$id])->fetchColumn();
    if ($encargue_pend && in_array($nuevo, ['confirmado', 'preparando'], true) && !$p['wepoint_orden_id'] && $al_operador) {
        flash('info', "Este pedido tiene $encargue_pend unidades por encargue a Brihet: la orden a WePoint se manda cuando lleguen al depósito.");
    }
    if (!$encargue_pend && in_array($nuevo, ['confirmado', 'preparando'], true) && !$p['wepoint_orden_id'] && wepoint_ordenes_activas()) {
        try {
            wepoint_crear_orden($id);
            if ($al_operador) flash('ok', 'Orden enviada a WePoint para preparar.');
        } catch (Exception $e) {
            if ($al_operador) flash('error', 'No se pudo enviar a WePoint: ' . $e->getMessage());
            else error_log("[wepoint] pedido #$id confirmado por Mercado Pago sin orden: " . $e->getMessage());
        }
    }
    // La orden de WePoint se canceló arriba: si ya estaba armada, WePoint lo dice (costo de picking y orden de ingreso)
    if ($wp_msg !== '' && $al_operador) flash('info', 'WePoint: ' . $wp_msg);
    if ($avisar) {
        require_once dirname(__DIR__) . '/inc/notificaciones.php';
        notificar_cambio_estado('pedido', $id, $nuevo, $nota);
    }
}

// Reabre un pedido cancelado en la web cuya orden siguió viva en WePoint (se armó o se entregó igual). Deshace lo que
// hizo la cancelación: tope de venta, uso del cupón y, si es entregado, la colección del cliente. El stock lo manda
// WePoint: si ya se sincronizó después de la cancelación ya está bien, si no se descuenta acá. No avisa al cliente.
function pedido_reabrir(int $id, string $estado, string $usuario): string {
    if (!in_array($estado, ['confirmado', 'preparando', 'en_camino', 'enviado', 'entregado'], true)) throw new Exception('Estado inválido.');
    $p = q("SELECT estado, wepoint_orden_id FROM pedidos WHERE id=?", [$id])->fetch();
    if (!$p || $p['estado'] !== 'cancelado' || !$p['wepoint_orden_id']) throw new Exception('Solo se reabre un pedido cancelado que tiene orden en WePoint.');

    // Primero WePoint: si la orden está cancelada allá, el pedido no salió y no hay nada que reabrir
    $ov = wepoint_api('GET', 'v2/egresos/productos/' . rawurlencode($p['wepoint_orden_id']))['data'] ?? [];
    $estado_wp = trim((string)($ov['estado'] ?? ''));
    if ($estado_wp === '') throw new Exception('WePoint no devolvió el estado de la orden ' . $p['wepoint_orden_id'] . '.');
    if (in_array(mb_strtolower($estado_wp), ['cancelada', 'anulada'], true)) throw new Exception('La orden está ' . mb_strtolower($estado_wp) . ' en WePoint: el pedido no se despachó, no se reabre.');

    $db = db();
    $db->beginTransaction();
    try {
        $p = q("SELECT * FROM pedidos WHERE id=? FOR UPDATE", [$id])->fetch();
        if ($p['estado'] !== 'cancelado') throw new Exception('El pedido cambió mientras se consultaba WePoint. Volvé a abrirlo.');
        $cancelado_at = q("SELECT MAX(created_at) FROM historial WHERE entidad='pedido' AND entidad_id=? AND estado='cancelado'", [$id])->fetchColumn();
        foreach (q("SELECT item_id, SUM(cantidad) cantidad, SUM(fisico) fisico FROM pedido_items WHERE pedido_id=? AND item_id IS NOT NULL GROUP BY item_id", [$id])->fetchAll() as $l) {
            $it = q("SELECT stock, stock_sync_at FROM items WHERE id=? FOR UPDATE", [$l['item_id']])->fetch();
            if (!$it) continue;
            $baja = (!$it['stock_sync_at'] || !$cancelado_at || $it['stock_sync_at'] < $cancelado_at) ? min((int)$l['fisico'], max(0, (int)$it['stock'])) : 0;
            q("UPDATE items SET stock = stock - ?, limite = IF(limite IS NULL, NULL, GREATEST(limite - ?, 0)) WHERE id=?", [$baja, $l['cantidad'], $l['item_id']]);
            registrar_movimiento((int)$l['item_id'], 'venta', -$baja, ['pedido_id' => $id, 'cliente_id' => (int)$p['cliente_id'], 'usuario' => $usuario, 'detalle' => 'Pedido reabierto: WePoint lo despachó']);
            if ($estado === 'entregado') q("INSERT IGNORE INTO cliente_items (cliente_id, item_id, origen) VALUES (?,?,'compra')", [$p['cliente_id'], $l['item_id']]);
        }
        if ($p['cupon_codigo']) q("UPDATE cupones SET usos = usos + 1 WHERE codigo=?", [$p['cupon_codigo']]);
        q("UPDATE pedidos SET estado=?, wepoint_estado=?, wepoint_error=NULL WHERE id=?", [$estado, $estado_wp, $id]);
        registrar_historial('pedido', $id, $estado, 'Pedido reabierto: la orden siguió en WePoint (' . $estado_wp . ').', $usuario);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    return $estado_wp;
}

// ─── Pedidos sin pagar ──────────────────────────────────────────────────────
// Un pedido sin pagar retiene unidades que otro puede estar esperando. El día anterior al plazo se avisa, y si no
// llega el comprobante (transferencia) o el pago (Mercado Pago) se cancela y el stock vuelve. Lo corre el cron de WePoint.
// - Nunca se cancela sin haber avisado PAGO_AVISO_HORAS antes: a los pedidos viejos primero les llega el aviso.
// - Con Mercado Pago, antes de avisar o cancelar se consulta el pago en su API: si está en proceso no se toca, y si
//   Mercado Pago no responde se deja para la próxima pasada.

const PAGO_DIAS = 3;
const PAGO_AVISO_HORAS = 24;

// SQL (tabla pedidos, sin alias): esperan el pago y se cancelan solos. Un pago aprobado que no confirmó el pedido
// (otro monto) lo revisa el operador a mano: ese no se cancela. Tampoco uno que ya tiene orden en WePoint: lo están armando.
const SQL_PAGO_PENDIENTE = "(estado='pendiente' AND sin_vencimiento=0 AND wepoint_orden_id IS NULL AND ((pago_metodo='transferencia' AND comprobante IS NULL)
    OR (pago_metodo='mercadopago' AND COALESCE(mp_estado,'') NOT LIKE 'approved%')))";

/** Hasta cuándo puede pagar (timestamp), o null si el pedido no se cancela solo. */
function pedido_pago_vence(array $p): ?int {
    if ($p['estado'] !== 'pendiente' || $p['sin_vencimiento'] || $p['wepoint_orden_id']) return null;
    if ($p['pago_metodo'] === 'transferencia') {
        if ($p['comprobante']) return null;
    } elseif (!mp_activo() || preg_match('/^(approved|pending|in_process|authorized)/', (string)$p['mp_estado'])) {
        return null;
    }
    $aviso = $p['pago_aviso_at'] ? strtotime($p['pago_aviso_at']) : time();
    return max(strtotime($p['created_at']) + PAGO_DIAS * 86400, $aviso + PAGO_AVISO_HORAS * 3600);
}

/** Avisa a los que están por vencer y cancela los vencidos. */
function pedidos_impagos(): array {
    require_once __DIR__ . '/notificaciones.php';
    $res = ['avisados' => 0, 'cancelados' => 0, 'errores' => []];
    $impago = SQL_PAGO_PENDIENTE . (mp_activo() ? '' : " AND pago_metodo='transferencia'");
    $vencido = "$impago AND created_at <= NOW() - INTERVAL " . PAGO_DIAS . ' DAY AND pago_aviso_at <= NOW() - INTERVAL ' . PAGO_AVISO_HORAS . ' HOUR';
    $por_vencer = "$impago AND pago_aviso_at IS NULL AND created_at <= NOW() - INTERVAL " . (PAGO_DIAS * 24 - PAGO_AVISO_HORAS) . ' HOUR';
    $fallas_mp = 0;   // si Mercado Pago no responde, no se insiste pedido por pedido

    foreach (q("SELECT id, pago_metodo FROM pedidos WHERE $vencido ORDER BY id LIMIT 50")->fetchAll() as $p) {
        $id = (int)$p['id'];
        $mp = $p['pago_metodo'] === 'mercadopago';
        if ($mp && $fallas_mp >= 2) continue;
        try {
            if ($mp && (mp_pago_en_curso($id) || !mp_cerrar_link($id))) continue;
            // Se vuelve a mirar justo antes: puede haber subido el comprobante o pagado recién
            if (!q("SELECT 1 FROM pedidos WHERE id=? AND $vencido", [$id])->fetchColumn()) continue;
            pedido_cambiar_estado($id, 'cancelado', 'Pasaron ' . PAGO_DIAS . ' días y ' . ($mp
                ? 'no se completó el pago con Mercado Pago. '
                : 'no recibimos el comprobante de la transferencia. Si ya transferiste, respondé este mail con el comprobante y lo resolvemos. ')
                . 'Si todavía querés los números, podés hacer el pedido de nuevo.', true, 'Cancelación automática');
            $res['cancelados']++;
        } catch (Throwable $e) {
            if (db()->inTransaction()) db()->rollBack();
            if ($mp) $fallas_mp++;
            $res['errores'][] = "#$id: " . $e->getMessage();
        }
    }

    $transferencias = [];
    foreach (q("SELECT id, pago_metodo FROM pedidos WHERE $por_vencer ORDER BY id LIMIT 50")->fetchAll() as $p) {
        $id = (int)$p['id'];
        $mp = $p['pago_metodo'] === 'mercadopago';
        if ($mp && $fallas_mp >= 2) continue;
        try {
            if ($mp && mp_pago_en_curso($id)) continue;
            // Se marca primero: si dos pasadas se cruzan, el aviso sale una sola vez
            if (!q("UPDATE pedidos SET pago_aviso_at=NOW() WHERE id=? AND $por_vencer", [$id])->rowCount()) continue;
            notificar_pago_por_vencer($id);
            $res['avisados']++;
            if (!$mp) $transferencias[] = $id;
        } catch (Throwable $e) {
            if ($mp) $fallas_mp++;
            $res['errores'][] = "#$id: " . $e->getMessage();
        }
    }
    if ($transferencias) notificar_operador_por_vencer($transferencias);   // por si la plata ya está en el banco
    return $res;
}

// Borra un pedido de prueba (solo maestros, admin/pedido.php). Si no estaba cancelado, antes lo cancela sin avisar
// para devolver el stock y el uso del cupón. Las reservas y arrepentimientos que lo nombraban quedan sin pedido.
function pedido_borrar(int $id, string $usuario): void {
    $estado = q("SELECT estado FROM pedidos WHERE id=?", [$id])->fetchColumn();
    if ($estado === false) throw new Exception('Pedido no encontrado.');
    if ($estado !== 'cancelado') pedido_cambiar_estado($id, 'cancelado', 'Cancelado para borrarlo (prueba).', false, $usuario);
    $comprobante = q("SELECT comprobante FROM pedidos WHERE id=?", [$id])->fetchColumn();
    $db = db();
    $db->beginTransaction();
    q("UPDATE reservas SET pedido_id=NULL WHERE pedido_id=?", [$id]);
    q("UPDATE arrepentimientos SET pedido_id=NULL WHERE pedido_id=?", [$id]);
    q("DELETE FROM historial WHERE entidad='pedido' AND entidad_id=?", [$id]);
    q("DELETE FROM pedidos WHERE id=?", [$id]);
    $db->commit();
    comprobante_borrar_archivo($comprobante ?: null);
}

// ─── Palabra clave de retiro ────────────────────────────────────────────────
// Una sola palabra, corta y fácil de recordar, con la onda de MeFaltaUno (aventuras, héroes, colecciones):
// "COMETA", "TESORO", "JAGUAR". Le llega al cliente en el mail de "Llegó a tu kiosco" y está en la constancia
// que imprime el kiosco: antes de entregar, el kiosquero se la pide a quien retira. Sin tildes ni ñ, para que
// nadie dude cómo se dice o se escribe.
const PALABRAS_CLAVE = [
    'RAYO', 'TRUENO', 'COMETA', 'ESCUDO', 'COHETE', 'ROBOT', 'NINJA', 'MAGO', 'TESORO', 'MAPA', 'ESTRELLA', 'PLANETA',
    'LUNA', 'TORNADO', 'METEORO', 'GALAXIA', 'CAPA', 'ANTIFAZ', 'ESPADA', 'CORONA', 'CASTILLO', 'BARCO', 'GLOBO', 'TREN',
    'FARO', 'ANCLA', 'TIGRE', 'LOBO', 'PUMA', 'JAGUAR', 'ZORRO', 'PANDA', 'KOALA', 'CANGURO', 'BALLENA', 'PULPO', 'CEBRA',
    'JIRAFA', 'GORILA', 'BISONTE', 'MAMUT', 'TROMPO', 'PELOTA', 'DADO', 'FIGURITA', 'PORTADA', 'CUENTO', 'AVENTURA', 'PILOTO',
    'TURBO', 'RADAR', 'CRISTAL', 'DIAMANTE', 'MEDALLA', 'TROFEO', 'COPA', 'BANDERA', 'VOLANTE', 'MOTOR', 'CASCO', 'BRUMA',
    'SELVA', 'DESIERTO', 'ISLA', 'OASIS', 'PIRATA', 'VIKINGO', 'GIGANTE', 'CENTELLA', 'CHISPA', 'LINTERNA', 'TELESCOPIO', 'ASTRONAUTA',
];

/** La palabra clave del pedido: se sortea la primera vez que se necesita y queda fija. */
function pedido_palabra_clave(int $id): string {
    $p = q("SELECT palabra_clave, punto_id, envio_punto FROM pedidos WHERE id=?", [$id])->fetch();
    if (!$p) return '';
    if ($p['palabra_clave']) return $p['palabra_clave'];
    // Que no se repita con otro pedido sin retirar del mismo kiosco
    $usadas = q("SELECT palabra_clave FROM pedidos WHERE palabra_clave IS NOT NULL AND estado NOT IN ('entregado','cancelado')
                 AND (punto_id <=> ?) AND (envio_punto <=> ?)", [$p['punto_id'], $p['envio_punto']])->fetchAll(PDO::FETCH_COLUMN);
    $libres = array_values(array_diff(PALABRAS_CLAVE, $usadas)) ?: PALABRAS_CLAVE;
    $clave = $libres[random_int(0, count($libres) - 1)];
    q("UPDATE pedidos SET palabra_clave=? WHERE id=? AND palabra_clave IS NULL", [$clave, $id]);
    return (string)q("SELECT palabra_clave FROM pedidos WHERE id=?", [$id])->fetchColumn();
}

/** Estados con el pago ya confirmado: recién ahí se puede imprimir la constancia de entrega. */
const ESTADOS_CON_PAGO = ['confirmado', 'preparando', 'en_camino', 'enviado', 'entregado'];
