<?php
/**
 * Bootstrap do módulo Gamificação & Bonificação.
 *
 * Inclui conexão, permissão, schema, helpers, auditoria e templates.
 * O módulo só fica disponível quando GAMIFICACAO_ENABLED=1 no .env do tenant,
 * exceto para Super Administrador (que pode configurar antes de ligar a flag).
 */

require_once __DIR__ . "/../conecta.php";
require_once __DIR__ . "/../check_permission.php";
require_once __DIR__ . "/schema.php";
require_once __DIR__ . "/lib/helpers.php";
require_once __DIR__ . "/lib/auditoria.php";
require_once __DIR__ . "/lib/templates.php";
require_once __DIR__ . "/lib/regras.php";
require_once __DIR__ . "/lib/fontes.php";
require_once __DIR__ . "/lib/motor.php";
require_once __DIR__ . "/lib/extrato.php";
require_once __DIR__ . "/lib/nc.php";

if (!function_exists("gam_habilitado")) {
    function gam_habilitado(): bool
    {
        $valor = $_ENV["GAMIFICACAO_ENABLED"] ?? getenv("GAMIFICACAO_ENABLED");
        return trim(strval($valor ?? "")) === "1";
    }
}

if (!function_exists("gam_quatro_olhos")) {
    /**
     * Exige que aprovação/publicação sejam feitas por pessoa diferente do criador.
     * Padrão: desligado (0). Ligue com GAMIFICACAO_QUATRO_OLHOS=1.
     */
    function gam_quatro_olhos(): bool
    {
        $valor = $_ENV["GAMIFICACAO_QUATRO_OLHOS"] ?? getenv("GAMIFICACAO_QUATRO_OLHOS");
        return trim(strval($valor ?? "0")) === "1";
    }
}

if (!gam_habilitado() && !gam_is_superadmin()) {
    http_response_code(404);
    echo "Módulo indisponível.";
    exit;
}

// O container do banco está em UTC; a aplicação usa America/Fortaleza.
// Alinha o NOW() desta conexão ao horário exibido nas telas.
if (isset($GLOBALS["conn"]) && $GLOBALS["conn"] instanceof mysqli) {
    @$GLOBALS["conn"]->query("SET time_zone = '-03:00'");
}

gam_ensure_schema();
gam_seed_menu();
