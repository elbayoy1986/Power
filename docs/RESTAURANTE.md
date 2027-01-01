# Power POS — Restaurante: mesas, meseros y comandas a cocina

Este módulo agrega la atención en mesa a la caja rápida, para restaurantes ejecutivos o para la parte de
servicio en mesa de un local de comida rápida. Los precios, las promociones, los descuentos de ley,
el ISV, la facturación con CAI, el inventario y el arqueo de caja son **los mismos** de la caja de
mostrador. Solo cambia cómo se toma y se sigue el pedido.

## 1. Quién hace qué

| Rol | Salón y mesas | Cocina (pantalla) | Cobrar | Configurar salón y personal |
|---|---|---|---|---|
| **MESERO** | Abre mesas a su nombre, toma pedidos, los envía, marca lo servido, pide la cuenta, imprime la pre-cuenta, transfiere de mesa | ❌ | ❌ | ❌ |
| **COCINA** | ❌ | ✅ solo esto: marca listo, despacha, recupera, imprime | ❌ | ❌ |
| **CAJERO** | Igual que el mesero y además asigna la mesa a otro mesero al abrirla | ✅ (para el equipo que imprime) | ✅ con su turno abierto | ❌ |
| **GERENTE** | Todo lo anterior, más anular lo enviado, cambiar de mesero y liberar mesas | ✅ | ✅ | ✅ personal operativo de su tienda |
| **ADMIN** | Todo | ✅ | ✅ | ✅ todo |

Cada rol entra directo a su pantalla: el mesero al **Salón**, la cocina a **Cocina** y el cajero a **Vender**.

## 2. El servicio paso a paso

```mermaid
sequenceDiagram
    actor M as Mesero (teléfono)
    participant S as Servidor
    participant K as Cocina / Bar (pantalla o impresora)
    actor C as Cajero
    M->>S: Abrir mesa 5 · 4 personas
    M->>M: Toca productos y combos, agrega notas ("sin cebolla")
    M->>S: Enviar a cocina (ronda 1)
    S->>K: Una comanda por estación: hamburguesa → Cocina, refresco y cervezas → Bar
    K->>S: Marca artículos listos (o "Listo ✓" a toda la comanda)
    S-->>M: 🔔 "Listo en Cocina para servir"
    M->>S: Ya lo serví
    M->>S: Ronda 2 (postres)…  ·  Pidió la cuenta
    M-->>M: Imprime la pre-cuenta (no es factura)
    C->>S: Cobrar: todo o solo lo que paga cada persona, con propina
    S-->>C: Factura CAI · descarga inventario · la mesa queda libre al cobrar lo último
```

### Salón
Las mesas se ven por zona (Salón, Terraza, VIP…) con su estado, y se actualizan solas cada 10 segundos:

| Color | Estado |
|---|---|
| Blanco | Libre |
| Azul | Ocupada: mesero, personas, tiempo, cuántas comandas siguen en cocina |
| Verde | 🔔 Hay comida lista para servir |
| Naranja | 💳 Pidió la cuenta |

"Solo mis mesas" deja ver al mesero sus mesas y las libres.

### Cuenta de mesa
- **Por enviar**: lo que el mesero va tomando. Se guarda en el teléfono hasta enviarlo: si se recarga la
  página no se pierde, y si intenta salir con algo pendiente el navegador le avisa.
- **Notas para cocina** por artículo, con sugerencias rápidas (sin cebolla, término medio, sin hielo…).
- **Rondas**: cada envío es una ronda con hora y quién la envió. Así se piden entradas primero y el plato
  fuerte después.
- **En la mesa**: cada artículo muestra su estado: ⏳ en preparación, 🔔 listo, ✓ servido, anulado o cobrado.
- **Anular lo enviado**: solo gerencia y con motivo. La estación recibe una **comanda de anulación** en rojo,
  que también se imprime, y el artículo queda tachado en la comanda original.
- **Más opciones**: pasar la cuenta a otra mesa libre (lo que sigue en cocina cambia de mesa), cambiar el número
  de personas, y para gerencia cambiar el mesero o liberar una mesa abierta por error.

### Cobro y cuenta dividida
El cajero abre la mesa y toca **Cobrar**:
1. Marca lo que paga esta persona (por defecto, todo lo pendiente). Lo no marcado queda en la mesa para otra factura.
2. Si aplica, elige el descuento de ley y desmarca "Beneficiario" en lo que no consumió la persona beneficiada.
3. Pone el RTN si piden factura a nombre de una empresa.
4. Elige la forma de pago y la **propina** (botones Sin propina / 10 % / 15 % o el monto exacto) y con qué se paga.
5. **Facturar** emite la factura CAI. Cuando se cobra lo último, la mesa queda libre.

Dos cajeros no pueden cobrar el mismo artículo: si ocurre al mismo tiempo, el segundo recibe un aviso y su
factura no se emite, así que no consume número de CAI.

### Propina
- Es **voluntaria** y **no forma parte de la factura**: no entra en el total facturado ni en la base del ISV.
  En la factura aparece aparte: "Propina voluntaria recibida: L X (no forma parte de esta factura)".
- La pre-cuenta muestra la propina sugerida (`propina_sugerida` en `config.php`, 10 % por defecto).
- Si el cliente paga en efectivo y deja la propina en efectivo, el efectivo recibido debe cubrir las dos y el
  **cambio** se calcula sobre ambas.
- La propina en efectivo queda en la caja hasta que se entrega: el **efectivo esperado** del arqueo la incluye.
  El **cierre Z** trae las **propinas por mesero**. Al entregarlas, registre un retiro "Pago de propinas".

> Valide con su contador la forma de documentar la propina ante la SAR y en planilla.

## 3. Cocina: pantalla e impresora

### Estaciones y rutas
Cada **estación** (Cocina, Bar, Parrilla, Postres…) recibe solo lo que prepara:
- Cada **categoría** va a una estación (Configuración → Salón y cocina → "¿A dónde va cada categoría?").
- Un **producto** puede ir a otra estación distinta de la de su categoría (Productos → "Se prepara en").
- Los **combos se reparten por componente**: en el Combo Clásico, la hamburguesa y las papas van a Cocina
  y el refresco al Bar. La estación de la categoría del combo siempre lo recibe, porque ahí se prepara la
  parte fija (el pollo del "Combo Pollo").
- Si la estación asignada está desactivada, va a la primera activa. Sin estaciones activas no se generan comandas.

Las ventas de **mostrador** también salen a cocina. La referencia es el nombre del cliente, si lo dieron, o
los últimos dígitos de la factura (`Mostrador · #0012`) para llamarlo. Para apagarlo:
`'comandas_mostrador' => false` en `config.php`.

### Pantalla de cocina (KDS): cada estación ve solo lo suyo
Lo de cocina sale en la pantalla de Cocina y lo del bar en la del Bar. Un combo se reparte: la hamburguesa y
las papas van a Cocina y el refresco al Bar.
- La primera vez que un equipo abre **Cocina** pregunta **"¿Qué estación es esta pantalla?"** y lo recuerda.
  Después entra directo a su estación. **Cambiar estación** está junto al título.
- La vista de todas las estaciones juntas es solo para supervisar (administrador y gerente).
- Las comandas aparecen en orden de llegada y se actualizan cada 4 segundos. El reloj de cada una cambia a
  naranja a los 10 minutos y a rojo a los 20.
- Tocar un artículo lo marca listo. Cuando no queda nada pendiente, la comanda sale de la pantalla sola, o con **Listo ✓**.
- **Despachadas recientemente** permite **Recuperar** una comanda despachada por error.
- 🔔 **Sonido** al llegar una comanda nueva (el navegador lo permite después de tocar la pantalla una vez).

### De la cocina al mesero
1. El mesero envía la ronda: cada estación recibe su comanda.
2. La estación toca **Listo ✓** cuando termina.
3. En **Mesas**, la mesa cambia de color con **🔔 Listo para servir**. Dentro de la mesa aparece
   "🔔 Listo en Cocina para servir" con el botón **Ya lo serví**.
4. Al tocar **Ya lo serví** queda como servido. La pantalla de **Mesas** se actualiza sola.

### Impresión de comandas
Cada estación elige en **Configuración → Salón y cocina** dónde se imprimen sus comandas:

| Opción | Cuándo usarla |
|---|---|
| **En la estación** | La estación tiene su propia impresora: en el equipo de esa pantalla active **🖨 Imprimir automáticamente** |
| **En la impresora de la caja** | La cocina no tiene impresora: las comandas salen en la misma impresora de facturación |
| **No se imprime (solo pantalla)** | La estación trabaja solo con la pantalla |

Cada comanda se imprime **una sola vez**, aunque haya dos equipos con la impresión activa: el primero que la toma
la marca como impresa. El botón 🖨 de cada comanda reimprime.

**En la impresora de la caja:** en la computadora de caja active **🖨 Imprimir comandas aquí** al pie del menú.
Queda guardado en ese equipo. Desde cualquier pantalla (Vender, Mesas, Turno) imprime cada comanda nueva en unos
segundos. Si nadie la tiene activa y una comanda espera más de 20 segundos, todas las cajas muestran un aviso con
el botón **Imprimir en este equipo**. Al activarla no sale papel de más de 2 horas atrás.

Para que imprima sin mostrar el cuadro de diálogo:
1. Instale la impresora térmica y póngala como **predeterminada** en Windows.
2. Abra Chrome con impresión silenciosa: cree un acceso directo con
   `chrome.exe --kiosk-printing "https://su-dominio.com/index.php"`.
3. Ingrese y active la impresión (en la pantalla de la estación o al pie del menú de la caja).

Las comandas que nadie despacha dejan de mostrarse después de 24 horas.

## 4. Menú QR en la mesa (módulo adicional)

El cliente escanea el código pegado en su mesa y abre el menú en su teléfono, sin instalar nada ni crear cuenta.

| Nivel (`config.php` → `'menu_qr'`) | Qué puede hacer el cliente |
|---|---|
| `0` (o la línea no existe) | Nada: el módulo está apagado y el enlace responde "Menú no disponible" |
| `1` Solo menú | Ver el menú por familias, con fotos, precios de su tienda y las promociones de hoy |
| `2` Menú y pedidos | Lo anterior y además armar su pedido (combos con sus opciones, notas para cocina), ver el total real con promociones, **llamar al mesero**, **pedir la cuenta** y ver **Mi cuenta** (lo pedido con su estado en cocina y el total) |

**El pedido del cliente no entra solo a cocina.** Queda como "pedido por confirmar" y el mesero lo confirma con un
toque. Así no entran pedidos de broma y el mesero sigue a cargo de su mesa:

1. El cliente envía el pedido. En su teléfono ve "Su pedido espera la confirmación del mesero".
2. Suena el aviso (ver sección 5). Si la mesa está libre, les llega a todos los meseros; si ya tiene cuenta, solo
   a su mesero. Caja, gerencia y administración ven todos.
3. El mesero abre la mesa y ve el pedido con artículos, notas y total. Con **Confirmar y enviar a cocina**:
   - Si la mesa estaba libre, se abre a su nombre (caja o gerencia eligen el mesero) con las personas que indicó el cliente.
   - El pedido sale a cocina como una ronda más, por estación, igual que si lo hubiera tomado él.
   - Si otro compañero ya lo confirmó, el sistema lo dice y no lo envía dos veces.
4. También puede **Rechazar** con un motivo ("se acabaron las papas, le ofrezco otra cosa"): el cliente lo ve en su teléfono.
5. Las llamadas ("Llama al mesero", "Pide la cuenta") se marcan **Voy / Ya la llevé**. Si el cliente toca dos
   veces, no se duplican.

Topes para evitar abusos: hasta 3 pedidos esperando por mesa, 30 líneas por pedido y 20 unidades por línea. Al
cerrar la cuenta de la mesa, los avisos viejos se borran solos y no los hereda el siguiente cliente.

**Configuración → Menú QR** (Admin, Gerente):
- Un código por mesa, listo para imprimir (**Imprimir códigos**: dos por fila en hoja carta, con recorte punteado).
- **Ver como cliente**: abre el menú de esa mesa tal como lo ve el cliente.
- **Cambiar código**: si un QR se copia o se pierde, el impreso anterior deja de funcionar. El código es secreto
  (24 caracteres al azar), así que nadie puede adivinar el de otra mesa cambiando un número.
- **Pausar pedidos**: en una noche llena, el cliente solo ve el menú y puede llamar al mesero.
- Lista del personal que **no ha activado las notificaciones**.

**Fotos**: en **Productos** (al editar) y en **Combos** se sube una foto JPG, PNG o WebP. El sistema la reduce a
900 px y la guarda de nuevo, así el menú carga rápido con datos móviles. Sin foto, se muestra un ícono.

## 5. Avisos al personal y notificaciones al teléfono

Todas las pantallas de meseros, caja y gerencia muestran una **pila de avisos** que suena, vibra y se queda a la
vista hasta que alguien los atiende. Mientras una mesa espera, vuelve a sonar cada 30 segundos.

| Aviso | A quién le llega | Se quita con |
|---|---|---|
| 📱 Mesa 5 · pedido por confirmar | Mesa libre: todos los meseros. Con cuenta: su mesero. Siempre: caja y gerencia | Confirmar o rechazar |
| 🙋 Mesa 5 · llama al mesero | Igual que arriba | **Voy** |
| 🧾 Mesa 5 · pide la cuenta | Igual que arriba | **Ya la llevé** |
| 🔔 Mesa 5 · listo para servir | El mesero de esa mesa | **Entregado** |
| 🛍️ Mostrador · Carlos · listo | El cajero que hizo la venta (para llamar al cliente) | **Entregado** |

Los avisos de cocina ("listo para servir" y "mostrador listo") funcionan aunque no se use el menú QR.

**Notificaciones con la pantalla apagada (Web Push).** En el menú lateral, **Notificaciones → Activar**. Desde
entonces el teléfono avisa aunque esté bloqueado o con otra aplicación abierta. Cada equipo se activa una vez, y
mientras no lo esté, el sistema muestra un recuadro rojo pidiendo activarlas.
- Necesita **HTTPS** (candado en la dirección). En Hostinger: hPanel → Seguridad → SSL.
- **Android** (Chrome, Edge, Samsung Internet): funciona desde el navegador.
- **iPhone** (iOS 16.4 o más nuevo): abra el sitio en Safari → Compartir → **Agregar a inicio**, entre desde ese
  ícono y active ahí las notificaciones. Apple no permite notificaciones desde una pestaña de Safari.
- Tableta compartida: los avisos van a quien entró de último en ese equipo.
- No hay que contratar nada: el sistema crea sus propias claves (VAPID) la primera vez. Al teléfono solo le llega
  un "toque" sin contenido, y él mismo pregunta a Power POS qué hay. Así los datos del restaurante no pasan por
  los servicios de Google o Apple.

## 6. Configuración inicial
1. **Personal**: cree los usuarios de los meseros (rol Mesero) y uno para cada pantalla de cocina (rol Cocina).
2. **Configuración → Salón y cocina**:
   - Zonas: Salón, Terraza…
   - Mesas: una por una, o "Crear varias de una vez" (prefijo "T" del 1 al 6 → T1…T6).
   - Estaciones: Cocina, Bar…, y la ruta de cada categoría.
3. En cada estación abra su pantalla (enlace "Abrir pantalla") en una tablet o PC, e ingrese con el usuario de cocina.

## 7. Modelo de datos

```mermaid
erDiagram
    tiendas ||--o{ zonas : tiene
    zonas ||--o{ mesas : agrupa
    mesas ||--o{ cuentas : "una activa a la vez"
    usuarios ||--o{ cuentas : "mesero"
    cuentas ||--o{ cuenta_items : "rondas"
    cuentas ||--o{ ventas : "una o varias facturas"
    cuenta_items }o--o| ventas : "cobrado en"
    estaciones ||--o{ categorias : "ruta"
    estaciones ||--o{ productos : "ruta propia (opcional)"
    estaciones ||--o{ comandas : recibe
    cuentas ||--o{ comandas : genera
    ventas ||--o{ comandas : "mostrador"
    comandas ||--|{ comanda_items : contiene
    cuenta_items ||--o{ comanda_items : "se reparte en"
    mesas ||--o{ solicitudes_mesa : "QR: pedidos y llamadas"
    solicitudes_mesa }o--o| cuentas : "confirmado en"
    usuarios ||--o{ push_suscripciones : "teléfonos con avisos"
```

| Tabla | Para qué |
|---|---|
| `zonas`, `mesas` | El salón de cada tienda. El nombre de la mesa es único en la tienda |
| `estaciones` | Dónde se prepara. Son compartidas por todas las tiendas, como el catálogo |
| `cuentas` | La mesa abierta: mesero, personas y estado (`ABIERTA`, `POR_COBRAR`, `COBRADA`, `ANULADA`). La columna generada `mesa_activa` con índice único impide abrir dos veces la misma mesa |
| `cuenta_items` | Lo pedido, ronda por ronda, con nota. `venta_id` indica con qué factura se cobró, y eso permite dividir la cuenta. No guarda precios: se calculan al cobrar |
| `estaciones` | Cocina, Bar…; `impresion`: en la estación, en la caja o solo pantalla |
| `comandas`, `comanda_items` | Lo que recibe cada estación, con estado `EN_COCINA` → `LISTA` → `ENTREGADA`, tipo `PEDIDO` o `ANULACION`, e `impresa_en` para no imprimir dos veces |
| `ventas.cuenta_id`, `ventas.propina`, `ventas.propina_efectivo` | Factura de mesa y propina fuera del total facturado |
| `mesas.qr_token`, `tiendas.qr_pedidos`, `productos.imagen`, `combos.imagen` | Código secreto del QR de cada mesa, pausa de pedidos por tienda y fotos del menú |
| `solicitudes_mesa` | Lo que pide el cliente desde el QR: `PEDIDO` (en formato del carrito), `MESERO` o `CUENTA`; estado `PENDIENTE` → `ATENDIDA` / `RECHAZADA`, quién lo atendió y en qué cuenta y ronda quedó |
| `push_suscripciones`, `ajustes` | Teléfonos con notificaciones activas (por usuario) y las claves VAPID del sistema |

Código: `src/Mesas/CuentasService.php` (abrir, enviar rondas, anular, transferir, cobrar),
`src/Mesas/MesasService.php` (salón y configuración), `src/Cocina/ComandasService.php` (rutas, pantalla,
impresión), `src/Usuarios/UsuariosService.php` (personal), `src/Mesas/MenuQrService.php` (menú QR),
`src/Mesas/AvisosService.php` (a quién le toca cada aviso) y `src/Support/PushService.php` (notificaciones).
Pruebas: `tests/restaurante.php` (58 casos) y `tests/menu_qr.php` (44 casos, incluida la firma VAPID).

## 8. Instalar o actualizar
- Instalación nueva: `schema.sql` + `seed.sql` ya traen todo. Los datos de demostración incluyen un salón en
  Power Morazán con 12 mesas, las estaciones Cocina y Bar y los usuarios `mesero1@power.hn`, `mesero2@power.hn`
  y `cocina1@power.hn` (clave `Power2026!`).
- Instalación existente: `mysql -u root -p power_pos < database/actualizar.sql`, que no toca sus datos y crea la
  estación "Cocina". En Hostinger, importe `base_de_datos/actualizar.sql` del paquete (respaldo primero).

## 9. Pendiente para siguientes versiones
- Juntar mesas (una cuenta para varias mesas) y dividir una línea en partes (3 cervezas: 2 y 1).
- Modificadores con precio (extra queso +L 15) y tiempos de servicio ("marchar" el plato fuerte).
- Reservaciones y mapa del salón con la posición real de las mesas.
- Agente de impresión local (ESC/POS por red) para imprimir sin una pantalla abierta.
- Menú QR: pago en línea desde "Mi cuenta" y menú en inglés.
- Reporte de tiempos de cocina y de ventas y propinas por mesero en el Tablero ERP.
