// Power POS · avisos al teléfono con la pantalla apagada.
// El servidor solo manda un "toque" sin contenido; aquí se pregunta qué hay y se muestra.
const ALMACEN = 'power-avisos';

async function leer(nombre, defecto) {
  const r = await (await caches.open(ALMACEN)).match(nombre);
  return r ? r.json() : defecto;
}
async function guardar(nombre, valor) {
  await (await caches.open(ALMACEN)).put(nombre, new Response(JSON.stringify(valor)));
}

self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (e) => e.waitUntil(self.clients.claim()));

// La página le pasa la clave de este equipo al activar las notificaciones
self.addEventListener('message', (e) => {
  if (e.data?.tipo === 'clave') e.waitUntil(guardar('clave', e.data.clave));
  if (e.data?.tipo === 'olvidar') e.waitUntil(caches.delete(ALMACEN));
});

async function mostrarAvisos() {
  const clave = await leer('clave', null);
  let avisos = [];
  if (clave) {
    try {
      const r = await fetch('push.php?c=' + encodeURIComponent(clave), { cache: 'no-store' });
      avisos = (await r.json()).avisos || [];
    } catch { /* sin red: se avisa igual, sin detalle */ }
  }
  const vistos = new Set(await leer('vistos', []));
  const nuevos = avisos.filter((a) => !vistos.has(a.clave));
  if (!nuevos.length) {
    // Siempre hay que mostrar algo al recibir un toque (lo exige el navegador)
    if (!avisos.length) {
      return self.registration.showNotification('Power POS', { body: 'Tiene un aviso nuevo. Toque para abrir.', tag: 'power-general', data: { url: 'index.php?p=salon' } });
    }
    return;
  }
  for (const a of nuevos.slice(0, 4)) {
    await self.registration.showNotification(a.titulo, {
      body: a.texto, tag: a.clave, renotify: true, requireInteraction: true,
      icon: 'assets/icono-192.png', badge: 'assets/icono-badge.png',
      vibrate: [300, 120, 300, 120, 300], data: { url: a.url || 'index.php' },
    });
  }
  // Se guardan solo los que siguen vivos, para que la lista no crezca sin fin
  const vivos = new Set(avisos.map((a) => a.clave));
  await guardar('vistos', [...vistos].filter((c) => vivos.has(c)).concat(nuevos.map((a) => a.clave)));
}

self.addEventListener('push', (e) => e.waitUntil(mostrarAvisos()));

self.addEventListener('notificationclick', (e) => {
  e.notification.close();
  const destino = new URL(e.notification.data?.url || 'index.php', self.registration.scope).href;
  e.waitUntil((async () => {
    const abiertas = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    const propia = abiertas.find((c) => c.url.startsWith(self.registration.scope));
    if (propia) {
      await propia.focus();
      return propia.navigate(destino).catch(() => null);
    }
    return self.clients.openWindow(destino);
  })());
});

// Si el navegador renueva la suscripción, se avisa al servidor en la próxima visita (la página lo revisa al cargar)
self.addEventListener('pushsubscriptionchange', () => {});
