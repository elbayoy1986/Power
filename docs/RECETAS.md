# Power POS — Recetas y costo de los platos (diseño)

> **Estado: diseño, sin construir.** El sistema actual no cambia. Los costos de los ejemplos son ficticios.
>
> - Pantallas navegables: [`recetas/vistas.html`](recetas/vistas.html) (ábralo en el navegador)
> - Migración propuesta: [`recetas/005_recetas.sql`](recetas/005_recetas.sql) (no la aplique todavía)
> - Datos de ejemplo: [`recetas/datos.js`](recetas/datos.js)

Hoy cada venta baja el producto terminado: "1 Hamburguesa Clásica". Con recetas baja lo que lleva adentro: el pan, la carne y el queso. Así el restaurante sabe cuánta carne le queda, cuánto le cuesta cada plato y cuánto material se pierde.

## 1. Cómo funciona

Ingredientes y preparaciones son filas de `productos`. Por eso compras, traslados, mermas y kárdex ya sirven para ellos.

| Qué es | Ejemplo | `tipo` | `controla_stock` | Al vender |
|---|---|---|---|---|
| Plato con receta | Hamburguesa Clásica | VENTA | 0 | Bajan sus ingredientes |
| Se vende como se compra | Cerveza, agua | VENTA | 1 | Baja él mismo, como hoy |
| Ingrediente | Carne molida, pan | INGREDIENTE | 1 | No se vende |
| Preparación | Salsa de la casa | PREPARACION | 1 | No se vende; sube con cada tanda |

**Regla única.** Si el producto lleva existencia, baja él mismo. Si no, y tiene receta, bajan sus ingredientes. Si no, no baja nada.

Solo lo que lleva existencia puede ser ingrediente, así que al vender nunca se recorren recetas dentro de recetas. También permite usar una cerveza en una michelada.

```mermaid
flowchart LR
    A[Compra<br/>2 cajas de 24 lb] -->|entran gramos| I[(Existencia)]
    I -->|bajan ingredientes| T[Tanda de salsa]
    T -->|sube la salsa| I
    V[Cobro de la factura] --> C{¿Lleva<br/>existencia?}
    C -->|Sí: cerveza| B[Baja ella misma] --> I
    C -->|No: hamburguesa| R[Suma ingredientes de<br/>toda la factura] --> I
    Q[Quitar plato<br/>de la mesa] --> S{¿Ya se<br/>preparó?}
    S -->|Sí| M[Merma con motivo] --> I
    S -->|No| N[No baja nada]
    F[Conteo físico] -->|ajuste por diferencia| I
```

### Pasar un plato a receta

En *Productos → Editar*, la casilla "Controla inventario" se cambia por la pregunta **Al vender**: baja este producto, baja su receta o no baja nada.

Al elegir "Baja su receta":

- `controla_stock` pasa a 0 y el plato sale de Inventario y de Compras.
- Si había existencia, pasa a 0 con un movimiento `AJUSTE` y el motivo "Pasa a receta".
- Precio, combos, promociones y facturas anteriores no cambian.
- Si se regresa a "Baja este producto", la receta se conserva guardada, sin usarse.

### Combos

Un combo no lleva receta. Baja la de cada opción que el cliente eligió, igual que hoy baja cada componente.

| Combo 6 Alitas · L 185.00 | Baja | Costo |
|---|---|---|
| Alitas BBQ (6) | 6 alitas, 2 oz de salsa BBQ, 1 caja | L 31.70 |
| Papas Medianas | 8 oz de papa (6 limpias), 5 ml de aceite, 1 bolsa | L 11.00 |
| Refresco Mediano | 1 vaso, 12 oz de refresco | L 4.50 |
| **Total** (29.3 % de L 160.87 sin ISV) | | **L 47.20** |

Con papas grandes bajan 12 oz de papa. Con agua baja la botella y no el vaso.

## 2. Cálculo del costo

```
lo que sale   = cantidad limpia ÷ (1 − % que se pierde)
costo plato   = Σ lo que sale × costo promedio del ingrediente
costo %       = costo plato ÷ precio sin ISV
alcanza para  = el menor de (existencia ÷ lo que sale)
```

| Hamburguesa Clásica · L 120.00 | Cantidad | Se pierde | Costo |
|---|---|---|---|
| Pan de hamburguesa | 1 u | – | L 5.00 |
| Carne molida (L 95/lb) | 4 oz | – | L 23.75 |
| Queso en lonja | 1 u | – | L 3.20 |
| Lechuga (L 18/lb) | 1 oz | 10 % | L 1.25 |
| Tomate (L 16/lb) | 1.5 oz | – | L 1.50 |
| Salsa de la casa | 1 oz | – | L 1.75 |
| Caja de cartón | 1 u | – | L 1.20 |
| **Total** (36.1 % de L 104.35 sin ISV) | | | **L 37.65** |

El costo de cada venta se guarda en `venta_lineas.costo`. Si mañana sube la carne, el reporte de ayer no cambia.

## 3. Cambios en la base de datos

```mermaid
erDiagram
    productos ||--o| recetas : "tiene"
    recetas ||--|{ receta_ingredientes : "lleva"
    productos ||--o{ receta_ingredientes : "se usa en"
    productos ||--o{ presentaciones : "se compra como"
    presentaciones |o--o{ compra_lineas : "comprada en"
    productos ||--o{ producciones : "se prepara en"
    productos ||--o{ inventario : "existencia"
    productos ||--o{ inventario_movimientos : "kardex"
    productos {
        int id PK
        enum tipo "NUEVO: VENTA, INGREDIENTE, PREPARACION"
        enum unidad_base "NUEVO: UNIDAD, G, ML"
        varchar unidad_ver "NUEVO: lb, oz, u"
        bool controla_stock
    }
    recetas {
        int producto_id PK
        decimal rendimiento "platos o cantidad por tanda"
        varchar notas
        datetime actualizada_en
        int actualizada_por FK
    }
    receta_ingredientes {
        int id PK
        int receta_id FK
        int ingrediente_id FK
        decimal cantidad "limpia, en unidad base"
        varchar unidad "como se escribio"
        decimal merma_pct "0 a 99.99"
    }
    presentaciones {
        int id PK
        int producto_id FK
        varchar nombre "Caja 24 lb"
        decimal factor "unidades base que trae"
        bool activa
    }
    producciones {
        bigint id PK
        int tienda_id FK
        int producto_id FK
        decimal cantidad
        int costo_total
        int usuario_id FK
        datetime fecha
    }
    compra_lineas {
        bigint id PK
        int presentacion_id FK "NUEVO"
        varchar presentacion_nombre "NUEVO"
        decimal cantidad
        decimal factor "NUEVO: 1 por defecto"
    }
    inventario {
        int tienda_id PK
        int producto_id PK
        decimal existencia
        decimal costo_promedio "CAMBIA: 4 decimales"
    }
    inventario_movimientos {
        bigint id PK
        enum tipo "CAMBIA: + PRODUCCION"
        decimal cantidad
        decimal costo_unitario "CAMBIA: 4 decimales"
    }
```

Además:

| Tabla | Cambio | Por qué |
|---|---|---|
| `venta_lineas` | + `costo` | Costo del plato el día que se vendió |
| `cuenta_retiros` | + `preparado`, + `costo` | Separa un error del mesero de la comida que se botó |
| `inventario_movimientos` | + índice `idx_mov_kardex` | Cada factura dejará varios movimientos; el kárdex debe seguir rápido |

**Decisiones**

| Decisión | Por qué |
|---|---|
| Costo promedio con 4 decimales | Un gramo de sal cuesta 1.76 centavos. Con enteros se guardaría 2: 13 % de error. Las facturas siguen en centavos enteros |
| Existencia en gramos, mililitros o unidades | Se compra en cajas, se cuenta en libras y se cocina en onzas sin convertir a mano |
| `unidad_ver` en el producto | La carne se cuenta en libras y el pepinillo en onzas |
| Las unidades van en código, no en una tabla | Una libra siempre pesa 453.59 g: no es algo que el usuario deba editar |
| Un movimiento por ingrediente y factura | Kárdex legible, y una futura nota de crédito puede devolver el material exacto |
| `receta_ingredientes` se crea de última | `local/preparar.php` detecta la migración por ella; si algo falla antes, no se da por aplicada |

## 4. Qué pasa al cobrar

```mermaid
sequenceDiagram
    actor C as Cajero
    participant F as FacturacionService
    participant R as RecetasService
    participant I as InventarioService
    participant B as Base de datos
    C->>F: Cobrar
    F->>B: Inicia transacción y toma el número de CAI
    F->>R: consumo(productos y opciones de combos)
    R->>B: Lee recetas y costos
    R-->>F: Ingredientes sumados y costo de cada línea
    F->>B: Guarda la venta y sus líneas con costo
    loop Cada ingrediente, de menor a mayor id
        F->>I: registrarVenta(ingrediente, cantidad)
        I->>B: Baja existencia y anota el kárdex
    end
    F->>B: Confirma todo junto
    F-->>C: Factura emitida
```

- **Mismo orden siempre:** dos cajas que venden hamburguesas a la vez no se bloquean entre sí.
- **Si falta material, la venta no se detiene** (como hoy, porque el plato ya se entregó). La existencia queda negativa y aparece en "Reponer".

## 5. Plato quitado de la mesa

```mermaid
flowchart TD
    A[Quitar plato guardado] --> B[Motivo obligatorio]
    B --> C{¿Ya se preparó<br/>o se sirvió?}
    C -->|No| D[Registro del retiro<br/>preparado = 0]
    C -->|Sí| E[Registro del retiro<br/>preparado = 1 y su costo]
    E --> G[Movimiento MERMA<br/>por cada ingrediente]
    D --> H[El gerente lo ve en Mesas]
    G --> H
```

Al cancelar la cuenta completa se hace la misma pregunta una sola vez para todo lo que tenía.

## 6. Pantallas

| # | Pantalla | Quién | Qué cambia |
|---|---|---|---|
| 1 | Recetas | Oficina central | Nueva: costo, costo % y para cuántos alcanza |
| 2 | Editor de receta | Oficina central | Nueva: ingredientes, merma al limpiar, copiar de otra |
| 3 | Ingredientes | Oficina central | Nueva: presentaciones y carga desde Excel |
| 4 | Producción | Gerente de tienda | Nueva: registrar tandas |
| 5 | Compras | Gerente de tienda | Columna Presentación |
| 6 | Mesas | Todos | "¿Ya se preparó?" al quitar o cancelar |
| 7 | Conteo físico | Gerente de tienda | Nueva: no muestra lo esperado hasta escribir lo contado |
| 8 | Producto | Oficina central | Pregunta "Al vender" |
| 9 | Combos | Oficina central | Costo del combo; editar un combo existente |
| 10 | Tablero | Gerente y administrador | Costo %, merma y faltantes |

La meta de costo (35 % en los ejemplos) será un parámetro más en *Configuración → Parámetros*.

| Recetas | Editor | Mesas en celular |
|---|---|---|
| ![Recetas](capturas/recetas-lista.png) | ![Editor](capturas/recetas-editor.png) | ![Mesas](capturas/recetas-movil-mesas.png) |

## 7. Errores que el diseño evita

| Situación | Qué hace |
|---|---|
| Se vuelve a importar el menú desde Excel sin la columna `controla_stock` | Conserva "Baja su receta". Hoy `ProductosService::normalizar()` pondría 1 y la receta dejaría de usarse |
| La salsa A lleva B, y B lleva A | Se rechaza al guardar |
| El mismo ingrediente dos veces en una receta | Se rechaza al guardar (también lo impide la base) |
| Se borra un ingrediente en uso | La base lo impide |
| Plato sin receta | Se vende igual, queda marcado y no entra en el costo % |
| Un ingrediente aparece en la caja | No puede: caja, combos y promociones solo leen `tipo = 'VENTA'` |

## 8. Construcción por fases

| Fase | Qué queda funcionando | Archivos principales |
|---|---|---|
| 1 | Ingredientes, presentaciones y compras | migración, `schema.sql`, `seed.sql`, `local/preparar.php`, `InventarioService`, `ComprasService`, `views/compras.php` |
| 2 | Recetas, "Al vender", descuento al cobrar, costo y edición de combos | `RecetasService` (nuevo), `FacturacionService`, `CatalogoRepository`, `ProductosService`, `views/productos.php`, `views/combos.php`, `views/promociones.php` |
| 3 | Producción y merma al quitar platos | `CuentasService`, `public/api.php`, `public/assets/pos.js` |
| 4 | Conteo físico y tablero de costos | `views/inventario.php`, `views/erp.php` |

Fuera de este diseño: extras ("extra queso", "sin carne"), comanda de cocina y notas de crédito.

## 9. Qué se comprobó

La migración se aplicó sobre copias desechables con ventas, compras y mesas en **MariaDB 10.4.32** (la de XAMPP), **MariaDB 10.11.14** y **MySQL 8.0.46**:

- Los 2,822 datos existentes quedaron iguales.
- Las 95 pruebas de integración del sistema actual pasan también sobre la base migrada.
- Los costos, el combo de 6 alitas y el descuento de 12 oz de carne por 3 hamburguesas dieron los valores de este documento.
