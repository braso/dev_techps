<?php
/**
 * Detalhe do programa: versões e ciclo de publicação.
 */
require_once __DIR__ . "/bootstrap.php";
gam_verifica_permissao('/gamificacao/programa.php');

$programaId = intval(gam_get("id", gam_post("programa_id", 0)));
if ($programaId <= 0) {
    gam_flash("Programa inválido.", "danger");
    gam_redirect(gam_url("programas.php"));
}

$rs = query("SELECT p.*, e.empr_tx_nome FROM gam_programa p LEFT JOIN empresa e ON e.empr_nb_id = p.gpr_nb_empresa WHERE p.gpr_nb_id = ? LIMIT 1", "i", [$programaId]);
$programa = $rs ? mysqli_fetch_assoc($rs) : null;
if (!$programa) {
    gam_flash("Programa não encontrado.", "danger");
    gam_redirect(gam_url("programas.php"));
}

$erros = [];

if (($_SERVER["REQUEST_METHOD"] ?? "") === "POST") {
    if (!gam_csrf_check()) {
        gam_flash("Sessão expirada. Tente novamente.", "danger");
        gam_redirect(gam_url("programa.php?id=" . $programaId));
    }
    $acao = strval(gam_post("acao_form", ""));

    if ($acao === "nova_versao") {
        $rotulo = trim(strval(gam_post("rotulo", "")));
        $inicio = trim(strval(gam_post("vigencia_inicio", "")));
        $fim = trim(strval(gam_post("vigencia_fim", "")));
        if ($inicio === "") {
            $erros[] = "Informe o início da vigência.";
        }
        if ($fim !== "" && $fim < $inicio) {
            $erros[] = "O fim da vigência não pode ser anterior ao início.";
        }
        if (empty($erros)) {
            $rsMax = query("SELECT COALESCE(MAX(gav_nb_versao), 0) + 1 AS proxima FROM gam_programa_versao WHERE gav_nb_programa = ?", "i", [$programaId]);
            $proxima = $rsMax ? intval(mysqli_fetch_assoc($rsMax)["proxima"]) : 1;
            $rsAnterior = query("SELECT gav_nb_id FROM gam_programa_versao WHERE gav_nb_programa = ? ORDER BY gav_nb_versao DESC LIMIT 1", "i", [$programaId]);
            $anteriorId = $rsAnterior ? intval(mysqli_fetch_assoc($rsAnterior)["gav_nb_id"]) : 0;
            if ($rotulo === "") {
                $rotulo = "Versão " . $proxima;
            }
            query(
                "INSERT INTO gam_programa_versao
                    (gav_nb_programa, gav_nb_versao, gav_tx_rotulo, gav_dt_vigenciaInicio, gav_dt_vigenciaFim,
                     gav_tx_status, gav_nb_userCriacao, gav_dt_dataCadastro, gav_dt_dataAtualiza)
                 VALUES (?, ?, ?, ?, ?, 'rascunho', ?, NOW(), NOW())",
                "iisssi",
                [$programaId, $proxima, $rotulo, $inicio, ($fim !== "" ? $fim : null), gam_usuario_id()]
            );
            $versaoId = intval(mysqli_insert_id($conn));
            if ($versaoId <= 0 || gam_sql_erro() !== "") {
                $erros[] = "Falha ao criar a versão: " . gam_sql_erro();
            } else {
                gam_evento_registrar("versao_criada", [
                    "depois" => ["programa" => $programaId, "versao" => $proxima, "rotulo" => $rotulo, "inicio" => $inicio, "fim" => $fim],
                ]);

                $resultadoEstrutura = ["ok" => false, "mensagem" => ""];
                $mensagem = "";
                if ($anteriorId > 0 && gam_versao_tem_3_blocos($anteriorId)) {
                    $resultadoEstrutura = gam_versao_clonar($anteriorId, $versaoId);
                    if (!empty($resultadoEstrutura["ok"])) {
                        $mensagem = "Versão criada como cópia da versão anterior.";
                    } else {
                        $resultadoEstrutura = gam_template_aplicar($versaoId, "3_blocos");
                        $mensagem = !empty($resultadoEstrutura["ok"])
                            ? "Versão criada com a estrutura padrão de 3 pilares (não foi possível copiar a anterior)."
                            : "Versão criada, mas a estrutura não foi montada: " . $resultadoEstrutura["mensagem"];
                    }
                } else {
                    $resultadoEstrutura = gam_template_aplicar($versaoId, "3_blocos");
                    $mensagem = !empty($resultadoEstrutura["ok"])
                        ? "Versão criada com a estrutura padrão de 3 pilares."
                        : "Versão criada, mas a estrutura não foi montada: " . $resultadoEstrutura["mensagem"];
                }

                gam_flash($mensagem, !empty($resultadoEstrutura["ok"]) ? "success" : "danger");
                gam_redirect(gam_url("versao.php?id=" . $versaoId));
            }
        }
    }

    if ($acao === "status_versao") {
        $versaoId = intval(gam_post("versao_id", 0));
        $novoStatus = strval(gam_post("novo_status", ""));
        $rsVersao = query("SELECT * FROM gam_programa_versao WHERE gav_nb_id = ? AND gav_nb_programa = ? LIMIT 1", "ii", [$versaoId, $programaId]);
        $versao = $rsVersao ? mysqli_fetch_assoc($rsVersao) : null;
        if (!$versao) {
            gam_flash("Versão não encontrada.", "danger");
            gam_redirect(gam_url("programa.php?id=" . $programaId));
        }
        $statusAtual = strval($versao["gav_tx_status"]);
        $transicoes = [
            "rascunho" => ["em_simulacao", "aprovada", "publicada"],
            "em_simulacao" => ["aprovada", "publicada", "arquivada"],
            "aprovada" => ["publicada", "arquivada"],
            "publicada" => ["arquivada"],
            "arquivada" => [],
        ];
        if (!isset($transicoes[$statusAtual]) || !in_array($novoStatus, $transicoes[$statusAtual], true)) {
            gam_flash("Transição de status inválida.", "danger");
            gam_redirect(gam_url("programa.php?id=" . $programaId));
        }

        if (gam_quatro_olhos() && $novoStatus === "aprovada" && intval($versao["gav_nb_userCriacao"]) === gam_usuario_id()) {
            gam_flash("A aprovação deve ser feita por outra pessoa (quatro olhos).", "danger");
            gam_redirect(gam_url("programa.php?id=" . $programaId));
        }
        if (gam_quatro_olhos() && $novoStatus === "publicada" && intval($versao["gav_nb_userCriacao"]) === gam_usuario_id()) {
            gam_flash("A publicação deve ser feita por outra pessoa (quatro olhos).", "danger");
            gam_redirect(gam_url("programa.php?id=" . $programaId));
        }

        if ($novoStatus === "publicada") {
            $inicioVig = strval($versao["gav_dt_vigenciaInicio"] ?? "");
            $fimVig = $versao["gav_dt_vigenciaFim"] ?? null;
            $rsOverlap = query(
                "SELECT gav_nb_versao, gav_dt_vigenciaInicio, gav_dt_vigenciaFim
                   FROM gam_programa_versao
                  WHERE gav_nb_programa = ? AND gav_tx_status = 'publicada' AND gav_nb_id <> ?
                    AND (gav_dt_vigenciaFim IS NULL OR gav_dt_vigenciaFim >= ?)
                    AND (? IS NULL OR ? >= gav_dt_vigenciaInicio)
                  ORDER BY gav_nb_versao DESC",
                "iisss",
                [$programaId, $versaoId, $inicioVig, $fimVig, $fimVig]
            );
            $conflitos = $rsOverlap ? mysqli_fetch_all($rsOverlap, MYSQLI_ASSOC) : [];
            if ($conflitos) {
                $rotulos = array_map(fn($v) => "v" . intval($v["gav_nb_versao"]) . " (" . gam_dt_br($v["gav_dt_vigenciaInicio"]) . " a " . (!empty($v["gav_dt_vigenciaFim"]) ? gam_dt_br($v["gav_dt_vigenciaFim"]) : "em diante") . ")", $conflitos);
                $erros[] = "A vigência se sobrepõe a versão publicada: " . implode(", ", $rotulos) . ".";
            }

            $rsPesos = query("SELECT COALESCE(SUM(gpi_nb_pesoBp), 0) AS pesos, COALESCE(SUM(gpi_nb_tetoCentavos), 0) AS teto, COUNT(*) AS total FROM gam_pilar WHERE gpi_nb_versao = ? AND gpi_tx_status = 'ativo'", "i", [$versaoId]);
            $pesos = $rsPesos ? mysqli_fetch_assoc($rsPesos) : ["pesos" => 0, "teto" => 0, "total" => 0];
            $rsMetricas = query("SELECT COUNT(*) AS total FROM gam_metrica m JOIN gam_pilar p ON p.gpi_nb_id = m.gme_nb_pilar WHERE p.gpi_nb_versao = ? AND m.gme_tx_status = 'ativo'", "i", [$versaoId]);
            $totalMetricas = $rsMetricas ? intval(mysqli_fetch_assoc($rsMetricas)["total"]) : 0;
            $rsSemRegua = query(
                "SELECT COUNT(*) AS total FROM gam_metrica m
                   JOIN gam_pilar p ON p.gpi_nb_id = m.gme_nb_pilar
                  WHERE p.gpi_nb_versao = ? AND m.gme_tx_status = 'ativo'
                    AND NOT EXISTS (SELECT 1 FROM gam_regua r WHERE r.gru_nb_metrica = m.gme_nb_id)",
                "i",
                [$versaoId]
            );
            $semRegua = $rsSemRegua ? intval(mysqli_fetch_assoc($rsSemRegua)["total"]) : 0;
            if (intval($pesos["pesos"]) !== 10000) {
                $erros[] = "A soma dos pesos dos pilares deve ser 100% (atual: " . gam_bp_label($pesos["pesos"]) . ").";
            }
            if (intval($pesos["total"]) === 0 || $totalMetricas === 0) {
                $erros[] = "A versão precisa de ao menos um pilar e uma métrica ativa.";
            }
            if ($semRegua > 0) {
                $erros[] = "Existem métricas ativas sem régua de faixas.";
            }
            if (intval($pesos["teto"]) > intval($programa["gpr_nb_valorMaxCentavos"])) {
                $erros[] = "A soma dos tetos dos pilares ultrapassa o teto do programa.";
            }

            if (empty($erros)) {
                $hash = gam_hash([
                    "programa" => $programaId,
                    "versao" => $versaoId,
                    "pilares" => mysqli_fetch_all(query("SELECT * FROM gam_pilar WHERE gpi_nb_versao = ? ORDER BY gpi_nb_ordem", "i", [$versaoId]), MYSQLI_ASSOC),
                    "metricas" => mysqli_fetch_all(query("SELECT m.* FROM gam_metrica m JOIN gam_pilar p ON p.gpi_nb_id = m.gme_nb_pilar WHERE p.gpi_nb_versao = ? ORDER BY m.gme_nb_id", "i", [$versaoId]), MYSQLI_ASSOC),
                    "reguas" => mysqli_fetch_all(query("SELECT r.* FROM gam_regua r JOIN gam_metrica m ON m.gme_nb_id = r.gru_nb_metrica JOIN gam_pilar p ON p.gpi_nb_id = m.gme_nb_pilar WHERE p.gpi_nb_versao = ? ORDER BY r.gru_nb_id", "i", [$versaoId]), MYSQLI_ASSOC),
                    "metas" => mysqli_fetch_all(query("SELECT * FROM gam_meta WHERE gmt_nb_versao = ? ORDER BY gmt_nb_id", "i", [$versaoId]), MYSQLI_ASSOC),
                    "elegibilidade" => mysqli_fetch_all(query("SELECT * FROM gam_regra_elegibilidade WHERE gel_nb_versao = ? ORDER BY gel_nb_ordem", "i", [$versaoId]), MYSQLI_ASSOC),
                ]);
                query(
                    "UPDATE gam_programa_versao
                        SET gav_tx_status = 'publicada', gav_tx_hashRegra = ?, gav_nb_userPublicacao = ?, gav_dt_publicacao = NOW(), gav_dt_dataAtualiza = NOW()
                      WHERE gav_nb_id = ?",
                    "sii",
                    [$hash, gam_usuario_id(), $versaoId]
                );
                if (gam_sql_erro() !== "") {
                    $erros[] = "Falha ao publicar a versão: " . gam_sql_erro();
                } else {
                    gam_evento_registrar("versao_publicada", [
                        "antes" => ["status" => $statusAtual],
                        "depois" => ["status" => "publicada", "hash" => $hash, "versao" => $versaoId],
                    ]);
                    gam_flash("Versão publicada. A regra está congelada e pronta para apuração.");
                    gam_redirect(gam_url("versao.php?id=" . $versaoId));
                }
            }
        } elseif ($novoStatus === "aprovada") {
            query("UPDATE gam_programa_versao SET gav_tx_status = 'aprovada', gav_nb_userAprovacao = ?, gav_dt_aprovacao = NOW(), gav_dt_dataAtualiza = NOW() WHERE gav_nb_id = ?", "ii", [gam_usuario_id(), $versaoId]);
            if (gam_sql_erro() !== "") {
                gam_flash("Falha ao aprovar a versão: " . gam_sql_erro(), "danger");
            } else {
                gam_evento_registrar("versao_aprovada", ["depois" => ["versao" => $versaoId, "status" => "aprovada"]]);
                gam_flash("Versão aprovada. Agora ela pode ser publicada.");
            }
            gam_redirect(gam_url("programa.php?id=" . $programaId));
        } else {
            query("UPDATE gam_programa_versao SET gav_tx_status = ?, gav_dt_dataAtualiza = NOW() WHERE gav_nb_id = ?", "si", [$novoStatus, $versaoId]);
            if (gam_sql_erro() !== "") {
                gam_flash("Falha ao atualizar o status da versão: " . gam_sql_erro(), "danger");
            } else {
                gam_evento_registrar("versao_status", [
                    "antes" => ["status" => $statusAtual],
                    "depois" => ["status" => $novoStatus, "versao" => $versaoId],
                ]);
                gam_flash("Status da versão atualizado para " . gam_status_label($novoStatus) . ".");
            }
            gam_redirect(gam_url("programa.php?id=" . $programaId));
        }
    }
}

$versoes = [];
$rs = query(
    "SELECT v.*,
            (SELECT COUNT(*) FROM gam_pilar p WHERE p.gpi_nb_versao = v.gav_nb_id) AS qtd_pilares,
            (SELECT COUNT(*) FROM gam_metrica m JOIN gam_pilar p2 ON p2.gpi_nb_id = m.gme_nb_pilar WHERE p2.gpi_nb_versao = v.gav_nb_id AND m.gme_tx_status <> 'informativa') AS qtd_metricas,
            (SELECT COUNT(*) FROM gam_regua r JOIN gam_metrica m2 ON m2.gme_nb_id = r.gru_nb_metrica JOIN gam_pilar p3 ON p3.gpi_nb_id = m2.gme_nb_pilar WHERE p3.gpi_nb_versao = v.gav_nb_id) AS qtd_reguas
       FROM gam_programa_versao v
      WHERE v.gav_nb_programa = ?
      ORDER BY v.gav_nb_versao DESC",
    "i",
    [$programaId]
);
if ($rs) $versoes = mysqli_fetch_all($rs, MYSQLI_ASSOC);

$ultimaPublicada = null;
foreach ($versoes as $v) {
    if ($v["gav_tx_status"] === "publicada") {
        $ultimaPublicada = $v;
        break;
    }
}

cabecalho("Gamificação & Bonificação");
?>
<link rel="stylesheet" href="<?= gam_e(gam_asset("gamificacao.css")) ?>">

<div class="gam-page">
    <?= gam_flash_html() ?>
    <div class="gam-page-head">
        <div>
            <a class="gam-back" href="<?= gam_e(gam_url("programas.php")) ?>"><i class="fa fa-arrow-left"></i> Programas</a>
            <h2><?= gam_e($programa["gpr_tx_nome"]) ?></h2>
            <p class="gam-muted">
                <?= gam_e($programa["empr_tx_nome"] ?: gam_empresa_nome($programa["gpr_nb_empresa"])) ?>
                <span class="gam-dot">·</span>
                <span class="<?= gam_e(gam_status_class($programa["gpr_tx_status"])) ?>"><?= gam_e(gam_status_label($programa["gpr_tx_status"])) ?></span>
                <span class="gam-dot">·</span>
                Teto <?= gam_e(gam_money($programa["gpr_nb_valorMaxCentavos"])) ?>
            </p>
        </div>
        <div class="gam-head-actions">
            <a class="btn btn-default" href="<?= gam_e(gam_url("programas.php?gam_acao=editar&id=" . $programaId)) ?>"><i class="fa fa-pencil"></i> Editar programa</a>
            <?php if ($ultimaPublicada): ?>
                <a class="btn btn-primary" href="<?= gam_e(gam_url("versao.php?id=" . intval($ultimaPublicada["gav_nb_id"]))) ?>"><i class="fa fa-eye"></i> Versão em vigor</a>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($erros): ?>
        <div class="alert alert-danger">
            <strong>Não foi possível publicar:</strong>
            <ul class="gam-list-tight">
                <?php foreach ($erros as $erro): ?><li><?= gam_e($erro) ?></li><?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <div class="gam-kpis">
        <div class="gam-kpi">
            <span class="gam-kpi-label">Versões</span>
            <strong><?= count($versoes) ?></strong>
            <small>rascunhos e publicadas</small>
        </div>
        <div class="gam-kpi">
            <span class="gam-kpi-label">Versão em vigor</span>
            <strong><?= $ultimaPublicada ? "v" . intval($ultimaPublicada["gav_nb_versao"]) : "—" ?></strong>
            <small><?= $ultimaPublicada ? gam_e(gam_dt_br($ultimaPublicada["gav_dt_vigenciaInicio"])) : "nenhuma publicada" ?></small>
        </div>
        <div class="gam-kpi">
            <span class="gam-kpi-label">Rubrica</span>
            <strong><?= gam_e($programa["gpr_tx_rubrica"] ?: "—") ?></strong>
            <small>código na folha</small>
        </div>
    </div>

    <div class="gam-card">
        <div class="gam-card-head">
            <div>
                <span class="gam-kicker">Nova versão</span>
                <h3>Criar rascunho</h3>
            </div>
        </div>
        <form method="post" action="<?= gam_e(gam_url("programa.php?id=" . $programaId)) ?>" class="gam-form-inline">
            <input type="hidden" name="gam_csrf" value="<?= gam_e(gam_csrf_token()) ?>">
            <input type="hidden" name="acao_form" value="nova_versao">
            <div class="gam-field">
                <label>Rótulo</label>
                <input type="text" class="form-control" name="rotulo" placeholder="Ex.: Versão 2027" maxlength="120">
            </div>
            <div class="gam-field">
                <label>Início da vigência*</label>
                <input type="date" class="form-control" name="vigencia_inicio" value="<?= gam_e(date("Y-m-01")) ?>" required>
            </div>
            <div class="gam-field">
                <label>Fim (opcional)</label>
                <input type="date" class="form-control" name="vigencia_fim">
            </div>
            <div class="gam-field gam-field-action">
                <button class="btn btn-primary" type="submit"><i class="fa fa-plus"></i> Criar versão</button>
            </div>
        </form>
        <p class="help-block gam-help">A versão nasce como rascunho, já com a configuração da última versão de 3 blocos ou com a estrutura padrão de 3 pilares. Revise antes de publicar.</p>
    </div>

    <div class="gam-card">
        <div class="gam-card-head">
            <div>
                <span class="gam-kicker">Histórico</span>
                <h3>Versões do programa</h3>
            </div>
        </div>
        <?php if (empty($versoes)): ?>
            <div class="gam-empty">
                <i class="fa fa-layer-group"></i>
                <h4>Nenhuma versão ainda</h4>
                <p>Crie a primeira versão acima para configurar pilares, réguas e metas.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-striped gam-table">
                    <thead>
                        <tr>
                            <th>Versão</th>
                            <th>Vigência</th>
                            <th>Status</th>
                            <th>Pilares</th>
                            <th>Métricas</th>
                            <th>Réguas</th>
                            <th>Hash</th>
                            <th class="text-right">Ações</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($versoes as $v): ?>
                            <tr>
                                <td>
                                    <strong>v<?= intval($v["gav_nb_versao"]) ?></strong>
                                    <?php if (!empty($v["gav_tx_rotulo"])): ?><br><small class="gam-muted"><?= gam_e($v["gav_tx_rotulo"]) ?></small><?php endif; ?>
                                </td>
                                <td>
                                    <?= gam_e(gam_dt_br($v["gav_dt_vigenciaInicio"])) ?>
                                    <?php if (!empty($v["gav_dt_vigenciaFim"])): ?> a <?= gam_e(gam_dt_br($v["gav_dt_vigenciaFim"])) ?><?php endif; ?>
                                </td>
                                <td><span class="<?= gam_e(gam_status_class($v["gav_tx_status"])) ?>"><?= gam_e(gam_status_label($v["gav_tx_status"])) ?></span></td>
                                <td><?= intval($v["qtd_pilares"]) ?></td>
                                <td><?= intval($v["qtd_metricas"]) ?></td>
                                <td><?= intval($v["qtd_reguas"]) ?></td>
                                <td><small class="gam-mono"><?= $v["gav_tx_hashRegra"] ? gam_e(substr($v["gav_tx_hashRegra"], 0, 10)) . "…" : "—" ?></small></td>
                                <td class="text-right gam-actions">
                                    <a class="btn btn-default btn-sm" href="<?= gam_e(gam_url("versao.php?id=" . intval($v["gav_nb_id"]))) ?>">Abrir</a>
                                    <a class="btn btn-default btn-sm" href="<?= gam_e(gam_url("pilares.php?versao_id=" . intval($v["gav_nb_id"]))) ?>">Pilares</a>
                                    <a class="btn btn-default btn-sm" href="<?= gam_e(gam_url("apuracao.php?versao_id=" . intval($v["gav_nb_id"]) . (intval($programa["gpr_nb_empresa"]) > 0 ? "&empresa=" . intval($programa["gpr_nb_empresa"]) : ""))) ?>">Resultados</a>

                                    <?php if (in_array($v["gav_tx_status"], ["rascunho", "em_simulacao", "aprovada"], true)): ?>
                                        <form method="post" action="<?= gam_e(gam_url("programa.php?id=" . $programaId)) ?>" class="gam-inline" onsubmit="return confirm('Publicar esta versão? A regra ficará imutável e pronta para os cálculos oficiais.');">
                                            <input type="hidden" name="gam_csrf" value="<?= gam_e(gam_csrf_token()) ?>">
                                            <input type="hidden" name="acao_form" value="status_versao">
                                            <input type="hidden" name="versao_id" value="<?= intval($v["gav_nb_id"]) ?>">
                                            <input type="hidden" name="novo_status" value="publicada">
                                            <button class="btn btn-success btn-sm" type="submit"><i class="fa fa-check"></i> Publicar</button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php rodape(); ?>
