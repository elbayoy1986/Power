// Genera PowerPOS-planes.pdf a partir de planes.html. Uso: node docs/comercial/generar-planes.js
const { chromium } = require('playwright'); const path = require('path');
(async () => {
  const b = await chromium.launch(); const p = await b.newPage({ viewport: { width: 540, height: 810 } });
  await p.goto('file://' + path.join(__dirname, 'planes.html'), { waitUntil: 'networkidle' }); await p.evaluate(() => document.fonts.ready);
  const fuera = await p.evaluate(() => [...document.querySelectorAll('.p')].flatMap((s) => { const r = s.getBoundingClientRect(), nav = s.querySelector('.barra').getBoundingClientRect().top;
    return [...s.querySelectorAll('h1,h2,p,a,b,td,svg,.tira,.caja,.g')].filter((e) => !e.closest('.barra') && !e.closest('.tel')).filter((e) => { const q = e.getBoundingClientRect(); return q.bottom > nav - 6 || q.right > r.right - 8 || q.left < r.left - 1 || e.scrollWidth > e.clientWidth + 2 && getComputedStyle(e).display !== 'inline'; }).map((e) => `${s.id}: <${e.tagName.toLowerCase()} ${e.className.baseVal ?? e.className}> ${e.textContent.slice(0, 40)}`); }));
  const fuentes = await p.evaluate(() => [...document.fonts].filter((f) => f.status === 'loaded').map((f) => f.family)); console.log('Fuentes:', [...new Set(fuentes)].join(', ')); if (fuera.length) console.log('Fuera de su espacio:\n' + fuera.join('\n'));
  await p.pdf({ path: path.join(__dirname, 'PowerPOS-planes.pdf'), width: '540px', height: '810px', printBackground: true, outline: true, tagged: true });
  await b.close();
})();
