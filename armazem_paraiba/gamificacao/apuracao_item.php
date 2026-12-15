<?php
/**
 * Drill-down de um colaborador na apuração.
 */
require_once __DIR__ . "/bootstrap.php";
gam_verifica_permissao('/gamificacao/apuracao_item.php');

if (!function_exists('gam_apuracao_item_status')) {
    function gam_apuracao_item_status(string $status): array
    {
        $mapa = [
            "ok" => ["texto" => "Calculado", "classe" => "gam-badge gam-badge-ok"],
            "preliminar" => ["texto" => "Prévia", "classe" => "gam-badge gam-badge-warn"],
            "sem_dados" => ["texto" => "Sem dados", "classe" => "gam-badge gam-badge-muted"],
            "divergente" => ["texto" => "Arquivo divergente", "classe" => "gam-badge gam-badge-danger"],
            "sem_regra" => ["texto" => "Sem faixa", "classe" => "gam-badge gam-badge-danger"],
            "erro" => ["texto" => "Erro", "classe" => "gam-badge gam-badge-danger"],
            "pendente" => ["texto" => "Pendente", "classe" => "gam-badge gam-badge-muted"],
        ];
        return $mapa[$status] ?? ["texto" => ucfirst($status), "classe" => "gam-badge gam-badge-soft"];
    }
}

$id = intval(gam_get("id", 0));
if ($id <= 0) {
    gam_flash("Item de apuração inválido.", "danger");
    gam_redirect(gam_url("apuracao.php"));
}

$rs = query(
    "SELECT i.*, a.gap_tx_competencia, a.gap_nb_versao, a.gap_nb_programa, a.gap_nb_empresa,
            a.gap_tx_status AS apuracao_status, a.gap_nb_revisao, a.gap_tx_hashDados,
            p.gpr_tx_nome, v.gav_nb_versao, v.gav_tx_rotulo, v.gav_tx_hashRegra,
            e.enti_tx_nome, e.enti_tx_matricula, e.enti_tx_ocupacao,
            emp.empr_tx_nome
       FROM gam_apuracao_item i
       JOIN gam_apuracao a ON a.gap_nb_id = i.gai_nb_apuracao
       JOIN gam_programa p ON p.gpr_nb_id = a.gap_nb_programa
       JOIN gam_programa_versao v ON v.gav_nb_id = a.gap_nb_versao
       JOIN entidade e ON e.enti_nb_id = i.gai_nb_entidade
       LEFT JOIN empresa emp ON emp.empr_nb_id = a.gap_nb_empresa
      WHERE i.gai_nb_id = ? LIMIT 1",
    "i",
    [$id]
);
$item = $rs ? mysqli_fetch_assoc($rs) : null;
if (!$item) {
    gam_flash("Item de apuração não encontrado.", "danger");
    gam_redirect(gam_url("apuracao.php"));
}

$detalhe = json_decode(strval($item["gai_tx_detalheJson"] ?? ""), true);
if (!is_array($detalhe)) {
    $detalhe = [];
}
$temPontuacaoDetalhe = array_key_exists("pontosTotal", $detalhe);
$pontosDetalhe = intval($detalhe["pontosTotal"] ?? 0);
$pontosMaxDetalhe = intval($detalhe["pontosMaxTotal"] ?? 0);

cabecalho("Gamificação & Bonificação");
?>
<link rel="stylesheet" href="<?= gam_e(gam_asset("gamificacao.css")) ?>">

<div class="gam-page">
    <?= gam_flash_html() ?>
    <div class="gam-page-head gam-no-print">
        <div>
            <a class="gam-back" href="<?= gam_e(gam_url("apuracao.php?id=" . intval($item["gai_nb_apuracao"]))) ?>"><i class="fa fa-arrow-left"></i> Voltar ao resultado</a>
            <h2><?= gam_e($item["enti_tx_nome"]) ?></h2>
            <p class="gam-muted">
                <?= gam_e($item["enti_tx_matricula"] ?: "—") ?>
                <span class="gam-dot">·</span>
                <?= gam_e($item["gai_tx_cargo"]) ?>
                <span class="gam-dot">·</span>
                etapa <?= intval($item["gai_nb_etapa"]) ?>
                <span class="gam-dot">·</span>
                <?= gam_e(gam_competencia_br($item["gap_tx_competencia"])) ?>
                <span class="gam-dot">·</span>
                <?= gam_e($item["gpr_tx_nome"]) ?> · versão <?= intval($item["gav_nb_versao"]) ?>
            </p>
        </div>
        <div class="gam-head-actions">
            <a class="btn btn-default" href="<?= gam_e(gam_url("apuracao.php?id=" . intval($item["gai_nb_apuracao"]))) ?>">Resultado da competência</a>
            <button type="button" class="btn btn-default" onclick="window.print()"><i class="fa fa-print"></i> Imprimir detalhe</button>
        </div>
    </div>

    <div class="gam-print-header">
        <div class="gam-print-brand">
            <strong><?= gam_e($item["empr_tx_nome"] ?: gam_empresa_nome($item["gap_nb_empresa"])) ?></strong>
            <span>Gamificação &amp; Bonificação</span>
        </div>
        <h1>Detalhe do colaborador</h1>
        <p>
            <?= gam_e($item["enti_tx_nome"]) ?>
            <span class="gam-dot">·</span>
            matrícula <?= gam_e($item["enti_tx_matricula"] ?: "—") ?>
            <span class="gam-dot">·</span>
            <?= gam_e($item["gai_tx_cargo"]) ?>
            <span class="gam-dot">·</span>
            <?= gam_e(gam_competencia_br($item["gap_tx_competencia"])) ?>
            <span class="gam-dot">·</span>
            <?= gam_e($item["gpr_tx_nome"]) ?> · versão <?= intval($item["gav_nb_versao"]) ?>
            <span class="gam-dot">·</span>
            revisão <?= intval($item["gap_nb_revisao"]) ?>
        </p>
        <div class="gam-print-meta">
            <span>Gerado em <?= gam_e(date("d/m/Y H:i")) ?> por <?= gam_e(gam_usuario_nome()) ?></span>
            <span>
                <?= gam_e(gam_status_label($item["apuracao_status"])) ?>
                <span class="gam-dot">·</span>
                <?= gam_e($item["gai_tx_status"] === "preliminar" ? "Prévia" : gam_status_label($item["gai_tx_status"])) ?>
                <?php if ($temPontuacaoDetalhe): ?>
                    <span class="gam-dot">·</span>
                    Pontos: <?= intval($pontosDetalhe) ?><?= $pontosMaxDetalhe > 0 ? " / " . intval($pontosMaxDetalhe) : "" ?>
                <?php endif; ?>
            </span>
        </div>
    </div>

    <div class="gam-kpis">
        <div class="gam-kpi">
            <span class="gam-kpi-label">Valor conquistado</span>
            <strong><?= gam_e(gam_money($item["gai_nb_valorLiquidoCentavos"])) ?></strong>
            <small>valor antes do limite: <?= gam_e(gam_money($item["gai_nb_valorBrutoCentavos"])) ?></small>
        </div>
        <div class="gam-kpi">
            <span class="gam-kpi-label">Situação</span>
            <strong style="font-size:18px;"><?= gam_e($item["gai_tx_status"] === "preliminar" ? "Prévia" : gam_status_label($item["gai_tx_status"])) ?></strong>
            <small>revisão <?= intval($item["gap_nb_revisao"]) ?></small>
        </div>
        <div class="gam-kpi">
            <span class="gam-kpi-label">Participa do prêmio</span>
            <strong style="font-size:18px;"><?= $item["gai_tx_elegivel"] === "sim" ? "Sim" : "Não" ?></strong>
            <small><?= gam_e($item["empr_tx_nome"] ?: gam_empresa_nome($item["gap_nb_empresa"])) ?></small>
        </div>
        <div class="gam-kpi">
            <span class="gam-kpi-label">Valor máximo</span>
            <strong><?= gam_e(gam_money($detalhe["tetoProgramaCentavos"] ?? 0)) ?></strong>
            <small>máximo do programa por colaborador</small>
        </div>
        <div class="gam-kpi">
            <span class="gam-kpi-label">Pontos</span>
            <?php if ($temPontuacaoDetalhe): ?>
                <strong><?= intval($pontosDetalhe) ?><?= $pontosMaxDetalhe > 0 ? " / " . intval($pontosMaxDetalhe) : "" ?></strong>
                <small>pontos conquistados no ranking</small>
            <?php else: ?>
                <strong>—</strong>
                <small>recalcule a apuração para gerar pontos</small>
            <?php endif; ?>
        </div>
    </div>

    <?php if (empty($detalhe["pilares"])): ?>
        <div class="gam-card">
            <div class="gam-empty">
                <i class="fa fa-layer-group"></i>
                <h4>Sem detalhe de pilares</h4>
                <p>Esta apuração foi gravada sem o detalhamento por pilar.</p>
            </div>
        </div>
    <?php else: ?>
        <?php foreach ($detalhe["pilares"] as $pilar): ?>
            <?php $statusPilar = gam_apuracao_item_status(strval($pilar["status"] ?? "")); ?>
            <div class="gam-card">
                <div class="gam-card-head">
                    <div>
                        <span class="gam-kicker">Pilar</span>
                        <h3><?= gam_e($pilar["nome"] ?? $pilar["codigo"] ?? "") ?></h3>
                        <p class="gam-muted gam-small">
                            Máximo <?= gam_e(gam_money($pilar["tetoCentavos"] ?? 0)) ?>
                            <span class="gam-dot">·</span>
                            Mínimo <?= gam_e(gam_money($pilar["pisoCentavos"] ?? 0)) ?>
                            <span class="gam-dot">·</span>
                            Conquista <?= gam_e(gam_bp_label($pilar["percentualBp"] ?? 0)) ?>
                            <?php if (array_key_exists("pontos", $pilar)): ?>
                                <span class="gam-dot">·</span>
                                Pontos <?= intval($pilar["pontos"] ?? 0) ?><?= intval($pilar["pontosMax"] ?? 0) > 0 ? " / " . intval($pilar["pontosMax"]) : "" ?>
                            <?php endif; ?>
                        </p>
                    </div>
                    <div class="gam-pillar-meta">
                        <span class="<?= gam_e($statusPilar["classe"]) ?>"><?= gam_e($statusPilar["texto"]) ?></span>
                        <span class="gam-badge gam-badge-ok">Valor conquistado: <?= gam_e(gam_money($pilar["valorCentavos"] ?? 0)) ?></span>
                        <?php if (array_key_exists("pontos", $pilar)): ?>
                            <span class="gam-badge gam-badge-soft">Pontos: <?= intval($pilar["pontos"] ?? 0) ?><?= intval($pilar["pontosMax"] ?? 0) > 0 ? " / " . intval($pilar["pontosMax"]) : "" ?></span>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="table-responsive">
                    <table class="table table-striped gam-table">
                        <thead>
                            <tr>
                                <th>Critério</th>
                                <th>Resultado</th>
                                <th>Faixa</th>
                                <th>Conquista</th>
                                <th>Situação</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach (($pilar["metricas"] ?? []) as $metrica): ?>
                                <?php
                                $statusMetrica = gam_apuracao_item_status(strval($metrica["status"] ?? ""));
                                $regua = $metrica["regua"] ?? null;
                                $faixa = "—";
                                if ($regua) {
                                    $faixa = strval($regua["nome"] ?? "");
                                    $min = gam_numero($regua["limiteInferior"] ?? 0);
                                    $max = $regua["limiteSuperior"] !== null ? gam_numero($regua["limiteSuperior"]) : "∞";
                                    $faixa .= " (" . $min . "–" . $max . ")";
                                }
                                ?>
                                <tr>
                                    <td>
                                        <strong><?= gam_e($metrica["nome"] ?? "") ?></strong>
                                    </td>
                                    <td><?= gam_e(gam_numero($metrica["valor"] ?? 0)) ?> <small class="gam-muted"><?= gam_e($metrica["unidade"] ?? "") ?></small></td>
                                    <td><?= gam_e($faixa) ?></td>
                                    <td><?= gam_e(gam_bp_label($metrica["percentualBp"] ?? 0)) ?></td>
                                    <td><span class="<?= gam_e($statusMetrica["classe"]) ?>"><?= gam_e($statusMetrica["texto"]) ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <p class="help-block gam-help">
                    <?php if (strval($pilar["modo"] ?? "") === "media"): ?>
                        O valor do pilar é pago <strong>uma única vez</strong>. A conquista é a média ponderada dos critérios.
                    <?php else: ?>
                        O valor do pilar é pago <strong>uma única vez</strong>. Se qualquer critério ficar abaixo de 100%,
                        o pilar usa o menor percentual.
                    <?php endif; ?>
                </p>

                <?php foreach (($pilar["metricas"] ?? []) as $metrica): ?>
                    <?php if (!empty($metrica["detalhe_fonte"])): ?>
                        <p class="help-block gam-help">
                            <strong>Como foi calculado:</strong> <?= gam_e($metrica["detalhe_fonte"]) ?>
                        </p>
                    <?php endif; ?>
                <?php endforeach; ?>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>

    <div class="gam-print-footer">
        <p>
            <strong>Código de conferência:</strong>
            <span class="gam-mono"><?= gam_e(substr(strval($item["gai_tx_hashDetalhe"]), 0, 16)) ?></span>
        </p>
        <p>
            Gerado em <?= gam_e(date("d/m/Y H:i")) ?> por <?= gam_e(gam_usuario_nome()) ?>.
        </p>
    </div>
</div>

<?php rodape(); ?>
