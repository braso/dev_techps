<?php
/**
 * Motor de apuração do módulo.
 *
 * Lê a configuração versionada, consulta as fontes, aplica as réguas e grava
 * um snapshot em gam_apuracao / gam_apuracao_item.
 */

if (!function_exists('gam_motor_carregar_versao')) {
    function gam_motor_carregar_versao(int $versaoId): ?array
    {
        $rs = query(
            "SELECT v.*, p.gpr_tx_nome, p.gpr_nb_empresa, p.gpr_nb_valorMaxCentavos,
                    p.gpr_tx_status AS programa_status
               FROM gam_programa_versao v
               JOIN gam_programa p ON p.gpr_nb_id = v.gav_nb_programa
              WHERE v.gav_nb_id = ? LIMIT 1",
            "i",
            [$versaoId]
        );
        return $rs ? (mysqli_fetch_assoc($rs) ?: null) : null;
    }
}

if (!function_exists('gam_motor_etapa')) {
    /**
     * Etapa 1, 2 ou 3+ do participante na competência.
     * O primeiro mês de adesão é a etapa 1.
     */
    function gam_motor_etapa(array $participante, string $competencia): int
    {
        $manual = intval($participante["gpa_nb_etapaManual"] ?? 0);
        if ($manual > 0) {
            return max(1, min(3, $manual));
        }

        $adesao = trim(strval($participante["gpa_dt_adesao"] ?? ""));
        if ($adesao === "" || strlen($adesao) < 7) {
            return 1;
        }
        $adesaoYm = substr($adesao, 0, 7) . "-01";
        $compYm = $competencia . "-01";
        $d1 = DateTime::createFromFormat("Y-m-d", $adesaoYm);
        $d2 = DateTime::createFromFormat("Y-m-d", $compYm);
        if (!$d1 || !$d2) {
            return 1;
        }
        $diff = ((int) $d2->format("Y") - (int) $d1->format("Y")) * 12
            + ((int) $d2->format("n") - (int) $d1->format("n"));
        return max(1, min(3, $diff + 1));
    }
}

if (!function_exists('gam_motor_cargo')) {
    function gam_motor_cargo(array $participante): string
    {
        $cargo = trim(strval($participante["gpa_tx_cargo"] ?? ""));
        if (in_array($cargo, ["Motorista", "Ajudante"], true)) {
            return $cargo;
        }
        $ocupacao = trim(strval($participante["enti_tx_ocupacao"] ?? ""));
        if (in_array($ocupacao, ["Motorista", "Ajudante"], true)) {
            return $ocupacao;
        }
        return "todos";
    }
}

if (!function_exists('gam_motor_participantes')) {
    /**
     * Participantes ativos do programa na empresa.
     * Se ainda não houver participantes cadastrados, cria a partir dos
     * motoristas/ajudantes ativos da empresa, com adesão na vigência da versão.
     */
    function gam_motor_participantes(int $programaId, int $empresaId, string $competencia, string $dataAdesaoPadrao): array
    {
        $sql = "SELECT p.*, e.enti_tx_nome, e.enti_tx_matricula, e.enti_tx_ocupacao
                  FROM gam_participante p
                  JOIN entidade e ON e.enti_nb_id = p.gpa_nb_entidade
                 WHERE p.gpa_nb_programa = ?
                   AND p.gpa_tx_status = 'ativo'
                   AND (? = 0 OR e.enti_nb_empresa = ?)
                   AND (p.gpa_dt_saida IS NULL OR p.gpa_dt_saida >= ?)
                 ORDER BY e.enti_tx_nome ASC";
        $periodo = gam_fonte_intervalo_empresa($empresaId, $competencia);
        $inicioCompetencia = $periodo["inicio"];

        // Completa participantes que ainda não existem para o programa/empresa.
        $sqlFunc = "SELECT e.enti_nb_id, e.enti_tx_nome, e.enti_tx_matricula, e.enti_tx_ocupacao
                      FROM entidade e
                     WHERE e.enti_tx_status = 'ativo'
                       AND (? = 0 OR e.enti_nb_empresa = ?)
                       AND e.enti_tx_ocupacao IN ('Motorista', 'Ajudante')
                       AND NOT EXISTS (
                            SELECT 1 FROM gam_participante p
                             WHERE p.gpa_nb_programa = ? AND p.gpa_nb_entidade = e.enti_nb_id
                       )
                     ORDER BY e.enti_tx_nome ASC";
        $rs = query($sqlFunc, "iii", [$empresaId, $empresaId, $programaId]);
        $faltantes = $rs ? mysqli_fetch_all($rs, MYSQLI_ASSOC) : [];
        if (!empty($faltantes)) {
            $adesao = trim($dataAdesaoPadrao) !== "" ? substr($dataAdesaoPadrao, 0, 10) : ($competencia . "-01");
            foreach ($faltantes as $funcionario) {
                $cargo = in_array(strval($funcionario["enti_tx_ocupacao"]), ["Motorista", "Ajudante"], true)
                    ? strval($funcionario["enti_tx_ocupacao"])
                    : "todos";
                query(
                    "INSERT INTO gam_participante
                        (gpa_nb_programa, gpa_nb_entidade, gpa_tx_cargo, gpa_dt_adesao, gpa_nb_etapaManual, gpa_tx_status)
                     VALUES (?, ?, ?, ?, NULL, 'ativo')",
                    "iiss",
                    [$programaId, intval($funcionario["enti_nb_id"]), $cargo, $adesao]
                );
                if (gam_sql_erro() !== "") {
                    throw new RuntimeException("Falha ao criar participante: " . gam_sql_erro());
                }
            }
        }

        $rs = query($sql, "iiis", [$programaId, $empresaId, $empresaId, $inicioCompetencia]);
        return $rs ? mysqli_fetch_all($rs, MYSQLI_ASSOC) : [];
    }
}

if (!function_exists('gam_motor_pilar_detalhe')) {
    /**
     * Localiza um pilar no JSON de detalhe do item.
     */
    function gam_motor_pilar_detalhe(array $detalhe, string $codigo): ?array
    {
        foreach (($detalhe["pilares"] ?? []) as $pilar) {
            if (strval($pilar["codigo"] ?? "") === $codigo) {
                return $pilar;
            }
        }
        return null;
    }
}

if (!function_exists('gam_motor_bandas')) {    /**
     * Faixas de uma métrica para o cargo/etapa, com fallback para "todos".
     */
    function gam_motor_bandas(int $metricaId, string $cargo, int $etapa): array
    {
        $cargos = [$cargo];
        if ($cargo !== "todos") {
            $cargos[] = "todos";
        }
        foreach ($cargos as $cargoTentativa) {
            $rs = query(
                "SELECT * FROM gam_regua
                  WHERE gru_nb_metrica = ? AND gru_tx_cargo = ?
                    AND gru_nb_etapaInicio <= ? AND gru_nb_etapaFim >= ?
                  ORDER BY gru_nb_ordem",
                "isii",
                [$metricaId, $cargoTentativa, $etapa, $etapa]
            );
            $bandas = $rs ? mysqli_fetch_all($rs, MYSQLI_ASSOC) : [];
            if (!empty($bandas)) {
                return $bandas;
            }
        }
        return [];
    }
}

if (!function_exists('gam_motor_regua')) {
    function gam_motor_regua(array $bandas, float $valor): ?array
    {
        foreach ($bandas as $banda) {
            $min = floatval($banda["gru_nb_limiteInferior"]);
            $max = $banda["gru_nb_limiteSuperior"] !== null
                ? floatval($banda["gru_nb_limiteSuperior"])
                : null;
            if ($valor >= $min && ($max === null || $valor <= $max)) {
                return $banda;
            }
        }
        return null;
    }
}

if (!function_exists('gam_motor_calcular_metrica')) {
    function gam_motor_calcular_metrica(
        array $metrica,
        array $participante,
        array $pilar,
        string $competencia,
        int $empresaId
    ): array {
        $filtro = [];
        $filtroJson = trim(strval($metrica["gme_tx_filtroJson"] ?? ""));
        if ($filtroJson !== "") {
            $decoded = json_decode($filtroJson, true);
            if (is_array($decoded)) {
                $filtro = $decoded;
            }
        }

        $fonte = gam_fonte_coletar(
            strval($metrica["gme_tx_fonte"]),
            intval($participante["gpa_nb_entidade"]),
            $competencia,
            $empresaId,
            $filtro
        );

        $cargo = gam_motor_cargo($participante);
        $etapa = gam_motor_etapa($participante, $competencia);
        $bandas = gam_motor_bandas(intval($metrica["gme_nb_id"]), $cargo, $etapa);
        $valor = floatval($fonte["valor"] ?? 0);
        $regua = gam_motor_regua($bandas, $valor);

        $percentualBp = $regua ? intval($regua["gru_nb_percentualBp"]) : 0;
        $tetoPilar = intval($pilar["gpi_nb_tetoCentavos"]);
        $valorCentavos = intval(round($tetoPilar * $percentualBp / 10000));
        $status = strval($fonte["status"] ?? "erro");
        if (!$regua && !in_array($status, ["sem_dados", "erro", "divergente"], true)) {
            $status = "sem_regra";
        }

        return [
            "codigo" => strval($metrica["gme_tx_codigo"]),
            "nome" => strval($metrica["gme_tx_nome"]),
            "tipo" => strval($metrica["gme_tx_tipo"]),
            "fonte" => strval($metrica["gme_tx_fonte"]),
            "campo" => strval($metrica["gme_tx_campoFonte"] ?? ""),
            "agregacao" => strval($metrica["gme_tx_agregacao"] ?? "soma"),
            "sentido" => strval($metrica["gme_tx_sentido"] ?? "menor_melhor"),
            "status" => $status,
            "valor" => $valor,
            "unidade" => gam_metrica_unidade(strval($metrica["gme_tx_codigo"]), strval($metrica["gme_tx_tipo"])),
            "cargo" => $cargo,
            "etapa" => $etapa,
            "detalhe_fonte" => strval($fonte["detalhe"] ?? ""),
            "evidencia" => $fonte["evidencia"] ?? [],
            "regua" => $regua ? [
                "nome" => strval($regua["gru_tx_nome"]),
                "cor" => strval($regua["gru_tx_cor"] ?? ""),
                "limiteInferior" => floatval($regua["gru_nb_limiteInferior"]),
                "limiteSuperior" => $regua["gru_nb_limiteSuperior"] !== null
                    ? floatval($regua["gru_nb_limiteSuperior"])
                    : null,
                "percentualBp" => intval($regua["gru_nb_percentualBp"]),
            ] : null,
            "percentualBp" => $percentualBp,
            "valorCentavos" => $valorCentavos,
        ];
    }
}

if (!function_exists('gam_motor_calcular_pilar')) {
    function gam_motor_calcular_pilar(
        array $pilar,
        array $metricas,
        array $participante,
        string $competencia,
        int $empresaId
    ): array {
        $detalhes = [];
        $percentuais = [];
        $pesos = [];
        $statusPilar = "ok";

        foreach ($metricas as $metrica) {
            $detalhe = gam_motor_calcular_metrica($metrica, $participante, $pilar, $competencia, $empresaId);
            $detalhes[] = $detalhe;
            $percentuais[] = intval($detalhe["percentualBp"]);
            $pesos[] = max(1, intval($metrica["gme_nb_pesoInternoBp"] ?? 10000));

            if (in_array($detalhe["status"], ["sem_dados", "erro", "sem_regra", "divergente"], true)) {
                $statusPilar = "pendente";
            } elseif ($detalhe["status"] === "preliminar" && $statusPilar === "ok") {
                $statusPilar = "preliminar";
            }
        }

        $modo = !empty($metricas) ? strval($metricas[0]["gme_tx_modo"] ?? "todas") : "todas";
        $percentualBp = 0;
        if (!empty($percentuais)) {
            if ($modo === "media") {
                $somaPesos = array_sum($pesos);
                $soma = 0;
                foreach ($percentuais as $i => $pct) {
                    $soma += $pct * $pesos[$i];
                }
                $percentualBp = $somaPesos > 0 ? intval(round($soma / $somaPesos)) : 0;
            } else {
                $percentualBp = min($percentuais);
            }
        }

        $teto = intval($pilar["gpi_nb_tetoCentavos"]);
        $piso = intval($pilar["gpi_nb_pisoCentavos"]);
        $valorCentavos = intval(round($teto * $percentualBp / 10000));
        $valorCentavos = max($piso, min($teto, $valorCentavos));
        $pontosMax = intval($pilar["gpi_nb_pontosMax"] ?? 0);
        $pontos = intval(round($pontosMax * $percentualBp / 10000));
        if (in_array($statusPilar, ["pendente", "sem_metrica"], true)) {
            // Dado faltante não paga: o valor fica confirmado apenas quando a fonte existir.
            $percentualBp = 0;
            $valorCentavos = 0;
            $pontos = 0;
        }

        if (empty($metricas)) {
            $statusPilar = "sem_metrica";
        }

        return [
            "codigo" => strval($pilar["gpi_tx_codigo"]),
            "nome" => strval($pilar["gpi_tx_nome"]),
            "ordem" => intval($pilar["gpi_nb_ordem"]),
            "tetoCentavos" => $teto,
            "pisoCentavos" => $piso,
            "percentualBp" => $percentualBp,
            "valorCentavos" => $valorCentavos,
            "pontosMax" => $pontosMax,
            "pontos" => $pontos,
            "modo" => $modo,
            "status" => $statusPilar,
            "metricas" => $detalhes,
        ];
    }
}

if (!function_exists('gam_motor_apurar')) {
    /**
     * Calcula e grava uma nova revisão da apuração.
     *
     * @return array{ok:bool, mensagem:string, apuracao_id?:int, revisao?:int, resumo?:array}
     */
    function gam_motor_apurar(int $versaoId, int $empresaId, string $competencia): array
    {
        global $conn;

        $versao = gam_motor_carregar_versao($versaoId);
        if (!$versao) {
            return ["ok" => false, "mensagem" => "Versão não encontrada."];
        }
        if (!in_array(strval($versao["gav_tx_status"]), ["rascunho", "em_simulacao", "aprovada", "publicada"], true)) {
            return ["ok" => false, "mensagem" => "Esta versão não pode ser apurada no status atual."];
        }

        $competencia = gam_competencia_parse($competencia);
        if ($competencia === "") {
            return ["ok" => false, "mensagem" => "Competência inválida. Use MM/AAAA."];
        }

        $empresaId = intval($empresaId);
        $empresaPrograma = intval($versao["gpr_nb_empresa"]);
        if ($empresaId <= 0) {
            $empresaId = $empresaPrograma;
        }
        if ($empresaId <= 0) {
            return ["ok" => false, "mensagem" => "Selecione a empresa da apuração."];
        }
        if ($empresaPrograma > 0 && $empresaId !== $empresaPrograma) {
            return ["ok" => false, "mensagem" => "A empresa selecionada não é a empresa do programa."];
        }

        $rs = query(
            "SELECT * FROM gam_pilar
              WHERE gpi_nb_versao = ? AND gpi_tx_status = 'ativo'
              ORDER BY gpi_nb_ordem, gpi_nb_id",
            "i",
            [$versaoId]
        );
        $pilares = $rs ? mysqli_fetch_all($rs, MYSQLI_ASSOC) : [];
        if (empty($pilares)) {
            return ["ok" => false, "mensagem" => "A versão não tem pilares ativos."];
        }

        $metricasPorPilar = [];
        foreach ($pilares as $pilar) {
            $rs = query(
                "SELECT * FROM gam_metrica
                  WHERE gme_nb_pilar = ? AND gme_tx_status = 'ativo'
                  ORDER BY gme_nb_id",
                "i",
                [$pilar["gpi_nb_id"]]
            );
            $metricasPorPilar[intval($pilar["gpi_nb_id"])] = $rs ? mysqli_fetch_all($rs, MYSQLI_ASSOC) : [];
        }

        $dataAdesao = trim(strval($versao["gav_dt_vigenciaInicio"] ?? ""));
        if ($dataAdesao === "") {
            $dataAdesao = $competencia . "-01";
        }

        try {
            $participantes = gam_motor_participantes(
                intval($versao["gav_nb_programa"]),
                $empresaId,
                $competencia,
                $dataAdesao
            );
        } catch (Throwable $e) {
            return ["ok" => false, "mensagem" => $e->getMessage()];
        }
        if (empty($participantes)) {
            return ["ok" => false, "mensagem" => "Nenhum participante ativo encontrado para a empresa."];
        }

        $tetoPrograma = intval($versao["gpr_nb_valorMaxCentavos"]);
        $itens = [];
        $detalhesParaHash = [];

        foreach ($participantes as $participante) {
            $cargo = gam_motor_cargo($participante);
            $etapa = gam_motor_etapa($participante, $competencia);
            $pilaresDetalhe = [];
            $total = 0;
            $pontosTotal = 0;
            $pontosMaxTotal = 0;
            $statusItem = "calculado";

            foreach ($pilares as $pilar) {
                $metricas = $metricasPorPilar[intval($pilar["gpi_nb_id"])] ?? [];
                $detalhePilar = gam_motor_calcular_pilar($pilar, $metricas, $participante, $competencia, $empresaId);
                $pilaresDetalhe[] = $detalhePilar;
                $total += intval($detalhePilar["valorCentavos"]);
                $pontosTotal += intval($detalhePilar["pontos"]);
                $pontosMaxTotal += intval($detalhePilar["pontosMax"]);
                if (in_array($detalhePilar["status"], ["pendente", "sem_metrica"], true)) {
                    $statusItem = "pendente";
                } elseif ($detalhePilar["status"] === "preliminar" && $statusItem === "calculado") {
                    $statusItem = "preliminar";
                }
            }

            $liquido = $tetoPrograma > 0 ? min($total, $tetoPrograma) : $total;
            $detalhe = [
                "competencia" => $competencia,
                "versao" => $versaoId,
                "programa" => intval($versao["gav_nb_programa"]),
                "empresa" => $empresaId,
                "entidade" => intval($participante["gpa_nb_entidade"]),
                "nome" => strval($participante["enti_tx_nome"] ?? ""),
                "matricula" => strval($participante["enti_tx_matricula"] ?? ""),
                "cargo" => $cargo,
                "etapa" => $etapa,
                "pilares" => $pilaresDetalhe,
                "totalCentavos" => $total,
                "pontosTotal" => $pontosTotal,
                "pontosMaxTotal" => $pontosMaxTotal,
                "tetoProgramaCentavos" => $tetoPrograma,
                "geradoEm" => date("c"),
            ];
            $hash = gam_hash($detalhe);
            $detalhesParaHash[] = $hash;

            $evidencias = [];
            foreach ($pilaresDetalhe as $pilarDetalhe) {
                foreach ($pilarDetalhe["metricas"] as $metricaDetalhe) {
                    $evidencias[] = [
                        "metrica" => $metricaDetalhe["codigo"],
                        "status" => $metricaDetalhe["status"],
                        "detalhe" => $metricaDetalhe["detalhe_fonte"],
                        "evidencia" => $metricaDetalhe["evidencia"],
                    ];
                }
            }

            $itens[] = [
                "entidade" => intval($participante["gpa_nb_entidade"]),
                "cargo" => $cargo,
                "etapa" => $etapa,
                "elegivel" => "sim",
                "status" => $statusItem,
                "bruto" => $total,
                "bloqueado" => 0,
                "liquido" => $liquido,
                "pontos" => $pontosTotal,
                "detalhe" => $detalhe,
                "hash" => $hash,
                "evidencias" => $evidencias,
            ];
        }

        $totalColaboradores = count($itens);
        $totalElegiveis = count(array_filter($itens, fn($i) => $i["elegivel"] === "sim"));
        $totalBloqueados = $totalColaboradores - $totalElegiveis;
        $valorTotal = array_sum(array_column($itens, "liquido"));
        $pendentes = count(array_filter($itens, fn($i) => $i["status"] === "pendente"));
        $preliminares = count(array_filter($itens, fn($i) => $i["status"] === "preliminar"));
        $observacoes = [];
        $inicioVig = substr(trim(strval($versao["gav_dt_vigenciaInicio"] ?? "")), 0, 7);
        $fimVig = substr(trim(strval($versao["gav_dt_vigenciaFim"] ?? "")), 0, 7);
        if (gam_competencia_valida($inicioVig) && $competencia < $inicioVig) {
            $observacoes[] = "Competência anterior ao início da vigência da versão.";
        }
        if (gam_competencia_valida($fimVig) && $competencia > $fimVig) {
            $observacoes[] = "Competência posterior ao fim da vigência da versão.";
        }
        if (strval($versao["gav_tx_status"]) !== "publicada") {
            $observacoes[] = "Simulação: versão em " . gam_status_label($versao["gav_tx_status"]) . ".";
        }
        if ($pendentes > 0) {
            $observacoes[] = $pendentes . " colaborador(es) com dado pendente. Gere o relatório de NC e recalcule.";
        }
        if ($preliminares > 0) {
            $observacoes[] = $preliminares . " colaborador(es) com NC atualizada (pré-fechamento). O relatório endossado é o oficial.";
        }

        mysqli_begin_transaction($conn);
        try {
            $exec = function (string $sql, string $types = "", array $params = []) {
                $r = query($sql, $types, $params);
                $erro = gam_sql_erro();
                if ($r === false && $erro !== "") {
                    throw new RuntimeException($erro . " | " . preg_replace('/\s+/', ' ', substr($sql, 0, 160)));
                }
                return $r;
            };

            $rsRev = $exec(
                "SELECT COALESCE(MAX(gap_nb_revisao), 0) + 1 AS revisao
                   FROM gam_apuracao
                  WHERE gap_nb_programa = ? AND gap_tx_competencia = ? AND gap_nb_empresa = ?",
                "isi",
                [intval($versao["gav_nb_programa"]), $competencia, $empresaId]
            );
            $revisao = intval(mysqli_fetch_assoc($rsRev)["revisao"] ?? 1);

            $exec(
                "UPDATE gam_apuracao
                    SET gap_tx_status = 'substituida'
                  WHERE gap_nb_programa = ? AND gap_tx_competencia = ? AND gap_nb_empresa = ?
                    AND gap_tx_status IN ('aberta', 'calculada', 'em_revisao')",
                "isi",
                [intval($versao["gav_nb_programa"]), $competencia, $empresaId]
            );

            $exec(
                "INSERT INTO gam_apuracao
                    (gap_nb_programa, gap_nb_versao, gap_tx_competencia, gap_nb_empresa, gap_nb_revisao,
                     gap_tx_status, gap_nb_totalColaboradores, gap_nb_totalElegiveis, gap_nb_totalBloqueados,
                     gap_nb_valorTotalCentavos, gap_dt_inicio, gap_dt_calculo, gap_tx_observacoes)
                 VALUES (?, ?, ?, ?, ?, 'calculando', 0, 0, 0, 0, NOW(), NOW(), ?)",
                "iisiis",
                [intval($versao["gav_nb_programa"]), $versaoId, $competencia, $empresaId, $revisao, ""]
            );
            $apuracaoId = intval(mysqli_insert_id($conn));
            if ($apuracaoId <= 0) {
                throw new RuntimeException("Falha ao criar o cabeçalho da apuração.");
            }

            foreach ($itens as $item) {
                $exec(
                    "INSERT INTO gam_apuracao_item
                        (gai_nb_apuracao, gai_nb_entidade, gai_tx_cargo, gai_nb_etapa, gai_tx_elegivel,
                         gai_tx_status, gai_nb_valorBrutoCentavos, gai_nb_valorBloqueadoCentavos,
                         gai_nb_valorLiquidoCentavos, gai_nb_pontosTotal, gai_tx_detalheJson, gai_tx_evidenciasJson, gai_tx_hashDetalhe)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                    "iisissiiiisss",
                    [$apuracaoId, $item["entidade"], $item["cargo"], $item["etapa"], $item["elegivel"],
                     $item["status"], $item["bruto"], $item["bloqueado"], $item["liquido"], $item["pontos"],
                     gam_json_canonico($item["detalhe"]), gam_json_canonico($item["evidencias"]), $item["hash"]]
                );
            }

            $hashDados = gam_hash([
                "versao_hash" => strval($versao["gav_tx_hashRegra"] ?? ""),
                "competencia" => $competencia,
                "itens" => $detalhesParaHash,
            ]);
            $exec(
                "UPDATE gam_apuracao
                    SET gap_tx_status = 'calculada',
                        gap_nb_totalColaboradores = ?,
                        gap_nb_totalElegiveis = ?,
                        gap_nb_totalBloqueados = ?,
                        gap_nb_valorTotalCentavos = ?,
                        gap_tx_hashDados = ?,
                        gap_dt_calculo = NOW(),
                        gap_tx_observacoes = ?
                  WHERE gap_nb_id = ?",
                "iiiissi",
                [$totalColaboradores, $totalElegiveis, $totalBloqueados, $valorTotal,
                 $hashDados, implode(" ", $observacoes), $apuracaoId]
            );

            mysqli_commit($conn);
        } catch (Throwable $e) {
            mysqli_rollback($conn);
            return ["ok" => false, "mensagem" => "Falha ao gravar a apuração: " . $e->getMessage()];
        }

        $resumo = [
            "apuracao_id" => $apuracaoId,
            "revisao" => $revisao,
            "competencia" => $competencia,
            "empresa" => $empresaId,
            "total_colaboradores" => $totalColaboradores,
            "total_elegiveis" => $totalElegiveis,
            "total_bloqueados" => $totalBloqueados,
            "valor_total_centavos" => $valorTotal,
            "pendentes" => $pendentes,
            "preliminares" => $preliminares,
            "hash" => $hashDados,
        ];
        gam_evento_registrar("apuracao_calculada", [
            "apuracao_id" => $apuracaoId,
            "depois" => $resumo,
        ]);

        return [
            "ok" => true,
            "mensagem" => "Apuração calculada com sucesso.",
            "apuracao_id" => $apuracaoId,
            "revisao" => $revisao,
            "resumo" => $resumo,
        ];
    }
}
