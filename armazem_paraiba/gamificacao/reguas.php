<?php
/**
 * Editor de faixas (réguas) das métricas de contagem.
 *
 * O gestor informa apenas o "Até" e o percentual. O sistema calcula o início
 * da próxima faixa (Até + 1) e a última faixa fica aberta.
 */
require_once __DIR__ . "/bootstrap.php";
gam_verifica_permissao('/gamificacao/reguas.php');

$versaoId = intval(gam_get("versao_id", gam_post("versao_id", 0)));
if ($versaoId <= 0) {
    gam_flash("Versão inválida.", "danger");
    gam_redirect(gam_url("programas.php"));
}

$rs = query(
    "SELECT v.*, p.gpr_tx_nome, p.gpr_nb_valorMaxCentavos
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
$rsAp = query("SELECT COUNT(*) AS total FROM gam_apuracao WHERE gap_nb_versao = ?", "i", [$versaoId]);
if ($rsAp && intval(mysqli_fetch_assoc($rsAp)["total"]) > 0) {
    $editavel = false;
}

$cargosContagem = ["Motorista", "Ajudante", "todos"];
$cargosBinaria = ["todos", "Motorista", "Ajudante"];

$acaoForm = strval(gam_post("acao_form", ""));
$metricaIdPost = intval(gam_post("metrica_id", 0));
$cargoPost = strval(gam_post("cargo", "Motorista"));
$etapaPost = strval(gam_post("etapa", "1"));
$metricaPost = $metricaIdPost > 0 ? gam_regra_buscar_metrica($metricaIdPost, $versaoId) : null;

if (($_SERVER["REQUEST_METHOD"] ?? "") === "POST") {
    if (!gam_csrf_check()) {
        gam_flash("Sessão expirada. Tente novamente.", "danger");
        gam_redirect(gam_url("reguas.php?versao_id=" . $versaoId));
    }
    if (!$editavel) {
        gam_flash("Esta versão não pode ser editada (publicada ou com apuração).", "danger");
        gam_redirect(gam_url("reguas.php?versao_id=" . $versaoId));
    }
    if (!$metricaPost) {
        gam_flash("Métrica inválida para esta versão.", "danger");
        gam_redirect(gam_url("reguas.php?versao_id=" . $versaoId));
    }
    if ($metricaPost["gme_tx_tipo"] === "booleano") {
        gam_flash("Métrica binária não usa faixas editáveis.", "danger");
        gam_redirect(gam_url("reguas.php?versao_id=" . $versaoId));
    }
    if (!in_array($cargoPost, $cargosContagem, true)) {
        $cargoPost = "Motorista";
    }
    [$etapaInicio, $etapaFim] = gam_etapa_intervalo($etapaPost);

    if ($acaoForm === "salvar" || $acaoForm === "exemplo") {
        if ($acaoForm === "exemplo") {
            $linhas = gam_regra_exemplo_5();
        } else {
            $ates = isset($_POST["ate"]) && is_array($_POST["ate"]) ? $_POST["ate"] : [];
            $pcts = isset($_POST["pct"]) && is_array($_POST["pct"]) ? $_POST["pct"] : [];
            $nomes = isset($_POST["nome"]) && is_array($_POST["nome"]) ? $_POST["nome"] : [];
            $cores = isset($_POST["cor"]) && is_array($_POST["cor"]) ? $_POST["cor"] : [];
            $totalLinhas = max(count($ates), count($pcts), count($nomes), count($cores));
            $linhas = [];
            for ($i = 0; $i < $totalLinhas; $i++) {
                $linhas[] = [
                    "ate" => $ates[$i] ?? "",
                    "pct" => $pcts[$i] ?? "",
                    "nome" => $nomes[$i] ?? "",
                    "cor" => $cores[$i] ?? "",
                ];
            }
        }

        $resultado = gam_regra_salvar($metricaIdPost, $cargoPost, $etapaInicio, $etapaFim, $linhas);
        gam_flash($resultado["mensagem"], $resultado["ok"] ? "success" : "danger");
        $destino = gam_url("reguas.php?versao_id=" . $versaoId . "&metrica_id=" . $metricaIdPost . "&cargo=" . urlencode($cargoPost) . "&etapa=" . urlencode($etapaPost));
        gam_redirect($destino);
    }

    if ($acaoForm === "excluir_grupo") {
        $resultado = gam_regra_excluir($metricaIdPost, $cargoPost, $etapaInicio, $etapaFim);
        gam_flash($resultado["mensagem"], $resultado["ok"] ? "success" : "danger");
        gam_redirect(gam_url("reguas.php?versao_id=" . $versaoId));
    }
}

$metricaId = intval(gam_get("metrica_id", 0));
$metrica = $metricaId > 0 ? gam_regra_buscar_metrica($metricaId, $versaoId) : null;
$modo = $metrica ? "editor" : "lista";

$cargo = strval(gam_get("cargo", $metrica && $metrica["gme_tx_tipo"] === "booleano" ? "todos" : "Motorista"));
$etapa = strval(gam_get("etapa", ""));
if ($etapa === "") {
    $etapa = ($metrica && $metrica["gme_tx_tipo"] !== "booleano" && $cargo === "Ajudante") ? "1mais" : "1";
}
[$etapaInicio, $etapaFim] = gam_etapa_intervalo($etapa);

$bandas = [];
$linhas = [];
$tetoCentavos = 0;
$gruposMesmoCargo = [];
if ($metrica) {
    if (!in_array($cargo, $metrica["gme_tx_tipo"] === "booleano" ? $cargosBinaria : $cargosContagem, true)) {
        $cargo = $metrica["gme_tx_tipo"] === "booleano" ? "todos" : "Motorista";
    }
    $tetoCentavos = intval($metrica["pilar_teto"]);
    $bandas = gam_regra_bandas($metricaId, $cargo, $etapaInicio, $etapaFim);
    if ($bandas) {
        foreach ($bandas as $b) {
            $linhas[] = [
                "ate" => $b["gru_nb_limiteSuperior"],
                "pct" => intval($b["gru_nb_percentualBp"]) / 100,
                "nome" => $b["gru_tx_nome"],
                "cor" => $b["gru_tx_cor"],
            ];
        }
    } else {
        $linhas = gam_regra_sugestao_por_metrica($metrica, $cargo, $etapaInicio);
        foreach (gam_regra_grupos($metricaId) as $g) {
            if ($g["cargo"] === $cargo) {
                $gruposMesmoCargo[] = $g;
            }
        }
    }
    if (count($linhas) > 5) {
        $linhas = array_slice($linhas, 0, 5);
    }
}

$metricas = gam_regra_metricas_editaveis($versaoId);
$porPilar = [];
foreach ($metricas as $m) {
    $chave = $m["pilar_nome"];
    if (!isset($porPilar[$chave])) {
        $porPilar[$chave] = ["ordem" => intval($m["pilar_ordem"]), "metricas" => []];
    }
    $m["grupos"] = gam_regra_grupos(intval($m["gme_nb_id"]));
    $porPilar[$chave]["metricas"][] = $m;
}
uasort($porPilar, fn($a, $b) => $a["ordem"] <=> $b["ordem"]);

cabecalho("Gamificação & Bonificação");
?>
<link rel="stylesheet" href="<?= gam_e(gam_asset("gamificacao.css")) ?>">
<script src="<?= gam_e(gam_asset("gamificacao.js")) ?>"></script>

<div class="gam-page">
    <?= gam_flash_html() ?>
    <div class="gam-page-head">
        <div>
            <a class="gam-back" href="<?= gam_e(gam_url("versao.php?id=" . $versaoId)) ?>"><i class="fa fa-arrow-left"></i> Versão <?= intval($versao["gav_nb_versao"]) ?></a>
            <h2>Faixas de pontuação</h2>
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
            <a class="btn btn-default" href="<?= gam_e(gam_url("pilares.php?versao_id=" . $versaoId)) ?>"><i class="fa fa-sliders"></i> Pilares e pesos</a>
            <a class="btn btn-default" href="<?= gam_e(gam_url("versao.php?id=" . $versaoId)) ?>">Voltar à versão</a>
        </div>
    </div>

    <?php if ($modo === "lista"): ?>
        <div class="gam-card">
            <div class="gam-card-head">
                <div>
                    <span class="gam-kicker">Como funciona</span>
                    <h3>Faixas por métrica, cargo e etapa</h3>
                </div>
            </div>
            <p class="gam-muted">
                Cada métrica de contagem tem faixas próprias. O gestor informa o <strong>“Até”</strong>
                e o <strong>percentual</strong>; o sistema calcula o início da próxima faixa
                (Até + 1). A última faixa fica aberta e representa “acima de...”.
                O máximo é <strong>5 faixas</strong>.
            </p>
            <p class="gam-muted">
                <strong>Adicionar grupo:</strong> abra a métrica, escolha o cargo e a etapa e clique
                em <strong>Carregar este grupo</strong>. Se o grupo ainda não existir, a tela mostra
                uma sugestão; clique em <strong>Salvar faixas</strong> para criá-lo.
                <strong>Excluir grupo:</strong> dentro do grupo, use <strong>Excluir este grupo</strong>.
            </p>
        </div>

        <?php if (empty($metricas)): ?>
            <div class="gam-card">
                <div class="gam-empty">
                    <i class="fa fa-chart-bar"></i>
                    <h4>Nenhuma métrica ativa</h4>
                    <p>Aplique um template na versão para criar as métricas e as faixas padrão.</p>
                    <a class="btn btn-primary" href="<?= gam_e(gam_url("versao.php?id=" . $versaoId)) ?>">Voltar à versão</a>
                </div>
            </div>
        <?php else: ?>
            <?php foreach ($porPilar as $pilarNome => $grupo): ?>
                <div class="gam-card">
                    <div class="gam-card-head">
                        <div>
                            <span class="gam-kicker">Pilar</span>
                            <h3><?= gam_e($pilarNome) ?></h3>
                        </div>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-striped gam-table">
                            <thead>
                                <tr>
                                    <th>Métrica</th>
                                    <th>Fonte / campo</th>
                                    <th>Sentido</th>
                                    <th>Grupos configurados</th>
                                    <th class="text-right">Ações</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($grupo["metricas"] as $m): ?>
                                    <?php $binaria = $m["gme_tx_tipo"] === "booleano"; ?>
                                    <tr>
                                        <td>
                                            <strong><?= gam_e($m["gme_tx_nome"]) ?></strong><br>
                                            <small class="gam-muted gam-mono"><?= gam_e($m["gme_tx_codigo"]) ?></small>
                                        </td>
                                        <td><span class="gam-mono"><?= gam_e($m["gme_tx_fonte"]) ?>::<?= gam_e($m["gme_tx_campoFonte"]) ?></span></td>
                                        <td><?= gam_e($m["gme_tx_sentido"] === "menor_melhor" ? "menor é melhor" : "maior é melhor") ?></td>
                                        <td>
                                            <?php if ($binaria): ?>
                                                <span class="gam-badge gam-badge-soft">Binária 0/1</span>
                                            <?php elseif (empty($m["grupos"])): ?>
                                                <span class="gam-badge gam-badge-warn">Sem faixas</span>
                                            <?php else: ?>
                                                <div class="gam-group-list">
                                                    <?php foreach ($m["grupos"] as $g): ?>
                                                        <?php
                                                        if ($g["etapaFim"] >= 999) {
                                                            $linkEtapa = $g["etapaInicio"] >= 3 ? "3" : "1mais";
                                                        } else {
                                                            $linkEtapa = strval($g["etapaInicio"]);
                                                        }
                                                        ?>
                                                        <a class="gam-badge gam-badge-soft gam-badge-link"
                                                           href="<?= gam_e(gam_url("reguas.php?versao_id=" . $versaoId . "&metrica_id=" . intval($m["gme_nb_id"]) . "&cargo=" . urlencode($g["cargo"]) . "&etapa=" . $linkEtapa)) ?>"
                                                           title="Editar as faixas de <?= gam_e($g["cargo"]) ?> · etapa <?= gam_e(gam_etapa_label($g["etapaInicio"], $g["etapaFim"])) ?>">
                                                            <?= gam_e($g["cargo"]) ?> · etapa <?= gam_e(gam_etapa_label($g["etapaInicio"], $g["etapaFim"])) ?> · <?= count($g["bandas"]) ?> faixa(s)
                                                            <i class="fa fa-pencil"></i>
                                                        </a>
                                                    <?php endforeach; ?>
                                                </div>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-right">
                                            <?php if ($m["gme_tx_codigo"] === "advertencias_formais"): ?>
                                                <a class="btn btn-default btn-sm" href="<?= gam_e(gam_url("penalidades.php?versao_id=" . $versaoId)) ?>">
                                                    <i class="fa fa-gavel"></i> Registrar advertências
                                                </a>
                                                <?php if (empty($m["grupos"])): ?>
                                                    <br><a class="btn btn-primary btn-sm" href="<?= gam_e(gam_url("reguas.php?versao_id=" . $versaoId . "&metrica_id=" . intval($m["gme_nb_id"]) . "&cargo=Motorista&etapa=1")) ?>">Configurar faixas</a>
                                                <?php else: ?>
                                                    <br><span class="gam-muted gam-small">Clique no grupo para editar</span>
                                                <?php endif; ?>
                                            <?php elseif ($binaria): ?>
                                                <span class="gam-muted gam-small">0 = não, 1 = sim</span>
                                            <?php elseif (empty($m["grupos"])): ?>
                                                <a class="btn btn-primary btn-sm" href="<?= gam_e(gam_url("reguas.php?versao_id=" . $versaoId . "&metrica_id=" . intval($m["gme_nb_id"]) . "&cargo=Motorista&etapa=1")) ?>">
                                                    Configurar
                                                </a>
                                            <?php else: ?>
                                                <span class="gam-muted gam-small">Clique no grupo<br>para editar</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>

    <?php else: ?>
        <?php $binaria = $metrica["gme_tx_tipo"] === "booleano"; ?>
        <div class="gam-card">
            <div class="gam-card-head">
                <div>
                    <span class="gam-kicker"><?= gam_e($metrica["pilar_nome"]) ?></span>
                    <h3><?= gam_e($metrica["gme_tx_nome"]) ?></h3>
                    <p class="gam-muted gam-small">
                        <span class="gam-mono"><?= gam_e($metrica["gme_tx_codigo"]) ?></span>
                        <span class="gam-dot">·</span>
                        <?= gam_e($metrica["gme_tx_fonte"]) ?>::<?= gam_e($metrica["gme_tx_campoFonte"]) ?>
                        <span class="gam-dot">·</span>
                        <?= gam_e($metrica["gme_tx_sentido"] === "menor_melhor" ? "menor é melhor" : "maior é melhor") ?>
                    </p>
                </div>
                <div class="gam-head-actions">
                    <?php if ($metrica["gme_tx_codigo"] === "advertencias_formais"): ?>
                        <a class="btn btn-default btn-sm" href="<?= gam_e(gam_url("penalidades.php?versao_id=" . $versaoId)) ?>">
                            <i class="fa fa-gavel"></i> Registrar advertências
                        </a>
                    <?php endif; ?>
                    <a class="btn btn-default btn-sm" href="<?= gam_e(gam_url("reguas.php?versao_id=" . $versaoId)) ?>">Trocar métrica</a>
                </div>
            </div>

            <?php if ($binaria): ?>
                <div class="alert alert-info">
                    Esta métrica é <strong>binária</strong>: 0 = não cumprido (0%) e 1 = cumprido (100%).
                    Não é necessário configurar faixas.
                </div>
            <?php else: ?>
                <div class="gam-edit-context">
                    <i class="fa fa-pencil-square-o" style="font-size:18px;color:#0f766e;"></i>
                    <div>
                        <strong>Você está editando: <?= gam_e($cargo) ?> · etapa <?= gam_e(gam_etapa_label($etapaInicio, $etapaFim)) ?></strong>
                        <?php if (empty($bandas)): ?>
                            <span class="gam-badge gam-badge-warn">Novo grupo — ainda não salvo</span>
                        <?php endif; ?>
                        <br>
                        <small>
                            <?php if (empty($bandas)): ?>
                                Este grupo ainda não existe. Ajuste as faixas abaixo e clique em <strong>Salvar faixas</strong> para criá-lo.
                            <?php else: ?>
                                Para editar outro grupo, troque o cargo/etapa e clique em <strong>Carregar este grupo</strong>. As faixas abaixo são as deste grupo.
                            <?php endif; ?>
                        </small>
                        <?php if (empty($bandas) && !empty($gruposMesmoCargo)): ?>
                            <div class="alert alert-warning gam-small" style="margin:8px 0 0;">
                                Este cargo já tem regra em:
                                <?php foreach ($gruposMesmoCargo as $g): ?>
                                    <?php
                                    if ($g["etapaFim"] >= 999) {
                                        $linkExistente = $g["etapaInicio"] >= 3 ? "3" : "1mais";
                                    } else {
                                        $linkExistente = strval($g["etapaInicio"]);
                                    }
                                    ?>
                                    <a href="<?= gam_e(gam_url("reguas.php?versao_id=" . $versaoId . "&metrica_id=" . $metricaId . "&cargo=" . urlencode($g["cargo"]) . "&etapa=" . $linkExistente)) ?>">
                                        <?= gam_e($g["cargo"]) ?> · etapa <?= gam_e(gam_etapa_label($g["etapaInicio"], $g["etapaFim"])) ?>
                                    </a>
                                <?php endforeach; ?>
                                . Para criar uma etapa separada, exclua a regra existente primeiro.
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <form method="get" action="<?= gam_e(gam_url("reguas.php")) ?>" class="gam-form-inline">
                    <input type="hidden" name="versao_id" value="<?= $versaoId ?>">
                    <input type="hidden" name="metrica_id" value="<?= $metricaId ?>">
                    <div class="gam-field">
                        <label>Cargo</label>
                        <select name="cargo" class="form-control">
                            <?php foreach ($cargosContagem as $c): ?>
                                <option value="<?= gam_e($c) ?>" <?= $cargo === $c ? "selected" : "" ?>><?= gam_e($c) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="gam-field">
                        <label>Etapa</label>
                        <select name="etapa" class="form-control">
                            <option value="1mais" <?= $etapa === "1mais" ? "selected" : "" ?>>1+ (todos os meses)</option>
                            <option value="1" <?= $etapa === "1" ? "selected" : "" ?>>1 (primeiro mês)</option>
                            <option value="2" <?= $etapa === "2" ? "selected" : "" ?>>2 (segundo mês)</option>
                            <option value="3" <?= $etapa === "3" ? "selected" : "" ?>>3+ (mês 3 em diante)</option>
                        </select>
                    </div>
                    <div class="gam-field gam-field-action">
                        <button class="btn btn-primary" type="submit"><i class="fa fa-refresh"></i> Carregar este grupo</button>
                    </div>
                </form>

                <form method="post" action="<?= gam_e(gam_url("reguas.php?versao_id=" . $versaoId)) ?>" class="gam-regra-form">
                    <input type="hidden" name="gam_csrf" value="<?= gam_e(gam_csrf_token()) ?>">
                    <input type="hidden" name="acao_form" value="salvar">
                    <input type="hidden" name="versao_id" value="<?= $versaoId ?>">
                    <input type="hidden" name="metrica_id" value="<?= $metricaId ?>">
                    <input type="hidden" name="cargo" value="<?= gam_e($cargo) ?>">
                    <input type="hidden" name="etapa" value="<?= gam_e($etapa) ?>">

                    <div class="gam-regra-head">
                        <div>
                            <strong><?= gam_e($cargo) ?> · etapa <?= gam_e(gam_etapa_label($etapaInicio, $etapaFim)) ?></strong>
                            <small>Teto do pilar: <?= gam_e(gam_money($tetoCentavos)) ?></small>
                        </div>
                        <span class="gam-muted gam-small">Máximo de 5 faixas</span>
                    </div>

                    <div class="table-responsive">
                        <table class="table gam-regra-table">
                            <thead>
                                <tr>
                                    <th>Faixa</th>
                                    <th>De</th>
                                    <th>Até</th>
                                    <th>%</th>
                                    <th>Valor no pilar</th>
                                    <th>Nome</th>
                                    <th>Cor</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody id="gam-regra-rows" data-teto="<?= $tetoCentavos ?>">
                                <?php foreach ($linhas as $i => $linha): ?>
                                    <tr class="gam-regra-row">
                                        <td class="gam-regra-num"><?= $i + 1 ?></td>
                                        <td class="gam-regra-de">—</td>
                                        <td><input type="number" name="ate[]" min="0" step="1" class="form-control input-sm" value="<?= $linha["ate"] !== null && $linha["ate"] !== "" ? intval($linha["ate"]) : "" ?>"></td>
                                        <td><input type="number" name="pct[]" min="0" max="100" step="1" class="form-control input-sm" value="<?= intval($linha["pct"]) ?>" required></td>
                                        <td><span class="gam-regra-valor">—</span></td>
                                        <td><input type="text" name="nome[]" class="form-control input-sm" value="<?= gam_e($linha["nome"]) ?>" maxlength="60"></td>
                                        <td><input type="color" name="cor[]" class="form-control input-sm gam-color" value="<?= gam_e($linha["cor"] ?: "#6b7280") ?>"></td>
                                        <td><button type="button" class="btn btn-default btn-sm gam-regra-remove">Remover</button></td>
                                    </tr>
                                <?php endforeach; ?>
                                <tr>
                                    <td colspan="8">
                                        <button type="button" class="btn btn-default btn-sm gam-regra-add"><i class="fa fa-plus"></i> Adicionar faixa</button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <p class="help-block gam-help">
                        A primeira faixa começa em 0. A próxima começa no “Até” anterior + 1.
                        Deixe o “Até” da última faixa vazio para representar “acima de...”.
                    </p>

                    <div class="gam-form-actions">
                        <button class="btn btn-primary" type="submit"><i class="fa fa-save"></i> Salvar faixas</button>
                        <a class="btn btn-default" href="<?= gam_e(gam_url("reguas.php?versao_id=" . $versaoId)) ?>">Cancelar</a>
                    </div>
                </form>

                <?php if ($editavel && !empty($bandas)): ?>
                    <form method="post" action="<?= gam_e(gam_url("reguas.php?versao_id=" . $versaoId)) ?>" class="gam-inline" onsubmit="return confirm('Excluir este grupo? Todas as faixas deste cargo/etapa serão removidas.');">
                        <input type="hidden" name="gam_csrf" value="<?= gam_e(gam_csrf_token()) ?>">
                        <input type="hidden" name="acao_form" value="excluir_grupo">
                        <input type="hidden" name="versao_id" value="<?= $versaoId ?>">
                        <input type="hidden" name="metrica_id" value="<?= $metricaId ?>">
                        <input type="hidden" name="cargo" value="<?= gam_e($cargo) ?>">
                        <input type="hidden" name="etapa" value="<?= gam_e($etapa) ?>">
                        <button class="btn btn-danger" type="submit"><i class="fa fa-trash"></i> Excluir este grupo</button>
                    </form>
                    <p class="help-block gam-help">
                        Excluir remove todas as faixas deste cargo/etapa. O grupo desaparece da lista.
                    </p>
                <?php endif; ?>

                <?php if ($editavel): ?>
                    <form method="post" action="<?= gam_e(gam_url("reguas.php?versao_id=" . $versaoId)) ?>" class="gam-inline" onsubmit="return confirm('Aplicar o exemplo de 5 faixas? As faixas atuais deste cargo/etapa serão substituídas.');">
                        <input type="hidden" name="gam_csrf" value="<?= gam_e(gam_csrf_token()) ?>">
                        <input type="hidden" name="acao_form" value="exemplo">
                        <input type="hidden" name="versao_id" value="<?= $versaoId ?>">
                        <input type="hidden" name="metrica_id" value="<?= $metricaId ?>">
                        <input type="hidden" name="cargo" value="<?= gam_e($cargo) ?>">
                        <input type="hidden" name="etapa" value="<?= gam_e($etapa) ?>">
                        <button class="btn btn-success" type="submit"><i class="fa fa-magic"></i> Aplicar exemplo de 5 faixas</button>
                    </form>
                    <p class="help-block gam-help">
                        Exemplo: 0–10 = 100%, 11–50 = 60%, 51–100 = 30%, 101–200 = 10%, 201+ = 0%.
                        Depois de aplicar, ajuste os números conforme a sua realidade.
                    </p>
                <?php endif; ?>

                <template id="gam-regra-template">
                    <tr class="gam-regra-row">
                        <td class="gam-regra-num">1</td>
                        <td class="gam-regra-de">—</td>
                        <td><input type="number" name="ate[]" min="0" step="1" class="form-control input-sm" placeholder="ex.: 10"></td>
                        <td><input type="number" name="pct[]" min="0" max="100" step="1" class="form-control input-sm" value="0" required></td>
                        <td><span class="gam-regra-valor">—</span></td>
                        <td><input type="text" name="nome[]" class="form-control input-sm" value="Faixa" maxlength="60"></td>
                        <td><input type="color" name="cor[]" class="form-control input-sm gam-color" value="#6b7280"></td>
                        <td><button type="button" class="btn btn-default btn-sm gam-regra-remove">Remover</button></td>
                    </tr>
                </template>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>

<?php rodape(); ?>
