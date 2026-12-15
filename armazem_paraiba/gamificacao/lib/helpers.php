<?php
/**
 * Funções de apoio do módulo Gamificação & Bonificação.
 * Nada aqui grava nas tabelas de ponto, espelho, endosso ou assinatura.
 */

if (!function_exists('gam_e')) {
    function gam_e($valor): string
    {
        return htmlspecialchars(strval($valor ?? ''), ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('gam_base')) {
    function gam_base(): string
    {
        global $CONTEX;
        return rtrim(strval($CONTEX["path"] ?? ""), "/") . "/gamificacao";
    }
}

if (!function_exists('gam_url')) {
    function gam_url(string $arquivo = ""): string
    {
        return gam_base() . ($arquivo !== "" ? "/" . ltrim($arquivo, "/") : "");
    }
}

if (!function_exists('gam_asset')) {
    function gam_asset(string $arquivo): string
    {
        $arquivo = ltrim($arquivo, "/");
        $url = gam_url("assets/" . $arquivo);
        $local = __DIR__ . "/../assets/" . $arquivo;
        if (is_file($local)) {
            $url .= "?v=" . filemtime($local);
        }
        return $url;
    }
}

if (!function_exists('gam_flash')) {
    function gam_flash(string $mensagem, string $tipo = "success"): void
    {
        $_SESSION["gam_flash"] = ["mensagem" => $mensagem, "tipo" => $tipo];
    }
}

if (!function_exists('gam_take_flash')) {
    function gam_take_flash(): ?array
    {
        if (!isset($_SESSION["gam_flash"]) || !is_array($_SESSION["gam_flash"])) {
            return null;
        }
        $flash = $_SESSION["gam_flash"];
        unset($_SESSION["gam_flash"]);
        return $flash;
    }
}

if (!function_exists('gam_redirect')) {
    function gam_redirect(string $url): void
    {
        header("Location: " . $url);
        exit;
    }
}

if (!function_exists('gam_flash_html')) {
    /**
     * Consome o flash da sessão e devolve o HTML do alerta.
     * Use dentro da página: <?= gam_flash_html() ?>
     */
    function gam_flash_html(): string
    {
        $flash = gam_take_flash();
        if (!$flash || empty($flash["mensagem"])) {
            return "";
        }
        $tipo = (($flash["tipo"] ?? "") === "danger") ? "danger" : "success";
        return '<div class="alert alert-' . $tipo . ' gam-flash">' . gam_e($flash["mensagem"]) . '</div>';
    }
}

if (!function_exists('gam_post')) {
    function gam_post(string $chave, $padrao = "")
    {
        return isset($_POST[$chave]) ? $_POST[$chave] : $padrao;
    }
}

if (!function_exists('gam_get')) {
    function gam_get(string $chave, $padrao = "")
    {
        return isset($_GET[$chave]) ? $_GET[$chave] : $padrao;
    }
}

if (!function_exists('gam_money_parse')) {
    /**
     * Converte "R$ 1.234,56", "1234,56" ou "1234.56" em centavos.
     */
    function gam_money_parse($valor): int
    {
        $v = trim(strval($valor ?? ""));
        if ($v === "") {
            return 0;
        }
        $v = preg_replace('/[^\d,.\-]/', '', $v);
        if ($v === "" || $v === "-") {
            return 0;
        }
        $temVirgula = strpos($v, ",") !== false;
        $temPonto = strpos($v, ".") !== false;
        if ($temVirgula && $temPonto) {
            $ultimaVirgula = strrpos($v, ",");
            $ultimoPonto = strrpos($v, ".");
            if ($ultimaVirgula > $ultimoPonto) {
                $v = str_replace(".", "", $v);
                $v = str_replace(",", ".", $v);
            } else {
                $v = str_replace(",", "", $v);
            }
        } elseif ($temVirgula) {
            $v = str_replace(",", ".", $v);
        }
        return (int) round(((float) $v) * 100);
    }
}

if (!function_exists('gam_money')) {
    function gam_money($centavos): string
    {
        return "R$ " . number_format(intval($centavos) / 100, 2, ",", ".");
    }
}

if (!function_exists('gam_numero')) {
    /**
     * Formata um número de configuração sem zeros decimais desnecessários.
     * Ex.: 80.00 -> "80"; 12.50 -> "12,5".
     */
    function gam_numero($valor): string
    {
        if ($valor === null || $valor === "") {
            return "";
        }
        return rtrim(rtrim(number_format((float) $valor, 2, ",", "."), "0"), ",");
    }
}

if (!function_exists('gam_bp_parse')) {
    /**
     * Converte "40", "40,5" ou "40.5" em basis points (4000 / 4050).
     */
    function gam_bp_parse($valor): int
    {
        $v = str_replace("%", "", trim(strval($valor ?? "")));
        $v = str_replace(".", "", $v);
        $v = str_replace(",", ".", $v);
        return (int) round(((float) $v) * 100);
    }
}

if (!function_exists('gam_bp_label')) {
    function gam_bp_label($bp): string
    {
        return number_format(intval($bp) / 100, 2, ",", ".") . "%";
    }
}

if (!function_exists('gam_dt_br')) {
    function gam_dt_br($valor, bool $comHora = false): string
    {
        $v = trim(strval($valor ?? ""));
        if ($v === "" || strpos($v, "0000-00-00") === 0) {
            return "";
        }
        $ts = strtotime($v);
        if ($ts === false) {
            return $v;
        }
        return date($comHora ? "d/m/Y H:i" : "d/m/Y", $ts);
    }
}

if (!function_exists('gam_competencia_atual')) {
    function gam_competencia_atual(): string
    {
        return date("Y-m");
    }
}

if (!function_exists('gam_competencia_valida')) {
    function gam_competencia_valida($ym): bool
    {
        return (bool) preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', strval($ym ?? ""));
    }
}

if (!function_exists('gam_competencia_br')) {
    function gam_competencia_br($ym): string
    {
        $ym = strval($ym ?? "");
        if (!gam_competencia_valida($ym)) {
            return $ym;
        }
        return substr($ym, 5, 2) . "/" . substr($ym, 0, 4);
    }
}

if (!function_exists('gam_competencia_en')) {
    function gam_competencia_en($valor): string
    {
        $v = trim(strval($valor ?? ""));
        if (preg_match('/^(\d{2})\/(\d{4})$/', $v, $m)) {
            return $m[2] . "-" . $m[1];
        }
        return gam_competencia_valida($v) ? $v : gam_competencia_atual();
    }
}

if (!function_exists('gam_competencia_parse')) {
    /**
     * Converte MM/AAAA ou AAAA-MM em AAAA-MM.
     * Diferente de gam_competencia_en(), devolve "" quando o valor é inválido.
     */
    function gam_competencia_parse($valor): string
    {
        $v = trim(strval($valor ?? ""));
        if (gam_competencia_valida($v)) {
            return $v;
        }
        if (preg_match('/^(\d{2})\/(\d{4})$/', $v, $m)) {
            $mes = intval($m[1]);
            if ($mes >= 1 && $mes <= 12) {
                return $m[2] . "-" . str_pad(strval($mes), 2, "0", STR_PAD_LEFT);
            }
        }
        return "";
    }
}

if (!function_exists('gam_csrf_token')) {
    function gam_csrf_token(): string
    {
        if (empty($_SESSION["gam_csrf"]) || !is_string($_SESSION["gam_csrf"])) {
            $_SESSION["gam_csrf"] = bin2hex(random_bytes(24));
        }
        return $_SESSION["gam_csrf"];
    }
}

if (!function_exists('gam_csrf_check')) {
    function gam_csrf_check(): bool
    {
        $token = strval($_POST["gam_csrf"] ?? "");
        return $token !== "" && !empty($_SESSION["gam_csrf"]) && hash_equals($_SESSION["gam_csrf"], $token);
    }
}

if (!function_exists('gam_is_superadmin')) {
    function gam_is_superadmin(): bool
    {
        if (function_exists("ehSuperAdmin")) {
            return (bool) ehSuperAdmin();
        }
        return intval($_SESSION["user_nb_superadmin"] ?? 0) === 1
            || stripos(strval($_SESSION["user_tx_nivel"] ?? ""), "super administrador") !== false;
    }
}

if (!function_exists('gam_verifica_permissao')) {
    /**
     * Permissão do módulo. No MVP, quem pode ver o dashboard pode ver as telas
     * internas; a permissão específica por path pode ser ativada depois.
     */
    function gam_verifica_permissao(string $path): void
    {
        if (function_exists("usuarioPodeAcessar")) {
            if (usuarioPodeAcessar($path) || usuarioPodeAcessar('/gamificacao/index.php')) {
                return;
            }
        }
        if (function_exists("verificaPermissao")) {
            verificaPermissao($path);
        }
    }
}

if (!function_exists('gam_usuario_id')) {
    function gam_usuario_id(): int
    {
        return intval($_SESSION["user_nb_id"] ?? 0);
    }
}

if (!function_exists('gam_sql_erro')) {
    /**
     * O helper query() retorna false também em INSERT/UPDATE/DELETE bem-sucedidos.
     * A fonte confiável de erro é $GLOBALS["last_sql_error"].
     */
    function gam_sql_erro(): string
    {
        return trim(strval($GLOBALS["last_sql_error"] ?? ""));
    }
}

if (!function_exists('gam_usuario_nome')) {
    function gam_usuario_nome(): string
    {
        $nome = trim(strval($_SESSION["user_tx_nome"] ?? $_SESSION["user_tx_login"] ?? ""));
        return $nome !== "" ? $nome : "sistema";
    }
}

if (!function_exists('gam_empresas')) {
    function gam_empresas(): array
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }
        $rs = query("SELECT empr_nb_id, empr_tx_nome FROM empresa WHERE empr_tx_status = 'ativo' ORDER BY empr_tx_nome ASC");
        $cache = $rs ? mysqli_fetch_all($rs, MYSQLI_ASSOC) : [];
        return $cache;
    }
}

if (!function_exists('gam_empresa_nome')) {
    function gam_empresa_nome($id): string
    {
        $id = intval($id);
        if ($id <= 0) {
            return "Todas as empresas";
        }
        foreach (gam_empresas() as $empresa) {
            if (intval($empresa["empr_nb_id"]) === $id) {
                return strval($empresa["empr_tx_nome"]);
            }
        }
        return "Empresa #" . $id;
    }
}

if (!function_exists('gam_status_label')) {
    function gam_status_label($status): string
    {
        $mapa = [
            "rascunho" => "Rascunho",
            "em_simulacao" => "Em simulação",
            "aprovada" => "Aprovada",
            "publicada" => "Publicada",
            "arquivada" => "Arquivada",
            "ativa" => "Ativa",
            "ativo" => "Ativo",
            "inativa" => "Inativa",
            "aberta" => "Aberta",
            "coletando" => "Coletando",
            "em_auditoria" => "Em auditoria",
            "calculando" => "Calculando",
            "calculada" => "Calculada",
            "em_revisao" => "Em revisão",
            "fechada" => "Fechada",
            "paga" => "Paga",
            "reaberta" => "Reaberta",
            "substituida" => "Substituída",
            "solicitada" => "Solicitada",
            "aprovada_excecao" => "Aprovada",
            "rejeitada" => "Rejeitada",
            "em_analise" => "Em análise",
            "aceita" => "Aceita",
            "gerado" => "Gerado",
            "exportado" => "Exportado",
            "pendente" => "Pendente",
            "cancelado" => "Cancelado",
            "agendada" => "Agendada",
            "enviada" => "Enviada",
            "erro" => "Erro",
        ];
        $chave = strtolower(trim(strval($status ?? "")));
        return $mapa[$chave] ?? ($chave !== "" ? ucfirst($chave) : "—");
    }
}

if (!function_exists('gam_status_class')) {
    function gam_status_class($status): string
    {
        $chave = strtolower(trim(strval($status ?? "")));
        if (in_array($chave, ["publicada", "ativa", "ativo", "aprovada", "fechada", "paga", "aceita", "exportado", "enviada"], true)) {
            return "gam-badge gam-badge-ok";
        }
        if (in_array($chave, ["rascunho", "em_simulacao", "aberta", "coletando", "calculando", "em_auditoria", "em_revisao", "agendada", "pendente", "solicitada", "em_analise"], true)) {
            return "gam-badge gam-badge-soft";
        }
        if (in_array($chave, ["arquivada", "inativa", "substituida", "cancelado"], true)) {
            return "gam-badge gam-badge-muted";
        }
        if (in_array($chave, ["rejeitada", "erro", "reaberta"], true)) {
            return "gam-badge gam-badge-danger";
        }
        return "gam-badge gam-badge-soft";
    }
}
