<?php
/**
 * Trilha de auditoria do módulo.
 *
 * gam_evento é append-only: não há UPDATE nem DELETE no código do módulo.
 * Correções são registradas como um novo evento.
 */

if (!function_exists('gam_json_canonico')) {
    /**
     * JSON com chaves ordenadas, para hash reproduzível.
     */
    function gam_json_canonico($dados): string
    {
        $ordenar = function ($valor) use (&$ordenar) {
            if (is_array($valor)) {
                $ehLista = array_keys($valor) === range(0, count($valor) - 1);
                if (!$ehLista) {
                    ksort($valor);
                }
                foreach ($valor as $k => $v) {
                    $valor[$k] = $ordenar($v);
                }
            }
            return $valor;
        };
        return json_encode($ordenar($dados), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}

if (!function_exists('gam_hash')) {
    function gam_hash($dados): string
    {
        return hash("sha256", gam_json_canonico($dados));
    }
}

if (!function_exists('gam_evento_ip')) {
    function gam_evento_ip(): string
    {
        $ip = strval($_SERVER["REMOTE_ADDR"] ?? "");
        $forwarded = strval($_SERVER["HTTP_X_FORWARDED_FOR"] ?? "");
        if ($forwarded !== "") {
            $partes = explode(",", $forwarded);
            $ip = trim($partes[0]);
        }
        return substr($ip, 0, 45);
    }
}

if (!function_exists('gam_evento_registrar')) {
    /**
     * Registra um evento de auditoria.
     *
     * Opções: apuracao_id, item_id, ator, antes, depois, user_id.
     */
    function gam_evento_registrar(string $tipo, array $opcoes = []): bool
    {
        $tipo = trim($tipo);
        if ($tipo === "") {
            return false;
        }

        $apuracaoId = intval($opcoes["apuracao_id"] ?? 0);
        $itemId = intval($opcoes["item_id"] ?? 0);
        $ator = trim(strval($opcoes["ator"] ?? gam_usuario_nome()));
        $userId = intval($opcoes["user_id"] ?? gam_usuario_id());
        $antes = $opcoes["antes"] ?? null;
        $depois = $opcoes["depois"] ?? null;
        $antesJson = $antes === null ? null : gam_json_canonico($antes);
        $depoisJson = $depois === null ? null : gam_json_canonico($depois);
        $ip = gam_evento_ip();
        $userAgent = substr(strval($_SERVER["HTTP_USER_AGENT"] ?? ""), 0, 1000);
        // Usa a hora do banco/servidor, igual às demais datas do módulo (NOW()).
        $rsAgora = query("SELECT NOW() AS agora");
        $data = $rsAgora ? trim(strval(mysqli_fetch_assoc($rsAgora)["agora"] ?? "")) : "";
        if ($data === "") {
            $data = date("Y-m-d H:i:s");
        }
        $hash = hash("sha256", gam_json_canonico([
            "tipo" => $tipo,
            "apuracao" => $apuracaoId,
            "item" => $itemId,
            "ator" => $ator,
            "antes" => $antesJson,
            "depois" => $depoisJson,
            "data" => $data,
            "nonce" => bin2hex(random_bytes(8)),
        ]));

        query(
            "INSERT INTO gam_evento
                (gev_nb_apuracao, gev_nb_item, gev_tx_tipo, gev_tx_ator, gev_nb_user,
                 gev_tx_antesJson, gev_tx_depoisJson, gev_tx_ip, gev_tx_userAgent, gev_tx_hash, gev_dt_data)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            "iississssss",
            [$apuracaoId, $itemId, $tipo, $ator, $userId, $antesJson, $depoisJson, $ip, $userAgent, $hash, $data]
        );
        return gam_sql_erro() === "";
    }
}

if (!function_exists('gam_evento_listar')) {
    function gam_evento_listar(int $apuracaoId = 0, int $itemId = 0, int $limite = 100): array
    {
        $limite = max(1, min(500, $limite));
        if ($apuracaoId > 0 && $itemId > 0) {
            $rs = query(
                "SELECT * FROM gam_evento WHERE gev_nb_apuracao = ? AND gev_nb_item = ? ORDER BY gev_nb_id DESC LIMIT {$limite}",
                "ii",
                [$apuracaoId, $itemId]
            );
        } elseif ($apuracaoId > 0) {
            $rs = query(
                "SELECT * FROM gam_evento WHERE gev_nb_apuracao = ? ORDER BY gev_nb_id DESC LIMIT {$limite}",
                "i",
                [$apuracaoId]
            );
        } else {
            $rs = query("SELECT * FROM gam_evento ORDER BY gev_nb_id DESC LIMIT {$limite}");
        }
        return $rs ? mysqli_fetch_all($rs, MYSQLI_ASSOC) : [];
    }
}
