# Power POS — Recetas y costo de los platos

Cada venta baja lo que lleva el plato (el pan, la carne y el queso), no "1 Hamburguesa Clásica". Así el restaurante sabe cuánta carne le queda, cuánto le cuesta cada plato y cuánto material se pierde.

Los costos de los ejemplos son ficticios.

| Recetas | Costo de la comida |
|---|---|
| ![Recetas](capturas/recetas-lista.png) | ![Costo de la comida](capturas/recetas-tablero.png) |

## Primeros pasos

Puede probarlo en diez minutos con los datos de ejemplo. Entre como `admin@power.hn`.

1. **Abastecimiento → Ingredientes → Cargar desde Excel:** elija `docs/ejemplos/ingredientes.csv`. Entran 18 ingredientes y una salsa, con cómo se compran y cuánto cuestan.
2. **Catálogo → Recetas → Cargar recetas desde Excel:** elija `docs/ejemplos/recetas.csv`. Ocho platos y la salsa quedan con receta, y los platos dejan de llevar existencia.
3. Abra **Hamburguesa Clásica**: cuesta L 37.65. Cambie la carne de 4 a 8 oz y vea subir el costo a L 61.40.
4. **Catálogo → Combos:** cree "Combo 6 Alitas" con tres grupos: Alitas, Acompañante y Bebida. La tarjeta muestra que cuesta L 47.20.
5. **Abastecimiento → Compras:** 2 × Caja 24 lb de carne. Entran 48 lb a L 95.00 la libra.
6. Venda una hamburguesa y abra **Inventario → Carne molida**: bajaron 0.25 lb con el número de la factura.

Con el menú real, el orden es el mismo: primero los ingredientes, luego las recetas y al final un conteo físico para fijar la existencia inicial. Un plato sin receta se vende igual y queda marcado "Sin receta".

## 1. Cómo funciona

Ingredientes y preparaciones son filas de `productos`. Por eso compras, traslados, mermas y kárdex ya sirven para ellos.

| Qué es | Ejemplo | `tipo` | `controla_stock` | Al vender |
|---|---|---|---|---|
| Plato con receta | Hamburguesa Clásica | VENTA | 0 | Bajan sus ingredientes |
| Se vende como se compra | Cerveza, agua | VENTA | 1 | Baja él mismo |
| Cargo sin material | Servicio a domicilio | VENTA | 0, con `sin_material` = 1 | No baja nada y no pide receta |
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

En *Productos → Editar*, la pregunta **Al vender** tiene tres respuestas: baja este producto, baja su receta o no baja nada.

Al elegir "Baja su receta":

- `controla_stock` pasa a 0 y el plato sale de Inventario y de Compras.
- Si había existencia, pasa a 0 con un movimiento `AJUSTE` y el motivo "Pasa a receta".
- Precio, combos, promociones y facturas anteriores no cambian.
- Si se regresa a "Baja este producto", la receta se conserva guardada, sin usarse.

### Combos

Un combo no lleva receta. Baja la de cada opción que el cliente eligió. Por eso el combo debe tener un grupo para cada parte, también la que no se elige: si las alitas no están en un grupo, no bajan. Un grupo con un solo producto y mínimo 1 ya sale elegido en la caja.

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
        bool sin_material "NUEVO: no baja nada"
        int categoria_id "CAMBIA: NULL en ingredientes"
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
        decimal costo_promedio "CAMBIA: 6 decimales"
    }
    inventario_movimientos {
        bigint id PK
        enum tipo "CAMBIA: + PRODUCCION"
        decimal cantidad
        decimal costo_unitario "CAMBIA: 6 decimales"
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
| Costo promedio con 6 decimales | Un gramo de sal cuesta 1.76 centavos. Con enteros se guardaría 2: 13 % de error. Las facturas siguen en centavos enteros |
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
    F->>R: material(productos y opciones de combos)
    R->>B: Lee recetas y costos
    R-->>F: Ingredientes sumados y costo de cada línea
    F->>B: Guarda la venta y sus líneas con costo
    F->>I: descontar(ingredientes de toda la factura)
    loop Cada ingrediente, de menor a mayor id
        I->>B: Baja existencia y anota el kárdex
    end
    F->>B: Confirma todo junto
    F-->>C: Factura emitida
```

- **Mismo orden siempre:** dos cajas que venden hamburguesas a la vez no se bloquean entre sí.
- **Si falta material, la venta no se detiene**, porque el plato ya se entregó. La existencia queda negativa y aparece en "Reponer".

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

| Pantalla | Dónde | Quién | Para qué |
|---|---|---|---|
| Recetas | Catálogo | Oficina central | Costo, costo % y para cuántos alcanza. Editor con costo al momento, copia de otra receta y carga desde Excel |
| Productos | Catálogo | Oficina central | Pregunta "Al vender" y, si se compra por caja, cuánto trae |
| Combos | Catálogo | Oficina central | Crear y editar. Muestra cuánto cuesta y qué baja |
| Ingredientes | Abastecimiento | Oficina central | Qué se compra, cómo viene y el mínimo. Carga desde Excel |
| Compras | Abastecimiento / Mi tienda | Gerente y central | Se compra por presentación: "Entran 48 lb a L 95.00 / lb" |
| Producción | Abastecimiento / Mi tienda | Gerente y central | Registrar tandas: bajan los ingredientes y sube la preparación |
| Inventario | Abastecimiento / Mi tienda | Gerente y central | Existencias en libras, onzas o unidades. Merma de un ingrediente o de un plato |
| Conteo físico | Abastecimiento / Mi tienda | Gerente y central | Se escribe lo que hay sin ver lo esperado; luego se revisa y se cierra |
| Costo de la comida | Tablero / Reporte de la tienda | Gerente y central | Costo %, merma y faltantes del período |
| Mesas | Ambos menús | Todos | "¿Ya se preparó o se sirvió?" al quitar un plato o cancelar. El cajero no ve costos |

La meta de costo es un parámetro (35 % al instalar): *Configuración → Parámetros*.

| Editor | Compra por caja | Conteo |
|---|---|---|
| ![Editor](capturas/recetas-editor.png) | ![Compra](capturas/recetas-compras.png) | ![Conteo](capturas/recetas-conteo.png) |

| Editor en celular | Quitar un plato | Conteo en celular |
|---|---|---|
| ![Editor](capturas/recetas-movil-editor.png) | ![Quitar](capturas/recetas-movil-mesas.png) | ![Conteo](capturas/recetas-movil-conteo.png) |

### Conteo físico

- Nadie ve la existencia del sistema mientras cuenta, para que no "cuadre" a la fuerza.
- Lo que se deja vacío no cambia.
- Lo escrito se guarda en el aparato por si se apaga.
- Al cerrar se aplica la diferencia que se revisó. Si se vendió algo entre la revisión y el cierre, esa venta no se pierde.

## 7. Errores que el sistema evita

| Situación | Qué hace |
|---|---|
| Se vuelve a importar el menú desde Excel sin la columna `controla_stock` | Conserva "Baja su receta" |
| El Excel del menú trae `controla_stock` = 1 en un plato que ya tiene receta | La receta se conserva. Para volver a la existencia se cambia en Productos |
| La salsa A lleva B, y B lleva A | Se rechaza al guardar |
| El mismo ingrediente dos veces en una receta | Se rechaza al guardar (también lo impide la base) |
| Se desactiva o se borra algo que es ingrediente de un plato | Se rechaza y dice de cuáles platos |
| Se intenta comprar un plato con receta | Se rechaza: se compran sus ingredientes |
| Un grupo de cajas cobra a la vez | Los ingredientes se bloquean siempre en el mismo orden |
| Plato sin receta | Se vende igual, queda marcado y no entra en el costo % |
| Un ingrediente aparece en la caja | No puede: caja, combos y promociones solo leen `tipo = 'VENTA'` |

## 8. Actualizar una instalación que ya existe

Haga un respaldo. Luego reemplace la carpeta y abra `iniciar.bat` (o `./iniciar.sh`): aplica [`005_recetas.sql`](../database/migraciones/005_recetas.sql) una sola vez. Si se corta a la mitad, al volver a abrirlo continúa.

Nada cambia al actualizar: los productos siguen bajando como antes hasta que usted les escriba una receta.

## 9. Qué se comprobó

En **MariaDB 10.4.32** (la de XAMPP), **MariaDB 10.11.14** y **MySQL 8.0.46**:

- 125 pruebas de integración, 30 de ellas de recetas.
- Actualizar una base con ventas, compras y mesas: ningún dato anterior cambió y las tablas quedaron iguales a las de una instalación nueva.
- Cuatro cajas cobrando 60 facturas a la vez con los mismos ingredientes: sin choques, y la carne y el pan bajaron exacto.

En el navegador se recorrió todo el proceso, de la carga en Excel al tablero de costos, y 16 pantallas de 390 a 1280 px de ancho.

## 10. Lo que falta

- Extras en la caja ("extra queso", "sin carne").
- Comanda a la impresora de cocina.
- Notas de crédito que devuelvan el material.

El diseño original navegable está en [`recetas/vistas.html`](recetas/vistas.html).
