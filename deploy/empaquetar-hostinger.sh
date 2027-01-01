#!/usr/bin/env bash
# Arma el paquete listo para subir a Hostinger en paquete-hostinger/ (se guarda en git junto al código):
#   paquete-hostinger/subir-a-public_html.zip   -> se sube y se extrae dentro de public_html
#   paquete-hostinger/subir-a-public_html/      -> lo mismo sin comprimir
#   paquete-hostinger/actualizar-public_html.zip -> para un sitio que ya funciona: el mismo código SIN config/config.php
#   paquete-hostinger/base_de_datos/            -> instalar.sql (instalación nueva) y actualizar.sql (base que ya está en uso)
#                                                  cambios/*.sql (cada ajuste suelto, ya incluido en actualizar.sql)
#   paquete-hostinger/LEEME-HOSTINGER.md        -> la guía paso a paso
# Vuelva a ejecutarlo después de cada cambio en el código para que el paquete no quede desactualizado.
# Uso: bash deploy/empaquetar-hostinger.sh
set -euo pipefail

raiz="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
plantillas="$raiz/deploy/hostinger"
salida="$raiz/paquete-hostinger"
web="$salida/subir-a-public_html"
bd="$salida/base_de_datos"
version="$(git -C "$raiz" rev-parse --short HEAD 2>/dev/null || echo 'sin-git')"

rm -rf "${salida:?}"
mkdir -p "$web" "$bd"

# Código de la aplicación (sin pruebas, documentación ni configuración local)
cp -R "$raiz/public" "$raiz/src" "$raiz/views" "$web/"
# Las fotos que se subieron en este equipo no viajan: en el servidor están las del restaurante
find "$web/public/fotos" -type f ! -name .htaccess ! -name .gitkeep -delete 2>/dev/null || true
mkdir -p "$web/config"
cp "$raiz/config/config.example.php" "$web/config/"
cp "$plantillas/config.php" "$web/config/config.php"
cp "$plantillas/.htaccess" "$web/.htaccess"
for carpeta in src views config; do
    cp "$plantillas/denegar.htaccess" "$web/$carpeta/.htaccess"
done

# SQL para phpMyAdmin: Hostinger no permite CREATE DATABASE ni USE, la base se elige en phpMyAdmin
sin_base() { grep -vE '^(CREATE DATABASE|USE) ' "$1"; }
{
    echo "-- Power POS $version · instalación nueva para Hostinger (phpMyAdmin > su base > Importar)"
    echo "-- Incluye la estructura y los datos de demostración. Usuario: admin@power.hn / Power2026!"
    echo
    sin_base "$raiz/database/schema.sql"
    echo
    sin_base "$raiz/database/seed.sql"
} > "$bd/instalar.sql"
# Actualización para bases en uso: ya viene sin USE y sirve desde cualquier versión anterior
cp "$raiz/database/actualizar.sql" "$bd/actualizar.sql"
# Cambios sueltos (un solo ajuste a la base, para quien no quiere correr actualizar.sql completo)
if compgen -G "$raiz/database/cambios/*.sql" > /dev/null; then
  mkdir -p "$bd/cambios" && cp "$raiz"/database/cambios/*.sql "$bd/cambios/"
fi

cp "$raiz/docs/HOSTINGER.md" "$salida/LEEME-HOSTINGER.md"
echo "Power POS · código de la versión $version · generado $(date '+%Y-%m-%d %H:%M')" > "$salida/VERSION.txt"

# Validación rápida de sintaxis PHP si hay php disponible
if command -v php >/dev/null; then
    find "$web" -name '*.php' -print0 | xargs -0 -n1 php -l >/dev/null
fi

(cd "$web" && zip -qr -X "$salida/subir-a-public_html.zip" .)
# Sin config.php: al extraerlo sobre el sitio en uso no pisa la clave de la base de datos
(cd "$web" && zip -qr -X "$salida/actualizar-public_html.zip" . -x config/config.php)

echo "Listo ($version) en paquete-hostinger/:"
ls -lh "$salida" "$bd"
