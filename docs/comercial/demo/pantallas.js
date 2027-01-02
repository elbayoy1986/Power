// Recortes de pantallas reales para los PDF. Necesita un servidor por negocio ya sembrado:
//   http://127.0.0.1:8101 comida-rapida · 8102 restaurante · 8103 pizzeria · 8104 cafeteria (a las 3 p. m.) · 8105 bar
// Uso: node docs/comercial/demo/pantallas.js [tipo]
const { chromium } = require('playwright'); const path = require('path'); const SALE = path.join(__dirname, '..', 'planes'), solo = process.argv[2];
(async () => {
  const b = await chromium.launch(); const fallos = [];
  const entra = async (puerto, quien) => {
    const c = await b.newContext({ viewport: { width: 390, height: 1400 }, deviceScaleFactor: 2.5 }); const p = await c.newPage(); p.setDefaultTimeout(7000);
    p.on('pageerror', (e) => fallos.push(`${puerto}: ${e.message}`)); p.ir = (x) => p.goto(`http://127.0.0.1:${puerto}/index.php?p=${x}`);
    await p.ir('login'); await p.fill('[name=email]', quien + '@power.hn'); await p.fill('[name=password]', 'Power2026!'); await p.click('button.primario'); return p;
  };
  // Recorte del ancho del celular, desde el borde de arriba de un elemento hasta el de abajo de otro
  const foto = async (p, nombre, desde, hasta, arriba = 8, abajo = 10) => {
    const caja = (x) => (typeof x === 'string' ? p.locator(x).first() : x).boundingBox(); await p.waitForTimeout(350);
    const a = await caja(desde), z = await caja(hasta), y = Math.max(0, a.y - arriba);
    await p.screenshot({ path: path.join(SALE, nombre + '.jpg'), type: 'jpeg', quality: 86, clip: { x: 0, y, width: 390, height: z.y + z.height + abajo - y } });
  };
  const toca = (p, texto) => p.locator('.tile', { hasText: texto }).first().click();
  const hacer = {
    'comida-rapida': async () => {
      const p = await entra(8101, 'caja1'); await p.ir('pos'); await toca(p, 'Combo Clásico'); await p.locator('dialog[open] label', { hasText: 'Papas Grandes' }).click(); await foto(p, 'rapida-1', 'dialog[open]', 'dialog[open] fieldset >> nth=1', 0);
      await p.locator('dialog[open] button', { hasText: 'Agregar' }).click(); await toca(p, 'Agua 500'); await p.click('#barra-orden'); await p.fill('#recibido', '500'); await foto(p, 'rapida-2', '#totales .total', '#btn-facturar');
    },
    restaurante: async () => {
      const p = await entra(8102, 'gerente1'); await p.ir('mesas'); await foto(p, 'restaurante-1', 'h2:has-text("Salón")', p.locator('article.mesa', { hasText: 'Mesa 4' }));
      await p.locator('article.mesa', { hasText: 'Mesa 3' }).locator('a[href*="cuenta="]').first().click(); await p.click('#barra-orden'); await p.click('#btn-dividir'); for (const n of ['Camarones', 'Cerveza Importada']) await p.locator('dialog[open] li, dialog[open] .fila-entre, dialog[open] div', { hasText: n }).last().locator('button', { hasText: '+' }).click(); await foto(p, 'restaurante-2', 'dialog[open]', 'dialog[open] >> text=Tres Leches', 0, 14);
    },
    pizzeria: async () => {
      const p = await entra(8103, 'gerente1'); await p.ir('mesas'); await foto(p, 'pizzeria-2', 'h2:has-text("En espera")', p.locator('article.mesa', { hasText: 'Elsa' })); const c = await entra(8103, 'caja1'); await c.ir('pos'); await toca(c, 'Mitad y Mitad'); await c.locator('dialog[open] fieldset').nth(1).locator('label', { hasText: 'Hawaiana' }).click(); await foto(c, 'pizzeria-1', 'dialog[open]', 'dialog[open] fieldset >> nth=1', 0);
    },
    cafeteria: async () => {
      const p = await entra(8104, 'caja1'); await p.ir('pos'); await toca(p, 'Capuchino'); await toca(p, 'Capuchino'); await toca(p, 'Croissant'); await p.click('#barra-orden'); await foto(p, 'cafeteria-1', '#lineas', '#lineas', 4, 0); await foto(p, 'cafeteria-2', '#totales', '#totales');
      const g = await entra(8104, 'gerente1'); const d = (n) => new Date(Date.now() - n * 864e5 - 6 * 36e5).toISOString().slice(0, 10); await g.ir(`erp&desde=${d(15)}&hasta=${d(0)}`); const t = g.locator('section, .tarjeta', { has: g.locator('h2', { hasText: 'Facturas por hora' }) }).last(); await foto(g, 'cafeteria-3', t, t, 6, 6);
    },
    bar: async () => {
      const p = await entra(8105, 'gerente1'); await p.ir('conteo'); for (const [n, v] of [['Cerveza Nacional', '184'], ['Cerveza Importada', '83'], ['Botella de Ron', '7']]) await p.locator('li', { hasText: n }).locator('input').fill(v); await p.click('text=Ver diferencias'); await foto(p, 'bar-2', '.kpis', p.locator('tbody tr', { hasText: 'Cerveza Nacional' }), 8, 0);
      await p.ir('mesas'); await p.locator('a[href*="cuenta="]').nth(1).click(); await p.waitForTimeout(300); await p.locator('#lineas [data-uid]').first().evaluate((e) => e.click()); await p.check('[name=preparado][value="1"]'); await p.fill('#motivo-texto', 'Cortesía de la casa'); await foto(p, 'bar-1', 'dialog[open]', '#motivo-preparado', 0);
    },
  };
  await Promise.all(Object.entries(hacer).filter(([t]) => !solo || t === solo).map(([t, f]) => f().catch((e) => fallos.push(`${t}: ${e.message.slice(0, 400)}`))));
  await b.close(); console.log(fallos.join('\n') || 'Pantallas listas'); process.exit(fallos.length ? 1 : 0);
})();
