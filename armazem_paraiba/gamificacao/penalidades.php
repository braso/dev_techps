<?php
/**
 * Registro formal de advertências e suspensões do Pilar 3.
 *
 * O registro ativo e formal (advertência escrita ou suspensão) alimenta a
 * métrica `advertencias_formais`. A advertência verbal fica no histórico e não
 * desconta o prêmio. Cancelar mantém o histórico e remove a ocorrência da
 * contagem, sem apagar o dado.
 */
require_once __DIR__ . "/bootstrap.php";
gam_verifica_permissao('/gamificacao/penalidades.php');

$tipos = gam_penalidade_tipos();
$tiposFormais = gam_penalidade_tipos_formais();
$statusPermitidos = ["ativo", "cancelado"];
$versaoId = intval(gam_get("versao_id", gam_post("versao_id", 0)));
$urlLista = gam_url("penalidades.php" . ($versaoId > 0 ? "?versao_id=" . $versaoId : ""));
$urlNovo = gam_url("penalidades.php?gam_acao=novo" . ($versaoId > 0 ? "&versao_id=" . $versaoId : ""));

$erros = [];
$modo = "lista";
$form = [
    "gpe_nb_id" => 0,
    "gpe_nb_entidade" => 0,
    "gpe_tx_competencia" => gam_competencia_atual(),
    "gpe_tx_tipo" => "advertencia_escrita",
    "gpe_tx_descricao" => "",
    "gpe_tx_evidencia" => "",
    "gpe_tx_status" => "ativo",
];

if (!function_exists('gam_penalidade_funcionarios')) {
    /**
     * Funcionários ativos para o seletor. O funcionário do registro em edição
     * também entra, mesmo que já esteja inativo.
     */
    function gam_penalidade_funcionarios(int $incluirId = 0): array
    {
        $sql = "SELECT enti_nb_id, enti_tx_nome, enti_tx_matricula, enti_tx_ocupacao, enti_tx_status
                  FROM entidade
                 WHERE (enti_tx_status = 'ativo' OR enti_tx_status IS NULL OR enti_tx_status = '')";
        $types = "";
        $params = [];
        if ($incluirId > 0) {
            $sql .= " OR enti_nb_id = ?";
            $types = "i";
            $params[] = $incluirId;
        }
        $sql .= " ORDER BY enti_tx_nome ASC";
        $rs = $types !== "" ? query($sql, $types, $params) : query($sql);
        return $rs ? mysqli_fetch_all($rs, MYSQLI_ASSOC) : [];
    }
}

if (($_SERVER["REQUEST_METHOD"] ?? "") === "POST") {
    if (!gam_csrf_check()) {
        gam_flash("Sessão expirada. Tente novamente.", "danger");
        gam_redirect($urlLista);
    }

    $acaoForm = strval(gam_post("acao_form", ""));

    if ($acaoForm === "salvar") {
        $id = intval(gam_post("id", 0));
        $form["gpe_nb_id"] = $id;
        $form["gpe_nb_entidade"] = intval(gam_post("entidade", 0));
        $form["gpe_tx_competencia"] = gam_competencia_parse(gam_post("competencia", ""));
        $form["gpe_tx_tipo"] = strval(gam_post("tipo", ""));
        $form["gpe_tx_descricao"] = trim(strval(gam_post("descricao", "")));
        $form["gpe_tx_evidencia"] = trim(strval(gam_post("evidencia", "")));
        $form["gpe_tx_status"] = strval(gam_post("status", "ativo"));

        if ($form["gpe_nb_entidade"] <= 0) {
            $erros[] = "Selecione o funcionário.";
        } else {
            $rsEmp = query("SELECT enti_nb_id FROM entidade WHERE enti_nb_id = ? LIMIT 1", "i", [$form["gpe_nb_entidade"]]);
            if (!$rsEmp || !mysqli_fetch_assoc($rsEmp)) {
                $erros[] = "Funcionário não encontrado.";
            }
        }
        if ($form["gpe_tx_competencia"] === "") {
            $erros[] = "Informe a competência no formato MM/AAAA.";
        }
        if (!isset($tipos[$form["gpe_tx_tipo"]])) {
            $erros[] = "Selecione um tipo de advertência válido.";
        }
        if (strlen($form["gpe_tx_descricao"]) < 5) {
            $erros[] = "Descreva o motivo da advertência (mínimo de 5 caracteres).";
        }
        if (strlen($form["gpe_tx_evidencia"]) > 500) {
            $erros[] = "A evidência deve ter no máximo 500 caracteres.";
        }
        if (!in_array($form["gpe_tx_status"], $statusPermitidos, true)) {
            $form["gpe_tx_status"] = "ativo";
        }

        if (empty($erros)) {
            $antes = null;
            if ($id > 0) {
                $rsAntes = query("SELECT * FROM gam_penalidade WHERE gpe_nb_id = ? LIMIT 1", "i", [$id]);
                $antes = $rsAntes ? mysqli_fetch_assoc($rsAntes) : null;
                if (!$antes) {
                    gam_flash("Registro não encontrado.", "danger");
                    gam_redirect($urlLista);
                }
                query(
                    "UPDATE gam_penalidade
                        SET gpe_nb_entidade = ?, gpe_tx_competencia = ?, gpe_tx_tipo = ?,
                            gpe_tx_descricao = ?, gpe_tx_evidencia = ?, gpe_tx_status = ?
                      WHERE gpe_nb_id = ?",
                    "isssssi",
                    [$form["gpe_nb_entidade"], $form["gpe_tx_competencia"], $form["gpe_tx_tipo"],
                     $form["gpe_tx_descricao"], $form["gpe_tx_evidencia"], $form["gpe_tx_status"], $id]
                );
                if (gam_sql_erro() !== "") {
                    $erros[] = "Falha ao atualizar o registro: " . gam_sql_erro();
                } else {
                    gam_evento_registrar("penalidade_editada", ["antes" => $antes, "depois" => $form]);
                    gam_flash("Registro atualizado com sucesso.");
                    gam_redirect($urlLista);
                }
            } else {
                query(
                    "INSERT INTO gam_penalidade
                        (gpe_nb_entidade, gpe_tx_competencia, gpe_tx_tipo, gpe_tx_descricao,
                         gpe_tx_evidencia, gpe_nb_userCadastro, gpe_dt_dataCadastro, gpe_tx_status)
                     VALUES (?, ?, ?, ?, ?, ?, NOW(), ?)",
                    "issssis",
                    [$form["gpe_nb_entidade"], $form["gpe_tx_competencia"], $form["gpe_tx_tipo"],
                     $form["gpe_tx_descricao"], $form["gpe_tx_evidencia"], gam_usuario_id(), $form["gpe_tx_status"]]
                );
                $novoId = intval(mysqli_insert_id($conn));
                if ($novoId <= 0 || gam_sql_erro() !== "") {
                    $erros[] = "Falha ao criar o registro: " . gam_sql_erro();
                } else {
                    $form["gpe_nb_id"] = $novoId;
                    gam_evento_registrar("penalidade_criada", ["depois" => $form]);
                    gam_flash("Advertência registrada com sucesso.");
                    gam_redirect($urlLista);
                }
            }
        }

        $modo = "form";
    } elseif ($acaoForm === "status") {
        $id = intval(gam_post("id", 0));
        $novoStatus = strval(gam_post("novo_status", ""));
        if ($id > 0 && in_array($novoStatus, $statusPermitidos, true)) {
            $rsAntes = query("SELECT * FROM gam_penalidade WHERE gpe_nb_id = ? LIMIT 1", "i", [$id]);
            $antes = $rsAntes ? mysqli_fetch_assoc($rsAntes) : null;
            if ($antes) {
                query("UPDATE gam_penalidade SET gpe_tx_status = ? WHERE gpe_nb_id = ?", "si", [$novoStatus, $id]);
                if (gam_sql_erro() === "") {
                    gam_evento_registrar("penalidade_status", [
                        "antes" => [
                            "penalidade" => $id,
                            "entidade" => intval($antes["gpe_nb_entidade"]),
                            "competencia" => strval($antes["gpe_tx_competencia"]),
                            "tipo" => strval($antes["gpe_tx_tipo"]),
                            "status" => $antes["gpe_tx_status"],
                        ],
                        "depois" => ["penalidade" => $id, "status" => $novoStatus],
                    ]);
                    gam_flash($novoStatus === "ativo" ? "Registro reativado." : "Registro cancelado. O histórico foi mantido.");
                } else {
                    gam_flash("Falha ao atualizar o status: " . gam_sql_erro(), "danger");
                }
            }
        }
        gam_redirect($urlLista);
    }
}

$idGet = intval(gam_get("id", 0));
$acaoGet = strval(gam_get("gam_acao", ""));
if ($modo !== "form" && ($acaoGet === "novo" || $acaoGet === "editar" || $idGet > 0)) {
    $modo = "form";
    if ($idGet > 0) {
        $rs = query("SELECT * FROM gam_penalidade WHERE gpe_nb_id = ? LIMIT 1", "i", [$idGet]);
        $row = $rs ? mysqli_fetch_assoc($rs) : null;
        if (!$row) {
            gam_flash("Registro não encontrado.", "danger");
            gam_redirect($urlLista);
        }
        $form = array_merge($form, $row);
    } else {
        $entidadeGet = intval(gam_get("entidade", 0));
        if ($entidadeGet > 0) {
            $form["gpe_nb_entidade"] = $entidadeGet;
        }
        $competenciaGet = gam_competencia_parse(gam_get("competencia", ""));
        if ($competenciaGet !== "") {
            $form["gpe_tx_competencia"] = $competenciaGet;
        }
    }
}

$funcionarios = $modo === "form" ? gam_penalidade_funcionarios(intval($form["gpe_nb_entidade"])) : [];

$filtroCompetencia = gam_competencia_parse(gam_get("competencia", ""));
$filtroTipo = strval(gam_get("tipo", ""));
$filtroStatus = strval(gam_get("status", ""));
$busca = trim(strval(gam_get("busca", "")));
$registros = [];
$totalAtivos = 0;
$totalCompetencia = 0;

if ($modo === "lista") {
    $where = [];
    $types = "";
    $params = [];
    if ($filtroCompetencia !== "") {
        $where[] = "p.gpe_tx_competencia = ?";
        $types .= "s";
        $params[] = $filtroCompetencia;
    }
    if (isset($tipos[$filtroTipo])) {
        $where[] = "p.gpe_tx_tipo = ?";
        $types .= "s";
        $params[] = $filtroTipo;
    }
    if (in_array($filtroStatus, $statusPermitidos, true)) {
        $where[] = "p.gpe_tx_status = ?";
        $types .= "s";
        $params[] = $filtroStatus;
    }
    if ($busca !== "") {
        $where[] = "(e.enti_tx_nome LIKE ? OR e.enti_tx_matricula LIKE ?)";
        $types .= "ss";
        $params[] = "%" . $busca . "%";
        $params[] = "%" . $busca . "%";
    }

    $temTabelaUser = false;
    $rsTabelaUser = query("SHOW TABLES LIKE 'user'");
    if ($rsTabelaUser && mysqli_num_rows($rsTabelaUser) > 0) {
        $temTabelaUser = true;
    }
    $joinUser = $temTabelaUser
        ? " LEFT JOIN user u ON u.user_nb_id = p.gpe_nb_userCadastro"
        : "";
    $colunaCadastro = $temTabelaUser
        ? "COALESCE(u.user_tx_nome, u.user_tx_login, '—')"
        : "COALESCE(CONCAT('Usuário #', p.gpe_nb_userCadastro), '—')";

    $sql = "SELECT p.*, e.enti_tx_nome, e.enti_tx_matricula, e.enti_tx_ocupacao,
                   {$colunaCadastro} AS cadastrado_por
              FROM gam_penalidade p
              LEFT JOIN entidade e ON e.enti_nb_id = p.gpe_nb_entidade
              {$joinUser}";
    if ($where) {
        $sql .= " WHERE " . implode(" AND ", $where);
    }
    $sql .= " ORDER BY p.gpe_tx_competencia DESC, p.gpe_nb_id DESC LIMIT 500";
    $rs = $where ? query($sql, $types, $params) : query($sql);
    $registros = $rs ? mysqli_fetch_all($rs, MYSQLI_ASSOC) : [];

    $rsResumo = query(
        "SELECT SUM(CASE WHEN gpe_tx_status = 'ativo' THEN 1 ELSE 0 END) AS ativos,
                SUM(CASE WHEN gpe_tx_status = 'ativo' AND gpe_tx_competencia = ? THEN 1 ELSE 0 END) AS competencia
           FROM gam_penalidade",
        "s",
        [gam_competencia_atual()]
    );
    if ($rsResumo) {
        $resumo = mysqli_fetch_assoc($rsResumo);
        $totalAtivos = intval($resumo["ativos"] ?? 0);
        $totalCompetencia = intval($resumo["competencia"] ?? 0);
    }
}

cabecalho("Gamificação & Bonificação");
?>
<link rel="stylesheet" href="<?= gam_e(gam_asset("gamificacao.css")) ?>">

<div class="gam-page">
    <?= gam_flash_html() ?>
    <div class="gam-page-head">
        <div>
            <?php if ($versaoId > 0): ?>
                <a class="gam-back" href="<?= gam_e(gam_url("versao.php?id=" . $versaoId)) ?>"><i class="fa fa-arrow-left"></i> Voltar à versão</a>
            <?php else: ?>
                <a class="gam-back" href="<?= gam_e(gam_url("index.php")) ?>"><i class="fa fa-arrow-left"></i> Dashboard</a>
            <?php endif; ?>
            <h2><?= $modo === "form" ? ($form["gpe_nb_id"] > 0 ? "Editar advertência" : "Nova advertência") : "Advertências e suspensões" ?></h2>
            <p class="gam-muted">
                O Pilar 3 conta os registros <strong>ativos e formais</strong> da competência:
                advertência escrita e suspensão. A advertência verbal fica no histórico, mas não desconta o prêmio.
                Cancelar mantém o histórico e remove a ocorrência da contagem.
            </p>
        </div>
        <div class="gam-head-actions">
            <?php if ($modo === "form"): ?>
                <a class="btn btn-default" href="<?= gam_e($urlLista) ?>"><i class="fa fa-list"></i> Voltar à lista</a>
            <?php else: ?>
                <a class="btn btn-primary" href="<?= gam_e($urlNovo) ?>"><i class="fa fa-plus"></i> Nova advertência</a>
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

    <?php if ($modo === "form"): ?>
        <div class="gam-card">
            <form method="post" action="<?= gam_e($urlLista) ?>" class="form-horizontal">
                <input type="hidden" name="gam_csrf" value="<?= gam_e(gam_csrf_token()) ?>">
                <input type="hidden" name="acao_form" value="salvar">
                <input type="hidden" name="id" value="<?= intval($form["gpe_nb_id"]) ?>">
                <input type="hidden" name="versao_id" value="<?= $versaoId ?>">

                <div class="form-group">
                    <label class="col-sm-2 control-label">Funcionário*</label>
                    <div class="col-sm-8">
                        <select class="form-control" name="entidade" required>
                            <option value="">Selecione o funcionário...</option>
                            <?php foreach ($funcionarios as $funcionario): ?>
                                <?php
                                $rotulo = strval($funcionario["enti_tx_nome"]);
                                if (!empty($funcionario["enti_tx_matricula"])) {
                                    $rotulo .= " · matrícula " . $funcionario["enti_tx_matricula"];
                                }
                                if (!empty($funcionario["enti_tx_ocupacao"])) {
                                    $rotulo .= " · " . $funcionario["enti_tx_ocupacao"];
                                }
                                ?>
                                <option value="<?= intval($funcionario["enti_nb_id"]) ?>" <?= intval($form["gpe_nb_entidade"]) === intval($funcionario["enti_nb_id"]) ? "selected" : "" ?>>
                                    <?= gam_e($rotulo) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <p class="help-block gam-help">Funcionários ativos aparecem na lista. Registros antigos continuam editáveis.</p>
                    </div>
                </div>

                <div class="form-group">
                    <label class="col-sm-2 control-label">Competência*</label>
                    <div class="col-sm-3">
                        <input type="month" class="form-control" name="competencia" required
                               value="<?= gam_e($form["gpe_tx_competencia"]) ?>">
                        <p class="help-block gam-help">Mês em que a ocorrência é contabilizada no prêmio.</p>
                    </div>
                    <label class="col-sm-2 control-label">Tipo*</label>
                    <div class="col-sm-3">
                        <select class="form-control" name="tipo" required>
                            <?php foreach ($tipos as $valorTipo => $rotuloTipo): ?>
                                <option value="<?= gam_e($valorTipo) ?>" <?= $form["gpe_tx_tipo"] === $valorTipo ? "selected" : "" ?>>
                                    <?= gam_e($rotuloTipo . (in_array($valorTipo, $tiposFormais, true) ? " — conta no Pilar 3" : " — histórico (não conta)")) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <p class="help-block gam-help">Advertência escrita e suspensão contam no Pilar 3. A verbal fica registrada para histórico.</p>
                    </div>
                </div>

                <div class="form-group">
                    <label class="col-sm-2 control-label">Descrição*</label>
                    <div class="col-sm-8">
                        <textarea class="form-control" name="descricao" rows="3" maxlength="5000" required
                                  placeholder="Motivo, fato ocorrido, data e providências adotadas."><?= gam_e($form["gpe_tx_descricao"]) ?></textarea>
                    </div>
                </div>

                <div class="form-group">
                    <label class="col-sm-2 control-label">Evidência</label>
                    <div class="col-sm-8">
                        <input type="text" class="form-control" name="evidencia" maxlength="500"
                               value="<?= gam_e($form["gpe_tx_evidencia"]) ?>"
                               placeholder="Link do documento, e-mail, processo ou referência interna.">
                        <p class="help-block gam-help">Opcional. Use um link ou uma referência objetiva para auditoria.</p>
                    </div>
                </div>

                <div class="form-group">
                    <label class="col-sm-2 control-label">Status</label>
                    <div class="col-sm-3">
                        <select class="form-control" name="status">
                            <option value="ativo" <?= $form["gpe_tx_status"] === "ativo" ? "selected" : "" ?>>Ativo — conta no Pilar 3</option>
                            <option value="cancelado" <?= $form["gpe_tx_status"] === "cancelado" ? "selected" : "" ?>>Cancelado — não conta</option>
                        </select>
                    </div>
                </div>

                <div class="form-group">
                    <div class="col-sm-offset-2 col-sm-8">
                        <button type="submit" class="btn btn-primary"><i class="fa fa-save"></i> Salvar advertência</button>
                        <a class="btn btn-default" href="<?= gam_e($urlLista) ?>">Cancelar</a>
                    </div>
                </div>
            </form>
        </div>
    <?php else: ?>
        <div class="gam-kpis">
            <div class="gam-kpi">
                <span class="gam-kpi-label">Registros ativos</span>
                <strong><?= $totalAtivos ?></strong>
                <small>contam no Pilar 3</small>
            </div>
            <div class="gam-kpi">
                <span class="gam-kpi-label">Competência atual</span>
                <strong><?= $totalCompetencia ?></strong>
                <small><?= gam_e(gam_competencia_br(gam_competencia_atual())) ?></small>
            </div>
            <div class="gam-kpi">
                <span class="gam-kpi-label">Tipos de registro</span>
                <strong><?= count($tipos) ?></strong>
                <small>2 contam; verbal é histórico</small>
            </div>
        </div>

        <div class="gam-card">
            <form method="get" action="<?= gam_e(gam_url("penalidades.php")) ?>" class="gam-filter">
                <?php if ($versaoId > 0): ?>
                    <input type="hidden" name="versao_id" value="<?= $versaoId ?>">
                <?php endif; ?>
                <div class="gam-filter-field">
                    <label>Competência</label>
                    <input type="month" name="competencia" class="form-control" value="<?= gam_e($filtroCompetencia) ?>">
                </div>
                <div class="gam-filter-field">
                    <label>Tipo</label>
                    <select name="tipo" class="form-control">
                        <option value="">Todos</option>
                        <?php foreach ($tipos as $valorTipo => $rotuloTipo): ?>
                            <option value="<?= gam_e($valorTipo) ?>" <?= $filtroTipo === $valorTipo ? "selected" : "" ?>><?= gam_e($rotuloTipo) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="gam-filter-field">
                    <label>Status</label>
                    <select name="status" class="form-control">
                        <option value="">Todos</option>
                        <?php foreach ($statusPermitidos as $valorStatus): ?>
                            <option value="<?= gam_e($valorStatus) ?>" <?= $filtroStatus === $valorStatus ? "selected" : "" ?>><?= gam_e(gam_status_label($valorStatus)) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="gam-filter-field gam-filter-grow">
                    <label>Buscar</label>
                    <input type="text" name="busca" class="form-control" value="<?= gam_e($busca) ?>" placeholder="Nome ou matrícula">
                </div>
                <div class="gam-filter-actions">
                    <button class="btn btn-primary" type="submit"><i class="fa fa-search"></i> Filtrar</button>
                    <a class="btn btn-default" href="<?= gam_e($urlLista) ?>">Limpar</a>
                </div>
            </form>
        </div>

        <div class="gam-card">
            <?php if (empty($registros)): ?>
                <div class="gam-empty">
                    <i class="fa fa-gavel"></i>
                    <h4>Nenhuma advertência encontrada</h4>
                    <p>Registre a primeira ocorrência ou ajuste os filtros.</p>
                    <a class="btn btn-primary" href="<?= gam_e($urlNovo) ?>">Registrar advertência</a>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-striped gam-table">
                        <thead>
                            <tr>
                                <th>Funcionário</th>
                                <th>Competência</th>
                                <th>Tipo</th>
                                <th>Descrição</th>
                                <th>Status</th>
                                <th>Cadastro</th>
                                <th class="text-right">Ações</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($registros as $registro): ?>
                                <?php
                                $descricao = strval($registro["gpe_tx_descricao"] ?? "");
                                $descricaoCurta = function_exists("mb_strlen") && mb_strlen($descricao) > 120
                                    ? mb_substr($descricao, 0, 120) . "…"
                                    : (strlen($descricao) > 120 ? substr($descricao, 0, 120) . "…" : $descricao);
                                $evidencia = trim(strval($registro["gpe_tx_evidencia"] ?? ""));
                                $urlEditar = gam_url("penalidades.php?gam_acao=editar&id=" . intval($registro["gpe_nb_id"]) . ($versaoId > 0 ? "&versao_id=" . $versaoId : ""));
                                ?>
                                <tr>
                                    <td>
                                        <strong><?= gam_e($registro["enti_tx_nome"] ?: "Funcionário #" . intval($registro["gpe_nb_entidade"])) ?></strong>
                                        <?php if (!empty($registro["enti_tx_matricula"])): ?>
                                            <br><small class="gam-muted">Matrícula <?= gam_e($registro["enti_tx_matricula"]) ?><?= !empty($registro["enti_tx_ocupacao"]) ? " · " . gam_e($registro["enti_tx_ocupacao"]) : "" ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= gam_e(gam_competencia_br($registro["gpe_tx_competencia"])) ?></td>
                                    <td>
                                        <span class="gam-badge gam-badge-soft"><?= gam_e(gam_penalidade_label($registro["gpe_tx_tipo"])) ?></span>
                                        <?php if (!in_array($registro["gpe_tx_tipo"], $tiposFormais, true)): ?>
                                            <br><small class="gam-muted">Não conta no Pilar 3</small>
                                        <?php endif; ?>
                                    </td>
                                    <td style="max-width:340px;white-space:normal;">
                                        <?= gam_e($descricaoCurta) ?>
                                        <?php if ($evidencia !== ""): ?>
                                            <br>
                                            <?php if (preg_match('~^https?://~i', $evidencia)): ?>
                                                <a href="<?= gam_e($evidencia) ?>" target="_blank" rel="noopener"><i class="fa fa-paperclip"></i> Evidência</a>
                                            <?php else: ?>
                                                <small class="gam-muted"><i class="fa fa-paperclip"></i> <?= gam_e($evidencia) ?></small>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                    </td>
                                    <td><span class="<?= gam_e(gam_status_class($registro["gpe_tx_status"])) ?>"><?= gam_e(gam_status_label($registro["gpe_tx_status"])) ?></span></td>
                                    <td>
                                        <small><?= gam_e(gam_dt_br($registro["gpe_dt_dataCadastro"], true)) ?></small>
                                        <br><small class="gam-muted"><?= gam_e($registro["cadastrado_por"]) ?></small>
                                    </td>
                                    <td class="text-right gam-actions">
                                        <a class="btn btn-default btn-sm" href="<?= gam_e($urlEditar) ?>">Editar</a>
                                        <?php if ($registro["gpe_tx_status"] === "ativo"): ?>
                                            <form method="post" action="<?= gam_e($urlLista) ?>" class="gam-inline" onsubmit="return confirm('Cancelar este registro? Ele sai da contagem do Pilar 3, mas o histórico é mantido.');">
                                                <input type="hidden" name="gam_csrf" value="<?= gam_e(gam_csrf_token()) ?>">
                                                <input type="hidden" name="acao_form" value="status">
                                                <input type="hidden" name="id" value="<?= intval($registro["gpe_nb_id"]) ?>">
                                                <input type="hidden" name="versao_id" value="<?= $versaoId ?>">
                                                <input type="hidden" name="novo_status" value="cancelado">
                                                <button class="btn btn-danger btn-sm" type="submit">Cancelar</button>
                                            </form>
                                        <?php else: ?>
                                            <form method="post" action="<?= gam_e($urlLista) ?>" class="gam-inline">
                                                <input type="hidden" name="gam_csrf" value="<?= gam_e(gam_csrf_token()) ?>">
                                                <input type="hidden" name="acao_form" value="status">
                                                <input type="hidden" name="id" value="<?= intval($registro["gpe_nb_id"]) ?>">
                                                <input type="hidden" name="versao_id" value="<?= $versaoId ?>">
                                                <input type="hidden" name="novo_status" value="ativo">
                                                <button class="btn btn-success btn-sm" type="submit">Reativar</button>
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
