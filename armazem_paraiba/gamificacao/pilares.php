<?php
/**
 * Pilares, pesos, tetos e ordem da versão.
 */
require_once __DIR__ . "/bootstrap.php";
gam_verifica_permissao('/gamificacao/pilares.php');

$versaoId = intval(gam_get("versao_id", gam_post("versao_id", 0)));
if ($versaoId <= 0) {
    gam_flash("Versão inválida.", "danger");
    gam_redirect(gam_url("programas.php"));
}

$rs = query(
    "SELECT v.*, p.gpr_tx_nome, p.gpr_nb_valorMaxCentavos, p.gpr_nb_empresa
       FROM gam_programa_versao v
       JOIN gam_programa p ON p.gpr_nb_id = v.gav_nb_programa
      WHERE v.gav_nb_id = ? LIMIT 1",
    "i",
    [$versaoId]
);
$versao = $rs ? mysqli_fetch_assoc($rs) : null;
if (!$versao) {
    gam_flash("Versão não encontrada.", "danger");
    gam_redirect(gam_url("programas.php"));
}

$editavel = in_array(strval($versao["gav_tx_status"]), ["rascunho", "em_simulacao"], true);
$temApuracao = false;
$rsAp = query("SELECT COUNT(*) AS total FROM gam_apuracao WHERE gap_nb_versao = ?", "i", [$versaoId]);
if ($rsAp && ($rowAp = mysqli_fetch_assoc($rsAp))) {
    $temApuracao = intval($rowAp["total"]) > 0;
}
if ($temApuracao) {
    $editavel = false;
}

$erros = [];
$modo = "lista";
$form = [
    "gpi_nb_id" => 0,
    "gpi_nb_versao" => $versaoId,
    "gpi_tx_codigo" => "",
    "gpi_tx_nome" => "",
    "gpi_tx_descricao" => "",
    "gpi_nb_pesoBp" => 0,
    "gpi_nb_tetoCentavos" => 0,
    "gpi_nb_pisoCentavos" => 0,
    "gpi_nb_pontosMax" => 100,
    "gpi_tx_obrigatorio" => "sim",
    "gpi_nb_ordem" => 10,
    "gpi_tx_status" => "ativo",
];

if (($_SERVER["REQUEST_METHOD"] ?? "") === "POST") {
    if (!gam_csrf_check()) {
        gam_flash("Sessão expirada. Tente novamente.", "danger");
        gam_redirect(gam_url("pilares.php?versao_id=" . $versaoId));
    }
    if (!$editavel) {
        gam_flash("Esta versão não pode ser editada (publicada ou com apuração).", "danger");
        gam_redirect(gam_url("pilares.php?versao_id=" . $versaoId));
    }

    $acaoForm = strval(gam_post("acao_form", ""));

    if ($acaoForm === "salvar") {
        $id = intval(gam_post("id", 0));
        if ($id <= 0) {
            gam_flash("A criação de novos pilares está indisponível no momento. Edite os pilares existentes.", "danger");
            gam_redirect(gam_url("pilares.php?versao_id=" . $versaoId));
        }
        $form = [
            "gpi_nb_id" => $id,
            "gpi_nb_versao" => $versaoId,
            "gpi_tx_codigo" => strtolower(trim(strval(gam_post("codigo", "")))),
            "gpi_tx_nome" => trim(strval(gam_post("nome", ""))),
            "gpi_tx_descricao" => trim(strval(gam_post("descricao", ""))),
            "gpi_nb_pesoBp" => gam_bp_parse(gam_post("peso", "0")),
            "gpi_nb_tetoCentavos" => gam_money_parse(gam_post("teto", "0")),
            "gpi_nb_pisoCentavos" => gam_money_parse(gam_post("piso", "0")),
            "gpi_nb_pontosMax" => intval(gam_post("pontos_max", 100)),
            "gpi_tx_obrigatorio" => strval(gam_post("obrigatorio", "nao")) === "sim" ? "sim" : "nao",
            "gpi_nb_ordem" => intval(gam_post("ordem", 10)),
            "gpi_tx_status" => strval(gam_post("status", "ativo")) === "inativo" ? "inativo" : "ativo",
        ];

        if ($form["gpi_tx_codigo"] === "" || !preg_match('/^[a-z0-9_]{2,40}$/', $form["gpi_tx_codigo"])) {
            $erros[] = "O código deve ter 2 a 40 caracteres (letras minúsculas, números e _).";
        }
        if ($form["gpi_tx_nome"] === "") {
            $erros[] = "Informe o nome do pilar.";
        }
        if ($form["gpi_nb_pesoBp"] < 0 || $form["gpi_nb_pesoBp"] > 10000) {
            $erros[] = "O peso deve estar entre 0% e 100%.";
        }
        if ($form["gpi_nb_tetoCentavos"] < 0) {
            $erros[] = "O teto não pode ser negativo.";
        }
        if ($form["gpi_nb_pisoCentavos"] < 0) {
            $erros[] = "O piso não pode ser negativo.";
        }
        if ($form["gpi_nb_pisoCentavos"] > $form["gpi_nb_tetoCentavos"]) {
            $erros[] = "O piso não pode ser maior que o teto.";
        }
        if ($form["gpi_nb_pontosMax"] < 1 || $form["gpi_nb_pontosMax"] > 100) {
            $erros[] = "A pontuação máxima deve estar entre 1 e 100 pontos.";
        }
        if ($form["gpi_nb_tetoCentavos"] > intval($versao["gpr_nb_valorMaxCentavos"])) {
            $erros[] = "O teto do pilar não pode ser maior que o teto do programa (" . gam_money($versao["gpr_nb_valorMaxCentavos"]) . ").";
        }

        $rsDup = query("SELECT gpi_nb_id FROM gam_pilar WHERE gpi_nb_versao = ? AND gpi_tx_codigo = ? AND gpi_nb_id <> ? LIMIT 1", "isi", [$versaoId, $form["gpi_tx_codigo"], $id]);
        if ($rsDup && mysqli_num_rows($rsDup) > 0) {
            $erros[] = "Já existe um pilar com este código nesta versão.";
        }

        if (empty($erros)) {
            $antes = null;
            if ($id > 0) {
                $rsAntes = query("SELECT * FROM gam_pilar WHERE gpi_nb_id = ? AND gpi_nb_versao = ? LIMIT 1", "ii", [$id, $versaoId]);
                $antes = $rsAntes ? mysqli_fetch_assoc($rsAntes) : null;
                if (!$antes) {
                    $erros[] = "Pilar não encontrado nesta versão.";
                } else {
                    query(
                        "UPDATE gam_pilar
                            SET gpi_tx_codigo = ?, gpi_tx_nome = ?, gpi_tx_descricao = ?, gpi_nb_pesoBp = ?,
                                gpi_nb_tetoCentavos = ?, gpi_nb_pisoCentavos = ?, gpi_nb_pontosMax = ?, gpi_tx_obrigatorio = ?,
                                gpi_nb_ordem = ?, gpi_tx_status = ?
                          WHERE gpi_nb_id = ? AND gpi_nb_versao = ?",
                        "sssiiiisisii",
                        [$form["gpi_tx_codigo"], $form["gpi_tx_nome"], $form["gpi_tx_descricao"], $form["gpi_nb_pesoBp"],
                         $form["gpi_nb_tetoCentavos"], $form["gpi_nb_pisoCentavos"], $form["gpi_nb_pontosMax"], $form["gpi_tx_obrigatorio"],
                         $form["gpi_nb_ordem"], $form["gpi_tx_status"], $id, $versaoId]
                    );
                    if (gam_sql_erro() !== "") {
                        $erros[] = "Falha ao atualizar o pilar: " . gam_sql_erro();
                    } else {
                        gam_evento_registrar("pilar_editado", ["antes" => $antes, "depois" => $form]);
                        gam_flash("Pilar atualizado.");
                        gam_redirect(gam_url("pilares.php?versao_id=" . $versaoId));
                    }
                }
            } else {
                query(
                    "INSERT INTO gam_pilar
                        (gpi_nb_versao, gpi_tx_codigo, gpi_tx_nome, gpi_tx_descricao, gpi_nb_pesoBp,
                         gpi_nb_tetoCentavos, gpi_nb_pisoCentavos, gpi_nb_pontosMax, gpi_tx_obrigatorio, gpi_nb_ordem, gpi_tx_status)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                    "isssiiiisis",
                    [$versaoId, $form["gpi_tx_codigo"], $form["gpi_tx_nome"], $form["gpi_tx_descricao"], $form["gpi_nb_pesoBp"],
                     $form["gpi_nb_tetoCentavos"], $form["gpi_nb_pisoCentavos"], $form["gpi_nb_pontosMax"], $form["gpi_tx_obrigatorio"],
                     $form["gpi_nb_ordem"], $form["gpi_tx_status"]]
                );
                $novoId = intval(mysqli_insert_id($conn));
                if ($novoId <= 0 || gam_sql_erro() !== "") {
                    $erros[] = "Falha ao criar o pilar: " . gam_sql_erro();
                } else {
                    $form["gpi_nb_id"] = $novoId;
                    gam_evento_registrar("pilar_criado", ["depois" => $form]);
                    gam_flash("Pilar criado.");
                    gam_redirect(gam_url("pilares.php?versao_id=" . $versaoId));
                }
            }
        }
        $modo = "form";
    }

    if ($acaoForm === "excluir") {
        $id = intval(gam_post("id", 0));
        $rsPilar = query("SELECT * FROM gam_pilar WHERE gpi_nb_id = ? AND gpi_nb_versao = ? LIMIT 1", "ii", [$id, $versaoId]);
        $pilar = $rsPilar ? mysqli_fetch_assoc($rsPilar) : null;
        if ($pilar) {
            $rsMetricas = query("SELECT gme_nb_id FROM gam_metrica WHERE gme_nb_pilar = ?", "i", [$id]);
            $idsMetricas = [];
            while ($rsMetricas && ($row = mysqli_fetch_assoc($rsMetricas))) {
                $idsMetricas[] = intval($row["gme_nb_id"]);
            }
            if ($idsMetricas) {
                $lista = implode(",", $idsMetricas);
                query("DELETE FROM gam_regua WHERE gru_nb_metrica IN ({$lista})");
                query("DELETE FROM gam_meta WHERE gmt_nb_metrica IN ({$lista})");
                query("DELETE FROM gam_metrica WHERE gme_nb_pilar = ?", "i", [$id]);
            }
            query("DELETE FROM gam_pilar WHERE gpi_nb_id = ? AND gpi_nb_versao = ?", "ii", [$id, $versaoId]);
            if (gam_sql_erro() !== "") {
                gam_flash("Falha ao excluir o pilar: " . gam_sql_erro(), "danger");
            } else {
                gam_evento_registrar("pilar_excluido", ["antes" => $pilar, "depois" => ["metricas_excluidas" => count($idsMetricas)]]);
                gam_flash("Pilar excluído" . ($idsMetricas ? " com " . count($idsMetricas) . " métrica(s)." : "."));
            }
        }
        gam_redirect(gam_url("pilares.php?versao_id=" . $versaoId));
    }
}

$idGet = intval(gam_get("id", 0));
$acaoGet = strval(gam_get("gam_acao", ""));
if ($acaoGet === "novo" && $idGet <= 0) {
    gam_flash("A criação de novos pilares está indisponível no momento. Edite os pilares existentes.", "danger");
    gam_redirect(gam_url("pilares.php?versao_id=" . $versaoId));
}
if ($modo !== "form" && ($acaoGet === "novo" || $idGet > 0)) {
    $modo = "form";
    if ($idGet > 0) {
        $rs = query("SELECT * FROM gam_pilar WHERE gpi_nb_id = ? AND gpi_nb_versao = ? LIMIT 1", "ii", [$idGet, $versaoId]);
        $row = $rs ? mysqli_fetch_assoc($rs) : null;
        if (!$row) {
            gam_flash("Pilar não encontrado nesta versão.", "danger");
            gam_redirect(gam_url("pilares.php?versao_id=" . $versaoId));
        }
        $form = array_merge($form, $row);
    }
}

$pilares = [];
$rs = query(
    "SELECT p.*,
            (SELECT COUNT(*) FROM gam_metrica m WHERE m.gme_nb_pilar = p.gpi_nb_id) AS qtd_metricas
       FROM gam_pilar p
      WHERE p.gpi_nb_versao = ?
      ORDER BY p.gpi_nb_ordem, p.gpi_nb_id",
    "i",
    [$versaoId]
);
if ($rs) $pilares = mysqli_fetch_all($rs, MYSQLI_ASSOC);

$totalPesos = 0;
$totalTeto = 0;
$totalPontos = 0;
foreach ($pilares as $p) {
    if ($p["gpi_tx_status"] === "ativo") {
        $totalPesos += intval($p["gpi_nb_pesoBp"]);
        $totalTeto += intval($p["gpi_nb_tetoCentavos"]);
        $totalPontos += intval($p["gpi_nb_pontosMax"] ?? 0);
    }
}

cabecalho("Gamificação & Bonificação");
?>
<link rel="stylesheet" href="<?= gam_e(gam_asset("gamificacao.css")) ?>">

<div class="gam-page">
    <?= gam_flash_html() ?>
    <div class="gam-page-head">
        <div>
            <a class="gam-back" href="<?= gam_e(gam_url("versao.php?id=" . $versaoId)) ?>"><i class="fa fa-arrow-left"></i> Versão <?= intval($versao["gav_nb_versao"]) ?></a>
            <h2>Pilares e pesos</h2>
            <p class="gam-muted">
                <?= gam_e($versao["gpr_tx_nome"]) ?>
                <span class="gam-dot">·</span>
                <span class="<?= gam_e(gam_status_class($versao["gav_tx_status"])) ?>"><?= gam_e(gam_status_label($versao["gav_tx_status"])) ?></span>
                <?php if (!$editavel): ?>
                    <span class="gam-dot">·</span> <strong>Somente leitura</strong>
                <?php endif; ?>
            </p>
        </div>
        <div class="gam-head-actions">
            <a class="btn btn-default" href="<?= gam_e(gam_url("reguas.php?versao_id=" . $versaoId)) ?>"><i class="fa fa-chart-bar"></i> Faixas de pontuação</a>
            <?php if ($editavel && $modo === "lista"): ?>
                <button type="button" class="btn btn-primary" onclick="alert('A criação de novos pilares está indisponível no momento. Edite os pilares existentes.');"><i class="fa fa-plus"></i> Novo pilar</button>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($erros): ?>
        <div class="alert alert-danger">
            <strong>Corrija os itens abaixo:</strong>
            <ul class="gam-list-tight">
                <?php foreach ($erros as $erro): ?><li><?= gam_e($erro) ?></li><?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <div class="gam-kpis">
        <div class="gam-kpi <?= $totalPesos !== 10000 ? "gam-kpi-warn" : "" ?>">
            <span class="gam-kpi-label">Soma dos pesos</span>
            <strong><?= gam_e(gam_bp_label($totalPesos)) ?></strong>
            <small><?= $totalPesos === 10000 ? "pronto para publicar" : "precisa fechar 100%" ?></small>
        </div>
        <div class="gam-kpi <?= $totalTeto > intval($versao["gpr_nb_valorMaxCentavos"]) ? "gam-kpi-warn" : "" ?>">
            <span class="gam-kpi-label">Soma dos tetos</span>
            <strong><?= gam_e(gam_money($totalTeto)) ?></strong>
            <small>programa: <?= gam_e(gam_money($versao["gpr_nb_valorMaxCentavos"])) ?></small>
        </div>
        <div class="gam-kpi">
            <span class="gam-kpi-label">Soma das pontuações</span>
            <strong><?= intval($totalPontos) ?></strong>
            <small>pontos máximos no ranking</small>
        </div>
        <div class="gam-kpi">
            <span class="gam-kpi-label">Pilares ativos</span>
            <strong><?= count(array_filter($pilares, fn($p) => $p["gpi_tx_status"] === "ativo")) ?></strong>
            <small>de <?= count($pilares) ?> cadastrados</small>
        </div>
        <div class="gam-kpi">
            <span class="gam-kpi-label">Teto máximo</span>
            <strong><?= gam_e(gam_money($versao["gpr_nb_valorMaxCentavos"])) ?></strong>
            <small>por colaborador/mês</small>
        </div>
    </div>

    <?php if ($modo === "form"): ?>
        <div class="gam-card">
            <div class="gam-card-head">
                <div>
                    <span class="gam-kicker"><?= $form["gpi_nb_id"] > 0 ? "Editar" : "Novo" ?></span>
                    <h3><?= $form["gpi_nb_id"] > 0 ? "Editar pilar" : "Criar pilar" ?></h3>
                </div>
            </div>
            <form method="post" action="<?= gam_e(gam_url("pilares.php?versao_id=" . $versaoId)) ?>" class="form-horizontal">
                <input type="hidden" name="gam_csrf" value="<?= gam_e(gam_csrf_token()) ?>">
                <input type="hidden" name="acao_form" value="salvar">
                <input type="hidden" name="versao_id" value="<?= $versaoId ?>">
                <input type="hidden" name="id" value="<?= intval($form["gpi_nb_id"]) ?>">

                <div class="form-group">
                    <label class="col-sm-2 control-label">Código*</label>
                    <div class="col-sm-4">
                        <input type="text" class="form-control gam-mono" name="codigo" maxlength="40" required
                               value="<?= gam_e($form["gpi_tx_codigo"]) ?>" placeholder="ex.: autonomia">
                        <p class="help-block gam-help">Letras minúsculas, números e _. Não muda depois de publicado.</p>
                    </div>
                    <label class="col-sm-2 control-label">Ordem</label>
                    <div class="col-sm-2">
                        <input type="number" class="form-control" name="ordem" min="0" step="1" value="<?= intval($form["gpi_nb_ordem"]) ?>">
                    </div>
                </div>
                <div class="form-group">
                    <label class="col-sm-2 control-label">Nome*</label>
                    <div class="col-sm-8">
                        <input type="text" class="form-control" name="nome" maxlength="120" required value="<?= gam_e($form["gpi_tx_nome"]) ?>" placeholder="Ex.: Autonomia nos registros">
                    </div>
                </div>
                <div class="form-group">
                    <label class="col-sm-2 control-label">Peso*</label>
                    <div class="col-sm-2">
                        <div class="input-group">
                            <input type="text" class="form-control" name="peso" value="<?= gam_e(number_format(intval($form["gpi_nb_pesoBp"]) / 100, 2, ",", ".")) ?>">
                            <span class="input-group-addon">%</span>
                        </div>
                    </div>
                    <label class="col-sm-1 control-label">Teto</label>
                    <div class="col-sm-2">
                        <div class="input-group">
                            <span class="input-group-addon">R$</span>
                            <input type="text" class="form-control" name="teto" value="<?= gam_e(number_format(intval($form["gpi_nb_tetoCentavos"]) / 100, 2, ",", ".")) ?>">
                        </div>
                    </div>
                    <label class="col-sm-1 control-label">Piso</label>
                    <div class="col-sm-2">
                        <div class="input-group">
                            <span class="input-group-addon">R$</span>
                            <input type="text" class="form-control" name="piso" value="<?= gam_e(number_format(intval($form["gpi_nb_pisoCentavos"]) / 100, 2, ",", ".")) ?>">
                        </div>
                    </div>
                </div>
                <div class="form-group">
                    <label class="col-sm-2 control-label">Pontos máximos*</label>
                    <div class="col-sm-2">
                        <input type="number" class="form-control" name="pontos_max" min="1" max="100" step="1" required value="<?= intval($form["gpi_nb_pontosMax"]) ?>">
                    </div>
                    <div class="col-sm-8">
                        <p class="help-block gam-help">Máximo de pontos que este pilar pode gerar no ranking. O colaborador recebe pontos proporcionais ao percentual conquistado.</p>
                    </div>
                </div>
                <div class="form-group">
                    <label class="col-sm-2 control-label">Obrigatório</label>
                    <div class="col-sm-3">
                        <select class="form-control" name="obrigatorio">
                            <option value="sim" <?= $form["gpi_tx_obrigatorio"] === "sim" ? "selected" : "" ?>>Sim — pilar obrigatório (informativo)</option>
                            <option value="nao" <?= $form["gpi_tx_obrigatorio"] === "nao" ? "selected" : "" ?>>Não — pilar opcional (informativo)</option>
                        </select>
                        <p class="help-block gam-help">No modelo de 3 blocos os pilares são independentes: falhar em um desconta apenas o pilar. Este campo é informativo e não bloqueia os demais.</p>
                    </div>
                    <label class="col-sm-2 control-label">Status</label>
                    <div class="col-sm-3">
                        <select class="form-control" name="status">
                            <option value="ativo" <?= $form["gpi_tx_status"] === "ativo" ? "selected" : "" ?>>Ativo</option>
                            <option value="inativo" <?= $form["gpi_tx_status"] === "inativo" ? "selected" : "" ?>>Inativo</option>
                        </select>
                    </div>
                </div>
                <div class="form-group">
                    <label class="col-sm-2 control-label">Descrição</label>
                    <div class="col-sm-8">
                        <textarea class="form-control" name="descricao" rows="2" maxlength="2000" placeholder="O que este pilar mede e como o colaborador pode cumpri-lo."><?= gam_e($form["gpi_tx_descricao"]) ?></textarea>
                    </div>
                </div>
                <div class="form-group">
                    <div class="col-sm-offset-2 col-sm-8">
                        <button class="btn btn-primary" type="submit"><i class="fa fa-save"></i> Salvar pilar</button>
                        <a class="btn btn-default" href="<?= gam_e(gam_url("pilares.php?versao_id=" . $versaoId)) ?>">Cancelar</a>
                    </div>
                </div>
            </form>
        </div>
    <?php endif; ?>

    <div class="gam-card">
        <div class="gam-card-head">
            <div>
                <span class="gam-kicker">Configuração</span>
                <h3>Pilares da versão</h3>
            </div>
        </div>
        <?php if (empty($pilares)): ?>
            <div class="gam-empty">
                <i class="fa fa-layer-group"></i>
                <h4>Nenhum pilar cadastrado</h4>
                <p>Esta versão está sem pilares. Crie uma nova versão para receber a estrutura padrão de 3 pilares ou cadastre um pilar manualmente.</p>
                <?php if ($editavel): ?>
                    <button type="button" class="btn btn-primary" onclick="alert('A criação de novos pilares está indisponível no momento. Edite os pilares existentes.');">Criar pilar</button>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-striped gam-table">
                    <thead>
                        <tr>
                            <th>Ordem</th>
                            <th>Código</th>
                            <th>Pilar</th>
                            <th>Peso</th>
                            <th>Teto</th>
                            <th>Piso</th>
                            <th>Pontos</th>
                            <th>Métricas</th>
                            <th>Status</th>
                            <th class="text-right">Ações</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($pilares as $p): ?>
                            <tr>
                                <td><?= intval($p["gpi_nb_ordem"]) ?></td>
                                <td><span class="gam-mono"><?= gam_e($p["gpi_tx_codigo"]) ?></span></td>
                                <td>
                                    <strong><?= gam_e($p["gpi_tx_nome"]) ?></strong>
                                </td>
                                <td><strong><?= gam_e(gam_bp_label($p["gpi_nb_pesoBp"])) ?></strong></td>
                                <td><?= gam_e(gam_money($p["gpi_nb_tetoCentavos"])) ?></td>
                                <td><?= gam_e(gam_money($p["gpi_nb_pisoCentavos"])) ?></td>
                                <td><strong><?= intval($p["gpi_nb_pontosMax"] ?? 0) ?></strong></td>
                                <td><?= intval($p["qtd_metricas"]) ?></td>
                                <td><span class="<?= gam_e(gam_status_class($p["gpi_tx_status"])) ?>"><?= gam_e(gam_status_label($p["gpi_tx_status"])) ?></span></td>
                                <td class="text-right gam-actions">
                                    <?php if ($editavel): ?>
                                        <a class="btn btn-default btn-sm" href="<?= gam_e(gam_url("pilares.php?versao_id=" . $versaoId . "&id=" . intval($p["gpi_nb_id"]))) ?>">Editar</a>
                                        <form method="post" action="<?= gam_e(gam_url("pilares.php?versao_id=" . $versaoId)) ?>" class="gam-inline" onsubmit="return confirm('Excluir este pilar e suas métricas/réguas/metas?');">
                                            <input type="hidden" name="gam_csrf" value="<?= gam_e(gam_csrf_token()) ?>">
                                            <input type="hidden" name="acao_form" value="excluir">
                                            <input type="hidden" name="versao_id" value="<?= $versaoId ?>">
                                            <input type="hidden" name="id" value="<?= intval($p["gpi_nb_id"]) ?>">
                                            <button class="btn btn-default btn-sm" type="submit">Excluir</button>
                                        </form>
                                    <?php else: ?>
                                        <span class="gam-muted gam-small">Somente leitura</span>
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
