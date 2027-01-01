// Power POS · menú QR de la mesa: ver el menú, armar el pedido, llamar al mesero, pedir la cuenta y ver "Mi cuenta".
(() => {
  const D = JSON.parse(document.getElementById('datos-menu').textContent);
  const $ = (s) => document.querySelector(s);
  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const lps = (c) => 'L ' + (c / 100).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  const clave = (k) => `menu-${D.token}-${k}`;
  const leer = (k, d) => { try { return JSON.parse(localStorage.getItem(clave(k))) ?? d; } catch { return d; } };
  const guardar = (k, v) => { try { localStorage.setItem(clave(k), JSON.stringify(v)); } catch { /* modo privado */ } };

  const articulos = {};
  D.familias.forEach((f) => f.articulos.forEach((a) => { articulos[a.tipo + a.id] = a; }));
  let carrito = D.pedidos ? leer('carrito', []).filter((l) => articulos[l.tipo + (l.producto_id || l.combo_id)]) : [];
  let cotizacion = null;

  async function api(accion, datos, extra = '') {
    const url = `menu.php?m=${encodeURIComponent(D.token)}&a=${accion}${extra}`;
    const r = await fetch(url, datos === undefined ? { cache: 'no-store' } : { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(datos) });
    const j = await r.json().catch(() => ({ error: 'Sin conexión. Intente de nuevo.' }));
    if (!r.ok) throw new Error(j.error || 'No se pudo completar.');
    return j;
  }

  function toast(texto, tipo = '') {
    const t = $('#toast');
    t.textContent = texto; t.className = 'm-toast ' + tipo; t.hidden = false;
    clearTimeout(toast.t); toast.t = setTimeout(() => { t.hidden = true; }, 3500);
  }

  // ---------- Menú ----------
  const ICONOS = ['bi-egg-fried', 'bi-cup-straw', 'bi-cup-hot', 'bi-basket', 'bi-cake2', 'bi-fire', 'bi-droplet'];
  function foto(a, i) {
    return a.foto
      ? `<img src="${esc(a.foto)}" alt="" loading="lazy">`
      : `<span class="m-sin-foto"><i class="bi ${a.tipo === 'COMBO' ? 'bi-box2-heart' : ICONOS[i % ICONOS.length]}"></i></span>`;
  }

  function pintarMenu() {
    $('#familias').innerHTML = D.familias.map((f, i) => `<a href="#fam-${f.id}" class="${i === 0 ? 'activa' : ''}" data-fam="${f.id}">${esc(f.nombre)}</a>`).join('');
    $('#menu').innerHTML = D.familias.map((f, fi) => `
      <section class="m-familia" id="fam-${f.id}">
        <h2>${esc(f.nombre)}</h2>
        <div class="m-grid">${f.articulos.map((a) => `
          <article class="m-art" data-art="${a.tipo}${a.id}">
            <div class="m-foto">${foto(a, fi)}${a.promos.length ? `<span class="m-badge"><i class="bi bi-stars"></i> ${esc(a.promos[0])}</span>` : ''}</div>
            <div class="m-info">
              <h3>${esc(a.nombre)}</h3>
              ${a.descripcion ? `<p>${esc(a.descripcion)}</p>` : a.tipo === 'COMBO' ? `<p>${a.grupos.map((g) => esc(g.nombre)).join(' · ')}</p>` : ''}
              <div class="m-precio-fila"><b>${lps(a.precio)}</b>
                ${D.pedidos ? `<button class="m-agregar" data-agregar="${a.tipo}${a.id}" aria-label="Agregar ${esc(a.nombre)}"><i class="bi bi-plus-lg"></i></button>` : ''}</div>
            </div>
          </article>`).join('')}
        </div>
      </section>`).join('') || '<p class="m-vacio">El menú todavía no tiene artículos.</p>';
  }

  // Resalta la familia que se está viendo
  const observador = 'IntersectionObserver' in window ? new IntersectionObserver((ents) => {
    ents.forEach((e) => {
      if (!e.isIntersecting) return;
      const id = e.target.id.replace('fam-', '');
      document.querySelectorAll('#familias a').forEach((a) => a.classList.toggle('activa', a.dataset.fam === id));
      document.querySelector(`#familias a[data-fam="${id}"]`)?.scrollIntoView({ inline: 'center', block: 'nearest', behavior: 'smooth' });
    });
  }, { rootMargin: '-45% 0px -50% 0px' }) : null;

  // ---------- Hoja (panel inferior) ----------
  function abrirHoja(html) {
    $('#hoja').innerHTML = `<div class="m-hoja-asa"></div>${html}`;
    $('#hoja').hidden = false; $('#hoja-fondo').hidden = false;
    document.body.classList.add('con-hoja');
    $('#hoja').querySelector('button, input, textarea, select')?.focus({ preventScroll: true });
  }
  function cerrarHoja() {
    $('#hoja').hidden = true; $('#hoja-fondo').hidden = true;
    document.body.classList.remove('con-hoja');
  }
  $('#hoja-fondo').addEventListener('click', cerrarHoja);
  document.addEventListener('keydown', (e) => { if (e.key === 'Escape') cerrarHoja(); });

  // ---------- Agregar un artículo ----------
  function hojaArticulo(a) {
    const grupos = a.tipo === 'COMBO' ? a.grupos.map((g, gi) => `
      <fieldset class="m-grupo" data-grupo="${gi}" data-min="${g.min}" data-max="${g.max}">
        <legend>${esc(g.nombre)} <small>${g.min === g.max ? `elija ${g.max}` : `elija de ${g.min} a ${g.max}`}</small></legend>
        ${g.opciones.map((o, oi) => {
          const tipo = g.max === 1 ? 'radio' : 'checkbox';
          const marcado = o.por_defecto && (g.max > 1 || g.opciones.findIndex((x) => x.por_defecto) === oi);
          return `<label class="m-opcion"><input type="${tipo}" name="g${gi}" value="${o.producto_id}" data-recargo="${o.recargo}" ${marcado ? 'checked' : ''}>
            <span>${esc(o.nombre)}</span>${o.recargo ? `<small>+ ${lps(o.recargo)}</small>` : ''}</label>`;
        }).join('')}
      </fieldset>`).join('') : '';
    abrirHoja(`
      <div class="m-hoja-art">
        ${a.foto ? `<img src="${esc(a.foto)}" alt="" class="m-hoja-foto">` : ''}
        <h2>${esc(a.nombre)}</h2>
        ${a.descripcion ? `<p class="m-tenue">${esc(a.descripcion)}</p>` : ''}
        ${a.promos.length ? `<p class="m-promo-linea"><i class="bi bi-stars"></i> ${a.promos.map(esc).join(' · ')}</p>` : ''}
        <form id="form-art">
          ${grupos}
          <label class="m-campo">Nota para la cocina <small>(opcional)</small>
            <input name="nota" maxlength="150" placeholder="Ej.: sin cebolla, término medio"></label>
          <div class="m-hoja-acciones">
            <div class="m-cantidad"><button type="button" data-menos aria-label="Menos">−</button><output id="cant">1</output><button type="button" data-mas aria-label="Más">+</button></div>
            <button class="m-btn primario" id="btn-agregar-art">Agregar · <span id="precio-art">${lps(a.precio)}</span></button>
          </div>
          <p class="m-error" id="error-art" hidden></p>
        </form>
      </div>`);
    const form = $('#form-art');
    let cant = 1;
    const recalcular = () => {
      const recargo = [...form.querySelectorAll('input[data-recargo]:checked')].reduce((s, i) => s + +i.dataset.recargo, 0);
      $('#cant').textContent = cant;
      $('#precio-art').textContent = lps((a.precio + recargo) * cant);
    };
    form.addEventListener('change', (e) => {
      const fs = e.target.closest('.m-grupo');
      if (fs && e.target.type === 'checkbox') {
        const marcados = fs.querySelectorAll('input:checked');
        if (marcados.length > +fs.dataset.max) e.target.checked = false;
      }
      recalcular();
    });
    form.addEventListener('click', (e) => {
      if (e.target.closest('[data-mas]')) { cant = Math.min(20, cant + 1); recalcular(); }
      if (e.target.closest('[data-menos]')) { cant = Math.max(1, cant - 1); recalcular(); }
    });
    form.addEventListener('submit', (e) => {
      e.preventDefault();
      const opciones = [];
      for (const fs of form.querySelectorAll('.m-grupo')) {
        const marcados = [...fs.querySelectorAll('input:checked')];
        if (marcados.length < +fs.dataset.min) {
          $('#error-art').textContent = `Elija ${fs.dataset.min} en "${fs.querySelector('legend').firstChild.textContent.trim()}".`;
          $('#error-art').hidden = false;
          return;
        }
        marcados.forEach((i) => opciones.push(+i.value));
      }
      const nota = form.nota.value.trim();
      const linea = a.tipo === 'COMBO' ? { tipo: 'COMBO', combo_id: a.id, opciones, cantidad: cant, nota } : { tipo: 'PRODUCTO', producto_id: a.id, cantidad: cant, nota };
      const igual = carrito.find((l) => l.tipo === linea.tipo && (l.producto_id || l.combo_id) === a.id && l.nota === nota && JSON.stringify(l.opciones || []) === JSON.stringify(linea.opciones || []));
      if (igual) igual.cantidad = Math.min(20, igual.cantidad + cant); else carrito.push(linea);
      cambioCarrito();
      cerrarHoja();
      toast(`${cant} × ${a.nombre} agregado`, 'ok');
    });
  }

  document.addEventListener('click', (e) => {
    const b = e.target.closest('[data-agregar]');
    if (b && articulos[b.dataset.agregar]) hojaArticulo(articulos[b.dataset.agregar]);
    const tarjeta = e.target.closest('.m-art');
    if (!b && tarjeta && D.pedidos) hojaArticulo(articulos[tarjeta.dataset.art]);
  });

  // ---------- Carrito ----------
  const nombreLinea = (l) => articulos[l.tipo + (l.producto_id || l.combo_id)]?.nombre || '';
  function cambioCarrito() {
    guardar('carrito', carrito);
    cotizacion = null;
    const n = carrito.reduce((s, l) => s + l.cantidad, 0);
    const b = $('#btn-carrito');
    if (b) {
      b.disabled = !n;
      $('#carrito-resumen').textContent = n ? `Ver pedido (${n})` : 'Su pedido';
      b.classList.toggle('lleno', !!n);
    }
    if (n && D.pedidos) cotizar();
  }

  async function cotizar() {
    const pedido = JSON.stringify(carrito);
    try {
      const r = await api('cotizar', { items: carrito });
      if (pedido !== JSON.stringify(carrito)) return; // cambió mientras tanto
      cotizacion = r;
      const n = carrito.reduce((s, l) => s + l.cantidad, 0);
      $('#carrito-resumen').textContent = `Ver pedido (${n}) · ${lps(r.total)}`;
      if (!$('#hoja').hidden && $('#hoja-carrito')) hojaCarrito();
    } catch (err) {
      // Algo del carrito ya no está disponible: se avisa al abrirlo
      cotizacion = { error: err.message };
      if (!$('#hoja').hidden && $('#hoja-carrito')) hojaCarrito();
    }
  }

  function hojaCarrito() {
    const datos = leer('cliente', {});
    const lineasCot = cotizacion && !cotizacion.error ? cotizacion.lineas : null;
    abrirHoja(`
      <div id="hoja-carrito">
        <h2>Su pedido</h2>
        <ul class="m-lineas">${carrito.map((l, i) => `
          <li>
            <div><b>${esc(nombreLinea(l))}</b>
              ${lineasCot?.[i]?.detalle ? `<small>${esc(lineasCot[i].detalle)}</small>` : ''}
              ${l.nota ? `<small><i class="bi bi-chat-left-text"></i> ${esc(l.nota)}</small>` : ''}
              ${lineasCot?.[i]?.descuento ? `<small class="m-ahorro">Ahorra ${lps(lineasCot[i].descuento)}</small>` : ''}</div>
            <div class="m-cantidad chica"><button data-linea-menos="${i}" aria-label="Menos">−</button><output>${l.cantidad}</output><button data-linea-mas="${i}" aria-label="Más">+</button></div>
            <span class="m-importe">${lineasCot?.[i] ? lps(lineasCot[i].neto) : '…'}</span>
          </li>`).join('')}
        </ul>
        ${cotizacion?.error ? `<p class="m-error">${esc(cotizacion.error)}</p>` : ''}
        ${cotizacion && !cotizacion.error ? `
          ${cotizacion.promociones.length ? `<p class="m-promo-linea"><i class="bi bi-stars"></i> ${cotizacion.promociones.map(esc).join(' · ')}</p>` : ''}
          <p class="m-total"><span>Total</span><b>${lps(cotizacion.total)}</b></p>` : '<p class="m-total m-tenue"><span>Calculando total…</span></p>'}
        <div class="m-fila">
          <label class="m-campo">Su nombre <small>(opcional)</small><input id="cli-nombre" maxlength="40" value="${esc(datos.nombre || '')}" placeholder="Para llamarle"></label>
          <label class="m-campo corto">Personas<input id="cli-personas" type="number" min="1" max="99" inputmode="numeric" value="${esc(datos.personas || '')}" placeholder="2"></label>
        </div>
        <button class="m-btn primario ancho" id="btn-enviar" ${!cotizacion || cotizacion.error ? 'disabled' : ''}><i class="bi bi-send-fill"></i> Enviar pedido al mesero</button>
        <p class="m-tenue chico">El mesero confirma su pedido y lo pasa a cocina. Paga al final, como siempre.</p>
      </div>`);
  }

  document.addEventListener('click', async (e) => {
    const menos = e.target.closest('[data-linea-menos]'); const mas = e.target.closest('[data-linea-mas]');
    if (menos || mas) {
      const i = +(menos || mas).dataset[menos ? 'lineaMenos' : 'lineaMas'];
      carrito[i].cantidad += mas ? 1 : -1;
      if (carrito[i].cantidad > 20) carrito[i].cantidad = 20;
      if (carrito[i].cantidad < 1) carrito.splice(i, 1);
      cambioCarrito();
      if (!carrito.length) return cerrarHoja();
      return hojaCarrito();
    }
    if (e.target.closest('#btn-carrito')) { hojaCarrito(); if (!cotizacion) cotizar(); }
    if (e.target.closest('#btn-enviar')) enviarPedido(e.target.closest('#btn-enviar'));
    if (e.target.closest('#btn-llamar')) llamar('MESERO', e.target.closest('#btn-llamar'));
    if (e.target.closest('#btn-pedir-cuenta')) llamar('CUENTA', e.target.closest('#btn-pedir-cuenta'));
    if (e.target.closest('#btn-mi-cuenta')) miCuenta();
    if (e.target.closest('[data-cerrar-hoja]')) cerrarHoja();
  });

  async function enviarPedido(b) {
    const nombre = $('#cli-nombre').value.trim();
    const personas = $('#cli-personas').value;
    guardar('cliente', { nombre, personas });
    b.disabled = true;
    try {
      const r = await api('pedir', { items: carrito, nombre, personas: personas || null });
      const mias = leer('solicitudes', []);
      mias.push({ id: r.id, tipo: 'PEDIDO', en: Date.now() });
      guardar('solicitudes', mias.slice(-10));
      carrito = [];
      cambioCarrito();
      cerrarHoja();
      toast('¡Pedido enviado! El mesero lo confirma en un momento.', 'ok');
      seguir();
    } catch (err) {
      toast(err.message, 'error');
      b.disabled = false;
    }
  }

  async function llamar(tipo, b) {
    if (b) b.disabled = true;
    try {
      const r = await api('llamar', { tipo });
      const mias = leer('solicitudes', []);
      if (!mias.some((s) => s.id === r.id)) mias.push({ id: r.id, tipo, en: Date.now() });
      guardar('solicitudes', mias.slice(-10));
      toast(tipo === 'MESERO' ? (r.repetido ? 'Ya avisamos al mesero: viene en camino.' : 'Listo, el mesero viene en camino.') : 'Listo, el mesero le trae la cuenta.', 'ok');
      cerrarHoja();
      seguir();
    } catch (err) {
      toast(err.message, 'error');
    } finally {
      if (b) setTimeout(() => { b.disabled = false; }, 4000);
    }
  }

  // ---------- Mi cuenta ----------
  const COCINA = { SIN_COMANDA: ['Pedido', ''], EN_COCINA: ['En preparación', 'prep'], LISTO: ['¡Listo!', 'listo'], ENTREGADO: ['Servido', 'servido'] };
  async function miCuenta() {
    abrirHoja('<h2>Mi cuenta</h2><p class="m-tenue">Cargando…</p>');
    let r;
    try { r = await api('estado', undefined, '&ids=' + leer('solicitudes', []).map((s) => s.id).join(',')); } catch (err) { return abrirHoja(`<h2>Mi cuenta</h2><p class="m-error">${esc(err.message)}</p>`); }
    const c = r.cuenta;
    const esperando = r.solicitudes.filter((s) => s.tipo === 'PEDIDO' && s.estado === 'PENDIENTE').length;
    abrirHoja(`
      <h2>Mi cuenta</h2>
      ${esperando ? `<p class="m-espera"><i class="bi bi-hourglass-split"></i> ${esperando === 1 ? 'Un pedido espera' : esperando + ' pedidos esperan'} que el mesero lo confirme.</p>` : ''}
      ${!c ? '<p class="m-tenue">Todavía no hay nada en su cuenta.</p>' : `
        <p class="m-tenue chico">Le atiende ${esc(c.mesero)}</p>
        <ul class="m-lineas cuenta">${c.items.map((i) => `
          <li><div><b>${i.cantidad} × ${esc(i.descripcion)}</b>${i.detalle ? `<small>${esc(i.detalle)}</small>` : ''}</div>
            <span class="m-chip ${i.pagado ? 'servido' : COCINA[i.cocina]?.[1] || ''}">${i.pagado ? 'Pagado' : COCINA[i.cocina]?.[0] || ''}</span></li>`).join('')}
        </ul>
        <p class="m-total"><span>${c.items.some((i) => i.pagado) ? 'Pendiente de pagar' : 'Total'}</span><b>${lps(c.total)}</b></p>
        ${c.estado === 'POR_COBRAR' || r.llamadas.includes('CUENTA')
          ? '<p class="m-espera"><i class="bi bi-receipt"></i> Ya pidió la cuenta: el mesero se la trae.</p>'
          : '<button class="m-btn primario ancho" id="btn-pedir-cuenta"><i class="bi bi-receipt"></i> Pedir la cuenta</button>'}`}
      <button class="m-btn secundario ancho" data-cerrar-hoja>Volver al menú</button>`);
  }

  // ---------- Seguimiento de lo que pidió ----------
  let siguiendo = null;
  const avisados = new Set(leer('avisados', []));
  async function seguir() {
    const mias = leer('solicitudes', []).filter((s) => Date.now() - s.en < 6 * 3600 * 1000);
    if (!mias.length) { $('#estado-pedido').hidden = true; return; }
    let r;
    try { r = await api('estado', undefined, '&ids=' + mias.map((s) => s.id).join(',')); } catch { return; }
    const pend = r.solicitudes.filter((s) => s.estado === 'PENDIENTE');
    r.solicitudes.filter((s) => s.estado !== 'PENDIENTE' && !avisados.has(s.id)).forEach((s) => {
      avisados.add(s.id);
      if (s.tipo === 'PEDIDO') toast(s.estado === 'ATENDIDA' ? '¡Confirmado! Su pedido ya va a cocina.' : 'El mesero no confirmó el pedido: ' + (s.motivo || 'pasará a su mesa.'), s.estado === 'ATENDIDA' ? 'ok' : 'error');
    });
    guardar('avisados', [...avisados].slice(-30));
    const pedidos = pend.filter((s) => s.tipo === 'PEDIDO').length;
    const llamada = pend.find((s) => s.tipo !== 'PEDIDO');
    const caja = $('#estado-pedido');
    caja.hidden = !pend.length;
    caja.innerHTML = pend.length ? `<i class="bi bi-hourglass-split"></i> ${pedidos ? (pedidos === 1 ? 'Su pedido espera la confirmación del mesero' : `${pedidos} pedidos esperan confirmación`) : ''}${pedidos && llamada ? ' · ' : ''}${llamada ? (llamada.tipo === 'MESERO' ? 'El mesero viene en camino' : 'El mesero le trae la cuenta') : ''}` : '';
    clearTimeout(siguiendo);
    if (pend.length) siguiendo = setTimeout(seguir, 8000);
  }

  pintarMenu();
  document.querySelectorAll('.m-familia').forEach((s) => observador?.observe(s));
  cambioCarrito();
  seguir();
  document.addEventListener('visibilitychange', () => { if (!document.hidden) seguir(); });
})();
