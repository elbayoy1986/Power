/* Power POS · Vender. El navegador solo arma la orden; los montos SIEMPRE los calcula el servidor. */
const POS = (() => {
  const $ = (s) => document.querySelector(s);
  const csrf = $('#pos').dataset.csrf;
  const lps = (c) => 'L ' + (c / 100).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  const esc = (s) => String(s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const plano = (s) => String(s).toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');
  const datos = JSON.parse($('#pos-datos').textContent);
  const cuenta = datos.cuenta;   // null = venta rápida; id null = cuenta que aún no se guarda
  const btnFacturar = $('#btn-facturar');
  const puedeCobrar = !('sinTurno' in btnFacturar.dataset);   // sin turno de caja se ve el cobro, pero no se factura
  const dlgCobro = $('#dlg-cobro');   // solo en cuentas: la venta rápida cobra en el mismo panel

  let cat = { productos: [], combos: [], descuentos_legales: [], promociones: [] };
  let uid = 0;
  // Líneas: las guardadas en la cuenta llevan linea_id y no se editan aquí (se quitan con motivo)
  let orden = (cuenta?.lineas || []).map((l) => ({
    uid: ++uid, linea_id: l.cuenta_linea_id, nombre: l.descripcion, cantidad: l.cantidad, aplica_legal: true,
    detalle: l.opciones.map((o) => o.descripcion).join(', '),
  }));
  let cotizacion = null;   // última respuesta del servidor
  let porUid = {};         // uid -> línea cotizada
  let saliendo = false;    // salida ya resuelta: no avisar por artículos sin guardar
  let pendiente = false;   // hay cambios que el servidor aún no ha cotizado
  let filtro = 'Todo';

  async function api(accion, cuerpo) {
    const r = await fetch('api.php?a=' + accion, cuerpo === undefined ? {} : {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
      body: JSON.stringify(cuerpo),
    });
    if (r.status === 401) location.href = 'index.php?p=login';
    const data = await r.json().catch(() => ({ error: 'La sesión caducó o el servidor no respondió. Recargue la página.' }));
    if (!r.ok) throw new Error(data.error || 'Error');
    return data;
  }

  // ---------- Catálogo ----------
  let items = [];
  function prepararCatalogo() {
    items = [
      ...cat.combos.map((c) => ({ ...c, tipo: 'COMBO', categoria: 'Combos' })),
      ...cat.productos.map((p) => ({ ...p, tipo: 'PRODUCTO' })),
    ].map((i) => ({ ...i, busca: plano([i.nombre, i.sku || '', i.categoria, i.descripcion || ''].join(' ')) }));
    $('#promos-hoy').innerHTML = cat.promociones.length
      ? 'Hoy: ' + cat.promociones.map((p) => `<span>${esc(p.nombre)}</span>`).join(' · ') : '';
  }
  function visibles() {
    const palabras = plano($('#buscar').value).split(/\s+/).filter(Boolean);
    return items.filter((i) => (palabras.length ? palabras.every((p) => i.busca.includes(p)) : filtro === 'Todo' || i.categoria === filtro));
  }
  function pintarCatalogo() {
    const buscando = !!$('#buscar').value.trim();
    const categorias = ['Todo', ...new Set(items.map((i) => i.categoria))];
    $('#categorias').innerHTML = categorias.map((c) =>
      `<button role="tab" class="chip ${!buscando && c === filtro ? 'activo' : ''}" data-cat="${esc(c)}">${esc(c)}</button>`).join('');
    const lista = visibles();
    $('#grilla').innerHTML = lista.map((i) => `
      <button class="tile ${i.tipo === 'COMBO' ? 'combo' : ''}" data-tipo="${i.tipo}" data-id="${i.id}">
        <span class="tile-nombre">${esc(i.nombre)}</span>
        ${i.descripcion ? `<span class="tile-desc">${esc(i.descripcion)}</span>` : ''}
        <span class="tile-precio">${lps(i.precio)}</span>
      </button>`).join('') || '<p class="tenue">Ningún producto coincide con la búsqueda.</p>';
  }

  $('#categorias').addEventListener('click', (e) => {
    const b = e.target.closest('[data-cat]');
    if (b) { filtro = b.dataset.cat; $('#buscar').value = ''; pintarCatalogo(); }
  });
  $('#buscar').addEventListener('input', pintarCatalogo);
  // Enter agrega cuando queda un solo resultado (también sirve para lectores de código de barras)
  $('#buscar').addEventListener('keydown', (e) => {
    if (e.key !== 'Enter') return;
    e.preventDefault();
    const exacto = visibles().filter((i) => plano(i.sku || '') === plano(e.target.value.trim()));
    const lista = exacto.length ? exacto : visibles();
    if (lista.length === 1) { agregar(lista[0].tipo, lista[0].id); e.target.value = ''; pintarCatalogo(); }
  });
  $('#grilla').addEventListener('click', (e) => {
    const t = e.target.closest('.tile');
    if (t) agregar(t.dataset.tipo, +t.dataset.id);
  });

  function agregar(tipo, id) {
    if (tipo === 'COMBO') return abrirCombo(cat.combos.find((c) => c.id === id));
    const existente = orden.find((l) => !l.linea_id && l.tipo === 'PRODUCTO' && l.producto_id === id);
    if (existente) existente.cantidad = Math.min(99, existente.cantidad + 1);
    else orden.push({ uid: ++uid, tipo, producto_id: id, nombre: cat.productos.find((x) => x.id === id).nombre, cantidad: 1, detalle: '', aplica_legal: true });
    cambio();
  }

  // ---------- Armador de combos ----------
  const dlg = $('#dlg-combo');
  let comboActual = null;
  let seleccion = {};      // grupoId -> {productoId: cantidad}
  const suma = (o) => Object.values(o).reduce((a, b) => a + b, 0);

  function abrirCombo(c) {
    comboActual = c;
    seleccion = {};
    c.grupos.forEach((g) => {
      seleccion[g.id] = {};
      const def = g.opciones.find((o) => o.por_defecto) || g.opciones[0];
      if (def && g.min) seleccion[g.id][def.producto_id] = g.min;
    });
    $('#combo-titulo').textContent = `${c.nombre} · ${lps(c.precio)}`;
    $('#combo-desc').textContent = c.descripcion || '';
    $('#combo-cant').value = 1;
    dlg.returnValue = '';   // Esc no reinicia returnValue
    pintarGrupos();
    dlg.showModal();
  }

  function pintarGrupos() {
    $('#combo-grupos').innerHTML = comboActual.grupos.map((g) => {
      const sel = seleccion[g.id];
      const usadas = suma(sel);
      const regla = g.min === g.max ? `Elige ${g.max}` : g.min ? `Elige de ${g.min} a ${g.max}` : `Opcional, hasta ${g.max}`;
      const ninguno = g.max === 1 && g.min === 0
        ? `<label class="opcion"><input type="radio" name="g${g.id}" value="" data-g="${g.id}" ${usadas ? '' : 'checked'}> Ninguno</label>` : '';
      const opciones = g.opciones.map((o) => {
        const extra = o.recargo ? ` <small>+${lps(o.recargo)}</small>` : '';
        if (g.max === 1) {
          return `<label class="opcion"><input type="radio" name="g${g.id}" value="${o.producto_id}" data-g="${g.id}"
            ${sel[o.producto_id] ? 'checked' : ''}> ${esc(o.nombre)}${extra}</label>`;
        }
        const n = sel[o.producto_id] || 0;
        return `<div class="opcion"><span>${esc(o.nombre)}${extra}</span>
          <span class="cantidad"><button type="button" class="btn" data-g="${g.id}" data-p="${o.producto_id}" data-d="-1" ${n ? '' : 'disabled'}>−</button>
          <output>${n}</output>
          <button type="button" class="btn" data-g="${g.id}" data-p="${o.producto_id}" data-d="1" ${usadas >= g.max ? 'disabled' : ''}>+</button></span></div>`;
      }).join('');
      const ok = usadas >= g.min && usadas <= g.max;
      return `<fieldset class="grupo ${ok ? '' : 'pendiente'}"><legend>${esc(g.nombre)} <small>${regla} · ${usadas}/${g.max}</small></legend>${ninguno}${opciones}</fieldset>`;
    }).join('');
    $('#combo-ok').disabled = !comboActual.grupos.every((g) => suma(seleccion[g.id]) >= g.min && suma(seleccion[g.id]) <= g.max);
  }

  $('#combo-grupos').addEventListener('change', (e) => {
    if (e.target.type !== 'radio') return;
    seleccion[e.target.dataset.g] = e.target.value ? { [e.target.value]: 1 } : {};
    pintarGrupos();
  });
  $('#combo-grupos').addEventListener('click', (e) => {
    const b = e.target.closest('button[data-d]');
    if (!b) return;
    const s = seleccion[b.dataset.g];
    s[b.dataset.p] = Math.max(0, (s[b.dataset.p] || 0) + +b.dataset.d);
    pintarGrupos();
  });
  dlg.querySelector('footer .cantidad').addEventListener('click', (e) => {
    const b = e.target.closest('[data-delta]');
    if (b) $('#combo-cant').value = Math.max(1, Math.min(99, +$('#combo-cant').value + +b.dataset.delta));
  });
  dlg.addEventListener('close', () => {
    if (dlg.returnValue !== 'ok') return;
    const opciones = {};
    const detalle = [];
    comboActual.grupos.forEach((g) => g.opciones.forEach((o) => {
      const n = seleccion[g.id][o.producto_id] || 0;
      for (let i = 0; i < n; i++) (opciones[g.id] ||= []).push(o.producto_id);
      if (n) detalle.push((n > 1 ? n + '× ' : '') + o.nombre);
    }));
    orden.push({ uid: ++uid, tipo: 'COMBO', combo_id: comboActual.id, nombre: comboActual.nombre,
      cantidad: +$('#combo-cant').value, opciones, detalle: detalle.join(', '), aplica_legal: true });
    cambio();
  });

  // ---------- Orden y cotización ----------
  // En una cuenta, lo nuevo va aparte ("Por guardar") de lo que ya está en la mesa
  const listas = ['#lineas', '#nuevas', '#cobro-lineas'].map($).filter(Boolean);
  listas.forEach((ul) => ul.addEventListener('click', (e) => {
    const b = e.target.closest('button[data-uid]');
    if (!b) return;
    const l = orden.find((x) => x.uid === +b.dataset.uid);
    if (l.linea_id) return pedirMotivo(l);
    l.cantidad = Math.min(99, l.cantidad + +b.dataset.d);
    if (l.cantidad < 1) orden = orden.filter((x) => x !== l);
    cambio();
  }));
  listas.forEach((ul) => ul.addEventListener('change', (e) => {
    if (!e.target.dataset.legal) return;
    orden.find((x) => x.uid === +e.target.dataset.legal).aplica_legal = e.target.checked;
    cambio();
  }));
  $('#legal').addEventListener('change', () => { $('#legal-datos').hidden = !$('#legal').value; cambio(); });

  const nuevas = () => orden.filter((l) => !l.linea_id);
  const item = (l) => (l.linea_id ? { cuenta_linea_id: l.linea_id, aplica_legal: l.aplica_legal }
    : { tipo: l.tipo, producto_id: l.producto_id, combo_id: l.combo_id, cantidad: l.cantidad, opciones: l.opciones, aplica_legal: l.aplica_legal });
  const cuerpo = () => ({ cuenta_id: cuenta?.id || null, items: orden.map(item), descuento_legal_id: $('#legal').value || null });

  let timer;
  let version = 0;   // descarta respuestas que llegan tarde, de una orden que ya cambió
  function cambio() {
    version++;
    pendiente = true;
    pintarOrden();
    clearTimeout(timer);
    timer = setTimeout(cotizar, 150);
  }

  async function cotizar() {
    const v = version;
    const uids = orden.map((l) => l.uid);
    limpiarError();
    let r = null;
    let error = '';
    if (orden.length) {
      try { r = await api('cotizar', cuerpo()); } catch (err) { error = err.message; }
    }
    if (v !== version) return;
    cotizacion = r;
    porUid = r ? Object.fromEntries(uids.map((u, i) => [u, r.lineas[i]])) : {};
    pendiente = false;
    if (error) mostrarError(error);
    pintarOrden();
  }

  function pintarLinea(l, conLegal) {
    const c = porUid[l.uid];
    const desc = c ? c.descuento_promo + c.descuento_legal : 0;
    return `<li class="linea">
        <div class="linea-info"><b>${esc(l.nombre)}</b>
          ${l.detalle ? `<small>${esc(l.detalle)}</small>` : ''}
          ${desc ? `<small class="ahorro">Ahorro ${lps(desc)}</small>` : ''}
          ${conLegal ? `<label class="chico"><input type="checkbox" data-legal="${l.uid}" ${l.aplica_legal ? 'checked' : ''}> Beneficiario</label>` : ''}
        </div>
        ${l.linea_id ? `<div class="cantidad"><output>${l.cantidad}</output><button class="btn texto quitar" data-uid="${l.uid}">Quitar</button></div>`
    : `<div class="cantidad"><button class="btn" data-uid="${l.uid}" data-d="-1" aria-label="Quitar uno">−</button><output>${l.cantidad}</output>
          <button class="btn" data-uid="${l.uid}" data-d="1" aria-label="Agregar uno">+</button></div>`}
        <span class="linea-total">${c ? lps(c.neto) : '…'}</span>
      </li>`;
  }
  const fila = (t, v, cls = '') => (v ? `<dt class="${cls}">${t}</dt><dd class="${cls}">${lps(v)}</dd>` : '');
  const filasDescuento = (r) => [
    fila('Subtotal', r.subtotal),
    ...cotizacion.promociones_aplicadas.map((p) => fila('Promo: ' + esc(p.nombre), -p.descuento, 'ahorro')),
    fila(esc(cotizacion.regla_legal?.nombre || 'Descuento de ley'), -r.descuento_legal, 'ahorro'),
  ];
  const filasFactura = (r, total) => [
    ...filasDescuento(r),
    fila('Importe exento', r.importe_exento),
    fila('Importe gravado 15%', r.importe_gravado_15),
    fila('Importe gravado 18%', r.importe_gravado_18),
    fila('ISV 15%', r.isv_15),
    fila('ISV 18%', r.isv_18),
    `<dt class="total">${total}</dt><dd class="total">${lps(r.total)}</dd>`,
  ].join('');

  function pintarOrden() {
    const conLegal = !!$('#legal').value;
    const r = orden.length ? cotizacion?.resumen : null;
    if (cuenta) {
      const guardadas = orden.filter((l) => l.linea_id);
      $('#bloque-nuevas').hidden = !nuevas().length;
      $('#nuevas').innerHTML = nuevas().map((l) => pintarLinea(l, false)).join('');
      $('#titulo-guardadas').hidden = !guardadas.length;
      $('#lineas').innerHTML = guardadas.map((l) => pintarLinea(l, false)).join('')
        || (orden.length ? '' : '<li class="vacio tenue">Toque los productos del menú para tomar el pedido.</li>');
      $('#totales').innerHTML = r ? [...filasDescuento(r), fila('ISV incluido', r.isv_15 + r.isv_18),
        `<dt class="total">Por cobrar</dt><dd class="total">${lps(r.total)}</dd>`].join('') : '';
      $('#cobro-lineas').innerHTML = orden.map((l) => `<li class="linea-cobro"><span>${l.cantidad}× ${esc(l.nombre)}${l.detalle ? ` <small class="tenue">${esc(l.detalle)}</small>` : ''}</span>
          <span class="num">${porUid[l.uid] ? lps(porUid[l.uid].neto) : '…'}</span>
          ${conLegal ? `<label class="chico"><input type="checkbox" data-legal="${l.uid}" ${l.aplica_legal ? 'checked' : ''}> Beneficiario</label>` : ''}</li>`).join('');
      $('#cobro-totales').innerHTML = r ? filasFactura(r, 'Total factura') : '';
      $('#cobro-totales').classList.toggle('pendiente', pendiente);
      $('#btn-cobrar').disabled = !r || pendiente;
      btnFacturar.querySelector('span').textContent = r ? 'Facturar ' + lps(r.total) : 'Facturar';
    } else {
      $('#lineas').innerHTML = orden.map((l) => pintarLinea(l, conLegal)).join('') || '<li class="vacio tenue">Toque un producto o combo para empezar.</li>';
      $('#totales').innerHTML = r ? filasFactura(r, 'Total') : '';
    }
    $('#totales').classList.toggle('pendiente', pendiente);

    const cant = orden.reduce((a, l) => a + l.cantidad, 0);
    $('#barra-cant').textContent = `${cant} artículo${cant === 1 ? '' : 's'} · Ver ${cuenta ? 'cuenta' : 'orden'}`;
    $('#barra-total').textContent = lps(r?.total || 0);
    // Nunca se cobra ni se guarda un total que aún no está confirmado en pantalla
    btnFacturar.disabled = !puedeCobrar || !r || pendiente;
    $('#btn-espera').disabled = !nuevas().length || !r || pendiente;
    pintarPago();
  }

  // ---------- Pago: efectivo recibido, cambio y mixto ----------
  const aCent = (v) => Math.round(parseFloat(String(v).replace(/,/g, '')) * 100);
  function pintarPago() {
    const forma = $('#forma-pago').value;
    $('#bloque-efectivo').hidden = forma !== 'EFECTIVO';
    $('#bloque-mixto').hidden = forma !== 'MIXTO';
    const total = cotizacion?.resumen?.total || 0;
    const rec = aCent($('#recibido').value);
    const el = $('#cambio');
    if (forma !== 'EFECTIVO' || !rec || !total) { el.textContent = ''; return; }
    el.textContent = rec >= total ? 'Cambio: ' + lps(rec - total) : 'Falta: ' + lps(total - rec);
    el.className = 'cambio ' + (rec >= total ? 'ok-txt' : 'mal-txt');
  }

  // Con la ventana de cobro abierta, el panel queda detrás: el error se muestra en la ventana
  function mostrarError(msg) {
    const zona = dlgCobro?.open ? $('#cobro-error') : $('#error');
    zona.textContent = msg;
    zona.hidden = false;
    zona.scrollIntoView({ block: 'nearest' });
  }
  function limpiarError() { ['#error', '#cobro-error'].map($).forEach((x) => { if (x) x.hidden = true; }); }

  ['#forma-pago', '#recibido'].forEach((s) => $(s).addEventListener('input', pintarPago));
  if (dlgCobro) {
    $('#btn-cobrar').addEventListener('click', () => { limpiarError(); dlgCobro.showModal(); });
    $('#cobro-dividir')?.addEventListener('click', () => { dlgCobro.close(); $('#btn-dividir').click(); });
  }

  if (puedeCobrar) {
    btnFacturar.addEventListener('click', async () => {
      const b = btnFacturar;
      b.disabled = true;
      limpiarError();
      try {
        const r = await api('facturar', {
          ...cuerpo(),
          beneficiario_nombre: $('#ben-nombre').value,
          beneficiario_documento: $('#ben-doc').value,
          cliente_rtn: $('#cli-rtn').value,
          cliente_nombre: $('#cli-nombre').value,
          forma_pago: $('#forma-pago').value,
          efectivo_recibido: $('#recibido').value ? aCent($('#recibido').value) : '',
          monto_efectivo: $('#monto-efectivo').value ? aCent($('#monto-efectivo').value) : 0,
        });
        const url = 'index.php?p=factura&id=' + r.venta_id;
        $('#listo-numero').textContent = r.numero;
        $('#listo-total').textContent = lps(r.total);
        $('#listo-cambio').textContent = 'Entregue cambio: ' + lps(r.cambio);
        $('#listo-cambio').hidden = !(r.cambio > 0);
        $('#listo-ver').href = url;
        dlgCobro?.close();
        $('#dlg-listo').showModal();
        window.open(url, '_blank');   // si el navegador la bloquea, queda el botón del aviso
        if (cuenta) { saliendo = true; return; }
        orden = []; cotizacion = null; porUid = {};
        ['#ben-nombre', '#ben-doc', '#cli-rtn', '#cli-nombre', '#legal', '#recibido', '#monto-efectivo'].forEach((s) => { $(s).value = ''; });
        $('#forma-pago').value = 'EFECTIVO';
        $('#legal-datos').hidden = true;
        pintarOrden();
        cerrarOrden();
      } catch (err) {
        mostrarError(err.message);
        b.disabled = false;
      }
    });
    const seguir = () => { if (cuenta) location.href = 'index.php?p=mesas'; };
    $('#listo-seguir').addEventListener('click', () => $('#dlg-listo').close());
    $('#dlg-listo').addEventListener('close', seguir);
  }

  // ---------- En espera, mover, quitar y dividir ----------
  document.querySelectorAll('dialog [data-cerrar]').forEach((b) => b.addEventListener('click', () => b.closest('dialog').close()));
  /** Envía un formulario de diálogo; si el servidor lo rechaza, el motivo se ve dentro del mismo diálogo. */
  function alEnviar(form, fn) {
    $(form).addEventListener('submit', async (e) => {
      e.preventDefault();
      const err = $(form).querySelector('[data-error]');
      const boton = $(form).querySelector('button.primario');
      err.hidden = true;
      boton.disabled = true;
      try { await fn(); } catch (x) { err.textContent = x.message; err.hidden = false; boton.disabled = false; }
    });
  }
  const irMesas = () => { location.href = 'index.php?p=mesas'; };
  const recargar = (id) => { location.href = 'index.php?p=pos&cuenta=' + id; };
  const guardar = (destino) => api('cuenta_guardar', { ...destino, items: nuevas().map(item) });

  let moviendo = false;
  function abrirDestino(mover) {
    moviendo = mover;
    $('#destino-titulo').textContent = mover ? 'Mover la cuenta' : 'Dejar la venta en espera';
    $('#destino-ok span').textContent = mover ? 'Mover' : 'Guardar';
    $('#destino-mesa').innerHTML = datos.mesas.filter((m) => !mover || m.id !== cuenta.mesa_id).map((m) =>
      `<option value="M:${m.id}">${esc(m.nombre)} — ${m.cuentas.length ? 'ocupada, cuenta aparte' : 'libre'}</option>`
      + (mover ? '' : m.cuentas.map((c) => `<option value="C:${c.id}">Agregar a ${esc(c.titulo)}</option>`).join(''))).join('')
      + (mover ? '' : datos.sin_mesa.map((c) => `<option value="C:${c.id}">Agregar a ${esc(c.titulo)}</option>`).join(''))
      + '<option value="">Sin mesa (para llevar)</option>';
    $('#destino-nombre').value = mover ? cuenta.nombre || '' : '';
    $('#dlg-destino').showModal();
  }
  alEnviar('#form-destino', async () => {
    const [clase, id] = $('#destino-mesa').value.split(':');
    const nombre = $('#destino-nombre').value;
    if (moviendo) await api('cuenta_mover', { cuenta_id: cuenta.id, mesa_id: clase === 'M' ? +id : null, nombre });
    else await guardar(clase === 'C' ? { cuenta_id: +id } : { mesa_id: clase === 'M' ? +id : null, nombre, otra: true });
    irMesas();
  });

  $('#btn-espera').addEventListener('click', async () => {
    if (!cuenta) return abrirDestino(false);
    $('#btn-espera').disabled = true;
    limpiarError();
    try {
      await guardar(cuenta.id ? { cuenta_id: cuenta.id } : { mesa_id: cuenta.mesa_id, nombre: $('#cuenta-nombre').value, otra: cuenta.otra });
      irMesas();
    } catch (err) {
      mostrarError(err.message);
      $('#btn-espera').disabled = false;
    }
  });

  let quitando = null;   // línea, o null para cancelar toda la cuenta
  function pedirMotivo(l) {
    quitando = l;
    $('#motivo-titulo').textContent = l ? 'Quitar ' + l.nombre : 'Cancelar la cuenta completa';
    $('#motivo-cant-bloque').hidden = !l || l.cantidad === 1;
    $('#motivo-cant').max = l ? l.cantidad : 1;
    $('#motivo-cant').value = 1;
    $('#motivo-texto').value = '';
    document.querySelectorAll('[name=preparado]').forEach((r) => { r.checked = false; });
    $('#motivo-baja').innerHTML = '';
    $('#motivo-ok').disabled = false;
    $('#dlg-motivo').showModal();
    $('#motivo-texto').focus();
  }
  const preparado = () => $('[name=preparado]:checked')?.value === '1';
  // Si ya se preparó, muestra qué material sale como merma antes de confirmar
  let pedidoBaja = 0;
  async function pintarBaja() {
    const n = ++pedidoBaja, zona = $('#motivo-baja');
    if (!preparado()) { zona.innerHTML = ''; return; }
    try {
      const m = await api('cuenta_material', { cuenta_id: cuenta.id, linea_id: quitando?.linea_id ?? null, cantidad: +$('#motivo-cant').value || 1 });
      if (n !== pedidoBaja) return;   // cambió la cantidad mientras respondía
      zona.innerHTML = m.baja.length ? `<p class="chico"><b>Sale del inventario</b>${m.costo ? ` · ${lps(m.costo)}` : ''}</p><ul class="baja">${m.baja.map((b) => `<li><span>${esc(b.nombre)}</span><span>${esc(b.cantidad)}</span></li>`).join('')}</ul>`
        : '<p class="chico tenue">No tiene receta: queda anotado, pero no baja material.</p>';
    } catch { if (n === pedidoBaja) zona.innerHTML = ''; }   // solo es informativo: al confirmar se valida
  }
  $('#motivo-preparado').addEventListener('change', pintarBaja);
  $('#motivo-cant').addEventListener('input', pintarBaja);
  alEnviar('#form-motivo', async () => {
    const motivo = $('#motivo-texto').value;
    if (!quitando) { await api('cuenta_cancelar', { cuenta_id: cuenta.id, motivo, preparado: preparado() }); return irMesas(); }
    const cantidad = +$('#motivo-cant').value;
    const r = await api('cuenta_retirar', { cuenta_id: cuenta.id, linea_id: quitando.linea_id, cantidad, motivo, preparado: preparado() });
    if (!r.abierta) return irMesas();   // era lo último: la mesa quedó libre
    quitando.cantidad -= cantidad;
    if (quitando.cantidad < 1) orden = orden.filter((x) => x !== quitando);
    $('#dlg-motivo').close();
    cambio();
  });

  if (cuenta?.id) {
    const sinPendientes = (que) => {
      if (nuevas().length) mostrarError(`Guarde primero los artículos nuevos y luego ${que}.`);
      return !nuevas().length;
    };
    $('#btn-mover').addEventListener('click', () => { if (sinPendientes('mueva la cuenta')) abrirDestino(true); });
    $('#btn-cancelar-cuenta').addEventListener('click', () => pedirMotivo(null));
    // Marca la mesa en amarillo para que caja vea quién espera pagar; otro toque la quita
    $('#btn-pedir').addEventListener('click', async (e) => {
      const b = e.currentTarget;
      const pidio = b.getAttribute('aria-pressed') !== 'true';
      b.disabled = true;
      limpiarError();
      try {
        await api('cuenta_pidio', { cuenta_id: cuenta.id, pidio });
        b.setAttribute('aria-pressed', pidio);
        $('#pidio').hidden = !pidio;
      } catch (err) { mostrarError(err.message); }
      b.disabled = false;
    });

    const pasar = {};   // linea_id -> unidades que se van
    const guardadas = () => orden.filter((l) => l.linea_id);
    const pintarDividir = () => {
      $('#dividir-lineas').innerHTML = guardadas().map((l) => {
        const n = pasar[l.linea_id] || 0;
        return `<div class="opcion"><span>${esc(l.nombre)}${l.detalle ? `<br><small class="tenue">${esc(l.detalle)}</small>` : ''}</span>
          <span class="cantidad"><button type="button" class="btn" data-l="${l.linea_id}" data-d="-1" ${n ? '' : 'disabled'} aria-label="Menos">−</button>
          <output>${n} de ${l.cantidad}</output>
          <button type="button" class="btn" data-l="${l.linea_id}" data-d="1" ${n >= l.cantidad ? 'disabled' : ''} aria-label="Más">+</button></span></div>`;
      }).join('');
      $('#dividir-ok').disabled = !Object.values(pasar).some(Boolean);
    };
    $('#btn-dividir').addEventListener('click', () => {
      if (!sinPendientes('divida la cuenta')) return;
      Object.keys(pasar).forEach((k) => delete pasar[k]);
      const otras = [...datos.mesas.flatMap((m) => m.cuentas), ...datos.sin_mesa].filter((c) => c.id !== cuenta.id);
      $('#dividir-destino').innerHTML = '<option value="">Cuenta nueva</option>' + otras.map((c) => `<option value="${c.id}">${esc(c.titulo)}</option>`).join('');
      $('#dividir-nombre-bloque').hidden = false;
      $('#partes').value = ''; $('#partes-res').textContent = '';
      pintarDividir();
      $('#dlg-dividir').showModal();
    });
    $('#dividir-destino').addEventListener('change', (e) => { $('#dividir-nombre-bloque').hidden = !!e.target.value; });
    $('#dividir-lineas').addEventListener('click', (e) => {
      const b = e.target.closest('button[data-l]');
      if (!b) return;
      pasar[b.dataset.l] = (pasar[b.dataset.l] || 0) + +b.dataset.d;
      pintarDividir();
    });
    alEnviar('#form-dividir', async () => {
      const r = await api('cuenta_dividir', { cuenta_id: cuenta.id, cantidades: pasar, destino_id: $('#dividir-destino').value || null, nombre: $('#dividir-nombre').value });
      if (r.abierta) recargar(cuenta.id); else recargar(r.destino_id);
    });
    // Partes iguales: una sola factura; se indica cuánto pone cada quien y quién pone el centavo que sobra
    $('#partes').addEventListener('input', (e) => {
      const n = Math.floor(+e.target.value);
      const total = cotizacion?.resumen?.total || 0;
      if (!(n >= 2 && n <= 50) || !total) { $('#partes-res').textContent = ''; return; }
      const base = Math.floor(total / n);
      const sobra = total - base * n;
      $('#partes-res').innerHTML = `<b>${lps(total)} entre ${n}:</b> ` + (sobra
        ? `${sobra} persona${sobra > 1 ? 's' : ''} de ${lps(base + 1)} y ${n - sobra} de ${lps(base)}` : `${lps(base)} cada quien`)
        + '.<br><small class="tenue">Se emite una sola factura por el total. Si unos pagan en efectivo y otros con tarjeta, use la forma de pago MIXTO.</small>';
    });
  }

  // Avisar antes de perder artículos que no se han guardado
  document.addEventListener('submit', (e) => { if (e.target.method === 'post') saliendo = true; });
  window.addEventListener('beforeunload', (e) => { if (cuenta && nuevas().length && !saliendo && !$('#btn-espera').disabled) e.preventDefault(); });

  function abrirOrden() { document.body.classList.add('orden-abierta'); }
  function cerrarOrden() { document.body.classList.remove('orden-abierta'); }

  api('catalogo').then((d) => {
    cat = d;
    $('#legal').insertAdjacentHTML('beforeend', d.descuentos_legales.map((x) =>
      `<option value="${x.id}">${esc(x.nombre)} — ${(+x.porcentaje)}%</option>`).join(''));
    prepararCatalogo();
    pintarCatalogo();
    if (orden.length) cambio(); else pintarOrden();
  }).catch((e) => mostrarError(e.message));

  return { abrirOrden, cerrarOrden };
})();
