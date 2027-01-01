<?php
declare(strict_types=1);

namespace App\Support;

use DomainException;
use PDO;
use RuntimeException;

/**
 * Notificaciones al teléfono con la pantalla apagada (Web Push estándar, sin servicios de terceros que contratar).
 *
 * El servidor solo manda un "toque" vacío al servicio de push del navegador (Google, Mozilla, Apple), firmado con
 * las claves VAPID del sistema. Al recibirlo, el teléfono pregunta a Power POS qué avisos tiene (con la clave de su
 * suscripción) y los muestra. Como el toque no lleva contenido, no hay nada que cifrar ni datos del restaurante
 * viajando por esos servicios.
 */
final class PushService
{
    /** Solo se envía a los servicios de push de los navegadores (nunca a una dirección cualquiera). */
    public const HOSTS = ['fcm.googleapis.com', 'android.googleapis.com', '.push.services.mozilla.com', '.notify.windows.com', '.push.apple.com'];

    public function __construct(private PDO $db, private array $hostsPermitidos = self::HOSTS)
    {
    }

    /** Clave pública que el navegador necesita para suscribirse. Las claves se crean solas la primera vez. */
    public function clavePublica(): string
    {
        return $this->claves()['publica'];
    }

    /** Guarda (o renueva) la suscripción de este equipo. Devuelve la clave con que el equipo leerá sus avisos. */
    public function suscribir(int $usuarioId, ?int $tiendaId, array $sub, string $agente, string $origen): string
    {
        $endpoint = (string) ($sub['endpoint'] ?? '');
        $p256dh = (string) ($sub['keys']['p256dh'] ?? '');
        $auth = (string) ($sub['keys']['auth'] ?? '');
        if (!preg_match('~^https://~', $endpoint) || strlen($endpoint) > 600 || !$this->permitido($endpoint)
            || !preg_match('/^[A-Za-z0-9_-]{80,100}={0,2}$/', $p256dh) || !preg_match('/^[A-Za-z0-9_-]{16,30}={0,2}$/', $auth)) {
            throw new DomainException('Este navegador no entregó una suscripción válida para notificaciones.');
        }
        if (preg_match('~^https://[^/\s]+$~', $origen)) {
            $this->db->prepare('INSERT INTO ajustes (clave, valor) VALUES (?, ?) ON DUPLICATE KEY UPDATE valor = VALUES(valor)')->execute(['push_contacto', $origen]);
        }
        // El mismo equipo puede cambiar de usuario (tableta compartida): los avisos van a quien entró de último.
        // La clave del equipo se mantiene para que el teléfono no la pierda.
        $hash = hash('sha256', $endpoint);
        $this->db->prepare(
            'INSERT INTO push_suscripciones (usuario_id, tienda_id, clave, endpoint, endpoint_hash, p256dh, auth, agente) VALUES (?,?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE usuario_id = VALUES(usuario_id), tienda_id = VALUES(tienda_id),
                                     p256dh = VALUES(p256dh), auth = VALUES(auth), agente = VALUES(agente)'
        )->execute([$usuarioId, $tiendaId, bin2hex(random_bytes(16)), $endpoint, $hash, $p256dh, $auth, mb_substr($agente, 0, 150)]);
        $st = $this->db->prepare('SELECT clave FROM push_suscripciones WHERE endpoint_hash = ?');
        $st->execute([$hash]);
        return (string) $st->fetchColumn();
    }

    /** Prueba al activar: el próximo aviso que lea este usuario dice "Notificaciones activadas". */
    public function probar(int $usuarioId): int
    {
        $this->db->prepare('INSERT INTO ajustes (clave, valor) VALUES (?, NOW()) ON DUPLICATE KEY UPDATE valor = NOW()')->execute(['push_prueba_' . $usuarioId]);
        return $this->avisar([$usuarioId]);
    }

    public function tomarPrueba(int $usuarioId): bool
    {
        $st = $this->db->prepare("DELETE FROM ajustes WHERE clave = ? AND valor >= NOW() - INTERVAL 5 MINUTE");
        $st->execute(['push_prueba_' . $usuarioId]);
        return $st->rowCount() > 0;
    }

    public function quitar(string $endpoint): void
    {
        $this->db->prepare('DELETE FROM push_suscripciones WHERE endpoint_hash = ?')->execute([hash('sha256', $endpoint)]);
    }

    /** Usuario y tienda dueños de una clave de suscripción (para leer avisos sin sesión). */
    public function porClave(string $clave): ?array
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $clave)) {
            return null;
        }
        $st = $this->db->prepare(
            'SELECT u.id, u.nombre, u.rol, COALESCE(s.tienda_id, u.tienda_id) AS tienda_id
             FROM push_suscripciones s JOIN usuarios u ON u.id = s.usuario_id WHERE s.clave = ? AND u.activo = 1'
        );
        $st->execute([$clave]);
        $u = $st->fetch();
        return $u ? ['id' => (int) $u['id'], 'rol' => $u['rol'], 'nombre' => $u['nombre'], 'tienda_id' => $u['tienda_id'] !== null ? (int) $u['tienda_id'] : null] : null;
    }

    public function suscripciones(int $usuarioId): int
    {
        $st = $this->db->prepare('SELECT COUNT(*) FROM push_suscripciones WHERE usuario_id = ?');
        $st->execute([$usuarioId]);
        return (int) $st->fetchColumn();
    }

    /**
     * Despierta los teléfonos de esos usuarios. Nunca frena la operación: si el servicio de push no contesta en
     * 4 segundos se sigue de largo. Las suscripciones que el navegador ya dio de baja se borran.
     * @return int envíos aceptados
     */
    public function avisar(array $usuarioIds): int
    {
        $usuarioIds = array_values(array_unique(array_filter(array_map('intval', $usuarioIds))));
        if (!$usuarioIds || !function_exists('curl_multi_init')) {
            return 0;
        }
        $subs = $this->db->query('SELECT id, endpoint FROM push_suscripciones WHERE usuario_id IN (' . implode(',', $usuarioIds) . ')')->fetchAll();
        $subs = array_filter($subs, fn ($s) => $this->permitido($s['endpoint']));
        if (!$subs) {
            return 0;
        }
        try {
            $claves = $this->claves();
        } catch (RuntimeException) {
            return 0;
        }

        $multi = curl_multi_init();
        $handles = [];
        $firmas = [];
        foreach ($subs as $s) {
            $p = parse_url($s['endpoint']);
            $aud = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
            $firmas[$aud] ??= $this->jwt($aud, $claves['privada']);
            $h = curl_init($s['endpoint']);
            curl_setopt_array($h, [
                CURLOPT_POST => true, CURLOPT_POSTFIELDS => '', CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 4,
                CURLOPT_HTTPHEADER => ['TTL: 600', 'Urgency: high', 'Content-Length: 0',
                    'Authorization: vapid t=' . $firmas[$aud] . ', k=' . $claves['publica']],
            ]);
            curl_multi_add_handle($multi, $h);
            $handles[(int) $s['id']] = $h;
        }
        do {
            $estado = curl_multi_exec($multi, $activos);
            if ($activos) {
                curl_multi_select($multi, 0.5);
            }
        } while ($activos && $estado === CURLM_OK);

        $ok = 0;
        foreach ($handles as $id => $h) {
            $codigo = (int) curl_getinfo($h, CURLINFO_HTTP_CODE);
            if ($codigo >= 200 && $codigo < 300) {
                $ok++;
                $this->db->prepare('UPDATE push_suscripciones SET ultimo_envio = NOW() WHERE id = ?')->execute([$id]);
            } elseif ($codigo === 404 || $codigo === 410) {
                $this->db->prepare('DELETE FROM push_suscripciones WHERE id = ?')->execute([$id]); // el teléfono las desactivó
            }
            curl_multi_remove_handle($multi, $h);
            curl_close($h);
        }
        curl_multi_close($multi);
        return $ok;
    }

    // ---------- VAPID ----------

    /** @return array{privada:string, publica:string} privada en PEM, pública en base64url (punto sin comprimir) */
    private function claves(): array
    {
        $guardadas = $this->db->query("SELECT valor FROM ajustes WHERE clave = 'push_vapid'")->fetchColumn();
        if ($guardadas && ($k = json_decode($guardadas, true))) {
            return $k;
        }
        $par = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        if (!$par || !openssl_pkey_export($par, $pem)) {
            throw new RuntimeException('El servidor no pudo crear las claves de notificaciones (OpenSSL).');
        }
        $ec = openssl_pkey_get_details($par)['ec'];
        $publica = self::b64("\x04" . str_pad($ec['x'], 32, "\0", STR_PAD_LEFT) . str_pad($ec['y'], 32, "\0", STR_PAD_LEFT));
        // Si dos peticiones las crean a la vez, queda la primera y ambas usan esa
        $this->db->prepare("INSERT IGNORE INTO ajustes (clave, valor) VALUES ('push_vapid', ?)")
            ->execute([json_encode(['privada' => $pem, 'publica' => $publica])]);
        return json_decode((string) $this->db->query("SELECT valor FROM ajustes WHERE clave = 'push_vapid'")->fetchColumn(), true);
    }

    private function jwt(string $aud, string $pem): string
    {
        $contacto = $GLOBALS['config']['url_publica'] ?? null
            ?: $this->db->query("SELECT valor FROM ajustes WHERE clave = 'push_contacto'")->fetchColumn()
            ?: 'mailto:avisos@powerpos.hn';
        $datos = self::b64(json_encode(['typ' => 'JWT', 'alg' => 'ES256'])) . '.'
            . self::b64(json_encode(['aud' => $aud, 'exp' => time() + 12 * 3600, 'sub' => $contacto], JSON_UNESCAPED_SLASHES));
        openssl_sign($datos, $der, $pem, OPENSSL_ALGO_SHA256);
        return $datos . '.' . self::b64(self::derARaw($der));
    }

    /** OpenSSL firma en DER (SEQUENCE de dos INTEGER); JWT pide r y s pegados, 32 bytes cada uno. */
    public static function derARaw(string $der): string
    {
        $pos = 2 + ((ord($der[1]) & 0x80) ? (ord($der[1]) & 0x7f) : 0);
        $partes = '';
        for ($i = 0; $i < 2; $i++) {
            $largo = ord($der[$pos + 1]);
            $entero = ltrim(substr($der, $pos + 2, $largo), "\0");
            $partes .= str_pad($entero, 32, "\0", STR_PAD_LEFT);
            $pos += 2 + $largo;
        }
        return $partes;
    }

    public static function b64(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    private function permitido(string $endpoint): bool
    {
        $host = strtolower((string) parse_url($endpoint, PHP_URL_HOST));
        foreach ($this->hostsPermitidos as $h) {
            if ($host === $h || ($h[0] === '.' && str_ends_with($host, $h))) {
                return true;
            }
        }
        return false;
    }
}
