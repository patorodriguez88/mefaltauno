// Mi cuenta → Mis datos: provincia, localidad y código postal que se completan entre sí.
// - Córdoba: la localidad se elige de la lista. Otra provincia: texto libre, con el aviso de que todavía no llegamos.
// - El código postal elige la provincia y, si es de Córdoba, pone primero sus localidades (y la marca si es una sola).
// Cada cambio dispara "change" en el campo, así mapa.js vuelve a ubicar la dirección.
(function () {
    const datosEl = document.getElementById('datos-direccion');
    if (!datosEl) return;
    const datos = JSON.parse(datosEl.textContent);
    const CBA = 'Córdoba';
    const prov = document.getElementById('f-provincia');
    const lista = document.getElementById('f-loc-lista');
    const libre = document.getElementById('f-loc-libre');
    const msg = document.getElementById('f-dir-msg');
    const cpInput = document.getElementById('f-cp');
    const norm = s => (s || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().trim();
    const nombres = datos.cordoba.localidades;
    const MSG_FUERA = 'Por ahora solo entregamos en Córdoba. Escribí tu localidad igual: cuando lleguemos a tu zona, te avisamos.';

    const avisar = (html) => { msg.innerHTML = html || ''; msg.hidden = !html; };
    const cambio = el => el.dispatchEvent(new Event('change', { bubbles: true }));
    const cpActual = () => ((cpInput.value.match(/\d{4}/) || [])[0] || '');

    // Lista de localidades de Córdoba; con código postal, las suyas van primero en su propio grupo
    // (la principal del código primero: por_cp ya viene ordenado)
    function armarLista(cp, elegida) {
        const conCp = cp ? (datos.cordoba.por_cp[cp] || []) : [];
        const opt = n => `<option${n === elegida ? ' selected' : ''}>${esc(n)}</option>`;
        let html = '<option value="">Elegí tu localidad</option>';
        html += conCp.length
            ? `<optgroup label="Código postal ${cp}">${conCp.map(opt).join('')}</optgroup><optgroup label="Todas las localidades de Córdoba">${nombres.filter(n => !conCp.includes(n)).map(opt).join('')}</optgroup>`
            : nombres.map(opt).join('');
        html += '<option value="" data-otra="1">Mi localidad no está en la lista…</option>';
        lista.innerHTML = html;
        return conCp;
    }

    function modoLista(elegida) {
        lista.hidden = lista.disabled = false;
        libre.hidden = libre.disabled = true;
        armarLista(cpActual(), elegida);
        avisar('');
    }

    function modoLibre(valor, aviso) {
        libre.hidden = libre.disabled = false;
        lista.hidden = lista.disabled = true;
        if (valor !== undefined) libre.value = valor;
        avisar(aviso);
    }

    // Lo que esté escrito, si está en la lista de Córdoba
    const enLista = v => nombres.find(n => norm(n) === norm(v)) || '';

    prov.addEventListener('change', () => {
        if (prov.value === CBA) {
            const actual = libre.disabled ? lista.value : enLista(libre.value);
            modoLista(actual);
        } else if (libre.disabled) {
            modoLibre('', MSG_FUERA);
        } else {
            avisar(MSG_FUERA);
        }
    });

    lista.addEventListener('change', () => {
        const o = lista.selectedOptions[0];
        if (o && o.dataset.otra) {
            modoLibre('', '¿Era de la lista? <button type="button" class="btn-texto" id="f-volver-lista">Elegir de la lista</button>');
            libre.focus();
        }
    });
    msg.addEventListener('click', ev => {
        if (ev.target.id !== 'f-volver-lista') return;
        modoLista(enLista(libre.value));
        cambio(lista);
    });

    let ultimoCp = cpActual();
    function porCodigoPostal() {
        const cp = cpActual();
        if (cp === ultimoCp) return;
        ultimoCp = cp;
        const provs = cp ? (datos.cp[cp] || []) : [];
        if (provs.includes(CBA)) {
            if (prov.value !== CBA) { prov.value = CBA; cambio(prov); }
            if (lista.disabled) modoLista('');
            const actual = lista.value;
            const conCp = armarLista(cp, actual);
            // Si la que tenía elegida no es de ese código, marcamos la principal; las demás quedan arriba para elegir
            const nueva = conCp.includes(actual) ? actual : (conCp[0] || actual);
            armarLista(cp, nueva);
            if (nueva !== actual) cambio(lista);
            return;
        }
        if (provs.length) {
            if (!provs.includes(prov.value)) { prov.value = provs[0]; cambio(prov); }
            if (libre.disabled) modoLibre('');
            avisar(`El código postal ${esc(cp)} es de ${esc(provs.join(' o '))}. ${MSG_FUERA}`);
            return;
        }
        // Sin código (o uno que no conocemos): en Córdoba, la lista vuelve a quedar completa
        if (!lista.disabled) armarLista('', lista.value);
    }
    cpInput.addEventListener('input', porCodigoPostal);
    cpInput.addEventListener('change', porCodigoPostal);

    // Al abrir: si ya tiene código postal de Córdoba, sus localidades primero
    if (!lista.disabled && cpActual()) armarLista(cpActual(), lista.value);
})();
