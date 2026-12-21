<?php
/**
 * Renderização de partes da proposta.
 */

if (!function_exists('esci_dias_label')) {
    function esci_dias_label(string $dias): string
    {
        $mapa = esci_dias_semana();
        $partes = array_values(array_filter(array_map('intval', explode(',', $dias)), function ($d) {
            return $d >= 0 && $d <= 6;
        }));
        sort($partes);
        if (count($partes) === 7) {
            return "Todos os dias";
        }
        $labels = [];
        foreach ($partes as $d) {
            $labels[] = $mapa[$d] ?? $d;
        }
        return implode(", ", $labels);
    }
}

if (!function_exists('esci_regime_label')) {
    function esci_regime_label(string $regime): string
    {
        $mapa = [
            "5x2" => "5x2",
            "12x36" => "12x36",
            "6x1" => "6x1 (legado)",
        ];
        return $mapa[$regime] ?? $regime;
    }
}

if (!function_exists('esci_render_heatmap')) {
    function esci_render_heatmap(array $resumo, array $funcoes): string
    {
        $reqAll = is_array($resumo["req"] ?? null) ? $resumo["req"] : [];
        $covAll = is_array($resumo["cov"] ?? null) ? $resumo["cov"] : [];
        $dias = esci_dias_semana();
        $blocos = [
            ["ini" => 0, "fim" => 6, "label" => "00–03"],
            ["ini" => 6, "fim" => 12, "label" => "03–06"],
            ["ini" => 12, "fim" => 18, "label" => "06–09"],
            ["ini" => 18, "fim" => 24, "label" => "09–12"],
            ["ini" => 24, "fim" => 30, "label" => "12–15"],
            ["ini" => 30, "fim" => 36, "label" => "15–18"],
            ["ini" => 36, "fim" => 42, "label" => "18–21"],
            ["ini" => 42, "fim" => 48, "label" => "21–24"],
        ];

        $html = '<div class="esci-heatmap-legend">'
            . '<span><i class="esci-legend-dot esci-heat-ok"></i> escalado cobre</span>'
            . '<span><i class="esci-legend-dot esci-heat-warn"></i> falta cobertura</span>'
            . '<span><i class="esci-legend-dot esci-heat-over"></i> sobra cobertura</span>'
            . '<span class="esci-muted">Cada coluna é um bloco de 3h. O número é a maior demanda do bloco.</span>'
            . '</div>';

        foreach ($funcoes as $f) {
            $fid = intval($f["esci_nb_id"]);
            $req = $reqAll[$fid] ?? ($reqAll[(string)$fid] ?? null);
            $cov = $covAll[$fid] ?? ($covAll[(string)$fid] ?? null);
            if (!is_array($req) || !is_array($cov)) {
                continue;
            }
            $html .= '<div class="esci-heatmap-block">'
                . '<h5><i class="fa fa-users"></i> ' . esci_e(esci_funcao_label($f)) . '</h5>'
                . '<div class="table-responsive"><table class="table table-bordered esci-heatmap"><thead><tr>'
                . '<th>Dia</th><th>Indicador</th>';
            foreach ($blocos as $b) {
                $html .= '<th title="Maior demanda do bloco de 3h">' . esci_e($b["label"]) . '</th>';
            }
            $html .= '</tr></thead><tbody>';
            for ($d = 0; $d < 7; $d++) {
                $valores = [];
                foreach ($blocos as $b) {
                    $maxReq = 0.0;
                    $maxCov = 0.0;
                    for ($i = $b["ini"]; $i < $b["fim"]; $i++) {
                        $idx = $d * 48 + $i;
                        $maxReq = max($maxReq, floatval($req[$idx] ?? 0));
                        $maxCov = max($maxCov, floatval($cov[$idx] ?? 0));
                    }
                    $valores[] = ["req" => $maxReq, "cov" => $maxCov];
                }

                $html .= '<tr class="esci-heat-need-row">'
                    . '<th rowspan="2" class="esci-heat-day">' . esci_e($dias[$d]) . '</th>'
                    . '<th class="esci-heat-indicator">Precisa</th>';
                foreach ($valores as $v) {
                    if ($v["req"] <= 0 && $v["cov"] <= 0) {
                        $html .= '<td class="esci-heat-empty" title="Sem demanda neste bloco">—</td>';
                    } else {
                        $html .= '<td class="esci-heat-need" title="Maior demanda do bloco: ' . esci_e(rtrim(rtrim(number_format($v["req"], 1, ',', ''), '0'), ',')) . '">'
                            . esci_e(rtrim(rtrim(number_format($v["req"], 1, ',', ''), '0'), ','))
                            . '</td>';
                    }
                }
                $html .= '</tr>';

                $html .= '<tr class="esci-heat-have-row">'
                    . '<th class="esci-heat-indicator">Escalado</th>';
                foreach ($valores as $v) {
                    if ($v["req"] <= 0 && $v["cov"] <= 0) {
                        $html .= '<td class="esci-heat-empty" title="Sem demanda neste bloco">—</td>';
                        continue;
                    }
                    $classe = "esci-heat-ok";
                    if ($v["cov"] + 0.01 < $v["req"]) {
                        $classe = "esci-heat-warn";
                    } elseif ($v["cov"] > $v["req"] + 1.01) {
                        $classe = "esci-heat-over";
                    }
                    $sobra = $v["cov"] - $v["req"];
                    $titulo = "Necessário: " . rtrim(rtrim(number_format($v["req"], 1, ',', ''), '0'), ',')
                        . " | Escalado: " . rtrim(rtrim(number_format($v["cov"], 1, ',', ''), '0'), ',')
                        . " | " . ($sobra >= 0 ? "Sobra: " : "Déficit: ") . rtrim(rtrim(number_format(abs($sobra), 1, ',', ''), '0'), ',');
                    $html .= '<td class="' . $classe . '" title="' . esci_e($titulo) . '">'
                        . esci_e(rtrim(rtrim(number_format($v["cov"], 1, ',', ''), '0'), ','))
                        . '</td>';
                }
                $html .= '</tr>';
            }
            $html .= '</tbody></table></div></div>';
        }

        return $html;
    }
}

if (!function_exists('esci_render_turnos')) {
    function esci_render_turnos(array $turnos): string
    {
        if (empty($turnos)) {
            return '<div class="esci-empty esci-empty-small"><i class="fa fa-info-circle"></i> Nenhum turno sugerido.</div>';
        }
        $html = '<div class="table-responsive"><table class="table table-striped esci-table">'
            . '<thead><tr>'
            . '<th title="Função à qual o turno pertence">Função</th>'
            . '<th title="5x2, 12x36 ou 6x1">Padrão</th>'
            . '<th title="Dias em que o turno se repete">Dias</th>'
            . '<th title="Horário de início e fim do turno (presença)">Horário</th>'
            . '<th title="Tempo de almoço/intervalo dentro do turno">Almoço</th>'
            . '<th title="Quantidade de turnos iguais">Vagas</th>'
            . '<th title="Pessoas físicas no turno; 12x36 usa equipe A/B">Pessoas</th>'
            . '<th title="Soma de horas efetivas por semana (sem almoço)">Horas/sem</th>'
            . '<th title="Estimativa mensal do grupo, com encargos e adicionais">Custo/mês</th>'
            . '</tr></thead><tbody>';
        foreach ($turnos as $t) {
            $detalhe = esci_decode_json($t["esci_tx_detalhe"] ?? "{}", []);
            $inicio = intval($t["esci_nb_inicioMin"]);
            $fim = intval($t["esci_nb_fimMin"]);
            $intervalo = intval($detalhe["intervalo"] ?? 0);
            $html .= '<tr>'
                . '<td><strong>' . esci_e($t["esci_tx_funcao"]) . '</strong></td>'
                . '<td><span class="esci-badge esci-badge-regime">' . esci_e(esci_regime_label($t["esci_tx_regime"])) . '</span></td>'
                . '<td>' . esci_e(esci_dias_label($t["esci_tx_dias"])) . '</td>'
                . '<td>' . esci_e(esci_min_to_time($inicio)) . '–' . esci_e(esci_min_to_time($fim)) . '</td>'
                . '<td>' . ($intervalo > 0 ? intval($intervalo) . ' min' : '—') . '</td>'
                . '<td>' . intval($t["esci_nb_vagas"]) . '</td>'
                . '<td><strong>' . intval($t["esci_nb_headcount"]) . '</strong></td>'
                . '<td>' . esci_e(rtrim(rtrim(number_format(floatval($t["esci_nb_horasSemana"]), 1, ',', ''), '0'), ',')) . 'h</td>'
                . '<td>R$ ' . number_format(floatval($t["esci_nb_custoMes"]), 2, ',', '.') . '</td>'
                . '</tr>';
        }
        $html .= '</tbody></table></div>';
        return $html;
    }
}

if (!function_exists('esci_render_escala_nominal')) {
    /**
     * Expande os turnos agregados em uma escala nominal com nomes fictícios.
     * Para 12x36, cada vaga gera 2 pessoas (A/B) em dias alternados.
     */
    function esci_render_escala_nominal(array $turnos, array $funcoes): string
    {
        if (empty($turnos)) {
            return '<div class="esci-empty esci-empty-small"><i class="fa fa-calendar-o"></i> Nenhuma escala gerada.</div>';
        }

        $dias = esci_dias_semana();
        $porFuncao = [];
        foreach ($turnos as $t) {
            $fid = intval($t["esci_nb_funcao"]);
            $porFuncao[$fid][] = $t;
        }

        $ordem = [];
        foreach ($funcoes as $f) {
            $fid = intval($f["esci_nb_id"]);
            if (isset($porFuncao[$fid])) {
                $ordem[$fid] = $f;
            }
        }
        foreach ($porFuncao as $fid => $lista) {
            if (!isset($ordem[$fid])) {
                $ordem[$fid] = ["esci_nb_id" => $fid, "esci_tx_nome" => $lista[0]["esci_tx_funcao"] ?? "Função"];
            }
        }

        $nomeSeq = 1;
        $html = '<p class="esci-legend-line"><strong>Legenda:</strong> nomes fictícios; cada célula mostra o horário de presença. <strong>Folga</strong> é dia de descanso. Horas/sem são efetivas (sem almoço). <strong>Domingos (4 sem)</strong> indica as semanas em que a pessoa folga no domingo no rodízio.</p>';

        foreach ($ordem as $fid => $f) {
            $funcionarios = [];
            foreach ($porFuncao[$fid] as $t) {
                $detalhe = esci_decode_json($t["esci_tx_detalhe"] ?? "{}", []);
                $regime = strval($t["esci_tx_regime"]);
                $inicio = intval($t["esci_nb_inicioMin"]);
                $fim = intval($t["esci_nb_fimMin"]);
                $intervalo = intval($detalhe["intervalo"] ?? 0);
                $efetiva = floatval($detalhe["duracao_efetiva"] ?? $detalhe["duracao"] ?? 0);
                $baseDias = array_values(array_filter(array_map("intval", explode(",", strval($t["esci_tx_dias"]))), function ($d) {
                    return $d >= 0 && $d <= 6;
                }));
                $qtdVagas = max(1, intval($t["esci_nb_vagas"]));
                $headcount = max(0, intval($t["esci_nb_headcount"]));

                if ($regime === "12x36") {
                    for ($v = 0; $v < $qtdVagas; $v++) {
                        $a = [];
                        $b = [];
                        for ($d = 0; $d < 7; $d++) {
                            if (($d + $v) % 2 === 0) {
                                $a[] = $d;
                            } else {
                                $b[] = $d;
                            }
                        }
                        $funcionarios[] = ["dias" => $a, "inicio" => $inicio, "fim" => $fim, "intervalo" => $intervalo, "efetiva" => $efetiva, "regime" => $regime];
                        $funcionarios[] = ["dias" => $b, "inicio" => $inicio, "fim" => $fim, "intervalo" => $intervalo, "efetiva" => $efetiva, "regime" => $regime];
                    }
                } else {
                    $qtd = $headcount > 0 ? $headcount : $qtdVagas;
                    for ($i = 0; $i < $qtd; $i++) {
                        $funcionarios[] = ["dias" => $baseDias, "inicio" => $inicio, "fim" => $fim, "intervalo" => $intervalo, "efetiva" => $efetiva, "regime" => $regime];
                    }
                }
            }

            if (empty($funcionarios)) {
                continue;
            }
            $tem12x36 = false;
            foreach ($funcionarios as $emp) {
                if (strval($emp["regime"]) === "12x36") {
                    $tem12x36 = true;
                    break;
                }
            }

            // Rodízio de domingos em 4 semanas. Para 5x2, os nomes giram
            // entre os padrões do mesmo turno; a cobertura semanal não muda.
            $domingosPorFuncionario = [];
            $gruposTurno = [];
            foreach ($funcionarios as $idx => $emp) {
                $regime = strval($emp["regime"]);
                if ($regime === "12x36") {
                    $trabalhaDomingo = in_array(0, $emp["dias"], true);
                    $domingosPorFuncionario[$idx] = $trabalhaDomingo ? [2, 4] : [1, 3];
                    continue;
                }
                $chave = $emp["inicio"] . "-" . $emp["fim"];
                $gruposTurno[$chave][] = $idx;
            }
            foreach ($gruposTurno as $indices) {
                $padroes = [];
                foreach ($indices as $idx) {
                    $padroes[] = $funcionarios[$idx]["dias"];
                }
                $n = count($padroes);
                foreach ($indices as $pos => $idx) {
                    $semanas = [];
                    for ($w = 0; $w < 4; $w++) {
                        $padrao = $padroes[($pos + $w) % $n];
                        if (!in_array(0, $padrao, true)) {
                            $semanas[] = $w + 1;
                        }
                    }
                    $domingosPorFuncionario[$idx] = $semanas;
                }
            }

            $html .= '<div class="esci-roster-block">'
                . '<h5><i class="fa fa-users"></i> ' . esci_e(esci_funcao_label($f)) . ' <span class="esci-muted">(' . count($funcionarios) . ' pessoa(s))</span></h5>'
                . '<p class="esci-help">A grade abaixo é a semana 1. A coluna <strong>Domingos (4 sem)</strong> mostra em quais das próximas 4 semanas cada pessoa folga no domingo pelo rodízio.</p>'
                . '<div class="table-responsive"><table class="table table-bordered esci-roster"><thead><tr>'
                . '<th>Funcionário</th><th>Regime</th><th>Horário</th><th title="Tempo de almoço/intervalo descontado da jornada efetiva">Almoço/intervalo</th><th>Horas/sem</th>';
            foreach ($dias as $dl) {
                $html .= '<th>' . esci_e($dl) . '</th>';
            }
            $html .= '<th>Folgas</th><th title="Semanas em que folga no domingo no rodízio de 4 semanas">Domingos (4 sem)</th></tr></thead><tbody>';

            foreach ($funcionarios as $idx => $emp) {
                $trabalha = array_fill(0, 7, false);
                foreach ($emp["dias"] as $d) {
                    $trabalha[intval($d)] = true;
                }
                $folgas = [];
                for ($d = 0; $d < 7; $d++) {
                    if (!$trabalha[$d]) {
                        $folgas[] = $dias[$d];
                    }
                }
                $plantões = count($emp["dias"]);
                $horasSemana = $plantões * $emp["efetiva"];
                $horasMedia = $emp["regime"] === "12x36" ? 3.5 * $emp["efetiva"] : $horasSemana;
                $horario = esci_min_to_time($emp["inicio"]) . "–" . esci_min_to_time($emp["fim"]);

                $html .= '<tr>'
                    . '<td class="esci-roster-name"><strong>Funcionário ' . str_pad(strval($nomeSeq), 2, "0", STR_PAD_LEFT) . '</strong><br><small class="esci-muted">' . esci_e(esci_funcao_label($f)) . '</small></td>'
                    . '<td><span class="esci-badge esci-badge-regime">' . esci_e(esci_regime_label($emp["regime"])) . '</span></td>'
                    . '<td><strong>' . esci_e($horario) . '</strong></td>'
                    . '<td>' . ($emp["intervalo"] > 0 ? intval($emp["intervalo"]) . ' min' : '—') . '</td>'
                    . '<td><strong>' . esci_e(rtrim(rtrim(number_format($horasSemana, 1, ',', ''), '0'), ',')) . 'h</strong>'
                    . ($emp["regime"] === "12x36" ? '<br><small class="esci-muted">média ' . esci_e(rtrim(rtrim(number_format($horasMedia, 1, ',', ''), '0'), ',')) . 'h</small>' : '')
                    . '</td>';
                for ($d = 0; $d < 7; $d++) {
                    if ($trabalha[$d]) {
                        $html .= '<td class="esci-roster-work" title="' . esci_e($horario . ' · almoço ' . $emp["intervalo"] . ' min') . '">' . esci_e($horario) . '</td>';
                    } else {
                        $html .= '<td class="esci-roster-off">Folga</td>';
                    }
                }
                $semanasDom = $domingosPorFuncionario[$idx] ?? [];
                if (count($semanasDom) >= 4) {
                    $textoDomingos = "Todas";
                } elseif (empty($semanasDom)) {
                    $textoDomingos = "—";
                } else {
                    $textoDomingos = implode(", ", array_map(function ($w) { return "S" . $w; }, $semanasDom));
                }
                $html .= '<td>' . esci_e(implode(", ", $folgas)) . '</td>'
                    . '<td><strong>' . esci_e($textoDomingos) . '</strong></td></tr>';
                $nomeSeq++;
            }

            $html .= '</tbody></table></div>';
            if ($tem12x36) {
                $viradas = [];
                foreach ($funcionarios as $emp) {
                    if (strval($emp["regime"]) !== "12x36") {
                        continue;
                    }
                    $ini = intval($emp["inicio"]);
                    $fim = intval($emp["fim"]);
                    if ($ini > $fim && $fim > 0) {
                        $viradas[$ini . "-" . $fim] = [$ini, $fim];
                    }
                }
                $textoVirada = "";
                if (!empty($viradas)) {
                    $exemplos = [];
                    foreach ($viradas as $par) {
                        $iniTxt = esci_min_to_time($par[0]);
                        $fimTxt = esci_min_to_time($par[1]);
                        $exemplos[] = "o turno de sábado <strong>" . esci_e($iniTxt) . "–" . esci_e($fimTxt) . "</strong> cobre domingo <strong>00:00–" . esci_e($fimTxt) . "</strong>; o de domingo cobre segunda <strong>00:00–" . esci_e($fimTxt) . "</strong>";
                    }
                    $textoVirada = " Turnos que atravessam a meia-noite aparecem no dia em que começam: " . implode("; ", $exemplos) . ".";
                }
                $html .= '<p class="esci-legend-line"><strong>12x36:</strong> a grade é a semana 1; cada pessoa trabalha em dias alternados (3 ou 4 plantões, média de 3,5).' . $textoVirada . ' Para o DSR, a madrugada de domingo conta como trabalho de domingo e deve ser validada. Na semana 2, as equipes A/B se invertem.</p>';
            }
            $html .= '</div>';
        }

        return $html;
    }
}

if (!function_exists('esci_render_escala_mensal')) {
    /**
     * Grade mensal com nomes reais, nomes fictícios e situações do dia.
     */
    function esci_render_escala_mensal(array $mensal): string
    {
        if (empty($mensal["funcoes"])) {
            return '<div class="esci-empty esci-empty-small"><i class="fa fa-calendar-o"></i> Nenhuma pessoa na escala mensal. Verifique o cadastro, as funções e a proposta.</div>';
        }

        $resumo = $mensal["resumo"] ?? [];
        $modoCadastro = strval($mensal["modo"] ?? "") === "cadastro";
        $html = '<div class="esci-monthly-summary">'
            . '<div><span>Pessoas</span><strong>' . intval($resumo["pessoas"] ?? 0) . '</strong></div>'
            . '<div><span>Cadastro</span><strong>' . intval($resumo["reais"] ?? 0) . '</strong></div>'
            . '<div><span>Fictícios</span><strong>' . intval($resumo["ficticios"] ?? 0) . '</strong></div>'
            . '<div><span>Horas previstas</span><strong>' . esci_e(esci_min_para_hhmm($resumo["horas_min"] ?? 0)) . '</strong></div>'
            . '<div><span>Folgas quinzenais</span><strong>' . intval($resumo["ajustes_quinzenais"] ?? 0) . '</strong></div>';
        if (intval($resumo["motoristas_incluidos"] ?? 0) > 0) {
            $html .= '<div><span>Motoristas incluídos</span><strong>' . intval($resumo["motoristas_incluidos"]) . '</strong></div>';
        }
        $html .= '</div>';

        $html .= '<p class="esci-legend-line"><strong>Legenda:</strong> '
            . '<span class="esci-monthly-key esci-monthly-key-work">05:00<br>13:20</span> trabalho no horário indicado · '
            . '<span class="esci-monthly-key esci-monthly-key-off">—</span> folga · '
            . '<span class="esci-monthly-key esci-monthly-key-quinzenal">FQ</span> folga quinzenal de domingo · '
            . '<span class="esci-monthly-key esci-monthly-key-ferias">FÉRIAS</span> · '
            . '<span class="esci-monthly-key esci-monthly-key-abono">ABONO</span>. '
            . 'Domingos e feriados aparecem destacados no cabeçalho.</p>';

        foreach ($mensal["funcoes"] as $bloco) {
            $funcao = $bloco["funcao"];
            $pessoas = $bloco["pessoas"];
            if (empty($pessoas)) {
                continue;
            }
            $fid = intval($funcao["esci_nb_id"]);
            $qtdReal = 0;
            $qtdFake = 0;
            foreach ($pessoas as $pessoa) {
                if (($pessoa["tipo"] ?? "") === "cadastro") {
                    $qtdReal++;
                } else {
                    $qtdFake++;
                }
            }

            $tituloBloco = trim(strval($bloco["titulo"] ?? ""));
            if ($tituloBloco === "") {
                $tituloBloco = esci_funcao_label($funcao);
            }
            $contagemBloco = $modoCadastro
                ? count($pessoas) . ' pessoa(s) do cadastro'
                : count($pessoas) . ' pessoa(s): <strong>' . $qtdReal . '</strong> do cadastro + <strong>' . $qtdFake . '</strong> fictício(s)';

            $html .= '<div class="esci-monthly-block">'
                . '<div class="esci-monthly-head">'
                . '<h5><i class="fa fa-users"></i> ' . esci_e($tituloBloco) . '</h5>'
                . '<span class="esci-monthly-count">' . $contagemBloco . '</span>'
                . '</div>'
                . '<div class="table-responsive esci-monthly-scroll">'
                . '<table class="table table-bordered esci-monthly" id="esci-monthly-' . $fid . '">'
                . '<thead><tr>'
                . '<th class="esci-monthly-col-name">Funcionário</th>'
                . '<th class="esci-monthly-col-type">Vínculo</th>'
                . '<th class="esci-monthly-col-regime">Regime</th>'
                . '<th class="esci-monthly-col-time">Horário</th>'
                . '<th class="esci-monthly-col-break" title="Tempo de almoço/intervalo descontado da jornada efetiva">Almoço</th>'
                . '<th class="esci-monthly-col-hours">Horas</th>';

            foreach ($mensal["dias"] as $dia) {
                $classe = "esci-monthly-day";
                $titulo = $dia["data"];
                if (!empty($dia["domingo"])) {
                    $classe .= " esci-monthly-sunday";
                    $titulo .= " · Domingo";
                }
                if (!empty($dia["feriado"])) {
                    $classe .= " esci-monthly-holiday";
                    $titulo .= " · " . $dia["feriado_nome"];
                }
                $html .= '<th class="' . $classe . '" title="' . esci_e($titulo) . '">'
                    . intval($dia["dia"]) . '<small>' . esci_e($dia["semana_label"]) . '</small></th>';
            }
            $html .= '</tr></thead><tbody>';

            foreach ($pessoas as $pessoa) {
                $tipoPessoa = strval($pessoa["tipo"] ?? "");
                $badgePessoa = $tipoPessoa === "cadastro"
                    ? '<span class="esci-badge esci-badge-ok">Cadastro</span>'
                    : '<span class="esci-badge esci-badge-soft">Fictício</span>';
                $regime = esci_regime_label(strval($pessoa["regime"] ?? ""));
                if (($pessoa["equipe"] ?? "") !== "") {
                    $regime .= " " . $pessoa["equipe"];
                }
                $origemTipo = strval($pessoa["origem_horario"] ?? "sugerido");
                if ($origemTipo === "cadastro") {
                    $origem = "horário do cadastro";
                } elseif ($origemTipo === "ajustado_8h24") {
                    $origem = "horário ajustado 8h24";
                } elseif ($origemTipo === "ajustado_operacao") {
                    $origem = "horário ajustado ao funcionamento";
                } elseif ($origemTipo === "padrao") {
                    $origem = "horário padrão 5x2";
                } else {
                    $origem = "horário sugerido";
                }
                $nomeCurto = $tipoPessoa === "cadastro"
                    ? strval($pessoa["matricula"] ?? "")
                    : "sem matrícula";
                $sexo = esci_sexo_feminino($pessoa["sexo"] ?? "") ? " · Feminino" : "";

                $html .= '<tr>'
                    . '<td class="esci-monthly-name" title="' . esci_e($origem) . '">'
                    . '<strong>' . esci_e($pessoa["nome"] ?? "") . '</strong>'
                    . '<small>' . esci_e($nomeCurto) . $sexo . '</small></td>'
                    . '<td>' . $badgePessoa . '</td>'
                    . '<td><span class="esci-badge esci-badge-regime">' . esci_e($regime) . '</span></td>'
                    . '<td class="esci-monthly-time-col"><strong>' . esci_e($pessoa["horario"] ?? "") . '</strong>'
                    . '<small>' . esci_e($origem) . '</small></td>'
                    . '<td class="esci-monthly-break">' . (intval($pessoa["intervalo"] ?? 0) > 0 ? intval($pessoa["intervalo"]) . ' min' : '—') . '</td>'
                    . '<td class="esci-monthly-hours"><strong>' . esci_e(esci_min_para_hhmm($pessoa["horas_min"] ?? 0)) . '</strong>'
                    . '<small>Dom: ' . intval($pessoa["domingos_trabalhados"] ?? 0) . ' trab.</small></td>';

                foreach ($mensal["dias"] as $dia) {
                    $data = $dia["data"];
                    $celula = $pessoa["celulas"][$data] ?? ["tipo" => "folga", "observacao" => ""];
                    $tipo = strval($celula["tipo"]);
                    $classe = "esci-monthly-cell";
                    if (!empty($dia["domingo"])) {
                        $classe .= " esci-monthly-sunday";
                    }
                    if (!empty($dia["feriado"])) {
                        $classe .= " esci-monthly-holiday";
                    }

                    $conteudo = "";
                    $titulo = $dia["data"];
                    if (!empty($dia["feriado"])) {
                        $titulo .= " · " . $dia["feriado_nome"];
                    }
                    if (!empty($celula["observacao"])) {
                        $titulo .= " · " . $celula["observacao"];
                    }

                    if ($tipo === "trabalho") {
                        $classe .= " esci-monthly-work";
                        $conteudo = '<span class="esci-monthly-time">'
                            . esci_e(esci_min_to_time($celula["inicio"] ?? 0)) . '<br>'
                            . esci_e(esci_min_to_time($celula["fim"] ?? 0)) . '</span>';
                    } elseif ($tipo === "ferias") {
                        $classe .= " esci-monthly-ferias";
                        $conteudo = "FÉRIAS";
                    } elseif ($tipo === "abono") {
                        $classe .= " esci-monthly-abono";
                        $conteudo = "ABONO";
                    } elseif ($tipo === "folga_quinzenal") {
                        $classe .= " esci-monthly-quinzenal";
                        $conteudo = "FQ";
                    } else {
                        $classe .= " esci-monthly-off";
                        $conteudo = "—";
                        $titulo .= " · Folga";
                    }

                    $html .= '<td class="' . $classe . '" title="' . esci_e($titulo) . '">' . $conteudo . '</td>';
                }
                $html .= '</tr>';
            }

            $html .= '</tbody></table></div></div>';
        }

        if ($modoCadastro) {
            $html .= '<p class="esci-monthly-note"><i class="fa fa-info-circle"></i> '
                . 'Modo <strong>todo o cadastro em 5x2</strong>: entram todos os funcionários ativos, '
                . 'de todos os setores, incluindo motoristas. A quantidade não é aumentada nem reduzida e '
                . 'não são criados fictícios. O horário de cada pessoa respeita o funcionamento da operação; '
                . 'dias fechados são folga e horários fora da janela são ajustados mantendo duração e intervalo. '
                . 'A coluna <strong>FQ</strong> mantém a folga quinzenal de domingo para funcionárias (<strong>CLT art. 386</strong>).</p>';
        } else {
            $html .= '<p class="esci-monthly-note"><i class="fa fa-info-circle"></i> '
                . 'A coluna <strong>FQ</strong> aplica a folga quinzenal de domingo para funcionárias '
                . '(<strong>CLT art. 386</strong>). O horário marcado como <strong>cadastro</strong> veio do '
                . 'parâmetro/escala do funcionário; quando ele ficaria fora do horário de funcionamento, é deslocado para dentro da janela mantendo duração e intervalo (<strong>ajustado ao funcionamento</strong>). '
                . 'O <strong>sugerido</strong> veio do turno calculado na proposta. '
                . 'A reserva de absenteísmo do resultado não entra nominalmente na grade; ela cobre faltas e férias.</p>';
        }

        return $html;
    }
}

if (!function_exists('esci_render_validacoes')) {
    function esci_render_validacoes(array $validacoes): string
    {
        if (empty($validacoes)) {
            return '<div class="esci-alert esci-alert-ok"><i class="fa fa-check-circle"></i> Nenhum alerta crítico encontrado nesta proposta.</div>';
        }
        $html = '<div class="esci-validation-list">';
        foreach ($validacoes as $v) {
            $sev = strval($v["esci_tx_severidade"]);
            $icone = $sev === "erro" ? "fa-times-circle" : ($sev === "alerta" ? "fa-exclamation-triangle" : "fa-info-circle");
            $classe = $sev === "erro" ? "esci-alert-erro" : ($sev === "alerta" ? "esci-alert-warn" : "esci-alert-info");
            $rotulo = $sev === "erro" ? "ERRO" : ($sev === "alerta" ? "ATENÇÃO" : "INFORMATIVO");
            $html .= '<div class="esci-alert ' . $classe . '">'
                . '<i class="fa ' . $icone . '"></i>'
                . '<div><strong>' . esci_e($rotulo) . '</strong> '
                . esci_e($v["esci_tx_mensagem"])
                . ($v["esci_tx_entidade"] ? ' <span class="esci-muted">(' . esci_e($v["esci_tx_entidade"]) . ')</span>' : '')
                . '</div></div>';
        }
        $html .= '</div>';
        return $html;
    }
}
