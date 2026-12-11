<?php
/**
 * includes/notify_filter.php — Filtro de notificaciones anti-saturación.
 *
 * REGLAS DE ORO (diseño acordado con el usuario):
 * - JAMÁS bloquea una petición, un pago o una IP.
 * - Solo decide si una NOTIFICACIÓN a Telegram se envía o se filtra.
 * - No existe lista negra ni baneos.
 * - Todo es configurable desde admin/config.json (sección "filtro_notis").
 * - Si el filtro está apagado, deja pasar TODO (comportamiento actual).
 */

function nf_config(): array {
    $defaults = [
        'activo'               => true,
        'antiduplicado_min'    => 2,   // misma IP + mismo evento + mismos datos
        'tope_ip_hora'         => 12,  // notificaciones máx por IP por hora
        'silencio_min'         => 30,  // minutos de modo silencioso al pasar el tope
        'alerta_resumen'       => true, // aviso ⚠️ a Telegram cuando una IP se silencia
        'escudo_global'        => true, // pausa global ante ataque masivo
        'escudo_eventos_min'   => 60,  // eventos/min en todo el sitio para activar escudo
        'escudo_pausa_min'     => 10,  // minutos de pausa global
    ];
    $cfgFile = __DIR__ . '/../admin/config.json';
    if (file_exists($cfgFile)) {
        $saved = json_decode((string)@file_get_contents($cfgFile), true);
        if (is_array($saved) && isset($saved['filtro_notis']) && is_array($saved['filtro_notis'])) {
            return array_merge($defaults, $saved['filtro_notis']);
        }
    }
    return $defaults;
}

function nf_dir(): string {
    $dir = __DIR__ . '/../data/filtro';
    if (!is_dir($dir)) { @mkdir($dir, 0777, true); @chmod($dir, 0777); }
    return $dir;
}

function nf_client_ip(): string {
    $raw = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    $ip = trim(explode(',', (string)$raw)[0]);
    return $ip !== '' ? $ip : '0.0.0.0';
}

function nf_log(string $tipo, string $detalle): void {
    $file = nf_dir() . '/registro.log';
    $line = date('Y-m-d H:i:s') . ' | ' . $tipo . ' | ' . nf_client_ip() . ' | ' . mb_substr($detalle, 0, 200) . "\n";
    @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
    // Mantener el log acotado (~2000 líneas)
    if (filesize($file) > 300000) {
        $lines = file($file, FILE_IGNORE_NEW_LINES) ?: [];
        @file_put_contents($file, implode("\n", array_slice($lines, -1000)) . "\n", LOCK_EX);
    }
}

/** Lista de IPs actualmente silenciadas: [ip => timestamp_fin] */
function nf_silenciadas(): array {
    $file = nf_dir() . '/silenciadas.json';
    $list = file_exists($file) ? json_decode((string)@file_get_contents($file), true) : [];
    if (!is_array($list)) $list = [];
    $now = time();
    $changed = false;
    foreach ($list as $ip => $hasta) {
        if ($now >= (int)$hasta) { unset($list[$ip]); $changed = true; }
    }
    if ($changed) @file_put_contents($file, json_encode($list), LOCK_EX);
    return $list;
}

function nf_silenciar(string $ip, int $minutos): void {
    $list = nf_silenciadas();
    $list[$ip] = time() + ($minutos * 60);
    @file_put_contents(nf_dir() . '/silenciadas.json', json_encode($list), LOCK_EX);
}

function nf_reactivar(string $ip): bool {
    $file = nf_dir() . '/silenciadas.json';
    $list = nf_silenciadas();
    if (isset($list[$ip])) {
        unset($list[$ip]);
        @file_put_contents($file, json_encode($list), LOCK_EX);
        nf_log('REACTIVADA', $ip . ' reactivada manualmente');
        return true;
    }
    return false;
}

/** Escudo global: pausa TODAS las notis si hay ataque masivo */
function nf_escudo_activo(): bool {
    $file = nf_dir() . '/escudo.json';
    if (!file_exists($file)) return false;
    $d = json_decode((string)@file_get_contents($file), true);
    return is_array($d) && time() < (int)($d['hasta'] ?? 0);
}

/**
 * Decisión principal: ¿esta notificación se envía o se filtra?
 * Devuelve ['enviar' => bool, 'motivo' => string, 'alerta' => string|null]
 * 'alerta' es un mensaje de resumen que debe enviarse UNA vez (actividad sospechosa).
 */
function nf_evaluar(string $accion, string $detalle = ''): array {
    $cfg = nf_config();
    if (empty($cfg['activo'])) {
        return ['enviar' => true, 'motivo' => 'filtro_apagado', 'alerta' => null];
    }

    $ip = nf_client_ip();
    $now = time();

    // 0. Escudo global activo → todo filtrado
    if (!empty($cfg['escudo_global']) && nf_escudo_activo()) {
        nf_log('FILTRADO_ESCUDO', $accion);
        return ['enviar' => false, 'motivo' => 'escudo_global', 'alerta' => null];
    }

    // 1. IP silenciada → filtrar (sus pagos NO se tocan, solo notis)
    $silenciadas = nf_silenciadas();
    if (isset($silenciadas[$ip])) {
        nf_log('FILTRADO_SILENCIADA', $accion . ' | ' . $detalle);
        return ['enviar' => false, 'motivo' => 'ip_silenciada', 'alerta' => null];
    }

    // 2. Anti-duplicado: misma IP + acción + detalle dentro de N minutos
    $hashEvento = md5($ip . '|' . $accion . '|' . $detalle);
    $dupFile = nf_dir() . '/dup_' . $hashEvento . '.txt';
    $ventana = (int)$cfg['antiduplicado_min'] * 60;
    if (file_exists($dupFile) && ($now - (int)@file_get_contents($dupFile)) < $ventana) {
        nf_log('FILTRADO_DUPLICADO', $accion . ' | ' . $detalle);
        return ['enviar' => false, 'motivo' => 'duplicado', 'alerta' => null];
    }
    @file_put_contents($dupFile, (string)$now, LOCK_EX);

    // 3. Tope por IP por hora
    $ipFile = nf_dir() . '/ip_' . md5($ip) . '.json';
    $ipData = ['count' => 0, 'reset' => $now + 3600, 'primera' => $now];
    if (file_exists($ipFile)) {
        $stored = json_decode((string)@file_get_contents($ipFile), true);
        if (is_array($stored) && $now < (int)($stored['reset'] ?? 0)) $ipData = $stored;
    }
    $ipData['count']++;
    @file_put_contents($ipFile, json_encode($ipData), LOCK_EX);

    if ($ipData['count'] > (int)$cfg['tope_ip_hora']) {
        nf_silenciar($ip, (int)$cfg['silencio_min']);
        nf_log('SILENCIADA', $ip . ' superó el tope (' . $ipData['count'] . '/hora)');
        $alerta = null;
        if (!empty($cfg['alerta_resumen'])) {
            $mins = max(1, round(($now - $ipData['primera']) / 60));
            $alerta = "⚠️ <b>ACTIVIDAD SOSPECHOSA</b>\n"
                . "🌐 IP <code>{$ip}</code> generó {$ipData['count']}+ eventos en {$mins} min\n"
                . "📌 Último: " . mb_substr($accion . ' ' . $detalle, 0, 80) . "\n"
                . "🔇 Silenciada {$cfg['silencio_min']} min — sus pagos siguen activos\n"
                . "🔊 Reactivar: /admin → Filtro de notificaciones";
        }
        return ['enviar' => false, 'motivo' => 'tope_superado', 'alerta' => $alerta];
    }

    // 4. Escudo global: conteo de eventos del último minuto
    if (!empty($cfg['escudo_global'])) {
        $globalFile = nf_dir() . '/global.json';
        $g = ['count' => 0, 'reset' => $now + 60];
        if (file_exists($globalFile)) {
            $stored = json_decode((string)@file_get_contents($globalFile), true);
            if (is_array($stored) && $now < (int)($stored['reset'] ?? 0)) $g = $stored;
        }
        $g['count']++;
        @file_put_contents($globalFile, json_encode($g), LOCK_EX);

        if ($g['count'] > (int)$cfg['escudo_eventos_min']) {
            $hasta = $now + ((int)$cfg['escudo_pausa_min'] * 60);
            @file_put_contents(nf_dir() . '/escudo.json', json_encode(['hasta' => $hasta]), LOCK_EX);
            nf_log('ESCUDO_ACTIVADO', $g['count'] . ' eventos/min — pausa global ' . $cfg['escudo_pausa_min'] . ' min');
            $alerta = "🚨 <b>ATAQUE MASIVO DETECTADO</b>\n"
                . "📊 {$g['count']} eventos en el último minuto\n"
                . "⏸️ Notificaciones pausadas {$cfg['escudo_pausa_min']} min\n"
                . "✅ Los pagos y el sitio siguen funcionando normal\n"
                . "▶️ Reanudar antes: /admin → Filtro de notificaciones";
            return ['enviar' => false, 'motivo' => 'escudo_activado', 'alerta' => $alerta];
        }
    }

    return ['enviar' => true, 'motivo' => 'permitido', 'alerta' => null];
}
