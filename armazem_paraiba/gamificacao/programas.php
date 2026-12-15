<?php
/**
 * Programas de bonificação: lista, cadastro, edição e status.
 */
require_once __DIR__ . "/bootstrap.php";
gam_verifica_permissao('/gamificacao/programas.php');

$erros = [];
$modo = "lista";
$form = [
    "gpr_nb_id" => 0,
    "gpr_nb_empresa" => 0,
    "gpr_tx_nome" => "",
    "gpr_tx_descricao" => "",
    "gpr_tx_status" => "rascunho",
    "gpr_nb_valorMaxCentavos" => 20000,
    "gpr_tx_rubrica" => "",
    "gpr_nb_centroCusto" => 0,
];

$statusPermitidos = ["rascunho", "ativo", "arquivada"];

if (($_SERVER["REQUEST_METHOD"] ?? "") === "POST") {
    if (!gam_csrf_check()) {
        gam_flash("Sessão expirada. Tente novamente.", "danger");
        gam_redirect(gam_url("programas.php"));
    }

    $acaoForm = strval(gam_post("acao_form", ""));

    if ($acaoForm === "salvar") {
        $id = intval(gam_post("id", 0));
        $form["gpr_nb_id"] = $id;
        $form["gpr_nb_empresa"] = intval(gam_post("empresa", 0));
        $form["gpr_tx_nome"] = trim(strval(gam_post("nome", "")));
        $form["gpr_tx_descricao"] = trim(strval(gam_post("descricao", "")));
        $form["gpr_tx_status"] = strval(gam_post("status", "rascunho"));
        $form["gpr_nb_valorMaxCentavos"] = gam_money_parse(gam_post("valor_max", "200,00"));
        $form["gpr_tx_rubrica"] = trim(strval(gam_post("rubrica", "")));
        $form["gpr_nb_centroCusto"] = intval(gam_post("centro_custo", 0));

        if ($form["gpr_tx_nome"] === "") {
            $erros[] = "Informe o nome do programa.";
        }
        if ($form["gpr_nb_empresa"] < 0) {
            $erros[] = "Empresa inválida.";
        }
        if ($form["gpr_nb_valorMaxCentavos"] <= 0) {
            $erros[] = "O valor máximo deve ser maior que zero.";
        }
        if (!in_array($form["gpr_tx_status"], $statusPermitidos, true)) {
            $form["gpr_tx_status"] = "rascunho";
        }

        if (empty($erros)) {
            $antes = null;
            if ($id > 0) {
                $rsAntes = query("SELECT * FROM gam_programa WHERE gpr_nb_id = ? LIMIT 1", "i", [$id]);
                $antes = $rsAntes ? mysqli_fetch_assoc($rsAntes) : null;
                if (!$antes) {
                    gam_flash("Programa não encontrado.", "danger");
                    gam_redirect(gam_url("programas.php"));
                }
                query(
                    "UPDATE gam_programa
                        SET gpr_nb_empresa = ?, gpr_tx_nome = ?, gpr_tx_descricao = ?, gpr_tx_status = ?,
                            gpr_nb_valorMaxCentavos = ?, gpr_tx_rubrica = ?,
                            gpr_nb_centroCusto = ?, gpr_dt_dataAtualiza = NOW()
                      WHERE gpr_nb_id = ?",
                    "isssisii",
                    [$form["gpr_nb_empresa"], $form["gpr_tx_nome"], $form["gpr_tx_descricao"], $form["gpr_tx_status"],
                     $form["gpr_nb_valorMaxCentavos"], $form["gpr_tx_rubrica"],
                     $form["gpr_nb_centroCusto"], $id]
                );
                if (gam_sql_erro() !== "") {
                    $erros[] = "Falha ao atualizar o programa: " . gam_sql_erro();
                } else {
                    gam_evento_registrar("programa_editado", ["antes" => $antes, "depois" => $form]);
                    gam_flash("Programa atualizado com sucesso.");
                    gam_redirect(gam_url("programas.php"));
                }
            } else {
                query(
                    "INSERT INTO gam_programa
                        (gpr_nb_empresa, gpr_tx_nome, gpr_tx_descricao, gpr_tx_status, gpr_nb_valorMaxCentavos,
                         gpr_tx_rubrica, gpr_nb_centroCusto, gpr_nb_userCadastro, gpr_dt_dataCadastro)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())",
                    "isssisii",
                    [$form["gpr_nb_empresa"], $form["gpr_tx_nome"], $form["gpr_tx_descricao"], $form["gpr_tx_status"],
                     $form["gpr_nb_valorMaxCentavos"], $form["gpr_tx_rubrica"],
                     $form["gpr_nb_centroCusto"], gam_usuario_id()]
                );
                $novoId = intval(mysqli_insert_id($conn));
                if ($novoId <= 0 || gam_sql_erro() !== "") {
                    $erros[] = "Falha ao criar o programa: " . gam_sql_erro();
                } else {
                    $form["gpr_nb_id"] = $novoId;
                    gam_evento_registrar("programa_criado", ["depois" => $form]);
                    gam_flash("Programa criado com sucesso. Agora crie a primeira versão.");
                    gam_redirect(gam_url("programa.php?id=" . $novoId));
                }
            }
        }

        $modo = "form";
    } elseif ($acaoForm === "status") {
        $id = intval(gam_post("id", 0));
        $novoStatus = strval(gam_post("novo_status", ""));
        if ($id > 0 && in_array($novoStatus, ["ativo", "arquivada", "rascunho"], true)) {
            $rsAntes = query("SELECT * FROM gam_programa WHERE gpr_nb_id = ? LIMIT 1", "i", [$id]);
            $antes = $rsAntes ? mysqli_fetch_assoc($rsAntes) : null;
            if ($antes) {
                query("UPDATE gam_programa SET gpr_tx_status = ?, gpr_dt_dataAtualiza = NOW() WHERE gpr_nb_id = ?", "si", [$novoStatus, $id]);
                if (gam_sql_erro() === "") {
                    gam_evento_registrar("programa_status", [
                        "antes" => ["status" => $antes["gpr_tx_status"]],
                        "depois" => ["status" => $novoStatus],
                    ]);
                    gam_flash("Status do programa atualizado.");
                } else {
                    gam_flash("Falha ao atualizar o status: " . gam_sql_erro(), "danger");
                }
            }
        }
        gam_redirect(gam_url("programas.php"));
    }
}

$idGet = intval(gam_get("id", 0));
$acaoGet = strval(gam_get("gam_acao", ""));
if ($modo !== "form" && ($acaoGet === "novo" || $acaoGet === "editar" || $idGet > 0)) {
    $modo = "form";
    if ($idGet > 0) {
        $rs = query("SELECT * FROM gam_programa WHERE gpr_nb_id = ? LIMIT 1", "i", [$idGet]);
        $row = $rs ? mysqli_fetch_assoc($rs) : null;
        if (!$row) {
            gam_flash("Programa não encontrado.", "danger");
            gam_redirect(gam_url("programas.php"));
        }
        $form = array_merge($form, $row);
    }
}

$filtroEmpresa = intval(gam_get("empresa", 0));
$filtroStatus = trim(strval(gam_get("status", "")));
$busca = trim(strval(gam_get("busca", "")));
$programas = [];

if ($modo === "lista") {
    $where = [];
    $types = "";
    $params = [];
    if ($filtroEmpresa > 0) {
        $where[] = "p.gpr_nb_empresa = ?";
        $types .= "i";
        $params[] = $filtroEmpresa;
    }
    if (in_array($filtroStatus, $statusPermitidos, true)) {
        $where[] = "p.gpr_tx_status = ?";
        $types .= "s";
        $params[] = $filtroStatus;
    }
    if ($busca !== "") {
        $where[] = "p.gpr_tx_nome LIKE ?";
        $types .= "s";
        $params[] = "%" . $busca . "%";
    }
    $sql = "SELECT p.*, e.empr_tx_nome,
                   (SELECT COUNT(*) FROM gam_programa_versao v WHERE v.gav_nb_programa = p.gpr_nb_id) AS qtd_versoes,
                   (SELECT v2.gav_tx_status FROM gam_programa_versao v2 WHERE v2.gav_nb_programa = p.gpr_nb_id ORDER BY v2.gav_nb_versao DESC LIMIT 1) AS ultima_versao_status
              FROM gam_programa p
              LEFT JOIN empresa e ON e.empr_nb_id = p.gpr_nb_empresa";
    if ($where) {
        $sql .= " WHERE " . implode(" AND ", $where);
    }
    $sql .= " ORDER BY p.gpr_nb_id DESC";
    $rs = $where ? query($sql, $types, $params) : query($sql);
    $programas = $rs ? mysqli_fetch_all($rs, MYSQLI_ASSOC) : [];
}

cabecalho("Gamificação & Bonificação");
?>
<link rel="stylesheet" href="<?= gam_e(gam_asset("gamificacao.css")) ?>">

<div class="gam-page">
    <?= gam_flash_html() ?>
    <div class="gam-page-head">
        <div>
            <a class="gam-back" href="<?= gam_e(gam_url("index.php")) ?>"><i class="fa fa-arrow-left"></i> Dashboard</a>
            <h2><?= $modo === "form" ? ($form["gpr_nb_id"] > 0 ? "Editar programa" : "Novo programa") : "Programas de bonificação" ?></h2>
            <p class="gam-muted">O programa define empresa, vigência, teto e política de bloqueio. As regras ficam nas versões.</p>
        </div>
        <?php if ($modo === "lista"): ?>
            <a class="btn btn-primary" href="<?= gam_e(gam_url("programas.php?gam_acao=novo")) ?>"><i class="fa fa-plus"></i> Novo programa</a>
        <?php endif; ?>
    </div>

    <?php if ($erros): ?>
        <div class="alert alert-danger">
            <strong>Corrija os itens abaixo:</strong>
            <ul class="gam-list-tight">
                <?php foreach ($erros as $erro): ?><li><?= gam_e($erro) ?></li><?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <?php if ($modo === "form"): ?>
        <div class="gam-card">
            <form method="post" action="<?= gam_e(gam_url("programas.php")) ?>" class="form-horizontal">
                <input type="hidden" name="gam_csrf" value="<?= gam_e(gam_csrf_token()) ?>">
                <input type="hidden" name="acao_form" value="salvar">
                <input type="hidden" name="id" value="<?= intval($form["gpr_nb_id"]) ?>">

                <div class="form-group">
                    <label class="col-sm-2 control-label">Nome*</label>
                    <div class="col-sm-6">
                        <input type="text" class="form-control" name="nome" maxlength="160" required
                               value="<?= gam_e($form["gpr_tx_nome"]) ?>" placeholder="Ex.: Premiação Rodomilan 2027">
                    </div>
                </div>
                <div class="form-group">
                    <label class="col-sm-2 control-label">Empresa</label>
                    <div class="col-sm-6">
                        <select class="form-control" name="empresa">
                            <option value="0">Global (todas as empresas)</option>
                            <?php foreach (gam_empresas() as $empresa): ?>
                                <option value="<?= intval($empresa["empr_nb_id"]) ?>" <?= intval($form["gpr_nb_empresa"]) === intval($empresa["empr_nb_id"]) ? "selected" : "" ?>>
                                    <?= gam_e($empresa["empr_tx_nome"]) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <p class="help-block gam-help">Global é útil para um piloto; o ideal é um programa por empresa.</p>
                    </div>
                </div>
                <div class="form-group">
                    <label class="col-sm-2 control-label">Status</label>
                    <div class="col-sm-4">
                        <select class="form-control" name="status">
                            <?php foreach ($statusPermitidos as $status): ?>
                                <option value="<?= gam_e($status) ?>" <?= $form["gpr_tx_status"] === $status ? "selected" : "" ?>>
                                    <?= gam_e(gam_status_label($status)) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="form-group">
                    <label class="col-sm-2 control-label">Valor máximo*</label>
                    <div class="col-sm-3">
                        <div class="input-group">
                            <span class="input-group-addon">R$</span>
                            <input type="text" class="form-control" name="valor_max"
                                   value="<?= gam_e(number_format(intval($form["gpr_nb_valorMaxCentavos"]) / 100, 2, ",", ".")) ?>">
                        </div>
                        <p class="help-block gam-help">Teto por colaborador/mês. Padrão: R$ 200,00.</p>
                    </div>
                </div>
                <div class="form-group">
                    <label class="col-sm-2 control-label">Rubrica</label>
                    <div class="col-sm-3">
                        <input type="text" class="form-control" name="rubrica" maxlength="40"
                               value="<?= gam_e($form["gpr_tx_rubrica"]) ?>" placeholder="Ex.: PRM001">
                    </div>
                    <label class="col-sm-2 control-label">Centro de custo</label>
                    <div class="col-sm-3">
                        <input type="number" class="form-control" name="centro_custo" min="0" step="1"
                               value="<?= intval($form["gpr_nb_centroCusto"]) ?>">
                    </div>
                </div>
                <div class="form-group">
                    <label class="col-sm-2 control-label">Descrição</label>
                    <div class="col-sm-8">
                        <textarea class="form-control" name="descricao" rows="3" maxlength="2000"
                                  placeholder="Objetivo, abrangência e observações do programa."><?= gam_e($form["gpr_tx_descricao"]) ?></textarea>
                    </div>
                </div>
                <div class="form-group">
                    <div class="col-sm-offset-2 col-sm-8">
                        <button type="submit" class="btn btn-primary"><i class="fa fa-save"></i> Salvar programa</button>
                        <a class="btn btn-default" href="<?= gam_e(gam_url("programas.php")) ?>">Cancelar</a>
                    </div>
                </div>
            </form>
        </div>
    <?php else: ?>
        <div class="gam-card">
            <form method="get" action="<?= gam_e(gam_url("programas.php")) ?>" class="gam-filter">
                <div class="gam-filter-field">
                    <label>Empresa</label>
                    <select name="empresa" class="form-control">
                        <option value="0">Todas</option>
                        <?php foreach (gam_empresas() as $empresa): ?>
                            <option value="<?= intval($empresa["empr_nb_id"]) ?>" <?= $filtroEmpresa === intval($empresa["empr_nb_id"]) ? "selected" : "" ?>>
                                <?= gam_e($empresa["empr_tx_nome"]) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="gam-filter-field">
                    <label>Status</label>
                    <select name="status" class="form-control">
                        <option value="">Todos</option>
                        <?php foreach ($statusPermitidos as $status): ?>
                            <option value="<?= gam_e($status) ?>" <?= $filtroStatus === $status ? "selected" : "" ?>><?= gam_e(gam_status_label($status)) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="gam-filter-field gam-filter-grow">
                    <label>Buscar</label>
                    <input type="text" name="busca" class="form-control" value="<?= gam_e($busca) ?>" placeholder="Nome do programa">
                </div>
                <div class="gam-filter-actions">
                    <button class="btn btn-primary" type="submit"><i class="fa fa-search"></i> Filtrar</button>
                    <a class="btn btn-default" href="<?= gam_e(gam_url("programas.php")) ?>">Limpar</a>
                </div>
            </form>
        </div>

        <div class="gam-card">
            <?php if (empty($programas)): ?>
                <div class="gam-empty">
                    <i class="fa fa-trophy"></i>
                    <h4>Nenhum programa encontrado</h4>
                    <p>Crie o primeiro programa ou ajuste os filtros.</p>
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
                                <th class="text-right">Ações</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($programas as $p): ?>
                                <tr>
                                    <td>
                                        <strong><?= gam_e($p["gpr_tx_nome"]) ?></strong>
                                        <?php if (!empty($p["gpr_tx_rubrica"])): ?>
                                            <br><small class="gam-muted">Rubrica: <?= gam_e($p["gpr_tx_rubrica"]) ?></small>
                                        <?php endif; ?>
                                    </td>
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
                                    <td class="text-right gam-actions">
                                        <a class="btn btn-primary btn-sm" href="<?= gam_e(gam_url("programa.php?id=" . intval($p["gpr_nb_id"]))) ?>">Abrir</a>
                                        <a class="btn btn-default btn-sm" href="<?= gam_e(gam_url("programas.php?gam_acao=editar&id=" . intval($p["gpr_nb_id"]))) ?>">Editar</a>
                                        <?php if ($p["gpr_tx_status"] === "ativo"): ?>
                                            <form method="post" action="<?= gam_e(gam_url("programas.php")) ?>" class="gam-inline" onsubmit="return confirm('Arquivar este programa? As versões publicadas continuam preservadas.');">
                                                <input type="hidden" name="gam_csrf" value="<?= gam_e(gam_csrf_token()) ?>">
                                                <input type="hidden" name="acao_form" value="status">
                                                <input type="hidden" name="id" value="<?= intval($p["gpr_nb_id"]) ?>">
                                                <input type="hidden" name="novo_status" value="arquivada">
                                                <button class="btn btn-default btn-sm" type="submit">Arquivar</button>
                                            </form>
                                        <?php else: ?>
                                            <form method="post" action="<?= gam_e(gam_url("programas.php")) ?>" class="gam-inline">
                                                <input type="hidden" name="gam_csrf" value="<?= gam_e(gam_csrf_token()) ?>">
                                                <input type="hidden" name="acao_form" value="status">
                                                <input type="hidden" name="id" value="<?= intval($p["gpr_nb_id"]) ?>">
                                                <input type="hidden" name="novo_status" value="ativo">
                                                <button class="btn btn-default btn-sm" type="submit">Ativar</button>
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
    <?php endif; ?>
</div>

<?php rodape(); ?>
