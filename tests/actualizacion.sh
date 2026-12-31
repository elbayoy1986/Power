#!/usr/bin/env bash
# Prueba de database/actualizar.sql contra cada versión publicada del esquema (tomada del historial de git):
#   1. carga schema.sql + seed.sql de esa versión en una base de prueba
#   2. aplica actualizar.sql dos veces (la segunda no debe fallar ni cambiar nada)
#   3. compara la estructura con una instalación nueva de la versión actual y revisa que los datos sigan intactos
# Requiere mysql y mysqldump con un usuario que pueda crear bases (usa las bases pp_prueba_* y las borra al final).
# Uso: MYSQL_PWD=clave bash tests/actualizacion.sh [usuario]     ← cuando cambie el esquema, agregue el commit a VERSIONES
set -euo pipefail

VERSIONES=(a531bb9 ee96e9b 9866dbc)   # v1, v2 (caja, compras e inventario), v3 (restaurante)
usuario="${1:-root}"
raiz="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
sql() { mysql -u "$usuario" -N -B "$@"; }

cargar() { # base, archivos SQL de una versión (sin CREATE DATABASE ni USE)
    local base="$1"; shift
    sql -e "DROP DATABASE IF EXISTS $base; CREATE DATABASE $base CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
    cat "$@" | grep -vE '^(CREATE DATABASE|USE) ' | sql "$base"
}

# Huella de la estructura sin nombres autogenerados de restricciones ni comentarios
estructura() {
    sql information_schema <<SQL
SELECT CONCAT('COL ', TABLE_NAME, '.', COLUMN_NAME, ' #', ORDINAL_POSITION, ' ', COLUMN_TYPE, ' ', IS_NULLABLE, ' def=', IFNULL(COLUMN_DEFAULT, '-'), ' ', EXTRA, ' ', IFNULL(GENERATION_EXPRESSION, ''))
  FROM COLUMNS WHERE TABLE_SCHEMA = '$1' ORDER BY TABLE_NAME, ORDINAL_POSITION;
SELECT CONCAT('IDX ', TABLE_NAME, ' ', IF(NON_UNIQUE, 'idx', IF(INDEX_NAME = 'PRIMARY', 'pk', 'uniq')), ' (', GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX), ')')
  FROM STATISTICS WHERE TABLE_SCHEMA = '$1' GROUP BY TABLE_NAME, INDEX_NAME, NON_UNIQUE ORDER BY 1;
SELECT CONCAT('FK ', TABLE_NAME, '.', COLUMN_NAME, ' -> ', REFERENCED_TABLE_NAME, '.', REFERENCED_COLUMN_NAME)
  FROM KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = '$1' AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY 1;
SELECT CONCAT('FKRULE ', TABLE_NAME, ' -> ', REFERENCED_TABLE_NAME, ' del=', DELETE_RULE) FROM REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = '$1' ORDER BY 1;
SELECT CONCAT('VIEW ', TABLE_NAME) FROM VIEWS WHERE TABLE_SCHEMA = '$1' ORDER BY 1;
SQL
}

# Cada tabla de la copia de antes debe tener las mismas filas, mirando solo sus columnas originales
datos_intactos() {
    local antes="$1" despues="$2" t cols distintas
    for t in $(sql -e "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = '$antes' AND TABLE_TYPE = 'BASE TABLE'"); do
        cols=$(sql -e "SELECT GROUP_CONCAT(CONCAT('\`', COLUMN_NAME, '\`') ORDER BY ORDINAL_POSITION) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '$antes' AND TABLE_NAME = '$t'")
        distintas=$(sql -e "SELECT (SELECT COUNT(*) FROM $antes.$t) - (SELECT COUNT(*) FROM $despues.$t)
            + (SELECT COUNT(*) FROM (SELECT $cols FROM $antes.$t EXCEPT SELECT $cols FROM $despues.$t) x)")
        [ "$distintas" = "0" ] || { echo "  ✘ la tabla $t cambió sus datos"; return 1; }
    done
}

fallos=0
cargar pp_prueba_nueva "$raiz/database/schema.sql" "$raiz/database/seed.sql"
esperada="$(estructura pp_prueba_nueva)"
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT

for v in "${VERSIONES[@]}"; do
    git -C "$raiz" show "$v:database/schema.sql" > "$tmp/schema.sql"
    git -C "$raiz" show "$v:database/seed.sql" > "$tmp/seed.sql"
    cargar pp_prueba_vieja "$tmp/schema.sql" "$tmp/seed.sql"
    # Copia exacta para comparar los datos (cargarla de nuevo cambiaría fechas como cai.creado_en)
    sql -e "DROP DATABASE IF EXISTS pp_prueba_antes; CREATE DATABASE pp_prueba_antes CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
    mysqldump -u "$usuario" pp_prueba_vieja | sql pp_prueba_antes
    if sql pp_prueba_vieja < "$raiz/database/actualizar.sql" >/dev/null \
        && sql pp_prueba_vieja < "$raiz/database/actualizar.sql" >/dev/null \
        && [ "$(estructura pp_prueba_vieja)" = "$esperada" ] \
        && datos_intactos pp_prueba_antes pp_prueba_vieja; then
        echo "  ✔ desde $v: queda igual a una instalación nueva, sin perder datos, y repetirla no cambia nada"
    else
        echo "  ✘ desde $v"
        diff <(estructura pp_prueba_vieja) <(echo "$esperada") | head -20 || true
        fallos=$((fallos + 1))
    fi
done

sql -e "DROP DATABASE pp_prueba_nueva; DROP DATABASE pp_prueba_vieja; DROP DATABASE pp_prueba_antes;"
echo
[ $fallos = 0 ] && echo "${#VERSIONES[@]}/${#VERSIONES[@]} versiones se actualizan bien" || { echo "$fallos versiones con problemas"; exit 1; }
