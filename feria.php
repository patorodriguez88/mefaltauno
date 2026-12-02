<?php
// Contacto en ferias: el QR del stand lleva acá (www.mefaltauno.com.ar/feria). La persona deja nombre, mail y
// WhatsApp y marca las colecciones que le interesan. Se guarda como suscripción (origen "feria", o "feria-<evento>"
// con ?e=<evento>): una a novedades generales y una por cada colección marcada. Así aparece en Panel → Suscripciones,
// en la descarga para Excel y en las campañas de marketing, con su link de baja como cualquier suscripto.
// Sirve también para cargar contactos desde una tablet en el stand: después de guardar ofrece "Cargar otro".
require __DIR__ . '/inc/bootstrap.php';
require_once __DIR__ . '/inc/suscripciones.php';

$evento = substr(preg_replace('/[^a-z0-9-]/', '', strtolower((string)($_GET['e'] ?? ''))), 0, 24);
$origen = $evento !== '' ? 'feria-' . $evento : 'feria';
$cli = cliente();
$d = ['nombre' => $cli ? nombre_cliente($cli) : '', 'email' => $cli['email'] ?? '', 'telefono' => $cli['telefono'] ?? ''];
$elegidas = [];
$errores = [];
$listo = false;

$cols = q("SELECT c.id, c.nombre, COALESCE(cat.nombre, 'Otras') AS categoria FROM colecciones c LEFT JOIN categorias cat ON cat.id=c.categoria_id
           WHERE c.activa=1 ORDER BY cat.orden IS NULL, cat.orden, cat.nombre, c.nombre")->fetchAll();
$validas = array_column($cols, 'id');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_exigir();
    if (trim($_POST['web'] ?? '') !== '') redirect('');   // trampa para bots: campo invisible que una persona no completa
    foreach ($d as $k => $_) $d[$k] = trim(mb_substr((string)($_POST[$k] ?? ''), 0, $k === 'telefono' ? 40 : 120));
    $elegidas = array_values(array_intersect(array_map('intval', (array)($_POST['cols'] ?? [])), $validas));
    if ($d['nombre'] === '') $errores[] = 'Contanos tu nombre.';
    if (!filter_var($d['email'], FILTER_VALIDATE_EMAIL)) $errores[] = 'Revisá el mail: no parece válido.';
    // Freno: en el stand una misma tablet carga muchos contactos, pero no cientos en minutos
    $intentos = array_filter($_SESSION['feria_intentos'] ?? [], fn($t) => $t > time() - 600);
    if (!$errores && count($intentos) >= 40) $errores[] = 'Se cargaron muchos contactos seguidos. Esperá unos minutos.';
    if (!$errores) {
        $_SESSION['feria_intentos'] = array_merge($intentos, [time()]);
        try {
            foreach (array_merge([null], $elegidas) as $col) suscribir($d['email'], $col, $origen, $d['nombre'], $d['telefono'] ?: null);
            $listo = true;
        } catch (Exception $ex) {
            $errores[] = $ex->getMessage();
        }
    }
}

$titulo = '¡Sumate a la liga!';
require __DIR__ . '/inc/header.php';
?>
<section class="section">
    <div class="container" style="max-width:640px">
        <?php if ($listo): ?>
            <div class="card" style="text-align:center">
                <div class="modal-icono" style="margin:0 auto">⚡</div>
                <h1 style="margin-top:8px">¡Gracias, <?= e(strtok($d['nombre'], ' ')) ?>!</h1>
                <p>Ya sos parte de la liga. Te vamos a mandar a <b><?= e($d['email']) ?></b> los lanzamientos, las reposiciones
                    <?= $elegidas ? 'y los números que lleguen de <b>' . count($elegidas) . ' ' . (count($elegidas) === 1 ? 'colección' : 'colecciones') . '</b> que marcaste' : 'y las búsquedas épicas' ?>.</p>
                <div style="display:flex;gap:10px;justify-content:center;flex-wrap:wrap">
                    <a class="btn btn-primario" href="<?= url('colecciones.php') ?>">Ver las colecciones</a>
                    <a class="btn" href="<?= e($_SERVER['REQUEST_URI']) ?>">Cargar otro contacto</a>
                </div>
            </div>
        <?php else: ?>
            <h1 style="margin-bottom:4px">¡Sumate a la liga!</h1>
            <p class="muted" style="margin-top:0">Gracias por pasar por el stand. Dejanos tus datos y te avisamos de lanzamientos, reposiciones
                y cuando lleguen los números que te faltan. <b>Ningún héroe queda atrás.</b></p>
            <?php foreach ($errores as $er): ?><div class="flash flash-error" style="margin-bottom:8px"><?= e($er) ?></div><?php endforeach; ?>
            <form method="post" class="card form">
                <?= csrf_field() ?>
                <input type="text" name="web" value="" tabindex="-1" autocomplete="off" aria-hidden="true" style="position:absolute;left:-9999px">
                <label class="campo">Nombre y apellido<input type="text" name="nombre" value="<?= e($d['nombre']) ?>" required autocomplete="name"></label>
                <div class="form-row">
                    <label class="campo">Mail<input type="email" name="email" value="<?= e($d['email']) ?>" required autocomplete="email" inputmode="email"></label>
                    <label class="campo">WhatsApp <small>(opcional)</small><input type="tel" name="telefono" value="<?= e($d['telefono']) ?>" autocomplete="tel" placeholder="Ej: 351 555-1234"></label>
                </div>
                <?php if ($cols): ?>
                    <div class="campo">
                        <b style="font-size:.9rem">¿Qué colecciones te interesan?</b> <small class="muted">(opcional: te avisamos cuando lleguen números)</small>
                        <input type="search" id="feria-buscar" placeholder="Buscar colección…" style="margin-top:8px" aria-label="Buscar colección">
                        <div class="feria-cols" id="feria-cols">
                            <?php $cat_actual = null; foreach ($cols as $c): ?>
                                <?php if ($c['categoria'] !== $cat_actual): $cat_actual = $c['categoria']; ?><div class="feria-cat"><?= e($cat_actual) ?></div><?php endif; ?>
                                <label class="feria-col"><input type="checkbox" name="cols[]" value="<?= (int)$c['id'] ?>" <?= in_array((int)$c['id'], $elegidas, true) ? 'checked' : '' ?>> <?= e($c['nombre']) ?></label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>
                <button class="btn btn-primario" type="submit">Quiero sumarme</button>
                <p class="muted small" style="margin:0">Te vamos a mandar novedades por mail. Te podés dar de baja cuando quieras desde el link de cada mail. <a href="<?= url('privacidad.php') ?>" target="_blank">Privacidad</a></p>
            </form>
        <?php endif; ?>
    </div>
</section>
<script>
(() => {
    const b = document.getElementById('feria-buscar'), lista = document.getElementById('feria-cols');
    if (!b) return;
    const norm = s => s.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
    b.addEventListener('input', () => {
        const t = norm(b.value.trim());
        lista.querySelectorAll('.feria-col').forEach(l => { l.hidden = t !== '' && !norm(l.textContent).includes(t) && !l.querySelector('input').checked; });
        lista.querySelectorAll('.feria-cat').forEach(h => {
            let n = h.nextElementSibling, ver = false;
            while (n && n.classList.contains('feria-col')) { if (!n.hidden) ver = true; n = n.nextElementSibling; }
            h.hidden = !ver;
        });
    });
})();
</script>
<?php require __DIR__ . '/inc/footer.php'; ?>
