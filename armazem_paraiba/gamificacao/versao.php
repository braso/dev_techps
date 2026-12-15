<?php
/**
 * Detalhe da versão: pilares, métricas, réguas e metas.
 */
require_once __DIR__ . "/bootstrap.php";
gam_verifica_permissao('/gamificacao/versao.php');

$versaoId = intval(gam_get("id", 0));
if ($versaoId <= 0) {
    gam_flash("Versão inválida.", "danger");
    gam_redirect(gam_url("programas.php"));
}

$rs = query(
    "SELECT v.*, p.gpr_tx_nome, p.gpr_nb_empresa, p.gpr_nb_valorMaxCentavos, p.gpr_tx_status AS programa_status, e.empr_tx_nome
       FROM gam_programa_versao v
       JOIN gam_programa p ON p.gpr_nb_id = v.gav_nb_programa
       LEFT JOIN empresa e ON e.empr_nb_id = p.gpr_nb_empresa
      WHERE v.gav_nb_id = ? LIMIT 1",
    "i",
    [$versaoId]
);
$versao = $rs ? mysqli_fetch_assoc($rs) : null;
if (!$versao) {
    gam_flash("Versão não encontrada.", "danger");
    gam_redirect(gam_url("programas.php"));
}

$pilares = [];
$rs = query("SELECT * FROM gam_pilar WHERE gpi_nb_versao = ? ORDER BY gpi_nb_ordem, gpi_nb_id", "i", [$versaoId]);
$pilares = $rs ? mysqli_fetch_all($rs, MYSQLI_ASSOC) : [];

// Versões antigas/vazias e editáveis recebem a estrutura padrão automaticamente.
if (empty($pilares) && in_array($versao["gav_tx_status"], ["rascunho", "em_simulacao"], true)) {
    $resultado = gam_template_aplicar($versaoId, "3_blocos");
    if (!empty($resultado["ok"])) {
        gam_flash("Estrutura padrão de 3 pilares aplicada automaticamente.");
        gam_redirect(gam_url("versao.php?id=" . $versaoId));
    }
    gam_flash("Não foi possível aplicar a estrutura padrão: " . $resultado["mensagem"], "danger");
    gam_redirect(gam_url("programa.php?id=" . intval($versao["gav_nb_programa"])));
}

foreach ($pilares as $i => $pilar) {
    $rs = query("SELECT * FROM gam_metrica WHERE gme_nb_pilar = ? AND gme_tx_status <> 'informativa' ORDER BY gme_nb_id", "i", [$pilar["gpi_nb_id"]]);
    $metricas = $rs ? mysqli_fetch_all($rs, MYSQLI_ASSOC) : [];
    foreach ($metricas as $j => $metrica) {
        $rs = query(
            "SELECT * FROM gam_regua WHERE gru_nb_metrica = ? ORDER BY CASE gru_tx_cargo WHEN 'Motorista' THEN 1 WHEN 'Ajudante' THEN 2 ELSE 3 END, gru_nb_etapaInicio, gru_nb_ordem",
            "i",
            [$metrica["gme_nb_id"]]
        );
        $metricas[$j]["reguas"] = $rs ? mysqli_fetch_all($rs, MYSQLI_ASSOC) : [];
        $rs = query(
            "SELECT * FROM gam_meta WHERE gmt_nb_metrica = ? ORDER BY gmt_tx_cargo, gmt_nb_etapaInicio",
            "i",
            [$metrica["gme_nb_id"]]
        );
        $metricas[$j]["metas"] = $rs ? mysqli_fetch_all($rs, MYSQLI_ASSOC) : [];
    }
    $pilares[$i]["metricas"] = $metricas;
}

$qtdMetricas = 0;
$qtdReguas = 0;
foreach ($pilares as $p) {
    $qtdMetricas += count($p["metricas"]);
    foreach ($p["metricas"] as $m) {
        $qtdReguas += count($m["reguas"]);
    }
}

cabecalho("Gamificação & Bonificação");
?>
<link rel="stylesheet" href="<?= gam_e(gam_asset("gamificacao.css")) ?>">

<div class="gam-page">
    <?= gam_flash_html() ?>
    <div class="gam-page-head">
        <div>
            <a class="gam-back" href="<?= gam_e(gam_url("programa.php?id=" . intval($versao["gav_nb_programa"]))) ?>"><i class="fa fa-arrow-left"></i> <?= gam_e($versao["gpr_tx_nome"]) ?></a>
            <h2>Versão <?= intval($versao["gav_nb_versao"]) ?> <?= $versao["gav_tx_rotulo"] ? "· " . gam_e($versao["gav_tx_rotulo"]) : "" ?></h2>
            <p class="gam-muted">
                <?= gam_e($versao["empr_tx_nome"] ?: gam_empresa_nome($versao["gpr_nb_empresa"])) ?>
                <span class="gam-dot">·</span>
                Vigência <?= gam_e(gam_dt_br($versao["gav_dt_vigenciaInicio"])) ?><?= $versao["gav_dt_vigenciaFim"] ? " a " . gam_e(gam_dt_br($versao["gav_dt_vigenciaFim"])) : " em diante" ?>
                <span class="gam-dot">·</span>
                <span class="<?= gam_e(gam_status_class($versao["gav_tx_status"])) ?>"><?= gam_e(gam_status_label($versao["gav_tx_status"])) ?></span>
            </p>
        </div>
        <div class="gam-head-actions">
            <?php if (in_array($versao["gav_tx_status"], ["rascunho", "em_simulacao"], true)): ?>
                <a class="btn btn-primary" href="<?= gam_e(gam_url("pilares.php?versao_id=" . $versaoId)) ?>"><i class="fa fa-sliders"></i> Pilares e pesos</a>
                <a class="btn btn-default" href="<?= gam_e(gam_url("reguas.php?versao_id=" . $versaoId)) ?>"><i class="fa fa-chart-bar"></i> Faixas de pontuação</a>
            <?php endif; ?>
            <?php if (in_array($versao["gav_tx_status"], ["rascunho", "em_simulacao", "aprovada"], true)): ?>
                <form method="post" action="<?= gam_e(gam_url("programa.php?id=" . intval($versao["gav_nb_programa"]))) ?>" class="gam-inline" onsubmit="return confirm('Publicar esta versão? A regra ficará imutável e pronta para os cálculos oficiais.');">
                    <input type="hidden" name="gam_csrf" value="<?= gam_e(gam_csrf_token()) ?>">
                    <input type="hidden" name="acao_form" value="status_versao">
                    <input type="hidden" name="versao_id" value="<?= $versaoId ?>">
                    <input type="hidden" name="novo_status" value="publicada">
                    <button class="btn btn-success" type="submit"><i class="fa fa-check"></i> Publicar versão</button>
                </form>
            <?php endif; ?>
            <a class="btn btn-default" href="<?= gam_e(gam_url("apuracao.php?versao_id=" . $versaoId . (intval($versao["gpr_nb_empresa"]) > 0 ? "&empresa=" . intval($versao["gpr_nb_empresa"]) : ""))) ?>"><i class="fa fa-chart-line"></i> Calcular resultados</a>
            <a class="btn btn-default" href="<?= gam_e(gam_url("programa.php?id=" . intval($versao["gav_nb_programa"]))) ?>">Voltar ao programa</a>
        </div>
    </div>

    <div class="gam-kpis">
        <div class="gam-kpi">
            <span class="gam-kpi-label">Pilares</span>
            <strong><?= count($pilares) ?></strong>
            <small>pesos somam <?= gam_e(gam_bp_label(array_sum(array_map(fn($p) => intval($p["gpi_nb_pesoBp"]), $pilares)))) ?></small>
        </div>
        <div class="gam-kpi">
            <span class="gam-kpi-label">Métricas</span>
            <strong><?= $qtdMetricas ?></strong>
            <small>ativas e informativas</small>
        </div>
        <div class="gam-kpi">
            <span class="gam-kpi-label">Réguas</span>
            <strong><?= $qtdReguas ?></strong>
            <small>faixas cadastradas</small>
        </div>
        <div class="gam-kpi">
            <span class="gam-kpi-label">Hash da regra</span>
            <strong class="gam-mono gam-kpi-hash"><?= $versao["gav_tx_hashRegra"] ? gam_e(substr($versao["gav_tx_hashRegra"], 0, 12)) : "—" ?></strong>
            <small><?= $versao["gav_dt_publicacao"] ? "publicada em " . gam_e(gam_dt_br($versao["gav_dt_publicacao"], true)) : "ainda não publicada" ?></small>
        </div>
    </div>

    <?php if (empty($pilares)): ?>
        <div class="gam-card">
            <div class="gam-empty">
                <i class="fa fa-layer-group"></i>
                <h4>Versão sem pilares</h4>
                <p>Esta versão não está editável e não tem pilares. Crie uma nova versão; ela nascerá com a estrutura padrão de 3 pilares.</p>
                <a class="btn btn-primary" href="<?= gam_e(gam_url("programa.php?id=" . intval($versao["gav_nb_programa"]))) ?>">Voltar ao programa</a>
            </div>
        </div>
    <?php else: ?>
        <?php $pilarNum = 1; ?>
        <?php foreach ($pilares as $pilar): ?>
            <div class="gam-card">
                <div class="gam-card-head">
                    <div>
                        <span class="gam-kicker">Pilar <?= $pilarNum++ ?></span>
                        <h3><?= gam_e($pilar["gpi_tx_nome"]) ?></h3>
                        <p class="gam-muted gam-small"><?= gam_e($pilar["gpi_tx_descricao"]) ?></p>
                    </div>
                    <div class="gam-pillar-meta">
                        <span class="gam-badge gam-badge-soft">Peso <?= gam_e(gam_bp_label($pilar["gpi_nb_pesoBp"])) ?></span>
                        <span class="gam-badge gam-badge-ok">Teto <?= gam_e(gam_money($pilar["gpi_nb_tetoCentavos"])) ?></span>
                        <?php if (in_array("advertencias_formais", array_column($pilar["metricas"], "gme_tx_codigo"), true)): ?>
                            <a class="btn btn-default btn-sm" href="<?= gam_e(gam_url("penalidades.php?versao_id=" . $versaoId)) ?>">
                                <i class="fa fa-gavel"></i> Registrar advertências
                            </a>
                        <?php endif; ?>
                    </div>
                </div>

                <?php if (empty($pilar["metricas"])): ?>
                    <p class="gam-muted">Nenhuma métrica cadastrada neste pilar.</p>
                <?php else: ?>
                    <?php foreach ($pilar["metricas"] as $metrica): ?>
                        <div class="gam-metric">
                            <div class="gam-metric-head">
                                <div>
                                    <strong><?= gam_e($metrica["gme_tx_nome"]) ?></strong>
                                    <small class="gam-muted gam-mono"><?= gam_e($metrica["gme_tx_codigo"]) ?></small>
                                </div>
                                <div class="gam-metric-tags">
                                    <span class="gam-badge gam-badge-soft"><?= gam_e($metrica["gme_tx_fonte"]) ?>::<?= gam_e($metrica["gme_tx_campoFonte"]) ?></span>
                                    <span class="gam-badge gam-badge-soft"><?= gam_e($metrica["gme_tx_sentido"] === "menor_melhor" ? "menor é melhor" : "maior é melhor") ?></span>
                                    <?php if ($metrica["gme_tx_status"] === "informativa"): ?>
                                        <span class="gam-badge gam-badge-warn">Informativa — não paga</span>
                                    <?php endif; ?>
                                </div>
                            </div>

                            <?php
                            $gruposRegras = [];
                            foreach ($metrica["reguas"] as $regua) {
                                $chave = $regua["gru_tx_cargo"] . "|" . intval($regua["gru_nb_etapaInicio"]) . "|" . intval($regua["gru_nb_etapaFim"]);
                                if (!isset($gruposRegras[$chave])) {
                                    $gruposRegras[$chave] = [
                                        "cargo" => $regua["gru_tx_cargo"],
                                        "inicio" => intval($regua["gru_nb_etapaInicio"]),
                                        "fim" => intval($regua["gru_nb_etapaFim"]),
                                        "bandas" => [],
                                    ];
                                }
                                $gruposRegras[$chave]["bandas"][] = $regua;
                            }
                            ?>
                            <?php if (empty($gruposRegras)): ?>
                                <p class="gam-muted gam-small">Sem réguas cadastradas.</p>
                            <?php else: ?>
                                <div class="gam-rule-groups">
                                    <?php foreach ($gruposRegras as $grupo): ?>
                                        <?php
                                        $bandaOuro = null;
                                        foreach ($grupo["bandas"] as $b) {
                                            if (intval($b["gru_nb_percentualBp"]) === 10000) {
                                                $bandaOuro = $b;
                                                break;
                                            }
                                        }
                                        $ehBinaria = $metrica["gme_tx_tipo"] === "booleano";
                                        if ($ehBinaria) {
                                            $unidade = "cumprido";
                                        } elseif ($metrica["gme_tx_codigo"] === "ajustes_puniveis") {
                                            $unidade = "ajustes";
                                        } elseif ($metrica["gme_tx_codigo"] === "documentos_nao_assinados") {
                                            $unidade = "documentos";
                                        } else {
                                            $unidade = "ocorrências";
                                        }
                                        if ($ehBinaria || $metrica["gme_tx_sentido"] === "maior_melhor") {
                                            $metaValor = $bandaOuro ? intval($bandaOuro["gru_nb_limiteInferior"]) : 1;
                                        } else {
                                            $metaValor = ($bandaOuro && $bandaOuro["gru_nb_limiteSuperior"] !== null) ? intval($bandaOuro["gru_nb_limiteSuperior"]) : 0;
                                        }
                                        ?>
                                        <div class="gam-rule-group">
                                            <div class="gam-rule-group-head">
                                                <strong><?= gam_e($grupo["cargo"]) ?> · mês <?= gam_e(gam_etapa_label($grupo["inicio"], $grupo["fim"])) ?></strong>
                                                <?php if ($ehBinaria): ?>
                                                    <span class="gam-badge gam-badge-soft">Binária 0/1</span>
                                                <?php else: ?>
                                                    <span class="gam-badge gam-badge-ok">Meta Ouro: <?= $bandaOuro ? gam_e($metaValor . " " . $unidade) : "—" ?></span>
                                                <?php endif; ?>
                                            </div>
                                            <div class="table-responsive">
                                                <table class="table table-condensed gam-mini-table">
                                                    <thead>
                                                        <tr><th>Faixa</th><th>De</th><th>Até</th><th>%</th><th>Valor</th></tr>
                                                    </thead>
                                                    <tbody>
                                                        <?php foreach ($grupo["bandas"] as $regua): ?>
                                                            <?php $valorCentavos = intval(round(intval($pilar["gpi_nb_tetoCentavos"]) * intval($regua["gru_nb_percentualBp"]) / 10000)); ?>
                                                            <tr>
                                                                <td><span class="gam-dot-color" style="background:<?= gam_e($regua["gru_tx_cor"] ?: "#6b7280") ?>"></span> <?= gam_e($regua["gru_tx_nome"]) ?></td>
                                                                <td><?= gam_e(gam_numero($regua["gru_nb_limiteInferior"])) ?></td>
                                                                <td><?= $regua["gru_nb_limiteSuperior"] === null ? "∞" : gam_e(gam_numero($regua["gru_nb_limiteSuperior"])) ?></td>
                                                                <td><?= gam_e(gam_bp_label($regua["gru_nb_percentualBp"])) ?></td>
                                                                <td><?= gam_e(gam_money($valorCentavos)) ?></td>
                                                            </tr>
                                                        <?php endforeach; ?>
                                                    </tbody>
                                                </table>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
</div>

<?php rodape(); ?>
