/* Maqueta navegable del módulo de recetas. No usa el servidor: todo vive en la memoria de la página. */
{
  const D = window.DATOS, U = D.unidades, META = 35;
  const P = Object.fromEntries(D.productos.map((p) => [p.sku, p]));
  const $ = (s, e = document) => e.querySelector(s), $$ = (s, e = document) => [...e.querySelectorAll(s)];
  const esc = (t) => String(t).replace(/[&<>"']/g, (c) => `&#${c.charCodeAt(0)};`);
  const lps = (n) => (n < 0 ? '−' : '') + 'L ' + Math.abs(n).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  const num = (n) => n.toLocaleString('en-US', { maximumFractionDigits: 2 });
  const un = (n, u) => `${num(n)} ${n === 1 ? u : { litro: 'litros', 'galón': 'galones' }[u] || u}`;
  const val = (e) => parseFloat(String(e.value).replace(',', '.')) || 0;

  // ---------- Cálculo: el mismo que haría RecetasService ----------
  const base = (n, u) => n * U[u].factor;
  const unidad = (p) => p.ver || 'u';
  const lleva = (p) => p.hay !== undefined;                  // controla_stock = 1
  const deRenglon = ([, c, u, m]) => base(c, u) / (1 - m / 100); // lo que sale del inventario
  const costoReceta = (r) => r.reduce((t, x) => t + deRenglon(x) * costoBase(x[0]), 0);
  const costoBase = (sku) => {                                // lempiras por unidad base
    const p = P[sku];
    if (p.rinde) return costoReceta(p.receta) / base(...p.rinde);
    if (p.compra) { const [, n, u, l] = p.compra[0]; return l / base(n, u); }
    return 0;
  };
  const conReceta = (p) => !!(p.receta && p.receta.length);
  const costo = (p) => (conReceta(p) && !p.rinde ? costoReceta(p.receta) : lleva(p) ? costoBase(p.sku) * U[unidad(p)].factor : null);
  const sinIsv = (p) => p.precio / (1 + (p.isv || 15) / 100);
  const alcanza = (r) => r.map((x) => ({ n: Math.max(0, Math.floor(base(P[x[0]].hay, unidad(P[x[0]])) / deRenglon(x) + 1e-6)), por: P[x[0]].nombre })).sort((a, b) => a.n - b.n)[0];
  const cant = (b, p) => un(b / U[unidad(p)].factor, unidad(p));
  // Regla única: si lleva existencia baja él; si no, su receta
  const consumo = (vendidos) => {
    const t = {};
    for (const [sku, n] of vendidos) {
      if (lleva(P[sku])) t[sku] = (t[sku] || 0) + base(n, unidad(P[sku]));
      else for (const x of P[sku].receta || []) t[x[0]] = (t[x[0]] || 0) + n * deRenglon(x);
    }
    return Object.entries(t).map(([sku, b]) => ({ p: P[sku], b }));
  };
  const enReceta = (b, p) => { // onzas se leen mejor que fracciones de libra
    const u = U[unidad(p)].base === 'G' ? 'oz' : U[unidad(p)].base === 'ML' ? (b < 60 ? 'ml' : 'oz fl') : 'u';
    return `${num(b / U[u].factor)} ${u}`;
  };
  const platos = () => D.productos.filter((p) => p.tipo === 'VENTA' && !lleva(p));
  const pillCosto = (pct) => `<span class="pill ${pct > META + 5 ? 'mal' : pct > META ? 'alerta' : 'ok'}">${pct.toFixed(1)} %</span>`;
  const opUnidad = (b, sel) => Object.keys(U).filter((u) => U[u].base === b).map((u) => `<option ${u === sel ? 'selected' : ''}>${u}</option>`).join('');
  const opProd = (lista, sel) => lista.map((p) => `<option value="${p.sku}" ${p.sku === sel ? 'selected' : ''}>${esc(p.nombre)}</option>`).join('');
  const avisar = (t, clase = 'exito') => { $('#flash').innerHTML = t ? `<div class="aviso ${clase}">${esc(t)}</div>` : ''; if (t) $('#flash').scrollIntoView({ block: 'nearest' }); };
  /** Tabla que en celular se apila: c = [título, clase] */
  const tabla = (c, filas, cls = '', vacio = 'Nada que mostrar.') => `<div class="tabla-scroll"><table class="tabla apilada ${cls}"><thead><tr>${c.map(([t, k]) => `<th class="${k || ''}">${t}</th>`).join('')}</tr></thead>
    <tbody>${filas.map((f) => `<tr ${f.attr || ''}>${f.map((v, i) => `<td class="${c[i][1] || ''}" data-l="${c[i][0]}">${v}</td>`).join('')}</tr>`).join('') || `<tr><td class="titulo tenue" colspan="${c.length}">${vacio}</td></tr>`}</tbody></table></div>`;

  let plato = 'HAM-CLA', filtro = { q: '', ver: 'todos' };
  const V = {};

  // ---------- 1. Recetas ----------
  V.recetas = { t: 'Recetas', menu: 'admin', que: 'Cuánto cuesta cada plato, cuánto deja y para cuántos alcanza el material de hoy. Toque un plato para abrir su receta.',
    html() {
      const t = platos(), con = t.filter(conReceta), caro = con.filter((p) => costo(p) / sinIsv(p) * 100 > META);
      const filas = t.filter((p) => (filtro.ver === 'todos' || (filtro.ver === 'sin') !== conReceta(p)) && p.nombre.toLowerCase().includes(filtro.q.toLowerCase())).map((p) => {
        const nombre = `<a href="#editor" data-plato="${p.sku}"><b>${esc(p.nombre)}</b></a><small class="tenue">${p.categoria}</small>`;
        if (!conReceta(p)) return [nombre, '<span class="pill alerta">Sin receta</span>', lps(sinIsv(p)), '', '', ''];
        const c = costo(p), s = sinIsv(p), a = alcanza(p.receta);
        return [nombre, lps(c), lps(s), pillCosto(c / s * 100), lps(s - c), `<span><b>${a.n}</b><small class="tenue">por ${esc(a.por.toLowerCase())}</small></span>`];
      });
      return `<h1>Recetas</h1>
      <div class="kpis tres"><div class="kpi"><span>Platos con receta</span><b>${con.length} de ${t.length}</b></div>
        <div class="kpi"><span>Cuestan más de ${META} %</span><b class="${caro.length ? 'mal-txt' : ''}">${caro.length}</b></div>
        <div class="kpi"><span>Alcanzan para menos de 20</span><b>${con.filter((p) => alcanza(p.receta).n < 20).length}</b></div></div>
      <div class="fila buscar"><input type="search" id="q" placeholder="Buscar plato" aria-label="Buscar plato" value="${esc(filtro.q)}">
        <select id="ver" aria-label="Mostrar" style="width:auto"><option value="todos">Todos</option><option value="con">Con receta</option><option value="sin">Sin receta</option></select></div>
      ${tabla([['Plato', 'titulo'], ['Costo', 'num'], ['Precio sin ISV', 'num'], ['Costo %', 'num'], ['Queda', 'num'], ['Alcanza para', 'num']], filas, '', 'Ningún plato coincide.')}
      <p class="tenue chico">Agua y cerveza no aparecen: se venden como se compran y bajan ellas mismas.</p>
      <section class="tarjeta"><h2>Preparaciones</h2>${tabla([['Preparación', 'titulo'], ['Sale por tanda', 'num'], ['Costo', 'num'], ['Hay', 'num']],
        D.productos.filter((p) => p.rinde).map((p) => [`<a href="#editor" data-plato="${p.sku}"><b>${esc(p.nombre)}</b></a>`, p.rinde.join(' '), `${lps(costoBase(p.sku) * U[p.ver].factor)} / ${p.ver}`, `${num(p.hay)} ${p.ver}`]))}</section>`;
    },
    listo(r) {
      $('#ver', r).value = filtro.ver;
      $('#ver', r).onchange = (e) => { filtro.ver = e.target.value; pintar(); };
      $('#q', r).oninput = (e) => { filtro.q = e.target.value; pintar(); const q = $('#q'); q.focus(); q.setSelectionRange(filtro.q.length, filtro.q.length); };
    } };

  // ---------- 2. Editor ----------
  V.editor = { t: 'Editor de receta', menu: 'admin', que: 'Cambie una cantidad, una unidad o lo que se pierde al limpiar: el costo del plato se recalcula al momento.',
    html() {
      const p = P[plato], ings = D.productos.filter((x) => lleva(x) && x.sku !== plato);
      const filas = (p.receta || []).map(([sku, c, u, m], i) => [
        `<select data-i="${i}" data-c="0" aria-label="Ingrediente">${opProd(ings, sku)}</select>`,
        `<input class="corto" inputmode="decimal" data-i="${i}" data-c="1" value="${c}" aria-label="Cantidad">`,
        `<select data-i="${i}" data-c="2" aria-label="Unidad">${opUnidad(U[unidad(P[sku])].base, u)}</select>`,
        `<input class="corto" inputmode="decimal" data-i="${i}" data-c="3" value="${m}" aria-label="Porcentaje que se pierde">`,
        `<b data-costo="${i}"></b>`, `<button type="button" class="btn texto quitar" data-quitar="${i}" aria-label="Quitar ${esc(P[sku].nombre)}">✕</button>`]);
      return `<p class="migas"><a href="#recetas">Recetas</a> / ${esc(p.nombre)}</p>
      <div class="fila-entre"><h1>${esc(p.nombre)}</h1><select id="otro" aria-label="Cambiar de plato" style="width:auto;max-width:100%">${opProd(D.productos.filter((x) => x.rinde || (x.tipo === 'VENTA' && !lleva(x))), plato)}</select></div>
      <div class="receta-cols"><section class="tarjeta">
        ${p.rinde ? `<div class="fila"><label>Cada tanda rinde <input id="rinde" inputmode="decimal" value="${p.rinde[0]}"></label><label>Unidad <select id="rinde-u">${opUnidad(U[p.ver].base, p.rinde[1])}</select></label></div>` : ''}
        ${tabla([['Ingrediente', 'titulo'], ['Cantidad limpia', 'num'], ['Unidad', ''], ['Se pierde %', 'num'], ['Costo', 'num'], ['', 'fin']], filas, 'renglones', 'Este plato todavía no tiene receta. Agregue su primer ingrediente o copie otra receta.')}
        <div class="acciones" style="margin-top:.8rem"><button type="button" class="btn" id="agregar">+ Agregar ingrediente</button>
          <select id="copiar" aria-label="Copiar de otra receta" style="width:auto;max-width:100%"><option value="">Copiar de otra receta…</option>${opProd(platos().filter((x) => conReceta(x) && x.sku !== plato))}</select></div>
        <label style="margin-top:1rem">Notas para cocina <input maxlength="500" id="notas" placeholder="Carne a la plancha, 3 minutos por lado"></label>
        <div class="acciones"><button type="button" class="btn primario" id="guardar">Guardar receta</button><a class="btn texto" href="#recetas">Volver</a></div>
      </section><aside class="tarjeta resumen" id="resumen"></aside></div>`;
    },
    listo(r) {
      const p = P[plato]; p.receta = p.receta || [];
      const calcular = () => {
        p.receta.forEach((x, i) => { $(`[data-costo="${i}"]`, r).textContent = lps(deRenglon(x) * costoBase(x[0])); });
        const t = costoReceta(p.receta), orden = p.receta.map((x) => [P[x[0]].nombre, deRenglon(x) * costoBase(x[0])]).sort((a, b) => b[1] - a[1]);
        const a = p.receta.length ? alcanza(p.receta) : null, s = p.precio && sinIsv(p);
        $('#resumen', r).innerHTML = `<span class="tenue">${p.rinde ? 'Costo de la tanda' : 'Costo del plato'}</span><div class="grande-num">${lps(t)}</div>
          <dl>${p.rinde ? `<dt>Costo por ${U[p.ver].nombre}</dt><dd>${lps(costoBase(p.sku) * U[p.ver].factor)}</dd><dt>Hay hecha</dt><dd>${num(p.hay)} ${p.ver}</dd>`
            : `<dt>Precio de venta</dt><dd>${lps(p.precio)}</dd><dt>Precio sin ISV</dt><dd>${lps(s)}</dd><dt>Costo %</dt><dd>${p.receta.length ? pillCosto(t / s * 100) : '—'}</dd><dt>Queda por plato</dt><dd>${lps(s - t)}</dd>`}
          ${a ? `<dt>${p.rinde ? 'Tandas posibles' : 'Alcanza para'}</dt><dd>${a.n}</dd>` : ''}</dl>
          ${a ? `<p class="chico tenue">Lo primero que se acaba es ${esc(a.por.toLowerCase())}.</p><h2>En qué se va el costo</h2><ul class="reparto">${orden.map(([n, c]) => `<li><span>${esc(n)}</span><span>${lps(c)}</span><i><b style="width:${t ? c / t * 100 : 0}%"></b></i></li>`).join('')}</ul>` : ''}`;
      };
      calcular();
      r.onchange = r.oninput = (e) => {
        const { i, c } = e.target.dataset;
        if (i !== undefined) {
          if (c === '0') { p.receta[i][0] = e.target.value; p.receta[i][2] = { UNIDAD: 'u', G: 'oz', ML: 'oz fl' }[U[unidad(P[e.target.value])].base]; return pintar(); }
          p.receta[i][c] = c === '2' ? e.target.value : c === '3' ? Math.min(99, Math.max(0, val(e.target))) : Math.max(0, val(e.target));
          calcular();
        } else if (e.target.id === 'rinde' && val(e.target) > 0) { p.rinde[0] = val(e.target); calcular(); } else if (e.target.id === 'rinde-u') { p.rinde[1] = e.target.value; calcular(); }
      };
      $('#otro', r).onchange = (e) => { e.stopPropagation(); plato = e.target.value; pintar(); };
      $('#copiar', r).onchange = (e) => { e.stopPropagation(); if (e.target.value) { p.receta = P[e.target.value].receta.map((x) => [...x]); pintar(); } };
      $('#agregar', r).onclick = () => { const l = D.productos.find((x) => lleva(x) && x.sku !== plato && !p.receta.some((y) => y[0] === x.sku)); p.receta.push([l.sku, 1, { UNIDAD: 'u', G: 'oz', ML: 'oz fl' }[U[unidad(l)].base], 0]); pintar(); };
      $$('[data-quitar]', r).forEach((b) => { b.onclick = () => { p.receta.splice(+b.dataset.quitar, 1); pintar(); }; });
      $('#guardar', r).onclick = () => {
        const rep = p.receta.map((x) => x[0]).find((s, i, a) => a.indexOf(s) !== i);
        if (rep) return avisar(`${P[rep].nombre} está dos veces en la receta. Deje un solo renglón.`, 'error');
        if (p.receta.some((x) => !x[1])) return avisar('Escriba la cantidad de cada ingrediente.', 'error');
        avisar(p.receta.length ? `Receta de ${p.nombre} guardada. Desde la próxima venta bajan sus ingredientes.` : `${p.nombre} quedó sin receta: al venderlo no baja nada.`);
      };
    } };

  // ---------- 3. Ingredientes ----------
  V.ingredientes = { t: 'Ingredientes', menu: 'admin', que: 'Lo que se compra y se gasta, pero no se vende. Cada uno guarda cómo se compra (caja, saco, libra) y el sistema convierte.',
    html: () => `<h1>Ingredientes</h1><div class="columnas"><section>${tabla([['Ingrediente', 'titulo'], ['Se compra como', ''], ['Costo', 'num'], ['Mínimo', 'num']],
      D.productos.filter((p) => p.tipo === 'INGREDIENTE').map((p) => [`<b>${esc(p.nombre)}</b><small class="tenue mono">${p.sku}</small>`, esc(p.compra.map((c) => c[0]).join(', ')), `${lps(costoBase(p.sku) * U[p.ver].factor)} / ${p.ver}`, un(p.minimo, p.ver)]))}</section>
      <div><section class="tarjeta"><h2>Nuevo ingrediente</h2><form id="f-ing">
        <label>Nombre <input id="ing-nombre" required value="Tocino"></label>
        <div class="fila"><label>Se mide por <select id="ing-base"><option value="G">Peso</option><option value="ML">Líquido</option><option value="UNIDAD">Unidades</option></select></label>
          <label>Mostrar en <select id="ing-ver"></select></label><label>Mínimo <input id="ing-min" inputmode="decimal" value="5"></label></div>
        <fieldset><legend>Cómo se compra</legend><div id="pres"></div><button type="button" class="btn" id="mas-pres">+ Otra presentación</button></fieldset>
        <button class="btn primario">Guardar ingrediente</button></form></section>
      <section class="tarjeta"><h2>Cargar desde Excel</h2><p class="tenue chico">Un archivo para ingredientes y otro para recetas, con la misma pantalla de carga que usa Productos.</p>
        <pre class="ejemplo-csv">sku,nombre,mostrar_en,minimo,presentacion,trae,unidad
ING-CAR,Carne molida,lb,10,Caja 24 lb,24,lb</pre>
        <pre class="ejemplo-csv">plato,ingrediente,cantidad,unidad,se_pierde
HAM-CLA,ING-CAR,4,oz,0
HAM-CLA,ING-LEC,1,oz,10</pre></section></div></div>`,
    listo(r) {
      const b = $('#ing-base', r), fila = (n = '', t = '') => { const d = document.createElement('div'); d.className = 'pres'; d.innerHTML = `<input aria-label="Nombre de la presentación" placeholder="Caja 24 lb" value="${n}"><input aria-label="Cuánto trae" inputmode="decimal" placeholder="24" value="${t}"><select aria-label="Unidad">${opUnidad(b.value, { G: 'lb', ML: 'litro', UNIDAD: 'u' }[b.value])}</select><button type="button" class="btn texto quitar" aria-label="Quitar presentación">✕</button>`; $('.quitar', d).onclick = () => d.remove(); $('#pres', r).append(d); };
      b.onchange = () => { $('#ing-ver', r).innerHTML = opUnidad(b.value, { G: 'lb', ML: 'litro', UNIDAD: 'u' }[b.value]); $$('#pres select', r).forEach((s) => { s.innerHTML = opUnidad(b.value, { G: 'lb', ML: 'litro', UNIDAD: 'u' }[b.value]); }); };
      b.onchange(); fila('Paquete 3 lb', 3);
      $('#mas-pres', r).onclick = () => fila();
      $('#f-ing', r).onsubmit = (e) => { e.preventDefault(); avisar(`${$('#ing-nombre', r).value} guardado. Cárguelo con una compra y agréguelo a sus recetas.`); };
    } };

  // ---------- 4. Producción ----------
  const tandas = [['07:40', 'Salsa de la casa', '80 oz', 140, 'Karla']];
  V.produccion = { t: 'Producción', menu: 'tienda', que: 'Cuando la cocina hace una tanda, bajan sus ingredientes y sube la preparación con su costo. Anote lo que salió de verdad.',
    html: () => `<h1>Producción</h1><div class="columnas"><section class="tarjeta"><h2>Registrar una tanda</h2>
      <div class="fila"><label>Preparación <select id="prep">${opProd(D.productos.filter((p) => p.rinde))}</select></label><label>Tandas <input id="tandas" inputmode="decimal" value="0.5"></label><label>Salieron (oz) <input id="salio" inputmode="decimal"></label></div>
      <div id="gasto"></div><button type="button" class="btn primario" id="hacer">Registrar tanda</button></section>
      <section class="tarjeta"><h2>Tandas de hoy</h2>${tabla([['Preparación', 'titulo'], ['Hora', ''], ['Salió', 'num'], ['Costo', 'num'], ['Registró', '']], tandas.map((t) => [`<b>${esc(t[1])}</b>`, t[0], t[2], lps(t[3]), t[4]]))}</section></div>`,
    listo(r) {
      const p = P[$('#prep', r).value], n = $('#tandas', r), s = $('#salio', r);
      const ver = () => {
        $('#gasto', r).innerHTML = `<h2>Se va a gastar</h2><ul class="baja">${p.receta.map((x) => { const i = P[x[0]], g = deRenglon(x) * val(n), falta = g > base(i.hay, unidad(i)) + 1e-6; return `<li><span>${esc(i.nombre)}${falta ? ` <span class="pill mal">hay ${un(i.hay, unidad(i))}</span>` : ''}</span><span>${cant(g, i)}</span></li>`; }).join('')}</ul>
          <p>Costo ${lps(costoReceta(p.receta) * val(n))} · ${val(s) > 0 ? `${lps(costoReceta(p.receta) * val(n) / val(s))} por onza` : 'escriba cuánto salió'}. Hay ${num(p.hay)} oz hechas.</p>`;
      };
      n.oninput = () => { s.value = num(val(n) * p.rinde[0]).replace(/,/g, ''); ver(); }; s.oninput = ver; n.oninput();
      $('#hacer', r).onclick = () => {
        if (!(val(n) > 0 && val(s) > 0)) return avisar('Escriba cuántas tandas hizo y cuánto salió.', 'error');
        const c = costoReceta(p.receta) * val(n), corto = [];
        p.receta.forEach((x) => { const i = P[x[0]]; i.hay = +(i.hay - deRenglon(x) * val(n) / U[unidad(i)].factor).toFixed(3); if (i.hay < 0) corto.push(i.nombre); });
        p.hay += val(s); tandas.unshift([new Date().toTimeString().slice(0, 5), p.nombre, `${num(val(s))} oz`, c, 'Karla']); pintar();
        avisar(`Tanda registrada: ahora hay ${num(p.hay)} oz de ${p.nombre}.${corto.length ? ` ${corto.join(', ')} quedó en negativo: revise el conteo o registre la compra.` : ''}`, corto.length ? '' : 'exito');
      };
    } };

  // ---------- 5. Compras ----------
  const compra = D.compra.map((c) => [...c]);
  V.compras = { t: 'Compras', menu: 'tienda', que: 'La única novedad es la columna Presentación: se escribe lo que dice la factura del proveedor y el sistema convierte a libras o unidades.',
    html() {
      const lista = D.productos.filter((p) => p.compra);
      return `<h1>Compras a proveedores</h1><section class="tarjeta"><h2>Nueva compra</h2>
      <div class="fila"><label>Proveedor <select id="c-prov"><option>Distribuidora de Carnes del Valle</option><option>Panificadora La Espiga</option></select></label><label>No. factura del proveedor <input id="c-doc" class="mono" value="000-001-01-00012345"></label></div>
      ${tabla([['Producto', 'titulo'], ['Presentación', ''], ['Cantidad', 'num'], ['Costo sin ISV (L)', 'num'], ['Imp.', ''], ['Subtotal', 'num'], ['', 'fin']], compra.map(([sku, pr, n, c, t], i) => [
        `<select data-i="${i}" data-c="0" aria-label="Producto">${opProd(lista, sku)}</select><small class="ok-txt" data-entra="${i}"></small>`,
        `<select data-i="${i}" data-c="1" aria-label="Presentación">${P[sku].compra.map((x, k) => `<option value="${k}" ${k === pr ? 'selected' : ''}>${esc(x[0])}</option>`).join('')}</select>`,
        `<input class="corto" inputmode="decimal" data-i="${i}" data-c="2" value="${n}" aria-label="Cantidad">`, `<input class="corto" inputmode="decimal" data-i="${i}" data-c="3" value="${c}" aria-label="Costo">`,
        `<select data-i="${i}" data-c="4" aria-label="Impuesto">${['G15', 'G18', 'EXE'].map((x) => `<option ${x === t ? 'selected' : ''}>${x}</option>`).join('')}</select>`, `<span data-sub="${i}"></span>`,
        `<button type="button" class="btn texto quitar" data-quitar="${i}" aria-label="Quitar línea">✕</button>`]), 'lineas-compra renglones')}
      <button type="button" class="btn" id="c-mas" style="margin-top:.8rem">+ Agregar producto</button><dl class="totales angosto" id="c-tot"></dl>
      <div class="fila"><button type="button" class="btn">Guardar borrador</button><button type="button" class="btn primario" id="c-ok">Guardar y recibir mercadería</button></div></section>`;
    },
    listo(r) {
      const calc = () => {
        let sub = 0, isv = 0;
        compra.forEach(([sku, pr, n, c, t], i) => {
          const p = P[sku], [, trae, u] = p.compra[pr], b = base(trae, u) * n; sub += n * c; isv += n * c * { G15: .15, G18: .18, EXE: 0 }[t];
          $(`[data-sub="${i}"]`, r).textContent = lps(n * c);
          $(`[data-entra="${i}"]`, r).textContent = b ? `Entran ${cant(b, p)} a ${lps(n * c / (b / U[unidad(p)].factor))} / ${unidad(p)}` : 'Escriba la cantidad';
        });
        $('#c-tot', r).innerHTML = `<dt>Subtotal</dt><dd>${lps(sub)}</dd><dt>ISV</dt><dd>${lps(isv)}</dd><dt class="total">Total factura</dt><dd class="total">${lps(sub + isv)}</dd>`;
      };
      calc();
      r.oninput = r.onchange = (e) => {
        const { i, c } = e.target.dataset; if (i === undefined) return;
        if (c === '0') { const x = P[e.target.value]; compra[i] = [x.sku, 0, 1, x.compra[0][3], 'G15']; return pintar(); }
        if (c === '1') { compra[i][1] = +e.target.value; compra[i][3] = P[compra[i][0]].compra[compra[i][1]][3]; return pintar(); }
        compra[i][c] = c === '4' ? e.target.value : val(e.target); calc();
      };
      $('#c-mas', r).onclick = () => { compra.push(['ING-PAP', 0, 1, 1000, 'G15']); pintar(); };
      $$('[data-quitar]', r).forEach((b) => { b.onclick = () => { compra.splice(+b.dataset.quitar, 1); pintar(); }; });
      $('#c-ok', r).onclick = () => avisar(compra.length ? 'Compra recibida: el inventario y los costos se actualizaron.' : 'Agregue al menos un producto a la compra.', compra.length ? 'exito' : 'error');
    } };

  // ---------- 6. Mesas ----------
  const mesa = D.mesa.map((m) => [...m]); let quitando = null;
  V.mesas = { t: 'Quitar un plato de la mesa', menu: 'tienda', que: 'Al quitar un plato ya guardado, el sistema pregunta si se preparó. Si se preparó, el material sale como merma con su motivo. Toque Quitar.',
    html: () => `<div class="cuenta-barra"><div><a href="#mesas">‹ Mesas</a><h1>Mesa 3</h1><small class="tenue">Abierta 18:50 por Marvin</small></div></div>
      <section class="tarjeta" style="max-width:640px"><ul class="lineas">${mesa.map(([sku, n], i) => `<li class="linea"><div class="linea-info"><b>${n} × ${esc(P[sku].nombre)}</b><small class="tenue">${lps(P[sku].precio)} c/u</small></div><button type="button" class="btn texto quitar" data-q="${i}" style="justify-self:start">Quitar…</button><span class="linea-total">${lps(n * P[sku].precio)}</span></li>`).join('') || '<li class="vacio tenue">La cuenta quedó vacía y la mesa, libre.</li>'}</ul>
      <dl class="totales"><dt class="total">Total</dt><dd class="total">${lps(mesa.reduce((t, [s, n]) => t + n * P[s].precio, 0))}</dd></dl></section>
      <dialog class="dialogo" id="dlg"><form class="dialogo-cuerpo" id="f-q"><h2 id="q-t"></h2><label id="q-cb">¿Cuántos? <input id="q-n" type="number" min="1" value="1"></label>
        <div class="al-vender" role="radiogroup" aria-label="¿Ya se preparó o se sirvió?"><b>¿Ya se preparó o se sirvió?</b>
          <label><input type="radio" name="prep" value="0" required> <b>No</b><small>No baja nada del inventario</small></label><label><input type="radio" name="prep" value="1"> <b>Sí, sale como merma</b><small id="q-mat"></small></label></div>
        <label>Motivo <input id="q-m" required maxlength="150" placeholder="El cliente cambió de plato"></label><div class="acciones"><button type="button" class="btn texto" id="q-no">Volver</button><button class="btn primario">Quitar</button></div></form></dialog>`,
    listo(r) {
      const d = $('#dlg', r), n = $('#q-n', r);
      const mat = () => { const k = consumo([[mesa[quitando][0], +n.value || 1]]); $('#q-mat', r).textContent = `Bajan ${k.map(({ p, b }) => `${enReceta(b, p)} de ${p.nombre.toLowerCase()}`).join(', ')}. Costo ${lps(k.reduce((t, { p, b }) => t + b * costoBase(p.sku), 0))}.`; };
      $$('[data-q]', r).forEach((b) => { b.onclick = () => { quitando = +b.dataset.q; const [sku, c] = mesa[quitando]; $('#q-t', r).textContent = `Quitar ${P[sku].nombre}`; n.max = c; n.value = 1; $('#q-cb', r).hidden = c === 1; mat(); d.showModal(); }; });
      n.oninput = mat; $('#q-no', r).onclick = () => d.close();
      $('#f-q', r).onsubmit = (e) => {
        e.preventDefault(); const [sku, c] = mesa[quitando], k = Math.min(c, +n.value || 1), si = $('[name=prep]:checked', r).value === '1', costoQ = consumo([[sku, k]]).reduce((t, { p, b }) => t + b * costoBase(p.sku), 0);
        d.close(); if (k === c) mesa.splice(quitando, 1); else mesa[quitando][1] -= k; pintar();
        avisar(si ? `${k} × ${P[sku].nombre} quitado. Salió como merma por ${lps(costoQ)}.` : `${k} × ${P[sku].nombre} quitado. El inventario no cambió.`);
      };
    } };

  // ---------- 7. Conteo ----------
  const contado = { ...D.conteo };
  V.conteo = { t: 'Conteo físico', menu: 'tienda', que: 'Quien cuenta escribe lo que ve, sin que el sistema le diga cuánto debería haber. La diferencia aparece después, en cantidad y en lempiras.',
    html: () => `<h1>Conteo físico · Power Morazán</h1><div class="kpis tres" id="k-c"></div><section>${tabla([['Artículo', 'titulo'], ['Contado', 'num'], ['Según el sistema', 'num'], ['Diferencia', 'num'], ['En lempiras', 'num']],
      D.productos.filter(lleva).map((p) => [`<b>${esc(p.nombre)}</b>`, `<span class="fila" style="gap:.4rem;flex-wrap:nowrap;justify-content:flex-end;align-items:center"><input class="corto" inputmode="decimal" data-s="${p.sku}" value="${contado[p.sku] ?? ''}" aria-label="Contado de ${esc(p.nombre)}"><span style="width:3.2rem;text-align:left">${unidad(p)}</span></span>`, `<span data-sis="${p.sku}"></span>`, `<span data-dif="${p.sku}"></span>`, `<span data-val="${p.sku}"></span>`]))}</section>
      <div class="acciones" style="margin-top:1rem"><button type="button" class="btn primario" id="cerrar">Cerrar conteo y ajustar</button></div>`,
    listo(r) {
      const calc = () => {
        let falta = 0, sobra = 0, n = 0; const t = D.productos.filter(lleva);
        t.forEach((p) => {
          const c = contado[p.sku], hay = c !== undefined && c !== '', d = hay ? c - p.hay : 0, l = d * costoBase(p.sku) * U[unidad(p)].factor;
          if (hay) n++; if (l < 0) falta += l; else sobra += l;
          const cl = (e, x) => { e.textContent = x; e.className = d < 0 ? 'mal-txt' : d > 0 ? 'ok-txt' : ''; };
          $(`[data-sis="${p.sku}"]`, r).textContent = hay ? un(p.hay, unidad(p)) : '';
          cl($(`[data-dif="${p.sku}"]`, r), hay ? (d ? `${d > 0 ? '+' : '−'}${num(Math.abs(d))} ${unidad(p)}` : 'Cuadra') : ''); cl($(`[data-val="${p.sku}"]`, r), hay && d ? lps(l) : '');
        });
        $('#k-c', r).innerHTML = `<div class="kpi"><span>Contados</span><b>${n} de ${t.length}</b></div><div class="kpi"><span>Faltante</span><b class="${falta < 0 ? 'mal-txt' : ''}">${lps(falta)}</b></div><div class="kpi"><span>Sobrante</span><b>${lps(sobra)}</b></div>`;
        return [n, falta];
      };
      calc();
      r.oninput = (e) => { const s = e.target.dataset.s; if (s) { contado[s] = e.target.value.trim() === '' ? '' : val(e.target); calc(); } };
      $('#cerrar', r).onclick = () => { const [n, f] = calc(); avisar(n ? `Conteo cerrado: ${n} artículos ajustados, faltante de ${lps(f)}. Lo que no contó quedó igual.` : 'Cuente al menos un artículo.', n ? 'exito' : 'error'); };
    } };

  // ---------- 8. Producto ----------
  V.producto = { t: 'Producto: qué baja al vender', menu: 'admin', que: 'La casilla "Controla inventario" se cambia por una pregunta. Elija una opción y vea qué pasaría con las 200 hamburguesas que hoy tiene el inventario.',
    html: () => `<h1>Productos</h1><section class="tarjeta" style="max-width:640px"><h2>Editar producto</h2>
      <div class="fila"><label>SKU <input class="mono" id="p-sku" value="HAM-CLA"></label><label>Precio de venta (L, con ISV) <input id="p-precio" inputmode="decimal" value="120.00"></label></div><label>Nombre <input id="p-nombre" value="Hamburguesa Clásica"></label>
      <div class="al-vender" role="radiogroup" aria-label="Al vender"><b>Al vender</b>
        <label><input type="radio" name="av" value="P"> <b>Baja este producto</b><small>Lo que se vende como se compra: cerveza, agua</small></label>
        <label><input type="radio" name="av" value="R" checked> <b>Baja su receta</b><small>Lo que se prepara: hamburguesa, alitas, papas</small></label>
        <label><input type="radio" name="av" value="N"> <b>No baja nada</b><small>Cargos sin material: servicio a domicilio</small></label></div>
      <p class="aviso" id="p-av" style="margin-top:1rem"></p><div class="acciones"><button type="button" class="btn primario" id="p-ok"></button><a class="btn texto" href="#recetas">Cancelar</a></div></section>`,
    listo(r) {
      const txt = { P: ['Sigue como hoy: hay 200 en existencia y cada venta resta una hamburguesa. Si tiene receta, se conserva guardada pero no se usa.', 'Guardar producto'],
        R: ['Hay 200 en existencia. Al guardar pasan a 0 con el ajuste "Pasa a receta". La hamburguesa sale de Inventario y de Compras, y cada venta baja pan, carne, queso y lo demás.', 'Guardar y armar receta'],
        N: ['Hay 200 en existencia. Al guardar pasan a 0 con un ajuste, y vender no moverá el inventario.', 'Guardar producto'] };
      const ver = () => { const t = txt[$('[name=av]:checked', r).value]; $('#p-av', r).textContent = t[0]; $('#p-ok', r).textContent = t[1]; };
      ver(); r.onchange = ver;
      $('#p-ok', r).onclick = () => { if ($('[name=av]:checked', r).value === 'R') { plato = 'HAM-CLA'; location.hash = 'editor'; } else avisar('Producto "Hamburguesa Clásica" guardado.'); };
    } };

  // ---------- 9. Combo ----------
  const eleg = D.combo.grupos.map((g) => g.opciones[0][0]);
  V.combo = { t: 'Combo de 6 alitas', menu: 'admin', que: 'El combo no lleva receta: suma la de cada parte. Cambie las papas o la bebida y vea cómo cambian el costo y lo que baja del inventario.',
    html() {
      const C = D.combo, rec = C.grupos.reduce((t, g, i) => t + g.opciones.find((o) => o[0] === eleg[i])[1], 0), c = eleg.reduce((t, s) => t + (costo(P[s]) || 0), 0), s = (C.precio + rec) / 1.15, sin = eleg.filter((x) => costo(P[x]) === null);
      return `<h1>Combos</h1><div class="columnas"><section class="tarjeta"><div class="fila-entre"><h3>${C.nombre}<span class="precio">${lps(C.precio)}</span></h3><button type="button" class="btn texto" data-aviso="Abre este mismo combo para cambiar precio, grupos y opciones. Hoy un combo solo se crea o se desactiva.">Editar<span class="nuevo">nuevo</span></button></div>
        ${C.grupos.map((g, i) => `<fieldset class="grupo"><legend>${g.nombre} <small>${g.opciones.length > 1 ? 'elige 1' : 'fijo'}</small></legend>${g.opciones.map(([x, ex]) => `<label class="opcion"><input type="radio" name="g${i}" value="${x}" ${x === eleg[i] ? 'checked' : ''}> <span style="flex:1">${esc(P[x].nombre)}</span><small class="tenue">${ex ? `+ ${lps(ex)} · ` : ''}${costo(P[x]) === null ? 'sin receta' : `cuesta ${lps(costo(P[x]))}`}</small></label>`).join('')}</fieldset>`).join('')}</section>
      <section class="tarjeta resumen"><span class="tenue">Costo del combo</span><div class="grande-num">${lps(c)}</div><dl><dt>Precio con esta elección</dt><dd>${lps(C.precio + rec)}</dd><dt>Precio sin ISV</dt><dd>${lps(s)}</dd><dt>Costo %</dt><dd>${pillCosto(c / s * 100)}</dd><dt>Queda</dt><dd>${lps(s - c)}</dd></dl>
        ${sin.length ? `<p class="aviso">${esc(P[sin[0]].nombre)} no tiene receta: este costo está incompleto.</p>` : ''}
        <h2>Al cobrarlo baja</h2><ul class="baja">${consumo(eleg.map((x) => [x, 1])).map(({ p, b }) => `<li><span>${esc(p.nombre)}</span><span>${enReceta(b, p)}</span></li>`).join('')}</ul></section></div>`;
    },
    listo(r) { r.onchange = (e) => { const m = /^g(\d)$/.exec(e.target.name); if (m) { eleg[m[1]] = e.target.value; pintar(); $(`[name=g${m[1]}]:checked`).focus(); } }; } };

  // ---------- 10. Tablero ----------
  V.tablero = { t: 'Tablero de costos', menu: 'admin', que: 'Responde tres preguntas del mes: qué parte de la venta se va en material, qué platos dejan menos y cuánto se perdió.',
    html() {
      const f = Object.entries(D.vendidos).map(([s, n]) => ({ p: P[s], n })).filter((x) => conReceta(x.p)).map((x) => ({ ...x, v: x.n * sinIsv(x.p), c: x.n * costo(x.p) })), v = f.reduce((t, x) => t + x.v, 0), c = f.reduce((t, x) => t + x.c, 0), sin = Object.entries(D.vendidos).filter(([s]) => !conReceta(P[s]));
      const mer = D.mermas.map(([s, n, u, m]) => [s, n, u, m, consumo([[s, lleva(P[s]) ? base(n, u) / U[unidad(P[s])].factor : n]]).reduce((t, { p, b }) => t + b * costoBase(p.sku), 0)]);
      const fal = Object.entries(D.conteo).map(([s, n]) => [s, n - P[s].hay, (n - P[s].hay) * costoBase(s) * U[unidad(P[s])].factor]).filter((x) => x[2] < -.005).sort((a, b) => a[2] - b[2]);
      const mt = mer.reduce((t, x) => t + x[4], 0), ft = fal.reduce((t, x) => t + x[2], 0);
      const barras = f.map((x) => [x.p, x.c / x.v * 100, x.v - x.c]).sort((a, b) => b[1] - a[1]), max = Math.max(50, ...barras.map((b) => b[1]));
      return `<h1>Costo de la comida · diciembre</h1><div class="kpis ocho"><div class="kpi"><span>Costo del material</span><b>${(c / v * 100).toFixed(1)} %</b><small class="tenue">meta ${META} %</small></div><div class="kpi"><span>Venta sin ISV, platos con receta</span><b>${lps(v)}</b></div><div class="kpi"><span>Merma</span><b class="mal-txt">${lps(mt)}</b></div><div class="kpi"><span>Faltante en el conteo</span><b class="mal-txt">${lps(ft)}</b></div></div>
      ${sin.length ? `<div class="aviso">${sin.map(([s, n]) => `${esc(P[s].nombre)} (${n} vendidos)`).join(' y ')} no tienen receta y no entran en este costo. <a href="#recetas">Completar recetas</a></div>` : ''}
      <div class="columnas"><section class="tarjeta"><h2>Qué parte del precio se va en material</h2><ul class="reparto">${barras.map(([p, x, q]) => `<li><span>${esc(p.nombre)}</span><span><b class="${x > META ? 'mal-txt' : ''}">${x.toFixed(1)} %</b> · dejó ${lps(q)}</span><i><b style="width:${x / max * 100}%"></b><u style="left:${META / max * 100}%"></u></i></li>`).join('')}</ul><p class="chico tenue">La línea marca la meta de ${META} %. Se cambia en Configuración, Parámetros.</p></section>
      <div><section class="tarjeta"><h2>Merma</h2>${tabla([['Qué', 'titulo'], ['Motivo', ''], ['Costo', 'num']], mer.map(([s, n, u, m, l]) => [`<b>${num(n)} ${u === 'u' ? '×' : u} ${esc(P[s].nombre)}</b>`, esc(m), lps(l)]))}</section>
      <section class="tarjeta"><h2>Faltó en el último conteo</h2>${tabla([['Artículo', 'titulo'], ['Diferencia', 'num'], ['Costo', 'num']], fal.map(([s, d, l]) => [`<b>${esc(P[s].nombre)}</b>`, `−${num(-d)} ${unidad(P[s])}`, lps(l)]))}</section></div></div>`;
    } };

  // ---------- Diagramas ----------
  V.diagramas = { t: 'Diagramas', menu: 'admin', que: 'Cómo se mueve el material, qué tablas se agregan y qué pasa por dentro al cobrar.',
    html: () => `<h1>Diagramas del diseño</h1>${[['13-recetas-flujo', 1000, 'Cómo entra y sale el material', 'Todo pasa por la misma existencia: compras y tandas la suben; cobros, mermas y conteos la bajan o la corrigen.'],
      ['14-recetas-entidad-relacion', 1800, 'Tablas nuevas y tablas que cambian', 'Cuatro tablas nuevas. Los ingredientes son productos, así que compras, traslados y kárdex ya funcionan con ellos.'],
      ['15-recetas-cobro', 1000, 'Qué pasa al cobrar', 'Se suman los ingredientes de toda la factura y cada uno baja una sola vez, siempre en el mismo orden.'],
      ['16-recetas-retiro', 420, 'Plato quitado de la mesa', 'La respuesta a "¿Ya se preparó?" decide si el material baja como merma.']]
      .map(([f, w, t, d]) => `<figure><h2>${t}</h2><p class="tenue">${d}</p><div><img src="../diagramas/${f}.png" width="${w}" alt="${t}: ${d}"></div></figure>`).join('')}` };

  // ---------- Menú y navegación ----------
  const MENU = {
    admin: [['Tablero', 'tablero'], ['Ventas', ['Facturas', 'Turnos de caja', 'Vender', 'Mesas']], ['Catálogo', [['Productos', 'producto'], ['Recetas', 'recetas', 1], ['Combos', 'combo'], 'Promociones']], ['Abastecimiento', ['Compras', 'Inventario', ['Ingredientes', 'ingredientes', 1]]], ['Configuración', ['Parámetros', 'Usuarios y roles']]],
    tienda: [['Vender', null], ['Mesas', 'mesas'], ['Turno de caja', null], ['Facturas', null], ['Mi tienda', [['Producción', 'produccion', 1], ['Conteo físico', 'conteo', 1], ['Compras', 'compras'], 'Inventario', 'Reporte de la tienda']]],
  };
  const claves = Object.keys(V);
  const actual = () => (V[location.hash.slice(1)] ? location.hash.slice(1) : 'recetas');
  const enlace = (h, sub) => { const [t, d, n] = Array.isArray(h) ? h : [h, null]; const x = esc(t) + (n ? '<span class="nuevo">nuevo</span>' : ''); return `<a href="${d ? '#' + d : '#'}" ${d ? '' : `data-aviso="${esc(t)} ya existe y no cambia con este diseño."`} class="${d === actual() || (d === 'recetas' && actual() === 'editor') ? 'activo' : ''}">${sub ? `<b>${x}</b>` : x}</a>`; };
  function pintar() {
    const k = actual(), v = V[k], viejo = $('#vista'), r = viejo.cloneNode(false); // nodo nuevo: sin los eventos de la pantalla anterior
    r.innerHTML = v.html(); viejo.replaceWith(r); avisar('');
    document.body.className = 'menu-' + v.menu; $('#contexto').textContent = v.menu === 'admin' ? 'Administración' : 'Power Morazán';
    $('#nav').innerHTML = MENU[v.menu].map(([t, h]) => (Array.isArray(h) ? `<details class="grupo ${h.some((x) => x[1] === k || (x[1] === 'recetas' && k === 'editor')) ? 'activo' : ''}"><summary>${t}</summary><div class="submenu">${h.map((x) => enlace(x, 1)).join('')}</div></details>` : enlace([t, h]))).join('');
    $('#ir').value = k; $('#que').textContent = v.que;
    if (v.listo) v.listo(r);
  }
  $('#ir').innerHTML = claves.map((k, i) => `<option value="${k}">${i < 10 ? `${i + 1}. ` : ''}${V[k].t}</option>`).join('');
  const mover = (d) => { location.hash = claves[(claves.indexOf(actual()) + d + claves.length) % claves.length]; };
  $('#ir').onchange = (e) => { location.hash = e.target.value; };
  $('#ant').onclick = () => mover(-1); $('#sig').onclick = () => mover(1);
  $('#menu-btn').onclick = () => document.body.classList.toggle('menu-abierto');
  document.addEventListener('click', (e) => {
    const a = e.target.closest('[data-aviso]'); if (a) { e.preventDefault(); avisar(a.dataset.aviso, ''); }
    const p = e.target.closest('[data-plato]'); if (p) plato = p.dataset.plato;
    $$('.nav details[open]').forEach((d) => { if (!d.contains(e.target)) d.open = false; });
  });
  addEventListener('hashchange', () => { pintar(); scrollTo(0, 0); });
  pintar();
}
