<?php
/**
 * Motor de dimensionamento da Escala Inteligente.
 *
 * O motor NÃO grava nada nas tabelas de escala existentes. Ele calcula uma
 * proposta semanal e a guarda nas tabelas esci_* para o gestor comparar.
 */

if (!defined('ESCI_BUCKET_MIN')) {
    define('ESCI_BUCKET_MIN', 30);
}
if (!defined('ESCI_BUCKETS_DIA')) {
    define('ESCI_BUCKETS_DIA', 48);
}
if (!defined('ESCI_DIAS')) {
    define('ESCI_DIAS', 7);
}
if (!defined('ESCI_TOTAL_BUCKETS')) {
    define('ESCI_TOTAL_BUCKETS', 336);
}

if (!function_exists('esci_calcular_demanda')) {
    /**
     * Converte operação + faixas em necessidade de pessoas por bucket de 30 min.
     * Retorna: por_funcao[fid][0..335], horas_funcao[fid], horas total.
     */
    function esci_calcular_demanda(array $cenario, array $funcoes, array $operacao, array $faixas): array
    {
        $porFuncao = [];
        $horasFuncao = [];
        $exatoPorFuncao = [];
        $livrePorFuncao = [];
        $ignorarDemanda = intval($cenario["esci_tx_escalaMinima"] ?? 0) === 1;

        foreach ($funcoes as $f) {
            $fid = intval($f["esci_nb_id"]);
            $temFaixas = !$ignorarDemanda && esci_faixas_tem_demanda($faixas[$fid] ?? []);
            $baseInfo = esci_base_funcao($f, $temFaixas);
            $base = max(0, floatval($baseInfo["base"] ?? 0));
            $janela = strval($baseInfo["janela"] ?? "todas");
            $diasBase = $baseInfo["dias"] ?? null;
            $req = array_fill(0, ESCI_TOTAL_BUCKETS, 0.0);
            $exato = array_fill(0, ESCI_TOTAL_BUCKETS, 0);
            $livre = array_fill(0, ESCI_TOTAL_BUCKETS, 0);

            // Horário específico da função: a função pode funcionar em uma
            // janela diferente da operação (ex.: operação 24h, gerente 08–18).
            $funcaoInicio = null;
            $funcaoFim = null;
            $diasFuncao = null;
            if (intval($f["esci_tx_horarioProprio"] ?? 0) === 1) {
                $fi = max(0, min(1440, intval($f["esci_nb_abreMin"] ?? 0)));
                $ff = max(0, min(1440, intval($f["esci_nb_fechaMin"] ?? 1440)));
                if ($ff > $fi) {
                    $funcaoInicio = $fi;
                    $funcaoFim = $ff;
                    $diasFuncao = [];
                    foreach (explode(",", strval($f["esci_tx_diasProprios"] ?? "0,1,2,3,4,5,6")) as $diaFuncao) {
                        $diaFuncao = intval($diaFuncao);
                        if ($diaFuncao >= 0 && $diaFuncao <= 6) {
                            $diasFuncao[$diaFuncao] = true;
                        }
                    }
                    $diasFuncao = array_keys($diasFuncao);
                    sort($diasFuncao);
                    if (empty($diasFuncao)) {
                        $diasFuncao = [0, 1, 2, 3, 4, 5, 6];
                    }
                    // A janela própria manda nos dias também: não aplica a
                    // restrição administrativa de seg–sex da gerência.
                    $janela = "todas";
                    $diasBase = null;
                }
            }

            // Base da função: pessoas desejadas > postos > mínimo automático.
            // A gerência sem base/demanda usa 1 pessoa no horário administrativo
            // padrão (08–18). As faixas abaixo podem elevar esse valor.
            for ($d = 0; $d < ESCI_DIAS; $d++) {
                if (is_array($diasBase) && !in_array($d, $diasBase, true)) {
                    continue;
                }
                if (is_array($diasFuncao) && !in_array($d, $diasFuncao, true)) {
                    continue;
                }
                $op = $operacao[$d] ?? null;
                if (!$op || empty($op["aberto"])) {
                    continue;
                }
                $inicio = !empty($op["24h"]) ? 0 : intval($op["abre"]);
                $fim = !empty($op["24h"]) ? 1440 : intval($op["fecha"]);
                if ($funcaoInicio !== null) {
                    $inicio = max($inicio, $funcaoInicio);
                    $fim = min($fim, $funcaoFim);
                    if ($fim <= $inicio) {
                        continue;
                    }
                }
                for ($b = 0; $b < ESCI_BUCKETS_DIA; $b++) {
                    $minuto = $b * ESCI_BUCKET_MIN;
                    if ($minuto < $inicio || $minuto >= $fim) {
                        continue;
                    }
                    if ($janela === "administrativo" && ($minuto < 480 || $minuto >= 1080)) {
                        continue;
                    }
                    $req[$d * ESCI_BUCKETS_DIA + $b] = $base;
                }
            }

            // Separa as faixas normais das faixas livres. Uma faixa com todos
            // os dias em 0 (ou marcada como "livre") não define quantidade:
            // ela recebe a maior demanda do dia. Valores > 0 definem a
            // quantidade exata da faixa.
            $faixasFuncao = $ignorarDemanda ? [] : ($faixas[$fid] ?? []);
            $faixasDemanda = [];
            $faixasLivres = [];
            foreach ($faixasFuncao as $faixa) {
                $modoFaixa = strval($faixa["esci_tx_modo"] ?? "pessoas");
                $valoresFaixa = is_array($faixa["valores"] ?? null) ? $faixa["valores"] : [];
                $todosZero = true;
                foreach ($valoresFaixa as $valorFaixa) {
                    if (floatval($valorFaixa) > 0.001) {
                        $todosZero = false;
                        break;
                    }
                }
                if (in_array($modoFaixa, ["livre", "pico"], true) || ($modoFaixa !== "volume" && $todosZero)) {
                    $faixasLivres[] = $faixa;
                } else {
                    $faixasDemanda[] = $faixa;
                }
            }

            foreach ($faixasDemanda as $faixa) {
                $inicio = max(0, min(1440, intval($faixa["esci_nb_inicioMin"])));
                $fim = max(0, min(1440, intval($faixa["esci_nb_fimMin"])));
                if ($funcaoInicio !== null) {
                    $inicio = max($inicio, $funcaoInicio);
                    $fim = min($fim, $funcaoFim);
                }
                if ($fim <= $inicio) {
                    continue;
                }
                $modo = strval($faixa["esci_tx_modo"] ?? "pessoas");
                $valores = is_array($faixa["valores"] ?? null) ? $faixa["valores"] : [];

                foreach ($valores as $dia => $valor) {
                    $dia = intval($dia);
                    if ($dia < 0 || $dia > 6) {
                        continue;
                    }
                    if (is_array($diasFuncao) && !in_array($dia, $diasFuncao, true)) {
                        continue;
                    }
                    $op = $operacao[$dia] ?? null;
                    if (!$op || empty($op["aberto"])) {
                        continue;
                    }
                    $opInicio = !empty($op["24h"]) ? 0 : intval($op["abre"]);
                    $opFim = !empty($op["24h"]) ? 1440 : intval($op["fecha"]);

                    $valor = max(0, floatval($valor));
                    if ($valor <= 0.001) {
                        // Zero em uma faixa mista mantém a base do horário.
                        continue;
                    }
                    $exatoFaixa = $modo !== "volume";
                    if ($modo === "volume") {
                        // Compatibilidade com faixas antigas; a migração já
                        // converte para pessoas.
                        $tempo = max(0.1, floatval($f["esci_nb_tempoMedio"] ?? 5));
                        $ocupacao = max(1, min(100, floatval($f["esci_nb_ocupacao"] ?? 80))) / 100;
                        $necessidade = ceil(($valor * $tempo) / (60 * $ocupacao));
                    } else {
                        $necessidade = $valor;
                    }

                    for ($b = 0; $b < ESCI_BUCKETS_DIA; $b++) {
                        $minuto = $b * ESCI_BUCKET_MIN;
                        if ($minuto < $inicio || $minuto >= $fim) {
                            continue;
                        }
                        if ($minuto < $opInicio || $minuto >= $opFim) {
                            continue;
                        }
                        $idx = $dia * ESCI_BUCKETS_DIA + $b;
                        if ($exatoFaixa) {
                            // A faixa prevalece sobre a base, para cima ou
                            // para baixo, e vira uma quantidade exata.
                            $req[$idx] = $necessidade;
                            $exato[$idx] = 1;
                        } elseif ($necessidade > $req[$idx]) {
                            $req[$idx] = $necessidade;
                        }
                    }
                }
            }

            // Guarda a maior demanda de cada dia antes de aplicar as faixas
            // livres. Assim, uma faixa sem quantidade recebe o mesmo nível do
            // horário mais exigente daquele dia (o máximo possível).
            $maxDia = array_fill(0, ESCI_DIAS, 0.0);
            for ($d = 0; $d < ESCI_DIAS; $d++) {
                for ($b = 0; $b < ESCI_BUCKETS_DIA; $b++) {
                    $maxDia[$d] = max($maxDia[$d], floatval($req[$d * ESCI_BUCKETS_DIA + $b]));
                }
            }

            foreach ($faixasLivres as $faixa) {
                $inicio = max(0, min(1440, intval($faixa["esci_nb_inicioMin"])));
                $fim = max(0, min(1440, intval($faixa["esci_nb_fimMin"])));
                if ($funcaoInicio !== null) {
                    $inicio = max($inicio, $funcaoInicio);
                    $fim = min($fim, $funcaoFim);
                }
                if ($fim <= $inicio) {
                    continue;
                }
                $valores = is_array($faixa["valores"] ?? null) ? $faixa["valores"] : [];
                foreach ($valores as $dia => $valor) {
                    $dia = intval($dia);
                    if ($dia < 0 || $dia > 6) {
                        continue;
                    }
                    if (is_array($diasFuncao) && !in_array($dia, $diasFuncao, true)) {
                        continue;
                    }
                    $op = $operacao[$dia] ?? null;
                    if (!$op || empty($op["aberto"])) {
                        continue;
                    }
                    $opInicio = !empty($op["24h"]) ? 0 : intval($op["abre"]);
                    $opFim = !empty($op["24h"]) ? 1440 : intval($op["fecha"]);
                    $necessidade = $maxDia[$dia] > 0.001 ? $maxDia[$dia] : max(1.0, $base);

                    for ($b = 0; $b < ESCI_BUCKETS_DIA; $b++) {
                        $minuto = $b * ESCI_BUCKET_MIN;
                        if ($minuto < $inicio || $minuto >= $fim) {
                            continue;
                        }
                        if ($minuto < $opInicio || $minuto >= $opFim) {
                            continue;
                        }
                        $idx = $dia * ESCI_BUCKETS_DIA + $b;
                        if (!empty($exato[$idx])) {
                            continue;
                        }
                        if ($necessidade > $req[$idx]) {
                            $req[$idx] = $necessidade;
                        }
                        $livre[$idx] = 1;
                    }
                }
            }

            $porFuncao[$fid] = $req;
            $exatoPorFuncao[$fid] = $exato;
            $livrePorFuncao[$fid] = $livre;
            $horasFuncao[$fid] = array_sum($req) * (ESCI_BUCKET_MIN / 60);
        }

        return [
            "por_funcao" => $porFuncao,
            "horas_funcao" => $horasFuncao,
            "horas" => array_sum($horasFuncao),
            "exato" => $exatoPorFuncao,
            "livre" => $livrePorFuncao,
        ];
    }
}

if (!function_exists('esci_combinacoes')) {
    function esci_combinacoes(array $itens, int $k): array
    {
        $resultado = [];
        $n = count($itens);
        if ($k <= 0 || $k > $n) {
            return $resultado;
        }
        $indices = range(0, $k - 1);
        while (true) {
            $combo = [];
            foreach ($indices as $i) {
                $combo[] = $itens[$i];
            }
            $resultado[] = $combo;

            $i = $k - 1;
            while ($i >= 0 && $indices[$i] === $n - $k + $i) {
                $i--;
            }
            if ($i < 0) {
                break;
            }
            $indices[$i]++;
            for ($j = $i + 1; $j < $k; $j++) {
                $indices[$j] = $indices[$j - 1] + 1;
            }
        }
        return $resultado;
    }
}

if (!function_exists('esci_cobertura_candidato')) {
    /**
     * Lista de buckets (0..335) cobertos por um turno que se repete nos dias
     * informados. Turnos que atravessam a meia-noite caem no dia seguinte.
     */
    function esci_cobertura_candidato(array $dias, int $inicioMin, float $duracaoHoras): array
    {
        $passos = intval(ceil(($duracaoHoras * 60) / ESCI_BUCKET_MIN));
        $cobertura = [];
        foreach ($dias as $dia) {
            $dia = intval($dia);
            for ($passo = 0; $passo < $passos; $passo++) {
                $absoluto = $dia * 1440 + $inicioMin + ($passo * ESCI_BUCKET_MIN);
                $diaFinal = intdiv($absoluto, 1440) % ESCI_DIAS;
                $minuto = $absoluto % 1440;
                $bucket = intdiv($minuto, ESCI_BUCKET_MIN);
                $idx = $diaFinal * ESCI_BUCKETS_DIA + $bucket;
                $cobertura[$idx] = true;
            }
        }
        return array_keys($cobertura);
    }
}

if (!function_exists('esci_horas_noturnas')) {
    function esci_horas_noturnas(int $inicioMin, float $duracaoHoras): float
    {
        $passos = intval(round(($duracaoHoras * 60) / 15));
        $horas = 0.0;
        for ($i = 0; $i < $passos; $i++) {
            $minuto = ($inicioMin + ($i * 15)) % 1440;
            if ($minuto >= 1320 || $minuto < 300) { // 22:00-05:00
                $horas += 0.25;
            }
        }
        return $horas;
    }
}

if (!function_exists('esci_horas_domingo_candidato')) {
    /**
     * Horas de relógio que caem no domingo. Para 12x36, a equipe cobre todos
     * os dias, então há exatamente uma duração de turno por domingo.
     */
    function esci_horas_domingo_candidato(array $dias, int $inicioMin, float $duracaoHoras, string $regime): float
    {
        if ($regime === "12x36") {
            return $duracaoHoras;
        }
        $passos = intval(ceil(($duracaoHoras * 60) / ESCI_BUCKET_MIN));
        $horas = 0.0;
        foreach ($dias as $dia) {
            for ($passo = 0; $passo < $passos; $passo++) {
                $absoluto = intval($dia) * 1440 + $inicioMin + ($passo * ESCI_BUCKET_MIN);
                $diaFinal = intdiv($absoluto, 1440) % ESCI_DIAS;
                if ($diaFinal === 0) {
                    $horas += ESCI_BUCKET_MIN / 60;
                }
            }
        }
        return $horas;
    }
}

if (!function_exists('esci_custo_candidato')) {
    /**
     * Custo semanal/mensal estimado do candidato. Para 12x36, o candidato é
     * uma equipe de 2 pessoas (A/B) que cobre um turno de 12h todos os dias.
     */
    function esci_custo_candidato(array $cenario, array $funcao, array $cand): array
    {
        $custoHora = max(0, floatval($funcao["esci_nb_custoHora"]));
        $encargos = max(0, floatval($funcao["esci_nb_encargos"])) / 100;
        $adicNoturno = max(0, floatval($funcao["esci_nb_adicNoturno"])) / 100;
        $adicDomingo = max(0, floatval($funcao["esci_nb_adicDomFeriado"])) / 100;

        $shifts = intval($cand["shifts_semana"]);
        $duracaoEfetiva = floatval($cand["duracao_efetiva"] ?? $cand["duracao"]);
        $duracaoPresenca = floatval($cand["duracao_presenca"] ?? $cand["duracao"]);
        $inicio = intval($cand["inicio"]);
        $dias = $cand["dias"];

        // O almoço/intervalo não é hora trabalhada: custo e jornada semanal
        // usam a duração efetiva; a cobertura usa a presença.
        $horasNoturnasTurno = esci_horas_noturnas($inicio, $duracaoEfetiva);
        $horasDomingo = esci_horas_domingo_candidato($dias, $inicio, $duracaoEfetiva, strval($cand["regime"]));

        $base = $shifts * $duracaoEfetiva * $custoHora;
        $noturno = $shifts * $horasNoturnasTurno * $custoHora * $adicNoturno;
        $domingo = $horasDomingo * $custoHora * $adicDomingo;
        $semana = ($base + $noturno + $domingo) * (1 + $encargos);

        return [
            "semana" => round($semana, 2),
            "mes" => round($semana * 4.3333, 2),
            "horas_semana" => round($shifts * $duracaoEfetiva, 2),
            "horas_presenca" => round($shifts * $duracaoPresenca, 2),
            "horas_noturnas" => round($shifts * $horasNoturnasTurno, 2),
            "horas_domingo" => round($horasDomingo, 2),
        ];
    }
}

if (!function_exists('esci_conjuntos_folga_consecutivas')) {
    /**
     * Conjuntos de trabalho com folgas consecutivas. É o desenho mais comum
     * em posto (ex.: folga domingo/segunda, segunda/terça...). Evita que o
     * otimizador fragmente a escala em dezenas de combinações improváveis.
     */
    function esci_conjuntos_folga_consecutivas(int $diasTrabalho): array
    {
        $conjuntos = [];
        $folgas = 7 - $diasTrabalho;
        if ($folgas === 1) {
            for ($d = 0; $d < 7; $d++) {
                $dias = [];
                for ($i = 0; $i < 7; $i++) {
                    if ($i !== $d) {
                        $dias[] = $i;
                    }
                }
                $conjuntos[] = $dias;
            }
            return $conjuntos;
        }
        if ($folgas === 2) {
            for ($d = 0; $d < 7; $d++) {
                $off1 = $d;
                $off2 = ($d + 1) % 7;
                $dias = [];
                for ($i = 0; $i < 7; $i++) {
                    if ($i !== $off1 && $i !== $off2) {
                        $dias[] = $i;
                    }
                }
                $conjuntos[] = $dias;
            }
            return $conjuntos;
        }
        return [];
    }
}

if (!function_exists('esci_gerar_candidatos')) {
    function esci_gerar_candidatos(array $cenario, array $funcao, array $operacao = [], array $req = []): array
    {
        $cands = [];
        $inicioCenario = strval($cenario["esci_dt_inicio"] ?? date("Y-m-d"));
        $baseJornada = esci_base_jornada_efetiva(
            $cenario["esci_tx_baseJornada"] ?? "auto",
            $cenario["esci_nb_jornada"] ?? 42,
            $inicioCenario
        );
        $limiteLegal = esci_limite_semanal($inicioCenario, $baseJornada);
        $jornadaContrato = max(1, floatval($cenario["esci_nb_jornada"] ?? 42));
        $limite = min($limiteLegal, $jornadaContrato);
        $base8h24 = strval($cenario["esci_tx_base8h24"] ?? "nenhuma");
        $permite8h24 = ($base8h24 !== "nenhuma") && ($inicioCenario >= "2026-12-16");
        // Quando a base escolhida é 42h e existe acordo válido para 8h24,
        // o 5x2 deve ser gerado em 8h24/dia (42h/semana), não em 8h/dia.
        $forcar8h24 = ($baseJornada === "42") && $permite8h24 && $limite >= 42;
        $permite6x1 = intval($funcao["esci_tx_permite6x1"] ?? 0) === 1 && $inicioCenario < "2026-12-16";
        $intervalo = max(0, min(240, floatval($funcao["esci_nb_intervaloMin"] ?? 60)));
        $intervaloHoras = $intervalo / 60;

        // Sem operação informada (chamadas antigas), mantém 24h todos os dias.
        if (empty($operacao)) {
            for ($d = 0; $d < 7; $d++) {
                $operacao[$d] = ["aberto" => 1, "abre" => 0, "fecha" => 1440, "24h" => 1];
            }
        }
        // A janela efetiva combina o funcionamento da operação com o horário
        // próprio da função. Nenhum turno pode extrapolar essa janela.
        $janelas = esci_janela_operacao_funcao($operacao, $funcao);

        // 5x2: 5 dias de trabalho e 2 folgas. A lei não exige que as folgas
        // sejam consecutivas, então geramos todas as 21 combinações de 5 dias.
        if (intval($funcao["esci_tx_permite5x2"] ?? 0) === 1) {
            $combinacoes = esci_combinacoes([0, 1, 2, 3, 4, 5, 6], 5);
            $duracoes = [];
            if ($limite >= 40) {
                $duracoes[] = $forcar8h24 ? 8.4 : 8.0;
            }
            if ($limite >= 30 && $limite < 40) {
                $duracoes[] = 6.0;
            }
            if ($permite8h24 && $limite >= 42 && !$forcar8h24) {
                $duracoes[] = 8.4;
            }
            $startsPorDuracao = [];
            foreach ($combinacoes as $dias) {
                sort($dias);
                foreach ($duracoes as $duracao) {
                    $horasSemana = $duracao * 5;
                    if ($horasSemana > $limite + 0.01) {
                        continue;
                    }
                    if ($duracao > 8.01 && !$permite8h24) {
                        continue;
                    }
                    $presenca = $duracao + $intervaloHoras;
                    $chaveDuracao = number_format($duracao, 2, ".", "");
                    if (!isset($startsPorDuracao[$chaveDuracao])) {
                        $startsPorDuracao[$chaveDuracao] = esci_horarios_inicio_candidatos($janelas, $presenca, $req);
                    }
                    foreach ($startsPorDuracao[$chaveDuracao] as $inicio) {
                        if (!esci_turno_cabe_janela($dias, $inicio, $presenca, $janelas)) {
                            continue;
                        }
                        $cand = [
                            "regime" => "5x2",
                            "codigo" => $duracao >= 8.4 ? "5X2_42H" : ($duracao >= 8.0 ? "5X2_40H" : "5X2_6H"),
                            "inicio" => $inicio,
                            "fim" => ($inicio + intval(round($presenca * 60))) % 1440,
                            "duracao" => $presenca,
                            "duracao_presenca" => $presenca,
                            "duracao_efetiva" => $duracao,
                            "intervalo" => $intervalo,
                            "dias" => $dias,
                            "dias_str" => implode(",", $dias),
                            "headcount" => 1,
                            "shifts_semana" => 5,
                            "horas_empregado" => $horasSemana,
                            "horas_presenca" => $presenca * 5,
                        ];
                        $cand["cobertura"] = esci_cobertura_candidato($dias, $inicio, $presenca);
                        $custo = esci_custo_candidato($cenario, $funcao, $cand);
                        $cand["custo_semana"] = $custo["semana"];
                        $cand["custo_mes"] = $custo["mes"];
                        $cand["horas_semana"] = $custo["horas_semana"];
                        $cand["horas_noturnas"] = $custo["horas_noturnas"];
                        $cand["horas_domingo"] = $custo["horas_domingo"];
                        $cands[] = $cand;
                    }
                }
            }
        }

        // 12x36: uma equipe de 2 pessoas cobre um turno de 12h todos os dias.
        if (intval($funcao["esci_tx_permite12x36"] ?? 0) === 1 && $limite >= 42) {
            $presenca = 12.0;
            $efetiva = max(0, 12.0 - $intervaloHoras);
            $dias = [0, 1, 2, 3, 4, 5, 6];
            $starts12x36 = esci_horarios_inicio_candidatos($janelas, $presenca, $req);
            foreach ($starts12x36 as $inicio) {
                if (!esci_turno_cabe_janela($dias, $inicio, $presenca, $janelas)) {
                    continue;
                }
                $cand = [
                    "regime" => "12x36",
                    "codigo" => ($inicio >= 300 && $inicio < 1140) ? "12X36_DIA" : "12X36_NOITE",
                    "inicio" => $inicio,
                    "fim" => ($inicio + 720) % 1440,
                    "duracao" => $presenca,
                    "duracao_presenca" => $presenca,
                    "duracao_efetiva" => $efetiva,
                    "intervalo" => $intervalo,
                    "dias" => $dias,
                    "dias_str" => "0,1,2,3,4,5,6",
                    "headcount" => 2,
                    "shifts_semana" => 7,
                    "horas_empregado" => 42.0,
                    "horas_presenca" => 42.0,
                ];
                $cand["cobertura"] = esci_cobertura_candidato($dias, $inicio, $presenca);
                $custo = esci_custo_candidato($cenario, $funcao, $cand);
                $cand["custo_semana"] = $custo["semana"];
                $cand["custo_mes"] = $custo["mes"];
                $cand["horas_semana"] = $custo["horas_semana"];
                $cand["horas_noturnas"] = $custo["horas_noturnas"];
                $cand["horas_domingo"] = $custo["horas_domingo"];
                $cands[] = $cand;
            }
        }

        // 6x1: só para diagnóstico de cenários que começam antes de 16/12/2026.
        if ($permite6x1 && $limite >= 44) {
            $combinacoes = esci_combinacoes([0, 1, 2, 3, 4, 5, 6], 6);
            $duracao = 7.3333;
            $presenca = $duracao + $intervaloHoras;
            $starts6x1 = esci_horarios_inicio_candidatos($janelas, $presenca, $req);
            foreach ($combinacoes as $dias) {
                sort($dias);
                foreach ($starts6x1 as $inicio) {
                    $horasSemana = 44.0;
                    if ($horasSemana > $limite + 0.01) {
                        continue;
                    }
                    if (!esci_turno_cabe_janela($dias, $inicio, $presenca, $janelas)) {
                        continue;
                    }
                    $cand = [
                        "regime" => "6x1",
                        "codigo" => "6X1_44H",
                        "inicio" => $inicio,
                        "fim" => ($inicio + intval(round($presenca * 60))) % 1440,
                        "duracao" => $presenca,
                        "duracao_presenca" => $presenca,
                        "duracao_efetiva" => $duracao,
                        "intervalo" => $intervalo,
                        "dias" => $dias,
                        "dias_str" => implode(",", $dias),
                        "headcount" => 1,
                        "shifts_semana" => 6,
                        "horas_empregado" => $horasSemana,
                        "horas_presenca" => $presenca * 6,
                    ];
                    $cand["cobertura"] = esci_cobertura_candidato($dias, $inicio, $presenca);
                    $custo = esci_custo_candidato($cenario, $funcao, $cand);
                    $cand["custo_semana"] = $custo["semana"];
                    $cand["custo_mes"] = $custo["mes"];
                    $cand["horas_semana"] = $custo["horas_semana"];
                    $cand["horas_noturnas"] = $custo["horas_noturnas"];
                    $cand["horas_domingo"] = $custo["horas_domingo"];
                    $cands[] = $cand;
                }
            }
        }

        return $cands;
    }
}

if (!function_exists('esci_selecionar_candidatos')) {
    function esci_selecionar_candidatos(array $req, array $cands): array
    {
        $total = array_sum($req);
        if ($total <= 0 || empty($cands)) {
            return [];
        }

        $maxReq = max($req);
        $maxReq = $maxReq > 0 ? $maxReq : 1;
        $peso = [];
        foreach ($req as $i => $valor) {
            $peso[$i] = 1 + (0.5 * ($valor / $maxReq));
        }

        $deficit = $req;
        $selecionados = [];
        $iteracoes = 0;

        while (array_sum($deficit) > 0.5 && $iteracoes < 250) {
            $melhor = null;
            $melhorScore = 0.0;

            foreach ($cands as $cand) {
                $coberto = 0.0;
                $sobra = 0;
                foreach ($cand["cobertura"] as $idx) {
                    $d = $deficit[$idx] ?? 0;
                    if ($d > 0.001) {
                        $coberto += min($d, 1.0) * ($peso[$idx] ?? 1);
                    } else {
                        $sobra++;
                    }
                }
                if ($coberto <= 0.0001) {
                    continue;
                }
                // Custo fixo por pessoa: evita fragmentar a escala em muitos
                // turnos curtos só para “colar” no pico.
                $score = ($coberto - (0.03 * $sobra)) / max(0.01, floatval($cand["custo_semana"]) + 180.0);
                if ($score > $melhorScore) {
                    $melhorScore = $score;
                    $melhor = $cand;
                }
            }

            if ($melhor === null) {
                break;
            }

            $selecionados[] = $melhor;
            foreach ($melhor["cobertura"] as $idx) {
                $deficit[$idx] = max(0, $deficit[$idx] - 1);
            }
            $iteracoes++;
        }

        // Remove candidatos que viraram sobrecobertura depois da combinação.
        $contagem = array_fill(0, ESCI_TOTAL_BUCKETS, 0);
        foreach ($selecionados as $cand) {
            foreach ($cand["cobertura"] as $idx) {
                $contagem[$idx]++;
            }
        }
        usort($selecionados, function ($a, $b) {
            return floatval($b["custo_semana"]) <=> floatval($a["custo_semana"]);
        });
        $final = [];
        foreach ($selecionados as $cand) {
            $podeRemover = true;
            foreach ($cand["cobertura"] as $idx) {
                if (($contagem[$idx] - 1) < ($req[$idx] ?? 0)) {
                    $podeRemover = false;
                    break;
                }
            }
            if ($podeRemover) {
                foreach ($cand["cobertura"] as $idx) {
                    $contagem[$idx]--;
                }
            } else {
                $final[] = $cand;
            }
        }

        return $final;
    }
}

if (!function_exists('esci_assinatura_selecao')) {
    function esci_assinatura_selecao(array $selecionados): string
    {
        $partes = [];
        foreach ($selecionados as $cand) {
            $dias = $cand["dias_str"] ?? (
                isset($cand["dias"]) && is_array($cand["dias"])
                    ? implode(",", $cand["dias"])
                    : ""
            );
            $partes[] = strval($cand["regime"] ?? "") . "|"
                . intval($cand["inicio"] ?? 0) . "|"
                . intval($cand["fim"] ?? 0) . "|"
                . $dias;
        }
        sort($partes);
        return implode(";", $partes);
    }
}

if (!function_exists('esci_avaliar_selecao')) {
    function esci_avaliar_selecao(array $selecionados, array $req, array $exato = []): array
    {
        $contagem = array_fill(0, ESCI_TOTAL_BUCKETS, 0);
        $headcount = 0;
        $custo = 0.0;

        foreach ($selecionados as $cand) {
            $headcount += max(1, intval($cand["headcount"] ?? 1));
            $custo += floatval($cand["custo_semana"] ?? 0);
            foreach (($cand["cobertura"] ?? []) as $idx) {
                if ($idx >= 0 && $idx < ESCI_TOTAL_BUCKETS) {
                    $contagem[$idx]++;
                }
            }
        }

        $deficit = 0.0;
        $sobra = 0.0;
        $sobraExata = 0.0;
        for ($i = 0; $i < ESCI_TOTAL_BUCKETS; $i++) {
            $necessario = floatval($req[$i] ?? 0);
            $atual = $contagem[$i];
            if ($atual + 0.001 < $necessario) {
                $deficit += $necessario - $atual;
            } elseif ($atual > $necessario + 0.001) {
                $sobra += $atual - $necessario;
                if (!empty($exato[$i])) {
                    $sobraExata += $atual - $necessario;
                }
            }
        }

        return [
            "deficit" => round($deficit, 4),
            "headcount" => $headcount,
            "custo" => round($custo, 2),
            "sobra" => round($sobra, 4),
            "sobra_exata" => round($sobraExata, 4),
        ];
    }
}

if (!function_exists('esci_avaliacao_melhor')) {
    /**
     * Critério principal: cobrir tudo. Depois, menor quantidade de pessoas.
     * Custo e sobrecobertura só desempatam.
     */
    function esci_avaliacao_melhor(array $a, array $b): bool
    {
        $aCobre = $a["deficit"] <= 0.01;
        $bCobre = $b["deficit"] <= 0.01;
        if ($aCobre !== $bCobre) {
            return $aCobre;
        }
        if (abs($a["deficit"] - $b["deficit"]) > 0.01) {
            return $a["deficit"] < $b["deficit"];
        }
        // Quantidades exatas (faixas preenchidas) vêm antes de economizar
        // pessoas: se o gestor pediu 1, a proposta tenta não colocar 2.
        $aExata = floatval($a["sobra_exata"] ?? 0);
        $bExata = floatval($b["sobra_exata"] ?? 0);
        if (abs($aExata - $bExata) > 0.01) {
            return $aExata < $bExata;
        }
        if (intval($a["headcount"]) !== intval($b["headcount"])) {
            return intval($a["headcount"]) < intval($b["headcount"]);
        }
        if (abs($a["custo"] - $b["custo"]) > 0.01) {
            return $a["custo"] < $b["custo"];
        }
        return $a["sobra"] < $b["sobra"] - 0.01;
    }
}

if (!function_exists('esci_greedy_selecao')) {
    /**
     * Constrói uma seleção gananciosa. A estratégia "pessoas" prioriza
     * cobertura por pessoa; "cobertura" prioriza volume; "custo" mantém o
     * comportamento antigo para comparação.
     */
    function esci_greedy_selecao(array $req, array $cands, string $estrategia = "pessoas", array $exato = []): array
    {
        if (empty($cands) || array_sum($req) <= 0) {
            return [];
        }

        $deficit = $req;
        $selecionados = [];
        $iteracoes = 0;

        while (array_sum($deficit) > 0.5 && $iteracoes < 300) {
            $melhor = null;
            $melhorScore = -INF;
            $melhorSobra = PHP_INT_MAX;
            $melhorSobraExata = PHP_INT_MAX;
            $melhorCusto = INF;

            foreach ($cands as $cand) {
                $coberto = 0.0;
                $sobra = 0;
                $sobraExata = 0;
                foreach (($cand["cobertura"] ?? []) as $idx) {
                    $d = $deficit[$idx] ?? 0;
                    if ($d > 0.001) {
                        $coberto += min($d, 1.0);
                    } else {
                        $sobra++;
                        if (!empty($exato[$idx])) {
                            $sobraExata++;
                        }
                    }
                }
                if ($coberto <= 0.0001) {
                    continue;
                }

                $headcount = max(1, intval($cand["headcount"] ?? 1));
                $custo = floatval($cand["custo_semana"] ?? 0);
                if ($estrategia === "cobertura") {
                    $score = $coberto;
                } elseif ($estrategia === "custo") {
                    $score = ($coberto - (0.03 * $sobra)) / max(0.01, $custo + 180.0);
                } else {
                    $score = $coberto / $headcount;
                }

                $melhorou = $score > $melhorScore + 0.0000001;
                $empate = abs($score - $melhorScore) <= 0.0000001;
                $desempate = $sobraExata < $melhorSobraExata
                    || ($sobraExata === $melhorSobraExata && ($sobra < $melhorSobra
                        || ($sobra === $melhorSobra && $custo < $melhorCusto)));
                if ($melhorou || ($empate && $desempate)) {
                    $melhor = $cand;
                    $melhorScore = $score;
                    $melhorSobra = $sobra;
                    $melhorSobraExata = $sobraExata;
                    $melhorCusto = $custo;
                }
            }

            if ($melhor === null) {
                break;
            }

            $selecionados[] = $melhor;
            foreach ($melhor["cobertura"] as $idx) {
                $deficit[$idx] = max(0, $deficit[$idx] - 1);
            }
            $iteracoes++;
        }

        return $selecionados;
    }
}

if (!function_exists('esci_melhorar_por_adicao')) {
    /**
     * Tenta inserir um candidato e remover os que ficaram redundantes. Pode
     * trocar três 5x2 (3 pessoas) por uma equipe 12x36 (2 pessoas).
     */
    function esci_melhorar_por_adicao(array $selecionados, array $req, array $cands, array $exato = []): array
    {
        if (empty($selecionados) || empty($cands)) {
            return $selecionados;
        }

        $atual = $selecionados;
        $atualAv = esci_avaliar_selecao($atual, $req, $exato);
        $ordens = ["custo_desc", "custo_asc", "hc_desc", "hc_asc"];

        for ($volta = 0; $volta < 3; $volta++) {
            $melhor = $atual;
            $melhorAv = $atualAv;

            foreach ($cands as $cand) {
                foreach ($ordens as $ordem) {
                    $trial = $atual;
                    $trial[] = $cand;
                    $trial = esci_remover_sobrecobertura($trial, $req, $ordem, $exato);
                    $av = esci_avaliar_selecao($trial, $req, $exato);
                    if (esci_avaliacao_melhor($av, $melhorAv)) {
                        $melhor = $trial;
                        $melhorAv = $av;
                    }
                }
            }

            if (esci_assinatura_selecao($melhor) === esci_assinatura_selecao($atual)) {
                break;
            }
            $atual = $melhor;
            $atualAv = $melhorAv;
        }

        return $atual;
    }
}

if (!function_exists('esci_melhor_selecao')) {
    /**
     * Compara soluções puras (só 5x2, só 12x36, só 6x1) e combinações. Escolhe
     * a que cobre tudo com o menor número de pessoas.
     */
    function esci_melhor_selecao(array $req, array $cands, array $exato = [], ?array $janelas = null): array
    {
        if (empty($cands) || array_sum($req) <= 0) {
            return [];
        }

        $solucoes = [];
        $assinaturas = [];
        $adicionar = function (array $sel) use (&$solucoes, &$assinaturas) {
            if (empty($sel)) {
                return;
            }
            $sig = esci_assinatura_selecao($sel);
            if (isset($assinaturas[$sig])) {
                return;
            }
            $assinaturas[$sig] = true;
            $solucoes[] = $sel;
        };

        foreach (["pessoas", "cobertura", "custo"] as $estrategia) {
            $adicionar(esci_greedy_selecao($req, $cands, $estrategia, $exato));
        }

        foreach (["12x36", "5x2", "6x1"] as $regime) {
            $subset = array_values(array_filter($cands, function ($cand) use ($regime) {
                return strval($cand["regime"] ?? "") === $regime;
            }));
            if (!empty($subset)) {
                $adicionar(esci_greedy_selecao($req, $subset, "pessoas", $exato));
            }
        }

        // Mantém a heurística antiga como uma das candidatas.
        $adicionar(esci_selecionar_candidatos($req, $cands));

        $melhor = null;
        $melhorAv = null;
        foreach ($solucoes as $sol) {
            $sol = esci_ajustar_dias_candidatos($sol, $req, $exato, $janelas);

            // A ordem de remoção muda quem sobra. Testar as principais ordens
            // evita descartar uma equipe 12x36 e ficar com mais gente no 5x2.
            $melhorOrdem = null;
            $melhorOrdemAv = null;
            foreach (["hc_desc", "hc_asc", "custo_desc", "custo_asc"] as $ordem) {
                $trial = esci_remover_sobrecobertura($sol, $req, $ordem, $exato);
                $av = esci_avaliar_selecao($trial, $req, $exato);
                if ($melhorOrdem === null || esci_avaliacao_melhor($av, $melhorOrdemAv)) {
                    $melhorOrdem = $trial;
                    $melhorOrdemAv = $av;
                }
            }
            if (empty($melhorOrdem)) {
                continue;
            }

            $sol = esci_reduzir_headcount_rebalanceando($melhorOrdem, $req, $exato, $janelas);
            $av = esci_avaliar_selecao($sol, $req, $exato);
            if ($melhor === null || esci_avaliacao_melhor($av, $melhorAv)) {
                $melhor = $sol;
                $melhorAv = $av;
            }
        }

        if ($melhor === null) {
            return [];
        }

        $melhor = esci_melhorar_por_adicao($melhor, $req, $cands, $exato);
        $melhor = esci_ajustar_dias_candidatos($melhor, $req, $exato, $janelas);
        $melhor = esci_remover_sobrecobertura($melhor, $req, "hc_desc", $exato);
        return $melhor;
    }
}

if (!function_exists('esci_ajustar_dias_candidatos')) {
    /**
     * Redistribui as folgas dos funcionários já selecionados para não colocar
     * todo mundo no mesmo dia/horário. Mantém 5 dias de trabalho (5x2) e
     * escolhe o conjunto de folgas que reduz sobrecobertura sem criar déficit.
     */
    function esci_ajustar_dias_candidatos(array $selecionados, array $req, array $exato = [], ?array $janelas = null): array
    {
        if (empty($selecionados)) {
            return $selecionados;
        }

        $contagem = array_fill(0, ESCI_TOTAL_BUCKETS, 0);
        $offCount = array_fill(0, 7, 0);
        $totalOffSlots = 0;
        foreach ($selecionados as $cand) {
            foreach ($cand["cobertura"] as $idx) {
                $contagem[$idx]++;
            }
            $regime = strval($cand["regime"] ?? "");
            if (
                ($regime === "5x2" || $regime === "6x1")
                && intval($cand["headcount"] ?? 1) === 1
                && in_array(count($cand["dias"] ?? []), [5, 6], true)
            ) {
                foreach (range(0, 6) as $d) {
                    if (!in_array($d, $cand["dias"], true)) {
                        $offCount[$d]++;
                        $totalOffSlots++;
                    }
                }
            }
        }
        $targetOff = $totalOffSlots > 0 ? ($totalOffSlots / 7) : 0.0;
        $offPenalty = function (array $counts) use ($targetOff): float {
            $pen = 0.0;
            foreach ($counts as $count) {
                $diff = floatval($count) - $targetOff;
                $pen += $diff * $diff;
            }
            return $pen;
        };

        for ($passada = 0; $passada < 3; $passada++) {
            $mudou = false;
            foreach ($selecionados as $k => $cand) {
                $regime = strval($cand["regime"] ?? "");
                if ($regime !== "5x2" && $regime !== "6x1") {
                    continue;
                }
                if (($cand["headcount"] ?? 1) !== 1) {
                    continue;
                }

                $diasTrabalho = count($cand["dias"]);
                if ($diasTrabalho !== 5 && $diasTrabalho !== 6) {
                    continue;
                }

                // Retira o candidato da contagem para testar outra folga.
                foreach ($cand["cobertura"] as $idx) {
                    $contagem[$idx]--;
                }
                foreach (range(0, 6) as $d) {
                    if (!in_array($d, $cand["dias"], true)) {
                        $offCount[$d]--;
                    }
                }

                $melhorDias = $cand["dias"];
                $melhorCobertura = $cand["cobertura"];
                $melhorScore = PHP_INT_MAX;
                $presenca = floatval($cand["duracao_presenca"] ?? $cand["duracao"]);
                foreach (esci_combinacoes([0, 1, 2, 3, 4, 5, 6], $diasTrabalho) as $dias) {
                    sort($dias);
                    if (is_array($janelas) && !esci_turno_cabe_janela($dias, intval($cand["inicio"]), $presenca, $janelas)) {
                        continue;
                    }
                    $cov = esci_cobertura_candidato($dias, intval($cand["inicio"]), $presenca);
                    $covSet = array_fill_keys($cov, true);
                    $deficit = 0.0;
                    $sobra = 0.0;
                    $sobraExata = 0.0;
                    for ($i = 0; $i < ESCI_TOTAL_BUCKETS; $i++) {
                        $atual = $contagem[$i] + (isset($covSet[$i]) ? 1 : 0);
                        $necessario = floatval($req[$i] ?? 0);
                        if ($atual + 0.001 < $necessario) {
                            $deficit += $necessario - $atual;
                        } elseif ($atual > $necessario + 0.001) {
                            $sobra += $atual - $necessario;
                            if (!empty($exato[$i])) {
                                $sobraExata += $atual - $necessario;
                            }
                        }
                    }
                    // Evita colocar gente em dia sem demanda (ex.: gerente no
                    // domingo) só para completar os 5 dias de trabalho.
                    $diasSemDemanda = 0;
                    foreach ($dias as $dia) {
                        $somaDia = 0.0;
                        for ($bb = 0; $bb < ESCI_BUCKETS_DIA; $bb++) {
                            $somaDia += floatval($req[$dia * ESCI_BUCKETS_DIA + $bb] ?? 0);
                        }
                        if ($somaDia <= 0) {
                            $diasSemDemanda++;
                        }
                    }
                    // Distribui as folgas ao longo da semana. Sem esse termo,
                    // o motor tende a concentrar todas as folgas nos mesmos
                    // dias e sobrecarregar os demais.
                    $offTrial = $offCount;
                    foreach (range(0, 6) as $d) {
                        if (!in_array($d, $dias, true)) {
                            $offTrial[$d]++;
                        }
                    }
                    $penalidadeFolgas = $offPenalty($offTrial);

                    // Preferência legal: uma das folgas deve ser, se possível,
                    // no domingo. O déficit continua tendo peso maior; o bônus
                    // só decide entre alternativas que já cobrem a demanda.
                    $trabalhaDomingo = in_array(0, $dias, true) ? 1 : 0;
                    $score = ($deficit * 1000000)
                        + ($sobraExata * 1000)
                        + ($penalidadeFolgas * 200)
                        + $sobra
                        + ($diasSemDemanda * 10)
                        + ($trabalhaDomingo * 5);
                    if ($score < $melhorScore) {
                        $melhorScore = $score;
                        $melhorDias = $dias;
                        $melhorCobertura = $cov;
                    }
                }

                if ($melhorDias !== $cand["dias"]) {
                    $selecionados[$k]["dias"] = $melhorDias;
                    $selecionados[$k]["dias_str"] = implode(",", $melhorDias);
                    $selecionados[$k]["cobertura"] = $melhorCobertura;
                    $mudou = true;
                }
                foreach ($melhorCobertura as $idx) {
                    $contagem[$idx]++;
                }
                foreach (range(0, 6) as $d) {
                    if (!in_array($d, $melhorDias, true)) {
                        $offCount[$d]++;
                    }
                }
            }
            if (!$mudou) {
                break;
            }
        }

        return $selecionados;
    }
}

if (!function_exists('esci_remover_sobrecobertura')) {
    function esci_remover_sobrecobertura(array $selecionados, array $req, string $ordem = "custo_desc", array $exato = []): array
    {
        if (empty($selecionados)) {
            return $selecionados;
        }

        $contagem = array_fill(0, ESCI_TOTAL_BUCKETS, 0);
        foreach ($selecionados as $cand) {
            foreach ($cand["cobertura"] as $idx) {
                $contagem[$idx]++;
            }
        }

        for ($passada = 0; $passada < 2; $passada++) {
            $mudou = false;
            usort($selecionados, function ($a, $b) use ($ordem, $contagem, $req, $exato) {
                $ca = floatval($a["custo_semana"] ?? 0);
                $cb = floatval($b["custo_semana"] ?? 0);
                $ha = max(1, intval($a["headcount"] ?? 1));
                $hb = max(1, intval($b["headcount"] ?? 1));
                $impactoExato = function (array $cand) use ($contagem, $req, $exato): int {
                    $n = 0;
                    foreach (($cand["cobertura"] ?? []) as $idx) {
                        if (!empty($exato[$idx]) && ($contagem[$idx] ?? 0) > floatval($req[$idx] ?? 0) + 0.001) {
                            $n++;
                        }
                    }
                    return $n;
                };
                $ia = $impactoExato($a);
                $ib = $impactoExato($b);
                if ($ia !== $ib) {
                    return $ib <=> $ia;
                }

                if ($ordem === "custo_asc") {
                    return $ca <=> $cb;
                }
                if ($ordem === "hc_desc") {
                    return $hb === $ha ? ($cb <=> $ca) : ($hb <=> $ha);
                }
                if ($ordem === "hc_asc") {
                    return $ha === $hb ? ($cb <=> $ca) : ($ha <=> $hb);
                }
                return $cb <=> $ca;
            });
            $final = [];
            foreach ($selecionados as $cand) {
                $podeRemover = true;
                foreach ($cand["cobertura"] as $idx) {
                    if (($contagem[$idx] - 1) + 0.0001 < floatval($req[$idx] ?? 0)) {
                        $podeRemover = false;
                        break;
                    }
                }
                if ($podeRemover) {
                    foreach ($cand["cobertura"] as $idx) {
                        $contagem[$idx]--;
                    }
                    $mudou = true;
                } else {
                    $final[] = $cand;
                }
            }
            $selecionados = $final;
            if (!$mudou) {
                break;
            }
        }

        return $selecionados;
    }
}

if (!function_exists('esci_reduzir_headcount_rebalanceando')) {
    /**
     * Tenta remover uma pessoa por vez e redistribuir as folgas dos que ficam.
     * Só aceita a remoção se a cobertura continuar 100%.
     */
    function esci_reduzir_headcount_rebalanceando(array $selecionados, array $req, array $exato = [], ?array $janelas = null): array
    {
        if (count($selecionados) <= 1) {
            return $selecionados;
        }

        $avAntes = esci_avaliar_selecao($selecionados, $req, $exato);
        for ($volta = 0; $volta < 10; $volta++) {
            usort($selecionados, function ($a, $b) {
                return floatval($b["custo_semana"] ?? 0) <=> floatval($a["custo_semana"] ?? 0);
            });
            $removeu = false;
            foreach (array_keys($selecionados) as $i) {
                $trial = $selecionados;
                unset($trial[$i]);
                $trial = array_values($trial);
                $trial = esci_ajustar_dias_candidatos($trial, $req, $exato, $janelas);

                $contagem = array_fill(0, ESCI_TOTAL_BUCKETS, 0);
                foreach ($trial as $cand) {
                    foreach ($cand["cobertura"] as $idx) {
                        $contagem[$idx]++;
                    }
                }
                $deficit = 0.0;
                for ($b = 0; $b < ESCI_TOTAL_BUCKETS; $b++) {
                    $deficit += max(0, floatval($req[$b] ?? 0) - $contagem[$b]);
                }
                $avTrial = esci_avaliar_selecao($trial, $req, $exato);
                if (
                    $deficit <= 0.01
                    && floatval($avTrial["sobra_exata"]) <= floatval($avAntes["sobra_exata"]) + 0.01
                ) {
                    $selecionados = $trial;
                    $avAntes = $avTrial;
                    $removeu = true;
                    break;
                }
            }
            if (!$removeu) {
                break;
            }
        }

        return $selecionados;
    }
}

if (!function_exists('esci_validar_proposta')) {
    function esci_validar_proposta(array $cenario, array $funcoes, array $selecionados, array $metricas, array $demanda = [], array $operacao = []): array
    {
        $out = [];
        $add = function (string $codigo, string $sev, string $msg, string $entidade = '') use (&$out) {
            $chave = $codigo . "|" . $sev . "|" . $msg . "|" . $entidade;
            if (!isset($out[$chave])) {
                $out[$chave] = [
                    "codigo" => $codigo,
                    "severidade" => $sev,
                    "mensagem" => $msg,
                    "entidade" => $entidade,
                ];
            }
        };

        $inicio = strval($cenario["esci_dt_inicio"] ?? date("Y-m-d"));
        $fim = strval($cenario["esci_dt_fim"] ?? $inicio);
        $baseJornada = esci_base_jornada_efetiva(
            $cenario["esci_tx_baseJornada"] ?? "auto",
            $cenario["esci_nb_jornada"] ?? 42,
            $inicio
        );
        $limite = esci_limite_semanal($inicio, $baseJornada);
        $jornada = floatval($cenario["esci_nb_jornada"] ?? 42);
        $possuiCct = intval($cenario["esci_tx_possuiCct"] ?? 0) === 1;
        $base8h24 = strval($cenario["esci_tx_base8h24"] ?? "nenhuma");
        $janelasPorFuncao = [];
        if (!empty($operacao)) {
            foreach ($funcoes as $fidJanela => $funcaoJanela) {
                $janelasPorFuncao[intval($fidJanela)] = esci_janela_operacao_funcao($operacao, $funcaoJanela);
            }
        }

        if (intval($cenario["esci_tx_escalaMinima"] ?? 0) === 1) {
            $add("DEMANDA_OPCIONAL", "info", "Demanda detalhada ignorada neste cenário. A proposta usa somente a base de Postos/Pessoas de cada função; as faixas de demanda não foram consideradas.");
        }
        if (empty($funcoes)) {
            $add("SEM_FUNCOES", "erro", "Nenhuma função ativa no cenário. Cadastre pelo menos uma função.");
        }

        // Faixas preenchidas são quantidades exatas. Se a combinação de turnos
        // não conseguir evitar toda a sobreposição, o gestor precisa saber.
        $exatoDemanda = is_array($demanda["exato"] ?? null) ? $demanda["exato"] : [];
        $reqDemanda = is_array($demanda["por_funcao"] ?? null) ? $demanda["por_funcao"] : [];
        if (!empty($exatoDemanda) && !empty($reqDemanda)) {
            $covDemanda = [];
            foreach ($selecionados as $cand) {
                $fidCand = intval($cand["funcao_id"] ?? 0);
                if (!isset($covDemanda[$fidCand])) {
                    $covDemanda[$fidCand] = array_fill(0, ESCI_TOTAL_BUCKETS, 0.0);
                }
                foreach (($cand["cobertura"] ?? []) as $idx) {
                    if ($idx >= 0 && $idx < ESCI_TOTAL_BUCKETS) {
                        $covDemanda[$fidCand][$idx]++;
                    }
                }
            }
            foreach ($exatoDemanda as $fidExato => $mascara) {
                $fidExato = intval($fidExato);
                if (!isset($reqDemanda[$fidExato]) || !is_array($mascara)) {
                    continue;
                }
                $excesso = 0.0;
                foreach ($mascara as $idx => $isExato) {
                    if (empty($isExato)) {
                        continue;
                    }
                    $coberto = floatval($covDemanda[$fidExato][$idx] ?? 0);
                    $necessario = floatval($reqDemanda[$fidExato][$idx] ?? 0);
                    if ($coberto > $necessario + 0.001) {
                        $excesso += $coberto - $necessario;
                    }
                }
                if ($excesso > 0.01) {
                    $funcaoExata = $funcoes[$fidExato] ?? null;
                    $nomeExato = $funcaoExata ? esci_funcao_label($funcaoExata) : "Função";
                    $add(
                        "EXATO_ACIMA",
                        "alerta",
                        "Em {$nomeExato}, há horário com quantidade exata acima do solicitado. A proposta não conseguiu evitar toda a sobreposição; ajuste os horários/intervalos ou as faixas.",
                        $nomeExato
                    );
                }
            }
        }

        if ($limite < 42) {
            foreach ($funcoes as $f) {
                if (intval($f["esci_tx_permite12x36"] ?? 0) === 1) {
                    $add(
                        "12X36_BASE_40",
                        "info",
                        "12x36 não entrou na proposta porque a base de 40h é menor que a média de 42h do regime. Para manter 12x36, é necessário ajuste/negociação que reduza a média ou usar outra escala.",
                        esci_funcao_label($f)
                    );
                }
            }
        }
        if (empty($selecionados)) {
            $add("SEM_COBERTURA", "erro", "Não foi possível montar uma proposta de cobertura. Verifique a demanda e os padrões permitidos.");
        }
        if ($baseJornada === "44" && $inicio >= "2026-12-16") {
            $add("BASE_44_ILEGAL", "erro", "A base de 44h é legada e só é permitida até 15/12/2026. Use 42h ou 40h.");
        }
        if ($baseJornada === "42" && $inicio >= "2027-12-16") {
            $add("BASE_42_ILEGAL", "erro", "A base de 42h não é permitida a partir de 16/12/2027. Use a base de 40h.");
        }
        if ($jornada > $limite + 0.01) {
            $add("JORNADA_ACIMA_LIMITE", "erro", "A base semanal de " . number_format($jornada, 2, ',', '') . "h excede o limite de " . number_format($limite, 0) . "h para " . esci_data_br($inicio) . ".");
        }
        if ($base8h24 === "cct" && !$possuiCct) {
            $add("BASE_8H24_SEM_CCT", "erro", "A base legal para 8h24 foi marcada como CCT, mas o cenário não indica CCT ativa.");
        }
        if ($base8h24 === "stf") {
            $add("BASE_8H24_STF", "info", "A distribuição de 42h em 8h24 está apoiada em decisão judicial. Confirme a vigência e o alcance antes de usar na prática.");
        }
        if ($base8h24 === "nenhuma" && $jornada > 40.01 && $inicio >= "2026-12-16") {
            $add("SEM_BASE_8H24", "alerta", "Base semanal de 42h sem acordo para 8h24: a proposta usa turnos de 8h (40h) para não criar 8h24 sem base legal.");
        }
        if ($baseJornada === "42" && $base8h24 !== "nenhuma" && $limite >= 42) {
            $comparouRegimes = false;
            foreach ($funcoes as $funcaoBase) {
                if (
                    intval($funcaoBase["esci_tx_permite5x2"] ?? 0) === 1
                    && intval($funcaoBase["esci_tx_permite12x36"] ?? 0) === 1
                ) {
                    $comparouRegimes = true;
                }
            }
            $tem5x2Selecionado = false;
            $tem12x36Selecionado = false;
            foreach ($selecionados as $candSel) {
                $regimeSel = strval($candSel["regime"] ?? "");
                if ($regimeSel === "5x2") {
                    $tem5x2Selecionado = true;
                } elseif ($regimeSel === "12x36") {
                    $tem12x36Selecionado = true;
                }
            }
            if ($tem5x2Selecionado) {
                $add("FORCA_8H24", "info", "Base de 42h com acordo para 8h24: os turnos 5x2 são calculados em 8h24 por dia (42h/semana).");
            }
            if ($comparouRegimes) {
                $mensagemRegimes = "As funções que permitem 5x2 e 12x36 foram comparadas.";
                if ($tem12x36Selecionado && !$tem5x2Selecionado) {
                    $mensagemRegimes .= " A proposta usou 12x36 porque ele atende melhor as quantidades exatas por horário.";
                } elseif ($tem12x36Selecionado && $tem5x2Selecionado) {
                    $mensagemRegimes .= " A proposta combinou 5x2 e 12x36 conforme a melhor cobertura.";
                } else {
                    $mensagemRegimes .= " A proposta usou 5x2 porque ele atende melhor as quantidades exatas por horário.";
                }
                $add("COMPARA_5X2_12X36", "info", $mensagemRegimes);
            }
        }

        $tem12x36 = false;
        $tem6x1 = false;
        $tem5x2 = false;
        $tem8h24 = false;

        foreach ($selecionados as $cand) {
            $fid = intval($cand["funcao_id"]);
            $funcao = $funcoes[$fid] ?? null;
            $nomeFuncao = $funcao ? esci_funcao_label($funcao) : "Função";
            $regime = strval($cand["regime"]);
            if ($regime === "12x36") {
                $tem12x36 = true;
            }
            if ($regime === "6x1") {
                $tem6x1 = true;
            }
            if ($regime === "5x2") {
                $tem5x2 = true;
                if (floatval($cand["duracao_efetiva"] ?? $cand["duracao"]) > 8.01) {
                    $tem8h24 = true;
                }
            }

            $horasSemana = floatval($cand["horas_empregado"]);
            if ($horasSemana > $limite + 0.01) {
                $add("CAND_JORNADA", "erro", "Turno de {$regime} em {$nomeFuncao} tem " . number_format($horasSemana, 2, ',', '') . "h/semana, acima do limite de " . number_format($limite, 0) . "h.", $nomeFuncao);
            }
            if (isset($janelasPorFuncao[$fid])) {
                $presencaTurno = floatval($cand["duracao_presenca"] ?? $cand["duracao"]);
                if (!esci_turno_cabe_janela($cand["dias"] ?? [], intval($cand["inicio"]), $presencaTurno, $janelasPorFuncao[$fid])) {
                    $horarioTurno = esci_min_to_time($cand["inicio"]) . "–" . esci_min_to_time($cand["fim"]);
                    $add(
                        "CAND_FORA_OPERACAO",
                        "erro",
                        "Turno de {$regime} em {$nomeFuncao} ({$horarioTurno}) está fora do horário de funcionamento da operação/função.",
                        $nomeFuncao
                    );
                }
            }

            if ($regime === "5x2") {
                if (count($cand["dias"]) !== 5) {
                    $add("CAND_5X2_DIAS", "erro", "Turno 5x2 em {$nomeFuncao} não tem exatamente 5 dias de trabalho.", $nomeFuncao);
                }
                if (($cand["inicio"] + (floatval($cand["duracao_presenca"] ?? $cand["duracao"]) * 60)) > 1440) {
                    foreach ($cand["dias"] as $diaTrab) {
                        $diaSeguinte = (intval($diaTrab) + 1) % 7;
                        if (!in_array($diaSeguinte, array_map('intval', $cand["dias"]), true)) {
                            $add("CAND_NOTURNO_FOLGA", "alerta", "Turno noturno de {$nomeFuncao} avança para o dia seguinte e pode invadir uma folga. Valide o DSR e a folga de 24h.", $nomeFuncao);
                            break;
                        }
                    }
                }
                if (floatval($cand["duracao_efetiva"] ?? $cand["duracao"]) > 8.01 && $base8h24 === "nenhuma") {
                    $add("CAND_8H24_SEM_BASE", "erro", "Turno de 8h24 em {$nomeFuncao} sem CCT ou base judicial.", $nomeFuncao);
                }
                if (floatval($cand["intervalo"]) < 30 && floatval($cand["duracao_presenca"] ?? $cand["duracao"]) > 6) {
                    $add("CAND_INTERVALO", "erro", "Turno de {$nomeFuncao} tem intervalo inferior a 30 minutos.", $nomeFuncao);
                } elseif (floatval($cand["intervalo"]) < 60 && floatval($cand["duracao_presenca"] ?? $cand["duracao"]) > 6 && !$possuiCct) {
                    $add("CAND_INTERVALO_CCT", "alerta", "Intervalo de 30 a 59 minutos em {$nomeFuncao} exige previsão em CCT.", $nomeFuncao);
                }
            }

            if ($regime === "12x36") {
                if (abs(floatval($cand["duracao"]) - 12) > 0.01) {
                    $add("CAND_12X36_DURACAO", "erro", "Turno 12x36 em {$nomeFuncao} não tem 12h de duração.", $nomeFuncao);
                }
                if (!$possuiCct) {
                    $add("CAND_12X36_BASE", "alerta", "12x36 em {$nomeFuncao}: confirme acordo individual escrito ou CCT.", $nomeFuncao);
                }
                $add("CAND_12X36_RSR", "alerta", "12x36 em {$nomeFuncao}: validar o enquadramento dos dois dias de repouso semanal e o intervalo.", $nomeFuncao);
                if ($fim >= "2027-12-16" || $inicio >= "2027-12-16") {
                    $add("CAND_12X36_2027", "alerta", "12x36 em {$nomeFuncao} tem média de 42h e, a partir de 16/12/2027, o teto cai para 40h. Planeje folga adicional, plantão menor ou regime diferenciado.", $nomeFuncao);
                }
            }

            if ($regime === "6x1") {
                if ($fim >= "2026-12-16" || $inicio >= "2026-12-16") {
                    $add("CAND_6X1_FIM", "erro", "6x1 em {$nomeFuncao} não é mais regra geral a partir de 16/12/2026. Migre para 5x2, 12x36 ou regime excepcional.", $nomeFuncao);
                } else {
                    $add("CAND_6X1_LEGADO", "alerta", "6x1 em {$nomeFuncao} é legado e deve ser migrado antes de 16/12/2026.", $nomeFuncao);
                }
                if (count($cand["dias"]) !== 6) {
                    $add("CAND_6X1_DIAS", "erro", "Turno 6x1 em {$nomeFuncao} não tem 6 dias de trabalho.", $nomeFuncao);
                }
            }
        }

        if ($tem8h24 && $base8h24 === "nenhuma") {
            $add("8H24_SEM_BASE", "erro", "Há turno de 8h24 sem base legal. Atualize a CCT/decisão ou use 8h/dia (40h).");
        }
        if ($tem12x36 && !$possuiCct) {
            $add("12X36_SEM_CCT", "alerta", "Há 12x36 no cenário. A CLT exige acordo individual escrito ou CCT; confirme a base legal.");
        }
        if ($tem6x1 && $fim >= "2026-12-16") {
            $add("6X1_FIM", "erro", "O cenário termina depois de 15/12/2026 e ainda contém 6x1. A regra geral foi extinta.");
        }
        if ($tem5x2) {
            $temFolgaDomingo = false;
            foreach ($selecionados as $cand) {
                if (strval($cand["regime"] ?? "") !== "5x2") {
                    continue;
                }
                if (!in_array(0, array_map('intval', $cand["dias"] ?? []), true)) {
                    $temFolgaDomingo = true;
                    break;
                }
            }
            if ($temFolgaDomingo) {
                $add("DOMINGO_FOLGA", "info", "5x2: há folgas no domingo na semana base; a escala nominal mostra o rodízio de domingos nas próximas 4 semanas.");
            } else {
                $add("DOMINGO_SEM_FOLGA", "alerta", "5x2: nenhuma folga dominical na semana base. Ajuste a demanda ou as folgas para cumprir a preferência legal pelo domingo.");
            }
            $add("5X2_RSR", "info", "5x2: conferir se as duas folgas semanais estão sendo concedidas, uma delas preferencialmente no domingo.");
        }

        if (($metricas["cobertura"] ?? 0) < 99.0) {
            $add("COBERTURA_INCOMPLETA", "alerta", "A cobertura ficou em " . number_format(floatval($metricas["cobertura"] ?? 0), 1, ',', '') . "%. Ajuste demanda, padrões ou pessoas.");
        }
        if (($metricas["deficit_horas"] ?? 0) > 0.01) {
            $add("DEFICIT", "alerta", "Ainda há " . number_format(floatval($metricas["deficit_horas"]), 1, ',', '') . "h/semana sem cobertura.");
        }

        return array_values($out);
    }
}

if (!function_exists('esci_gerar_proposta')) {
    /**
     * Gera, calcula e persiste uma proposta. Retorna ['ok'=>bool, ...].
     */
    function esci_gerar_proposta(int $cenarioId, bool $persistir = true): array
    {
        $cenario = esci_cenario($cenarioId);
        if (!$cenario) {
            return ["ok" => false, "erro" => "Cenário não encontrado."];
        }
        $funcoes = esci_funcoes($cenarioId);
        if (empty($funcoes)) {
            return ["ok" => false, "erro" => "Cadastre pelo menos uma função antes de gerar a proposta."];
        }
        $operacao = esci_operacao($cenarioId);
        $faixas = esci_faixas($cenarioId);
        $demanda = esci_calcular_demanda($cenario, $funcoes, $operacao, $faixas);

        $selecionados = [];
        $coberturaPorFuncao = [];
        $funcoesPorId = [];
        foreach ($funcoes as $f) {
            $fid = intval($f["esci_nb_id"]);
            $funcoesPorId[$fid] = $f;
            $req = $demanda["por_funcao"][$fid] ?? array_fill(0, ESCI_TOTAL_BUCKETS, 0.0);
            $exato = $demanda["exato"][$fid] ?? array_fill(0, ESCI_TOTAL_BUCKETS, 0);
            $janelas = esci_janela_operacao_funcao($operacao, $f);
            $cands = esci_gerar_candidatos($cenario, $f, $operacao, $req);
            $sel = esci_melhor_selecao($req, $cands, $exato, $janelas);
            foreach ($sel as &$cand) {
                // As folgas podem ter mudado; o adicional de domingo/feriado
                // e o custo precisam ser recalculados.
                $custo = esci_custo_candidato($cenario, $f, $cand);
                $cand["custo_semana"] = $custo["semana"];
                $cand["custo_mes"] = $custo["mes"];
                $cand["horas_semana"] = $custo["horas_semana"];
                $cand["horas_presenca"] = $custo["horas_presenca"];
                $cand["horas_noturnas"] = $custo["horas_noturnas"];
                $cand["horas_domingo"] = $custo["horas_domingo"];
                $cand["funcao_id"] = $fid;
                $cand["funcao_nome"] = esci_funcao_label($f);
                $selecionados[] = $cand;
            }
            unset($cand);
            $cobertura = array_fill(0, ESCI_TOTAL_BUCKETS, 0.0);
            foreach ($sel as $cand) {
                foreach ($cand["cobertura"] as $idx) {
                    $cobertura[$idx] += 1;
                }
            }
            $coberturaPorFuncao[$fid] = $cobertura;
        }

        $reqTotal = 0.0;
        $cobertoTotal = 0.0;
        $deficitHoras = 0.0;
        $sobraHoras = 0.0;
        foreach ($funcoes as $f) {
            $fid = intval($f["esci_nb_id"]);
            $req = $demanda["por_funcao"][$fid] ?? [];
            $cov = $coberturaPorFuncao[$fid] ?? [];
            foreach ($req as $i => $r) {
                $c = $cov[$i] ?? 0;
                $reqTotal += $r;
                $cobertoTotal += min($r, $c);
                $deficitHoras += max(0, $r - $c) * (ESCI_BUCKET_MIN / 60);
                $sobraHoras += max(0, $c - $r) * (ESCI_BUCKET_MIN / 60);
            }
        }

        $coberturaPct = $reqTotal > 0 ? ($cobertoTotal / $reqTotal) * 100 : 100.0;
        $headcountBase = 0;
        $custoBase = 0.0;
        foreach ($selecionados as $cand) {
            $headcountBase += intval($cand["headcount"]);
            $custoBase += floatval($cand["custo_mes"]);
        }
        $ausencia = max(0, min(80, floatval($cenario["esci_nb_absenteismo"] ?? 10))) / 100;
        $reserva = $ausencia > 0 && $ausencia < 1 ? intval(ceil($headcountBase * ($ausencia / (1 - $ausencia)))) : 0;
        $custoMedio = $headcountBase > 0 ? ($custoBase / $headcountBase) : 0;
        $custoReserva = $reserva * $custoMedio;
        $custoTotal = $custoBase + $custoReserva;
        $jornada = max(1, floatval($cenario["esci_nb_jornada"] ?? 42));
        $fteNominal = $demanda["horas"] / $jornada;
        $fteAjustado = $ausencia < 1 ? ($demanda["horas"] / ($jornada * (1 - $ausencia))) : $fteNominal;

        $metricas = [
            "horas" => $demanda["horas"],
            "horas_funcao" => $demanda["horas_funcao"],
            "headcount_base" => $headcountBase,
            "headcount_reserva" => $reserva,
            "headcount_total" => $headcountBase + $reserva,
            "fte_nominal" => round($fteNominal, 2),
            "fte_ajustado" => round($fteAjustado, 2),
            "custo_base" => round($custoBase, 2),
            "custo_reserva" => round($custoReserva, 2),
            "custo_total" => round($custoTotal, 2),
            "cobertura" => round($coberturaPct, 2),
            "deficit_horas" => round($deficitHoras, 2),
            "sobra_horas" => round($sobraHoras, 2),
        ];

        $validacoes = esci_validar_proposta($cenario, $funcoesPorId, $selecionados, $metricas, $demanda, $operacao);

        $propostaId = 0;
        if ($persistir) {
            $rs = query("SELECT COALESCE(MAX(esci_nb_versao),0) AS v FROM esci_proposta WHERE esci_nb_cenario = ?", "i", [$cenarioId]);
            $row = $rs ? mysqli_fetch_assoc($rs) : null;
            $versao = intval($row["v"] ?? 0) + 1;
            $resumo = [
                "req" => $demanda["por_funcao"],
                "cov" => $coberturaPorFuncao,
                "funcoes" => array_map(function ($f) {
                    return strval($f["esci_tx_nome"]);
                }, $funcoesPorId),
                "horas_funcao" => $demanda["horas_funcao"],
            ];
            query(
                "INSERT INTO esci_proposta
                    (esci_nb_cenario, esci_nb_versao, esci_tx_status, esci_nb_headcountBase, esci_nb_headcountReserva,
                     esci_nb_headcountTotal, esci_nb_fteNominal, esci_nb_fteAjustado, esci_nb_custoBase, esci_nb_custoTotal,
                     esci_nb_cobertura, esci_nb_deficitHoras, esci_nb_sobraHoras, esci_tx_resumo,
                     esci_tx_escalaMinima, esci_tx_dataCadastro)
                 VALUES (?,?, 'calculada', ?,?,?,?,?,?,?,?,?,?,?,?, NOW())",
                "iiiiidddddddsi",
                [
                    $cenarioId, $versao, $metricas["headcount_base"], $metricas["headcount_reserva"],
                    $metricas["headcount_total"], $metricas["fte_nominal"], $metricas["fte_ajustado"],
                    $metricas["custo_base"], $metricas["custo_total"], $metricas["cobertura"],
                    $metricas["deficit_horas"], $metricas["sobra_horas"], json_encode($resumo, JSON_UNESCAPED_UNICODE),
                    intval($cenario["esci_tx_escalaMinima"] ?? 0),
                ]
            );
            $propostaId = intval(mysqli_insert_id($GLOBALS["conn"]));

            if ($propostaId > 0) {
                $grupos = [];
                foreach ($selecionados as $cand) {
                    $chave = implode("|", [
                        $cand["funcao_id"], $cand["regime"], $cand["inicio"], $cand["fim"],
                        $cand["dias_str"], $cand["codigo"],
                    ]);
                    if (!isset($grupos[$chave])) {
                        $grupos[$chave] = [
                            "funcao_id" => $cand["funcao_id"],
                            "funcao_nome" => $cand["funcao_nome"],
                            "regime" => $cand["regime"],
                            "codigo" => $cand["codigo"],
                            "inicio" => $cand["inicio"],
                            "fim" => $cand["fim"],
                            "dias_str" => $cand["dias_str"],
                            "vagas" => 0,
                            "headcount" => 0,
                            "horas_semana" => 0,
                            "custo_mes" => 0,
                            "detalhe" => [
                                "duracao" => $cand["duracao"],
                                "duracao_presenca" => $cand["duracao_presenca"] ?? $cand["duracao"],
                                "duracao_efetiva" => $cand["duracao_efetiva"] ?? $cand["duracao"],
                                "intervalo" => $cand["intervalo"],
                                "horas_empregado" => $cand["horas_empregado"],
                                "horas_presenca" => $cand["horas_presenca"] ?? null,
                                "horas_noturnas" => $cand["horas_noturnas"],
                                "horas_domingo" => $cand["horas_domingo"],
                            ],
                        ];
                    }
                    $grupos[$chave]["vagas"]++;
                    $grupos[$chave]["headcount"] += intval($cand["headcount"]);
                    $grupos[$chave]["horas_semana"] += floatval($cand["horas_semana"]);
                    $grupos[$chave]["custo_mes"] += floatval($cand["custo_mes"]);
                }
                foreach ($grupos as $g) {
                    query(
                        "INSERT INTO esci_proposta_turno
                            (esci_nb_proposta, esci_nb_funcao, esci_tx_funcao, esci_tx_regime, esci_tx_codigoPadrao,
                             esci_nb_inicioMin, esci_nb_fimMin, esci_tx_dias, esci_nb_vagas, esci_nb_headcount,
                             esci_nb_horasSemana, esci_nb_custoMes, esci_tx_detalhe)
                         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)",
                        "iisssiisiidds",
                        [
                            $propostaId, $g["funcao_id"], $g["funcao_nome"], $g["regime"], $g["codigo"],
                            $g["inicio"], $g["fim"], $g["dias_str"], $g["vagas"], $g["headcount"],
                            $g["horas_semana"], $g["custo_mes"], json_encode($g["detalhe"], JSON_UNESCAPED_UNICODE),
                        ]
                    );
                }
                foreach ($validacoes as $v) {
                    query(
                        "INSERT INTO esci_validacao
                            (esci_nb_proposta, esci_tx_codigo, esci_tx_severidade, esci_tx_mensagem, esci_tx_entidade, esci_tx_detalhe)
                         VALUES (?,?,?,?,?,NULL)",
                        "issss",
                        [$propostaId, $v["codigo"], $v["severidade"], $v["mensagem"], $v["entidade"]]
                    );
                }
                query("UPDATE esci_cenario SET esci_tx_status = 'calculado', esci_tx_dataAtualiza = NOW() WHERE esci_nb_id = ?", "i", [$cenarioId]);
            }
        }

        return [
            "ok" => true,
            "proposta_id" => $propostaId,
            "metricas" => $metricas,
            "validacoes" => $validacoes,
            "selecionados" => $selecionados,
        ];
    }
}
