<?php
/**
 * Escala Inteligente — editor do cenário e resultado.
 */

include __DIR__ . "/../conecta.php";
include __DIR__ . "/../check_permission.php";
include __DIR__ . "/schema.php";
include __DIR__ . "/lib/helpers.php";
include __DIR__ . "/lib/glossary.php";
include __DIR__ . "/lib/engine.php";
include __DIR__ . "/lib/integracao.php";
include __DIR__ . "/lib/render.php";

verificaPermissao('/escala_inteligente/index.php');
esci_ensure_schema();

$base = $CONTEX["path"] . "/escala_inteligente";
$id = intval($_GET["id"] ?? $_POST["id"] ?? 0);
$cenario = esci_cenario($id);
if (!$cenario) {
    esci_flash("Cenário não encontrado.", "danger");
    esci_redirect($base . "/index.php");
}

$tab = strval($_GET["tab"] ?? "operacao");
if (!in_array($tab, ["operacao", "funcoes", "demanda", "padroes", "resultado", "mensal"], true)) {
    $tab = "operacao";
}

$acao = strval($_POST["esci_acao"] ?? "");
if (($_SERVER["REQUEST_METHOD"] ?? "") === "POST" && $acao !== "") {
    if ($acao === "salvar_operacao") {
        $nome = trim(strval($_POST["nome"] ?? ""));
        $inicio = trim(strval($_POST["data_inicio"] ?? ""));
        $fim = trim(strval($_POST["data_fim"] ?? ""));
        $baseJornada = strval($_POST["base_jornada"] ?? "42");
        if (!in_array($baseJornada, ["40", "42", "44"], true)) {
            $baseJornada = "42";
        }
        $jornada = floatval($baseJornada);
        $absenteismo = max(0, min(80, floatval($_POST["absenteismo"] ?? 10)));
        $possuiCct = !empty($_POST["possui_cct"]) ? 1 : 0;
        $cctResumo = trim(strval($_POST["cct_resumo"] ?? ""));
        $base8h24 = strval($_POST["base8h24"] ?? "nenhuma");
        $observacoes = trim(strval($_POST["observacoes"] ?? ""));
        if (!in_array($base8h24, ["nenhuma", "cct", "stf"], true)) {
            $base8h24 = "nenhuma";
        }
        if ($base8h24 === "cct" && !$possuiCct) {
            esci_flash("Para usar CCT/acordo coletivo como base do 8h24, marque também 'Possui CCT ativa'.", "danger");
            esci_redirect($base . "/cenario.php?id=" . $id . "&tab=operacao");
        }

        if ($nome === "" || $inicio === "" || $fim === "" || strtotime($fim) < strtotime($inicio)) {
            esci_flash("Revise nome e período do cenário.", "danger");
            esci_redirect($base . "/cenario.php?id=" . $id . "&tab=operacao");
        }
        if ($baseJornada === "44" && $inicio >= "2026-12-16") {
            esci_flash("A base de 44h é legada e só pode ser usada até 15/12/2026. Escolha 42h ou 40h.", "danger");
            esci_redirect($base . "/cenario.php?id=" . $id . "&tab=operacao");
        }
        if ($baseJornada === "42" && $inicio >= "2027-12-16") {
            esci_flash("A base de 42h não é permitida a partir de 16/12/2027. Escolha 40h.", "danger");
            esci_redirect($base . "/cenario.php?id=" . $id . "&tab=operacao");
        }

        $operacaoPost = $_POST["op"] ?? [];
        $operacao = [];
        $erroDia = "";
        for ($d = 0; $d < 7; $d++) {
            $aberto = !empty($operacaoPost[$d]["aberto"]) ? 1 : 0;
            $is24 = !empty($operacaoPost[$d]["24h"]) ? 1 : 0;
            $abre = esci_time_to_min($operacaoPost[$d]["abre"] ?? "00:00");
            $fecha = esci_time_to_min($operacaoPost[$d]["fecha"] ?? "00:00");
            if ($is24) {
                $abre = 0;
                $fecha = 1440;
            }
            if ($aberto && !$is24 && $fecha <= $abre) {
                $erroDia = esci_dias_semana_full()[$d];
            }
            $operacao[$d] = [
                "aberto" => $aberto,
                "24h" => $is24,
                "abre" => $abre,
                "fecha" => $fecha,
            ];
        }
        if ($erroDia !== "") {
            esci_flash("No " . $erroDia . ", o horário final precisa ser maior que o inicial (ou marque 24h).", "danger");
            esci_redirect($base . "/cenario.php?id=" . $id . "&tab=operacao");
        }

        query(
            "UPDATE esci_cenario
                SET esci_tx_nome = ?, esci_dt_inicio = ?, esci_dt_fim = ?, esci_nb_jornada = ?,
                    esci_tx_baseJornada = ?, esci_nb_absenteismo = ?, esci_tx_possuiCct = ?, esci_tx_cctResumo = ?,
                    esci_tx_base8h24 = ?, esci_tx_observacoes = ?, esci_tx_status = 'rascunho', esci_tx_dataAtualiza = NOW()
              WHERE esci_nb_id = ?",
            "sssdsdisssi",
            [$nome, $inicio, $fim, $jornada, $baseJornada, $absenteismo, $possuiCct, $cctResumo, $base8h24, $observacoes, $id]
        );

        query("DELETE FROM esci_operacao_dia WHERE esci_nb_cenario = ?", "i", [$id]);
        for ($d = 0; $d < 7; $d++) {
            $op = $operacao[$d];
            query(
                "INSERT INTO esci_operacao_dia
                    (esci_nb_cenario, esci_nb_dia, esci_tx_aberto, esci_nb_abreMin, esci_nb_fechaMin, esci_tx_24h)
                 VALUES (?,?,?,?,?,?)",
                "iiiiii",
                [$id, $d, $op["aberto"], $op["abre"], $op["fecha"], $op["24h"]]
            );
        }
        esci_flash("Operação atualizada.", "success");
        esci_redirect($base . "/cenario.php?id=" . $id . "&tab=operacao");
    }

    if ($acao === "salvar_integracao") {
        $integrarCadastro = !empty($_POST["usar_cadastro"]) ? 1 : 0;
        $gerarCadastro = !empty($_POST["gerar_cadastro"]) ? 1 : 0;
        if ($gerarCadastro === 1) {
            $integrarCadastro = 0;
        } elseif ($integrarCadastro === 1) {
            $gerarCadastro = 0;
        }
        query(
            "UPDATE esci_cenario
                SET esci_tx_integrarCadastro = ?, esci_tx_gerarCadastro = ?, esci_tx_dataAtualiza = NOW()
              WHERE esci_nb_id = ?",
            "iii",
            [$integrarCadastro, $gerarCadastro, $id]
        );
        if ($gerarCadastro === 1) {
            $mensagem = "Modo cadastro 5x2 ligado. A escala mensal usará todos os setores, exceto motoristas, sem criar fictícios.";
        } elseif ($integrarCadastro === 1) {
            $mensagem = "Integração com o cadastro ligada. A escala mensal usará funcionários compatíveis e completará com fictícios.";
        } else {
            $mensagem = "Opções do cadastro desligadas. A escala mensal usará somente a proposta e nomes fictícios.";
        }
        esci_flash($mensagem, "success");
        esci_redirect($base . "/cenario.php?id=" . $id . "&tab=operacao");
    }

    if ($acao === "salvar_funcoes") {
        if (!empty($_POST["excluir_funcao"])) {
            $fid = intval($_POST["excluir_funcao"]);
            $rs = query("SELECT esci_nb_id FROM esci_funcao WHERE esci_nb_id = ? AND esci_nb_cenario = ? LIMIT 1", "ii", [$fid, $id]);
            if ($rs && mysqli_num_rows($rs) > 0) {
                query("DELETE FROM esci_demanda_faixa WHERE esci_nb_funcao = ?", "i", [$fid]);
                query("DELETE FROM esci_funcao WHERE esci_nb_id = ?", "i", [$fid]);
                query("UPDATE esci_cenario SET esci_tx_status = 'rascunho', esci_tx_dataAtualiza = NOW() WHERE esci_nb_id = ?", "i", [$id]);
                esci_flash("Função removida.", "success");
            }
            esci_redirect($base . "/cenario.php?id=" . $id . "&tab=funcoes");
        }

        $funcoesPost = $_POST["funcoes"] ?? [];
        foreach ($funcoesPost as $fid => $dados) {
            $fid = intval($fid);
            $rs = query("SELECT esci_nb_id FROM esci_funcao WHERE esci_nb_id = ? AND esci_nb_cenario = ? LIMIT 1", "ii", [$fid, $id]);
            if (!$rs || mysqli_num_rows($rs) <= 0) {
                continue;
            }
            $nome = trim(strval($dados["nome"] ?? ""));
            if ($nome === "") {
                continue;
            }
            $cargo = trim(strval($dados["tipo"] ?? ""));
            $tipo = esci_classe_funcao($nome, $cargo);
            $postos = max(0, intval($dados["postos"] ?? 0));
            $pessoas = max(0, floatval($dados["pessoas"] ?? 0));
            $intervalo = max(0, min(240, floatval($dados["intervalo"] ?? 60)));
            $custo = max(0, floatval($dados["custo"] ?? 0));
            $encargos = max(0, min(300, floatval($dados["encargos"] ?? 0)));
            $noturno = max(0, min(200, floatval($dados["noturno"] ?? 0)));
            $domferiado = max(0, min(300, floatval($dados["domferiado"] ?? 0)));
            $p5x2 = !empty($dados["p5x2"]) ? 1 : 0;
            $p12x36 = !empty($dados["p12x36"]) ? 1 : 0;
            $p6x1 = !empty($dados["p6x1"]) ? 1 : 0;
            if ($p5x2 + $p12x36 + $p6x1 === 0) {
                $p5x2 = 1;
            }
            $horarioProprio = !empty($dados["horario_proprio"]) ? 1 : 0;
            $abreFuncao = $horarioProprio ? esci_time_to_min($dados["abre_funcao"] ?? "", -1) : 0;
            $fechaFuncao = $horarioProprio ? esci_time_to_min($dados["fecha_funcao"] ?? "", -1) : 1440;
            if ($horarioProprio && ($abreFuncao < 0 || $fechaFuncao < 0 || $fechaFuncao <= $abreFuncao)) {
                esci_flash("Revise o horário próprio da função: o fechamento precisa ser maior que a abertura.", "danger");
                esci_redirect($base . "/cenario.php?id=" . $id . "&tab=funcoes");
            }
            $diasFuncao = [];
            if ($horarioProprio && is_array($dados["dias_funcao"] ?? null)) {
                foreach ($dados["dias_funcao"] as $diaFuncao) {
                    $diaFuncao = intval($diaFuncao);
                    if ($diaFuncao >= 0 && $diaFuncao <= 6) {
                        $diasFuncao[$diaFuncao] = true;
                    }
                }
                $diasFuncao = array_keys($diasFuncao);
                sort($diasFuncao);
            }
            if (empty($diasFuncao)) {
                $diasFuncao = [0, 1, 2, 3, 4, 5, 6];
            }
            $diasFuncaoStr = implode(",", $diasFuncao);
            query(
                "UPDATE esci_funcao
                    SET esci_tx_nome = ?, esci_tx_tipo = ?, esci_tx_cargo = ?,
                        esci_nb_postos = ?, esci_nb_pessoas = ?,
                        esci_nb_intervaloMin = ?, esci_nb_custoHora = ?, esci_nb_encargos = ?,
                        esci_nb_adicNoturno = ?, esci_nb_adicDomFeriado = ?, esci_tx_permite5x2 = ?,
                        esci_tx_permite12x36 = ?, esci_tx_permite6x1 = ?,
                        esci_tx_horarioProprio = ?, esci_nb_abreMin = ?, esci_nb_fechaMin = ?,
                        esci_tx_diasProprios = ?
                  WHERE esci_nb_id = ? AND esci_nb_cenario = ?",
                "sss" . "i" . str_repeat("d", 6) . str_repeat("i", 6) . "s" . str_repeat("i", 2),
                [$nome, $tipo, $cargo, $postos, $pessoas, $intervalo, $custo, $encargos, $noturno, $domferiado, $p5x2, $p12x36, $p6x1, $horarioProprio, $abreFuncao, $fechaFuncao, $diasFuncaoStr, $fid, $id]
            );
        }
        query("UPDATE esci_cenario SET esci_tx_status = 'rascunho', esci_tx_dataAtualiza = NOW() WHERE esci_nb_id = ?", "i", [$id]);
        esci_flash("Funções atualizadas.", "success");
        esci_redirect($base . "/cenario.php?id=" . $id . "&tab=funcoes");
    }

    if ($acao === "adicionar_funcao") {
        $nome = trim(strval($_POST["nova_nome"] ?? ""));
        $cargo = trim(strval($_POST["novo_tipo"] ?? ""));
        $tipo = esci_classe_funcao($nome, $cargo);
        if ($nome === "" || $cargo === "") {
            esci_flash("Informe a ocupação e o cargo da nova função.", "danger");
            esci_redirect($base . "/cenario.php?id=" . $id . "&tab=funcoes");
        }
        $rs = query("SELECT COALESCE(MAX(esci_nb_ordem),0) AS o FROM esci_funcao WHERE esci_nb_cenario = ?", "i", [$id]);
        $row = $rs ? mysqli_fetch_assoc($rs) : null;
        $ordem = intval($row["o"] ?? 0) + 1;
        query(
            "INSERT INTO esci_funcao
                (esci_nb_cenario, esci_tx_nome, esci_tx_tipo, esci_tx_cargo, esci_nb_minimo, esci_nb_intervaloMin,
                 esci_nb_tempoMedio, esci_nb_ocupacao, esci_nb_custoHora, esci_nb_encargos,
                 esci_nb_adicNoturno, esci_nb_adicDomFeriado, esci_tx_permite5x2,
                 esci_tx_permite12x36, esci_tx_permite6x1, esci_nb_ordem, esci_tx_ativo)
             VALUES (?,?,?,?,1,60,5,80,0,0,0,0,1,1,0,?,1)",
            "isssi",
            [$id, $nome, $tipo, $cargo, $ordem]
        );
        query("UPDATE esci_cenario SET esci_tx_status = 'rascunho', esci_tx_dataAtualiza = NOW() WHERE esci_nb_id = ?", "i", [$id]);
        esci_flash("Função adicionada. Ajuste os parâmetros e a demanda.", "success");
        esci_redirect($base . "/cenario.php?id=" . $id . "&tab=funcoes");
    }

    if ($acao === "salvar_demanda") {
        $escalaMinima = !empty($_POST["escala_minima"]) ? 1 : 0;
        if ($escalaMinima === 1) {
            query(
                "UPDATE esci_cenario
                    SET esci_tx_escalaMinima = 1, esci_tx_status = 'rascunho', esci_tx_dataAtualiza = NOW()
                  WHERE esci_nb_id = ?",
                "i",
                [$id]
            );
            esci_flash("Demanda detalhada será ignorada. A escala usará somente a base de Postos/Pessoas.", "success");
            esci_redirect($base . "/cenario.php?id=" . $id . "&tab=demanda");
        }

        $faixasPost = $_POST["faixas"] ?? [];
        $funcoesValidas = [];
        foreach (esci_funcoes($id) as $f) {
            $funcoesValidas[intval($f["esci_nb_id"])] = true;
        }
        $novas = [];
        $erro = "";
        foreach ($faixasPost as $fid => $linhas) {
            $fid = intval($fid);
            if (!isset($funcoesValidas[$fid]) || !is_array($linhas)) {
                continue;
            }
            $preparadas = [];
            foreach ($linhas as $linha) {
                $inicio = esci_time_to_min($linha["inicio"] ?? "");
                $fim = esci_time_to_min($linha["fim"] ?? "");
                if ($fim <= $inicio) {
                    $erro = "Uma faixa de demanda tem fim menor ou igual ao início.";
                    break 2;
                }
                $modo = "pessoas";
                $valores = [];
                $todosZero = true;
                foreach (esci_dias_semana() as $d => $label) {
                    $v = max(0, floatval($linha[$d] ?? 0));
                    $valores[(string)$d] = $v;
                    if ($v > 0.001) {
                        $todosZero = false;
                    }
                }
                if ($todosZero) {
                    $modo = "livre";
                }
                $preparadas[] = [
                    "inicio" => $inicio,
                    "fim" => $fim,
                    "modo" => $modo,
                    "valores" => $valores,
                ];
            }
            usort($preparadas, function ($a, $b) {
                return $a["inicio"] <=> $b["inicio"];
            });
            $ultimoFim = -1;
            foreach ($preparadas as $p) {
                if ($p["inicio"] < $ultimoFim) {
                    $erro = "Há faixas de demanda sobrepostas na mesma função.";
                    break 2;
                }
                $ultimoFim = $p["fim"];
            }
            $novas[$fid] = $preparadas;
        }
        if ($erro !== "") {
            esci_flash($erro, "danger");
            esci_redirect($base . "/cenario.php?id=" . $id . "&tab=demanda");
        }

        query("DELETE FROM esci_demanda_faixa WHERE esci_nb_cenario = ?", "i", [$id]);
        foreach ($novas as $fid => $linhas) {
            foreach ($linhas as $i => $linha) {
                query(
                    "INSERT INTO esci_demanda_faixa
                        (esci_nb_cenario, esci_nb_funcao, esci_nb_ordem, esci_nb_inicioMin, esci_nb_fimMin, esci_tx_modo, esci_tx_valores)
                     VALUES (?,?,?,?,?,?,?)",
                    "iiiiiss",
                    [
                        $id, $fid, $i, $linha["inicio"], $linha["fim"], $linha["modo"],
                        json_encode($linha["valores"], JSON_UNESCAPED_UNICODE),
                    ]
                );
            }
        }
        query(
            "UPDATE esci_cenario
                SET esci_tx_escalaMinima = 0, esci_tx_status = 'rascunho', esci_tx_dataAtualiza = NOW()
              WHERE esci_nb_id = ?",
            "i",
            [$id]
        );
        esci_flash("Demanda atualizada.", "success");
        esci_redirect($base . "/cenario.php?id=" . $id . "&tab=demanda");
    }

    if ($acao === "gerar_proposta") {
        set_time_limit(60);
        $resultado = esci_gerar_proposta($id, true);
        if (!empty($resultado["ok"]) && intval($resultado["proposta_id"] ?? 0) > 0) {
            $m = $resultado["metricas"] ?? [];
            esci_flash(
                "Proposta gerada: " . intval($m["headcount_total"] ?? 0) . " pessoas, "
                . number_format(floatval($m["cobertura"] ?? 0), 1, ',', '') . "% de cobertura.",
                "success"
            );
        } else {
            esci_flash(strval($resultado["erro"] ?? "Não foi possível gerar a proposta."), "danger");
        }
        $destino = strval($_POST["destino"] ?? "resultado");
        if ($destino !== "mensal") {
            $destino = "resultado";
        }
        $mesDestino = strval($_POST["mes"] ?? "");
        $sufixoMes = ($destino === "mensal" && preg_match('/^\d{4}-\d{2}$/', $mesDestino))
            ? "&mes=" . $mesDestino
            : "";
        esci_redirect($base . "/cenario.php?id=" . $id . "&tab=" . $destino . $sufixoMes);
    }
}

// Recarrega o cenário após eventuais alterações.
$cenario = esci_cenario($id);
$funcoes = esci_funcoes($id);
$operacao = esci_operacao($id);
$faixas = esci_faixas($id);
$ocupacoesOpcoes = esci_ocupacoes();
$cargosOpcoes = esci_cargos();
$proposta = esci_latest_proposta($id);
$propostaDesatualizada = $proposta && strval($cenario["esci_tx_status"] ?? "") !== "calculado";
$flash = esci_take_flash();
$dias = esci_dias_semana();
$diasFull = esci_dias_semana_full();
$baseJornada = esci_base_jornada_efetiva(
    $cenario["esci_tx_baseJornada"] ?? "auto",
    $cenario["esci_nb_jornada"] ?? 0,
    $cenario["esci_dt_inicio"]
);
$limite = esci_limite_semanal($cenario["esci_dt_inicio"], $baseJornada);
$base8h24 = strval($cenario["esci_tx_base8h24"] ?? "nenhuma");
$base8h24Resumo = $cenario["esci_dt_inicio"] >= "2026-12-16" ? $base8h24 : "nenhuma";
$possuiCct = intval($cenario["esci_tx_possuiCct"] ?? 0) === 1;
$escalaMinima = intval($cenario["esci_tx_escalaMinima"] ?? 0) === 1;
$gerarCadastro = intval($cenario["esci_tx_gerarCadastro"] ?? 0) === 1;
$integrarCadastro = !$gerarCadastro && intval($cenario["esci_tx_integrarCadastro"] ?? 0) === 1;
$integracaoResumo = null;
if ($tab === "operacao" || $tab === "mensal" || $tab === "resultado") {
    $integracaoResumo = esci_integracao_resumo($id, $funcoes);
}

$patroes = [];
$rsPat = query("SELECT * FROM esci_padrao WHERE esci_tx_ativo = 1 ORDER BY esci_nb_id");
while ($rsPat && ($r = mysqli_fetch_assoc($rsPat))) {
    $patroes[] = $r;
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

    <div class="esci-scenario-header">
        <div>
            <a href="<?= esci_e($base . "/index.php") ?>" class="esci-back"><i class="fa fa-arrow-left"></i> Cenários</a>
            <h2><?= esci_e($cenario["esci_tx_nome"]) ?></h2>
            <p>
                <i class="fa fa-building-o"></i> <?= esci_e($cenario["empr_tx_nome"] ?? "Empresa") ?>
                <span class="esci-dot">•</span>
                <?= esci_e(esci_data_br($cenario["esci_dt_inicio"])) ?> a <?= esci_e(esci_data_br($cenario["esci_dt_fim"])) ?>
                <span class="esci-dot">•</span>
                <span title="Base semanal aplicada ao cálculo. A lei prevê 44h até 15/12/2026, 42h até 15/12/2027 e 40h a partir de 16/12/2027.">Base semanal: <strong><?= esci_e(esci_base_jornada_resumo($baseJornada, $base8h24Resumo)) ?></strong></span>
                <span class="esci-dot">•</span>
                <span class="esci-badge <?= $possuiCct ? "esci-badge-ok" : "esci-badge-soft" ?>" title="<?= $possuiCct ? "A empresa possui CCT ativa; o sistema usa essa informação nos alertas" : "Nenhuma CCT marcada; alguns padrões podem exigir validação" ?>"><?= $possuiCct ? "Com CCT" : "Sem CCT" ?></span>
                <?php if ($gerarCadastro): ?>
                    <span class="esci-dot">•</span>
                    <span class="esci-badge esci-badge-ok" title="A escala mensal usa todo o cadastro, exceto motoristas, e adapta para 5x2 sem criar fictícios">Cadastro 5x2</span>
                <?php elseif ($integrarCadastro): ?>
                    <span class="esci-dot">•</span>
                    <span class="esci-badge esci-badge-ok" title="A escala mensal tenta usar os funcionários e horários do cadastro, completando com fictícios">Integração ligada</span>
                <?php endif; ?>
            </p>
        </div>
        <div class="esci-scenario-header-actions">
            <form method="post" action="<?= esci_e($base . "/cenario.php?id=" . $id) ?>">
                <input type="hidden" name="esci_acao" value="gerar_proposta">
                <button type="submit" class="btn btn-success" title="Calcula uma nova proposta com os dados atuais do cenário">
                    <i class="fa fa-cogs"></i> Gerar proposta
                </button>
            </form>
            <a href="<?= esci_e($base . "/index.php") ?>" class="btn btn-default">Voltar</a>
        </div>
    </div>

    <ul class="nav nav-tabs esci-tabs">
        <?php
        $tabs = [
            "operacao" => ["1", "Operação", "fa-clock-o", "Dias, horários e jornada semanal"],
            "funcoes" => ["2", "Funções", "fa-users", "Quem compõe a operação e quanto custa"],
            "demanda" => ["3", "Demanda por horário", "fa-line-chart", "Quantidade de pessoas por faixa de horário"],
            "padroes" => ["4", "Padrões", "fa-balance-scale", "5x2, 12x36, 6x1 e elegibilidade por função"],
            "resultado" => ["5", "Resultado", "fa-check-square-o", "Cobertura, headcount, custo e alertas"],
            "mensal" => ["6", "Escala mensal", "fa-calendar", "Escala do mês com funcionários do cadastro e impressão"],
        ];
        foreach ($tabs as $chave => $info):
        ?>
            <li class="<?= $tab === $chave ? "active" : "" ?>">
                <a href="<?= esci_e($base . "/cenario.php?id=" . $id . "&tab=" . $chave) ?>" title="<?= esci_e($info[3] ?? "") ?>">
                    <span class="esci-tab-num"><?= esci_e($info[0]) ?></span>
                    <i class="fa <?= esci_e($info[2]) ?>"></i> <?= esci_e($info[1]) ?>
                </a>
            </li>
        <?php endforeach; ?>
    </ul>

    <?= esci_render_glossary() ?>

    <div class="esci-tab-content">

        <?php if ($tab === "operacao"): ?>
            <div class="esci-card">
                <div class="esci-card-title">
                    <span class="esci-kicker">Passo 1</span>
                    <h3>Horário de funcionamento</h3>
                    <p>Informe o funcionamento, a jornada semanal e se existe acordo para 8h24. A base é validada pela data de início do cenário.</p>
                </div>
                <form method="post" action="<?= esci_e($base . "/cenario.php?id=" . $id) ?>" class="esci-integration-box esci-integration-form">
                    <?php
                    $totalCadastro = intval($integracaoResumo["total_cadastro"] ?? 0);
                    $totalMotoristas = intval($integracaoResumo["motoristas"] ?? 0);
                    $totalElegiveis = intval($integracaoResumo["elegiveis_5x2"] ?? 0);
                    $totalCompativeis = intval($integracaoResumo["compativeis"] ?? 0);
                    ?>
                    <input type="hidden" name="esci_acao" value="salvar_integracao">
                    <div class="esci-integration-head">
                        <div>
                            <span class="esci-kicker">Escala mensal</span>
                            <strong class="esci-integration-title">Origem dos funcionários</strong>
                        </div>
                        <span class="esci-muted">Escolha uma opção</span>
                    </div>

                    <div class="esci-integration-option esci-integration-option-main">
                        <div class="esci-integration-option-head">
                            <label class="esci-check">
                                <input type="checkbox" name="gerar_cadastro" value="1" data-esci-modo="cadastro" <?= $gerarCadastro ? "checked" : "" ?> <?= (!$totalElegiveis && !$gerarCadastro) ? "disabled" : "" ?>>
                                <strong>Gerar 5x2 usando todo o cadastro</strong>
                            </label>
                            <span class="esci-badge <?= $totalElegiveis > 0 ? "esci-badge-ok" : "esci-badge-soft" ?>">
                                <?= $totalElegiveis ?> elegível(is)
                            </span>
                        </div>
                        <p class="esci-help">
                            Pega todos os funcionários ativos de <strong>todos os setores</strong> e adapta cada um para <strong>5x2</strong>.
                            Motoristas ficam de fora nesta fase. <strong>Não cria fictícios</strong> e <strong>não aumenta nem diminui</strong> a quantidade:
                            usa exatamente quem já está cadastrado. Horários fora do funcionamento são ajustados para dentro da janela e dias fechados viram folga.
                        </p>
                        <p class="esci-integration-counts">
                            <span><strong><?= $totalCadastro ?></strong> ativo(s) no cadastro</span>
                            <span><strong><?= $totalMotoristas ?></strong> motorista(s) ignorado(s)</span>
                            <span><strong><?= $totalElegiveis ?></strong> na escala</span>
                        </p>
                        <?php if ($totalElegiveis === 0): ?>
                            <p class="esci-integration-empty">
                                <i class="fa fa-info-circle"></i>
                                Nenhum funcionário ativo fora dos motoristas. O modo fica disponível quando houver alguém cadastrado.
                            </p>
                        <?php endif; ?>
                    </div>

                    <hr class="esci-integration-sep">

                    <div class="esci-integration-option">
                        <div class="esci-integration-option-head">
                            <label class="esci-check">
                                <input type="checkbox" name="usar_cadastro" value="1" data-esci-modo="completar" <?= $integrarCadastro ? "checked" : "" ?> <?= (!$integracaoResumo["disponivel"] && !$integrarCadastro) ? "disabled" : "" ?>>
                                <strong>Integrar funcionários compatíveis na proposta</strong>
                            </label>
                            <span class="esci-badge <?= $totalCompativeis > 0 ? "esci-badge-ok" : "esci-badge-soft" ?>">
                                <?= $totalCompativeis ?> compatível(is)
                            </span>
                        </div>
                        <p class="esci-help">Usa os funcionários ativos com <strong>Ocupação/Cargo compatível</strong> com a função, preserva o horário já cadastrado quando ele cabe no funcionamento e adapta o turno para dentro da janela quando necessário. As vagas restantes são completadas com nomes fictícios.</p>
                        <?php if (!empty($integracaoResumo["por_funcao"])): ?>
                            <ul class="esci-integration-list">
                                <?php foreach ($integracaoResumo["por_funcao"] as $blocoIntegracao): ?>
                                    <li>
                                        <strong><?= esci_e(esci_funcao_label($blocoIntegracao["funcao"])) ?></strong>
                                        <span><?= intval($blocoIntegracao["total"]) ?> cadastrado(s)</span>
                                        <?php if (intval($blocoIntegracao["total"]) === 0): ?>
                                            <small>sem correspondência — será 100% fictício</small>
                                        <?php endif; ?>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                        <?php if (empty($integracaoResumo["disponivel"])): ?>
                            <p class="esci-integration-empty">
                                <i class="fa fa-info-circle"></i>
                                <?= esci_e($integracaoResumo["motivo"] ?: "A integração ficará disponível quando houver funcionário compatível com as funções do cenário.") ?>
                            </p>
                        <?php endif; ?>
                    </div>

                    <p class="esci-help"><strong>Funcionárias mulheres</strong> recebem a folga quinzenal de domingo (CLT art. 386). As opções não alteram a proposta; valem somente para a aba <strong>Escala mensal</strong>.</p>

                    <div class="esci-integration-actions">
                        <button type="submit" class="btn btn-default btn-sm" <?= (!$totalElegiveis && !$integracaoResumo["disponivel"] && !$gerarCadastro && !$integrarCadastro) ? "disabled" : "" ?>>
                            <i class="fa fa-save"></i> Salvar opções
                        </button>
                    </div>
                </form>
                <form method="post" action="<?= esci_e($base . "/cenario.php?id=" . $id) ?>" class="esci-form">
                    <input type="hidden" name="esci_acao" value="salvar_operacao">
                    <div class="row">
                        <div class="col-sm-5">
                            <label>Nome do cenário</label>
                            <input type="text" name="nome" class="form-control" value="<?= esci_e($cenario["esci_tx_nome"]) ?>" required>
                            <small class="esci-help">Identificação interna da simulação.</small>
                        </div>
                        <div class="col-sm-3">
                            <label>Início</label>
                            <input type="date" name="data_inicio" class="form-control" value="<?= esci_e($cenario["esci_dt_inicio"]) ?>" required>
                            <small class="esci-help">Define o limite legal: 44h, 42h ou 40h.</small>
                        </div>
                        <div class="col-sm-3">
                            <label>Fim</label>
                            <input type="date" name="data_fim" class="form-control" value="<?= esci_e($cenario["esci_dt_fim"]) ?>" required>
                            <small class="esci-help">Fim do período simulado.</small>
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-sm-4">
                            <label>Jornada semanal (base de cálculo)</label>
                            <select name="base_jornada" class="form-control">
                                <option value="40" <?= $baseJornada === "40" ? "selected" : "" ?>>40h — 8h/dia</option>
                                <option value="42" <?= $baseJornada === "42" ? "selected" : "" ?>>42h — 8h24/dia com acordo</option>
                                <option value="44" <?= $baseJornada === "44" ? "selected" : "" ?>>44h — legado até 15/12/2026</option>
                            </select>
                            <small class="esci-help">Uma única base para o cenário. 40h: 8h/dia. 42h: 8h24/dia quando houver acordo para 8h24. 44h: legado.</small>
                        </div>
                        <div class="col-sm-4">
                            <label>Absenteísmo/férias (%)</label>
                            <input type="number" name="absenteismo" class="form-control" value="<?= esci_e($cenario["esci_nb_absenteismo"]) ?>" min="0" max="50" step="0.5">
                            <small class="esci-help">Faltas/férias estimadas. Gera a reserva de pessoas.</small>
                        </div>
                        <div class="col-sm-4">
                            <label>Acordo para 8h24</label>
                            <select name="base8h24" class="form-control">
                                <option value="nenhuma" <?= $base8h24 === "nenhuma" ? "selected" : "" ?>>Nenhum — usar 8h/dia</option>
                                <option value="cct" <?= $base8h24 === "cct" ? "selected" : "" ?>>CCT/acordo coletivo</option>
                                <option value="stf" <?= $base8h24 === "stf" ? "selected" : "" ?>>Decisão judicial (STF)</option>
                            </select>
                            <small class="esci-help">Com base 42h e este acordo ativo, os turnos 5x2 são gerados em 8h24/dia (42h/semana). Sem acordo, ficam em 8h/dia. Se a função também permitir 12x36, o motor compara os dois e escolhe o que melhor atende à demanda.</small>
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-sm-6 esci-check-wrap">
                            <label class="esci-check">
                                <input type="checkbox" name="possui_cct" value="1" <?= $possuiCct ? "checked" : "" ?>>
                                Possui CCT ativa
                            </label>
                            <input type="text" name="cct_resumo" class="form-control" value="<?= esci_e($cenario["esci_tx_cctResumo"]) ?>" placeholder="Resumo da CCT" maxlength="255">
                            <small class="esci-help">Resumo livre para identificar a convenção.</small>
                        </div>
                    </div>

                    <h4 class="esci-subtitle">Funcionamento por dia</h4>
                    <p class="esci-legend-line"><strong>Legenda rápida:</strong> <strong>Aberto</strong> = funciona no dia; <strong>24h</strong> = sem interrupção; <strong>Abre/Fecha</strong> = horário de funcionamento; <strong>Observação</strong> = resumo automático.</p>
                    <?= esci_render_help_details(
                        "Como preencher o funcionamento",
                        "<ul>"
                        . "<li><strong>Aberto:</strong> desmarque se o negócio não funciona naquele dia.</li>"
                        . "<li><strong>24h:</strong> marque se funciona sem interrupção; os horários ficam desabilitados.</li>"
                        . "<li><strong>Abre/Fecha:</strong> horário de abertura e fechamento. Use HH:MM, por exemplo 08:00 e 22:00.</li>"
                        . "<li>Para operação que vira a noite, marque <strong>24h</strong>. Janelas parciais que cruzam a meia-noite ainda não são suportadas.</li>"
                        . "</ul>"
                    ) ?>
                    <div class="table-responsive">
                        <table class="table table-bordered esci-table esci-operation-table">
                            <thead>
                                <tr>
                                    <th title="Dia da semana">Dia</th>
                                    <th title="Desmarque se a operação fecha neste dia">Aberto</th>
                                    <th title="Marque se funciona sem interrupção">24h</th>
                                    <th title="Horário de abertura">Abre</th>
                                    <th title="Horário de fechamento">Fecha</th>
                                    <th title="Resumo automático do dia">Observação</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php for ($d = 0; $d < 7; $d++): $op = $operacao[$d]; ?>
                                    <tr data-op-row>
                                        <td><strong><?= esci_e($diasFull[$d]) ?></strong></td>
                                        <td><input type="checkbox" name="op[<?= $d ?>][aberto]" value="1" class="esci-op-aberto" <?= $op["aberto"] ? "checked" : "" ?>></td>
                                        <td><input type="checkbox" name="op[<?= $d ?>][24h]" value="1" class="esci-op-24h" <?= $op["24h"] ? "checked" : "" ?>></td>
                                        <td><input type="text" name="op[<?= $d ?>][abre]" class="form-control esci-time esci-op-time" value="<?= esci_e(esci_min_to_time($op["abre"])) ?>" maxlength="5" <?= $op["24h"] ? "disabled" : "" ?>></td>
                                        <td><input type="text" name="op[<?= $d ?>][fecha]" class="form-control esci-time esci-op-time" value="<?= esci_e(esci_min_to_time($op["fecha"])) ?>" maxlength="5" <?= $op["24h"] ? "disabled" : "" ?>></td>
                                        <td class="esci-muted"><?= !$op["aberto"] ? "Fechado" : ($op["24h"] ? "Atendimento 24h" : "Horário comercial") ?></td>
                                    </tr>
                                <?php endfor; ?>
                            </tbody>
                        </table>
                    </div>
                    <small class="esci-help">Para operação que vira a noite, marque 24h. Janelas parciais que cruzam a meia-noite não são suportadas nesta versão. O horário informado aqui é obrigatório: os turnos gerados, inclusive na escala mensal, ficam dentro dessa janela (e do horário próprio da função, quando informado).</small>
                    <div class="row">
                        <div class="col-sm-12">
                            <label>Observações</label>
                            <textarea name="observacoes" class="form-control" rows="2"><?= esci_e($cenario["esci_tx_observacoes"]) ?></textarea>
                            <small class="esci-help">Demanda, obras, feriados, regras locais ou premissas que o gestor precisa lembrar.</small>
                        </div>
                    </div>
                    <div class="esci-form-actions">
                        <button type="submit" class="btn btn-primary"><i class="fa fa-save"></i> Salvar operação</button>
                        <a href="<?= esci_e($base . "/cenario.php?id=" . $id . "&tab=funcoes") ?>" class="btn btn-default">Ir para funções <i class="fa fa-arrow-right"></i></a>
                    </div>
                </form>
            </div>

        <?php elseif ($tab === "funcoes"): ?>
            <div class="esci-card">
                <div class="esci-card-title">
                    <span class="esci-kicker">Passo 2</span>
                    <h3>Funções da operação</h3>
                    <p>Informe quantos <strong>postos de trabalho</strong> a função possui e, se quiser, quantas <strong>pessoas</strong> deseja para ela. Se os dois ficarem em 0, o sistema gera o mínimo automático. As faixas de demanda podem elevar a necessidade.</p>
                </div>
                <p class="esci-legend-line"><strong>Legenda rápida:</strong> <strong>Função</strong> = Ocupação do cadastro de funcionário; <strong>Tipo</strong> = Cargo do cadastro; <strong>Postos</strong> = quantidade de locais de trabalho; <strong>Pessoas</strong> = quantas pessoas você quer para a função em todo horário aberto (vence os postos); <strong>Base automática</strong> = 0/0 usa o mínimo do sistema; <strong>Almoço/intervalo</strong> = minutos descontados da presença; <strong>Adicionais</strong> = % sobre a hora; <strong>5x2/12x36/6x1</strong> = padrões permitidos. Se a função tiver horário diferente da operação (ex.: gerente 08–18), use o bloco <strong>Horário específico por função</strong>.</p>
                <?= esci_render_help_details(
                    "O que significa cada coluna?",
                    "<ul>"
                    . "<li><strong>Função:</strong> Ocupação do cadastro de funcionário (Motorista, Ajudante, Funcionário, Terceirizado etc.).</li>"
                    . "<li><strong>Tipo:</strong> Cargo cadastrado no módulo de Cargo. Ex.: Gerente Administrativo, Motorista de Bitrem, Frentista.</li>"
                    . "<li><strong>Postos:</strong> quantidade de locais de trabalho da função. Ex.: 4 bombas, 2 guichês, 3 consultórios.</li>"
                    . "<li><strong>Pessoas:</strong> quantas pessoas você quer para a função em todo horário aberto. Ex.: 2 frentistas para 4 bombas, 1 médico para 2 consultórios. Se preenchido, vence os postos.</li>"
                    . "<li><strong>Horário específico por função:</strong> use quando a função não segue o horário da operação. Ex.: operação 24h, gerente 08–18. A base e as faixas são consideradas somente dentro dessa janela.</li>"
                    . "<li><strong>Base automática:</strong> se postos e pessoas ficarem em 0, o sistema usa o mínimo automático. A gerência usa 1 pessoa no horário administrativo padrão (08–18, seg–sex) quando não há demanda.</li>"
                    . "<li><strong>Almoço/intervalo:</strong> tempo de pausa dentro do turno. Ex.: presença 08–18 (10h) com 2h de almoço = 8h efetivas de trabalho.</li>"
                    . "<li><strong>Custo/hora:</strong> custo bruto da hora, antes dos encargos.</li>"
                    . "<li><strong>Encargos:</strong> percentual de encargos sociais sobre a hora.</li>"
                    . "<li><strong>Ad. noturno:</strong> adicional para horas entre 22h e 5h.</li>"
                    . "<li><strong>Ad. dom/fer:</strong> adicional para domingos e feriados.</li>"
                    . "<li><strong>5x2 / 12x36 / 6x1:</strong> padrões que esta função pode usar. O 6x1 aparece apenas para diagnóstico.</li>"
                    . "</ul>"
                ) ?>
                <?php if (empty($funcoes)): ?>
                    <div class="esci-empty esci-empty-small"><i class="fa fa-users"></i> Nenhuma função cadastrada.</div>
                <?php else: ?>
                    <form method="post" action="<?= esci_e($base . "/cenario.php?id=" . $id) ?>">
                        <input type="hidden" name="esci_acao" value="salvar_funcoes">
                        <div class="table-responsive">
                            <table class="table table-bordered esci-table esci-functions-table">
                                <thead>
                                    <tr>
                                        <th title="Ocupação do cadastro de funcionário">Função</th>
                                        <th title="Cargo do cadastro de Cargo">Tipo</th>
                                        <th title="Quantidade de postos/locais de trabalho da função. Ex.: 4 bombas, 2 consultórios.">Postos</th>
                                        <th title="Quantidade de pessoas desejadas para a função. Se preenchido, vence a quantidade de postos.">Pessoas</th>
                                        <th title="Tempo de almoço/intervalo dentro do turno. Ex.: 10h de presença - 2h de almoço = 8h efetivas.">Almoço/intervalo (min)</th>
                                        <th title="Custo bruto da hora, sem encargos">Custo/hora</th>
                                        <th title="Percentual de encargos sobre a hora">Encargos %</th>
                                        <th title="Adicional para horas entre 22h e 5h">Adicional noturno %</th>
                                        <th title="Adicional para domingos e feriados">Adicional dom/fer %</th>
                                        <th title="Permitir escala 5x2 nesta função">5x2</th>
                                        <th title="Permitir escala 12x36 nesta função">12x36</th>
                                        <th title="Permitir 6x1 apenas para diagnóstico legado">6x1</th>
                                        <th></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($funcoes as $f): $fid = intval($f["esci_nb_id"]); ?>
                                        <tr>
                                            <?php
                                            $nomeAtual = trim(strval($f["esci_tx_nome"] ?? ""));
                                            $cargoAtual = trim(strval($f["esci_tx_cargo"] ?? ""));
                                            if ($cargoAtual === "") {
                                                $cargoAtual = trim(strval($f["esci_tx_tipo"] ?? ""));
                                            }
                                            ?>
                                            <td>
                                                <select name="funcoes[<?= $fid ?>][nome]" class="form-control" required>
                                                    <?php if ($nomeAtual !== "" && !in_array($nomeAtual, $ocupacoesOpcoes, true)): ?>
                                                        <option value="<?= esci_e($nomeAtual) ?>" selected><?= esci_e($nomeAtual) ?> (atual)</option>
                                                    <?php endif; ?>
                                                    <?php foreach ($ocupacoesOpcoes as $ocupacao): ?>
                                                        <option value="<?= esci_e($ocupacao) ?>" <?= $nomeAtual === $ocupacao ? "selected" : "" ?>><?= esci_e($ocupacao) ?></option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </td>
                                            <td>
                                                <select name="funcoes[<?= $fid ?>][tipo]" class="form-control">
                                                    <?php if ($cargoAtual !== "" && !in_array($cargoAtual, $cargosOpcoes, true)): ?>
                                                        <option value="<?= esci_e($cargoAtual) ?>" selected><?= esci_e($cargoAtual) ?> (atual)</option>
                                                    <?php endif; ?>
                                                    <?php foreach ($cargosOpcoes as $cargo): ?>
                                                        <option value="<?= esci_e($cargo) ?>" <?= $cargoAtual === $cargo ? "selected" : "" ?>><?= esci_e($cargo) ?></option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </td>
                                            <td><input type="number" name="funcoes[<?= $fid ?>][postos]" class="form-control" value="<?= esci_e($f["esci_nb_postos"] ?? 0) ?>" min="0" step="1" title="Quantidade de postos/locais de trabalho"></td>
                                            <td><input type="number" name="funcoes[<?= $fid ?>][pessoas]" class="form-control" value="<?= esci_e($f["esci_nb_pessoas"] ?? 0) ?>" min="0" step="1" title="Pessoas desejadas; se preenchido, vence os postos"></td>
                                            <td><input type="number" name="funcoes[<?= $fid ?>][intervalo]" class="form-control" value="<?= esci_e($f["esci_nb_intervaloMin"] ?? 60) ?>" min="0" max="240" step="5" title="Minutos de almoço/intervalo dentro do turno"></td>
                                            <td><input type="number" name="funcoes[<?= $fid ?>][custo]" class="form-control" value="<?= esci_e($f["esci_nb_custoHora"]) ?>" min="0" step="0.01"></td>
                                            <td><input type="number" name="funcoes[<?= $fid ?>][encargos]" class="form-control" value="<?= esci_e($f["esci_nb_encargos"]) ?>" min="0" step="1"></td>
                                            <td><input type="number" name="funcoes[<?= $fid ?>][noturno]" class="form-control" value="<?= esci_e($f["esci_nb_adicNoturno"]) ?>" min="0" step="1"></td>
                                            <td><input type="number" name="funcoes[<?= $fid ?>][domferiado]" class="form-control" value="<?= esci_e($f["esci_nb_adicDomFeriado"]) ?>" min="0" step="1"></td>
                                            <td class="esci-center"><input type="checkbox" name="funcoes[<?= $fid ?>][p5x2]" value="1" <?= intval($f["esci_tx_permite5x2"]) ? "checked" : "" ?>></td>
                                            <td class="esci-center"><input type="checkbox" name="funcoes[<?= $fid ?>][p12x36]" value="1" <?= intval($f["esci_tx_permite12x36"]) ? "checked" : "" ?>></td>
                                            <td class="esci-center"><input type="checkbox" name="funcoes[<?= $fid ?>][p6x1]" value="1" <?= intval($f["esci_tx_permite6x1"]) ? "checked" : "" ?>></td>
                                            <td>
                                                <button type="submit" name="excluir_funcao" value="<?= $fid ?>" class="btn btn-default btn-xs esci-btn-danger" onclick="return confirm('Remover esta função e a demanda dela?');" title="Remover">
                                                    <i class="fa fa-times"></i>
                                                </button>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <p class="esci-help"><strong>Base da função:</strong> pessoas &gt; postos &gt; mínimo automático. Ex.: 4 postos e 2 pessoas = 2; 4 postos e 0 pessoas = 4; 0/0 = mínimo automático.</p>

                        <hr>
                        <h4 class="esci-subtitle">Horário específico por função</h4>
                        <p class="esci-muted">Use quando a função não segue o horário da operação. Ex.: a operação é 24h, mas o gerente trabalha das 08:00 às 18:00. O sistema calcula a demanda da função somente dentro dessa janela.</p>
                        <div class="table-responsive">
                            <table class="table table-bordered esci-table">
                                <thead>
                                    <tr>
                                        <th>Função</th>
                                        <th title="Marque para a função ter um horário diferente da operação">Horário próprio</th>
                                        <th title="Início da janela da função">Abre</th>
                                        <th title="Fim da janela da função">Fecha</th>
                                        <th title="Dias em que a função funciona">Dias</th>
                                        <th>Leitura</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($funcoes as $f): $fidHorario = intval($f["esci_nb_id"]); ?>
                                        <?php
                                        $temHorarioProprio = intval($f["esci_tx_horarioProprio"] ?? 0) === 1;
                                        $abreHorario = $temHorarioProprio
                                            ? intval($f["esci_nb_abreMin"] ?? 480)
                                            : 480;
                                        $fechaHorario = $temHorarioProprio
                                            ? intval($f["esci_nb_fechaMin"] ?? 1080)
                                            : 1080;
                                        ?>
                                        <tr>
                                            <td><strong><?= esci_e(esci_funcao_label($f)) ?></strong></td>
                                            <td class="esci-center">
                                                <input type="checkbox" name="funcoes[<?= $fidHorario ?>][horario_proprio]" value="1" <?= $temHorarioProprio ? "checked" : "" ?>>
                                            </td>
                                            <td><input type="text" name="funcoes[<?= $fidHorario ?>][abre_funcao]" class="form-control esci-time" value="<?= esci_e(esci_min_to_time($abreHorario)) ?>" maxlength="5" title="Abertura da função. Ex.: 08:00"></td>
                                            <td><input type="text" name="funcoes[<?= $fidHorario ?>][fecha_funcao]" class="form-control esci-time" value="<?= esci_e(esci_min_to_time($fechaHorario)) ?>" maxlength="5" title="Fechamento da função. Ex.: 18:00"></td>
                                            <td class="esci-days-check">
                                                <?php
                                                $diasFuncaoAtuais = $temHorarioProprio
                                                    ? array_map("intval", explode(",", strval($f["esci_tx_diasProprios"] ?? "0,1,2,3,4,5,6")))
                                                    : array_keys($dias);
                                                ?>
                                                <?php foreach ($dias as $d => $dl): ?>
                                                    <label title="<?= esci_e($dl) ?>">
                                                        <input type="checkbox" name="funcoes[<?= $fidHorario ?>][dias_funcao][]" value="<?= intval($d) ?>" <?= in_array(intval($d), $diasFuncaoAtuais, true) ? "checked" : "" ?>>
                                                        <?= esci_e($dl) ?>
                                                    </label>
                                                <?php endforeach; ?>
                                            </td>
                                            <td><small class="esci-muted"><?= $temHorarioProprio ? "Janela própria da função." : "Segue o horário da operação." ?></small></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>

                        <div class="esci-form-actions">
                            <button type="submit" class="btn btn-primary"><i class="fa fa-save"></i> Salvar funções</button>
                            <a href="<?= esci_e($base . "/cenario.php?id=" . $id . "&tab=demanda") ?>" class="btn btn-default">Ir para demanda <i class="fa fa-arrow-right"></i></a>
                        </div>
                    </form>
                <?php endif; ?>

                <hr>
                <h4 class="esci-subtitle">Adicionar função</h4>
                <p class="esci-muted">Selecione a ocupação do cadastro de funcionário e o cargo correspondente.</p>
                <form method="post" action="<?= esci_e($base . "/cenario.php?id=" . $id) ?>" class="form-inline esci-add-function">
                    <input type="hidden" name="esci_acao" value="adicionar_funcao">
                    <select name="nova_nome" class="form-control" required>
                        <option value="">Selecione a ocupação</option>
                        <?php foreach ($ocupacoesOpcoes as $ocupacao): ?>
                            <option value="<?= esci_e($ocupacao) ?>"><?= esci_e($ocupacao) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <select name="novo_tipo" class="form-control" required>
                        <option value="">Selecione o cargo</option>
                        <?php foreach ($cargosOpcoes as $cargo): ?>
                            <option value="<?= esci_e($cargo) ?>"><?= esci_e($cargo) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit" class="btn btn-default"><i class="fa fa-plus"></i> Adicionar</button>
                </form>
                <div class="esci-note">
                    <i class="fa fa-info-circle"></i>
                    <strong>6x1</strong> aparece apenas para diagnóstico: a partir de 16/12/2026 ele não é mais a regra geral.
                    O motor só gera 6x1 em cenários que começam antes dessa data.
                </div>
            </div>

        <?php elseif ($tab === "demanda"): ?>
            <div class="esci-card">
                <div class="esci-card-title">
                    <span class="esci-kicker">Passo 3</span>
                    <h3>Demanda por horário</h3>
                    <p>Cada linha é uma faixa de horário. Preencha a quantidade de <strong>pessoas</strong> por dia. Se a linha ficar toda em <strong>0</strong>, ela fica <strong>livre</strong>: o sistema usa a maior demanda do dia naquele horário. Se não quiser detalhar nada, mantenha a opção <strong>Ignorar demanda detalhada</strong> marcada.</p>
                </div>

                <p class="esci-legend-line"><strong>Legenda rápida:</strong> cada coluna é um dia; os valores são <strong>quantidades exatas</strong> de pessoas e prevalecem sobre a base. Linha toda em <strong>0</strong> = faixa <strong>livre</strong>: o sistema usa a maior demanda do dia. Faixas não podem se sobrepor. Para uma função com horário diferente da operação (ex.: gerente 08–18), use <strong>Horário específico por função</strong> na aba Funções.</p>
                <?= esci_render_help_details(
                    "Como preencher a demanda",
                    "<ol>"
                    . "<li>Cada linha é uma <strong>faixa de horário</strong>. Ex.: 18:00–22:00.</li>"
                    . "<li>Preencha a quantidade de <strong>pessoas</strong> em cada dia. O valor é uma quantidade exata: se a base da função for 2 e a faixa pedir 1, naquele horário vale 1.</li>"
                    . "<li>Se todos os dias da linha ficarem em <strong>0</strong>, a faixa fica <strong>livre</strong>: o sistema usa a maior demanda do dia e distribui o restante nos outros horários.</li>"
                    . "<li>As faixas não podem se sobrepor.</li>"
                    . "<li>A base vem da aba <strong>Funções</strong>: Pessoas &gt; Postos &gt; mínimo automático. Fora das faixas, a base continua valendo.</li>"
                    . "<li>Use o botão de seta para copiar o valor de domingo para os outros dias e o X para remover a faixa.</li>"
                    . "<li><strong>Ignorar demanda detalhada:</strong> se marcada, as faixas são ignoradas e o sistema usa somente a base de Postos/Pessoas.</li>"
                    . "</ol>"
                ) ?>

                <?php if (empty($funcoes)): ?>
                    <div class="esci-empty esci-empty-small"><i class="fa fa-users"></i> Cadastre uma função antes de informar a demanda.</div>
                <?php else: ?>
                    <form method="post" action="<?= esci_e($base . "/cenario.php?id=" . $id) ?>" id="esci-form-demanda">
                        <input type="hidden" name="esci_acao" value="salvar_demanda">
                        <div class="esci-demand-mode">
                            <label class="esci-check">
                                <input type="checkbox" name="escala_minima" value="1" data-escala-minima <?= $escalaMinima ? "checked" : "" ?>>
                                <strong>Ignorar demanda detalhada (usar somente a base)</strong>
                            </label>
                            <p class="esci-help">Quando marcado, o sistema ignora as faixas e usa somente a base de Postos/Pessoas. A gerência sem base explícita usa 1 pessoa no horário administrativo (08–18, seg–sex).</p>
                            <div class="esci-demand-min-summary" data-demand-min-summary <?= $escalaMinima ? "" : "hidden" ?>>
                                <p><strong>Base por função (sem as faixas):</strong></p>
                                <ul>
                                    <?php foreach ($funcoes as $f): ?>
                                        <?php
                                        $fidBase = intval($f["esci_nb_id"]);
                                        $temFaixas = false;
                                        $infoBase = esci_base_funcao($f, $temFaixas);
                                        $baseTxt = rtrim(rtrim(number_format(floatval($infoBase["base"]), 2, ',', ''), '0'), ',');
                                        if ($infoBase["origem"] === "pessoas") {
                                            $detalheBase = "pessoas desejadas: " . $baseTxt;
                                        } elseif ($infoBase["origem"] === "postos") {
                                            $detalheBase = $baseTxt . " posto(s), 1 pessoa por posto";
                                        } elseif ($infoBase["origem"] === "demanda") {
                                            $detalheBase = "definida pelas faixas";
                                        } elseif ($infoBase["janela"] === "administrativo") {
                                            $detalheBase = "1 pessoa no horário administrativo (08–18, seg–sex)";
                                        } else {
                                            $detalheBase = "1 pessoa (mínimo automático)";
                                        }
                                        ?>
                                        <li><strong><?= esci_e(esci_funcao_label($f)) ?></strong>: <?= esci_e($detalheBase) ?></li>
                                    <?php endforeach; ?>
                                </ul>
                                <?php if (!empty($faixas)): ?>
                                    <p class="esci-muted">As faixas existentes não serão usadas enquanto esta opção estiver marcada.</p>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="esci-demand-detail" data-demand-detail <?= $escalaMinima ? "hidden" : "" ?>>
                        <?php foreach ($funcoes as $f): $fid = intval($f["esci_nb_id"]); $rows = $faixas[$fid] ?? []; ?>
                            <div class="esci-demand-card" data-demand-card data-fid="<?= $fid ?>">
                                <div class="esci-demand-head">
                                    <div>
                                        <h4><i class="fa fa-users"></i> <?= esci_e(esci_funcao_label($f)) ?></h4>
                                        <?php $infoBaseCard = esci_base_funcao($f, esci_faixas_tem_demanda($rows)); ?>
                                        <p class="esci-muted">
                                            Base: <?= esci_e(rtrim(rtrim(number_format(floatval($infoBaseCard["base"]), 2, ',', ''), '0'), ',')) ?> ·
                                            Postos: <?= esci_e($f["esci_nb_postos"] ?? 0) ?> ·
                                            Pessoas: <?= esci_e($f["esci_nb_pessoas"] ?? 0) ?>
                                        </p>
                                        <small class="esci-help">Informe pessoas por faixa. O valor da faixa prevalece sobre a base. Linha toda em 0 fica livre e usa a maior demanda do dia.</small>
                                    </div>
                                    <button type="button" class="btn btn-default btn-sm esci-add-faixa" data-target="faixas-<?= $fid ?>" data-template="tpl-faixa-<?= $fid ?>" title="Cria uma nova faixa de horário para esta função">
                                        <i class="fa fa-plus"></i> Adicionar faixa
                                    </button>
                                </div>
                                <div class="table-responsive">
                                    <table class="table table-bordered esci-table esci-demand-table">
                                        <thead>
                                            <tr>
                                                <th title="Início da faixa de horário">Início</th>
                                                <th title="Fim da faixa de horário">Fim</th>
                                                <?php foreach ($dias as $dl): ?><th title="Quantidade exata neste dia. Linha toda em 0 fica livre e usa a maior demanda do dia"><?= esci_e($dl) ?></th><?php endforeach; ?>
                                                <th></th>
                                            </tr>
                                        </thead>
                                        <tbody id="faixas-<?= $fid ?>">
                                            <?php foreach ($rows as $i => $row): ?>
                                                <?php
                                                $rowTodosZero = true;
                                                foreach (($row["valores"] ?? []) as $vRow) {
                                                    if (floatval($vRow) > 0.001) {
                                                        $rowTodosZero = false;
                                                        break;
                                                    }
                                                }
                                                $ehLivre = in_array(strval($row["esci_tx_modo"] ?? ""), ["livre", "pico"], true) || $rowTodosZero;
                                                ?>
                                                <tr class="esci-faixa-row">
                                                    <td><input type="text" name="faixas[<?= $fid ?>][<?= $i ?>][inicio]" class="form-control esci-time" value="<?= esci_e(esci_min_to_time($row["esci_nb_inicioMin"])) ?>" maxlength="5" title="Início da faixa. Ex.: 18:00" required></td>
                                                    <td><input type="text" name="faixas[<?= $fid ?>][<?= $i ?>][fim]" class="form-control esci-time" value="<?= esci_e(esci_min_to_time($row["esci_nb_fimMin"])) ?>" maxlength="5" title="Fim da faixa. Ex.: 22:00" required></td>
                                                    <?php foreach ($dias as $d => $dl): $v = $row["valores"][(string)$d] ?? ($row["valores"][$d] ?? 0); ?>
                                                        <td><input type="number" name="faixas[<?= $fid ?>][<?= $i ?>][<?= $d ?>]" class="form-control esci-demand-input" value="<?= esci_e($v) ?>" min="0" step="0.01" title="Quantidade exata de pessoas em <?= esci_e($dl) ?>. Deixe toda a linha em 0 para deixar a faixa livre"></td>
                                                    <?php endforeach; ?>
                                                    <td class="esci-nowrap">
                                                        <?php if ($ehLivre): ?>
                                                            <span class="esci-badge esci-badge-warn" title="Sem quantidade definida: usa a maior demanda do dia">Livre</span>
                                                        <?php endif; ?>
                                                        <button type="button" class="btn btn-default btn-xs esci-copy-row" title="Copiar domingo para todos os dias"><i class="fa fa-arrows-h"></i></button>
                                                        <button type="button" class="btn btn-default btn-xs esci-btn-danger esci-remove-faixa" title="Remover"><i class="fa fa-times"></i></button>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                                <template id="tpl-faixa-<?= $fid ?>">
                                    <tr class="esci-faixa-row">
                                        <td><input type="text" name="faixas[<?= $fid ?>][__IDX__][inicio]" class="form-control esci-time" value="00:00" maxlength="5" required></td>
                                        <td><input type="text" name="faixas[<?= $fid ?>][__IDX__][fim]" class="form-control esci-time" value="06:00" maxlength="5" required></td>
                                        <?php foreach ($dias as $d => $dl): ?>
                                            <td><input type="number" name="faixas[<?= $fid ?>][__IDX__][<?= $d ?>]" class="form-control esci-demand-input" value="0" min="0" step="0.01"></td>
                                        <?php endforeach; ?>
                                        <td class="esci-nowrap">
                                            <button type="button" class="btn btn-default btn-xs esci-copy-row" title="Copiar domingo para todos os dias"><i class="fa fa-arrows-h"></i></button>
                                            <button type="button" class="btn btn-default btn-xs esci-btn-danger esci-remove-faixa" title="Remover"><i class="fa fa-times"></i></button>
                                        </td>
                                    </tr>
                                </template>
                            </div>
                        <?php endforeach; ?>
                        </div>
                        <div class="esci-form-actions">
                            <button type="submit" class="btn btn-primary"><i class="fa fa-save"></i> Salvar demanda</button>
                            <a href="<?= esci_e($base . "/cenario.php?id=" . $id . "&tab=padroes") ?>" class="btn btn-default">Ir para padrões <i class="fa fa-arrow-right"></i></a>
                        </div>
                    </form>
                    <div class="esci-note">
                        <i class="fa fa-info-circle"></i>
                        Fora das faixas, vale a base da função (Postos/Pessoas). Dentro de uma faixa
                        preenchida, vale a <strong>quantidade exata</strong> informada, para cima ou para baixo.
                        Linha toda em zero fica <strong>livre</strong> e usa a maior demanda do dia. O sistema não soma base e faixa.
                    </div>
                <?php endif; ?>
            </div>

        <?php elseif ($tab === "padroes"): ?>
            <div class="esci-card">
                <div class="esci-card-title">
                    <span class="esci-kicker">Passo 4</span>
                    <h3>Padrões de escala</h3>
                    <p>O motor só gera padrões permitidos por função e compatíveis com a data do cenário. O gestor pode escolher 5x2, 12x36 ou os dois.</p>
                </div>
                <div class="esci-pattern-legend">
                    <div>
                        <h5><i class="fa fa-calendar-check-o"></i> 5x2</h5>
                        <p>Cinco dias de trabalho e dois de folga, que podem ser consecutivos ou não. Pode ser fixo (ex.: seg–sex) ou rotativo. Turnos de 8h (40h) ou 8h24 (42h, quando a base for 42h e houver acordo ativo). Quando a função também permite 12x36, o motor compara os dois regimes e escolhe o que melhor atende à demanda.</p>
                    </div>
                    <div>
                        <h5><i class="fa fa-clock-o"></i> 12x36</h5>
                        <p>12h de trabalho e 36h de descanso. Para cobrir todos os dias, o sistema considera uma equipe A/B de 2 pessoas por turno.</p>
                    </div>
                    <div>
                        <h5><i class="fa fa-history"></i> 6x1 legado</h5>
                        <p>Seis dias de trabalho e um de folga. Serve só para diagnóstico de cenários antigos; não é mais a regra geral após 16/12/2026.</p>
                    </div>
                </div>
                <?= esci_render_help_details(
                    "O que significa cada coluna?",
                    "<ul>"
                    . "<li><strong>Padrão:</strong> nome do modelo de escala.</li>"
                    . "<li><strong>Regime:</strong> 5x2, 12x36 ou 6x1.</li>"
                    . "<li><strong>Ciclo:</strong> quantos dias o padrão leva para repetir, com dias de trabalho e folga.</li>"
                    . "<li><strong>Horas/sem:</strong> média semanal por pessoa.</li>"
                    . "<li><strong>Turno:</strong> duração de cada jornada.</li>"
                    . "<li><strong>Intervalo:</strong> pausa intrajornada prevista.</li>"
                    . "<li><strong>Base legal:</strong> norma ou referência usada pelo padrão.</li>"
                    . "</ul>"
                ) ?>
                <div class="table-responsive">
                    <table class="table table-bordered esci-table">
                        <thead>
                            <tr>
                                <th title="Nome do modelo de escala">Padrão</th>
                                <th title="5x2, 12x36 ou 6x1">Regime</th>
                                <th title="Dias até o ciclo repetir">Ciclo</th>
                                <th title="Média de horas por semana e por pessoa">Horas/sem</th>
                                <th title="Duração de cada turno">Turno</th>
                                <th title="Pausa intrajornada">Intervalo</th>
                                <th title="Norma ou referência do padrão">Base legal</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($patroes as $p): ?>
                                <tr>
                                    <td><strong><?= esci_e($p["esci_tx_nome"]) ?></strong><br><small class="esci-muted"><?= esci_e($p["esci_tx_codigo"]) ?></small></td>
                                    <td><span class="esci-badge esci-badge-regime"><?= esci_e(esci_regime_label($p["esci_tx_regime"])) ?></span></td>
                                    <td><?= intval($p["esci_nb_cicloDias"]) ?> dias (<?= intval($p["esci_nb_diasTrabalho"]) ?> trab. / <?= intval($p["esci_nb_diasFolga"]) ?> folga)</td>
                                    <td><?= esci_e(rtrim(rtrim(number_format(floatval($p["esci_nb_horasSemana"]), 2, ',', ''), '0'), ',')) ?>h</td>
                                    <td><?= esci_e(rtrim(rtrim(number_format(floatval($p["esci_nb_duracao"]), 2, ',', ''), '0'), ',')) ?>h</td>
                                    <td><?= intval($p["esci_nb_intervaloMin"]) ?> min</td>
                                    <td><small><?= esci_e($p["esci_tx_baseLegal"]) ?></small></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <small class="esci-help">A coluna Intervalo mostra o padrão do modelo. No cálculo da proposta vale o campo <strong>Almoço/intervalo</strong> cadastrado na função.</small>

                <h4 class="esci-subtitle">Elegibilidade por função</h4>
                <p class="esci-muted">Os padrões permitidos são marcados na aba <strong>Funções</strong>. Aqui o sistema só mostra o reflexo no cenário.</p>
                <div class="table-responsive">
                    <table class="table table-bordered esci-table">
                        <thead><tr><th>Função</th><th title="Permitido na aba Funções">5x2</th><th title="Permitido na aba Funções">12x36</th><th title="Somente diagnóstico legado">6x1 (legado)</th><th>Leitura do cenário</th></tr></thead>
                        <tbody>
                            <?php foreach ($funcoes as $f): ?>
                                <tr>
                                    <td><strong><?= esci_e(esci_funcao_label($f)) ?></strong></td>
                                    <td><?= intval($f["esci_tx_permite5x2"]) ? '<span class="esci-badge esci-badge-ok">Sim</span>' : '<span class="esci-badge esci-badge-soft">Não</span>' ?></td>
                                    <td><?= intval($f["esci_tx_permite12x36"]) ? '<span class="esci-badge esci-badge-ok">Sim</span>' : '<span class="esci-badge esci-badge-soft">Não</span>' ?></td>
                                    <td><?= intval($f["esci_tx_permite6x1"]) ? '<span class="esci-badge esci-badge-warn">Sim</span>' : '<span class="esci-badge esci-badge-soft">Não</span>' ?></td>
                                    <td><small class="esci-muted">
                                        <?php if ($cenario["esci_dt_fim"] >= "2026-12-16"): ?>
                                            A partir de 16/12/2026, 6x1 não é regra geral. 5x2 e 12x36 seguem a base de <?= esci_e(esci_base_jornada_resumo($baseJornada, $base8h24Resumo)) ?>.
                                        <?php else: ?>
                                            Cenário anterior à EC 141/2026: 6x1 ainda pode ser simulado, mas deve ser migrado.
                                        <?php endif; ?>
                                    </small></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <div class="esci-note">
                    <i class="fa fa-shield"></i>
                    As regras aplicáveis são verificadas automaticamente. O resultado da validação aparece em
                    <strong>Resultado → Alertas da proposta</strong>, com os rótulos <strong>Erro</strong>,
                    <strong>Atenção</strong> e <strong>Informativo</strong>.
                </div>
            </div>

        <?php elseif ($tab === "resultado"): ?>
            <?php if (!$proposta): ?>
                <div class="esci-card">
                    <div class="esci-empty">
                        <i class="fa fa-calculator"></i>
                        <h4>Ainda não há proposta</h4>
                        <p>Confira a operação, as funções e a demanda. Depois o motor monta a escala sugerida.</p>
                        <form method="post" action="<?= esci_e($base . "/cenario.php?id=" . $id) ?>">
                            <input type="hidden" name="esci_acao" value="gerar_proposta">
                            <button type="submit" class="btn btn-success btn-lg"><i class="fa fa-cogs"></i> Gerar primeira proposta</button>
                        </form>
                    </div>
                </div>
            <?php else: ?>
                <?php
                $pid = intval($proposta["esci_nb_id"]);
                $turnos = esci_proposta_turnos($pid);
                $validacoes = esci_proposta_validacoes($pid);
                $resumo = esci_decode_json($proposta["esci_tx_resumo"], []);
                $escalaMinimaProposta = intval($proposta["esci_tx_escalaMinima"] ?? 0) === 1;
                ?>
                <?php if ($propostaDesatualizada): ?>
                    <div class="esci-alert esci-alert-warn">
                        <i class="fa fa-exclamation-triangle"></i>
                        <div>O cenário foi alterado depois desta proposta. Gere uma nova proposta para refletir os novos dados.</div>
                    </div>
                <?php endif; ?>
                <div class="esci-result-head">
                    <div>
                        <span class="esci-kicker">Resultado</span>
                        <h3>Proposta v<?= intval($proposta["esci_nb_versao"]) ?></h3>
                        <p class="esci-muted">Gerada em <?= esci_e(date('d/m/Y H:i', strtotime($proposta["esci_tx_dataCadastro"]))) ?> · <?= esci_e(esci_base_jornada_resumo($baseJornada, $base8h24Resumo)) ?> como base semanal</p>
                    </div>
                    <div class="esci-result-actions">
                        <form method="post" action="<?= esci_e($base . "/cenario.php?id=" . $id) ?>">
                            <input type="hidden" name="esci_acao" value="gerar_proposta">
                            <button type="submit" class="btn btn-success" title="Calcula uma nova versão da proposta com os dados atuais"><i class="fa fa-refresh"></i> Gerar nova proposta</button>
                        </form>
                        <button type="button" class="btn btn-default" onclick="window.print();"><i class="fa fa-print"></i> Imprimir</button>
                    </div>
                </div>

                <p class="esci-legend-line"><strong>Legenda rápida:</strong> <strong>Pessoas necessárias</strong> = escala + reserva; <strong>Cobertura</strong> = demanda atendida; <strong>Custo</strong> = estimativa com encargos.</p>
                <?= esci_render_help_details(
                    "O que significam os números?",
                    "<ul>"
                    . "<li><strong>Pessoas necessárias:</strong> pessoas físicas na escala + reserva para faltas/férias.</li>"
                    . "<li><strong>Reserva:</strong> pessoas extras para cobrir absenteísmo, férias e treinamento.</li>"
                    . "<li><strong>Cobertura:</strong> percentual da necessidade que a escala atende. Déficit são horas descobertas.</li>"
                    . "<li><strong>Custo mensal:</strong> estimativa com encargos, noturno e domingo/feriado. Não substitui a folha.</li>"
                    . "<li><strong>Carga semanal:</strong> soma de pessoas-hora necessárias por semana.</li>"
                    . "</ul>"
                ) ?>
                <div class="esci-metrics-grid">
                    <div class="esci-metric esci-metric-primary" title="Pessoas na escala + reserva para absenteísmo/férias">
                        <span>Pessoas necessárias</span>
                        <strong><?= intval($proposta["esci_nb_headcountTotal"]) ?></strong>
                        <small><?= intval($proposta["esci_nb_headcountBase"]) ?> na escala + <?= intval($proposta["esci_nb_headcountReserva"]) ?> reserva</small>
                    </div>
                    <div class="esci-metric" title="Percentual da necessidade atendida pela escala">
                        <span>Cobertura da demanda</span>
                        <strong><?= number_format(floatval($proposta["esci_nb_cobertura"]), 1, ',', '') ?>%</strong>
                        <small><?= number_format(floatval($proposta["esci_nb_deficitHoras"]), 1, ',', '') ?>h de déficit</small>
                    </div>
                    <div class="esci-metric" title="Estimativa com encargos, noturno e domingo/feriado">
                        <span>Custo mensal estimado</span>
                        <strong>R$ <?= number_format(floatval($proposta["esci_nb_custoTotal"]), 0, ',', '.') ?></strong>
                        <small>R$ <?= number_format(floatval($proposta["esci_nb_custoBase"]), 0, ',', '.') ?> base + reserva</small>
                    </div>
                    <div class="esci-metric" title="Soma de pessoas-hora necessárias por semana">
                        <span>Carga semanal (pessoas-hora)</span>
                        <strong><?= number_format(array_sum($resumo["horas_funcao"] ?? []), 1, ',', '') ?>h</strong>
                        <small>demanda total de pessoas-hora</small>
                    </div>
                </div>

                <div class="esci-integration-callout">
                    <div>
                        <strong><i class="fa fa-calendar"></i> Escala mensal com impressão</strong>
                        <p>
                            <?php if ($gerarCadastro): ?>
                                O modo <strong>todo o cadastro em 5x2</strong> está ligado. A aba mensal usa <?= intval($integracaoResumo["elegiveis_5x2"] ?? 0) ?> funcionário(s) de todos os setores, exceto <?= intval($integracaoResumo["motoristas"] ?? 0) ?> motorista(s), sem criar fictícios.
                            <?php elseif ($integrarCadastro && intval($integracaoResumo["compativeis"] ?? 0) > 0): ?>
                                A integração está ligada. A aba mensal usa até <?= intval($integracaoResumo["compativeis"] ?? 0) ?> funcionário(s) do cadastro e completa o restante com fictícios.
                            <?php elseif ($integrarCadastro): ?>
                                A integração está ligada, mas não há funcionário compatível com as funções atuais. A escala mensal será 100% fictícia.
                            <?php else: ?>
                                A integração com o cadastro está desligada. Você pode ativá-la em <a href="<?= esci_e($base . "/cenario.php?id=" . $id . "&tab=operacao") ?>"><strong>Operação</strong></a> para usar nomes e horários reais.
                            <?php endif; ?>
                        </p>
                    </div>
                    <a href="<?= esci_e($base . "/cenario.php?id=" . $id . "&tab=mensal") ?>" class="btn btn-primary"><i class="fa fa-calendar"></i> Abrir escala mensal</a>
                </div>

                <div class="esci-card">
                    <div class="esci-card-title">
                        <span class="esci-kicker">Proposta</span>
                        <h3>Escala nominal sugerida</h3>
                        <p>Esta é a proposta semanal. A escala mensal com funcionários reais, feriados, férias e impressão fica na aba <strong>Escala mensal</strong>.</p>
                    </div>
                    <?= esci_render_escala_nominal($turnos, $funcoes) ?>
                </div>

                <div class="esci-card esci-alerts-card">
                    <div class="esci-card-title">
                        <span class="esci-kicker">Conformidade</span>
                        <h3>Alertas da proposta</h3>
                    </div>
                    <p class="esci-legend-line"><strong>Legenda rápida:</strong> <strong>Erro</strong> = corrigir antes de usar; <strong>Atenção</strong> = revisar/validar; <strong>Informativo</strong> = observação.</p>
                    <?= esci_render_help_details(
                        "Como ler os alertas",
                        "<p><strong>Erro:</strong> impede considerar a escala válida; corrija antes de usar.</p>"
                        . "<p><strong>Atenção:</strong> ponto que precisa de revisão ou validação jurídica (ex.: 12x36 sem CCT).</p>"
                        . "<p><strong>Informativo:</strong> observação ou boa prática (ex.: conferir as duas folgas).</p>"
                    ) ?>
                    <?= esci_render_validacoes($validacoes) ?>
                </div>

                <div class="esci-card esci-method-card">
                    <div class="esci-card-title">
                        <span class="esci-kicker">Transparência</span>
                        <h3>Como o cálculo foi feito</h3>
                    </div>
                    <div class="esci-explainer">
                        <div>
                            <h4><i class="fa fa-calculator"></i> Necessidade</h4>
                            <p>O sistema usa a base de cada função: <strong>Pessoas &gt; Postos &gt; mínimo automático</strong>.
                                <?php if ($escalaMinimaProposta): ?>
                                    A flag <strong>Ignorar demanda detalhada</strong> estava marcada; as faixas não foram consideradas.
                                <?php else: ?>
                                    Faixas preenchidas definem a <strong>quantidade exata</strong> do horário e prevalecem sobre a base. Faixas com todos os dias em zero ficam <strong>livres</strong> e recebem a maior demanda do dia. O sistema não soma base e faixa.
                                <?php endif; ?>
                            </p>
                            <p>A gerência sem base explícita e sem faixas usa 1 pessoa no horário administrativo padrão (08–18, seg–sex). O horário do turno é a <strong>presença</strong> (ex.: 08–18). O almoço/intervalo é descontado das <strong>horas efetivas</strong> e do custo (ex.: 10h de presença − 2h de almoço = 8h efetivas); a escala nominal usa a presença. Os turnos só são gerados se cabem inteiros no <strong>horário de funcionamento</strong> da operação e da função em todos os dias em que trabalham.</p>
                        </div>
                        <div>
                            <h4><i class="fa fa-users"></i> Headcount</h4>
                            <p>O motor compara 5x2, 12x36, 6x1 e combinações entre eles. Prioriza cobrir 100% da demanda e o menor número de pessoas; custo e sobrecobertura só desempatam. O 12x36 é tratado como uma equipe de 2 pessoas (A/B) por turno de 12h.</p>
                            <p>O headcount considera turnos inteiros e as folgas que precisam ser cobertas. A reserva é calculada sobre o headcount da escala para cobrir absenteísmo/férias.</p>
                        </div>
                        <div>
                            <h4><i class="fa fa-shield"></i> Limites</h4>
                            <p>O cenário usa <?= esci_e(esci_base_jornada_resumo($baseJornada, $base8h24Resumo)) ?>. 8h24 só entra na base 42h e com CCT/decisão judicial marcada.</p>
                            <p>Se a função permitir 5x2 e 12x36, o motor compara os dois regimes e escolhe o que melhor atende à demanda, evitando excesso de pessoas nos horários com quantidade exata.</p>
                            <p>12x36 tem média de 42h; após 16/12/2027 o teto de 40h exige adequação e validação específica.</p>
                        </div>
                    </div>
                    <div class="esci-note">
                        <i class="fa fa-exclamation-triangle"></i>
                        Esta é uma <strong>sugestão de dimensionamento</strong>, não uma escala publicada. O módulo não altera
                        `parametro`, `escala` ou o ponto. A validação jurídica e a negociação com o sindicato são indispensáveis.
                    </div>
                </div>
            <?php endif; ?>
        <?php elseif ($tab === "mensal"): ?>
            <?php
            $modoCadastro = $gerarCadastro;
            $podeMontarMes = $modoCadastro || $proposta;
            ?>
            <?php if (!$podeMontarMes): ?>
                <div class="esci-card">
                    <div class="esci-empty">
                        <i class="fa fa-calendar"></i>
                        <h4>Ainda não há proposta para montar o mês</h4>
                        <p>Gere a proposta semanal ou ative o modo <strong>Todo o cadastro em 5x2</strong> na aba Operação. Esse modo não precisa de proposta e usa os funcionários já cadastrados.</p>
                        <form method="post" action="<?= esci_e($base . "/cenario.php?id=" . $id) ?>">
                            <input type="hidden" name="esci_acao" value="gerar_proposta">
                            <input type="hidden" name="destino" value="mensal">
                            <button type="submit" class="btn btn-success btn-lg"><i class="fa fa-cogs"></i> Gerar proposta</button>
                        </form>
                        <p class="esci-muted" style="margin-top: 12px;">
                            <a href="<?= esci_e($base . "/cenario.php?id=" . $id . "&tab=operacao") ?>">Voltar para Operação e ligar o modo cadastro</a>
                        </p>
                    </div>
                </div>
            <?php else: ?>
                <?php
                $mesInicio = new DateTime(date("Y-m-01", strtotime($cenario["esci_dt_inicio"])));
                $mesFim = new DateTime(date("Y-m-01", strtotime($cenario["esci_dt_fim"])));
                $meses = [];
                for ($m = clone $mesInicio; $m <= $mesFim; $m->modify("+1 month")) {
                    $meses[] = $m->format("Y-m");
                }
                if (empty($meses)) {
                    $meses[] = $mesInicio->format("Y-m");
                }
                $mesSel = strval($_GET["mes"] ?? $meses[0]);
                if (!in_array($mesSel, $meses, true)) {
                    $mesSel = $meses[0];
                }
                $indiceMes = intval(array_search($mesSel, $meses, true));

                if ($modoCadastro) {
                    $mensal = esci_montar_escala_cadastro_mensal(
                        $cenario,
                        $integracaoResumo["funcionarios"] ?? [],
                        $mesSel,
                        $integracaoResumo,
                        $operacao
                    );
                    $origemMensal = "cadastro 5x2";
                } else {
                    $pid = intval($proposta["esci_nb_id"]);
                    $turnos = esci_proposta_turnos($pid);
                    $mensal = esci_montar_escala_mensal(
                        $cenario,
                        $funcoes,
                        $turnos,
                        $mesSel,
                        $integrarCadastro,
                        $integracaoResumo["funcionarios"] ?? null,
                        null,
                        $operacao
                    );
                    $origemMensal = "proposta v" . intval($proposta["esci_nb_versao"]) . ($propostaDesatualizada ? " (desatualizada)" : "");
                }
                ?>
                <div class="esci-card esci-monthly-card">
                    <div class="esci-monthly-top">
                        <div>
                            <span class="esci-kicker"><?= $modoCadastro ? "Escala mensal — todo o cadastro em 5x2" : "Escala mensal" ?></span>
                            <h3><?= esci_e($mensal["mes_label"]) ?> · <?= esci_e($cenario["esci_tx_nome"]) ?></h3>
                            <p class="esci-muted">
                                <?= esci_e($cenario["empr_tx_nome"] ?? "Empresa") ?> ·
                                <?= esci_e(esci_data_br($mensal["inicio"])) ?> a <?= esci_e(esci_data_br($mensal["fim"])) ?> ·
                                <?php if (!$modoCadastro): ?>
                                    <?= esci_e(esci_base_jornada_resumo($baseJornada, $base8h24Resumo)) ?> como base semanal ·
                                <?php endif; ?>
                                <?= esci_e($origemMensal) ?> ·
                                emitido em <?= date("d/m/Y H:i") ?>
                            </p>
                        </div>
                        <div class="esci-monthly-toolbar">
                            <?php if ($indiceMes > 0): ?>
                                <a class="btn btn-default btn-sm" href="<?= esci_e($base . "/cenario.php?id=" . $id . "&tab=mensal&mes=" . $meses[$indiceMes - 1]) ?>" title="Mês anterior"><i class="fa fa-chevron-left"></i></a>
                            <?php endif; ?>
                            <span class="esci-monthly-month"><?= esci_e($mensal["mes_label"]) ?></span>
                            <?php if ($indiceMes < count($meses) - 1): ?>
                                <a class="btn btn-default btn-sm" href="<?= esci_e($base . "/cenario.php?id=" . $id . "&tab=mensal&mes=" . $meses[$indiceMes + 1]) ?>" title="Próximo mês"><i class="fa fa-chevron-right"></i></a>
                            <?php endif; ?>
                            <button type="button" class="btn btn-danger btn-sm" onclick="window.print(); return false;"><i class="fa fa-print"></i> Imprimir</button>
                            <button type="button" class="btn btn-success btn-sm" onclick="esciExportTables('.esci-monthly', 'escala_mensal_<?= esci_e($mesSel) ?>.csv'); return false;"><i class="fa fa-file-excel-o"></i> CSV</button>
                        </div>
                    </div>

                    <?php if (!$modoCadastro && $propostaDesatualizada): ?>
                        <div class="esci-alert esci-alert-warn">
                            <i class="fa fa-exclamation-triangle"></i>
                            <div>
                                O cenário foi alterado depois desta proposta. Gere uma nova proposta para atualizar a escala mensal.
                                <form method="post" action="<?= esci_e($base . "/cenario.php?id=" . $id) ?>" style="margin-top: 8px;">
                                    <input type="hidden" name="esci_acao" value="gerar_proposta">
                                    <input type="hidden" name="destino" value="mensal">
                                    <input type="hidden" name="mes" value="<?= esci_e($mesSel) ?>">
                                    <button type="submit" class="btn btn-warning btn-sm"><i class="fa fa-refresh"></i> Gerar nova proposta</button>
                                </form>
                            </div>
                        </div>
                    <?php endif; ?>

                    <?php if ($modoCadastro): ?>
                        <?php if (intval($integracaoResumo["elegiveis_5x2"] ?? 0) === 0): ?>
                            <div class="esci-alert esci-alert-warn">
                                <i class="fa fa-exclamation-triangle"></i>
                                <div>
                                    Nenhum funcionário ativo fora dos motoristas foi encontrado neste cadastro.
                                    <a href="<?= esci_e($base . "/cenario.php?id=" . $id . "&tab=operacao") ?>">Revisar opções</a>.
                                </div>
                            </div>
                        <?php endif; ?>
                    <?php elseif (!$integrarCadastro): ?>
                        <div class="esci-alert esci-alert-info">
                            <i class="fa fa-info-circle"></i>
                            <div>
                                A integração com o cadastro está desligada; a grade abaixo mostra apenas nomes fictícios.
                                <a href="<?= esci_e($base . "/cenario.php?id=" . $id . "&tab=operacao") ?>">Ligar em Operação</a>.
                            </div>
                        </div>
                    <?php elseif (intval($integracaoResumo["compativeis"] ?? 0) === 0): ?>
                        <div class="esci-alert esci-alert-warn">
                            <i class="fa fa-exclamation-triangle"></i>
                            <div>
                                A integração está ligada, mas nenhum funcionário tem Ocupação/Cargo compatível com as funções atuais.
                                A escala mensal foi completada com nomes fictícios.
                                <a href="<?= esci_e($base . "/cenario.php?id=" . $id . "&tab=funcoes") ?>">Revisar funções</a>.
                            </div>
                        </div>
                    <?php endif; ?>

                    <?= esci_render_escala_mensal($mensal) ?>
                </div>
            <?php endif; ?>
        <?php endif; ?>

    </div>
</div>

<?php rodape(); ?>
