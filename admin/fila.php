<?php
// La fila de un número: quién lo tiene reservado, quién lo espera y en qué orden (fila_item, inc/reservas.php).
// Desde acá el operador da prioridad (⭐) o le asigna una unidad a alguien aunque no sea el primero.
// Sin ?item=: los números que alguien está esperando, para elegir uno.
require __DIR__ . '/_inc.php';

$item_id = (int)($_GET['item'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_exigir();
    $cid = (int)($_POST['cliente_id'] ?? 0);
    try {
        if (($_POST['accion'] ?? '') === 'prioridad') {
            $si = !empty($_POST['si']);
            fila_prioridad($item_id, $cid, $si, nombre_cliente($admin));
            flash('ok', $si ? '⭐ Con prioridad: cuando haya una unidad libre, le toca antes que al resto.' : 'Sin prioridad: volvió a su lugar en la fila.');
        } elseif (($_POST['accion'] ?? '') === 'asignar') {
            $de = (string)($_POST['de'] ?? '');
            fila_asignar($item_id, $cid, $de, nombre_cliente($admin));
            flash('ok', 'Asignado por ' . RESERVA_HORAS . ' horas y avisado por mail.' . (ctype_digit($de) ? ' Al que la tenía le avisamos y volvió a la fila.' : ''));
        } elseif (($_POST['accion'] ?? '') === 'agregar') {
            $con = !empty($_POST['prioridad']);
            fila_agregar($item_id, $cid, $con, nombre_cliente($admin));
            $quien = nombre_cliente(q("SELECT nombre, apellido FROM clientes WHERE id=?", [$cid])->fetch());
            reservas_asignar();   // si había una unidad libre, se reparte ahora y no en la próxima pasada del cron
            flash('ok', reserva_de($item_id, $cid) ? "$quien quedó en la fila y, como había una unidad libre, ya la tiene reservada. Le avisamos por mail."
                : "$quien quedó en la fila" . ($con ? ' con prioridad ⭐.' : '.') . ' Cuando le toque una unidad, se le reserva y le llega el mail.');
        } elseif (($_POST['accion'] ?? '') === 'destrabar') {
            $ids = busquedas_trabadas();
            busquedas_destrabar($ids);
            foreach ($ids as $sid) registrar_historial('solicitud', $sid, 'buscando', 'Los números que faltaban volvieron a la fila, con la fecha original.', nombre_cliente($admin));
            $n = reservas_asignar();
            flash('ok', count($ids) . ' búsquedas destrabadas.' . ($n ? " Había stock: $n reservas nuevas, avisadas por mail." : ' Todavía no hay stock de esos números: se reservan cuando entren.'));
        }
    } catch (Exception $e) {
        flash('error', $e->getMessage());
    }
    redirect('admin/fila.php' . ($item_id ? '?item=' . $item_id : ''));
}

if (!$item_id) {
    $nums = q("SELECT i.id, i.numero, i.titulo, i.imagen, i.stock, i.brihet_stock, c.nombre AS coleccion, COUNT(DISTINCT s.cliente_id) AS esperan, MIN(s.created_at) AS desde,
                      (SELECT COUNT(*) FROM reservas r WHERE r.item_id=i.id AND r.estado='activa' AND r.vence_at > NOW()) AS reservadas,
                      (SELECT COUNT(*) FROM prioridades pr WHERE pr.item_id=i.id) AS estrellas
               FROM solicitud_items si JOIN solicitudes s ON s.id=si.solicitud_id JOIN items i ON i.id=si.item_id JOIN colecciones c ON c.id=i.coleccion_id
               WHERE " . SQL_EN_FILA . " GROUP BY i.id ORDER BY esperan DESC, desde LIMIT 300")->fetchAll();
    admin_header('Me faltan por número', 'faltantes');
    ?>
    <div class="section-head">
        <div>
            <h1 style="margin:0">Me faltan</h1>
            <p class="muted" style="margin:0">Los números que los clientes esperan. Entrá a uno para ver su fila, dar prioridad o asignarlo.</p>
        </div>
    </div>
    <?php faltantes_tabs('numero'); ?>
    <?php if ($trabadas = busquedas_trabadas()): $plan = busquedas_destrabar_plan($trabadas); ?>
        <div class="card" style="margin-bottom:16px">
            <h3><?= count($trabadas) === 1 ? 'Hay 1 búsqueda trabada' : 'Hay ' . count($trabadas) . ' búsquedas trabadas' ?></h3>
            <p class="small">Son de clientes que pidieron varios números: apareció uno y los demás salieron de la fila. Al destrabarlas vuelven a esperar con su fecha original.
                Pedidos: <?php foreach ($trabadas as $n => $sid): ?><?= $n ? ', ' : '' ?><a href="<?= url('admin/solicitud.php?id=' . $sid) ?>">#<?= $sid ?></a><?php endforeach; ?>.</p>
            <?php if ($plan): ?>
                <p class="small"><b>Hay stock para <?= count($plan) ?>.</b> Al destrabarlas se les reserva <?= RESERVA_HORAS ?> h y les llega el mail “¡Lo encontramos!”:</p>
                <ul class="small"><?php foreach ($plan as $p): ?><li><?= e($p['cliente']) ?> (<?= e($p['email']) ?>): <?= e($p['numero']) ?></li><?php endforeach; ?></ul>
            <?php else: ?>
                <p class="small"><b>No sale ningún mail:</b> ahora no hay stock libre de esos números.</p>
            <?php endif; ?>
            <form method="post" data-confirmar="<?= $plan ? 'Se hacen ' . count($plan) . ' reservas y sale un mail por cada una.' : 'Vuelven a la fila. No sale ningún mail ahora.' ?>">
                <?= csrf_field() ?><input type="hidden" name="accion" value="destrabar">
                <button class="btn btn-teal btn-chico" type="submit">Destrabarlas</button>
            </form>
        </div>
    <?php endif; ?>
    <div class="tabla-wrap">
        <table class="tabla">
            <tr><th>Número</th><th>Lo piden</th><th>El primero, desde</th><th>Depósito</th><th>Reservados</th><th>Brihet</th></tr>
            <?php foreach ($nums as $n): $href = url('admin/fila.php?item=' . (int)$n['id']); ?>
                <tr class="clic" onclick="location='<?= $href ?>'">
                    <td><a href="<?= $href ?>"><b><?= e($n['coleccion'] . ' ' . num((int)$n['numero'])) ?></b></a><div class="muted small"><?= e($n['titulo']) ?></div></td>
                    <td><span class="badge badge-amarillo"><?= (int)$n['esperan'] ?></span><?= $n['estrellas'] ? ' <span title="Con prioridad">⭐</span>' : '' ?></td>
                    <td class="small"><?= fecha($n['desde'], false) ?></td>
                    <td><?= (int)$n['stock'] ?></td>
                    <td><?= (int)$n['reservadas'] ?></td>
                    <td><?= $n['brihet_stock'] !== null ? (int)$n['brihet_stock'] : '—' ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$nums): ?><tr><td colspan="6" class="muted">Nadie está esperando un número del catálogo. 🙌</td></tr><?php endif; ?>
        </table>
    </div>
    <p class="muted small">Se cuentan los pedidos de “Conseguímelo”. Los abonados aparecen al entrar a cada número.</p>
    <?php
    admin_footer();
    exit;
}

$it = q("SELECT i.*, c.nombre AS coleccion, c.activa, c.proximamente FROM items i JOIN colecciones c ON c.id=i.coleccion_id WHERE i.id=?", [$item_id])->fetch();
if (!$it) redirect('admin/fila.php');
$nombre = $it['coleccion'] . ' ' . num((int)$it['numero']);
$reservas = q("SELECT r.*, c.nombre, c.apellido, c.email, si.solicitud_id FROM reservas r JOIN clientes c ON c.id=r.cliente_id
               LEFT JOIN solicitud_items si ON si.id=r.solicitud_item_id
               WHERE r.item_id=? AND r.estado='activa' AND r.vence_at > NOW() ORDER BY r.vence_at", [$item_id])->fetchAll();
$fila = fila_item($item_id);
$vencidos = fila_vencidos($item_id);
$libres = reservas_libres($it);
$buscar = trim(mb_substr((string)($_GET['cliente'] ?? ''), 0, 80));
$encontrados = clientes_buscar($buscar);
$encargue = disponible_encargue($it, null);
$hist = q("SELECT r.*, c.nombre, c.apellido, a.nombre AS de_nombre, a.apellido AS de_apellido FROM reservas r JOIN clientes c ON c.id=r.cliente_id
           LEFT JOIN reservas v ON v.id=r.viene_de LEFT JOIN clientes a ON a.id=v.cliente_id
           WHERE r.item_id=? ORDER BY r.id DESC LIMIT 30", [$item_id])->fetchAll();

// De dónde puede salir la unidad, primero lo que no le saca nada a nadie
$origenes = [];
if ($libres) $origenes['libre'] = "Del depósito ($libres sin reservar)";
if ($encargue) $origenes['encargue'] = "Por encargue a Brihet ($encargue)";
foreach ($reservas as $r) $origenes[(string)$r['id']] = 'La de ' . nombre_cliente($r) . ' (hasta el ' . fecha($r['vence_at']) . ')';

$form_asignar = function (array $f) use ($origenes): string {
    if (!$origenes) return '';
    $quien = nombre_cliente($f);
    $saca = !isset($origenes['libre']) && !isset($origenes['encargue']);
    $h = '<form method="post" class="fila-asignar" data-confirmar="' . e("Se le guarda una unidad a $quien por " . RESERVA_HORAS . ' horas y le avisamos por mail.'
        . ($saca || count($origenes) > 1 ? ' Si elegís una que ya está reservada, quien la tenía la pierde, recibe un aviso y vuelve a la fila.' : '')) . '">'
        . csrf_field() . '<input type="hidden" name="accion" value="asignar"><input type="hidden" name="cliente_id" value="' . (int)$f['cliente_id'] . '">';
    $h .= '<select name="de" aria-label="De dónde sale la unidad para ' . e($quien) . '">';
    foreach ($origenes as $k => $txt) $h .= '<option value="' . e((string)$k) . '">' . e($txt) . '</option>';
    return $h . '</select><button class="btn btn-teal btn-chico" type="submit">Asignar</button></form>';
};
$motivo = fn(array $f) => ($f['abono_id'] ? 'Abono' : 'Búsqueda')
    . ($f['solicitud_id'] ? ' <a href="' . url('admin/solicitud.php?id=' . (int)$f['solicitud_id']) . '">#' . (int)$f['solicitud_id'] . '</a>' : '');
$ESTADO_RESERVA = ['activa' => ['Reservado', 'verde'], 'usada' => ['Comprado', 'azul'], 'vencida' => ['Venció', 'gris'], 'liberada' => ['Liberada', 'gris'], 'pasada' => ['Pasó a otro', 'amarillo']];

admin_header('Fila de ' . $nombre, 'faltantes');
?>

<p><a href="<?= url('admin/fila.php') ?>">← Me faltan por número</a></p>
<div class="section-head">
    <div>
        <h1 style="margin:0"><?= e($nombre) ?></h1>
        <p class="muted" style="margin:0"><?= e($it['titulo']) ?> · <a href="<?= url('admin/coleccion.php?id=' . (int)$it['coleccion_id']) ?>">Ver la colección</a></p>
    </div>
    <div class="fila-stock">
        <span class="badge <?= $it['stock'] > 0 ? 'badge-verde' : 'badge-gris' ?>">Depósito: <?= (int)$it['stock'] ?></span>
        <span class="badge <?= $libres ? 'badge-verde' : 'badge-gris' ?>">Sin reservar: <?= $libres ?></span>
        <?php if ($it['brihet_stock'] !== null): ?><span class="badge <?= $encargue ? 'badge-azul' : 'badge-gris' ?>">Brihet: <?= $encargue ?></span><?php endif; ?>
    </div>
</div>
<?php if (!$it['activo'] || !$it['activa'] || $it['proximamente'] || $it['congelado']): ?>
    <div class="aviso"><b>No se reparte solo:</b> <?= $it['congelado'] ? 'el número está congelado' : ($it['proximamente'] ? 'la colección está en Próximamente' : 'no está publicado') ?>.</div>
<?php endif; ?>

<h3>Lo tienen reservado</h3>
<div class="tabla-wrap">
    <table class="tabla">
        <tr><th>Cliente</th><th>Por</th><th>Hasta</th></tr>
        <?php foreach ($reservas as $r): ?>
            <tr>
                <td><b><?= e(nombre_cliente($r)) ?></b><div class="muted small"><?= e($r['email']) ?></div>
                    <?php if ($no = reserva_no_comprable($item_id, (int)$r['cliente_id'])): ?><div class="small" style="color:var(--red)"><b>No lo puede comprar:</b> <?= e($no) ?></div><?php endif; ?></td>
                <td class="small"><?= $motivo($r) ?><?= $r['origen'] === 'manual' ? ' · a mano' . ($r['usuario'] ? ' por ' . e($r['usuario']) : '') : '' ?><?= $r['stock'] === 'encargue' ? ' · por encargue' : '' ?></td>
                <td class="small"><?= fecha($r['vence_at']) ?></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$reservas): ?><tr><td colspan="3" class="muted">Nadie lo tiene reservado ahora.</td></tr><?php endif; ?>
    </table>
</div>

<h3 style="margin-top:24px">La fila</h3>
<p class="muted small" style="margin-top:-6px">Cuando hay una unidad libre le toca al primero. Orden: ⭐ con prioridad, abonados y pedidos por fecha.<?= !$origenes ? ' <b>Ahora no hay unidades para asignar:</b> marcá con ⭐ a quien quieras que le toque primero cuando entre.' : '' ?></p>
<div class="tabla-wrap">
    <table class="tabla tabla-fila">
        <tr><th>Lugar</th><th>Cliente</th><th>Por</th><th>Desde</th><th>Prioridad</th><?php if ($origenes): ?><th>Asignarle una unidad</th><?php endif; ?></tr>
        <?php foreach ($fila as $n => $f): ?>
            <tr>
                <td><b><?= $n + 1 ?></b></td>
                <td><b><?= e(nombre_cliente($f)) ?></b><div class="muted small"><?= e($f['email']) ?></div></td>
                <td class="small"><?= $motivo($f) ?></td>
                <td class="small"><?= fecha($f['desde']) ?></td>
                <td>
                    <form method="post"><?= csrf_field() ?><input type="hidden" name="accion" value="prioridad"><input type="hidden" name="cliente_id" value="<?= (int)$f['cliente_id'] ?>"><input type="hidden" name="si" value="<?= $f['prioridad_at'] ? '' : '1' ?>">
                        <button class="btn btn-chico <?= $f['prioridad_at'] ? 'btn-primario' : 'btn-linea' ?>" type="submit" <?= $f['prioridad_at'] ? 'title="La puso ' . e($f['prioridad_por']) . ' el ' . e(fecha($f['prioridad_at'])) . '"' : '' ?>><?= $f['prioridad_at'] ? '⭐ Sacar prioridad' : '☆ Dar prioridad' ?></button></form>
                </td>
                <?php if ($origenes): ?><td><?= $form_asignar($f) ?></td><?php endif; ?>
            </tr>
        <?php endforeach; ?>
        <?php if (!$fila): ?><tr><td colspan="6" class="muted">Nadie más lo está esperando.</td></tr><?php endif; ?>
    </table>
</div>

<div class="card" id="agregar" style="margin-top:16px">
    <h3>Agregar cliente</h3>
    <p class="muted small">Para quien lo pidió por WhatsApp o teléfono. Tiene que tener cuenta en la tienda.</p>
    <form method="get" action="#agregar" class="fila-buscar">
        <input type="hidden" name="item" value="<?= $item_id ?>">
        <input type="search" name="cliente" value="<?= e($buscar) ?>" placeholder="Nombre, mail o teléfono" aria-label="Buscar cliente" required>
        <button class="btn btn-linea btn-chico" type="submit">Buscar</button>
    </form>
    <?php if ($buscar !== '' && !$encontrados): ?>
        <p class="small" style="margin:12px 0 0"><b>No hay ningún cliente con “<?= e($buscar) ?>”.</b> Probá solo con el apellido o con el mail. Si no tiene cuenta, que se registre en la tienda y después lo agregás.</p>
    <?php elseif ($encontrados): ?>
        <table class="tabla tabla-fila" style="margin-top:12px">
            <?php foreach ($encontrados as $c): $no = fila_motivo_no($item_id, (int)$c['id'], $fila); ?>
                <tr>
                    <td><b><?= e(nombre_cliente($c)) ?></b><div class="muted small"><?= e($c['email']) ?><?= $c['telefono'] ? ' · ' . e($c['telefono']) : '' ?></div></td>
                    <td>
                        <?php if ($no): ?><span class="small muted"><?= e($no) ?></span>
                        <?php else: ?>
                            <form method="post" class="fila-asignar" action="<?= url('admin/fila.php?item=' . $item_id) ?>"><?= csrf_field() ?><input type="hidden" name="accion" value="agregar"><input type="hidden" name="cliente_id" value="<?= (int)$c['id'] ?>">
                                <button class="btn btn-teal btn-chico" type="submit" name="prioridad" value="1">⭐ Agregar con prioridad</button>
                                <button class="btn btn-linea btn-chico" type="submit">Agregar al final</button>
                            </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
        </table>
        <?php if (count($encontrados) === 20): ?><p class="muted small">Se muestran los primeros 20: escribí algo más para achicar la lista.</p><?php endif; ?>
    <?php endif; ?>
</div>

<?php if ($vencidos): ?>
    <h3 style="margin-top:24px">Se les pasó la reserva</h3>
    <p class="muted small" style="margin-top:-6px">Tuvieron una unidad guardada y no la compraron. No les vuelve a tocar solos, pero podés asignarles otra.</p>
    <div class="tabla-wrap">
        <table class="tabla tabla-fila">
            <tr><th>Cliente</th><th>Por</th><th>Venció</th><?php if ($origenes): ?><th>Asignarle una unidad</th><?php endif; ?></tr>
            <?php foreach ($vencidos as $f): ?>
                <tr>
                    <td><b><?= e(nombre_cliente($f)) ?></b><div class="muted small"><?= e($f['email']) ?></div></td>
                    <td class="small"><?= $motivo($f) ?></td>
                    <td class="small"><?= $f['estado'] === 'liberada' ? 'La liberó un operador' : fecha($f['desde']) ?></td>
                    <?php if ($origenes): ?><td><?= $form_asignar($f) ?></td><?php endif; ?>
                </tr>
            <?php endforeach; ?>
        </table>
    </div>
<?php endif; ?>

<?php if ($hist): ?>
    <h3 style="margin-top:24px">Historial de reservas</h3>
    <div class="tabla-wrap">
        <table class="tabla">
            <tr><th>Fecha</th><th>Cliente</th><th>Quién la hizo</th><th>Cómo terminó</th></tr>
            <?php foreach ($hist as $h): [$lbl, $color] = $ESTADO_RESERVA[$h['estado']] ?? [$h['estado'], 'gris']; ?>
                <tr>
                    <td class="small"><?= fecha($h['created_at']) ?></td>
                    <td><?= e(nombre_cliente($h)) ?><?php if ($h['viene_de']): ?><div class="muted small">Era de <?= e(trim($h['de_nombre'] . ' ' . $h['de_apellido']) ?: 'otro cliente') ?></div><?php endif; ?></td>
                    <td class="small"><?= e($h['usuario'] ?: ($h['origen'] === 'manual' ? 'A mano' : 'Automática')) ?></td>
                    <td><span class="badge badge-<?= $color ?>"><?= $lbl ?></span></td>
                </tr>
            <?php endforeach; ?>
        </table>
    </div>
<?php endif; ?>

<?php admin_footer(); ?>
