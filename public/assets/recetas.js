/* Editor de receta: recalcula el costo del plato mientras se escribe. El servidor vuelve a calcular y validar todo al guardar. */
(() => {
  const R = window.RECETA, U = R.unidades;
  const A = Object.fromEntries(R.articulos.map((a) => [a.id, a]));
  const $ = (s, e = document) => e.querySelector(s);
  const esc = (t) => String(t).replace(/[&<>"']/g, (c) => `&#${c.charCodeAt(0)};`);
  const lps = (c) => (c < 0 ? '−' : '') + 'L ' + (Math.abs(c) / 100).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  const num = (v) => parseFloat(String(v).replace(/,(?=\d{1,2}$)/, '.').replace(/,/g, '')) || 0;
  const corto = (n) => n.toLocaleString('en-US', { maximumFractionDigits: Math.abs(n) < 1 ? 3 : 2 });
  const conUnidad = (n, u) => `${corto(n)} ${n === 1 ? u : U[u][3]}`;
  const habitual = { UNIDAD: 'u', G: 'oz', ML: 'oz fl' };   // en cocina se escribe en onzas
  const cuerpo = $('#renglones');
  let n = 0;

  const grupos = [['INGREDIENTE', 'Ingredientes'], ['PREPARACION', 'Preparaciones'], ['VENTA', 'Productos']]
    .map(([t, nombre]) => [nombre, R.articulos.filter((a) => a.grupo === t)]).filter(([, l]) => l.length);
  const opArticulos = (sel) => '<option value="">Elija…</option>' + grupos.map(([g, l]) => `<optgroup label="${g}">${l.map((a) => `<option value="${a.id}"${a.id === +sel ? ' selected' : ''}>${esc(a.nombre)}</option>`).join('')}</optgroup>`).join('');
  const opUnidades = (medida, sel) => Object.keys(U).filter((u) => U[u][0] === medida).map((u) => `<option${u === sel ? ' selected' : ''}>${u}</option>`).join('');
  const campo = (tr, k) => $(`[data-c=${k}]`, tr);

  function agregar(v = {}) {
    const a = A[v.ingrediente_id], i = n++, tr = document.createElement('tr');
    const nombre = (k) => `name="ingredientes[${i}][${k}]" data-c="${k}"`;
    tr.innerHTML = `<td class="titulo"><select ${nombre('ingrediente_id')} required aria-label="Ingrediente">${opArticulos(v.ingrediente_id)}</select></td>
      <td class="num" data-l="Cantidad limpia"><input class="corto" inputmode="decimal" ${nombre('cantidad')} required value="${esc(v.cantidad ?? '')}" aria-label="Cantidad limpia"></td>
      <td data-l="Unidad"><select ${nombre('unidad')} aria-label="Unidad">${a ? opUnidades(a.medida, v.unidad) : ''}</select></td>
      <td class="num" data-l="Se pierde %"><input class="corto" inputmode="decimal" ${nombre('se_pierde')} value="${esc(v.se_pierde ?? 0)}" aria-label="Porcentaje que se pierde al limpiar"></td>
      <td class="num" data-l="Costo"><b data-costo></b></td>
      <td class="fin"><button type="button" class="btn texto quitar" aria-label="Quitar ingrediente">✕</button></td>`;
    cuerpo.append(tr);
    return tr;
  }

  /** Lo que sale del inventario por cada renglón, en unidad base. */
  const sale = (tr) => num(campo(tr, 'cantidad').value) * (U[campo(tr, 'unidad').value]?.[1] || 0) / (1 - Math.min(95, Math.max(0, num(campo(tr, 'se_pierde').value))) / 100);

  function calcular() {
    const filas = [...cuerpo.children].map((tr) => ({ tr, a: A[campo(tr, 'ingrediente_id').value], b: sale(tr) })).filter((f) => f.a);
    let total = 0, sinCosto = [];
    cuerpo.querySelectorAll('[data-costo]').forEach((x) => { x.textContent = ''; });
    for (const f of filas) {
      f.costo = f.a.costo === null ? null : f.b * f.a.costo;
      if (f.costo === null) sinCosto.push(f.a.nombre); else total += f.costo;
      $('[data-costo]', f.tr).textContent = f.costo === null ? 'sin costo' : lps(f.costo);
    }
    $('#vacia').hidden = cuerpo.children.length > 0;
    const usa = filas.filter((f) => f.b > 0);
    const limite = usa.map((f) => [Math.floor(Math.max(0, f.a.hay) / f.b + 1e-6), f.a.nombre]).sort((x, y) => x[0] - y[0])[0];
    const pct = R.sinIsv ? Math.round(total / R.sinIsv * 1000) / 10 : 0;
    const color = pct > R.meta + 5 ? 'mal' : pct > R.meta ? 'alerta' : 'ok';
    const rinde = R.prep ? num($('#rinde').value) * U[$('#rinde-u').value][1] / U[R.ver][1] : 0;
    const dato = (t, v) => `<dt>${t}</dt><dd>${v}</dd>`;
    $('#resumen').innerHTML = `<span class="tenue">${R.prep ? 'Costo de la tanda' : 'Costo del plato'}</span><div class="grande-num">${lps(total)}</div>
      ${sinCosto.length ? `<p class="aviso">${esc(sinCosto.join(', '))} no ${sinCosto.length > 1 ? 'tienen' : 'tiene'} costo todavía: este total está incompleto.</p>` : ''}
      <dl>${R.prep ? dato(`Costo por ${esc(U[R.ver][2])}`, rinde ? lps(total / rinde) : '—') + dato('Hay hecha', conUnidad(R.hay / U[R.ver][1], R.ver))
        : dato('Precio de venta', lps(R.precio)) + dato('Precio sin ISV', lps(R.sinIsv)) + dato('Costo %', usa.length ? `<span class="pill ${color}">${pct.toFixed(1)} %</span>` : '—') + dato('Queda por plato', lps(R.sinIsv - total))}
      ${limite ? dato(R.prep ? 'Tandas posibles' : 'Alcanza para', limite[0].toLocaleString('en-US')) : ''}</dl>
      ${limite ? `<p class="chico tenue">Lo primero que se acaba es ${esc(limite[1].toLowerCase())}.</p>` : ''}
      ${total ? `<h2>En qué se va el costo</h2><ul class="reparto">${filas.filter((f) => f.costo).sort((x, y) => y.costo - x.costo).map((f) => `<li><span>${esc(f.a.nombre)}</span><span>${lps(f.costo)}</span><i><b style="width:${f.costo / total * 100}%"></b></i></li>`).join('')}</ul>` : ''}`;
  }

  cuerpo.addEventListener('change', (e) => {
    if (e.target.dataset.c !== 'ingrediente_id') return;
    const tr = e.target.closest('tr'), a = A[e.target.value];
    campo(tr, 'unidad').innerHTML = a ? opUnidades(a.medida, habitual[a.medida]) : '';
    // El mismo ingrediente dos veces se rechaza al guardar: mejor avisar aquí mismo
    const rep = a && [...cuerpo.children].some((x) => x !== tr && campo(x, 'ingrediente_id').value === e.target.value);
    e.target.setCustomValidity(rep ? `${a.nombre} ya está en la receta. Deje un solo renglón.` : '');
    if (rep) e.target.reportValidity();
    calcular();
  });
  cuerpo.addEventListener('click', (e) => {
    if (!e.target.closest('.quitar')) return;
    e.target.closest('tr').remove();
    cuerpo.querySelectorAll('[data-c=ingrediente_id]').forEach((s) => s.setCustomValidity(''));
    calcular();
  });
  $('#form-receta').addEventListener('input', calcular);
  $('#agregar').addEventListener('click', () => { const tr = agregar(); calcular(); campo(tr, 'ingrediente_id').focus(); });
  $('#copiar')?.addEventListener('change', (e) => {
    const r = R.copiar[e.target.value];
    if (r && (!cuerpo.children.length || confirm('¿Reemplazar los ingredientes que ya escribió por los de la otra receta?'))) {
      cuerpo.replaceChildren();
      r.forEach((x) => { if (A[x.ingrediente_id]) agregar(x); });
      calcular();
    }
    e.target.value = '';
  });
  R.renglones.forEach((x) => agregar(x));
  calcular();
})();
