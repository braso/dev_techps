<?php
/**
 * Meu Extrato — portal do colaborador.
 *
 * Mostra o extrato do colaborador vinculado à sessão. Na visão do gestor,
 * permite selecionar um colaborador da empresa (permissão própria).
 * Lê o snapshot da apuração e não recalcula nem altera ponto/endosso.
 */
require_once __DIR__ . "/bootstrap.php";

$modoEquipe = !empty($gamExtratoEquipe);
$temPessoal = usuarioPodeAcessar('/gamificacao/meu_extrato.php');
$temEquipe = usuarioPodeAcessar('/gamificacao/extrato_equipe.php');

if ($modoEquipe) {
    if (!$temEquipe) {
        gam_verifica_permissao('/gamificacao/extrato_equipe.php');
    }
} elseif (!$temPessoal && !$temEquipe) {
    gam_verifica_permissao('/gamificacao/meu_extrato.php');
}

$podeVerEquipe = $temEquipe || $modoEquipe;
$entidadeSessao = gam_extrato_entidade_id();
$entidadeParamRaw = strval(gam_get("entidade", ""));
$mostrarTodos = $podeVerEquipe && $entidadeParamRaw === "todos";
$entidadeParam = intval($entidadeParamRaw);
$empresaSessao = intval($_SESSION["user_nb_empresa"] ?? 0);
$nivelUsuario = strval($_SESSION["user_tx_nivel"] ?? "");
$todasEmpresas = gam_is_superadmin() || preg_match('/administrador/i', $nivelUsuario) === 1;
if ($empresaSessao <= 0 && $entidadeSessao > 0 && !$todasEmpresas) {
    $entidadeSessaoDados = gam_extrato_entidade($entidadeSessao);
    $empresaSessao = intval($entidadeSessaoDados["enti_nb_empresa"] ?? 0);
}

$empresasPermitidas = $todasEmpresas ? [] : ($empresaSessao > 0 ? [$empresaSessao] : []);
$empresasDisponiveis = $podeVerEquipe ? gam_extrato_empresas($empresasPermitidas) : [];
$idsEmpresasDisponiveis = array_map(fn($e) => intval($e["empr_nb_id"]), $empresasDisponiveis);

$empresasParam = $_GET["empresas"] ?? [];
if (!is_array($empresasParam)) {
    $empresasParam = [$empresasParam];
}
$empresasParam = array_values(array_unique(array_filter(array_map('intval', $empresasParam), fn($id) => $id > 0)));
$filtrouEmpresas = gam_get("filtrar_empresas", "") === "1";
if ($filtrouEmpresas) {
    $empresasSelecionadas = array_values(array_intersect($empresasParam, $idsEmpresasDisponiveis));
} else {
    $empresasSelecionadas = $idsEmpresasDisponiveis;
}

$colaboradores = $podeVerEquipe ? gam_extrato_colaboradores($empresasSelecionadas) : [];
$entidadeId = 0;
if ($podeVerEquipe) {
    $idsPermitidos = array_map(fn($c) => intval($c["enti_nb_id"]), $colaboradores);
    if ($mostrarTodos) {
        $entidadeId = 0;
    } elseif ($entidadeParam > 0 && in_array($entidadeParam, $idsPermitidos, true)) {
        $entidadeId = $entidadeParam;
    } elseif (!$modoEquipe && $entidadeSessao > 0) {
        $entidadeId = $entidadeSessao;
    } elseif (!empty($colaboradores)) {
        $entidadeId = intval($colaboradores[0]["enti_nb_id"]);
    }
} else {
    $entidadeId = $entidadeSessao;
}

$entidade = $entidadeId > 0 ? gam_extrato_entidade($entidadeId) : null;
$apuracoes = $entidadeId > 0 ? gam_extrato_apuracoes($entidadeId) : [];
$competenciaSel = gam_competencia_parse(gam_get("competencia", ""));
$visaoEquipe = $podeVerEquipe && ($modoEquipe || $mostrarTodos || $entidadeId !== $entidadeSessao);
$tituloPagina = $mostrarTodos ? "Extratos da equipe" : ($visaoEquipe ? "Extrato do colaborador" : "Meu Extrato");
$resumos = $mostrarTodos ? gam_extrato_resumos($colaboradores) : [];
$totalGrid = 0;
$cemGrid = 0;
$previasGrid = 0;
if ($mostrarTodos) {
    $totalGrid = intval(array_sum(array_column($resumos, "total")));
    foreach ($resumos as $resumo) {
        if (intval($resumo["pilares"]) > 0 && intval($resumo["pilares100"]) === intval($resumo["pilares"])) {
            $cemGrid++;
        }
        if (in_array($resumo["status"]["label"], ["Prévia", "Pendente"], true)) {
            $previasGrid++;
        }
    }
}

$linhaSel = null;
if ($competenciaSel !== "") {
    foreach ($apuracoes as $linha) {
        if (strval($linha["gap_tx_competencia"]) === $competenciaSel) {
            $linhaSel = $linha;
            break;
        }
    }
}
if (!$linhaSel && !empty($apuracoes)) {
    $linhaSel = $apuracoes[0];
}

$detalhe = $linhaSel ? gam_extrato_detalhe($linhaSel) : [];
$pilares = is_array($detalhe["pilares"] ?? null) ? $detalhe["pilares"] : [];
$status = $linhaSel ? gam_extrato_status($linhaSel) : null;

$total = $linhaSel ? intval($linhaSel["gai_nb_valorLiquidoCentavos"]) : 0;
$bruto = $linhaSel ? intval($linhaSel["gai_nb_valorBrutoCentavos"]) : 0;
$temPontosExtrato = array_key_exists("pontosTotal", $detalhe);
$pontosExtrato = $temPontosExtrato ? intval($detalhe["pontosTotal"] ?? 0) : 0;
$pontosMaxExtrato = $temPontosExtrato ? intval($detalhe["pontosMaxTotal"] ?? 0) : 0;
$teto = intval($detalhe["tetoProgramaCentavos"] ?? ($linhaSel["gpr_nb_valorMaxCentavos"] ?? 0));
$pilares100 = 0;
foreach ($pilares as $pilar) {
    if (intval($pilar["percentualBp"] ?? 0) >= 10000) {
        $pilares100++;
    }
}

$descricoes = [
    "autonomia" => "Ajustes de ponto puníveis no mês, conforme a escada de adaptação.",
    "endosso" => "Documentos enviados pelo módulo de assinatura e ainda não assinados.",
    "disciplina_legal" => "Faltas injustificadas e advertências formais na competência.",
];

cabecalho($tituloPagina);
?>
<link rel="stylesheet" href="<?= gam_e(gam_asset("gamificacao.css")) ?>">

<div class="gam-page gam-extrato">
    <div class="gam-page-head">
        <div>
            <span class="gam-kicker"><i class="fa fa-user-circle"></i> <?= $visaoEquipe ? "Visão do gestor" : "Portal do colaborador" ?></span>
            <h2><?= gam_e($tituloPagina) ?></h2>
            <?php if ($mostrarTodos): ?>
                <p class="gam-muted">
                    <?= count($resumos) ?> colaborador(es) com apuração disponível
                    <span class="gam-dot">·</span>
                    última competência de cada um
                </p>
            <?php elseif ($entidade): ?>
                <p class="gam-muted">
                    <?= gam_e($entidade["enti_tx_nome"]) ?>
                    <span class="gam-dot">·</span>
                    matrícula <?= gam_e($entidade["enti_tx_matricula"] ?: "—") ?>
                    <?php if (!empty($entidade["enti_tx_ocupacao"])): ?>
                        <span class="gam-dot">·</span>
                        <?= gam_e($entidade["enti_tx_ocupacao"]) ?>
                    <?php endif; ?>
                    <?php if (!empty($entidade["empr_tx_nome"])): ?>
                        <span class="gam-dot">·</span>
                        <?= gam_e($entidade["empr_tx_nome"]) ?>
                    <?php endif; ?>
                </p>
            <?php endif; ?>
        </div>
        <?php if ($linhaSel || $podeVerEquipe): ?>
            <div class="gam-head-actions gam-no-print">
                <?php if ($podeVerEquipe): ?>
                    <form method="get" action="<?= gam_e(gam_url($modoEquipe ? "extrato_equipe.php" : "meu_extrato.php")) ?>" class="gam-inline">
                        <?php if ($podeVerEquipe && $todasEmpresas && !empty($empresasDisponiveis)): ?>
                            <input type="hidden" name="filtrar_empresas" value="1">
                            <?php foreach ($empresasSelecionadas as $empId): ?>
                                <input type="hidden" name="empresas[]" value="<?= intval($empId) ?>">
                            <?php endforeach; ?>
                        <?php endif; ?>
                        <label class="gam-muted gam-small" for="entidade">Colaborador</label>
                        <select name="entidade" id="entidade" class="form-control input-sm gam-extrato-select" onchange="this.form.submit()">
                            <option value="todos" <?= $mostrarTodos ? "selected" : "" ?>>Mostrar todos</option>
                            <?php if ($entidadeSessao > 0): ?>
                                <option value="<?= intval($entidadeSessao) ?>" <?= !$mostrarTodos && $entidadeId === $entidadeSessao ? "selected" : "" ?>>Meu extrato</option>
                            <?php endif; ?>
                            <?php foreach ($colaboradores as $colaborador): ?>
                                <?php if (intval($colaborador["enti_nb_id"]) === $entidadeSessao) { continue; } ?>
                                <option value="<?= intval($colaborador["enti_nb_id"]) ?>" <?= !$mostrarTodos && $entidadeId === intval($colaborador["enti_nb_id"]) ? "selected" : "" ?>>
                                    <?= gam_e($colaborador["enti_tx_nome"]) ?><?= $colaborador["enti_tx_matricula"] ? " — " . gam_e($colaborador["enti_tx_matricula"]) : "" ?><?= $todasEmpresas && !empty($colaborador["empr_tx_nome"]) ? " · " . gam_e($colaborador["empr_tx_nome"]) : "" ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <?php if ($competenciaSel !== "" && !$mostrarTodos): ?>
                            <input type="hidden" name="competencia" value="<?= gam_e($competenciaSel) ?>">
                        <?php endif; ?>
                    </form>
                <?php endif; ?>
                <?php if ($linhaSel && !$mostrarTodos): ?>
                    <form method="get" action="<?= gam_e(gam_url($modoEquipe ? "extrato_equipe.php" : "meu_extrato.php")) ?>" class="gam-inline">
                        <input type="hidden" name="entidade" value="<?= intval($entidadeId) ?>">
                        <?php if ($podeVerEquipe && $todasEmpresas && !empty($empresasDisponiveis)): ?>
                            <input type="hidden" name="filtrar_empresas" value="1">
                            <?php foreach ($empresasSelecionadas as $empId): ?>
                                <input type="hidden" name="empresas[]" value="<?= intval($empId) ?>">
                            <?php endforeach; ?>
                        <?php endif; ?>
                        <label class="gam-muted gam-small" for="competencia">Competência</label>
                        <select name="competencia" id="competencia" class="form-control input-sm" onchange="this.form.submit()">
                            <?php foreach ($apuracoes as $linha): ?>
                                <option value="<?= gam_e($linha["gap_tx_competencia"]) ?>" <?= $linhaSel && strval($linha["gap_tx_competencia"]) === strval($linhaSel["gap_tx_competencia"]) ? "selected" : "" ?>>
                                    <?= gam_e(gam_competencia_br($linha["gap_tx_competencia"])) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </form>
                    <button type="button" class="btn btn-default" onclick="window.print()"><i class="fa fa-print"></i> Imprimir</button>
                <?php elseif ($mostrarTodos): ?>
                    <button type="button" class="btn btn-default" onclick="window.print()"><i class="fa fa-print"></i> Imprimir</button>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>

    <?php if ($podeVerEquipe && $todasEmpresas && !empty($empresasDisponiveis)): ?>
        <div class="gam-card gam-extrato-filtro gam-no-print">
            <form method="get" action="<?= gam_e(gam_url($modoEquipe ? "extrato_equipe.php" : "meu_extrato.php")) ?>">
                <input type="hidden" name="filtrar_empresas" value="1">
                <input type="hidden" name="entidade" value="<?= $mostrarTodos ? "todos" : ($entidadeId > 0 ? intval($entidadeId) : "todos") ?>">
                <?php if ($competenciaSel !== "" && !$mostrarTodos): ?>
                    <input type="hidden" name="competencia" value="<?= gam_e($competenciaSel) ?>">
                <?php endif; ?>
                <div class="gam-card-head">
                    <div>
                        <span class="gam-kicker">Filtro</span>
                        <h3>Empresas</h3>
                        <p class="gam-muted gam-small">Selecione as empresas que deseja apresentar no grid.</p>
                    </div>
                    <div class="gam-head-actions">
                        <button type="button" class="btn btn-default btn-sm" onclick="document.querySelectorAll('.gam-extrato-empresas input[type=checkbox]').forEach(function(c){c.checked=true;})">Marcar todas</button>
                        <button type="button" class="btn btn-default btn-sm" onclick="document.querySelectorAll('.gam-extrato-empresas input[type=checkbox]').forEach(function(c){c.checked=false;})">Desmarcar</button>
                        <button type="submit" class="btn btn-primary btn-sm">Aplicar</button>
                    </div>
                </div>
                <div class="gam-extrato-empresas">
                    <?php foreach ($empresasDisponiveis as $empresa): ?>
                        <?php $empId = intval($empresa["empr_nb_id"]); ?>
                        <label class="gam-extrato-empresa">
                            <input type="checkbox" name="empresas[]" value="<?= $empId ?>" <?= in_array($empId, $empresasSelecionadas, true) ? "checked" : "" ?>>
                            <span><?= gam_e($empresa["empr_tx_nome"] ?: "Empresa " . $empId) ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
            </form>
        </div>
    <?php endif; ?>

    <?php if ($mostrarTodos): ?>
        <?php if (empty($resumos)): ?>
            <div class="gam-card">
                <div class="gam-empty">
                    <i class="fa fa-users"></i>
                    <h4>Nenhum colaborador com extrato disponível</h4>
                    <p>Não há apurações de programas ativos ou arquivados com versão publicada para os colaboradores das empresas selecionadas. Verifique se o programa da empresa está ativo e a versão está publicada.</p>
                </div>
            </div>
        <?php else: ?>
            <div class="gam-kpis">
                <div class="gam-kpi">
                    <span class="gam-kpi-label">Colaboradores</span>
                    <strong><?= count($resumos) ?></strong>
                    <small>com apuração disponível</small>
                </div>
                <div class="gam-kpi">
                    <span class="gam-kpi-label">Valor total</span>
                    <strong><?= gam_e(gam_money($totalGrid)) ?></strong>
                    <small>última competência de cada um</small>
                </div>
                <div class="gam-kpi">
                    <span class="gam-kpi-label">100% em todos</span>
                    <strong><?= intval($cemGrid) ?></strong>
                    <small>todos os pilares completos</small>
                </div>
                <div class="gam-kpi <?= $previasGrid > 0 ? "gam-kpi-warn" : "" ?>">
                    <span class="gam-kpi-label">Prévias / pendentes</span>
                    <strong><?= intval($previasGrid) ?></strong>
                    <small>valores a confirmar</small>
                </div>
            </div>

            <div class="gam-card">
                <div class="gam-card-head">
                    <div>
                        <span class="gam-kicker">Visão do gestor</span>
                        <h3>Colaboradores</h3>
                        <p class="gam-muted gam-small">Última competência disponível de cada colaborador. Clique em um cartão para abrir o extrato completo.</p>
                    </div>
                    <span class="gam-badge gam-badge-soft"><?= count($resumos) ?> colaborador(es)</span>
                </div>
                <div class="gam-extrato-grid">
                    <?php foreach ($resumos as $resumo): ?>
                        <?php
                        $colaborador = $resumo["colaborador"];
                        $statusResumo = $resumo["status"];
                        $pctResumo = intval($resumo["percentual"]);
                        $corResumo = $pctResumo >= 100 ? "#0f766e" : ($pctResumo > 0 ? "#d97706" : "#dc2626");
                        $paginaAbrir = $modoEquipe ? "extrato_equipe.php" : "meu_extrato.php";
                        $paramsAbrir = ["entidade" => intval($colaborador["enti_nb_id"])];
                        if ($podeVerEquipe && $todasEmpresas && !empty($empresasDisponiveis)) {
                            $paramsAbrir["filtrar_empresas"] = 1;
                            $paramsAbrir["empresas"] = $empresasSelecionadas;
                        }
                        $urlAbrir = $paginaAbrir . "?" . http_build_query($paramsAbrir);
                        ?>
                        <a class="gam-extrato-card" href="<?= gam_e(gam_url($urlAbrir)) ?>">
                            <div class="gam-extrato-card-head">
                                <strong><?= gam_e($colaborador["enti_tx_nome"]) ?></strong>
                                <span class="<?= gam_e($statusResumo["classe"]) ?>"><?= gam_e($statusResumo["label"]) ?></span>
                            </div>
                            <div class="gam-extrato-card-meta">
                                matrícula <?= gam_e($colaborador["enti_tx_matricula"] ?: "—") ?>
                                <?php if (!empty($colaborador["enti_tx_ocupacao"])): ?>
                                    <span class="gam-dot">·</span> <?= gam_e($colaborador["enti_tx_ocupacao"]) ?>
                                <?php endif; ?>
                                <?php if (!empty($colaborador["empr_tx_nome"])): ?>
                                    <span class="gam-dot">·</span> <?= gam_e($colaborador["empr_tx_nome"]) ?>
                                <?php endif; ?>
                            </div>
                            <div class="gam-extrato-card-value">
                                <?= gam_e(gam_money($resumo["total"])) ?>
                                <small>de <?= gam_e(gam_money($resumo["teto"])) ?></small>
                            </div>
                            <div class="gam-extrato-card-bar"><span style="width: <?= gam_e(number_format($pctResumo, 0, ".", "")) ?>%; background: <?= gam_e($corResumo) ?>;"></span></div>
                            <div class="gam-extrato-card-foot">
                                <span><?= intval($resumo["pilares100"]) ?> de <?= intval($resumo["pilares"]) ?> pilares em 100%</span>
                                <span><?= gam_e(gam_competencia_br($resumo["competencia"])) ?></span>
                            </div>
                            <div class="gam-extrato-card-foot">
                                <span><?= gam_e($resumo["programa"]) ?> · v<?= intval($resumo["versao"]) ?></span>
                                <span>
                                    <?php if (!empty($resumo["temPontos"])): ?>
                                        <?= intval($resumo["pontos"]) ?><?= intval($resumo["pontosMax"]) > 0 ? " de " . intval($resumo["pontosMax"]) : "" ?> pts ·
                                    <?php endif; ?>
                                    <?= $pctResumo ?>% do teto
                                </span>
                            </div>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>
    <?php elseif ($entidadeId <= 0 || !$entidade): ?>
        <?php if ($podeVerEquipe): ?>
            <div class="gam-card">
                <div class="gam-empty">
                    <i class="fa fa-users"></i>
                    <h4>Nenhum colaborador com extrato disponível</h4>
                    <p>Não há apurações de programas ativos ou arquivados com versão publicada para os colaboradores das empresas selecionadas. Verifique se o programa da empresa está ativo e a versão está publicada.</p>
                </div>
            </div>
        <?php else: ?>
            <div class="gam-card">
                <div class="gam-empty">
                    <i class="fa fa-user"></i>
                    <h4>Usuário sem vínculo com colaborador</h4>
                    <p>Este extrato é pessoal e precisa que o seu usuário esteja vinculado a um cadastro de colaborador. Procure o RH ou o administrador do sistema.</p>
                </div>
            </div>
        <?php endif; ?>
    <?php elseif (empty($apuracoes) || !$linhaSel): ?>
        <div class="gam-card">
            <div class="gam-empty">
                <i class="fa fa-chart-line"></i>
                <h4>Nenhum resultado disponível</h4>
                <p>
                    <?php if ($visaoEquipe): ?>
                        O colaborador selecionado não tem apuração disponível em um programa publicado.
                    <?php else: ?>
                        O extrato aparece depois que a competência for calculada em um programa publicado. Se você já participou de um mês, confirme com o RH se o programa está ativo e a versão está publicada.
                    <?php endif; ?>
                </p>
            </div>
        </div>
    <?php else: ?>
        <div class="gam-kpis">
            <div class="gam-kpi">
                <span class="gam-kpi-label">Valor conquistado</span>
                <strong><?= gam_e(gam_money($total)) ?></strong>
                <small>de <?= gam_e(gam_money($teto)) ?> possíveis</small>
            </div>
            <div class="gam-kpi">
                <span class="gam-kpi-label">Pontos</span>
                <?php if ($temPontosExtrato): ?>
                    <strong><?= intval($pontosExtrato) ?><?= $pontosMaxExtrato > 0 ? " / " . intval($pontosMaxExtrato) : "" ?></strong>
                    <small>pontos conquistados no mês</small>
                <?php else: ?>
                    <strong>—</strong>
                    <small>serão gerados no próximo cálculo</small>
                <?php endif; ?>
            </div>
            <div class="gam-kpi">
                <span class="gam-kpi-label">Pilares em 100%</span>
                <strong><?= intval($pilares100) ?> de <?= count($pilares) ?></strong>
                <small>critérios do mês</small>
            </div>
            <div class="gam-kpi">
                <span class="gam-kpi-label">Competência</span>
                <strong style="font-size:20px;"><?= gam_e(gam_competencia_br($linhaSel["gap_tx_competencia"])) ?></strong>
                <small>
                    <?= gam_e($linhaSel["gpr_tx_nome"]) ?> · versão <?= intval($linhaSel["gav_nb_versao"]) ?>
                    · revisão <?= intval($linhaSel["gap_nb_revisao"]) ?>
                </small>
            </div>
            <div class="gam-kpi">
                <span class="gam-kpi-label">Status</span>
                <strong style="font-size:18px;"><span class="<?= gam_e($status["classe"]) ?>"><?= gam_e($status["label"]) ?></span></strong>
                <small>snapshot auditável</small>
            </div>
        </div>

        <div class="alert alert-info gam-extrato-status-ajuda">
            <i class="fa fa-info-circle"></i>
            <?= gam_e($status["ajuda"]) ?>
            <?php if ($bruto > $total): ?>
                O valor bruto de <?= gam_e(gam_money($bruto)) ?> foi limitado ao teto do programa.
            <?php endif; ?>
        </div>

        <div class="gam-card">
            <div class="gam-card-head">
                <div>
                    <span class="gam-kicker">Como o prêmio foi calculado</span>
                    <h3>Seus pilares</h3>
                    <p class="gam-muted gam-small">
                        Cada pilar é independente. O valor do pilar é pago uma única vez; as métricas são critérios cumulativos.
                    </p>
                </div>
            </div>

            <?php if (empty($pilares)): ?>
                <div class="gam-empty">
                    <i class="fa fa-layer-group"></i>
                    <h4>Sem detalhe de pilares</h4>
                    <p>Esta apuração foi gravada sem o detalhamento por pilar.</p>
                </div>
            <?php else: ?>
                <div class="gam-extrato-pilares">
                    <?php foreach ($pilares as $pilar): ?>
                        <?php
                        $pilarStatus = gam_extrato_pilar_status(strval($pilar["status"] ?? ""));
                        $pctPilar = intval($pilar["percentualBp"] ?? 0);
                        $valorPilar = intval($pilar["valorCentavos"] ?? 0);
                        $tetoPilar = intval($pilar["tetoCentavos"] ?? 0);
                        $corPilar = $pctPilar >= 10000 ? "#0f766e" : ($pctPilar > 0 ? "#d97706" : "#dc2626");
                        $limitante = null;
                        foreach (($pilar["metricas"] ?? []) as $metrica) {
                            if ($limitante === null || intval($metrica["percentualBp"] ?? 0) < intval($limitante["percentualBp"] ?? 0)) {
                                $limitante = $metrica;
                            }
                        }
                        $proxima = null;
                        if ($limitante && in_array(strval($limitante["status"] ?? ""), ["ok", "preliminar"], true)) {
                            $proxima = gam_extrato_proxima_faixa($limitante, intval($linhaSel["gap_nb_versao"]));
                        }
                        ?>
                        <div class="gam-extrato-pilar">
                            <div class="gam-extrato-pilar-head">
                                <div>
                                    <h4><?= gam_e($pilar["nome"] ?? $pilar["codigo"] ?? "") ?></h4>
                                    <p class="gam-muted gam-small"><?= gam_e($descricoes[strval($pilar["codigo"] ?? "")] ?? "") ?></p>
                                </div>
                                <div class="gam-extrato-pilar-valor">
                                    <span class="<?= gam_e($pilarStatus["classe"]) ?>"><?= gam_e($pilarStatus["texto"]) ?></span>
                                    <strong><?= gam_e(gam_money($valorPilar)) ?></strong>
                                    <small>
                                        de <?= gam_e(gam_money($tetoPilar)) ?> · <?= gam_e(gam_bp_label($pctPilar)) ?>
                                        <?php if (array_key_exists("pontos", $pilar)): ?>
                                            · <?= intval($pilar["pontos"] ?? 0) ?><?= intval($pilar["pontosMax"] ?? 0) > 0 ? " de " . intval($pilar["pontosMax"]) : "" ?> pts
                                        <?php endif; ?>
                                    </small>
                                </div>
                            </div>

                            <div class="gam-progress">
                                <span style="width: <?= gam_e(number_format(min(100, $pctPilar / 100), 2, ".", "")) ?>%; background: <?= gam_e($corPilar) ?>;"></span>
                            </div>

                            <div class="table-responsive">
                                <table class="table table-striped gam-table gam-extrato-tabela">
                                    <thead>
                                        <tr>
                                            <th>Critério</th>
                                            <th>Seu resultado</th>
                                            <th>Faixa</th>
                                            <th>Conquista</th>
                                            <th>Status</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach (($pilar["metricas"] ?? []) as $metrica): ?>
                                            <?php
                                            $metricaStatus = gam_extrato_metrica_status(strval($metrica["status"] ?? ""));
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
                                                    <?php if (!empty($metrica["detalhe_fonte"])): ?>
                                                        <br><small class="gam-muted"><?= gam_e($metrica["detalhe_fonte"]) ?></small>
                                                    <?php endif; ?>
                                                </td>
                                                <td><?= gam_e(gam_numero($metrica["valor"] ?? 0)) ?> <small class="gam-muted"><?= gam_e($metrica["unidade"] ?? "") ?></small></td>
                                                <td><?= gam_e($faixa) ?></td>
                                                <td><?= gam_e(gam_bp_label($metrica["percentualBp"] ?? 0)) ?></td>
                                                <td><span class="<?= gam_e($metricaStatus["classe"]) ?>"><?= gam_e($metricaStatus["texto"]) ?></span></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>

                            <?php if (strval($pilar["status"] ?? "") === "preliminar"): ?>
                                <div class="alert alert-warning gam-small">
                                    <i class="fa fa-clock-o"></i>
                                    Prévia: a NC deste colaborador ainda está na versão atualizada (pré-fechamento). O valor oficial sai depois do endosso e do novo cálculo.
                                </div>
                            <?php elseif (strval($pilar["status"] ?? "") === "pendente"): ?>
                                <div class="alert alert-warning gam-small">
                                    <i class="fa fa-exclamation-triangle"></i>
                                    Pendente: falta um dado de origem. O pilar entrou como R$ 0 até a regularização.
                                </div>
                            <?php elseif (strval($pilar["status"] ?? "") === "sem_metrica"): ?>
                                <div class="alert alert-warning gam-small">
                                    <i class="fa fa-exclamation-triangle"></i>
                                    Este pilar está sem métrica configurada na versão.
                                </div>
                            <?php elseif ($proxima): ?>
                                <div class="gam-extrato-prox">
                                    <i class="fa fa-arrow-up"></i>
                                    <span><strong>Para subir este pilar:</strong> <?= gam_e($proxima["texto"]) ?></span>
                                </div>
                            <?php elseif ($pctPilar >= 10000): ?>
                                <div class="gam-extrato-ok">
                                    <i class="fa fa-check-circle"></i>
                                    Este pilar já está em 100%.
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <div class="gam-card">
            <div class="gam-card-head">
                <div>
                    <span class="gam-kicker">Histórico</span>
                    <h3>Últimos 12 meses</h3>
                </div>
            </div>
            <div class="table-responsive">
                <table class="table table-striped gam-table">
                    <thead>
                        <tr>
                            <th>Competência</th>
                            <th>Programa</th>
                            <th>Valor</th>
                            <th>Pontos</th>
                            <th>Status</th>
                            <th class="text-right gam-no-print"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($apuracoes as $linha): ?>
                            <?php
                            $statusLinha = gam_extrato_status($linha);
                            $detalheLinha = gam_extrato_detalhe($linha);
                            $temPontosLinha = array_key_exists("pontosTotal", $detalheLinha);
                            $selecionada = strval($linha["gap_tx_competencia"]) === strval($linhaSel["gap_tx_competencia"]);
                            ?>
                            <tr class="<?= $selecionada ? "gam-row-selected" : "" ?>">
                                <td>
                                    <strong><?= gam_e(gam_competencia_br($linha["gap_tx_competencia"])) ?></strong>
                                    <br><small class="gam-muted">revisão <?= intval($linha["gap_nb_revisao"]) ?></small>
                                </td>
                                <td>
                                    <?= gam_e($linha["gpr_tx_nome"]) ?>
                                    <br><small class="gam-muted">versão <?= intval($linha["gav_nb_versao"]) ?></small>
                                </td>
                                <td><strong><?= gam_e(gam_money($linha["gai_nb_valorLiquidoCentavos"])) ?></strong></td>
                                <td>
                                    <?php if ($temPontosLinha): ?>
                                        <strong><?= intval($detalheLinha["pontosTotal"] ?? 0) ?></strong>
                                    <?php else: ?>
                                        <span class="gam-muted">—</span>
                                    <?php endif; ?>
                                </td>
                                <td><span class="<?= gam_e($statusLinha["classe"]) ?>"><?= gam_e($statusLinha["label"]) ?></span></td>
                                <td class="text-right gam-no-print">
                                    <?php if (!$selecionada): ?>
                                        <?php
                                        $paginaExtrato = $modoEquipe ? "extrato_equipe.php" : "meu_extrato.php";
                                        $urlAbrir = $paginaExtrato . "?entidade=" . intval($entidadeId) . "&competencia=" . urlencode(strval($linha["gap_tx_competencia"]));
                                        ?>
                                        <a class="btn btn-default btn-sm" href="<?= gam_e(gam_url($urlAbrir)) ?>">Abrir</a>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="gam-extrato-rodape">
            <p>
                <strong>Snapshot:</strong> <span class="gam-mono"><?= gam_e(substr(strval($linhaSel["gap_tx_hashDados"]), 0, 12)) ?></span>
                <span class="gam-dot">·</span>
                <strong>Regra:</strong> <span class="gam-mono"><?= gam_e(substr(strval($linhaSel["gav_tx_hashRegra"]), 0, 12)) ?></span>
                <span class="gam-dot">·</span>
                detalhe <span class="gam-mono"><?= gam_e(substr(strval($linhaSel["gai_tx_hashDetalhe"]), 0, 12)) ?></span>
            </p>
            <p class="gam-muted gam-small">
                Este extrato é informativo. Ele não altera ponto, espelho, endosso ou pagamento.
                Em caso de divergência, procure o RH ou a gestão.
            </p>
        </div>
    <?php endif; ?>
</div>

<?php rodape(); ?>
