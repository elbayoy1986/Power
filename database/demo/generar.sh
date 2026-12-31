#!/usr/bin/env bash
# Genera datos de demostración a partir de un respaldo de phpMyAdmin de la base que se va a presentar.
#
#   MYSQL_USER=root MYSQL_PWD=clave bash database/demo/generar.sh respaldo.sql [desde] [hasta]
#
# Requiere en esta máquina: MariaDB o MySQL (usuario que pueda crear bases), php y faketime.
# Resultado: database/demo/datos_demo.sql.gz, para importar en phpMyAdmin sobre ESA MISMA base.
# Pasos: carga el respaldo en dos bases locales, simula cada día con los servicios del sistema,
# exporta la diferencia y la comprueba importándola sobre otra copia del respaldo.
set -euo pipefail

respaldo="${1:?Indique el respaldo .sql de phpMyAdmin}"
desde="${2:-2026-11-01}"
hasta="${3:-2026-12-31}"
aqui="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
raiz="$(cd "$aqui/../.." && pwd)"
export MYSQL_USER="${MYSQL_USER:-root}" MYSQL_PWD="${MYSQL_PWD:-}"
sql() { mysql -u "$MYSQL_USER" "$@"; }
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT

# MariaDB 12 numera las llaves foráneas por tabla (`1`, `2`…); se les da nombre único para cargarlas en versiones anteriores
python3 -I - "$respaldo" "$tmp/respaldo.sql" <<'PY'
import re, sys
tabla = None
with open(sys.argv[1], encoding='utf-8') as f, open(sys.argv[2], 'w', encoding='utf-8') as out:
    for linea in f:
        m = re.match(r'ALTER TABLE `(\w+)`', linea)
        if m:
            tabla = m.group(1)
        out.write(re.sub(r'ADD CONSTRAINT `(\d+)` FOREIGN KEY', lambda x: f'ADD CONSTRAINT `{tabla}_fk_{x.group(1)}` FOREIGN KEY', linea))
PY

cargar() {
    sql -e "DROP DATABASE IF EXISTS $1; CREATE DATABASE $1 CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
    sql "$1" < "$tmp/respaldo.sql"
}
cargar pp_demo_original
cargar pp_demo_trabajo
echo "Respaldo cargado."

export DB_DSN="mysql:host=127.0.0.1;dbname=pp_demo_trabajo;charset=utf8mb4" DB_USER="$MYSQL_USER" DB_PASS="$MYSQL_PWD"
faketime -f "@$desde 13:00:00" php "$aqui/generar_demo.php" preparar "$desde"
d="$desde"
while [[ "$d" < "$hasta" || "$d" == "$hasta" ]]; do
    faketime -f "@$d 18:00:00" php "$aqui/generar_demo.php" dia "$d"
    d="$(date -d "$d + 1 day" +%F)"
done
php "$aqui/generar_demo.php" finalizar

php "$aqui/exportar_demo.php" pp_demo_original pp_demo_trabajo > "$aqui/datos_demo.sql"

# Comprobación: el SQL importado sobre el respaldo debe dar exactamente la base generada
cargar pp_demo_verificacion
sql pp_demo_verificacion < "$aqui/datos_demo.sql" > /dev/null
for t in $(sql -N -e "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'pp_demo_trabajo' AND TABLE_TYPE = 'BASE TABLE'"); do
    cols=$(sql -N -e "SELECT GROUP_CONCAT(CONCAT('\`', COLUMN_NAME, '\`') ORDER BY ORDINAL_POSITION) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = 'pp_demo_trabajo' AND TABLE_NAME = '$t' AND EXTRA NOT LIKE '%GENERATED%'")
    dif=$(sql -N -e "SELECT (SELECT COUNT(*) FROM (SELECT $cols FROM pp_demo_trabajo.$t EXCEPT SELECT $cols FROM pp_demo_verificacion.$t) a)
        + (SELECT COUNT(*) FROM (SELECT $cols FROM pp_demo_verificacion.$t EXCEPT SELECT $cols FROM pp_demo_trabajo.$t) b)")
    [ "$dif" = "0" ] || { echo "✘ $t no quedó igual al importar ($dif filas distintas)"; exit 1; }
done
echo "✔ Importado sobre el respaldo queda idéntico a la base generada."
if sql pp_demo_verificacion < "$aqui/datos_demo.sql" > /dev/null 2>&1; then
    echo "✘ Una segunda importación debió detenerse en la comprobación"; exit 1
fi
echo "✔ Una segunda importación se detiene sin cambiar nada."

gzip -9 -f -k "$aqui/datos_demo.sql"
ls -lh "$aqui"/datos_demo.sql*
