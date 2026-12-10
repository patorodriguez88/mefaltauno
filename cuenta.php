<?php
require __DIR__ . '/inc/bootstrap.php';
require_once __DIR__ . '/inc/vistas.php';
require_once __DIR__ . '/inc/geocodificar.php';

$cli = requiere_login();
if (es_admin($cli)) redirect('admin/');
$tab = $_GET['tab'] ?? 'colecciones';
if (!in_array($tab, ['colecciones', 'pedidos', 'faltantes', 'datos'], true)) $tab = 'colecciones';

// Guardar datos del perfil
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'perfil') {
    csrf_exigir();
    $f = [];
    foreach (['nombre', 'apellido', 'telefono', 'direccion', 'localidad', 'provincia', 'cp'] as $k) $f[$k] = trim($_POST[$k] ?? '');
    if ($f['nombre'] === '') {
        flash('error', 'El nombre no puede quedar vacío.');
    } else {
        q("UPDATE clientes SET nombre=?, apellido=?, telefono=?, direccion=?, localidad=?, provincia=?, cp=? WHERE id=?", [
            $f['nombre'], $f['apellido'], $f['telefono'] ?: null, $f['direccion'] ?: null, $f['localidad'] ?: null, $f['provincia'] ?: null, $f['cp'] ?: null, $cli['id'],
        ]);
        // Dónde quedó la dirección en el mapa (la ubica mapa.js al salir del campo). Si la dirección cambió
        // y no llegaron coordenadas, las viejas ya no sirven: el checkout la vuelve a buscar.
        $dlat = (float)($_POST['dir_lat'] ?? 0);
        $dlng = (float)($_POST['dir_lng'] ?? 0);
        if ($dlat >= -56 && $dlat <= -21 && $dlng >= -74 && $dlng <= -53) {   // dentro de Argentina
            q("UPDATE clientes SET dir_lat=?, dir_lng=? WHERE id=?", [$dlat, $dlng, $cli['id']]);
        } elseif ($f['direccion'] === '' || [$f['direccion'], $f['localidad'], $f['provincia']] !== [(string)$cli['direccion'], (string)$cli['localidad'], (string)$cli['provincia']]) {
            q("UPDATE clientes SET dir_lat=NULL, dir_lng=NULL WHERE id=?", [$cli['id']]);
        }
        // Kiosco predeterminado: el que se propone en el checkout
        $pid = (int)($_POST['punto_id'] ?? 0);
        if ($pid && q("SELECT 1 FROM puntos_retiro WHERE id=? AND activo=1", [$pid])->fetchColumn()) {
            q("UPDATE clientes SET punto_id=? WHERE id=?", [$pid, $cli['id']]);
        }
        $nueva = $_POST['password_nueva'] ?? '';
        if ($nueva !== '') {
            if (!password_verify($_POST['password_actual'] ?? '', $cli['password_hash'])) {
                flash('error', 'La contraseña actual no es correcta: no la cambiamos.');
                redirect('cuenta.php?tab=datos');
            }
            if (strlen($nueva) < 8) {
                flash('error', 'La contraseña nueva tiene que tener al menos 8 caracteres.');
                redirect('cuenta.php?tab=datos');
            }
            q("UPDATE clientes SET password_hash=? WHERE id=?", [password_hash($nueva, PASSWORD_DEFAULT), $cli['id']]);
        }
        flash('ok', 'Guardamos tus datos.');
    }
    redirect('cuenta.php?tab=datos');
}

$cnt_faltantes = (int)q("SELECT COUNT(*) FROM solicitudes WHERE cliente_id=? AND estado IN ('pendiente','buscando','conseguido')", [$cli['id']])->fetchColumn();
$cnt_pedidos = (int)q("SELECT COUNT(*) FROM pedidos WHERE cliente_id=? AND estado NOT IN ('entregado','cancelado')", [$cli['id']])->fetchColumn();

$titulo = 'Mi cuenta';
if ($tab === 'datos') {
    $puntos = puntos_retiro_activos();
    [$page_css, $page_scripts] = mapa_recursos();
    $page_scripts[] = 'assets/js/direccion.js';
    // Dirección: provincia en lista; en Córdoba, la localidad también (con sus códigos postales).
    // Los datos salen de tools/generar-localidades.php.
    $provincias = ['Buenos Aires', 'Catamarca', 'Chaco', 'Chubut', 'Ciudad Autónoma de Buenos Aires', 'Córdoba', 'Corrientes', 'Entre Ríos',
                   'Formosa', 'Jujuy', 'La Pampa', 'La Rioja', 'Mendoza', 'Misiones', 'Neuquén', 'Río Negro', 'Salta', 'San Juan', 'San Luis',
                   'Santa Cruz', 'Santa Fe', 'Santiago del Estero', 'Tierra del Fuego', 'Tucumán'];
    $cba = json_decode((string)file_get_contents(__DIR__ . '/data/localidades-cordoba.json'), true) ?: ['localidades' => [], 'por_cp' => []];
    $cp_prov = json_decode((string)file_get_contents(__DIR__ . '/data/cp-provincias.json'), true) ?: [];
    $igual = fn($a, $b) => geo_normalizar(trim((string)$a)) === geo_normalizar(trim((string)$b));
    // Lo que tiene guardado, llevado a la lista ("cordoba" → "Córdoba"); sin provincia arranca en Córdoba
    $prov_sel = trim((string)$cli['provincia']) === '' ? 'Córdoba' : (string)$cli['provincia'];
    foreach ($provincias as $pv) if ($igual($pv, $prov_sel)) $prov_sel = $pv;
    $loc_sel = (string)$cli['localidad'];
    $loc_lista = $loc_sel === '';   // en Córdoba se elige de la lista salvo que tenga guardada una que no está
    foreach ($cba['localidades'] as $l) if ($igual($l, $loc_sel)) { $loc_sel = $l; $loc_lista = true; }
    $en_cba = $prov_sel === 'Córdoba';
}
require __DIR__ . '/inc/header.php';
?>

<?php if (es_admin($cli)): ?>
<div class="admin-bar"><div class="container"><a href="<?= url('admin/') ?>">→ Ir al panel de administración</a></div></div>
<?php endif; ?>

<section class="cuenta-head">
    <div class="container">
        <h1 style="margin:0">Hola, <?= e($cli['nombre']) ?></h1>
        <p class="muted" style="margin:4px 0 0">Tus colecciones, lo que te falta y tus pedidos.</p>
        <nav class="tabs">
            <a href="?tab=colecciones" class="<?= $tab === 'colecciones' ? 'activo' : '' ?>">Mis colecciones</a>
            <a href="?tab=faltantes" class="<?= $tab === 'faltantes' ? 'activo' : '' ?>">En búsqueda<?= $cnt_faltantes ? '<span class="cnt">' . $cnt_faltantes . '</span>' : '' ?></a>
            <a href="?tab=pedidos" class="<?= $tab === 'pedidos' ? 'activo' : '' ?>">Mis pedidos<?= $cnt_pedidos ? '<span class="cnt">' . $cnt_pedidos . '</span>' : '' ?></a>
            <a href="?tab=datos" class="<?= $tab === 'datos' ? 'activo' : '' ?>">Mis datos</a>
        </nav>
    </div>
</section>

<section class="section" style="padding-top:28px">
    <div class="container">

    <?php if ($tab === 'colecciones'):
        $mis = mis_colecciones((int)$cli['id']); ?>
        <?php if ($mis): ?>
            <div class="mis-cols">
                <?php foreach ($mis as $m) echo tarjeta_mi_coleccion($m); ?>
            </div>
            <p class="muted small" style="margin-top:20px">
                <span class="badge badge-verde">verde</span> los tenés ·
                <span class="badge badge-amarillo">amarillo</span> pedidos o en camino ·
                <span class="badge badge-gris">gris</span> te faltan. Entrá a cada colección para marcar o pedir números.
            </p>
        <?php else: ?>
            <div class="card vacio">
                <h3>Todavía no sumaste colecciones</h3>
                <p>Toda leyenda empieza con un primer número. Entrá a una colección, pasá lista y acá vas a ver cómo crece tu colección.</p>
                <a class="btn btn-primario" href="<?= url('colecciones.php') ?>">Elegir una colección</a>
            </div>
        <?php endif; ?>

    <?php elseif ($tab === 'faltantes'):
        $sols = q("SELECT * FROM solicitudes WHERE cliente_id=? ORDER BY FIELD(estado,'conseguido','buscando','pendiente') DESC, created_at DESC", [$cli['id']])->fetchAll(); ?>
        <div class="section-head">
            <p class="muted" style="margin:0;max-width:640px">Tus misiones de búsqueda: los números que salimos a rastrear para vos. Te avisamos por mail con cada novedad.</p>
            <a class="btn btn-teal btn-chico" href="<?= url('me-falta.php') ?>">Activar otra búsqueda</a>
        </div>
        <?php if (!$sols): ?>
            <div class="card vacio">
                <h3>No hay búsquedas activas</h3>
                <p>En cada colección seleccioná los números sin stock y tocá <b>“Activar la búsqueda”</b>. Nosotros salimos a buscarlos.</p>
            </div>
        <?php endif; ?>
        <div class="lista">
            <?php foreach ($sols as $s):
                // Cómo va cada número: la última reserva que tuvo (si se le pasó a otro cliente, sigue en búsqueda)
                $its = q("SELECT si.descripcion, c.slug, r.estado AS reserva, r.vence_at FROM solicitud_items si
                          LEFT JOIN reservas r ON r.id=(SELECT MAX(r2.id) FROM reservas r2 WHERE r2.solicitud_item_id=si.id) LEFT JOIN items i ON i.id=si.item_id LEFT JOIN colecciones c ON c.id=i.coleccion_id WHERE si.solicitud_id=?", [$s['id']])->fetchAll(); ?>
                <div class="card">
                    <div class="section-head" style="margin-bottom:8px">
                        <div><b>Misión de búsqueda #<?= (int)$s['id'] ?></b> <span class="muted small">· <?= fecha($s['created_at'], false) ?></span></div>
                        <?= badge_estado($s['estado'], ESTADOS_SOLICITUD) ?>
                    </div>
                    <p class="muted small" style="margin:0 0 8px"><?= e(ESTADOS_SOLICITUD[$s['estado']][1] ?? '') ?></p>
                    <ul style="margin:0 0 8px;padding-left:20px">
                        <?php $hubo = array_filter(array_column($its, 'reserva')); foreach ($its as $i): ?>
                            <li><?= $i['slug'] ? '<a href="' . url('coleccion.php?c=' . urlencode($i['slug'])) . '">' . e($i['descripcion']) . '</a>' : e($i['descripcion']) ?>
                                <?php if ($hubo && in_array($s['estado'], ['pendiente', 'buscando', 'conseguido', 'vencida'], true)): ?>
                                    <?= match ($i['reserva']) {
                                        'activa'              => '<span class="badge badge-verde">Te lo guardamos hasta el ' . e(fecha($i['vence_at'])) . '</span>',
                                        'usada'               => '<span class="badge badge-azul">Comprado</span>',
                                        'vencida', 'liberada' => '<span class="badge badge-gris">Reserva vencida</span>',
                                        default               => '<span class="badge badge-amarillo">En búsqueda</span>',
                                    } ?>
                                <?php endif; ?></li>
                        <?php endforeach; ?>
                    </ul>
                    <?php if ($s['respuesta']): ?>
                        <div class="aviso" style="background:var(--teal-50);color:var(--teal-900)"><b>MeFaltaUno:</b> <?= nl2br(e($s['respuesta'])) ?></div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>

    <?php elseif ($tab === 'pedidos'):
        $peds = q("SELECT p.*, (SELECT SUM(cantidad) FROM pedido_items WHERE pedido_id=p.id) AS unidades FROM pedidos p WHERE cliente_id=? ORDER BY created_at DESC", [$cli['id']])->fetchAll(); ?>
        <?php if (!$peds): ?>
            <div class="card vacio">
                <h3>Todavía no hay misiones en tu historial</h3>
                <p>Tu primera colección completa está a un clic.</p>
                <a class="btn btn-primario" href="<?= url('colecciones.php') ?>">Ver colecciones</a>
            </div>
        <?php endif; ?>
        <div class="lista">
            <?php foreach ($peds as $p): ?>
                <a class="fila-card" href="<?= url('pedido.php?id=' . (int)$p['id']) ?>">
                    <div>
                        <div class="titulo">Pedido #<?= (int)$p['id'] ?></div>
                        <div class="muted small"><?= fecha($p['created_at']) ?> · <?= (int)$p['unidades'] ?> número<?= $p['unidades'] == 1 ? '' : 's' ?> · <?= e($p['envio_punto'] ? 'Retiro en ' . $p['envio_punto'] : (ENVIO_METODOS[$p['envio_metodo']] ?? '')) ?></div>
                    </div>
                    <div style="display:flex;gap:12px;align-items:center">
                        <strong><?= precio((float)$p['total']) ?></strong>
                        <?php if ($p['pago_metodo'] === 'transferencia' && $p['estado'] === 'pendiente'): ?>
                            <?= $p['comprobante'] ? '<span class="badge badge-verde">Comprobante enviado</span>' : '<span class="badge badge-amarillo">📎 Falta el comprobante</span>' ?>
                        <?php endif; ?>
                        <?= badge_estado($p['estado'], ESTADOS_PEDIDO) ?>
                    </div>
                </a>
            <?php endforeach; ?>
        </div>

    <?php else: ?>
        <div class="layout-2">
            <form method="post" class="card form" id="form-perfil">
                <?= csrf_field() ?>
                <input type="hidden" name="accion" value="perfil">
                <input type="hidden" name="dir_lat" id="mk-lat" value="">
                <input type="hidden" name="dir_lng" id="mk-lng" value="">
                <input type="hidden" name="punto_id" id="mk-punto" value="<?= (int)$cli['punto_id'] ?: '' ?>">
                <h3>Mis datos</h3>
                <div class="form-row">
                    <label class="campo">Nombre<input type="text" name="nombre" value="<?= e($cli['nombre']) ?>" required></label>
                    <label class="campo">Apellido<input type="text" name="apellido" value="<?= e($cli['apellido']) ?>"></label>
                </div>
                <label class="campo">Email <small>(no se puede cambiar)</small><input type="email" value="<?= e($cli['email']) ?>" disabled></label>
                <label class="campo">Teléfono<input type="tel" name="telefono" value="<?= e($cli['telefono']) ?>"></label>
                <h3 style="margin-top:12px">Tu dirección <small class="muted" style="font-weight:400">(con ella te mostramos los kioscos más cercanos)</small></h3>
                <div class="form-row">
                    <label class="campo">Provincia
                        <select name="provincia" id="f-provincia">
                            <?php if (!in_array($prov_sel, $provincias, true)): ?><option selected><?= e($prov_sel) ?></option><?php endif; ?>
                            <?php foreach ($provincias as $pv): ?><option <?= $pv === $prov_sel ? 'selected' : '' ?>><?= e($pv) ?></option><?php endforeach; ?>
                        </select>
                    </label>
                    <label class="campo">Localidad
                        <!-- Córdoba: de la lista. Otra provincia (o una localidad que no está): texto libre. Solo una de las dos se envía. -->
                        <select name="localidad" id="f-loc-lista" <?= $en_cba && $loc_lista ? '' : 'hidden disabled' ?>>
                            <option value="">Elegí tu localidad</option>
                            <?php foreach ($cba['localidades'] as $l): ?><option <?= $en_cba && $l === $loc_sel ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?>
                            <option value="" data-otra="1">Mi localidad no está en la lista…</option>
                        </select>
                        <input type="text" name="localidad" id="f-loc-libre" value="<?= e($en_cba && $loc_lista ? '' : $cli['localidad']) ?>" placeholder="Escribí tu localidad" <?= $en_cba && $loc_lista ? 'hidden disabled' : '' ?>>
                    </label>
                </div>
                <p class="dir-aviso" id="f-dir-msg" <?= $en_cba ? 'hidden' : '' ?>><?= $en_cba ? '' : 'Por ahora solo entregamos en Córdoba. Escribí tu localidad igual: cuando lleguemos a tu zona, te avisamos.' ?></p>
                <div class="form-row form-row-dir">
                    <label class="campo">Calle y número<input type="text" name="direccion" value="<?= e($cli['direccion']) ?>" placeholder="Ej: Av. Colón 1200" autocomplete="address-line1"></label>
                    <label class="campo">Código postal<input type="text" name="cp" id="f-cp" value="<?= e($cli['cp']) ?>" inputmode="numeric" maxlength="8" placeholder="Ej: 5000" autocomplete="postal-code"></label>
                </div>
                <script type="application/json" id="datos-direccion"><?= json_encode(['cordoba' => $cba, 'cp' => $cp_prov], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?></script>
                <h3 style="margin-top:12px">Cambiar contraseña <small class="muted" style="font-weight:400">(opcional)</small></h3>
                <div class="form-row">
                    <label class="campo">Actual<input type="password" name="password_actual" autocomplete="current-password"></label>
                    <label class="campo">Nueva<input type="password" name="password_nueva" minlength="8" autocomplete="new-password"></label>
                </div>
                <button class="btn btn-primario" type="submit">Guardar</button>
            </form>
            <div class="cuenta-lateral">
                <aside class="card" id="mi-kiosco" data-puntos="<?= e(json_encode($puntos, JSON_UNESCAPED_UNICODE)) ?>"
                       data-punto="<?= (int)$cli['punto_id'] ?>"
                       data-ref="<?= e($cli['dir_lat'] !== null ? json_encode(['lat' => (float)$cli['dir_lat'], 'lng' => (float)$cli['dir_lng']]) : '') ?>">
                    <h3>Tu kiosco de retiro</h3>
                    <p class="muted small" id="mk-msg">Cargá tu dirección y te mostramos los kioscos más cercanos para que elijas dónde retirar.</p>
                    <div class="aviso aviso-lejos" id="mk-lejos" hidden>
                        <b>Parece que estás lejos de nuestra zona de cobertura.</b>
                        <p id="mk-lejos-dato"></p>
                        <p>Pero no te desanimes: cuando consigamos vendedores en tu zona, te lo vamos a hacer saber.</p>
                        <p><b>¡Ánimo, coleccionista! Ningún héroe queda atrás.</b> 🦸</p>
                        <button class="btn-texto" type="button" id="mk-ver-igual" hidden>Ver los kioscos igual</button>
                    </div>
                    <div id="mk-panel" hidden>
                        <div class="mapa" id="mapa-mi-kiosco"></div>
                        <div class="puntos-lista" id="mk-lista"></div>
                    </div>
                    <div class="punto-elegido" id="mk-elegido" hidden></div>
                </aside>
                <aside class="card">
                    <h3>Sesión</h3>
                    <p class="muted small">Ingresaste como <?= e($cli['email']) ?>.</p>
                    <form method="post" action="<?= url('salir.php') ?>"><?= csrf_field() ?><button class="btn btn-linea btn-bloque" type="submit">Cerrar sesión</button></form>
                </aside>
            </div>
        </div>
    <?php endif; ?>

    </div>
</section>

<?php require __DIR__ . '/inc/footer.php'; ?>
