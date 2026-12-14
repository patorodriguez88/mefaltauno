<?php
// Reservas: cuando aparece stock de un número que alguien estaba buscando ("Me falta"), se le guarda
// a esa persona por RESERVA_HORAS para que no se lo compre otro.
// - fila_item(): quién espera un número y en qué orden: priorizados por el operador (⭐), abonados, búsquedas por
//   fecha. La usan el reparto automático y la pantalla admin/fila.php, así las dos muestran siempre lo mismo.
// - fila_asignar(): el operador le da una unidad a alguien de la fila aunque no sea el primero; si está reservada
//   para otro se la pasa (reserva 'pasada'), y el que la pierde vuelve a su lugar y recibe un aviso.
// - reservas_asignar(): automática (cron de WePoint, al crear/vincular un número, al liberar una reserva).
// - reservas_vencer(): las que pasaron el plazo se liberan y pasan al siguiente (o vuelven a la venta).
// - El operador puede reservar a mano, extender o liberar desde el pedido de faltantes.
// disponible() (bootstrap) descuenta lo reservado para otros y suma lo reservado para quien mira.

const RESERVA_HORAS = 72;

// Reservas activas: [item_id => [cliente_id => cantidad]]. Cacheado por request; $refrescar dentro de transacciones.
function reservas_mapa(bool $refrescar = false): array {
    static $mapa = null;
    if ($mapa !== null && !$refrescar) return $mapa;
    $mapa = [];
    foreach (q("SELECT item_id, cliente_id, SUM(cantidad) AS cant FROM reservas WHERE estado='activa' AND stock='fisico' AND vence_at > NOW() GROUP BY item_id, cliente_id") as $r) {
        $mapa[(int)$r['item_id']][(int)$r['cliente_id']] = (int)$r['cant'];
    }
    return $mapa;
}

// Reservas sobre el stock de Brihet (por encargue): [item_id => [cliente_id => cantidad]]
function reservas_mapa_encargue(bool $refrescar = false): array {
    static $mapa = null;
    if ($mapa !== null && !$refrescar) return $mapa;
    $mapa = [];
    foreach (q("SELECT item_id, cliente_id, SUM(cantidad) AS cant FROM reservas WHERE estado='activa' AND stock='encargue' AND vence_at > NOW() GROUP BY item_id, cliente_id") as $r) {
        $mapa[(int)$r['item_id']][(int)$r['cliente_id']] = (int)$r['cant'];
    }
    return $mapa;
}

// Reserva activa de un cliente para un número (para mostrarle "te lo guardamos hasta…")
function reserva_de(int $item_id, ?int $cliente_id): ?array {
    if (!$cliente_id) return null;
    return q("SELECT * FROM reservas WHERE item_id=? AND cliente_id=? AND estado='activa' AND vence_at > NOW() ORDER BY vence_at LIMIT 1", [$item_id, $cliente_id])->fetch() ?: null;
}

// $stock: 'fisico' (depósito, entrega en 24 h) o 'encargue' (unidad de Brihet, plazos del editor)
// $avisar=false: no manda el mail (lo manda después quien llama, con reserva_avisar o agrupado)
function reserva_crear(int $item_id, int $cliente_id, ?int $solicitud_item_id, string $origen, string $usuario, string $stock = 'fisico',
                       ?int $abono_id = null, bool $avisar = true, ?int $viene_de = null): int {
    q("INSERT INTO reservas (item_id, cliente_id, solicitud_item_id, abono_id, cantidad, stock, estado, origen, usuario, viene_de, vence_at)
       VALUES (?,?,?,?,1,?,'activa',?,?,?, DATE_ADD(NOW(), INTERVAL " . RESERVA_HORAS . " HOUR))",
      [$item_id, $cliente_id, $solicitud_item_id, $abono_id, $stock, $origen, $usuario, $viene_de]);
    $rid = (int)db()->lastInsertId();
    // La ⭐ ya cumplió: si deja vencer la reserva, no conserva la prioridad
    q("DELETE FROM prioridades WHERE item_id=? AND cliente_id=?", [$item_id, $cliente_id]);
    reservas_mapa(true);
    reservas_mapa_encargue(true);
    if ($aviso = reserva_aviso($rid)) {
        registrar_historial('solicitud', $aviso['solicitud_id'], 'conseguido', $aviso['nota'], $usuario);
        solicitud_actualizar($aviso['solicitud_id'], $aviso['nota']);
    }
    if ($avisar) reserva_avisar($rid);
    return $rid;
}

// El texto de "¡Lo encontramos!" de una reserva que nació de una búsqueda (null si es solo de abono)
function reserva_aviso(int $rid): ?array {
    $r = q("SELECT r.stock, r.vence_at, si.solicitud_id, i.numero, c.nombre AS coleccion, c.slug FROM reservas r
            JOIN solicitud_items si ON si.id=r.solicitud_item_id JOIN items i ON i.id=r.item_id JOIN colecciones c ON c.id=i.coleccion_id
            WHERE r.id=?", [$rid])->fetch();
    if (!$r) return null;
    return ['solicitud_id' => (int)$r['solicitud_id'], 'path' => 'coleccion.php?c=' . urlencode($r['slug']),
            'nota' => '¡Lo encontramos! ' . $r['coleccion'] . ' ' . num((int)$r['numero'])
                . ($r['stock'] === 'encargue' ? ' está disponible por encargue (la entrega queda sujeta a los plazos del editor). Te lo guardamos hasta el ' : ' te lo guardamos hasta el ')
                . fecha($r['vence_at']) . '. Pasado ese plazo vuelve a la venta.'];
}

function reserva_avisar(int $rid): void {
    $r = q("SELECT cliente_id, abono_id FROM reservas WHERE id=?", [$rid])->fetch();
    if (!$r) return;
    if ($r['abono_id']) abono_mail_reservas((int)$r['cliente_id'], [$rid]);
    elseif ($aviso = reserva_aviso($rid)) notificar_reserva($aviso['solicitud_id'], $aviso['nota'], $aviso['path']);
}

// ─── La fila de cada número ─────────────────────────────────────────────────

// SQL (alias si, s): ese número de la búsqueda todavía espera, o sea que no se le reservó nunca (o se le sacó para
// dárselo a otro), no tiene otra reserva activa y no lo consiguió por otro lado. Cada número de una búsqueda
// espera por su cuenta: que aparezca uno no saca a los demás de la fila.
const SQL_SIN_CONSEGUIR = "(NOT EXISTS (SELECT 1 FROM reservas r WHERE r.solicitud_item_id=si.id AND r.estado<>'pasada')
    AND NOT EXISTS (SELECT 1 FROM reservas r WHERE r.item_id=si.item_id AND r.cliente_id=s.cliente_id AND r.estado='activa')
    AND NOT EXISTS (SELECT 1 FROM cliente_items ci WHERE ci.item_id=si.item_id AND ci.cliente_id=s.cliente_id)
    AND NOT EXISTS (SELECT 1 FROM pedido_items pi JOIN pedidos p ON p.id=pi.pedido_id
                    WHERE pi.item_id=si.item_id AND p.cliente_id=s.cliente_id AND p.estado<>'cancelado'))";
const SQL_EN_FILA = "(si.item_id IS NOT NULL AND s.estado IN ('pendiente','buscando') AND " . SQL_SIN_CONSEGUIR . ")";

/**
 * Quiénes esperan un número, en el orden en que les toca: ⭐ (por cuándo se marcó), abonados (por antigüedad del
 * abono) y búsquedas (por fecha del pedido). Cada cliente aparece una sola vez.
 */
function fila_item(int $item_id): array {
    $fila = [];
    foreach (abonos_en_fila($item_id) as $a) {
        $fila[(int)$a['cliente_id']] = $a + ['si_id' => null, 'solicitud_id' => null];
    }
    foreach (q("SELECT si.id AS si_id, si.solicitud_id, s.cliente_id, s.created_at AS desde, c.nombre, c.apellido, c.email
                FROM solicitud_items si JOIN solicitudes s ON s.id=si.solicitud_id JOIN clientes c ON c.id=s.cliente_id
                WHERE si.item_id=? AND " . SQL_EN_FILA . " ORDER BY s.created_at, si.id", [$item_id]) as $b) {
        $cid = (int)$b['cliente_id'];
        if (!isset($fila[$cid])) $fila[$cid] = $b + ['abono_id' => null];
        elseif ($fila[$cid]['si_id'] === null) {   // es abonado y además lo pidió: un solo lugar, con los dos datos
            $fila[$cid]['si_id'] = $b['si_id'];
            $fila[$cid]['solicitud_id'] = $b['solicitud_id'];
        }
    }
    $star = [];
    foreach (q("SELECT * FROM prioridades WHERE item_id=? ORDER BY created_at, id", [$item_id]) as $p) {
        $cid = (int)$p['cliente_id'];
        if (!isset($fila[$cid])) continue;
        $star[] = $fila[$cid] + ['prioridad_at' => $p['created_at'], 'prioridad_por' => $p['usuario']];
        unset($fila[$cid]);
    }
    return array_merge($star, array_map(fn($f) => $f + ['prioridad_at' => null, 'prioridad_por' => null], array_values($fila)));
}

/** Los que tuvieron la reserva y no compraron: salieron de la fila, pero el operador puede volver a darles una. */
function fila_vencidos(int $item_id): array {
    $esperan = array_column(fila_item($item_id), 'cliente_id');
    $out = [];
    foreach (q("SELECT r.cliente_id, r.solicitud_item_id AS si_id, si.solicitud_id, r.abono_id, r.estado, r.vence_at AS desde, c.nombre, c.apellido, c.email
                FROM reservas r JOIN clientes c ON c.id=r.cliente_id LEFT JOIN solicitud_items si ON si.id=r.solicitud_item_id
                LEFT JOIN abonos a ON a.id=r.abono_id LEFT JOIN solicitudes s ON s.id=si.solicitud_id
                WHERE r.item_id=? AND r.estado IN ('vencida','liberada') AND (si.id IS NOT NULL OR a.id IS NOT NULL)
                  AND (s.id IS NULL OR s.estado NOT IN ('cancelada','no_disponible'))
                  AND NOT EXISTS (SELECT 1 FROM reservas r2 WHERE r2.item_id=r.item_id AND r2.cliente_id=r.cliente_id AND r2.estado='activa')
                  AND NOT EXISTS (SELECT 1 FROM cliente_items ci WHERE ci.item_id=r.item_id AND ci.cliente_id=r.cliente_id)
                  AND NOT EXISTS (SELECT 1 FROM pedido_items pi JOIN pedidos p ON p.id=pi.pedido_id
                                  WHERE pi.item_id=r.item_id AND p.cliente_id=r.cliente_id AND p.estado<>'cancelado')
                ORDER BY r.id DESC", [$item_id]) as $r) {
        if (!in_array($r['cliente_id'], $esperan)) $out[(int)$r['cliente_id']] ??= $r;
    }
    return array_values($out);
}

/**
 * Por qué no se puede sumar a un cliente a la fila de un número (ya está, ya lo tiene reservado, lo compró o lo marcó
 * como "Lo tengo"), o null si se puede. $fila: la de fila_item(), para no pedirla por cada cliente.
 */
function fila_motivo_no(int $item_id, int $cliente_id, array $fila): ?string {
    foreach ($fila as $n => $f) if ((int)$f['cliente_id'] === $cliente_id) return 'Ya está en la fila, en el lugar ' . ($n + 1) . '.';
    if ($r = reserva_de($item_id, $cliente_id)) return 'Ya lo tiene reservado hasta el ' . fecha($r['vence_at']) . '.';
    $ped = q("SELECT p.id FROM pedido_items pi JOIN pedidos p ON p.id=pi.pedido_id WHERE pi.item_id=? AND p.cliente_id=? AND p.estado<>'cancelado' ORDER BY p.id DESC LIMIT 1",
             [$item_id, $cliente_id])->fetchColumn();
    if ($ped) return "Ya lo tiene en el pedido #$ped.";
    if (q("SELECT 1 FROM cliente_items WHERE item_id=? AND cliente_id=?", [$item_id, $cliente_id])->fetchColumn()) return 'Lo marcó como “Lo tengo” en su colección. Si lo necesita, que lo destilde.';
    return null;
}

/** Clientes por nombre, mail o teléfono: tienen que aparecer todas las palabras ("alejandro torres"). */
function clientes_buscar(string $texto, int $max = 20): array {
    $palabras = preg_split('/\s+/', trim($texto), -1, PREG_SPLIT_NO_EMPTY);
    if (!$palabras) return [];
    $donde = implode(' AND ', array_fill(0, count($palabras), "CONCAT_WS(' ', nombre, apellido, email, telefono) LIKE ?"));
    return q("SELECT id, nombre, apellido, email, telefono FROM clientes WHERE $donde ORDER BY nombre, apellido LIMIT $max",
             array_map(fn($p) => '%' . addcslashes($p, '%_\\') . '%', $palabras))->fetchAll();
}

/**
 * El operador suma a un cliente a la fila (lo pidió por WhatsApp o teléfono). Queda como una búsqueda suya, la ve en
 * su cuenta, y entra último salvo que vaya con ⭐. No se le manda mail: el primero que recibe es el de la reserva.
 */
function fila_agregar(int $item_id, int $cliente_id, bool $prioridad, string $usuario): void {
    $it = q("SELECT i.titulo FROM items i WHERE i.id=?", [$item_id])->fetch();
    if (!$it) throw new Exception('Ese número ya no existe.');
    if (!q("SELECT 1 FROM clientes WHERE id=?", [$cliente_id])->fetchColumn()) throw new Exception('Ese cliente ya no existe.');
    if ($motivo = fila_motivo_no($item_id, $cliente_id, fila_item($item_id))) throw new Exception($motivo);
    $db = db();
    $db->beginTransaction();
    try {
        q("INSERT INTO solicitudes (cliente_id, estado) VALUES (?, 'buscando')", [$cliente_id]);
        $sol = (int)$db->lastInsertId();
        q("INSERT INTO solicitud_items (solicitud_id, item_id, descripcion) VALUES (?,?,?)", [$sol, $item_id, mb_substr(item_nombre($item_id) . ' — ' . $it['titulo'], 0, 255)]);
        registrar_historial('solicitud', $sol, 'buscando', 'Lo agregó un operador a la fila de ' . item_nombre($item_id) . '.', $usuario);
        if ($prioridad) fila_prioridad($item_id, $cliente_id, true, $usuario);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}

/** Marca o saca la ⭐ de un cliente para un número. Vale aunque todavía no haya stock. */
function fila_prioridad(int $item_id, int $cliente_id, bool $si, string $usuario): void {
    $f = array_values(array_filter(fila_item($item_id), fn($f) => (int)$f['cliente_id'] === $cliente_id))[0] ?? null;
    if (!$f) throw new Exception('Ese cliente ya no está en la fila de este número.');
    if ($si === (bool)$f['prioridad_at']) return;
    if ($si) q("INSERT IGNORE INTO prioridades (item_id, cliente_id, usuario) VALUES (?,?,?)", [$item_id, $cliente_id, $usuario]);
    else q("DELETE FROM prioridades WHERE item_id=? AND cliente_id=?", [$item_id, $cliente_id]);
    if ($f['solicitud_id']) {
        registrar_historial('solicitud', (int)$f['solicitud_id'], q("SELECT estado FROM solicitudes WHERE id=?", [$f['solicitud_id']])->fetchColumn(),
            ($si ? '⭐ Con prioridad: ' : 'Se le sacó la prioridad: ') . item_nombre($item_id) . '.', $usuario);
    }
}

/**
 * Por qué un cliente con la reserva hecha igual no puede comprar el número, o null si puede. La reserva guarda una
 * unidad, pero si el número está congelado, con el tope en 0 o el depósito se quedó sin stock, en la tienda le figura sin stock.
 */
function reserva_no_comprable(int $item_id, int $cliente_id): ?string {
    $it = q("SELECT i.*, c.activa, c.proximamente FROM items i JOIN colecciones c ON c.id=i.coleccion_id WHERE i.id=?", [$item_id])->fetch();
    if (!$it) return 'el número ya no existe.';
    if (!$it['activo'] || !$it['activa']) return 'el número o su colección no están publicados.';
    if ($it['proximamente']) return 'la colección está en Próximamente.';
    if (comprable($it, $cliente_id) > 0) return null;
    if ($it['congelado']) return 'el número está congelado. Descongelalo desde la colección: la unidad reservada no la puede comprar otro.';
    if ($it['limite'] !== null && (int)$it['limite'] <= 0) return 'el número tiene el tope de venta en 0. Subilo desde la colección.';
    if (disponible_total($it, $cliente_id) > 0) return 'ya llegó al máximo de ' . (int)$it['max_por_cliente'] . ' por cliente.';
    if ((int)$it['stock'] <= 0 && (int)$it['brihet_stock'] <= 0) return 'no hay stock: WePoint informa 0 unidades para vender. Puede que la última esté en un pedido.';
    return 'hay más reservas que unidades (depósito: ' . max(0, (int)$it['stock']) . '). Liberá alguna de las otras.';
}

/**
 * El operador le da una unidad a alguien de la fila (o a quien dejó vencer la suya), sin importar el orden.
 * $de: 'libre' (unidad del depósito sin reservar), 'encargue' (stock de Brihet) o el id de la reserva de otro cliente.
 */
function fila_asignar(int $item_id, int $cliente_id, string $de, string $usuario): void {
    $db = db();
    $db->beginTransaction();
    try {
        // El mismo bloqueo que usa el checkout: nadie compra esa unidad mientras se cambia de manos
        $it = q("SELECT * FROM items WHERE id=? FOR UPDATE", [$item_id])->fetch();
        if (!$it) throw new Exception('Ese número ya no existe.');
        reservas_mapa(true);
        reservas_mapa_encargue(true);
        $f = null;
        foreach (array_merge(fila_item($item_id), fila_vencidos($item_id)) as $x) if ((int)$x['cliente_id'] === $cliente_id) { $f = $x; break; }
        if (!$f) throw new Exception('Ese cliente ya no espera este número: puede que ya lo tenga reservado o lo haya comprado.');
        $stock = 'fisico';
        $r = null;
        if ($de === 'libre') {
            if (reservas_libres($it) < 1) throw new Exception('Ya no quedan unidades libres en el depósito. Elegí de quién tomarla.');
        } elseif ($de === 'encargue') {
            if (disponible_encargue($it, null) < 1) throw new Exception('Brihet ya no tiene unidades libres de este número.');
            $stock = 'encargue';
        } else {
            $r = q("SELECT * FROM reservas WHERE id=? AND item_id=? AND estado='activa' AND vence_at > NOW() FOR UPDATE", [(int)$de, $item_id])->fetch();
            if (!$r) throw new Exception('Esa reserva ya no está activa: puede que la hayan comprado recién.');
            $stock = $r['stock'];
            q("UPDATE reservas SET estado='pasada' WHERE id=?", [$r['id']]);
        }
        $rid = reserva_crear($item_id, $cliente_id, $f['si_id'] ? (int)$f['si_id'] : null, 'manual', $usuario, $stock,
                             $f['abono_id'] ? (int)$f['abono_id'] : null, false, $r ? (int)$r['id'] : null);
        // Que no le llegue el mail de algo que no va a poder comprar
        if ($no = reserva_no_comprable($item_id, $cliente_id)) throw new Exception('No se asignó, porque no lo podría comprar: ' . $no);
        if ($r && $r['solicitud_item_id'] && ($sol = (int)q("SELECT solicitud_id FROM solicitud_items WHERE id=?", [$r['solicitud_item_id']])->fetchColumn())) {
            $nota = 'Tuvimos que reasignar la unidad de ' . item_nombre($item_id) . ' que te guardábamos. Seguís en la lista, en el mismo lugar, y te avisamos apenas tengamos otra.';
            solicitud_actualizar($sol, $nota);
            registrar_historial('solicitud', $sol, 'buscando', $nota, $usuario);
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        reservas_mapa(true);
        reservas_mapa_encargue(true);
        throw $e;
    }
    // Los mails, recién cuando el cambio quedó guardado
    reserva_avisar($rid);
    if ($r) notificar_reserva_pasada((int)$r['cliente_id'], $item_id);
}

/** "Leyendas de la Moda N° 03" */
function item_nombre(int $item_id): string {
    $i = q("SELECT i.numero, c.nombre FROM items i JOIN colecciones c ON c.id=i.coleccion_id WHERE i.id=?", [$item_id])->fetch();
    return $i ? $i['nombre'] . ' ' . num((int)$i['numero']) : 'ese número';
}

/**
 * El estado de una búsqueda según sus números, después de cada movimiento de reservas: si alguno sigue esperando,
 * queda abierta; si no, "¡Lo encontramos!" mientras haya algo reservado o comprado, y "Reserva vencida" si no compró nada.
 */
function solicitud_actualizar(int $id, ?string $respuesta = null): void {
    $s = q("SELECT id, estado FROM solicitudes WHERE id=?", [$id])->fetch();
    if (!$s) return;
    $n = q("SELECT COALESCE(SUM(si.item_id IS NULL OR " . SQL_SIN_CONSEGUIR . "),0) AS esperan,
                   COALESCE(SUM(EXISTS (SELECT 1 FROM reservas r WHERE r.solicitud_item_id=si.id AND r.estado='activa')),0) AS activas,
                   COALESCE(SUM(EXISTS (SELECT 1 FROM reservas r WHERE r.solicitud_item_id=si.id AND r.estado='usada')),0) AS compradas,
                   COALESCE(SUM(EXISTS (SELECT 1 FROM reservas r WHERE r.solicitud_item_id=si.id AND r.estado IN ('vencida','liberada'))),0) AS cerradas
            FROM solicitud_items si JOIN solicitudes s ON s.id=si.solicitud_id WHERE s.id=?", [$id])->fetch();
    $nuevo = $s['estado'];
    if (in_array($s['estado'], ['cancelada', 'no_disponible'], true)) {
        if ($n['activas']) $nuevo = 'conseguido';   // el operador la había cerrado y ahora le reservó uno
    } elseif ($n['esperan']) {
        if ($s['estado'] !== 'pendiente') $nuevo = 'buscando';   // "pendiente" es que el operador todavía no la miró
    } elseif ($n['activas'] || $n['compradas']) {
        $nuevo = 'conseguido';
    } elseif ($n['cerradas']) {
        $nuevo = 'vencida';
    }
    q("UPDATE solicitudes SET estado=?, respuesta=COALESCE(?, respuesta) WHERE id=?", [$nuevo, $respuesta, $id]);
}

// Búsquedas de varios números que quedaron en "¡Lo encontramos!" porque apareció uno solo, con otros sin conseguir
// (pasaba hasta la versión 45 del esquema). Al destrabarlas, los que faltan vuelven a la fila con su fecha original.
function busquedas_trabadas(): array {
    return array_map('intval', q("SELECT s.id FROM solicitudes s WHERE s.estado='conseguido'
        AND EXISTS (SELECT 1 FROM solicitud_items si JOIN reservas r ON r.solicitud_item_id=si.id WHERE si.solicitud_id=s.id)
        AND EXISTS (SELECT 1 FROM solicitud_items si WHERE si.solicitud_id=s.id AND si.item_id IS NOT NULL AND " . SQL_SIN_CONSEGUIR . ")")->fetchAll(PDO::FETCH_COLUMN));
}

function busquedas_destrabar(array $ids): void {
    if ($ids) q("UPDATE solicitudes SET estado='buscando' WHERE estado='conseguido' AND id IN (" . implode(',', array_map('intval', $ids)) . ")");
}

// A quién se le reservaría algo (y le llegaría un mail) si se destraban ahora. Lo simula y lo deshace: no cambia nada.
function busquedas_destrabar_plan(array $ids): array {
    if (!$ids) return [];
    $plan = [];
    $db = db();
    $db->beginTransaction();
    try {
        busquedas_destrabar($ids);
        foreach (reservas_repartibles() as $it) {
            foreach (array_slice(fila_item((int)$it['id']), 0, reservas_libres($it)) as $f) {
                $plan[] = ['cliente' => nombre_cliente($f), 'email' => $f['email'], 'numero' => item_nombre((int)$it['id'])];
            }
        }
    } finally {
        $db->rollBack();
    }
    return $plan;
}

// Unidades que se pueden reservar ahora (stock que nadie tiene reservado)
function reservas_libres(array $it): int {
    $st = !empty($it['congelado']) ? 0 : max(0, (int)$it['stock']);
    if (isset($it['limite']) && $it['limite'] !== null) $st = min($st, max(0, (int)$it['limite']));
    return max(0, $st - array_sum(reservas_mapa()[(int)$it['id']] ?? []));
}

// Números con stock que alguien espera. Solo lo que se puede comprar: publicado y en una colección activa que ya se vende
function reservas_repartibles(): array {
    return q("SELECT i.id, i.stock, i.congelado, i.limite FROM items i JOIN colecciones c ON c.id=i.coleccion_id AND c.activa=1 AND c.proximamente=0
                WHERE i.activo=1 AND i.congelado=0 AND i.stock>0
                  AND (EXISTS (SELECT 1 FROM solicitud_items si JOIN solicitudes s ON s.id=si.solicitud_id WHERE si.item_id=i.id AND s.estado IN ('pendiente','buscando'))
                       OR EXISTS (SELECT 1 FROM abonos a WHERE a.coleccion_id=i.coleccion_id AND a.estado='activo' AND i.numero>=a.desde_numero AND i.llegada_at>=a.activo_desde))
                ORDER BY i.id")->fetchAll();
}

// Reserva automática: cada número con unidades libres se reparte siguiendo su fila (fila_item).
// Cada búsqueda tiene una sola reserva automática por número: si la dejó vencer, no se le vuelve a reservar sola.
function reservas_asignar(): int {
    $n = 0;
    $abonados = [];   // a los abonados, un solo mail con todo lo que se les guardó en esta pasada
    foreach (reservas_repartibles() as $it) {
        $libres = reservas_libres($it);
        if ($libres < 1) continue;
        foreach (array_slice(fila_item((int)$it['id']), 0, $libres) as $f) {
            $abono = $f['abono_id'] ? (int)$f['abono_id'] : null;
            $rid = reserva_crear((int)$it['id'], (int)$f['cliente_id'], $f['si_id'] ? (int)$f['si_id'] : null, $abono ? 'abono' : 'auto',
                                 $abono ? 'Abono' : 'Reserva automática', 'fisico', $abono, !$abono);
            if ($abono) $abonados[(int)$f['cliente_id']][] = $rid;
            $n++;
        }
    }
    foreach ($abonados as $cliente_id => $rids) abono_mail_reservas($cliente_id, $rids);
    return $n;
}

// Libera las reservas vencidas y reasigna. Devuelve cuántas vencieron.
function reservas_vencer(): int {
    $vencidas = q("SELECT r.*, si.solicitud_id FROM reservas r LEFT JOIN solicitud_items si ON si.id=r.solicitud_item_id
                   WHERE r.estado='activa' AND r.vence_at <= NOW()")->fetchAll();
    foreach ($vencidas as $r) {
        q("UPDATE reservas SET estado='vencida' WHERE id=?", [$r['id']]);
        if ($r['abono_id']) abono_reserva_vencida((int)$r['abono_id']);
        if ($r['solicitud_id']) {
            registrar_historial('solicitud', (int)$r['solicitud_id'], 'vencida', 'Venció la reserva de ' . item_nombre((int)$r['item_id']) . ': pasaron las ' . RESERVA_HORAS . ' h sin compra.', 'Reserva automática');
            solicitud_actualizar((int)$r['solicitud_id'], 'Se venció la reserva de ' . item_nombre((int)$r['item_id']) . '. Si todavía lo querés, pedilo de nuevo desde la colección.');
        }
    }
    if ($vencidas) {
        reservas_mapa(true);
        reservas_mapa_encargue(true);
        reservas_asignar();
    }
    return count($vencidas);
}

// Al comprar: las reservas del cliente para esos números quedan usadas por el pedido
function reservas_usar(int $cliente_id, int $item_id, int $cantidad, int $pedido_id): void {
    foreach (q("SELECT id, cantidad, abono_id FROM reservas WHERE cliente_id=? AND item_id=? AND estado='activa' ORDER BY vence_at", [$cliente_id, $item_id])->fetchAll() as $r) {
        if ($cantidad <= 0) break;
        q("UPDATE reservas SET estado='usada', pedido_id=? WHERE id=?", [$pedido_id, $r['id']]);
        if ($r['abono_id']) q("UPDATE abonos SET vencidas_seguidas=0 WHERE id=?", [$r['abono_id']]);
        $cantidad -= (int)$r['cantidad'];
    }
}

// Cuántas unidades más puede comprar un cliente: disponible (con reservas) y el máximo por cliente,
// descontando lo que ya compró en pedidos no cancelados. Sin sesión, el máximo se aplica al carrito.
function comprable(array $it, ?int $cliente_id = -1): int {
    if ($cliente_id === -1) $cliente_id = (int)(cliente()['id'] ?? 0) ?: null;
    $n = disponible_total($it, $cliente_id);
    if (isset($it['max_por_cliente']) && $it['max_por_cliente'] !== null) {
        $ya = $cliente_id ? (int)q("SELECT COALESCE(SUM(pi.cantidad),0) FROM pedido_items pi JOIN pedidos p ON p.id=pi.pedido_id
                                     WHERE p.cliente_id=? AND p.estado<>'cancelado' AND pi.item_id=?", [$cliente_id, $it['id']])->fetchColumn() : 0;
        $n = min($n, max(0, (int)$it['max_por_cliente'] - $ya));
    }
    return $n;
}

// Texto para cuando el límite es el máximo por cliente (y no el stock)
function motivo_tope(array $it, int $puede): string {
    if (isset($it['max_por_cliente']) && $it['max_por_cliente'] !== null && $puede < disponible_total($it)) {
        return 'Máximo ' . (int)$it['max_por_cliente'] . ' por cliente' . ($puede ? '' : ': ya llegaste al máximo de ese número') . '.';
    }
    return $puede > 0 ? "Solo quedan $puede unidades." : 'No quedan más unidades de ese número.';
}

function notificar_reserva(int $solicitud_id, string $nota, string $path): void {
    $r = q("SELECT c.nombre, c.email FROM solicitudes s JOIN clientes c ON c.id=s.cliente_id WHERE s.id=?", [$solicitud_id])->fetch();
    if (!$r) return;
    mail_enviar($r['email'], "¡Lo encontramos! Te lo guardamos " . RESERVA_HORAS . " horas",
        '<p>Hola ' . e($r['nombre']) . ',</p><p>' . e($nota) . '</p>' . mail_link($path, 'Comprarlo ahora'));
}

// A quien el operador le sacó la reserva para dársela a otro: se lo decimos, porque le habíamos prometido el plazo
function notificar_reserva_pasada(int $cliente_id, int $item_id): void {
    $c = q("SELECT nombre, email FROM clientes WHERE id=?", [$cliente_id])->fetch();
    if (!$c) return;
    $que = item_nombre($item_id);
    mail_enviar($c['email'], "Un cambio en tu reserva de $que",
        '<p>Hola ' . e($c['nombre']) . ',</p><p>Te habíamos guardado <b>' . e($que) . '</b>, pero quedan muy pocas unidades y tuvimos que reasignar la tuya. Te pedimos disculpas.</p>'
        . '<p><b>No perdés tu lugar:</b> seguís en la lista y te avisamos por mail apenas tengamos otra. No hace falta que lo pidas de nuevo.</p>'
        . mail_link('cuenta.php', 'Ir a mi cuenta'));
}
