<?php
require __DIR__ . '/_inc.php';

$col = $_GET['col'] ?? '';            // '' = todas · 'general' = novedades generales · id
$estado = $_GET['estado'] ?? 'activas';
$where = [];
$params = [];
if ($col === 'general') {
    $where[] = 's.coleccion_id IS NULL';
} elseif ($col !== '') {
    $where[] = 's.coleccion_id = ?';
    $params[] = (int)$col;
}
$origen = $_GET['origen'] ?? '';
if ($origen !== '') {
    $where[] = 's.origen = ?';
    $params[] = $origen;
}
// Rango de fechas de alta: así se separan las ferias (un solo QR en el banner, cada feria en sus días)
$desde = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['desde'] ?? '') ? $_GET['desde'] : '';
$hasta = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['hasta'] ?? '') ? $_GET['hasta'] : '';
if ($desde !== '') {
    $where[] = 's.created_at >= ?';
    $params[] = $desde . ' 00:00:00';
}
if ($hasta !== '') {
    $where[] = 's.created_at < DATE_ADD(?, INTERVAL 1 DAY)';
    $params[] = $hasta;
}
if ($estado === 'activas') $where[] = 's.activo = 1';
if ($estado === 'bajas') $where[] = 's.activo = 0';
$buscar = trim($_GET['q'] ?? '');
if ($buscar !== '') {
    $where[] = '(s.email LIKE ? OR s.nombre LIKE ? OR s.telefono LIKE ?)';
    array_push($params, "%$buscar%", "%$buscar%", "%$buscar%");
}
$sql = "SELECT s.*, c.nombre AS coleccion, cl.id AS es_cliente, CONCAT(cl.nombre, ' ', cl.apellido) AS cliente_nombre
        FROM suscripciones s LEFT JOIN colecciones c ON c.id=s.coleccion_id LEFT JOIN clientes cl ON cl.email=s.email
        " . ($where ? 'WHERE ' . implode(' AND ', $where) : '') . " ORDER BY s.created_at DESC";
$filas = q($sql . ' LIMIT 2000', $params)->fetchAll();

// Descarga para Excel (CSV con ; y BOM para que abra bien los acentos)
if (($_GET['formato'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="suscripciones-mefaltauno-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Email', 'Nombre', 'Teléfono', 'Colección', 'Cliente registrado', 'Origen', 'Estado', 'Fecha alta', 'Fecha baja'], ';');
    foreach ($filas as $f) {
        fputcsv($out, [$f['email'], $f['nombre'] ?: trim((string)$f['cliente_nombre']), $f['telefono'], $f['coleccion'] ?: 'Novedades generales',
                       $f['es_cliente'] ? 'Sí' : 'No', $f['origen'], $f['activo'] ? 'Activa' : 'Baja', $f['created_at'], $f['baja_at']], ';');
    }
    exit;
}

$por_col = q("SELECT COALESCE(c.nombre, 'Novedades generales') AS nombre, s.coleccion_id, COUNT(*) AS n
              FROM suscripciones s LEFT JOIN colecciones c ON c.id=s.coleccion_id WHERE s.activo=1
              GROUP BY s.coleccion_id, c.nombre ORDER BY n DESC")->fetchAll();
$total = (int)q("SELECT COUNT(DISTINCT email) FROM suscripciones WHERE activo=1")->fetchColumn();
$colecciones = q("SELECT id, nombre FROM colecciones ORDER BY nombre")->fetchAll();
// Con un origen elegido: cuántas personas se sumaron cada día (en las ferias, cada jornada del stand)
$por_dia = $origen !== '' ? q("SELECT DATE(created_at) AS dia, COUNT(DISTINCT email) AS n FROM suscripciones WHERE origen=?
                               GROUP BY DATE(created_at) ORDER BY dia DESC LIMIT 60", [$origen])->fetchAll() : [];
$origenes = q("SELECT origen, COUNT(DISTINCT email) AS n FROM suscripciones WHERE origen IS NOT NULL GROUP BY origen ORDER BY origen")->fetchAll();

admin_header('Suscripciones', 'suscripciones');
?>

<div class="section-head">
    <div>
        <h1 style="margin:0">Suscripciones</h1>
        <p class="muted" style="margin:0"><b><?= $total ?></b> personas suscriptas. Se suman desde cada colección, desde “Sumate a la liga” en el pie de la web y desde el QR de las ferias (<a href="<?= url('feria') ?>" target="_blank">/feria</a>).</p>
    </div>
    <a class="btn btn-teal btn-chico" href="?<?= e(http_build_query(array_merge($_GET, ['formato' => 'csv']))) ?>">⬇ Descargar para Excel</a>
</div>

<div class="layout-2">
    <div>
        <form method="get" class="filtros" style="align-items:center">
            <select name="col" onchange="this.form.submit()" style="width:auto">
                <option value="">Todas las colecciones</option>
                <option value="general" <?= $col === 'general' ? 'selected' : '' ?>>Novedades generales</option>
                <?php foreach ($colecciones as $c): ?><option value="<?= (int)$c['id'] ?>" <?= $col === (string)$c['id'] ? 'selected' : '' ?>><?= e($c['nombre']) ?></option><?php endforeach; ?>
            </select>
            <select name="origen" onchange="this.form.submit()" style="width:auto">
                <option value="">Todos los orígenes</option>
                <?php foreach ($origenes as $o): ?><option value="<?= e($o['origen']) ?>" <?= $origen === $o['origen'] ? 'selected' : '' ?>><?= e($o['origen']) ?> (<?= (int)$o['n'] ?>)</option><?php endforeach; ?>
            </select>
            <select name="estado" onchange="this.form.submit()" style="width:auto">
                <option value="activas" <?= $estado === 'activas' ? 'selected' : '' ?>>Activas</option>
                <option value="bajas" <?= $estado === 'bajas' ? 'selected' : '' ?>>Bajas</option>
                <option value="todas" <?= $estado === 'todas' ? 'selected' : '' ?>>Todas</option>
            </select>
            <label class="small muted" style="display:flex;align-items:center;gap:6px">Desde <input type="date" name="desde" value="<?= e($desde) ?>" onchange="this.form.submit()" style="width:auto"></label>
            <label class="small muted" style="display:flex;align-items:center;gap:6px">Hasta <input type="date" name="hasta" value="<?= e($hasta) ?>" onchange="this.form.submit()" style="width:auto"></label>
            <input type="search" name="q" value="<?= e($buscar) ?>" placeholder="Email, nombre o teléfono" style="width:220px">
        </form>
        <div class="tabla-wrap">
            <table class="tabla">
                <tr><th>Email</th><th>Nombre</th><th>Teléfono</th><th>Colección</th><th>Cliente</th><th>Origen</th><th>Alta</th></tr>
                <?php foreach ($filas as $f): ?>
                    <tr <?= !$f['activo'] ? 'class="fila-oculta"' : '' ?>>
                        <td><a href="mailto:<?= e($f['email']) ?>"><?= e($f['email']) ?></a><?= !$f['activo'] ? ' <span class="badge badge-gris">Baja</span>' : '' ?></td>
                        <td><?= e($f['nombre'] ?: trim((string)$f['cliente_nombre'])) ?></td>
                        <td class="small"><?php if ($f['telefono']): ?><a href="https://wa.me/<?= e(preg_replace('/\D/', '', $f['telefono'])) ?>" target="_blank" rel="noopener"><?= e($f['telefono']) ?></a><?php endif; ?></td>
                        <td class="small"><?= e($f['coleccion'] ?: 'Novedades generales') ?></td>
                        <td><?= $f['es_cliente'] ? '<span class="badge badge-verde">Sí</span>' : '<span class="badge badge-gris">No</span>' ?></td>
                        <td class="small"><?= e($f['origen']) ?></td>
                        <td class="small"><?= fecha($f['created_at']) ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$filas): ?><tr><td colspan="7" class="muted">Todavía no hay suscripciones con ese filtro.</td></tr><?php endif; ?>
            </table>
        </div>
    </div>
    <aside class="card">
        <?php if ($por_dia): ?>
            <h3>Por día · <?= e($origen) ?></h3>
            <p class="muted small" style="margin-top:0">Personas que se sumaron cada día. Tocá un día para ver solo ese.</p>
            <?php foreach ($por_dia as $p): ?>
                <a class="resumen-fila small" style="text-decoration:none;color:inherit" href="?<?= e(http_build_query(array_merge($_GET, ['desde' => $p['dia'], 'hasta' => $p['dia']]))) ?>">
                    <span><?= e(date('d/m/Y', strtotime($p['dia']))) ?></span><b><?= (int)$p['n'] ?></b></a>
            <?php endforeach; ?>
            <?php if ($desde !== '' || $hasta !== ''): ?><a class="small" href="?<?= e(http_build_query(array_diff_key($_GET, ['desde' => 1, 'hasta' => 1]))) ?>">Ver todas las fechas</a><?php endif; ?>
            <hr style="border:0;border-top:1px solid var(--line);margin:16px 0">
        <?php endif; ?>
        <h3>Por colección</h3>
        <?php foreach ($por_col as $p): ?>
            <a class="resumen-fila small" style="text-decoration:none;color:inherit" href="?col=<?= $p['coleccion_id'] ? (int)$p['coleccion_id'] : 'general' ?>">
                <span><?= e($p['nombre']) ?></span><b><?= (int)$p['n'] ?></b></a>
        <?php endforeach; ?>
        <?php if (!$por_col): ?><p class="muted small">Sin suscriptos todavía.</p><?php endif; ?>
    </aside>
</div>

<?php admin_footer(); ?>
