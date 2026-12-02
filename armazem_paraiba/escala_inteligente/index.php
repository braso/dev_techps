<?php
/**
 * Escala Inteligente — visão geral dos cenários.
 *
 * Módulo de apoio à decisão para operações de diversos segmentos. Não altera
 * escalas, ponto ou folha: apenas calcula e guarda cenários/propostas.
 */

include __DIR__ . "/../conecta.php";
include __DIR__ . "/../check_permission.php";
include __DIR__ . "/schema.php";
include __DIR__ . "/lib/helpers.php";
include __DIR__ . "/lib/glossary.php";

verificaPermissao('/escala_inteligente/index.php');
esci_ensure_schema();

$base = $CONTEX["path"] . "/escala_inteligente";
$empresas = esci_empresas();

if (($_SERVER["REQUEST_METHOD"] ?? "") === "POST") {
    $acao = strval($_POST["esci_acao"] ?? "");

    if ($acao === "criar" || $acao === "criar_exemplo") {
        $nome = trim(strval($_POST["nome"] ?? ""));
        $empresaId = intval($_POST["empresa_id"] ?? 0);
        $inicio = trim(strval($_POST["data_inicio"] ?? ""));
        $fim = trim(strval($_POST["data_fim"] ?? ""));
        $baseJornada = strval($_POST["base_jornada"] ?? "42");
        if (!in_array($baseJornada, ["40", "42", "44"], true)) {
            $baseJornada = "42";
        }
        $jornada = floatval($baseJornada);
        $absenteismo = floatval($_POST["absenteismo"] ?? 10);
        $possuiCct = !empty($_POST["possui_cct"]) ? 1 : 0;
        $cctResumo = trim(strval($_POST["cct_resumo"] ?? ""));
        $base8h24 = strval($_POST["base8h24"] ?? "nenhuma");
        $observacoes = trim(strval($_POST["observacoes"] ?? ""));

        if ($acao === "criar_exemplo") {
            $nome = $nome !== "" ? $nome : "Exemplo 24h";
            $inicio = $inicio !== "" ? $inicio : "2026-12-16";
            $fim = $fim !== "" ? $fim : "2027-01-15";
            $empresaId = $empresaId > 0 ? $empresaId : intval($empresas[0]["empr_nb_id"] ?? 0);
        }

        if ($nome === "" || $empresaId <= 0 || $inicio === "" || $fim === "") {
            esci_flash("Informe nome, empresa e período do cenário.", "danger");
            esci_redirect($base . "/index.php");
        }
        if (strtotime($fim) < strtotime($inicio)) {
            esci_flash("A data final não pode ser anterior à data inicial.", "danger");
            esci_redirect($base . "/index.php");
        }
        if ($baseJornada === "44" && $inicio >= "2026-12-16") {
            esci_flash("A base de 44h é legada e só pode ser usada até 15/12/2026. Escolha 42h ou 40h.", "danger");
            esci_redirect($base . "/index.php");
        }
        if ($baseJornada === "42" && $inicio >= "2027-12-16") {
            esci_flash("A base de 42h não é permitida a partir de 16/12/2027. Escolha 40h.", "danger");
            esci_redirect($base . "/index.php");
        }
        if (!in_array($base8h24, ["nenhuma", "cct", "stf"], true)) {
            $base8h24 = "nenhuma";
        }
        if ($base8h24 === "cct" && !$possuiCct) {
            esci_flash("Para usar CCT/acordo coletivo como base do 8h24, marque também 'Possui CCT ativa'.", "danger");
            esci_redirect($base . "/index.php");
        }

        $id = esci_criar_cenario([
            "empresa_id" => $empresaId,
            "nome" => $nome,
            "data_inicio" => $inicio,
            "data_fim" => $fim,
            "jornada" => $jornada,
            "base_jornada" => $baseJornada,
            "absenteismo" => $absenteismo,
            "possui_cct" => $possuiCct,
            "cct_resumo" => $cctResumo,
            "base8h24" => $base8h24,
            "observacoes" => $observacoes,
        ], $acao === "criar_exemplo");

        if ($id <= 0) {
            esci_flash("Não foi possível criar o cenário.", "danger");
            esci_redirect($base . "/index.php");
        }
        esci_flash("Cenário criado. Ajuste a operação, as funções e a demanda.", "success");
        esci_redirect($base . "/cenario.php?id=" . $id . "&tab=operacao");
    }

    if ($acao === "excluir") {
        $id = intval($_POST["id"] ?? 0);
        esci_excluir_cenario($id);
        esci_flash("Cenário excluído.", "success");
        esci_redirect($base . "/index.php");
    }
}

$flash = esci_take_flash();

$cenarios = [];
$rs = query(
    "SELECT c.*, e.empr_tx_nome
       FROM esci_cenario c
       LEFT JOIN empresa e ON e.empr_nb_id = c.esci_nb_empresa
      ORDER BY c.esci_nb_id DESC"
);
while ($rs && ($r = mysqli_fetch_assoc($rs))) {
    $r["proposta"] = esci_latest_proposta(intval($r["esci_nb_id"]));
    $r["qtd_funcoes"] = count(esci_funcoes(intval($r["esci_nb_id"])));
    $cenarios[] = $r;
}

cabecalho("Escala Inteligente");
?>
<link rel="stylesheet" href="<?= esci_e(esci_asset("escala.css")) ?>">
<script src="<?= esci_e(esci_asset("escala.js")) ?>"></script>

<div class="esci-page">

    <?php if ($flash): ?>
        <div class="alert alert-<?= esci_e($flash["tipo"] === "danger" ? "danger" : "success") ?> esci-flash">
            <?= esci_e($flash["mensagem"]) ?>
        </div>
    <?php endif; ?>

    <div class="esci-hero">
        <div class="esci-hero-copy">
            <span class="esci-kicker"><i class="fa fa-building-o"></i> Dimensionamento de equipes para diversos segmentos</span>
            <h2>Quantas pessoas o seu negócio precisa?</h2>
            <p>
                Informe o horário de funcionamento, a demanda por horário e os padrões que a empresa aceita.
                O módulo calcula a cobertura, o headcount, o custo estimado e os pontos de atenção da escala mais adequada.
            </p>
            <div class="esci-hero-points">
                <span><i class="fa fa-clock-o"></i> 5x2, 12x36 e mistos</span>
                <span><i class="fa fa-users"></i> Atendimento, operação, apoio e gestão</span>
                <span><i class="fa fa-shield"></i> Alertas da EC 141/2026</span>
                <span><i class="fa fa-question-circle"></i> Legendas em cada campo</span>
            </div>
        </div>
        <div class="esci-hero-actions">
            <form method="post" action="<?= esci_e($base . "/index.php") ?>">
                <input type="hidden" name="esci_acao" value="criar_exemplo">
                <input type="hidden" name="base_jornada" value="42">
                <input type="hidden" name="base8h24" value="cct">
                <input type="hidden" name="possui_cct" value="1">
                <input type="hidden" name="cct_resumo" value="Exemplo ilustrativo">
                <button type="submit" class="btn btn-success btn-lg">
                    <i class="fa fa-magic"></i> Criar exemplo 24h
                </button>
            </form>
            <a href="#novo-cenario" class="btn btn-default btn-lg">
                <i class="fa fa-plus"></i> Novo cenário
            </a>
            <a href="<?= esci_e($base . "/demo.php") ?>" target="_blank" rel="noopener" class="btn btn-default btn-lg">
                <i class="fa fa-external-link"></i> Abrir demo público
            </a>
            <small>O exemplo usa base 42h e acordo ilustrativo para 8h24. Edite as funções e a operação conforme o seu segmento.</small>
        </div>
    </div>

    <?= esci_render_glossary() ?>

    <div class="esci-section-title">
        <div>
            <span class="esci-kicker">Meus cenários</span>
            <h3>Simulações salvas</h3>
        </div>
        <span class="esci-muted"><?= count($cenarios) ?> cenário(s)</span>
    </div>

    <?php if (empty($cenarios)): ?>
        <div class="esci-empty">
            <i class="fa fa-line-chart"></i>
            <h4>Nenhum cenário ainda</h4>
            <p>Crie um cenário novo ou use o exemplo 24h para ver o motor funcionando.</p>
            <a href="#novo-cenario" class="btn btn-primary">Criar meu primeiro cenário</a>
        </div>
    <?php else: ?>
        <div class="esci-scenario-grid">
            <?php foreach ($cenarios as $c): ?>
                <?php
                $p = $c["proposta"] ?? null;
                $status = strval($c["esci_tx_status"] ?? "rascunho");
                $statusLabel = $status === "calculado" ? "Calculado" : "Rascunho";
                $statusClass = $status === "calculado" ? "esci-badge-ok" : "esci-badge-soft";
                $baseCard = esci_base_jornada_efetiva(
                    $c["esci_tx_baseJornada"] ?? "auto",
                    $c["esci_nb_jornada"] ?? 0,
                    $c["esci_dt_inicio"]
                );
                $base8h24Card = $c["esci_dt_inicio"] >= "2026-12-16"
                    ? strval($c["esci_tx_base8h24"] ?? "nenhuma")
                    : "nenhuma";
                ?>
                <div class="esci-scenario-card">
                    <div class="esci-scenario-head">
                        <div>
                            <span class="esci-badge <?= esci_e($statusClass) ?>"><?= esci_e($statusLabel) ?></span>
                            <?php if ($p && $status !== "calculado"): ?>
                                <span class="esci-badge esci-badge-warn">Proposta desatualizada</span>
                            <?php endif; ?>
                            <h4><?= esci_e($c["esci_tx_nome"]) ?></h4>
                            <p>
                                <i class="fa fa-building-o"></i> <?= esci_e($c["empr_tx_nome"] ?? "Empresa") ?>
                                <span class="esci-dot">•</span>
                                <?= esci_e(esci_data_br($c["esci_dt_inicio"])) ?> a <?= esci_e(esci_data_br($c["esci_dt_fim"])) ?>
                            </p>
                        </div>
                        <div class="esci-scenario-actions">
                            <a class="btn btn-primary btn-sm" href="<?= esci_e($base . "/cenario.php?id=" . intval($c["esci_nb_id"])) ?>">
                                Abrir
                            </a>
                            <form method="post" action="<?= esci_e($base . "/index.php") ?>" onsubmit="return confirm('Excluir este cenário e todas as propostas dele?');">
                                <input type="hidden" name="esci_acao" value="excluir">
                                <input type="hidden" name="id" value="<?= intval($c["esci_nb_id"]) ?>">
                                <button type="submit" class="btn btn-default btn-sm" title="Excluir">
                                    <i class="fa fa-trash"></i> Excluir
                                </button>
                            </form>
                        </div>
                    </div>

                    <div class="esci-scenario-meta">
                        <span title="Funções cadastradas no cenário"><strong><?= intval($c["qtd_funcoes"]) ?></strong> funções</span>
                        <span title="<?= esci_e(esci_base_jornada_resumo($baseCard, $base8h24Card)) ?>"><strong><?= esci_e($baseCard) ?>h</strong> base semanal</span>
                    </div>

                    <?php if ($p): ?>
                        <div class="esci-scenario-metrics">
                            <div title="Pessoas na escala + reserva para faltas e férias">
                                <span>Pessoas necessárias</span>
                                <strong><?= intval($p["esci_nb_headcountTotal"]) ?></strong>
                                <small><?= intval($p["esci_nb_headcountBase"]) ?> na escala + <?= intval($p["esci_nb_headcountReserva"]) ?> reserva</small>
                            </div>
                            <div title="Percentual da necessidade atendida pela escala">
                                <span>Cobertura da demanda</span>
                                <strong><?= number_format(floatval($p["esci_nb_cobertura"]), 1, ',', '') ?>%</strong>
                                <small><?= number_format(floatval($p["esci_nb_deficitHoras"]), 1, ',', '') ?>h de déficit/semana</small>
                            </div>
                            <div title="Estimativa com encargos, noturno e domingo/feriado">
                                <span>Custo mensal estimado</span>
                                <strong>R$ <?= number_format(floatval($p["esci_nb_custoTotal"]), 0, ',', '.') ?></strong>
                                <small>estimativa com encargos</small>
                            </div>
                        </div>
                    <?php else: ?>
                        <div class="esci-scenario-nop">
                            <i class="fa fa-calculator"></i>
                            Ainda não calculado. Abra o cenário e gere a primeira proposta.
                        </div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <div class="esci-two-col" id="novo-cenario">
        <div class="esci-card">
            <div class="esci-card-title">
                <span class="esci-kicker">Novo cenário</span>
                <h3>Comece pelo básico</h3>
                <p>Depois você ajusta as funções, as faixas de demanda e os padrões de escala.</p>
            </div>
            <form method="post" action="<?= esci_e($base . "/index.php") ?>" class="esci-form">
                <input type="hidden" name="esci_acao" value="criar">
                <div class="row">
                    <div class="col-sm-8">
                        <label>Nome do cenário</label>
                        <input type="text" name="nome" class="form-control" value="Novo cenário" maxlength="160" required>
                        <small class="esci-help">Nome interno para identificar a simulação. Ex.: Unidade Centro - 24h.</small>
                    </div>
                    <div class="col-sm-4">
                        <label>Empresa/unidade</label>
                        <select name="empresa_id" class="form-control" required>
                            <?php foreach ($empresas as $e): ?>
                                <option value="<?= intval($e["empr_nb_id"]) ?>"><?= esci_e($e["empr_tx_nome"]) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <small class="esci-help">Empresa à qual o cenário pertence.</small>
                    </div>
                </div>
                <div class="row">
                    <div class="col-sm-3">
                        <label>Início</label>
                        <input type="date" name="data_inicio" class="form-control" value="2026-12-16" required>
                        <small class="esci-help">A data de início define o limite legal: 44h, 42h ou 40h.</small>
                    </div>
                    <div class="col-sm-3">
                        <label>Fim</label>
                        <input type="date" name="data_fim" class="form-control" value="2027-01-15" required>
                        <small class="esci-help">Fim do período simulado.</small>
                    </div>
                    <div class="col-sm-3">
                        <label>Jornada semanal</label>
                        <select name="base_jornada" class="form-control">
                            <option value="40">40h — 8h/dia</option>
                            <option value="42" selected>42h — 8h24/dia com acordo</option>
                            <option value="44">44h — legado até 15/12/2026</option>
                        </select>
                        <small class="esci-help">Base única do cenário. A data de início valida o limite legal.</small>
                    </div>
                    <div class="col-sm-3">
                        <label>Absenteísmo/férias (%)</label>
                        <input type="number" name="absenteismo" class="form-control" value="10" min="0" max="50" step="0.5">
                        <small class="esci-help">Faltas, férias e afastamentos estimados. Gera a reserva de pessoas.</small>
                    </div>
                </div>
                <div class="row">
                    <div class="col-sm-4">
                        <label>Acordo para 8h24</label>
                        <select name="base8h24" class="form-control">
                            <option value="nenhuma">Nenhum — usar 8h/dia</option>
                            <option value="cct">CCT/acordo coletivo</option>
                            <option value="stf">Decisão judicial (STF)</option>
                        </select>
                        <small class="esci-help">Com base 42h e este acordo ativo, os turnos 5x2 são gerados em 8h24/dia. Sem acordo, ficam em 8h/dia.</small>
                    </div>
                    <div class="col-sm-4">
                        <label>Resumo da CCT</label>
                        <input type="text" name="cct_resumo" class="form-control" placeholder="Ex.: CCT comércio 2026/2027" maxlength="255">
                        <small class="esci-help">Anotação livre para identificar a convenção usada na simulação.</small>
                    </div>
                    <div class="col-sm-4 esci-check-wrap">
                        <label class="esci-check">
                            <input type="checkbox" name="possui_cct" value="1">
                            A empresa possui CCT ativa
                        </label>
                        <small class="esci-help">Marque se a empresa tem convenção/acordo coletivo. O sistema usa isso nos alertas.</small>
                    </div>
                </div>
                <div class="row">
                    <div class="col-sm-12">
                        <label>Observações</label>
                        <textarea name="observacoes" class="form-control" rows="2" placeholder="Particularidades da operação, demanda, obras, feriados..."></textarea>
                        <small class="esci-help">Use para registrar demanda, obras, feriados, regras locais ou premissas da simulação.</small>
                    </div>
                </div>
                <button type="submit" class="btn btn-primary">
                    <i class="fa fa-arrow-right"></i> Criar cenário e continuar
                </button>
            </form>
        </div>

        <div class="esci-card esci-how">
            <div class="esci-card-title">
                <span class="esci-kicker">Como funciona</span>
                <h3>Três camadas, uma decisão</h3>
            </div>
            <ol class="esci-steps">
                <li>
                    <span>1</span>
                    <div>
                        <strong>Operação e demanda</strong>
                        <p>Horário de abertura, 24h, movimento por faixa e mínimo por função.</p>
                    </div>
                </li>
                <li>
                    <span>2</span>
                    <div>
                        <strong>Padrões de escala</strong>
                        <p>5x2, 12x36 e mistos. O motor escolhe a combinação de menor custo que cobre a demanda.</p>
                    </div>
                </li>
                <li>
                    <span>3</span>
                    <div>
                        <strong>Proposta e conformidade</strong>
                        <p>Headcount, cobertura, custo e alertas da EC 141/2026 e da CLT.</p>
                    </div>
                </li>
            </ol>
            <div class="esci-note">
                <i class="fa fa-info-circle"></i>
                Este módulo é uma <strong>sugestão de dimensionamento</strong>. Ele não publica escala nem altera o ponto.
                A validação final é do RH/jurídico, especialmente para CCT e 12x36 após 2027.
            </div>
        </div>
    </div>

</div>

<?php rodape(); ?>
