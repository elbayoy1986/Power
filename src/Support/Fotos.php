<?php
declare(strict_types=1);

namespace App\Support;

use DomainException;

/**
 * Fotos de productos y combos para el menú QR (public/fotos).
 * Solo se aceptan imágenes reales (JPG, PNG o WebP); se reducen a 900 px y se vuelven a guardar,
 * así no queda nada escondido en el archivo y el menú carga rápido en el teléfono del cliente.
 */
final class Fotos
{
    public const MAX_BYTES = 6 * 1024 * 1024;
    private const LADO = 900;

    public static function carpeta(): string
    {
        return dirname(__DIR__, 2) . '/public/fotos';
    }

    /** ¿Vino una foto en este campo del formulario? */
    public static function subida(?array $archivo): bool
    {
        return is_array($archivo) && ($archivo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
    }

    /** Guarda la foto subida y devuelve el nombre del archivo. */
    public static function guardar(array $archivo): string
    {
        $error = $archivo['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE || ($archivo['size'] ?? 0) > self::MAX_BYTES) {
            throw new DomainException('La foto pesa demasiado (máximo 6 MB). Tómela con menos resolución o recórtela.');
        }
        if ($error !== UPLOAD_ERR_OK || !is_uploaded_file((string) ($archivo['tmp_name'] ?? ''))) {
            throw new DomainException('No se recibió la foto. Intente de nuevo.');
        }
        return self::desdeArchivo($archivo['tmp_name']);
    }

    /** Procesa una imagen del disco (también lo usan las pruebas). */
    public static function desdeArchivo(string $ruta): string
    {
        $info = @getimagesize($ruta);
        $tipos = [IMAGETYPE_JPEG => 'jpeg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
        if (!$info || !isset($tipos[$info[2]])) {
            throw new DomainException('La foto debe ser JPG, PNG o WebP.');
        }
        if ($info[0] * $info[1] > 40_000_000) {
            throw new DomainException('La foto es demasiado grande. Use una de menor resolución.');
        }
        if (!is_dir(self::carpeta()) && !@mkdir(self::carpeta(), 0755, true)) {
            throw new DomainException('No se pudo crear la carpeta de fotos (public/fotos).');
        }
        $nombre = bin2hex(random_bytes(10));

        if (!function_exists('imagecreatefromstring')) {
            // Servidor sin GD: se guarda la imagen ya validada, sin reducir
            $nombre .= '.' . ($tipos[$info[2]] === 'jpeg' ? 'jpg' : $tipos[$info[2]]);
            copy($ruta, self::carpeta() . '/' . $nombre) || throw new DomainException('No se pudo guardar la foto.');
            return $nombre;
        }

        $img = @imagecreatefromstring((string) file_get_contents($ruta));
        if (!$img) {
            throw new DomainException('La foto está dañada o no se puede leer.');
        }
        if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            // Fotos de teléfono: se respeta la orientación con que se tomaron
            $orientacion = (int) (@exif_read_data($ruta)['Orientation'] ?? 1);
            $giro = [3 => 180, 6 => -90, 8 => 90][$orientacion] ?? 0;
            if ($giro) {
                $img = imagerotate($img, $giro, 0) ?: $img;
            }
        }
        [$w, $h] = [imagesx($img), imagesy($img)];
        $escala = min(1, self::LADO / max($w, $h));
        $nw = max(1, (int) round($w * $escala));
        $nh = max(1, (int) round($h * $escala));
        $lienzo = imagecreatetruecolor($nw, $nh);
        imagefill($lienzo, 0, 0, imagecolorallocate($lienzo, 255, 255, 255)); // fondo blanco para PNG transparentes
        imagecopyresampled($lienzo, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
        $webp = function_exists('imagewebp');
        $nombre .= $webp ? '.webp' : '.jpg';
        $ok = $webp ? imagewebp($lienzo, self::carpeta() . '/' . $nombre, 80) : imagejpeg($lienzo, self::carpeta() . '/' . $nombre, 82);
        if (!$ok) {
            throw new DomainException('No se pudo guardar la foto.');
        }
        return $nombre;
    }

    public static function borrar(?string $nombre): void
    {
        if ($nombre && preg_match('/^[a-f0-9]{20}\.(jpg|png|webp|jpeg)$/', $nombre)) {
            @unlink(self::carpeta() . '/' . $nombre);
        }
    }

    /** Cambia (o quita) la foto de un producto o combo y borra la anterior. */
    public static function aplicar(\PDO $db, string $tabla, int $id, ?array $archivo, bool $quitar): ?string
    {
        if (!in_array($tabla, ['productos', 'combos'], true) || (!$quitar && !self::subida($archivo))) {
            return null;
        }
        $st = $db->prepare("SELECT imagen FROM $tabla WHERE id = ?");
        $st->execute([$id]);
        $anterior = $st->fetchColumn() ?: null;
        $nueva = $quitar ? null : self::guardar($archivo);
        $db->prepare("UPDATE $tabla SET imagen = ? WHERE id = ?")->execute([$nueva, $id]);
        self::borrar($anterior);
        return $nueva;
    }
}
