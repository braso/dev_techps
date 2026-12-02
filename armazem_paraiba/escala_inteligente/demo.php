<?php
/**
 * Demo pública da Escala Inteligente — acesso sem login.
 *
 * Não lê funcionários, escalas ou empresas reais. O cálculo usa apenas os
 * dados digitados no formulário. O banco é usado somente para o lead do PDF.
 */

include_once __DIR__ . "/../load_env.php";
date_default_timezone_set("America/Fortaleza");
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_name("ESCIDEMOPUB");
    @ini_set("session.cookie_httponly", "1");
    @ini_set("session.cookie_samesite", "Lax");
    session_start();
}

include __DIR__ . "/lib/helpers.php";
include __DIR__ . "/lib/engine.php";
include __DIR__ . "/lib/render.php";
include __DIR__ . "/lib/demo.php";
include __DIR__ . "/lib/demo_render.php";

if (!function_exists("esci_demo_csrf")) {
    function esci_demo_csrf(): string
    {
        if (empty($_SESSION["esci_demo_csrf"])) {
            $_SESSION["esci_demo_csrf"] = bin2hex(random_bytes(20));
        }
        return strval($_SESSION["esci_demo_csrf"]);
    }
}

if (!function_exists("esci_demo_csrf_ok")) {
    function esci_demo_csrf_ok($token): bool
    {
        $sessao = strval($_SESSION["esci_demo_csrf"] ?? "");
        return $sessao !== "" && is_string($token) && hash_equals($sessao, $token);
    }
}

$conn = esci_demo_db();
$erros = [];
$errosLead = [];
$valoresLead = [];
$dados = $_SESSION["esci_demo_dados"] ?? esci_demo_defaults();
$postSimular = false;
$postLead = false;

if (isset($_GET["reset"]) && $_GET["reset"] === "1") {
    unset($_SESSION["esci_demo_dados"]);
    header("Location: demo.php");
    exit;
}

if (($_SERVER["REQUEST_METHOD"] ?? "") === "POST") {
    $acao = strval($_POST["acao"] ?? "");
    $csrfOk = esci_demo_csrf_ok($_POST["csrf"] ?? "");

    if (!$csrfOk) {
        $erros[] = "Sessão expirada. Recarregue a página e tente novamente.";
    } elseif ($acao === "simular") {
        $postSimular = true;
        $dados = esci_demo_normalizar($_POST);
        $erros = array_merge($erros, esci_demo_validar($dados));
        if (empty($erros)) {
            $_SESSION["esci_demo_dados"] = $dados;
            $_SESSION["esci_demo_lead_time"] = 0;
            header("Location: demo.php#resultado");
            exit;
        }
    } elseif ($acao === "lead") {
        $postLead = true;
        $dadosSessao = $_SESSION["esci_demo_dados"] ?? null;
        if (!is_array($dadosSessao)) {
            $erros[] = "Sua simulação expirou. Gere novamente antes de baixar o PDF.";
        } else {
            $dados = $dadosSessao;
            $valoresLead = $_POST;
            $errosLead = esci_demo_lead_validar($_POST);
            if (empty($errosLead)) {
                $ultimo = intval($_SESSION["esci_demo_lead_time"] ?? 0);
                if ($ultimo > 0 && (time() - $ultimo) < 15) {
                    $errosLead[] = "Aguarde alguns segundos antes de solicitar novamente.";
                }
            }
            if (empty($errosLead)) {
                $lead = esci_demo_lead_salvar($conn, $dadosSessao, $_POST);
                if (!empty($lead["ok"])) {
                    $_SESSION["esci_demo_lead_time"] = time();
                    header("Location: demo_pdf.php?token=" . urlencode(strval($lead["token"])));
                    exit;
                }
                $errosLead[] = strval($lead["erro"] ?? "Não foi possível liberar o PDF.");
            }
        }
    }
}

$temSimulacao = !empty($_SESSION["esci_demo_dados"]) && !isset($_GET["editar"]);
if ($postSimular && !empty($erros)) {
    $temSimulacao = false;
}
if ($postLead) {
    $temSimulacao = !empty($_SESSION["esci_demo_dados"]);
}
if (!empty($erros) && !$postLead) {
    $temSimulacao = false;
}

$simulacao = null;
if ($temSimulacao) {
    $simulacao = esci_demo_calcular_tudo($dados);
}

$csrf = esci_demo_csrf();
$funcoesDisponiveis = esci_demo_funcoes_disponiveis();
$robots = $temSimulacao ? "noindex,nofollow" : "index,follow";
$vEscalaCss = @filemtime(__DIR__ . "/assets/escala.css") ?: time();
$vDemoCss = @filemtime(__DIR__ . "/assets/demo.css") ?: time();
$vDemoJs = @filemtime(__DIR__ . "/assets/demo.js") ?: time();
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="<?= esci_e($robots) ?>">
    <title>Simulador de Escala — TechPS</title>
    <meta name="description" content="Simule gratuitamente quantas pessoas o seu negócio precisa e compare escalas 5x2 e 12x36.">
    <link rel="stylesheet" href="../../contex20/assets/global/plugins/font-awesome/css/font-awesome.min.css">
    <link rel="stylesheet" href="assets/escala.css?v=<?= intval($vEscalaCss) ?>">
    <link rel="stylesheet" href="assets/demo.css?v=<?= intval($vDemoCss) ?>">
    <script src="assets/demo.js?v=<?= intval($vDemoJs) ?>" defer></script>
</head>
<body class="demo-body<?= $temSimulacao ? " demo-result-body" : "" ?>">
<div class="demo-shell">
    <header class="demo-topbar">
        <a class="demo-brand" href="demo.php">
            <img src="../imagens/logo.png" alt="TechPS" class="demo-logo">
            <span>Escala Inteligente</span>
        </a>
        <span class="demo-topbar-badge">Demonstração gratuita</span>
    </header>

    <section class="demo-hero">
        <div>
            <span class="demo-kicker"><?= $temSimulacao ? "Resultado pronto" : "Teste grátis" ?></span>
            <h1><?= $temSimulacao ? "Veja sua escala sugerida." : "Descubra quantas pessoas seu negócio precisa." ?></h1>
            <p><?= $temSimulacao
                ? "Compare as opções 5x2 e 12x36, veja cobertura e a escala semanal. O PDF completo é liberado após um cadastro rápido."
                : "Informe o funcionamento e até duas funções. O simulador monta uma escala 5x2 em 8h24 e uma 12x36 com pessoas fictícias e cobertura." ?></p>
            <div class="demo-hero-points">
                <span>Sem login</span>
                <span>2 funções</span>
                <span>5x2 e 12x36</span>
                <span>Resultado na tela</span>
            </div>
        </div>
        <?php if (!$temSimulacao): ?>
            <div class="demo-hero-cta">
                <a class="demo-btn demo-btn-primary" href="#simular">Começar simulação <i class="fa fa-arrow-down"></i></a>
                <small>Leva menos de 2 minutos.<br>Não usamos dados reais de clientes.</small>
            </div>
        <?php endif; ?>
    </section>

    <?php if (!$temSimulacao): ?>
        <section class="demo-panel demo-form-panel" id="simular">
            <div class="demo-panel-head">
                <div>
                    <span class="demo-kicker">Passo 1 de 1</span>
                    <h2>Monte seu cenário</h2>
                    <p>Preencha os dados abaixo. A simulação é ilustrativa e não usa funcionários reais.</p>
                </div>
            </div>

            <?= esci_demo_render_erros($erros) ?>

            <form method="post" action="demo.php" autocomplete="on">
                <input type="hidden" name="acao" value="simular">
                <input type="hidden" name="csrf" value="<?= esci_e($csrf) ?>">

                <h3>1. Funcionamento</h3>
                <div class="demo-form-grid" style="margin-bottom: 22px;">
                    <div class="demo-field demo-field-grow">
                        <label for="nome_negocio">Nome do negócio ou empresa</label>
                        <input id="nome_negocio" type="text" name="nome_negocio" maxlength="80" value="<?= esci_e($dados["nome_negocio"] ?? "") ?>" placeholder="Ex.: Minha empresa">
                        <small>Aparece no resultado e no PDF.</small>
                    </div>
                    <div class="demo-field">
                        <label for="dias">Dias de funcionamento</label>
                        <select id="dias" name="dias">
                            <option value="todos" <?= ($dados["dias"] ?? "") === "todos" ? "selected" : "" ?>>Todos os dias</option>
                            <option value="seg_sab" <?= ($dados["dias"] ?? "") === "seg_sab" ? "selected" : "" ?>>Segunda a sábado</option>
                            <option value="seg_sex" <?= ($dados["dias"] ?? "") === "seg_sex" ? "selected" : "" ?>>Segunda a sexta</option>
                        </select>
                    </div>
                    <div class="demo-field">
                        <label for="horario">Horário de funcionamento</label>
                        <select id="horario" name="horario" data-demo-horario>
                            <option value="24h" <?= ($dados["horario"] ?? "") === "24h" ? "selected" : "" ?>>24 horas</option>
                            <option value="16h" <?= ($dados["horario"] ?? "") === "16h" ? "selected" : "" ?>>16 horas (06:00–22:00)</option>
                            <option value="12h" <?= ($dados["horario"] ?? "") === "12h" ? "selected" : "" ?>>12 horas (08:00–20:00)</option>
                            <option value="custom" <?= ($dados["horario"] ?? "") === "custom" ? "selected" : "" ?>>Personalizado</option>
                        </select>
                    </div>
                    <div class="demo-custom-time" data-demo-custom <?= ($dados["horario"] ?? "") === "custom" ? "" : "hidden" ?>>
                        <div class="demo-field">
                            <label for="abre">Abre às</label>
                            <input id="abre" type="time" name="abre" value="<?= esci_e($dados["abre"] ?? "08:00") ?>">
                        </div>
                        <div class="demo-field">
                            <label for="fecha">Fecha às</label>
                            <input id="fecha" type="time" name="fecha" value="<?= esci_e($dados["fecha"] ?? "18:00") ?>">
                        </div>
                    </div>
                </div>

                <h3>2. Funções da equipe</h3>
                <p style="margin-top: -4px; margin-bottom: 4px;">Informe quantas pessoas precisam trabalhar <strong>ao mesmo tempo</strong> em cada função. Exemplo: 2 atendentes = 2 pessoas no balcão no mesmo momento.</p>
                <p class="demo-small" style="margin-bottom: 14px;">Para a <strong>simulação padrão</strong>, mantenha <strong>1 pessoa</strong> em cada card. O total para cobrir folgas e turnos é calculado depois.</p>
                <div class="demo-functions-grid">
                    <?php foreach ($dados["funcoes"] as $indice => $funcao): ?>
                        <div class="demo-function-card">
                            <h4>Função <?= $indice + 1 ?></h4>
                            <div class="demo-function-fields">
                                <div class="demo-field">
                                    <label for="funcao_<?= $indice ?>_nome">Função</label>
                                    <select id="funcao_<?= $indice ?>_nome" name="funcoes[<?= $indice ?>][nome]" required>
                                        <?php foreach ($funcoesDisponiveis as $nomeFuncao => $meta): ?>
                                            <option value="<?= esci_e($nomeFuncao) ?>" <?= $funcao["nome"] === $nomeFuncao ? "selected" : "" ?>><?= esci_e($nomeFuncao) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="demo-field">
                                    <label for="funcao_<?= $indice ?>_pessoas">Pessoas simultâneas</label>
                                    <input id="funcao_<?= $indice ?>_pessoas" type="number" name="funcoes[<?= $indice ?>][pessoas]" min="1" max="20" step="1" value="<?= intval($funcao["pessoas"]) ?>" title="Quantidade de pessoas trabalhando ao mesmo tempo" required>
                                    <small>Trabalhando ao mesmo tempo. Para o padrão, use 1.</small>
                                </div>
                                <div class="demo-field">
                                    <label for="funcao_<?= $indice ?>_intervalo">Intervalo (min)</label>
                                    <input id="funcao_<?= $indice ?>_intervalo" type="number" name="funcoes[<?= $indice ?>][intervalo]" min="15" max="240" step="15" value="<?= intval($funcao["intervalo"]) ?>" required>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>

                <div class="demo-actions">
                    <div>
                        <button type="submit" class="demo-btn demo-btn-primary"><i class="fa fa-calculator"></i> Gerar minha escala</button>
                        <p class="demo-small" style="margin-top: 8px;">Sem login. Sem dados de funcionários reais.</p>
                    </div>
                    <small>Resultado completo na tela.<br>PDF liberado após cadastro.</small>
                </div>
            </form>
        </section>
    <?php else: ?>
        <section class="demo-panel demo-result-panel" id="resultado">
            <div class="demo-print-blocked">
                <strong>PDF bloqueado nesta tela.</strong>
                Preencha o cadastro na tela para liberar a impressão do PDF completo.
            </div>
            <?= esci_demo_render_resultado($simulacao) ?>
            <div class="demo-actions demo-result-actions">
                <div>
                    <?php if ($conn): ?>
                        <a class="demo-btn demo-btn-primary" href="#baixar-pdf"><i class="fa fa-file-pdf-o"></i> Baixar PDF</a>
                    <?php endif; ?>
                    <a class="demo-btn demo-btn-light" href="demo.php?editar=1"><i class="fa fa-pencil"></i> Editar simulação</a>
                    <a class="demo-btn demo-btn-light" href="demo.php?reset=1"><i class="fa fa-refresh"></i> Nova simulação</a>
                </div>
                <small>Simulação ilustrativa. O PDF completo fica abaixo.</small>
            </div>
        </section>

        <?php if (!$conn): ?>
            <div class="demo-form-errors">O cadastro para liberar o PDF está indisponível no momento. Tente novamente em instantes.</div>
        <?php else: ?>
            <?= esci_demo_render_lead_form($csrf, $errosLead, $valoresLead) ?>
        <?php endif; ?>
    <?php endif; ?>

    <footer class="demo-footer">
        <span>TechPS · Escala Inteligente</span>
        <span>Simulação gratuita. Não é uma escala publicada e não substitui análise jurídica.</span>
    </footer>
</div>
</body>
</html>
