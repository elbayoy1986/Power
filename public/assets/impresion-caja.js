/* Power POS · Impresora de la caja para las comandas de estaciones sin impresora propia.
   En el equipo de caja se activa "Imprimir comandas aquí" (queda guardado en ese equipo) y desde cualquier
   pantalla (Vender, Mesas, Turno…) imprime cada comanda nueva una sola vez, aunque haya otra caja igual.
   Si ningún equipo la tiene activa y una comanda espera más de 20 segundos, avisa en todas las cajas. */
(() => {
  const caja = document.querySelector('.impresora-caja');
  const chk = document.getElementById('imprime-comandas');
  const estado = document.getElementById('imprime-estado');
  const iframe = document.getElementById('impresora-caja');
  if (!caja || !chk || !iframe) return;
  const csrf = caja.dataset.csrf;
  const CLAVE = 'comandas-caja';
  const leer = () => { try { return localStorage.getItem(CLAVE) === '1'; } catch { return false; } };
  const guardar = (v) => { try { localStorage.setItem(CLAVE, v ? '1' : '0'); } catch { /* sin almacenamiento */ } };
  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

  async function api(accion, cuerpo) {
    const r = await fetch('api.php?a=' + accion, cuerpo === undefined ? {} : {
      method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf }, body: JSON.stringify(cuerpo),
    });
    const data = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(data.error || 'Sin conexión');
    return data;
  }

  // ---------- Cola de impresión: una comanda a la vez en el iframe oculto ----------
  const cola = [];
  let imprimiendo = false;
  function imprimir(id) { cola.push(id); siguiente(); }
  function siguiente() {
    if (imprimiendo || !cola.length) return;
    imprimiendo = true;
    iframe.onload = () => {
      try { iframe.contentWindow.focus(); iframe.contentWindow.print(); } catch { /* bloqueado por el navegador */ }
      setTimeout(() => { imprimiendo = false; siguiente(); }, 1000);
    };
    iframe.src = 'index.php?p=comanda&id=' + cola.shift();
  }

  // ---------- Aviso cuando nadie imprime ----------
  let aviso = null;
  function mostrarAviso(atrasadas) {
    if (!atrasadas.length) { aviso?.remove(); aviso = null; return; }
    if (!aviso) {
      aviso = document.createElement('div');
      aviso.className = 'aviso-impresion';
      aviso.setAttribute('role', 'alert');
      document.body.appendChild(aviso);
      aviso.addEventListener('click', (e) => { if (e.target.closest('button')) { activar(true); revisar(); } });
    }
    const n = atrasadas.length;
    aviso.innerHTML = `<i class="bi bi-printer-fill"></i>
      <span><b>${n === 1 ? '1 comanda espera' : n + ' comandas esperan'} impresión</b>
      <small>${esc([...new Set(atrasadas.map((k) => k.estacion))].join(', '))} se imprime en la caja y ningún equipo la está imprimiendo
      (${esc(atrasadas.slice(0, 3).map((k) => k.referencia).join(' · '))}).</small></span>
      <button class="btn primario" type="button"><i class="bi bi-printer"></i> Imprimir en este equipo</button>`;
  }

  // ---------- Revisión periódica ----------
  let revisando = false;
  async function revisar() {
    if (revisando) return;
    revisando = true;
    try {
      const { pendientes } = await api('comandas_caja');
      if (chk.checked) {
        mostrarAviso([]);
        for (const k of pendientes) {
          if ((await api('reclamar_impresion', { comanda_id: k.id })).imprimir) imprimir(k.id);
        }
        estado.textContent = 'activo · revisado ' + new Date().toLocaleTimeString('es-HN', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
      } else {
        mostrarAviso(pendientes.filter((k) => k.segundos >= 20));
      }
    } catch {
      if (chk.checked) estado.textContent = 'sin conexión, reintentando…';
    } finally {
      revisando = false;
    }
  }

  function activar(v) {
    chk.checked = v;
    guardar(v);
    caja.classList.toggle('activa', v);
    estado.textContent = v ? 'activo' : 'apagado';
  }

  chk.addEventListener('change', () => { activar(chk.checked); revisar(); });
  activar(leer());
  window.PowerImpresionCaja = { revisar }; // las pantallas de venta lo llaman al enviar para no esperar la siguiente vuelta
  revisar();
  setInterval(revisar, 5000);
})();
