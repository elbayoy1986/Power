/* Textos, precios y dibujos de los PDF por tipo de restaurante. Las cifras de costo salen de demo/cifras.json. */
const CONTACTO = { whatsapp: '' }; // con código de país y sin espacios, por ejemplo 50499998888
/* Un solo plan para todos, con mesas incluidas, y módulos que se suman. Así nadie tiene un plan más barato al cual cambiarse.
   Al mes y con ISV incluido; "inst" se paga una sola vez. */
const PRECIO = {
  mes: 1150, inst: 4750, sucursal: 900,
  modulos: [
    { id: 'recetas', nombre: 'Recetas', mes: 300, trae: 'El costo de cada plato, lo que baja del inventario, merma y conteo.', inst: 'Armar hasta 30 recetas', instL: 1500 },
    { id: 'cocina', nombre: 'Cocina', mes: 300, trae: 'El pedido sale impreso en la cocina. Incluye notas de crédito.', desarrollo: true },
  ],
};
const TIPOS = {
  'comida-rapida': {
    archivo: 'PowerPOS-comida-rapida', para: 'Para comida rápida', su: 'su negocio',
    color: { portada: '#cf3418', sobre: '#fff', acento: '#ffc247', papel: '#fbf3e4', oscuro: '#211a15', fuerte: '#c22f14' },
    titulo: ['¿Cuánto gana', 'en cada', 'hamburguesa?'], bajada: 'Cobre rápido, facture con CAI y sepa cuánto le deja cada plato.',
    dia: [
      ['Antes de abrir', [['¿Me alcanza la carne para hoy?', 'Recetas le dice para cuántas hamburguesas alcanza lo que hay.', 'costo'], ['¿Qué tengo que comprar?', 'Le muestra todo lo que bajó de su mínimo.']]],
      ['Con la fila encima', [['¿Por qué no avanza la fila?', 'El combo se arma en la pantalla y el vuelto sale calculado.', 'pantallas'], ['¿Le hicieron bien el descuento a la señora?', 'El cajero marca tercera o cuarta edad y el monto sale calculado en la factura.']]],
      ['Al cerrar', [['¿Cuadró la caja?', 'Se cuentan los billetes y el sistema dice cuánto falta o sobra.'], ['¿Qué combo se vendió más?', 'El reporte los ordena por unidades y por lempiras.']]],
    ],
    vistas: [['rapida-1', 'Combos sin enredos', 'El cliente cambia las papas y el recargo se suma solo.'], ['rapida-2', 'Vuelto sin calculadora', 'Le dan L 500 y el cajero ve cuánto devolver.']],
    unidad: ['hamburguesa', 'hamburguesas', 'hacerla'], costoTitulo: ['¿En qué se va', 'una hamburguesa?'], sube: ['ING-CAR', 'la carne', 10, 'la libra', 16 * 1],
    cortos: { 'ING-PAN': 'Pan', 'PRE-SAL': 'Salsa de la casa', 'ING-LEC': 'Lechuga', 'ING-TOM': 'Tomate', 'ING-QUE': 'Queso', 'ING-CAR': 'Carne', 'ING-CAJ': 'Caja de cartón' },
    clave: ['combos', 'promos', 'ley', 'caja', 'costo', 'alcanza'],
  },
  restaurante: {
    archivo: 'PowerPOS-restaurante', para: 'Para restaurantes con mesas', su: 'su restaurante',
    color: { portada: '#1f3f86', sobre: '#fff', acento: '#ffc64a', papel: '#f6f1e6', oscuro: '#14264f', fuerte: '#1f3f86' },
    titulo: ['¿Ya pagó', 'la Mesa 3?'], bajada: 'El mesero toma el pedido en el celular y usted ve qué debe cada mesa.',
    dia: [
      ['Antes de abrir', [['¿Qué tengo que comprar?', 'Le muestra todo lo que bajó de su mínimo.'], ['¿Para cuántos platos alcanza la carne?', 'Recetas lo calcula con lo que hay en la refrigeradora.', 'costo']]],
      ['Con el salón lleno', [['¿Y si piden cuentas separadas?', 'Se separa por plato, con una factura para cada quien, o en partes iguales.', 'pantallas'], ['¿Quién quitó ese plato de la cuenta?', 'Queda el nombre, la hora, el motivo y si ya se había preparado.']]],
      ['Al cerrar', [['¿Cuánto se fue en comida?', 'De cada L 100 vendidos, el reporte le dice cuánto fue material.', 'costo'], ['¿Qué se botó hoy?', 'Cada merma queda con su motivo y su costo.']]],
    ],
    vistas: [['restaurante-1', 'Todo el salón a la vista', 'Cuánto debe cada mesa, hace cuánto llegó y quién la atiende.'], ['restaurante-2', 'Cada quien paga lo suyo', 'Toque lo que va en la otra cuenta. Cada una lleva su factura.']],
    unidad: ['plato típico', 'platos típicos', 'hacerlo'], costoTitulo: ['¿En qué se va', 'un plato típico?'], sube: ['ING-CAR', 'la carne', 10, 'la libra', 16],
    cortos: { 'ING-CAR': 'Carne', 'ING-CHO': 'Chorizo', 'ING-QUE': 'Queso fresco', 'ING-CRE': 'Crema', 'ING-TOR': 'Tortillas', 'ING-PLA': 'Plátano', 'ING-ARR': 'Arroz', 'PRE-FRI': 'Frijoles', 'ING-TOM': 'Tomate' },
    clave: ['mesas', 'dividir', 'quitar', 'ley', 'costo', 'merma'],
  },
  pizzeria: {
    archivo: 'PowerPOS-pizzeria', para: 'Para pizzerías', su: 'su pizzería',
    color: { portada: '#17603d', sobre: '#fff', acento: '#ffcf4d', papel: '#f8f3e4', oscuro: '#0f3d27', fuerte: '#17603d' },
    titulo: ['¿Cuánto queso', 'se va en', 'cada pizza?'], bajada: 'Mitad y mitad, pedidos para llevar y el costo de cada pizza, en un solo sistema.',
    dia: [
      ['Antes de abrir', [['¿Cuántas pizzas salen con el queso que hay?', 'Recetas lo calcula, y también con la masa y la salsa.', 'costo'], ['¿Cuánta masa preparo para el viernes?', 'Vea cuántas pizzas vendió el viernes pasado.']]],
      ['Con el horno lleno', [['¿Y si la quieren mitad y mitad?', 'Se eligen los dos sabores y cada mitad baja sus ingredientes.', 'pantallas'], ['¿De quién es la que está esperando?', 'Cada pedido para llevar queda con el nombre del cliente.', 'pantallas']]],
      ['Al cerrar', [['¿Le están poniendo queso de más?', 'El conteo compara lo que hay con lo que debió gastarse, en libras y en lempiras.'], ['¿Cuadró la caja?', 'Se cuentan los billetes y el sistema dice cuánto falta o sobra.']]],
    ],
    vistas: [['pizzeria-1', 'Mitad y mitad', 'Dos sabores en una pizza. El sabor más caro suma su recargo.'], ['pizzeria-2', 'Para llevar, con nombre', 'Nadie pregunta dos veces de quién es.']],
    unidad: ['pizza', 'pizzas', 'hacerla'], costoTitulo: ['¿En qué se va', 'una pepperoni?'], sube: ['ING-QUE', 'el queso', 10, 'la libra', 16],
    cortos: { 'ING-PEP': 'Pepperoni', 'ING-QUE': 'Queso', 'PRE-SAL': 'Salsa', 'PRE-MAS': 'Masa', 'ING-CAJ': 'Caja' },
    clave: ['combos', 'llevar', 'tandas', 'conteo', 'costo', 'alcanza'],
  },
  cafeteria: {
    archivo: 'PowerPOS-cafeteria', para: 'Para cafeterías', su: 'su cafetería',
    color: { portada: '#ecd8ba', sobre: '#2f1b12', acento: '#d4572d', papel: '#fbf5ea', oscuro: '#64402a', fuerte: '#b0431d', acento2: '#ffb48f' },
    titulo: ['¿Cuántas tazas', 'salen de', 'una libra?'], bajada: 'Con 18 gramos por taza, 25. El sistema lleva esa cuenta por usted.',
    dia: [
      ['Antes de abrir', [['¿Me alcanza el café y la leche?', 'Cada taza baja sus gramos y sus onzas. Usted ve cuántas quedan.', 'costo'], ['¿Qué tengo que comprar?', 'Le muestra todo lo que bajó de su mínimo.']]],
      ['Durante el día', [['¿Cómo vendo más en la tarde?', 'Ponga una promoción de 2 a 5 p. m. Empieza y termina sola.', 'pantallas'], ['¿Me piden factura con RTN?', 'Se escribe el RTN al cobrar y la factura sale con su CAI.']]],
      ['Al cerrar', [['¿Cuál es mi hora fuerte?', 'El reporte cuenta las facturas de cada hora.', 'pantallas'], ['¿Cuánto pan se quedó?', 'Anótelo como merma y sabrá cuánto le cuesta al mes.']]],
    ],
    vistas: [['cafeteria-1', 'Dos capuchinos, L 90', 'El cajero solo toca lo que piden.'], ['cafeteria-2', 'La promoción entra sola', 'Sale en la factura y se apaga a las 5.'], ['cafeteria-3', 'Su hora fuerte', 'Aquí, las 8 de la mañana.']],
    unidad: ['capuchino', 'capuchinos', 'hacerlo'], costoTitulo: ['¿En qué se va', 'un capuchino?'], sube: ['ING-LEC', 'la leche', 5, 'el litro', 1000 / 29.5735295625],
    cortos: { 'ING-CAN': 'Canela', 'ING-LEC': 'Leche', 'ING-CAF': 'Café en grano', 'ING-VAS': 'Vaso con tapa' },
    clave: ['promos', 'cai', 'horas', 'costo', 'alcanza', 'merma'],
  },
  bar: {
    archivo: 'PowerPOS-bar', para: 'Para bares', su: 'su bar',
    color: { portada: '#15130f', sobre: '#fff', acento: '#ffb020', papel: '#f5f1e6', oscuro: '#15130f', fuerte: '#a85f00' },
    titulo: ['¿Se cobró', 'todo lo que', 'se sirvió?'], bajada: 'Cuentas abiertas por mesa, rondas desde el celular y botellas contadas.',
    dia: [
      ['Antes de abrir', [['¿Cuántas cervezas hay de verdad?', 'Se cuenta sin ver el número del sistema. Después aparece la diferencia.', 'pantallas'], ['¿Qué tengo que comprar?', 'Le muestra todo lo que bajó de su mínimo.']]],
      ['Con el bar lleno', [['¿Cuánto debe la mesa del fondo?', 'Cada ronda se suma a su cuenta y usted ve el total.'], ['¿A qué hora se quita el 2x1?', 'La promoción empieza y termina a la hora que usted puso.']]],
      ['Al cerrar', [['¿Quién invitó esas cervezas?', 'Lo que se quita de una cuenta queda con nombre, hora y motivo.', 'pantallas'], ['¿Está bien el impuesto del licor?', 'El 18 % va separado del 15 % en cada factura.']]],
    ],
    vistas: [['bar-1', 'Cortesías con nombre', 'Si ya se sirvió, sale del inventario y queda el motivo.'], ['bar-2', 'Las botellas que faltan', 'Seis cervezas menos son L 132.00, a su costo.']],
    unidad: ['michelada', 'micheladas', 'hacerla'], costoTitulo: ['¿En qué se va', 'una michelada?'], sube: ['CER-NAC', 'la cerveza', 2, 'cada una', 1],
    cortos: { 'ING-LIM': 'Limón', 'ING-CHI': 'Chile con sal', 'PRE-MIC': 'Mezcla', 'CER-NAC': 'Cerveza' },
    clave: ['mesas', 'dividir', 'quitar', 'promos', 'isv', 'conteo'],
  },
};
const OPCIONES = [
  ['Vender', '', [['combos', 'Combos con opciones y recargos'], ['promos', 'Promociones por día y hora'], ['ley', 'Descuentos de tercera edad, cuarta edad y discapacidad'], ['pago', 'Efectivo, tarjeta y transferencia'], ['cai', 'Factura con CAI y RTN'], ['isv', 'ISV de 15 %, 18 % y exento'], ['aviso', 'Aviso antes de vencer el CAI']]],
  ['Controlar', '', [['caja', 'Apertura y cierre de caja'], ['permisos', 'Usuarios con sus permisos'], ['horas', 'Ventas por día, hora y producto'], ['compras', 'Compras por caja o por libra'], ['minimos', 'Aviso de lo que falta comprar'], ['excel', 'Menú cargado desde Excel']]],
  ['Atender mesas', '', [['mesas', 'Cuenta abierta por mesa, desde el celular'], ['dividir', 'Cuentas separadas o en partes iguales'], ['mover', 'Mover de mesa y unir cuentas'], ['llevar', 'Pedidos para llevar, con nombre'], ['quitar', 'Quién quitó un plato y por qué']]],
  ['Cuidar la comida', 'Recetas', [['costo', 'Costo y ganancia de cada plato y combo'], ['baja', 'Cada venta baja sus ingredientes'], ['alcanza', 'Para cuántos platos alcanza lo que hay'], ['tandas', 'Tandas de salsa, masa o mezcla'], ['merma', 'Merma con motivo y costo'], ['conteo', 'Conteo físico con la diferencia en lempiras']]],
];

/* ---------- Dibujos. Cada parte: [código del ingrediente, alto del rótulo, subida al armar, dibujo] ---------- */
const elipse = (x, y, rx, ry, c, mas = '') => `<ellipse cx="${x}" cy="${y}" rx="${rx}" ry="${ry}" fill="${c}" ${mas}/>`;
// Rodaja de un vaso: arriba más ancha que abajo
const rodaja = (y, h, a, b, lado, tapa, ry = 15) => `<path d="M${130 - a} ${y}L${130 - b} ${y + h}A${b} ${ry} 0 0 0 ${130 + b} ${y + h}L${130 + a} ${y}Z" fill="${lado}"/>${elipse(130, y, a, ry, tapa)}`;
const puntos = (l, rx, ry, c) => l.map(([x, y]) => elipse(x, y, rx, ry, c)).join('');
const DIBUJOS = {
  'comida-rapida': { alto: 356, partes: [
    ['ING-PAN', 67, '<path d="M30 62C30 20 82 4 130 4s100 16 100 58c0 6-4 9-10 9H40c-6 0-10-3-10-9z" fill="#e59a3c"/><g fill="#fbe3b5"><ellipse cx="92" cy="28" rx="7" ry="4"/><ellipse cx="128" cy="18" rx="7" ry="4"/><ellipse cx="164" cy="28" rx="7" ry="4"/><ellipse cx="112" cy="42" rx="7" ry="4"/><ellipse cx="150" cy="44" rx="7" ry="4"/><ellipse cx="192" cy="46" rx="7" ry="4"/><ellipse cx="68" cy="47" rx="7" ry="4"/></g>'],
    ['PRE-SAL', 100, '<path d="M40 88h180c8 0 10 8 3 11-9 4-14-2-24 1s-10 12-18 12-8-10-20-11-16 4-28 4-16-5-26-4-10 9-18 9-8-9-18-10-20 3-30 1c-8-2-9-13-1-13z" fill="#ffb37a"/>'],
    ['ING-LEC', 132, '<path d="M26 124c10-7 198-7 208 0 8 6 2 15-7 12-8-3-12 8-22 7s-12-8-22-7-12 9-22 8-12-9-22-8-12 9-22 8-12-9-22-8-12 8-22 7-14-10-22-7-28 5-25-12z" fill="#8ed05a"/>'],
    ['ING-TOM', 163, '<rect x="38" y="155" width="86" height="15" rx="7.5" fill="#f0553a"/><rect x="134" y="155" width="86" height="15" rx="7.5" fill="#f0553a"/>'],
    ['ING-QUE', 194, '<path d="M28 184h204c3 0 4 3 2 5l-16 11c-3 2-8 2-11 0l-8-5h-26c-4 0-6 3-7 7l-3 9c-2 6-10 6-12 0l-3-9c-1-4-4-7-8-7H74l-12 7c-3 2-7 2-10 0l-26-13c-2-2-1-5 2-5z" fill="#ffd34d"/>'],
    ['ING-CAR', 242, '<rect x="28" y="224" width="204" height="36" rx="17" fill="#6b3a22"/><g fill="#542b18"><ellipse cx="72" cy="238" rx="9" ry="3.5"/><ellipse cx="118" cy="247" rx="10" ry="3.5"/><ellipse cx="160" cy="236" rx="9" ry="3.5"/><ellipse cx="200" cy="246" rx="9" ry="3.5"/></g>'],
    ['', 0, '<path d="M32 274h196c4 0 6 3 6 6 0 14-12 24-28 24H54c-16 0-28-10-28-24 0-3 2-6 6-6z" fill="#e59a3c"/>'],
    ['ING-CAJ', 333, '<path d="M22 318h216l-14 30H36z" fill="#d8b88a"/><path d="M22 318h216l-3 7H25z" fill="#b99666"/>']],
    // portada: [parte, cuánto sube o baja]
    armado: { caja: '-30 -2 320 140', orden: [[6, -116], [5, -108], [4, -76], [3, -60], [2, -44], [1, -18], [0, 0]] } },
  pizzeria: { alto: 350, partes: [
    ['ING-PEP', 34, [[66, 30], [102, 17], [148, 15], [188, 26], [168, 40], [122, 35], [90, 48], [142, 54], [196, 45]].map(([x, y]) => elipse(x, y + 4, 15, 7.5, '#8e2219') + elipse(x, y, 15, 7.5, '#c5362a') + elipse(x - 4, y - 1.5, 4, 1.6, '#e2695c')).join('')],
    ['ING-QUE', 100, `${elipse(130, 100, 102, 32, '#ffd466')}<path d="M48 112h22v20a11 11 0 0 1-22 0zM86 122h20v30a10 10 0 0 1-20 0zM138 124h18v16a9 9 0 0 1-18 0zM176 118h22v26a11 11 0 0 1-22 0z" fill="#ffd466"/>${elipse(118, 93, 62, 15, '#ffe49a')}`],
    ['PRE-SAL', 178, elipse(130, 184, 104, 32, '#a92a17') + elipse(130, 177, 104, 32, '#dc4128') + elipse(106, 170, 44, 10, '#ee6a50')],
    ['PRE-MAS', 244, `<path d="M12 240v14c0 23 53 41 118 41s118-18 118-41v-14z" fill="#c98a3a"/>${elipse(130, 240, 118, 40, '#eab45f')}${elipse(130, 241, 98, 31, '#f7d79b')}`],
    ['ING-CAJ', 326, '<path d="M22 308h216l14 30H8z" fill="#d8b88a"/><path d="M8 338h244v8H8z" fill="#a98556"/><path d="M36 314h188l9 18H27z" fill="#c4a06f"/>']],
    armado: { caja: '4 0 252 100', orden: [[3, -194], [2, -134], [1, -56], [0, 8]] } },
  cafeteria: { alto: 350, partes: [
    ['ING-CAN', 22, puntos([[76, 22], [92, 14], [106, 26], [120, 12], [134, 22], [148, 14], [162, 27], [176, 16], [190, 23], [112, 34], [140, 33], [90, 30], [168, 36], [126, 27]], 3.6, 2.4, '#a5602c')],
    ['ING-LEC', 94, rodaja(66, 64, 92, 84, '#efdcc0', '#fff8ea') + '<path d="M130 76c-10-8-26-8-26-14s16-8 26-1c10-7 26-5 26 1s-16 6-26 14z" fill="#c98a55"/>'],
    ['ING-CAF', 186, rodaja(168, 34, 82, 78, '#3a1d10', '#6b3a20')],
    ['ING-VAS', 292, `<path d="M52 236l14 92a64 13 0 0 0 128 0l14-92z" fill="#fffdf8"/>${elipse(130, 236, 78, 14, '#d9cbb4')}${elipse(130, 237, 70, 10.5, '#8d7a61')}<path d="M57 262l8 46a67 13 0 0 0 130 0l8-46a74 14 0 0 1-146 0z" fill="#d4572d"/>`]],
    armado: { caja: '6 -2 248 130', libre: `<path d="M44 58l22 150h128l22-150z" fill="#fffdf8"/><path d="M50 98l13 84c20 14 114 14 134 0l13-84c-24 15-136 15-160 0z" fill="#d4572d"/>${elipse(130, 58, 88, 22, '#fff')}${elipse(130, 59, 80, 18, '#b87442')}${elipse(130, 59, 72, 15, '#f7e6cb')}<path d="M130 73c-13-9-34-9-34-16s21-9 34-1c13-8 34-6 34 1s-21 7-34 16z" fill="#b87442"/><path d="M96 24c-8-9 8-13 0-22M130 20c-8-9 8-13 0-22M164 24c-8-9 8-13 0-22" stroke="#b98d68" stroke-width="5" fill="none" stroke-linecap="round" opacity=".55"/>` } },
  bar: { alto: 340, partes: [
    ['ING-LIM', 34, '<circle cx="130" cy="36" r="32" fill="#5d9a2c"/><circle cx="130" cy="36" r="27" fill="#eef7c9"/><g fill="#a8d152"><path d="M130 33l-7-21a25 25 0 0 1 14 0zM133 35l15-16a25 25 0 0 1 7 12zM133 38l22 4a25 25 0 0 1-8 12zM130 40l7 21a25 25 0 0 1-14 0zM127 38l-14 16a25 25 0 0 1-8-12zM127 35l-22-4a25 25 0 0 1 7-12z"/></g>'],
    ['ING-CHI', 106, `<ellipse cx="130" cy="106" rx="88" ry="17" fill="none" stroke="#c8331d" stroke-width="13"/>${puntos([[46, 104], [60, 96], [82, 92], [108, 89], [136, 88], [164, 90], [190, 94], [212, 101], [206, 114], [180, 120], [152, 123], [120, 123], [92, 121], [64, 116]], 3, 2, '#ffd9a8')}`],
    ['PRE-MIC', 168, rodaja(152, 32, 84, 82, '#9c2413', '#d9472b')],
    ['CER-NAC', 262, rodaja(224, 84, 82, 74, '#f0a01c', '#fff3d6') + '<path d="M50 226c2 16 14 20 26 14 8 12 26 12 34 2 10 12 30 12 38 0 10 10 28 8 34-4 12 6 24 2 28-12z" fill="#fff3d6"/>' + puntos([[90, 276], [118, 292], [150, 270], [172, 290], [104, 262], [140, 302]], 4, 4, '#ffcb62')]],
    armado: { caja: '-14 -4 274 140', libre: '<path d="M196 70h24c16 0 26 11 26 28v34c0 20-12 32-30 32h-24v-20h20c9 0 13-5 13-14V104c0-9-4-14-12-14h-17z" fill="#dfe6e2"/><path d="M50 46l10 150h140l10-150z" fill="#f0a01c"/><path d="M57 150l3 46h140l3-46c-30 16-116 16-146 0z" fill="#d9472b"/><path d="M50 46c0 18 10 30 24 24 8 16 28 14 34 2 10 14 30 12 38-1 10 12 30 8 34-3 16 6 30-4 30-22z" fill="#fff3d6"/><ellipse cx="130" cy="44" rx="82" ry="17" fill="#fffaf0"/><ellipse cx="130" cy="43" rx="82" ry="17" fill="none" stroke="#c8331d" stroke-width="9"/><g fill="#ffcb62"><circle cx="92" cy="110" r="5"/><circle cx="122" cy="132" r="4"/><circle cx="150" cy="104" r="5"/><circle cx="174" cy="128" r="4"/><circle cx="108" cy="92" r="3.500"/></g><g transform="translate(-76 -14) scale(1.06)"><circle cx="130" cy="42" r="32" fill="#5d9a2c"/><circle cx="130" cy="42" r="27" fill="#eef7c9"/><g fill="#a8d152" transform="translate(0 6)"><path d="M130 33l-7-21a25 25 0 0 1 14 0zM133 35l15-16a25 25 0 0 1 7 12zM133 38l22 4a25 25 0 0 1-8 12zM130 40l7 21a25 25 0 0 1-14 0zM127 38l-14 16a25 25 0 0 1-8-12zM127 35l-22-4a25 25 0 0 1 7-12z"/></g></g>' } },
  restaurante: { alto: 378, partes: [
    ['ING-CAR', 26, '<path d="M50 26c4-20 46-24 84-22s78 6 80 24-38 22-80 22-88-4-84-24z" fill="#6b3a22"/><path d="M78 12l14 30M108 7l16 38M140 6l16 38M172 9l12 32" stroke="#3f1f10" stroke-width="5" stroke-linecap="round"/>'],
    ['ING-CHO', 72, '<path d="M68 76c14 12 108 14 126 0 10-8 2-22-12-18-28 8-74 8-102 0-14-4-22 10-12 18z" fill="#a8361d"/><path d="M92 68c24 5 56 5 78 0" stroke="#d36a4d" stroke-width="4" fill="none" stroke-linecap="round"/>'],
    ['ING-QUE', 112, '<path d="M84 100h84l16 9v18H92l-8-8z" fill="#efe3bd"/><path d="M84 100h84l16 9H92z" fill="#fffaf0"/><g fill="#d9caa0"><circle cx="112" cy="118" r="2.500"/><circle cx="140" cy="121" r="2.500"/><circle cx="162" cy="116" r="2.500"/></g>'],
    ['ING-CRE', 154, '<path d="M78 158c-2-10 16-10 22-14 6-5 14-10 26-7 10 3 12 8 24 8s34 4 32 13-30 11-54 11-48-1-50-11z" fill="#fffdf6"/><path d="M104 156c14-8 34-8 50 0" stroke="#e2dac6" stroke-width="3.500" fill="none" stroke-linecap="round"/>'],
    ['ING-TOR', 198, [207, 200, 193].map((y) => elipse(130, y + 3, 58, 13, '#c89a45') + elipse(130, y, 58, 13, '#f3d68a')).join('') + puntos([[104, 192], [132, 189], [154, 196], [122, 198]], 4, 2, '#d9ae5a')],
    ['ING-PLA', 242, [[88, -14], [130, 0], [172, 14]].map(([x, g]) => `<g transform="rotate(${g} ${x} 242)">${elipse(x, 245, 21, 12, '#a8661a')}${elipse(x, 241, 21, 12, '#f0ac3c')}${elipse(x, 241, 11, 4, '#d98b22')}</g>`).join('')],
    ['ING-ARR', 284, `<path d="M74 298c2-20 26-30 56-30s54 10 56 30c0 4-112 4-112 0z" fill="#fffdf6"/>${[[96, 288, 20], [112, 278, -30], [130, 286, 10], [148, 277, 40], [164, 288, -15], [122, 294, 60], [146, 295, 0]].map(([x, y, g]) => `<ellipse cx="${x}" cy="${y}" rx="5" ry="2" fill="#d8cfb8" transform="rotate(${g} ${x} ${y})"/>`).join('')}`],
    ['PRE-FRI', 324, `<path d="M74 336c2-18 26-26 56-26s54 8 56 26c0 4-112 4-112 0z" fill="#4b2419"/>${puntos([[102, 326], [126, 320], [150, 327], [136, 332]], 6, 3, '#6d3a2a')}`],
    ['ING-TOM', 362, [[92, 362, '#e2402a'], [110, 356, '#f0553a'], [128, 364, '#e2402a'], [146, 357, '#f0553a'], [164, 363, '#e2402a'], [102, 368, '#6fb545'], [137, 353, '#6fb545'], [155, 369, '#6fb545']].map(([x, y, c]) => `<rect x="${x - 7}" y="${y - 5}" width="13" height="10" rx="2.500" fill="${c}"/>`).join('')]],
    armado: { caja: '-8 12 276 128', platos: true } },
};
DIBUJOS.restaurante.armado.libre = (() => { const d = Object.fromEntries(DIBUJOS.restaurante.partes.map((p) => [p[0], p[2]])); const pon = (s, x, y, e, cy) => `<g transform="translate(${x} ${y}) scale(${e}) translate(-130 ${-cy})">${d[s]}</g>`;
  return elipse(130, 92, 134, 66, '#0d1b3b55') + elipse(130, 84, 134, 66, '#dfe7f5') + elipse(130, 80, 134, 66, '#fff') + elipse(130, 81, 112, 53, '#eef2fa')
    + pon('ING-ARR', 72, 58, .78, 284) + pon('PRE-FRI', 184, 60, .8, 324) + pon('ING-PLA', 128, 44, .62, 242) + pon('ING-CAR', 118, 86, .84, 26) + pon('ING-QUE', 196, 90, .5, 112) + pon('ING-CRE', 186, 72, .42, 154) + pon('ING-CHO', 100, 114, .62, 72) + pon('ING-TOM', 172, 112, .62, 362); })();
if (typeof module !== 'undefined') module.exports = { TIPOS, PRECIO, CONTACTO };
