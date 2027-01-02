// Genera un PDF por tipo de restaurante. Uso: node docs/comercial/generar-planes.js [tipo]
// Precios, textos y WhatsApp: tipos.js · Costos de los platos: demo/cifras.json · Pantallas: demo/pantallas.js
const { chromium } = require('playwright'); const fs = require('fs'), path = require('path'); const { TIPOS } = require('./tipos.js');
const cifras = JSON.parse(fs.readFileSync(path.join(__dirname, 'demo/cifras.json'), 'utf8'));
(async () => {
  const b = await chromium.launch(); let mal = 0;
  await Promise.all(Object.keys(TIPOS).filter((t) => !process.argv[2] || t === process.argv[2]).map(async (tipo) => {
    const p = await b.newPage({ viewport: { width: 540, height: 810 } }); p.on('pageerror', (e) => { mal++; console.log(tipo, e.message); });
    await p.goto('file://' + path.join(__dirname, 'planes.html'), { waitUntil: 'networkidle' });
    await p.evaluate(async (vistas) => { window.ALTOS = {}; await Promise.all(vistas.map((v) => new Promise((ok) => { const i = new Image(); i.onload = () => { ALTOS[v] = i.naturalHeight / i.naturalWidth * 390; ok(); }; i.src = `planes/${v}.jpg`; }))); await Promise.all(['900 20px Archivo', '500 16px Archivo', '800 16px Archivo', '500 15px "JetBrains Mono"', '800 15px "JetBrains Mono"'].map((f) => document.fonts.load(f))); }, TIPOS[tipo].vistas.map((v) => v[0]));
    await p.evaluate(([t, c]) => armar(t, c), [tipo, cifras]); await p.evaluate(() => document.fonts.ready); await p.waitForTimeout(200);
    const fuera = await p.evaluate(() => [...document.querySelectorAll('.p')].flatMap((s) => { const r = s.getBoundingClientRect(), nav = s.querySelector('.barra').getBoundingClientRect().top; return [...s.querySelectorAll('h1,h2,h3,p,a,b,li,small,img,.g,.tira,.l,.reparto div')].filter((e) => !e.closest('.barra')).filter((e) => { const q = e.getBoundingClientRect(); return q.bottom > nav - 8 || q.right > r.right - 12 || q.left < r.left + 12 || (e.scrollWidth > e.clientWidth + 2 && !['inline'].includes(getComputedStyle(e).display)); }).map((e) => `  ${s.id}: <${e.tagName.toLowerCase()}> ${(e.textContent || e.src).slice(0, 50)}`); }));
    if (fuera.length) { mal++; console.log(tipo + ', fuera de su espacio:\n' + [...new Set(fuera)].join('\n')); }
    await p.pdf({ path: path.join(__dirname, TIPOS[tipo].archivo + '.pdf'), width: '540px', height: '810px', printBackground: true, outline: true, tagged: true }); await p.close();
  })); await b.close(); console.log(mal ? 'Revise lo de arriba' : 'PDF listos');
})();
