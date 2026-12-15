<?php
/**
 * Dashboard do módulo Gamificação & Bonificação.
 */
require_once __DIR__ . "/bootstrap.php";

gam_verifica_permissao('/gamificacao/index.php');

$flash = gam_take_flash();

$totalProgramas = 0;
$totalVersoesPublicadas = 0;
$totalApuracoes = 0;
$totalExcecoesPendentes = 0;

$rs = query("SELECT COUNT(*) AS total FROM gam_programa");
if ($rs && ($row = mysqli_fetch_assoc($rs))) $totalProgramas = intval($row["total"]);

$rs = query("SELECT COUNT(*) AS total FROM gam_programa_versao WHERE gav_tx_status = 'publicada'");
if ($rs && ($row = mysqli_fetch_assoc($rs))) $totalVersoesPublicadas = intval($row["total"]);

$rs = query("SELECT COUNT(*) AS total FROM gam_apuracao");
if ($rs && ($row = mysqli_fetch_assoc($rs))) $totalApuracoes = intval($row["total"]);

$rs = query("SELECT COUNT(*) AS total FROM gam_excecao WHERE gex_tx_status = 'solicitada'");
if ($rs && ($row = mysqli_fetch_assoc($rs))) $totalExcecoesPendentes = intval($row["total"]);

$programas = [];
$rs = query(
    "SELECT p.*, e.empr_tx_nome,
            (SELECT COUNT(*) FROM gam_programa_versao v WHERE v.gav_nb_programa = p.gpr_nb_id) AS qtd_versoes,
            (SELECT v2.gav_tx_status FROM gam_programa_versao v2 WHERE v2.gav_nb_programa = p.gpr_nb_id ORDER BY v2.gav_nb_versao DESC LIMIT 1) AS ultima_versao_status
       FROM gam_programa p
       LEFT JOIN empresa e ON e.empr_nb_id = p.gpr_nb_empresa
      ORDER BY p.gpr_nb_id DESC
      LIMIT 5"
);
if ($rs) $programas = mysqli_fetch_all($rs, MYSQLI_ASSOC);

$eventos = gam_evento_listar(0, 0, 6);

cabecalho("Gamificação & Bonificação");
?>
<link rel="stylesheet" href="<?= gam_e(gam_asset("gamificacao.css")) ?>">

<div class="gam-page">
    <?php if ($flash): ?>
        <div class="alert alert-<?= gam_e(($flash["tipo"] ?? "") === "danger" ? "danger" : "success") ?> gam-flash">
            <?= gam_e($flash["mensagem"] ?? "") ?>
        </div>
    <?php endif; ?>

    <div class="gam-hero">
        <div class="gam-hero-copy">
            <span class="gam-kicker"><i class="fa fa-trophy"></i> Premiação por conformidade operacional</span>
            <h2>Gamificação &amp; Bonificação</h2>
            <p>
                Configure o programa, apure o mês e pague com trilha auditável. O módulo lê
                ajustes, não conformidades, endossos e assinaturas — sem alterar ponto, espelho
                ou endosso.
            </p>
            <div class="gam-hero-points">
                <span><i class="fa fa-check-circle"></i> Modelo 3 blocos independentes</span>
                <span><i class="fa fa-shield"></i> Snapshot com hash</span>
                <span><i class="fa fa-users"></i> Ranking opt-in</span>
                <span><i class="fa fa-lock"></i> Quatro olhos</span>
            </div>
        </div>
        <div class="gam-hero-actions">
            <a class="btn btn-primary btn-lg" href="<?= gam_e(gam_url("programas.php")) ?>">
                <i class="fa fa-cog"></i> Configurar programa
            </a>
            <a class="btn btn-default btn-lg" href="<?= gam_e(gam_url("programas.php?gam_acao=novo")) ?>">
                <i class="fa fa-plus"></i> Novo programa
            </a>
            <a class="btn btn-default btn-lg" href="<?= gam_e(gam_url("apuracao.php")) ?>">
                <i class="fa fa-chart-line"></i> Ver resultados
            </a>
            <small>A configuração é versionada: publicar uma versão não altera o passado.</small>
        </div>
    </div>

    <div class="gam-kpis">
        <div class="gam-kpi">
            <span class="gam-kpi-label">Programas</span>
            <strong><?= $totalProgramas ?></strong>
            <small>cadastrados neste tenant</small>
        </div>
        <div class="gam-kpi">
            <span class="gam-kpi-label">Versões publicadas</span>
            <strong><?= $totalVersoesPublicadas ?></strong>
            <small>regras imutáveis em vigor</small>
        </div>
        <div class="gam-kpi">
            <span class="gam-kpi-label">Apurações</span>
            <strong><?= $totalApuracoes ?></strong>
            <small>competências calculadas</small>
        </div>
        <div class="gam-kpi <?= $totalExcecoesPendentes > 0 ? "gam-kpi-warn" : "" ?>">
            <span class="gam-kpi-label">Exceções pendentes</span>
            <strong><?= $totalExcecoesPendentes ?></strong>
            <small>aguardando aprovação</small>
        </div>
    </div>

    <div class="gam-grid-2">
        <div class="gam-card">
            <div class="gam-card-head">
                <div>
                    <span class="gam-kicker">Modelo confirmado</span>
                    <h3>Como o prêmio é composto</h3>
                </div>
                <a class="btn btn-default btn-sm" href="<?= gam_e(gam_url("programas.php")) ?>">Ver programas</a>
            </div>
            <div class="gam-blocks">
                <div class="gam-block">
                    <span class="gam-block-value">R$ 100</span>
                    <strong>Autonomia</strong>
                    <p>Ajustes INS/EXC puníveis, com escada mês 1/2/3+. O recorte de espera/descanso é informativo.</p>
                </div>
                <div class="gam-block">
                    <span class="gam-block-value">R$ 60</span>
                    <strong>Documentos</strong>
                    <p>Documentos enviados pelo módulo de assinatura e não assinados: 0 = 100%; 1–10 = 70%; 11–20 = 50%; 21+ = 0%.</p>
                </div>
                <div class="gam-block">
                    <span class="gam-block-value">R$ 40</span>
                    <strong>Disciplina</strong>
                    <p>Sem faltas injustificadas e sem advertências formais. Espera/descanso e intervalos ficam como diagnóstico.</p>
                </div>
            </div>
            <p class="gam-muted gam-small">
                Total máximo de R$ 200,00 por colaborador/mês.
            </p>
        </div>

        <div class="gam-card">
            <div class="gam-card-head">
                <div>
                    <span class="gam-kicker">Atalhos</span>
                    <h3>Próximos passos</h3>
                </div>
            </div>
            <div class="gam-links">
                <a class="gam-link" href="<?= gam_e(gam_url("programas.php")) ?>">
                    <span class="gam-link-icon"><i class="fa fa-cog"></i></span>
                    <span><strong>Programas e versões</strong><small>Empresa, vigência, teto e publicação</small></span>
                </a>
                <a class="gam-link" href="<?= gam_e(gam_url("programas.php")) ?>">
                    <span class="gam-link-icon"><i class="fa fa-layer-group"></i></span>
                    <span><strong>Pilares e faixas</strong><small>Abra uma versão para configurar pesos e faixas</small></span>
                </a>
                <a class="gam-link" href="<?= gam_e(gam_url("penalidades.php")) ?>">
                    <span class="gam-link-icon"><i class="fa fa-gavel"></i></span>
                    <span><strong>Advertências e suspensões</strong><small>Registro formal que alimenta o Pilar 3</small></span>
                </a>
                <a class="gam-link" href="<?= gam_e(gam_url("apuracao.php")) ?>">
                    <span class="gam-link-icon"><i class="fa fa-chart-line"></i></span>
                    <span><strong>Apuração e resultados</strong><small>Quem bateu a meta, faixa e valor por competência</small></span>
                </a>
            </div>
        </div>
    </div>

    <div class="gam-card">
        <div class="gam-card-head">
            <div>
                <span class="gam-kicker">Últimos cadastros</span>
                <h3>Programas recentes</h3>
            </div>
            <a class="btn btn-default btn-sm" href="<?= gam_e(gam_url("programas.php")) ?>">Ver todos</a>
        </div>
        <?php if (empty($programas)): ?>
            <div class="gam-empty">
                <i class="fa fa-trophy"></i>
                <h4>Nenhum programa ainda</h4>
                <p>Crie o primeiro programa para começar a configurar pilares, réguas e metas.</p>
                <a class="btn btn-primary" href="<?= gam_e(gam_url("programas.php?gam_acao=novo")) ?>">Criar programa</a>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-striped gam-table">
                    <thead>
                        <tr>
                            <th>Programa</th>
                            <th>Empresa</th>
                            <th>Status</th>
                            <th>Teto</th>
                            <th>Versões</th>
                            <th>Última versão</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($programas as $p): ?>
                            <tr>
                                <td><strong><?= gam_e($p["gpr_tx_nome"]) ?></strong></td>
                                <td><?= gam_e(gam_empresa_nome($p["gpr_nb_empresa"])) ?></td>
                                <td><span class="<?= gam_e(gam_status_class($p["gpr_tx_status"])) ?>"><?= gam_e(gam_status_label($p["gpr_tx_status"])) ?></span></td>
                                <td><?= gam_e(gam_money($p["gpr_nb_valorMaxCentavos"])) ?></td>
                                <td><?= intval($p["qtd_versoes"]) ?></td>
                                <td>
                                    <?php if (!empty($p["ultima_versao_status"])): ?>
                                        <span class="<?= gam_e(gam_status_class($p["ultima_versao_status"])) ?>"><?= gam_e(gam_status_label($p["ultima_versao_status"])) ?></span>
                                    <?php else: ?>
                                        <span class="gam-muted">—</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-right">
                                    <a class="btn btn-default btn-sm" href="<?= gam_e(gam_url("programa.php?id=" . intval($p["gpr_nb_id"]))) ?>">Abrir</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <div class="gam-card">
        <div class="gam-card-head">
            <div>
                <span class="gam-kicker">Auditoria</span>
                <h3>Eventos recentes</h3>
            </div>
        </div>
        <?php if (empty($eventos)): ?>
            <p class="gam-muted">Nenhum evento registrado ainda. As ações de configuração, apuração e pagamento aparecem aqui.</p>
        <?php else: ?>
            <ul class="gam-timeline">
                <?php foreach ($eventos as $ev): ?>
                    <li>
                        <span class="gam-timeline-dot"></span>
                        <div>
                            <strong><?= gam_e($ev["gev_tx_tipo"]) ?></strong>
                            <small><?= gam_e(gam_dt_br($ev["gev_dt_data"], true)) ?> · <?= gam_e($ev["gev_tx_ator"] ?: "sistema") ?></small>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </div>
</div>

<?php rodape(); ?>
