<?php
/**
 * Conectores de leitura das fontes do módulo.
 *
 * Nada aqui altera ponto, endosso, assinatura ou NC. O módulo só lê e
 * normaliza o dado para o motor de apuração.
 */

if (!function_exists('gam_fonte_intervalo')) {
    /**
     * Intervalo fechado da competência (AAAA-MM).
     *
     * @return array{inicio:string, fim:string}
     */
    function gam_fonte_intervalo(string $competencia): array
    {
        $competencia = gam_competencia_parse($competencia);
        if ($competencia === "") {
            $competencia = gam_competencia_atual();
        }
        $inicio = new DateTime($competencia . "-01 00:00:00");
        $fim = new DateTime($competencia . "-01 00:00:00");
        $fim->modify("last day of this month");
        $fim->setTime(23, 59, 59);
        return [
            "inicio" => $inicio->format("Y-m-d H:i:s"),
            "fim" => $fim->format("Y-m-d H:i:s"),
        ];
    }
}

if (!function_exists('gam_fonte_ajustes_puniveis')) {
    /**
     * Conta INS/EXC puníveis da competência.
     *
     * Regra: somente motivos com `moti_tx_advertencia='sim'`; o ajuste feito
     * pelo próprio colaborador (mesmo user da entidade) não conta.
     */
    function gam_fonte_ajustes_puniveis(int $entidadeId, string $competencia, int $empresaId = 0, array $filtro = []): array
    {
        $rs = query(
            "SELECT enti_tx_matricula FROM entidade WHERE enti_nb_id = ? LIMIT 1",
            "i",
            [$entidadeId]
        );
        $entidade = $rs ? mysqli_fetch_assoc($rs) : null;
        $matricula = trim(strval($entidade["enti_tx_matricula"] ?? ""));
        if (!$entidade || $matricula === "") {
            return [
                "valor" => 0,
                "status" => "erro",
                "detalhe" => "Funcionário sem matrícula para consultar ajustes.",
                "evidencia" => [],
            ];
        }

        $intervalo = gam_fonte_intervalo($competencia);
        $userId = 0;
        $temTabelaUser = false;
        $rsTabela = query("SHOW TABLES LIKE 'user'");
        if ($rsTabela && mysqli_num_rows($rsTabela) > 0) {
            $temTabelaUser = true;
            $rsUser = query(
                "SELECT user_nb_id FROM user WHERE user_nb_entidade = ? ORDER BY user_nb_id LIMIT 1",
                "i",
                [$entidadeId]
            );
            if ($rsUser && ($rowUser = mysqli_fetch_assoc($rsUser))) {
                $userId = intval($rowUser["user_nb_id"] ?? 0);
            }
        }

        $sql = "SELECT COUNT(*) AS total,
                       SUM(CASE WHEN p.pont_tx_status = 'ativo' THEN 1 ELSE 0 END) AS ins,
                       SUM(CASE WHEN p.pont_tx_status <> 'ativo' THEN 1 ELSE 0 END) AS exc
                  FROM ponto p
                  JOIN motivo m ON m.moti_nb_id = p.pont_nb_motivo
                 WHERE p.pont_tx_matricula = ?
                   AND p.pont_tx_status IN ('ativo', 'inativo')
                   AND m.moti_tx_advertencia = 'sim'
                   AND p.pont_tx_data >= ? AND p.pont_tx_data <= ?";
        $types = "sss";
        $params = [$matricula, $intervalo["inicio"], $intervalo["fim"]];

        if ($userId > 0) {
            $sql .= " AND (p.pont_nb_userCadastro IS NULL OR p.pont_nb_userCadastro <> ?)";
            $types .= "i";
            $params[] = $userId;
        }

        $rs = query($sql, $types, $params);
        $row = $rs ? mysqli_fetch_assoc($rs) : null;
        if (!$row) {
            return [
                "valor" => 0,
                "status" => "erro",
                "detalhe" => "Falha ao consultar ajustes: " . gam_sql_erro(),
                "evidencia" => [],
            ];
        }

        return [
            "valor" => intval($row["total"] ?? 0),
            "status" => "ok",
            "detalhe" => "INS/EXC puníveis na competência.",
            "evidencia" => [
                "matricula" => $matricula,
                "ins" => intval($row["ins"] ?? 0),
                "exc" => intval($row["exc"] ?? 0),
                "user_excluido" => $userId,
                "tabela_user" => $temTabelaUser,
                "exclusao_autoajuste" => $userId > 0,
            ],
        ];
    }
}

if (!function_exists('gam_fonte_documentos_nao_assinados')) {
    /**
     * Conta documentos enviados pelo módulo de assinatura que estavam sem
     * assinatura até o fechamento da competência.
     */
    function gam_fonte_documentos_nao_assinados(int $entidadeId, string $competencia, int $empresaId = 0, array $filtro = []): array
    {
        $intervalo = gam_fonte_intervalo($competencia);
        $fim = $intervalo["fim"];

        $sql = "SELECT COUNT(DISTINCT s.id) AS total
                  FROM assinantes a
                  JOIN solicitacoes_assinatura s ON s.id = a.id_solicitacao
                 WHERE a.enti_nb_id = ?
                   AND s.data_solicitacao IS NOT NULL
                   AND s.data_solicitacao <= ?
                   AND (
                        a.status NOT IN ('assinado', 'dispensado')
                        OR (a.status = 'assinado' AND (a.data_assinatura IS NULL OR a.data_assinatura > ?))
                   )";
        $rs = query($sql, "iss", [$entidadeId, $fim, $fim]);
        $totalAssinantes = $rs ? intval(mysqli_fetch_assoc($rs)["total"] ?? 0) : 0;

        // Fallback para solicitações antigas sem linha em `assinantes`.
        $sqlFallback = "SELECT COUNT(*) AS total
                          FROM solicitacoes_assinatura s
                         WHERE s.enti_nb_id = ?
                           AND s.data_solicitacao IS NOT NULL
                           AND s.data_solicitacao <= ?
                           AND (
                                COALESCE(s.status_final, s.status, 'pendente') NOT IN ('assinado', 'finalizado', 'concluido', 'dispensado')
                                OR (s.data_assinatura IS NOT NULL AND s.data_assinatura > ?)
                           )";
        $rsFallback = query($sqlFallback, "iss", [$entidadeId, $fim, $fim]);
        $totalFallback = $rsFallback ? intval(mysqli_fetch_assoc($rsFallback)["total"] ?? 0) : 0;

        $total = max($totalAssinantes, $totalFallback);
        return [
            "valor" => $total,
            "status" => "ok",
            "detalhe" => "Documentos do módulo de assinatura sem assinatura até o fim da competência.",
            "evidencia" => [
                "via_assinantes" => $totalAssinantes,
                "via_solicitacao" => $totalFallback,
            ],
        ];
    }
}

if (!function_exists('gam_fonte_faltas_injustificadas')) {
    /**
     * Lê o contador de faltas da NC Jurídica.
     *
     * O relatório grava `falta` (total) e `faltaJustificada`; a falta
     * injustificada é a diferença. Prioriza o relatório pós-fechamento
     * (`endossado`) e usa o atualizado (`nao_endossado`) como prévia.
     */
    function gam_fonte_faltas_injustificadas(int $entidadeId, string $competencia, int $empresaId = 0, array $filtro = []): array
    {
        $competencia = gam_competencia_parse($competencia);
        if ($competencia === "" || $empresaId <= 0) {
            return [
                "valor" => 0,
                "status" => "erro",
                "detalhe" => "Competência ou empresa inválida para ler a NC jurídica.",
                "evidencia" => [],
            ];
        }

        $base = __DIR__ . "/../../paineis/arquivos/nao_conformidade_juridica/"
            . $competencia . "/" . $empresaId;
        $tentativas = [
            "endossado" => $base . "/endossado/" . $entidadeId . ".json",
            "nao_endossado" => $base . "/nao_endossado/" . $entidadeId . ".json",
        ];

        $rsEntidade = query("SELECT enti_tx_matricula FROM entidade WHERE enti_nb_id = ? LIMIT 1", "i", [$entidadeId]);
        $matriculaAtual = trim(strval(($rsEntidade ? mysqli_fetch_assoc($rsEntidade) : [])["enti_tx_matricula"] ?? ""));

        foreach ($tentativas as $tipo => $caminho) {
            if (!is_file($caminho)) {
                continue;
            }
            $json = json_decode(strval(file_get_contents($caminho)), true);
            if (!is_array($json)) {
                continue;
            }
            $matriculaArquivo = trim(strval($json["matricula"] ?? ""));
            if ($matriculaAtual !== "" && $matriculaArquivo !== "" && $matriculaArquivo !== $matriculaAtual) {
                return [
                    "valor" => 0,
                    "status" => "divergente",
                    "detalhe" => "Arquivo de NC não corresponde à matrícula atual do funcionário.",
                    "evidencia" => [
                        "arquivo" => $caminho,
                        "matricula_arquivo" => $matriculaArquivo,
                        "matricula_atual" => $matriculaAtual,
                    ],
                ];
            }
            $falta = intval($json["falta"] ?? 0);
            $justificada = intval($json["faltaJustificada"] ?? 0);
            $valor = max(0, $falta - $justificada);
            $status = $tipo === "endossado" ? "ok" : "preliminar";
            return [
                "valor" => $valor,
                "status" => $status,
                "detalhe" => $tipo === "endossado"
                    ? "NC jurídica pós-fechamento (endossado)."
                    : "NC jurídica atualizada (pré-fechamento).",
                "evidencia" => [
                    "arquivo" => $caminho,
                    "matricula_arquivo" => $matriculaArquivo,
                    "matricula_atual" => $matriculaAtual,
                    "falta" => $falta,
                    "falta_justificada" => $justificada,
                    "falta_injustificada" => $valor,
                ],
            ];
        }

        return [
            "valor" => 0,
            "status" => "sem_dados",
            "detalhe" => "Relatório de NC jurídica não encontrado para a competência.",
            "evidencia" => ["arquivos_tentados" => array_values($tentativas)],
        ];
    }
}

if (!function_exists('gam_fonte_advertencias_formais')) {
    /**
     * Conta advertências formais ativas na competência.
     * Por padrão, somente advertência escrita e suspensão contam.
     */
    function gam_fonte_advertencias_formais(int $entidadeId, string $competencia, int $empresaId = 0, array $filtro = []): array
    {
        $competencia = gam_competencia_parse($competencia);
        if ($competencia === "") {
            return [
                "valor" => 0,
                "status" => "erro",
                "detalhe" => "Competência inválida para ler advertências.",
                "evidencia" => [],
            ];
        }

        $status = strval($filtro["status"] ?? "ativo");
        $tipos = $filtro["tipos"] ?? gam_penalidade_tipos_formais();
        if (!is_array($tipos) || empty($tipos)) {
            $tipos = gam_penalidade_tipos_formais();
        }
        $tipos = array_values(array_filter(array_map("strval", $tipos), function ($tipo) {
            return isset(gam_penalidade_tipos()[$tipo]);
        }));
        if (empty($tipos)) {
            $tipos = gam_penalidade_tipos_formais();
        }

        $placeholders = implode(",", array_fill(0, count($tipos), "?"));
        $sql = "SELECT COUNT(*) AS total
                  FROM gam_penalidade
                 WHERE gpe_nb_entidade = ?
                   AND gpe_tx_competencia = ?
                   AND gpe_tx_status = ?
                   AND gpe_tx_tipo IN ({$placeholders})";
        $types = "isss" . str_repeat("s", count($tipos) - 1);
        $params = array_merge([$entidadeId, $competencia, $status], $tipos);
        $rs = query($sql, $types, $params);
        $row = $rs ? mysqli_fetch_assoc($rs) : null;
        if (!$row) {
            return [
                "valor" => 0,
                "status" => "erro",
                "detalhe" => "Falha ao consultar advertências: " . gam_sql_erro(),
                "evidencia" => [],
            ];
        }

        return [
            "valor" => intval($row["total"] ?? 0),
            "status" => "ok",
            "detalhe" => "Advertências formais ativas na competência.",
            "evidencia" => [
                "status" => $status,
                "tipos" => $tipos,
            ],
        ];
    }
}

if (!function_exists('gam_fonte_coletar')) {
    /**
     * Dispatcher das fontes configuradas em `gam_metrica.gme_tx_fonte`.
     *
     * @return array{valor:int|float, status:string, detalhe:string, evidencia:array}
     */
    function gam_fonte_coletar(string $fonte, int $entidadeId, string $competencia, int $empresaId = 0, array $filtro = []): array
    {
        switch ($fonte) {
            case "ajustes":
                return gam_fonte_ajustes_puniveis($entidadeId, $competencia, $empresaId, $filtro);
            case "assinatura":
                return gam_fonte_documentos_nao_assinados($entidadeId, $competencia, $empresaId, $filtro);
            case "nc_juridica":
                return gam_fonte_faltas_injustificadas($entidadeId, $competencia, $empresaId, $filtro);
            case "penalidade":
                return gam_fonte_advertencias_formais($entidadeId, $competencia, $empresaId, $filtro);
            default:
                return [
                    "valor" => 0,
                    "status" => "erro",
                    "detalhe" => "Fonte não suportada: " . $fonte,
                    "evidencia" => [],
                ];
        }
    }
}
