// Power POS · avisos al personal en cualquier pantalla: pedidos del QR, mesas que llaman o piden la cuenta,
// platos listos para servir y pedidos de mostrador listos. Suenan y vibran hasta que alguien los atiende.
// Con las notificaciones activadas, también llegan al teléfono con la pantalla apagada (sw.js).
(() => {
  const csrf = document.querySelector('meta[name="csrf"]')?.content || '';
  const pila = document.getElementById('avisos-pila');
  const control = document.getElementById('notificaciones');
  const campanas = document.querySelectorAll('[data-campana]');
  if (!pila) return;

  const ICONOS = { PEDIDO: 'bi-phone-vibrate', MESERO: 'bi-hand-index-thumb', CUENTA: 'bi-receipt', LISTO: 'bi-bell-fill', MOSTRADOR: 'bi-bag-check-fill' };
  const URGENTES = ['PEDIDO', 'MESERO', 'CUENTA'];
  const conocidos = new Set(JSON.parse(sessionStorage.getItem('avisos-conocidos') || '[]'));
  let primeraVez = !sessionStorage.getItem('avisos-conocidos');
  let ultimoRecordatorio = Date.now();
  let avisos = [];
  let firma = '';
  let recienLlegados = new Set();
  // En una mesa libre, su pedido del QR ya se ve arriba en su propio panel: no se repite en la pila.
  // (En una mesa ocupada el panel va dentro del pedido, plegado en el teléfono: ahí la pila sí avisa.)
  const mesaAbierta = +(document.querySelector('#solicitudes-qr[data-libre="1"]')?.dataset.mesa || 0);
  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const hace = (s) => (s < 60 ? 'ahora' : s < 3600 ? `hace ${Math.floor(s / 60)} min` : `hace ${Math.floor(s / 3600)} h`);

  async function api(accion, datos) {
    const r = await fetch('api.php?a=' + accion, datos === undefined ? { cache: 'no-store' } : {
      method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf }, body: JSON.stringify(datos),
    });
    const j = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(j.error || 'No se pudo completar.');
    return j;
  }

  // ---------- Sonido y vibración (el navegador los permite después del primer toque en la pantalla) ----------
  let audio = null;
  const desbloquear = () => { try { audio = audio || new (window.AudioContext || window.webkitAudioContext)(); audio.resume(); } catch { /* sin audio */ } };
  document.addEventListener('pointerdown', desbloquear, { once: true });
  function sonar(urgente) {
    try {
      if (audio && audio.state === 'running') {
        const notas = urgente ? [880, 1175, 880, 1175] : [988, 1319];
        notas.forEach((f, i) => {
          const o = audio.createOscillator(); const g = audio.createGain();
          o.type = 'sine'; o.frequency.value = f; o.connect(g); g.connect(audio.destination);
          const t = audio.currentTime + i * 0.18;
          g.gain.setValueAtTime(0.0001, t); g.gain.exponentialRampToValueAtTime(0.35, t + 0.02); g.gain.exponentialRampToValueAtTime(0.0001, t + 0.16);
          o.start(t); o.stop(t + 0.17);
        });
      }
    } catch { /* sin audio */ }
    navigator.vibrate?.(urgente ? [300, 120, 300, 120, 300] : [200, 100, 200]);
  }

  // ---------- Pila de avisos ----------
  function acciones(a) {
    const ver = a.url ? `<a class="btn ${a.tipo === 'PEDIDO' ? 'primario' : 'texto'}" href="${esc(a.url)}">${a.tipo === 'PEDIDO' ? 'Ver y confirmar' : 'Ver mesa'}</a>` : '';
    if (a.tipo === 'MESERO') return `<button class="btn primario" data-atender="${a.id}">Voy</button>${ver}`;
    if (a.tipo === 'CUENTA') return `${ver}<button class="btn texto" data-atender="${a.id}">Ya la llevé</button>`;
    if (a.tipo === 'LISTO' || a.tipo === 'MOSTRADOR') return `<button class="btn primario" data-entregar="${a.id}">Entregado</button>${ver}`;
    return ver;
  }

  function pintar() {
    const minimizada = sessionStorage.getItem('avisos-min') === '1';
    const visibles = avisos.filter((a) => a.mesa_id !== mesaAbierta || !mesaAbierta);
    // Solo se vuelve a dibujar si algo cambió (si no, las tarjetas parpadearían en cada revisión)
    const nueva = JSON.stringify([minimizada, visibles.map((a) => [a.clave, Math.floor(a.segundos / 60)])]);
    campanas.forEach((c) => { c.dataset.cuenta = avisos.length || ''; c.classList.toggle('con-avisos', avisos.length > 0); });
    document.title = document.title.replace(/^\(\d+\) /, '');
    if (avisos.length) document.title = `(${avisos.length}) ${document.title}`;
    if (nueva === firma) return;
    firma = nueva;
    pila.hidden = !visibles.length;
    pila.classList.toggle('min', minimizada);
    if (!visibles.length) { pila.innerHTML = ''; return; }
    pila.innerHTML = `
      <button class="avisos-cab" data-minimizar aria-expanded="${!minimizada}">
        <i class="bi bi-bell-fill"></i> <b>${visibles.length === 1 ? '1 aviso' : visibles.length + ' avisos'}</b>
        <i class="bi ${minimizada ? 'bi-chevron-down' : 'bi-chevron-up'}"></i>
      </button>
      <div class="avisos-lista">${visibles.map((a) => `
        <div class="aviso-tarjeta tipo-${a.tipo}${recienLlegados.has(a.clave) ? ' nuevo' : ''}" data-clave="${a.clave}">
          <i class="bi ${ICONOS[a.tipo] || 'bi-bell'} aviso-icono" aria-hidden="true"></i>
          <div class="aviso-texto"><b>${esc(a.titulo)}</b><small>${esc(a.texto)} · ${hace(a.segundos)}</small></div>
          <div class="aviso-acciones">${acciones(a)}</div>
        </div>`).join('')}
      </div>`;
  }

  pila.addEventListener('click', async (e) => {
    if (e.target.closest('[data-minimizar]')) {
      sessionStorage.setItem('avisos-min', sessionStorage.getItem('avisos-min') === '1' ? '0' : '1');
      return pintar();
    }
    const b = e.target.closest('[data-atender],[data-entregar]');
    if (!b) return;
    b.disabled = true;
    try {
      if (b.dataset.atender) await api('solicitud_atender', { id: +b.dataset.atender });
      else await api('entregar', { comanda_id: +b.dataset.entregar });
      await revisar();
      window.PowerAvisos?.alCambiar?.();
    } catch (err) { alert(err.message); b.disabled = false; }
  });

  async function revisar() {
    let datos;
    try { datos = await api('avisos'); } catch { return; }
    avisos = datos.avisos || [];
    const nuevos = avisos.filter((a) => !conocidos.has(a.clave));
    recienLlegados = new Set(nuevos.map((a) => a.clave));
    avisos.forEach((a) => conocidos.add(a.clave));
    sessionStorage.setItem('avisos-conocidos', JSON.stringify([...conocidos].slice(-200)));
    if (nuevos.length && !primeraVez) {
      sessionStorage.setItem('avisos-min', '0');
      sonar(nuevos.some((a) => URGENTES.includes(a.tipo)));
      ultimoRecordatorio = Date.now();
      // Pantalla en segundo plano y sin avisos al teléfono: notificación del sistema desde la página
      if (document.hidden && localStorage.getItem('push-activo') !== '1' && window.Notification?.permission === 'granted') {
        const reg = await navigator.serviceWorker?.getRegistration().catch(() => null);
        nuevos.slice(0, 3).forEach((a) => {
          const op = { body: a.texto, tag: a.clave, icon: 'assets/icono-192.png', data: { url: a.url || 'index.php' } };
          reg ? reg.showNotification(a.titulo, op) : new Notification(a.titulo, op);
        });
      }
      window.PowerAvisos?.alCambiar?.(); // el salón o la mesa abierta se actualizan de una vez
    } else if (avisos.some((a) => URGENTES.includes(a.tipo) && a.segundos > 45) && Date.now() - ultimoRecordatorio > 30000) {
      // Recordatorio: mientras una mesa espera, vuelve a sonar cada 30 segundos
      sonar(true);
      ultimoRecordatorio = Date.now();
    }
    primeraVez = false;
    pintar();
  }

  // ---------- Notificaciones en este equipo (pantalla apagada) ----------
  const soportaPush = 'serviceWorker' in navigator && 'PushManager' in window && window.isSecureContext && 'Notification' in window;
  const b64 = (t) => { const s = atob((t + '='.repeat((4 - (t.length % 4)) % 4)).replace(/-/g, '+').replace(/_/g, '/')); return Uint8Array.from(s, (c) => c.charCodeAt(0)); };

  async function registrar() {
    const reg = await navigator.serviceWorker.register('sw.js');
    await navigator.serviceWorker.ready;
    return reg;
  }
  async function enviarSuscripcion(reg, sub) {
    const { clave } = await api('push_suscribir', { suscripcion: sub.toJSON() });
    (reg.active || (await navigator.serviceWorker.ready).active)?.postMessage({ tipo: 'clave', clave });
    localStorage.setItem('push-activo', '1');
  }
  async function activar() {
    if (!soportaPush) {
      alert(window.isSecureContext
        ? 'Este navegador no permite notificaciones. En iPhone: Compartir → "Agregar a inicio", abra Power POS desde ese ícono y actívelas ahí.'
        : 'Las notificaciones necesitan que el sitio abra con https:// (candado). Pida que activen el SSL.');
      return;
    }
    desbloquear();
    const permiso = await Notification.requestPermission();
    if (permiso !== 'granted') {
      alert('Las notificaciones quedaron bloqueadas. Actívelas en los ajustes del navegador para este sitio (ícono del candado → Notificaciones → Permitir).');
      return estado();
    }
    try {
      const reg = await registrar();
      const { clave } = await api('push_clave');
      const sub = (await reg.pushManager.getSubscription()) || await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: b64(clave) });
      await enviarSuscripcion(reg, sub);
      const r = await api('push_probar', {});
      if (!r.enviados) await reg.showNotification('Notificaciones activadas', { body: 'Así le llegarán los avisos de las mesas.', icon: 'assets/icono-192.png', tag: 'power-prueba' });
    } catch (err) {
      alert('No se pudieron activar las notificaciones: ' + err.message);
    }
    estado();
  }
  async function desactivar() {
    try {
      const reg = await navigator.serviceWorker.getRegistration();
      const sub = await reg?.pushManager.getSubscription();
      if (sub) { await api('push_quitar', { endpoint: sub.endpoint }); await sub.unsubscribe(); }
      reg?.active?.postMessage({ tipo: 'olvidar' });
    } catch { /* ya estaba apagado */ }
    localStorage.removeItem('push-activo');
    estado();
  }

  async function estado() {
    if (!control) return;
    let activo = false;
    if (soportaPush && Notification.permission === 'granted') {
      const reg = await navigator.serviceWorker.getRegistration().catch(() => null);
      const sub = await reg?.pushManager.getSubscription().catch(() => null);
      activo = !!sub;
      // Una vez por sesión se confirma al servidor quién usa este equipo (puede ser una tableta compartida)
      if (sub && !sessionStorage.getItem('push-sync')) {
        enviarSuscripcion(reg, sub).then(() => sessionStorage.setItem('push-sync', '1')).catch(() => {});
      }
    }
    if (!activo) localStorage.removeItem('push-activo');
    control.classList.toggle('activo', activo);
    control.querySelector('[data-estado]').textContent = activo ? 'Activadas en este equipo' : 'Apagadas: toque para activar';
    document.getElementById('aviso-activar')?.toggleAttribute('hidden', activo || sessionStorage.getItem('aviso-activar-cerrado') === '1');
  }

  control?.addEventListener('click', () => (control.classList.contains('activo')
    ? confirm('¿Dejar de recibir avisos en este equipo con la pantalla apagada?') && desactivar()
    : activar()));
  document.addEventListener('click', (e) => {
    if (e.target.closest('[data-activar-notificaciones]')) activar();
    if (e.target.closest('[data-cerrar-activar]')) { sessionStorage.setItem('aviso-activar-cerrado', '1'); document.getElementById('aviso-activar').hidden = true; }
  });

  window.PowerAvisos = Object.assign(window.PowerAvisos || {}, { revisar });
  estado();
  revisar();
  setInterval(revisar, 6000);
  document.addEventListener('visibilitychange', () => { if (!document.hidden) revisar(); });
})();
