<?php
/**
 * Dados do portal "Meu Extrato".
 *
 * O extrato é pessoal: usa sempre a entidade vinculada à sessão do usuário.
 * Ele lê o snapshot da apuração e não recalcula nem altera ponto/endosso.
 */

if (!function_exists('gam_extrato_entidade_id')) {
    function gam_extrato_entidade_id(): int
    {
        return intval($_SESSION["user_nb_entidade"] ?? 0);
    }
}

if (!function_exists('gam_extrato_entidade')) {
    function gam_extrato_entidade(int $entidadeId): ?array
    {
        $rs = query(
            "SELECT e.*, emp.empr_tx_nome
               FROM entidade e
               LEFT JOIN empresa emp ON emp.empr_nb_id = e.enti_nb_empresa
              WHERE e.enti_nb_id = ? LIMIT 1",
            "i",
            [$entidadeId]
        );
        return $rs ? (mysqli_fetch_assoc($rs) ?: null) : null;
    }
}

if (!function_exists('gam_extrato_apuracoes')) {
    /**
     * Última apuração por competência para o colaborador, somente de programas
     * ativos ou arquivados e versões publicadas. Ignora rascunhos, simulações e
     * substituídas.
     *
     * @return array<int,array>
     */
    function gam_extrato_apuracoes(int $entidadeId, int $limite = 12): array
    {
        if ($entidadeId <= 0) {
            return [];
        }

        $rs = query(
            "SELECT i.*, a.gap_tx_competencia, a.gap_nb_versao, a.gap_nb_programa,
                    a.gap_nb_empresa, a.gap_tx_status AS apuracao_status, a.gap_nb_revisao,
                    a.gap_tx_hashDados, a.gap_dt_calculo,
                    p.gpr_tx_nome, p.gpr_nb_valorMaxCentavos,
                    v.gav_nb_versao, v.gav_tx_rotulo, v.gav_tx_hashRegra
               FROM gam_apuracao_item i
               JOIN gam_apuracao a ON a.gap_nb_id = i.gai_nb_apuracao
               JOIN gam_programa p ON p.gpr_nb_id = a.gap_nb_programa
               JOIN gam_programa_versao v ON v.gav_nb_id = a.gap_nb_versao
              WHERE i.gai_nb_entidade = ?
                AND a.gap_tx_status IN ('calculada', 'aprovada', 'fechada', 'paga')
                AND v.gav_tx_status = 'publicada'
                AND p.gpr_tx_status IN ('ativo', 'arquivada')
              ORDER BY a.gap_tx_competencia DESC, a.gap_nb_id DESC",
            "i",
            [$entidadeId]
        );

        $linhas = $rs ? mysqli_fetch_all($rs, MYSQLI_ASSOC) : [];
        $porCompetencia = [];
        foreach ($linhas as $linha) {
            $competencia = strval($linha["gap_tx_competencia"] ?? "");
            if ($competencia === "" || isset($porCompetencia[$competencia])) {
                continue;
            }
            $porCompetencia[$competencia] = $linha;
            if (count($porCompetencia) >= max(1, $limite)) {
                break;
            }
        }
        return array_values($porCompetencia);
    }
}

if (!function_exists('gam_extrato_colaboradores')) {
    /**
     * Colaboradores com apuração visível nas empresas informadas.
     *
     * @param array<int,int> $empresas IDs das empresas permitidas/selecionadas.
     * @return array<int,array>
     */
    function gam_extrato_colaboradores(array $empresas = []): array
    {
        $empresas = array_values(array_unique(array_filter(array_map('intval', $empresas), fn($id) => $id > 0)));
        if (empty($empresas)) {
            return [];
        }
        $in = implode(",", $empresas);

        $rs = query(
            "SELECT DISTINCT e.enti_nb_id, e.enti_tx_nome, e.enti_tx_matricula,
                    e.enti_tx_ocupacao, e.enti_nb_empresa, emp.empr_tx_nome
               FROM entidade e
               LEFT JOIN empresa emp ON emp.empr_nb_id = e.enti_nb_empresa
               JOIN gam_apuracao_item i ON i.gai_nb_entidade = e.enti_nb_id
               JOIN gam_apuracao a ON a.gap_nb_id = i.gai_nb_apuracao
               JOIN gam_programa p ON p.gpr_nb_id = a.gap_nb_programa
               JOIN gam_programa_versao v ON v.gav_nb_id = a.gap_nb_versao
              WHERE e.enti_tx_status = 'ativo'
                AND e.enti_nb_empresa IN ($in)
                AND a.gap_tx_status IN ('calculada', 'aprovada', 'fechada', 'paga')
                AND v.gav_tx_status = 'publicada'
                AND p.gpr_tx_status IN ('ativo', 'arquivada')
              ORDER BY e.enti_tx_nome"
        );

        return $rs ? mysqli_fetch_all($rs, MYSQLI_ASSOC) : [];
    }
}

if (!function_exists('gam_extrato_empresas')) {
    /**
     * Empresas ativas com colaboradores ativos, para o filtro da visão do gestor.
     * O grid continua mostrando apenas quem tem apuração visível.
     *
     * @param array<int,int> $empresasPermitidas Vazio = todas (uso do admin).
     * @return array<int,array>
     */
    function gam_extrato_empresas(array $empresasPermitidas = []): array
    {
        $where = "emp.empr_tx_status = 'ativo'
                  AND EXISTS (
                      SELECT 1 FROM entidade e
                       WHERE e.enti_nb_empresa = emp.empr_nb_id
                         AND e.enti_tx_status = 'ativo'
                  )";
        $empresasPermitidas = array_values(array_unique(array_filter(array_map('intval', $empresasPermitidas), fn($id) => $id > 0)));
        if (!empty($empresasPermitidas)) {
            $where .= " AND emp.empr_nb_id IN (" . implode(",", $empresasPermitidas) . ")";
        }

        $rs = query(
            "SELECT emp.empr_nb_id, emp.empr_tx_nome
               FROM empresa emp
              WHERE {$where}
              ORDER BY emp.empr_tx_nome"
        );

        return $rs ? mysqli_fetch_all($rs, MYSQLI_ASSOC) : [];
    }
}

if (!function_exists('gam_extrato_resumos')) {
    /**
     * Resumo da última apuração visível de cada colaborador, para o grid do gestor.
     *
     * @param array<int,array> $colaboradores Lista de gam_extrato_colaboradores().
     * @return array<int,array>
     */
    function gam_extrato_resumos(array $colaboradores): array
    {
        $ids = [];
        foreach ($colaboradores as $colaborador) {
            $id = intval($colaborador["enti_nb_id"] ?? 0);
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        if (empty($ids)) {
            return [];
        }
        $in = implode(",", array_values($ids));

        $rs = query(
            "SELECT i.*, a.gap_tx_competencia, a.gap_nb_versao, a.gap_nb_programa,
                    a.gap_nb_empresa, a.gap_tx_status AS apuracao_status, a.gap_nb_revisao,
                    a.gap_tx_hashDados, p.gpr_tx_nome, p.gpr_nb_valorMaxCentavos,
                    v.gav_nb_versao, v.gav_tx_hashRegra
               FROM gam_apuracao_item i
               JOIN gam_apuracao a ON a.gap_nb_id = i.gai_nb_apuracao
               JOIN gam_programa p ON p.gpr_nb_id = a.gap_nb_programa
               JOIN gam_programa_versao v ON v.gav_nb_id = a.gap_nb_versao
              WHERE i.gai_nb_entidade IN ($in)
                AND a.gap_tx_status IN ('calculada', 'aprovada', 'fechada', 'paga')
                AND v.gav_tx_status = 'publicada'
                AND p.gpr_tx_status IN ('ativo', 'arquivada')
              ORDER BY i.gai_nb_entidade, a.gap_tx_competencia DESC, a.gap_nb_id DESC"
        );

        $porEntidade = [];
        while ($rs && ($row = mysqli_fetch_assoc($rs))) {
            $id = intval($row["gai_nb_entidade"]);
            if (!isset($porEntidade[$id])) {
                $porEntidade[$id] = $row;
            }
        }

        $resumos = [];
        foreach ($colaboradores as $colaborador) {
            $id = intval($colaborador["enti_nb_id"] ?? 0);
            if ($id <= 0 || !isset($porEntidade[$id])) {
                continue;
            }
            $row = $porEntidade[$id];
            $detalhe = gam_extrato_detalhe($row);
            $pilares = is_array($detalhe["pilares"] ?? null) ? $detalhe["pilares"] : [];
            $pilares100 = 0;
            foreach ($pilares as $pilar) {
                if (intval($pilar["percentualBp"] ?? 0) >= 10000) {
                    $pilares100++;
                }
            }
            $total = intval($row["gai_nb_valorLiquidoCentavos"] ?? 0);
            $teto = intval($detalhe["tetoProgramaCentavos"] ?? ($row["gpr_nb_valorMaxCentavos"] ?? 0));
            $temPontos = array_key_exists("pontosTotal", $detalhe);
            $pontos = $temPontos ? intval($detalhe["pontosTotal"] ?? 0) : 0;
            $pontosMax = $temPontos ? intval($detalhe["pontosMaxTotal"] ?? 0) : 0;
            $resumos[] = [
                "colaborador" => $colaborador,
                "linha" => $row,
                "total" => $total,
                "teto" => $teto,
                "pontos" => $pontos,
                "pontosMax" => $pontosMax,
                "temPontos" => $temPontos,
                "pilares" => count($pilares),
                "pilares100" => $pilares100,
                "status" => gam_extrato_status($row),
                "percentual" => $teto > 0 ? max(0, min(100, intval(round($total * 100 / $teto)))) : 0,
                "competencia" => strval($row["gap_tx_competencia"] ?? ""),
                "programa" => strval($row["gpr_tx_nome"] ?? ""),
                "versao" => intval($row["gav_nb_versao"] ?? 0),
            ];
        }
        return $resumos;
    }
}

if (!function_exists('gam_extrato_detalhe')) {
    function gam_extrato_detalhe(array $linha): array
    {
        $detalhe = json_decode(strval($linha["gai_tx_detalheJson"] ?? ""), true);
        return is_array($detalhe) ? $detalhe : [];
    }
}

if (!function_exists('gam_extrato_status')) {
    /**
     * Rótulo e explicação do status do item no extrato.
     *
     * @return array{label:string,classe:string,ajuda:string}
     */
    function gam_extrato_status(array $linha): array
    {
        $statusItem = strval($linha["gai_tx_status"] ?? "");
        $statusApuracao = strval($linha["apuracao_status"] ?? "");

        if ($statusItem === "pendente") {
            return [
                "label" => "Pendente",
                "classe" => "gam-badge gam-badge-muted",
                "ajuda" => "Falta um dado de origem para concluir o cálculo. O valor será confirmado no próximo cálculo.",
            ];
        }
        if ($statusItem === "preliminar") {
            return [
                "label" => "Prévia",
                "classe" => "gam-badge gam-badge-warn",
                "ajuda" => "A NC ainda está na versão atualizada (pré-fechamento). O valor oficial sai depois do endosso e do novo cálculo.",
            ];
        }
        if ($statusApuracao === "paga") {
            return [
                "label" => "Pago",
                "classe" => "gam-badge gam-badge-ok",
                "ajuda" => "Competência paga. O valor abaixo é o valor oficial do snapshot.",
            ];
        }
        if (in_array($statusApuracao, ["aprovada", "fechada"], true)) {
            return [
                "label" => "Oficial",
                "classe" => "gam-badge gam-badge-ok",
                "ajuda" => "Competência fechada. O valor abaixo é o valor oficial do snapshot.",
            ];
        }
        return [
            "label" => "Calculado",
            "classe" => "gam-badge gam-badge-soft",
            "ajuda" => "Resultado calculado. O valor pode mudar até o fechamento da competência.",
        ];
    }
}

if (!function_exists('gam_extrato_unidade_singular')) {
    function gam_extrato_unidade_singular(string $unidade): string
    {
        $mapa = [
            "ajustes" => "ajuste",
            "documentos" => "documento",
            "ocorrencias" => "ocorrência",
            "cumprido" => "cumprimento",
        ];
        return $mapa[$unidade] ?? $unidade;
    }
}

if (!function_exists('gam_extrato_pilar_status')) {
    /**
     * @return array{texto:string,classe:string}
     */
    function gam_extrato_pilar_status(string $status): array
    {
        $mapa = [
            "ok" => ["texto" => "Calculado", "classe" => "gam-badge gam-badge-soft"],
            "preliminar" => ["texto" => "Prévia", "classe" => "gam-badge gam-badge-warn"],
            "pendente" => ["texto" => "Pendente", "classe" => "gam-badge gam-badge-muted"],
            "sem_metrica" => ["texto" => "Sem métrica", "classe" => "gam-badge gam-badge-danger"],
        ];
        return $mapa[$status] ?? ["texto" => ucfirst($status), "classe" => "gam-badge gam-badge-soft"];
    }
}

if (!function_exists('gam_extrato_metrica_status')) {
    /**
     * @return array{texto:string,classe:string}
     */
    function gam_extrato_metrica_status(string $status): array
    {
        $mapa = [
            "ok" => ["texto" => "OK", "classe" => "gam-badge gam-badge-ok"],
            "preliminar" => ["texto" => "Prévia", "classe" => "gam-badge gam-badge-warn"],
            "sem_dados" => ["texto" => "Sem dados", "classe" => "gam-badge gam-badge-muted"],
            "divergente" => ["texto" => "Divergente", "classe" => "gam-badge gam-badge-danger"],
            "sem_regra" => ["texto" => "Sem faixa", "classe" => "gam-badge gam-badge-danger"],
            "erro" => ["texto" => "Erro", "classe" => "gam-badge gam-badge-danger"],
        ];
        return $mapa[$status] ?? ["texto" => ucfirst($status), "classe" => "gam-badge gam-badge-soft"];
    }
}

if (!function_exists('gam_extrato_proxima_faixa')) {
    /**
     * Próxima faixa melhor e quanto falta para alcançá-la.
     *
     * @return array{faixa:string,percentualBp:int,falta:float,unidade:string,texto:string}|null
     */
    function gam_extrato_proxima_faixa(array $metrica, int $versaoId): ?array
    {
        $faixaAtual = $metrica["regua"] ?? null;
        if (!is_array($faixaAtual)) {
            return null;
        }
        $percentualAtual = intval($faixaAtual["percentualBp"] ?? 0);
        if ($percentualAtual >= 10000) {
            return null;
        }

        $codigo = strval($metrica["codigo"] ?? "");
        if ($codigo === "" || $versaoId <= 0) {
            return null;
        }

        $rs = query(
            "SELECT m.gme_nb_id
               FROM gam_metrica m
               JOIN gam_pilar p ON p.gpi_nb_id = m.gme_nb_pilar
              WHERE p.gpi_nb_versao = ? AND m.gme_tx_codigo = ?
              LIMIT 1",
            "is",
            [$versaoId, $codigo]
        );
        if (!$rs || !($row = mysqli_fetch_assoc($rs))) {
            return null;
        }

        $bandas = gam_motor_bandas(
            intval($row["gme_nb_id"]),
            strval($metrica["cargo"] ?? ""),
            intval($metrica["etapa"] ?? 0)
        );
        if (empty($bandas)) {
            return null;
        }

        $melhores = [];
        foreach ($bandas as $banda) {
            $pct = intval($banda["gru_nb_percentualBp"] ?? 0);
            if ($pct > $percentualAtual) {
                $melhores[$pct] = $banda;
            }
        }
        if (empty($melhores)) {
            return null;
        }
        ksort($melhores);
        $pctAlvo = array_key_first($melhores);
        $alvo = $melhores[$pctAlvo];

        $valor = floatval($metrica["valor"] ?? 0);
        $sentido = strval($metrica["sentido"] ?? "menor_melhor");
        if ($sentido === "maior_melhor") {
            $limite = floatval($alvo["gru_nb_limiteInferior"] ?? 0);
            $falta = max(0.0, $limite - $valor);
            $verbo = "aumente";
        } else {
            $limite = $alvo["gru_nb_limiteSuperior"] ?? null;
            if ($limite === null) {
                return null;
            }
            $falta = max(0.0, $valor - floatval($limite));
            $verbo = "reduza";
        }
        if ($falta <= 0) {
            return null;
        }

        $unidade = strval($metrica["unidade"] ?? "");
        $unidadeTexto = $falta == 1 ? gam_extrato_unidade_singular($unidade) : $unidade;
        $faixaNome = strval($alvo["gru_tx_nome"] ?? "");
        $texto = ucfirst($verbo) . " " . gam_numero($falta) . " " . $unidadeTexto
            . " para chegar a " . $faixaNome . " (" . gam_bp_label($pctAlvo) . ").";

        return [
            "faixa" => $faixaNome,
            "percentualBp" => intval($pctAlvo),
            "falta" => $falta,
            "unidade" => $unidade,
            "texto" => $texto,
        ];
    }
}
