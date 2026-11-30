<?php
/**
 * PDF/impressão da simulação pública.
 * O acesso é feito por token do lead; não expõe dados internos.
 */

include_once __DIR__ . "/../load_env.php";
date_default_timezone_set("America/Fortaleza");
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");
header("X-Robots-Tag: noindex, nofollow");

include __DIR__ . "/lib/helpers.php";
include __DIR__ . "/lib/engine.php";
include __DIR__ . "/lib/render.php";
include __DIR__ . "/lib/demo.php";
include __DIR__ . "/lib/demo_render.php";

$conn = esci_demo_db();
$token = strval($_GET["token"] ?? "");
$lead = esci_demo_lead_por_token($conn, $token);

if (!$lead) {
    http_response_code(404);
    header("Content-Type: text/html; charset=utf-8");
    echo '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="robots" content="noindex,nofollow"><title>PDF não encontrado</title></head><body style="font-family:Arial,sans-serif;padding:40px;">';
    echo '<h1>PDF não encontrado</h1><p>Este link expirou ou é inválido. Gere uma nova simulação.</p>';
    echo '<p><a href="demo.php">Voltar para o simulador</a></p></body></html>';
    exit;
}

$dados = json_decode(strval($lead["esci_tx_cenario"] ?? ""), true);
if (!is_array($dados) || empty($dados["funcoes"]) || count($dados["funcoes"]) !== 2) {
    http_response_code(404);
    echo "Simulação inválida.";
    exit;
}

$dados = esci_demo_normalizar($dados);
$simulacao = esci_demo_calcular_tudo($dados);
$vEscalaCss = @filemtime(__DIR__ . "/assets/escala.css") ?: time();
$vDemoCss = @filemtime(__DIR__ . "/assets/demo.css") ?: time();
$vDemoJs = @filemtime(__DIR__ . "/assets/demo.js") ?: time();
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>PDF da simulação — TechPS</title>
    <link rel="stylesheet" href="../../contex20/assets/global/plugins/font-awesome/css/font-awesome.min.css">
    <link rel="stylesheet" href="assets/escala.css?v=<?= intval($vEscalaCss) ?>">
    <link rel="stylesheet" href="assets/demo.css?v=<?= intval($vDemoCss) ?>">
    <script src="assets/demo.js?v=<?= intval($vDemoJs) ?>" defer></script>
</head>
<body class="demo-body demo-pdf-body" data-auto-print="1">
<div class="demo-shell">
    <header class="demo-topbar demo-no-print">
        <a class="demo-brand" href="demo.php">
            <img src="../imagens/logo.png" alt="TechPS" class="demo-logo">
            <span>Escala Inteligente</span>
        </a>
        <span class="demo-topbar-badge">PDF da simulação</span>
    </header>

    <div class="demo-pdf-actions demo-no-print">
        <a class="demo-btn demo-btn-light" href="demo.php?editar=1"><i class="fa fa-arrow-left"></i> Editar simulação</a>
        <button type="button" class="demo-btn demo-btn-primary" onclick="window.print(); return false;"><i class="fa fa-print"></i> Imprimir / Salvar PDF</button>
    </div>
    <p class="demo-pdf-note">Na janela de impressão, escolha <strong>Salvar como PDF</strong>. Se a janela não abrir, clique no botão acima.</p>

    <div class="demo-panel demo-pdf-panel">
        <?= esci_demo_render_resultado($simulacao, true) ?>
    </div>

    <footer class="demo-footer">
        <span>TechPS · Escala Inteligente</span>
        <span>Simulação ilustrativa. Não é uma escala publicada e não substitui análise jurídica.</span>
    </footer>
</div>
</body>
</html>
