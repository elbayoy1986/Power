# Publicar Power POS en Hostinger

Guía para subir el sistema a un plan de Hostinger con PHP (Premium, Business o Cloud) usando solo hPanel:
Administrador de archivos y phpMyAdmin. No hace falta SSH.

## 0. El paquete

Ya viene armado en la carpeta `paquete-hostinger/` del proyecto:

| Archivo | Para qué |
|---|---|
| `subir-a-public_html.zip` | El sitio. Se sube y se extrae dentro de `public_html` |
| `subir-a-public_html/` | Lo mismo sin comprimir, por si prefiere subir las carpetas |
| `actualizar-public_html.zip` | Para un sitio que ya funciona: el mismo código **sin** `config/config.php` (ver "Actualizar") |
| `base_de_datos/instalar.sql` | Instalación nueva: estructura + datos de demostración. Se importa en phpMyAdmin |
| `base_de_datos/actualizar.sql` | Base que ya está en uso: agrega lo nuevo sin tocar sus datos (ver paso 3) |
| `VERSION.txt` | De qué versión del código salió el paquete |

Si cambia el código, vuelva a generarlo para que no quede desactualizado:

```bash
bash deploy/empaquetar-hostinger.sh
```

Dentro del zip queda esta estructura. Solo `public/` se ve desde el navegador; el `.htaccess` de la raíz bloquea el resto:

```
public_html/
├── .htaccess        ← redirige todo a public/ y bloquea src/, views/ y config/
├── public/          ← index.php, api.php y assets/
├── src/
├── views/
└── config/
    └── config.php   ← aquí van los datos de su base de datos
```

## 1. Versión de PHP

hPanel → **Avanzado → Configuración de PHP** → elija **PHP 8.2** o superior.
La extensión `pdo_mysql` viene activada por defecto.

## 2. Crear la base de datos

hPanel → **Bases de datos → Administración** → cree una base nueva (por ejemplo `power`) con su usuario y clave.
Hostinger les agrega el prefijo de su cuenta: anote los nombres completos, por ejemplo
`u123456789_power` (base) y `u123456789_power` (usuario).

## 3. Importar las tablas

En la misma pantalla, junto a la base, haga clic en **Entrar a phpMyAdmin** → pestaña **Importar** →
seleccione `base_de_datos/instalar.sql` → **Importar**. Deben aparecer las tablas (`empresa`, `tiendas`, `usuarios`, `productos`…).

> `instalar.sql` no trae `CREATE DATABASE` ni `USE` porque Hostinger no los permite: la base es la que eligió en phpMyAdmin.

### ¿Ya tiene el sistema funcionando con datos? Use `actualizar.sql`, no `instalar.sql`

`instalar.sql` es solo para una base vacía. Si su base ya tiene tablas y datos (ventas, facturas, CAI):

1. **Respaldo primero**: phpMyAdmin → su base → **Exportar** → **Continuar**. Guarde el archivo.
2. phpMyAdmin → su base → **Importar** → `base_de_datos/actualizar.sql` → **Importar**.
3. Al final debe ver: *"Listo: Power POS quedó actualizado"*.

Qué hace `actualizar.sql`:
- Sirve desde **cualquier versión anterior**: revisa su base y agrega solo lo que le falta (tablas y columnas nuevas).
- **No borra ni cambia sus datos**. Lo único que agrega es la estación de cocina "Cocina", si no tiene ninguna.
  No crea mesas ni usuarios de prueba: el salón y los meseros los da de alta usted.
- **Se puede ejecutar más de una vez**: si se corta a medias, vuelva a importarlo.
- Si se equivocó de base, se detiene en la primera consulta ("empresa doesn't exist") sin cambiar nada.

Después suba el código nuevo como se explica en [Actualizar un sitio que ya funciona](#actualizar-un-sitio-que-ya-funciona).

## 4. Subir los archivos

hPanel → **Archivos → Administrador de archivos** → abra `public_html`:

1. Borre `default.php` (la página de bienvenida de Hostinger).
2. Suba `subir-a-public_html.zip`.
3. Clic derecho sobre el zip → **Extraer** → en el destino deje `.` (la misma carpeta `public_html`).
4. Borre el zip.

Revise que exista `public_html/.htaccess`. Si no lo ve, active "Mostrar archivos ocultos" en el Administrador de archivos.

## 5. Conectar la base de datos

En el Administrador de archivos abra `public_html/config/config.php` → **Editar** y reemplace los tres valores:

```php
'dsn'  => 'mysql:host=localhost;port=3306;dbname=u123456789_power;charset=utf8mb4',
'user' => 'u123456789_power',
'pass' => 'la clave que puso en el paso 2',
```

En Hostinger el host siempre es `localhost`.

## 6. HTTPS

hPanel → **Seguridad → SSL** → instale el certificado gratuito y active **Forzar HTTPS**.

## 7. Entrar

Abra `https://su-dominio.com` e ingrese con **admin@power.hn / Power2026!**
(misma clave: cajero `caja1@power.hn`, meseros `mesero1@power.hn` y `mesero2@power.hn`, cocina `cocina1@power.hn`).

**Cambie esas claves de inmediato:** son públicas porque vienen en el repositorio.
Los CAI de demostración son ficticios: registre los suyos en **CAI** antes de facturar.

Compruebe también que la protección funciona: `https://su-dominio.com/config/config.php` debe responder **403 Prohibido**.

## Actualizar un sitio que ya funciona

Use este orden: primero la base y luego el código. El código anterior sigue funcionando con la base actualizada,
así que el sitio no se cae mientras sube los archivos.

1. **Respaldo**: phpMyAdmin → su base → **Exportar**. En el Administrador de archivos, comprima `public_html`
   y descárguelo (Hostinger además guarda respaldos automáticos en **Archivos → Respaldos**).
2. **Base de datos**: phpMyAdmin → su base → **Importar** → `base_de_datos/actualizar.sql` (ver paso 3).
3. **Código**: Administrador de archivos → `public_html` → suba `actualizar-public_html.zip` → **Extraer** en `.` y
   acepte reemplazar los archivos. Este zip **no trae** `config/config.php`, así que su clave de la base se conserva.
   **No use** `subir-a-public_html.zip` para actualizar: ese sí trae un `config.php` de ejemplo y lo reemplazaría.
4. Borre el zip y entre al sistema. Las opciones nuevas (`propina_sugerida`, `comandas_mostrador`) funcionan con
   sus valores por defecto aunque su `config.php` no las tenga.

### Activar el menú QR (módulo adicional)
1. Importe el cambio de la base (`base_de_datos/cambios/2027-01-menu-qr-y-notificaciones.sql`, o `actualizar.sql`).
2. En el Administrador de archivos abra `public_html/config/config.php` y agregue antes del `];` final:
   ```php
       'menu_qr' => 2, // 0 = apagado, 1 = solo ver el menú, 2 = menú y pedidos desde la mesa
   ```
3. Active el SSL (paso 6): las notificaciones al teléfono no funcionan sin `https://`.
4. Entre como administrador → **Configuración → Menú QR** → **Imprimir códigos**, y pegue cada uno en su mesa.
5. Cada mesero entra desde su teléfono y toca **Notificaciones → Activar** (en iPhone, primero "Agregar a inicio").

Las fotos que suban en Productos y Combos quedan en `public_html/public/fotos`. Los zips de actualización no
las borran.

## Problemas comunes

| Síntoma | Causa probable | Solución |
|---|---|---|
| Error 500 o pantalla en blanco | PHP menor a 8.2 | Paso 1 |
| `could not find driver` | Falta `pdo_mysql` | Configuración de PHP → Extensiones → active `pdo_mysql` |
| `Access denied for user` | Usuario o clave incorrectos | Revise `config/config.php`; puede cambiar la clave en hPanel → Bases de datos |
| `Unknown database` | Nombre de base sin el prefijo `u123…_` | Use el nombre completo que muestra hPanel |
| `Table … doesn't exist` | No se importó el SQL | Paso 3 |
| Las notificaciones no se activan | El sitio abre con `http://` | Paso 6 (SSL). En iPhone, además, "Agregar a inicio" |
| "No se pudo guardar la foto" | La carpeta `public/fotos` no existe o no tiene permiso de escritura | Créela en el Administrador de archivos (permisos 755) |
| Se ve el listado de carpetas o un 404 | Falta el `.htaccess` (en Mac queda oculto al comprimir a mano) | Use el zip generado por el script, o súbalo desde `deploy/hostinger/.htaccess` |

## Instalar en un subdominio o subcarpeta

Funciona igual: extraiga el zip en la carpeta del subdominio (por ejemplo `public_html/caja/`)
y abra `https://su-dominio.com/caja/`. Todas las rutas del sistema son relativas.
