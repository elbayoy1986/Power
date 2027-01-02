# Material comercial

Un PDF de seis páginas por tipo de restaurante: `PowerPOS-comida-rapida.pdf`, `PowerPOS-restaurante.pdf`, `PowerPOS-pizzeria.pdf`, `PowerPOS-cafeteria.pdf` y `PowerPOS-bar.pdf`.

| Qué quiere cambiar | Dónde |
|---|---|
| Precios, textos y número de WhatsApp | `tipos.js` (un solo plan con mesas incluidas, más módulos) |
| Menú, recetas y costos de ejemplo | `demo/negocios.php` |
| Diseño | `planes.html` |

Después de cambiar precios o textos: `node docs/comercial/generar-planes.js` (necesita Playwright).

Las pantallas son reales. Para repetirlas, cree una base **nueva** por negocio, llénela con `php docs/comercial/demo/sembrar.php pizzeria` y corra `demo/pantallas.js`. `sembrar.php` también sirve para llegar a una visita con el sistema cargado con un menú parecido al del cliente. Nunca lo use en la base de un cliente.
