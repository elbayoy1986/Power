// Power POS · pedidos y llamadas que llegan desde el QR de esta mesa: el mesero confirma (sale a cocina) o rechaza.
(() => {
  const caja = document.getElementById('solicitudes-qr');
  if (!caja) return;
  const mesaId = +caja.dataset.mesa;
  const libre = caja.dataset.libre === '1';
  const meseros = JSON.parse(caja.dataset.meseros || '[]');
  const yo = +caja.dataset.yo;
  const { api, lps, esc } = Power;
  let firma = '';

  const hace = (s) => (s < 60 ? 'ahora' : `hace ${Math.floor(s / 60)} min`);

  function tarjeta(s) {
    if (s.tipo !== 'PEDIDO') {
      return `<div class="sol sol-${s.tipo}">
        <div class="sol-cab"><b><i class="bi ${s.tipo === 'MESERO' ? 'bi-hand-index-thumb' : 'bi-receipt'}"></i>
          ${s.tipo === 'MESERO' ? 'Llaman al mesero' : 'Piden la cuenta'}</b><small>${hace(s.segundos)}</small></div>
        <div class="fila"><button class="btn primario" data-atender="${s.id}">${s.tipo === 'MESERO' ? 'Voy / atendido' : 'Ya la llevé'}</button></div>
      </div>`;
    }
    const p = s.pedido || { lineas: [], total: 0 };
    const abrir = libre ? `
      <div class="fila sol-abrir">
        <label>Personas <input type="number" min="1" max="99" class="corto" data-comensales value="${s.personas || 2}"></label>
        ${meseros.length ? `<label>Mesero <select data-mesero>${meseros.map((m) => `<option value="${m.id}" ${m.id === yo ? 'selected' : ''}>${esc(m.nombre)}</option>`).join('')}</select></label>` : ''}
      </div>` : '';
    return `<div class="sol sol-PEDIDO" data-id="${s.id}">
      <div class="sol-cab"><b><i class="bi bi-phone-vibrate"></i> Pedido desde el QR${s.nombre ? ' · ' + esc(s.nombre) : ''}</b>
        <small>${s.personas ? s.personas + ' pers. · ' : ''}${hace(s.segundos)}</small></div>
      ${p.error ? `<p class="aviso error">${esc(p.error)}</p>` : `
      <ul class="sol-lineas">${p.lineas.map((l) => `<li><span>${l.cantidad} × ${esc(l.descripcion)}</span><span>${lps(l.neto)}</span></li>`).join('')}</ul>
      ${(p.notas || []).length ? `<p class="chico"><i class="bi bi-chat-left-text"></i> ${p.notas.map(esc).join(' · ')}</p>` : ''}
      <p class="sol-total"><span>Total${p.descuento ? ' (con promociones)' : ''}</span><b>${lps(p.total)}</b></p>`}
      ${abrir}
      <div class="fila">
        ${p.error ? '' : `<button class="btn primario" data-confirmar="${s.id}"><i class="bi bi-send-fill"></i> ${libre ? 'Abrir mesa y enviar a cocina' : 'Confirmar y enviar a cocina'}</button>`}
        <button class="btn texto" data-rechazar="${s.id}">Rechazar</button>
      </div>
    </div>`;
  }

  async function cargar() {
    let lista;
    try { lista = (await api('solicitudes_mesa&mesa=' + mesaId)).solicitudes; } catch { return; }
    const nueva = JSON.stringify(lista.map((s) => [s.id, s.segundos > 59 ? Math.floor(s.segundos / 60) : 0]));
    if (nueva === firma) return;
    firma = nueva;
    caja.hidden = !lista.length;
    caja.innerHTML = lista.length ? `<h3 class="subtitulo"><i class="bi bi-qr-code"></i> Desde el QR de la mesa</h3>${lista.map(tarjeta).join('')}` : '';
  }

  caja.addEventListener('click', async (e) => {
    const b = e.target.closest('[data-confirmar],[data-rechazar],[data-atender]');
    if (!b) return;
    const tarjetaEl = b.closest('.sol');
    try {
      if (b.dataset.confirmar) {
        b.disabled = true;
        const datos = { id: +b.dataset.confirmar };
        if (libre) {
          datos.comensales = +(tarjetaEl.querySelector('[data-comensales]')?.value || 0);
          const m = tarjetaEl.querySelector('[data-mesero]');
          if (m) datos.mesero_id = +m.value;
        }
        await api('solicitud_confirmar', datos);
        location.reload(); // la mesa ya tiene la ronda en cocina
        return;
      }
      if (b.dataset.rechazar) {
        const motivo = prompt('¿Qué le decimos al cliente? (se le muestra en su teléfono)', 'El mesero pasará a su mesa a tomar el pedido.');
        if (motivo === null) return;
        await api('solicitud_rechazar', { id: +b.dataset.rechazar, motivo });
      } else {
        await api('solicitud_atender', { id: +b.dataset.atender });
      }
      firma = '';
      await cargar();
      window.PowerAvisos?.revisar();
    } catch (err) {
      alert(err.message);
      b.disabled = false;
      firma = '';
      cargar();
    }
  });

  cargar();
  setInterval(cargar, 8000);
  // avisos.js carga después: deja anotado qué hacer cuando llegue algo nuevo para esta mesa
  window.PowerAvisos = Object.assign(window.PowerAvisos || {}, { alCambiar: () => { firma = ''; cargar(); } });
})();
