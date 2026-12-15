<?php
/**
 * Templates de programa.
 *
 * O template é um ponto de partida; depois de aplicado, tudo vira configuração
 * versionada e pode ser editado nas telas de F1.
 */

if (!function_exists('gam_template_reguas_contagem')) {
    function gam_template_reguas_contagem(int $ouro, int $prata): array
    {
        return [
            ["nome" => "Ouro", "cor" => "#d97706", "ordem" => 10, "min" => 0, "max" => $ouro, "percentualBp" => 10000],
            ["nome" => "Prata", "cor" => "#6b7280", "ordem" => 20, "min" => $ouro + 1, "max" => $prata, "percentualBp" => 5000],
            ["nome" => "Bronze", "cor" => "#92400e", "ordem" => 30, "min" => $prata + 1, "max" => null, "percentualBp" => 0],
        ];
    }
}

if (!function_exists('gam_template_reguas_binaria')) {
    function gam_template_reguas_binaria(bool $menorMelhor = true): array
    {
        if ($menorMelhor) {
            return [
                ["nome" => "Conforme", "cor" => "#059669", "ordem" => 10, "min" => 0, "max" => 0, "percentualBp" => 10000],
                ["nome" => "Não conforme", "cor" => "#dc2626", "ordem" => 20, "min" => 1, "max" => null, "percentualBp" => 0],
            ];
        }
        return [
            ["nome" => "Não cumprido", "cor" => "#dc2626", "ordem" => 10, "min" => 0, "max" => 0, "percentualBp" => 0],
            ["nome" => "Cumprido", "cor" => "#059669", "ordem" => 20, "min" => 1, "max" => null, "percentualBp" => 10000],
        ];
    }
}

if (!function_exists('gam_template_3_blocos')) {
    /**
     * Modelo confirmado da versão 1.
     * Bloco 1 = R$ 100 (50%), Bloco 2 = R$ 60 (30%), Bloco 3 = R$ 40 (20%).
     */
    function gam_template_3_blocos(): array
    {
        $motorista = [
            ["etapaInicio" => 1, "etapaFim" => 1, "ouro" => 80, "prata" => 130],
            ["etapaInicio" => 2, "etapaFim" => 2, "ouro" => 40, "prata" => 70],
            ["etapaInicio" => 3, "etapaFim" => 999, "ouro" => 15, "prata" => 30],
        ];
        $ajudante = [
            ["etapaInicio" => 1, "etapaFim" => 999, "ouro" => 6, "prata" => 12],
        ];

        $reguasAjustes = [];
        foreach (["Motorista" => $motorista, "Ajudante" => $ajudante] as $cargo => $etapas) {
            foreach ($etapas as $etapa) {
                foreach (gam_template_reguas_contagem($etapa["ouro"], $etapa["prata"]) as $regua) {
                    $regua["cargo"] = $cargo;
                    $regua["etapaInicio"] = $etapa["etapaInicio"];
                    $regua["etapaFim"] = $etapa["etapaFim"];
                    $reguasAjustes[] = $regua;
                }
            }
        }

        $metasAjustes = [];
        foreach (["Motorista" => $motorista, "Ajudante" => $ajudante] as $cargo => $etapas) {
            foreach ($etapas as $etapa) {
                $metasAjustes[] = [
                    "cargo" => $cargo,
                    "etapaInicio" => $etapa["etapaInicio"],
                    "etapaFim" => $etapa["etapaFim"],
                    "valor" => $etapa["ouro"],
                ];
            }
        }

        return [
            "codigo" => "3_blocos",
            "nome" => "3 blocos independentes",
            "descricao" => "Modelo confirmado: autonomia R$ 100, documentos R$ 60 e disciplina/legal R$ 40. Pilares independentes; documentos não assinados afetam apenas o Pilar 2.",
            "pilares" => [
                [
                    "codigo" => "autonomia", "nome" => "Autonomia nos registros", "pesoBp" => 5000,
                    "tetoCentavos" => 10000, "pisoCentavos" => 0, "pontosMax" => 50, "ordem" => 10, "obrigatorio" => "sim",
                    "descricao" => "Redução de ajustes INS/EXC puníveis. O recorte de espera/descanso é apenas diagnóstico no extrato.",
                    "metricas" => [
                        [
                            "codigo" => "ajustes_puniveis", "nome" => "Ajustes puníveis",
                            "tipo" => "contagem", "fonte" => "ajustes", "campo" => "ajustes_total",
                            "agregacao" => "soma", "sentido" => "menor_melhor", "modo" => "todas",
                            "filtro" => ["advertencia" => "sim"],
                            "reguas" => $reguasAjustes, "metas" => $metasAjustes,
                        ],
                    ],
                ],
                [
                    "codigo" => "endosso", "nome" => "Colaboração e documentos", "pesoBp" => 3000,
                    "tetoCentavos" => 6000, "pisoCentavos" => 0, "pontosMax" => 30, "ordem" => 20, "obrigatorio" => "sim",
                    "descricao" => "Documentos enviados pelo módulo de assinatura que não foram assinados. O endosso da gestão é pré-requisito do lote, não do prêmio.",
                    "metricas" => [
                        [
                            "codigo" => "documentos_nao_assinados", "nome" => "Documentos não assinados",
                            "tipo" => "contagem", "fonte" => "assinatura", "campo" => "nao_assinados",
                            "agregacao" => "soma", "sentido" => "menor_melhor", "modo" => "todas",
                            "filtro" => ["origem" => "modulo_assinatura"],
                            "reguas" => [
                                ["nome" => "Ouro", "cor" => "#d97706", "ordem" => 10, "min" => 0, "max" => 0, "percentualBp" => 10000],
                                ["nome" => "Prata", "cor" => "#6b7280", "ordem" => 20, "min" => 1, "max" => 10, "percentualBp" => 7000],
                                ["nome" => "Bronze", "cor" => "#92400e", "ordem" => 30, "min" => 11, "max" => 20, "percentualBp" => 5000],
                                ["nome" => "Fora", "cor" => "#dc2626", "ordem" => 40, "min" => 21, "max" => null, "percentualBp" => 0],
                            ],
                            "metas" => [["cargo" => "todos", "etapaInicio" => 1, "etapaFim" => 999, "valor" => 0]],
                        ],
                    ],
                ],
                [
                    "codigo" => "disciplina_legal", "nome" => "Disciplina", "pesoBp" => 2000,
                    "tetoCentavos" => 4000, "pisoCentavos" => 0, "pontosMax" => 20, "ordem" => 30, "obrigatorio" => "sim",
                    "descricao" => "Zero faltas injustificadas e zero advertências formais. Intervalos legais e espera/descanso ficam como diagnóstico.",
                    "metricas" => [
                        [
                            "codigo" => "faltas_injustificadas", "nome" => "Faltas injustificadas",
                            "tipo" => "contagem", "fonte" => "nc_juridica", "campo" => "falta_injustificada",
                            // Campo derivado: falta - faltaJustificada no relatório de NC.
                            "agregacao" => "soma", "sentido" => "menor_melhor", "modo" => "todas",
                            "filtro" => [], "reguas" => gam_template_reguas_binaria(true),
                            "metas" => [["cargo" => "todos", "etapaInicio" => 1, "etapaFim" => 999, "valor" => 0]],
                        ],
                        [
                            "codigo" => "advertencias_formais", "nome" => "Advertências formais",
                            "tipo" => "contagem", "fonte" => "penalidade", "campo" => "advertencias",
                            "agregacao" => "soma", "sentido" => "menor_melhor", "modo" => "todas",
                            "filtro" => ["status" => "ativo", "tipos" => ["advertencia_escrita", "suspensao"]], "reguas" => gam_template_reguas_binaria(true),
                            "metas" => [["cargo" => "todos", "etapaInicio" => 1, "etapaFim" => 999, "valor" => 0]],
                        ],
                    ],
                ],
            ],
            "elegibilidade" => [],
        ];
    }
}

if (!function_exists('gam_template_4_pilares')) {
    /**
     * Template alternativo (futuro/análise). Exige métricas particionadas para
     * não punir duas vezes o mesmo ajuste. Os limites são iniciais e devem ser
     * calibrados antes de qualquer publicação.
     */
    function gam_template_4_pilares(): array
    {
        $motorista = [
            ["etapaInicio" => 1, "etapaFim" => 1, "ouro" => 40, "prata" => 65],
            ["etapaInicio" => 2, "etapaFim" => 2, "ouro" => 20, "prata" => 35],
            ["etapaInicio" => 3, "etapaFim" => 999, "ouro" => 8, "prata" => 15],
        ];
        $ajudante = [["etapaInicio" => 1, "etapaFim" => 999, "ouro" => 3, "prata" => 6]];
        $reguas = [];
        $metas = [];
        foreach (["Motorista" => $motorista, "Ajudante" => $ajudante] as $cargo => $etapas) {
            foreach ($etapas as $etapa) {
                foreach (gam_template_reguas_contagem($etapa["ouro"], $etapa["prata"]) as $regua) {
                    $regua["cargo"] = $cargo;
                    $regua["etapaInicio"] = $etapa["etapaInicio"];
                    $regua["etapaFim"] = $etapa["etapaFim"];
                    $reguas[] = $regua;
                }
                $metas[] = ["cargo" => $cargo, "etapaInicio" => $etapa["etapaInicio"], "etapaFim" => $etapa["etapaFim"], "valor" => $etapa["ouro"]];
            }
        }

        return [
            "codigo" => "4_pilares",
            "nome" => "4 pilares (alternativo)",
            "descricao" => "Autonomia R$ 80, legal R$ 60, espera/descanso R$ 40 e disciplina/endosso R$ 20. Exige métricas particionadas.",
            "pilares" => [
                [
                    "codigo" => "autonomia", "nome" => "Autonomia (demais ajustes)", "pesoBp" => 4000,
                    "tetoCentavos" => 8000, "pisoCentavos" => 0, "pontosMax" => 40, "ordem" => 10, "obrigatorio" => "sim",
                    "descricao" => "Ajustes puníveis que não são de espera/descanso.",
                    "metricas" => [[
                        "codigo" => "ajustes_outros", "nome" => "Ajustes (exceto espera/descanso)",
                        "tipo" => "contagem", "fonte" => "ajustes", "campo" => "ajustes_outros",
                        "agregacao" => "soma", "sentido" => "menor_melhor", "modo" => "todas",
                        "filtro" => ["advertencia" => "sim", "recorte" => "outros"],
                        "reguas" => $reguas, "metas" => $metas,
                    ]],
                ],
                [
                    "codigo" => "legal", "nome" => "Conformidade legal", "pesoBp" => 3000,
                    "tetoCentavos" => 6000, "pisoCentavos" => 0, "pontosMax" => 30, "ordem" => 20, "obrigatorio" => "sim",
                    "descricao" => "Refeição, interstício e jornada dentro da lei.",
                    "metricas" => [[
                        "codigo" => "nc_legal", "nome" => "NC legal alta",
                        "tipo" => "contagem", "fonte" => "nc_juridica", "campo" => "nc_alta",
                        "agregacao" => "soma", "sentido" => "menor_melhor", "modo" => "todas",
                        "filtro" => ["gravidade" => "alta"], "reguas" => gam_template_reguas_binaria(true),
                        "metas" => [["cargo" => "todos", "etapaInicio" => 1, "etapaFim" => 999, "valor" => 0]],
                    ]],
                ],
                [
                    "codigo" => "espera_descanso", "nome" => "Espera vs Descanso", "pesoBp" => 2000,
                    "tetoCentavos" => 4000, "pisoCentavos" => 0, "pontosMax" => 20, "ordem" => 30, "obrigatorio" => "sim",
                    "descricao" => "Uso correto dos status de espera e descanso.",
                    "metricas" => [[
                        "codigo" => "ajustes_espera_descanso", "nome" => "Ajustes de espera/descanso",
                        "tipo" => "contagem", "fonte" => "ajustes", "campo" => "ajustes_espera_descanso",
                        "agregacao" => "soma", "sentido" => "menor_melhor", "modo" => "todas",
                        "filtro" => ["advertencia" => "sim", "recorte" => "espera_descanso"],
                        "reguas" => gam_template_reguas_contagem(5, 15),
                        "metas" => [["cargo" => "Motorista", "etapaInicio" => 1, "etapaFim" => 999, "valor" => 5],
                                    ["cargo" => "Ajudante", "etapaInicio" => 1, "etapaFim" => 999, "valor" => 5]],
                    ]],
                ],
                [
                    "codigo" => "disciplina_endosso", "nome" => "Disciplina e endosso", "pesoBp" => 1000,
                    "tetoCentavos" => 2000, "pisoCentavos" => 0, "pontosMax" => 10, "ordem" => 40, "obrigatorio" => "sim",
                    "descricao" => "Faltas, advertências e endosso no prazo.",
                    "metricas" => [
                        [
                            "codigo" => "faltas_injustificadas", "nome" => "Faltas injustificadas",
                            "tipo" => "contagem", "fonte" => "nc_juridica", "campo" => "falta_injustificada",
                            "agregacao" => "soma", "sentido" => "menor_melhor", "modo" => "todas",
                            "filtro" => [], "reguas" => gam_template_reguas_binaria(true),
                            "metas" => [["cargo" => "todos", "etapaInicio" => 1, "etapaFim" => 999, "valor" => 0]],
                        ],
                        [
                            "codigo" => "advertencias_formais", "nome" => "Advertências formais",
                            "tipo" => "contagem", "fonte" => "penalidade", "campo" => "advertencias",
                            "agregacao" => "soma", "sentido" => "menor_melhor", "modo" => "todas",
                            "filtro" => ["status" => "ativo", "tipos" => ["advertencia_escrita", "suspensao"]], "reguas" => gam_template_reguas_binaria(true),
                            "metas" => [["cargo" => "todos", "etapaInicio" => 1, "etapaFim" => 999, "valor" => 0]],
                        ],
                        [
                            "codigo" => "endosso_prazo", "nome" => "Endosso no prazo",
                            "tipo" => "booleano", "fonte" => "endosso", "campo" => "endosso_status_e",
                            "agregacao" => "min", "sentido" => "maior_melhor", "modo" => "todas",
                            "filtro" => [], "reguas" => gam_template_reguas_binaria(false),
                            "metas" => [["cargo" => "Motorista", "etapaInicio" => 1, "etapaFim" => 999, "valor" => 1],
                                        ["cargo" => "Ajudante", "etapaInicio" => 1, "etapaFim" => 999, "valor" => 1]],
                        ],
                    ],
                ],
            ],
            "elegibilidade" => gam_template_3_blocos()["elegibilidade"],
        ];
    }
}

if (!function_exists('gam_template_por_codigo')) {
    function gam_template_por_codigo(string $codigo): ?array
    {
        $codigo = trim($codigo);
        if ($codigo === "3_blocos") {
            return gam_template_3_blocos();
        }
        if ($codigo === "4_pilares") {
            return gam_template_4_pilares();
        }
        return null;
    }
}

if (!function_exists('gam_template_aplicar')) {
    /**
     * Aplica um template em uma versão em rascunho/simulação.
     * Substitui pilares, métricas, réguas, metas e elegibilidade da versão.
     *
     * @return array{ok:bool, mensagem:string, resumo:array}
     */
    function gam_template_aplicar(int $versaoId, string $codigo): array
    {
        global $conn;
        $template = gam_template_por_codigo($codigo);
        if (!$template) {
            return ["ok" => false, "mensagem" => "Template inválido.", "resumo" => []];
        }

        $rsVersao = query("SELECT * FROM gam_programa_versao WHERE gav_nb_id = ? LIMIT 1", "i", [$versaoId]);
        $versao = $rsVersao ? mysqli_fetch_assoc($rsVersao) : null;
        if (!$versao) {
            return ["ok" => false, "mensagem" => "Versão não encontrada.", "resumo" => []];
        }
        if (!in_array(strval($versao["gav_tx_status"]), ["rascunho", "em_simulacao"], true)) {
            return ["ok" => false, "mensagem" => "Só é possível aplicar template em versão rascunho ou em simulação.", "resumo" => []];
        }

        $rsAp = query("SELECT COUNT(*) AS total FROM gam_apuracao WHERE gap_nb_versao = ?", "i", [$versaoId]);
        $ap = $rsAp ? mysqli_fetch_assoc($rsAp) : ["total" => 0];
        if (intval($ap["total"]) > 0) {
            return ["ok" => false, "mensagem" => "Esta versão já tem apuração e não pode ser reconfigurada.", "resumo" => []];
        }

        mysqli_begin_transaction($conn);
        $exec = function (string $sql, string $types = "", array $params = []) {
            $r = query($sql, $types, $params);
            $erro = trim(strval($GLOBALS["last_sql_error"] ?? ""));
            if ($r === false && $erro !== "") {
                throw new RuntimeException($erro . " | " . preg_replace('/\s+/', ' ', substr($sql, 0, 180)));
            }
            return $r;
        };
        try {
            $idsMetricas = mysqli_fetch_all(
                $exec("SELECT gme_nb_id FROM gam_metrica WHERE gme_nb_pilar IN (SELECT gpi_nb_id FROM gam_pilar WHERE gpi_nb_versao = ?)", "i", [$versaoId]),
                MYSQLI_ASSOC
            );
            if ($idsMetricas) {
                $lista = implode(",", array_map(fn($r) => intval($r["gme_nb_id"]), $idsMetricas));
                $exec("DELETE FROM gam_regua WHERE gru_nb_metrica IN ({$lista})");
                $exec("DELETE FROM gam_meta WHERE gmt_nb_metrica IN ({$lista})");
            }
            $exec("DELETE FROM gam_metrica WHERE gme_nb_pilar IN (SELECT gpi_nb_id FROM gam_pilar WHERE gpi_nb_versao = ?)", "i", [$versaoId]);
            $exec("DELETE FROM gam_pilar WHERE gpi_nb_versao = ?", "i", [$versaoId]);
            $exec("DELETE FROM gam_regra_elegibilidade WHERE gel_nb_versao = ?", "i", [$versaoId]);

            $resumo = ["pilares" => 0, "metricas" => 0, "reguas" => 0, "metas" => 0, "elegibilidade" => 0];

            foreach ($template["pilares"] as $pilar) {
                $exec(
                    "INSERT INTO gam_pilar
                        (gpi_nb_versao, gpi_tx_codigo, gpi_tx_nome, gpi_tx_descricao, gpi_nb_pesoBp,
                         gpi_nb_tetoCentavos, gpi_nb_pisoCentavos, gpi_nb_pontosMax, gpi_tx_obrigatorio, gpi_nb_ordem, gpi_tx_status)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'ativo')",
                    "isssiiiisi",
                    [$versaoId, $pilar["codigo"], $pilar["nome"], $pilar["descricao"] ?? "", intval($pilar["pesoBp"]),
                     intval($pilar["tetoCentavos"]), intval($pilar["pisoCentavos"]), intval($pilar["pontosMax"] ?? 100), $pilar["obrigatorio"] ?? "sim", intval($pilar["ordem"])]
                );
                $pilarId = intval(mysqli_insert_id($conn));
                $resumo["pilares"]++;

                foreach ($pilar["metricas"] as $metrica) {
                    $exec(
                        "INSERT INTO gam_metrica
                            (gme_nb_pilar, gme_tx_codigo, gme_tx_nome, gme_tx_tipo, gme_tx_fonte, gme_tx_campoFonte,
                             gme_tx_agregacao, gme_tx_sentido, gme_tx_filtroJson, gme_nb_pesoInternoBp, gme_tx_obrigatoria, gme_tx_modo, gme_tx_status)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 10000, 'sim', ?, ?)",
                        "issssssssss",
                        [$pilarId, $metrica["codigo"], $metrica["nome"], $metrica["tipo"], $metrica["fonte"], $metrica["campo"],
                         $metrica["agregacao"], $metrica["sentido"], gam_json_canonico($metrica["filtro"] ?? []), $metrica["modo"] ?? "todas",
                         $metrica["status"] ?? "ativo"]
                    );
                    $metricaId = intval(mysqli_insert_id($conn));
                    $resumo["metricas"]++;

                    foreach ($metrica["reguas"] as $regua) {
                        $exec(
                            "INSERT INTO gam_regua
                                (gru_nb_metrica, gru_tx_cargo, gru_nb_etapaInicio, gru_nb_etapaFim, gru_tx_nome, gru_tx_cor,
                                 gru_nb_ordem, gru_nb_limiteInferior, gru_nb_limiteSuperior, gru_nb_percentualBp, gru_tx_tipoLimite)
                             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'absoluto')",
                            "isiissiddi",
                            [$metricaId, $regua["cargo"] ?? "todos", intval($regua["etapaInicio"] ?? 1), intval($regua["etapaFim"] ?? 999),
                             $regua["nome"], $regua["cor"] ?? "", intval($regua["ordem"]), $regua["min"], $regua["max"], intval($regua["percentualBp"])]
                        );
                        $resumo["reguas"]++;
                    }

                    foreach ($metrica["metas"] as $meta) {
                        $exec(
                            "INSERT INTO gam_meta
                                (gmt_nb_versao, gmt_nb_metrica, gmt_tx_cargo, gmt_tx_escopoTipo, gmt_nb_escopoId,
                                 gmt_nb_etapaInicio, gmt_nb_etapaFim, gmt_nb_valorMeta, gmt_tx_unidade, gmt_tx_status)
                             VALUES (?, ?, ?, 'empresa', 0, ?, ?, ?, ?, 'ativo')",
                            "iisiids",
                            [$versaoId, $metricaId, $meta["cargo"], intval($meta["etapaInicio"]), intval($meta["etapaFim"]),
                             $meta["valor"], gam_metrica_unidade(strval($metrica["codigo"]), strval($metrica["tipo"]))]
                        );
                        $resumo["metas"]++;
                    }
                }
            }

            foreach ($template["elegibilidade"] as $regra) {
                $exec(
                    "INSERT INTO gam_regra_elegibilidade
                        (gel_nb_versao, gel_tx_codigo, gel_tx_nome, gel_tx_tipo, gel_tx_fonte, gel_tx_condicaoJson, gel_nb_ordem, gel_tx_status)
                     VALUES (?, ?, ?, ?, ?, ?, ?, 'ativo')",
                    "isssssi",
                    [$versaoId, $regra["codigo"], $regra["nome"], $regra["tipo"], $regra["fonte"],
                     gam_json_canonico($regra["condicao"] ?? []), intval($regra["ordem"])]
                );
                $resumo["elegibilidade"]++;
            }

            $exec("UPDATE gam_programa_versao SET gav_dt_dataAtualiza = NOW() WHERE gav_nb_id = ?", "i", [$versaoId]);
            mysqli_commit($conn);
            gam_evento_registrar("template_aplicado", [
                "antes" => ["versao" => $versaoId, "template" => $versao["gav_tx_rotulo"] ?? ""],
                "depois" => ["versao" => $versaoId, "template" => $template["nome"], "resumo" => $resumo],
            ]);
            return ["ok" => true, "mensagem" => "Template aplicado: " . $template["nome"] . ".", "resumo" => $resumo];
        } catch (Throwable $e) {
            mysqli_rollback($conn);
            return ["ok" => false, "mensagem" => "Falha ao aplicar template: " . $e->getMessage(), "resumo" => []];
        }
    }
}

if (!function_exists('gam_versao_tem_3_blocos')) {
    /**
     * Indica se a versão tem exatamente a estrutura canônica de 3 blocos.
     */
    function gam_versao_tem_3_blocos(int $versaoId): bool
    {
        $rs = query(
            "SELECT gpi_tx_codigo FROM gam_pilar
              WHERE gpi_nb_versao = ? AND gpi_tx_status = 'ativo'
              ORDER BY gpi_nb_ordem, gpi_nb_id",
            "i",
            [$versaoId]
        );
        $codigos = $rs ? array_map(fn($r) => strval($r["gpi_tx_codigo"]), mysqli_fetch_all($rs, MYSQLI_ASSOC)) : [];
        $esperados = ["autonomia", "endosso", "disciplina_legal"];
        sort($codigos);
        sort($esperados);
        return $codigos === $esperados;
    }
}

if (!function_exists('gam_versao_clonar')) {
    /**
     * Copia pilares, métricas, réguas, metas e elegibilidade de uma versão
     * para outra versão vazia do mesmo programa.
     *
     * @return array{ok:bool, mensagem:string, resumo:array}
     */
    function gam_versao_clonar(int $origemId, int $destinoId): array
    {
        global $conn;
        if ($origemId <= 0 || $destinoId <= 0 || $origemId === $destinoId) {
            return ["ok" => false, "mensagem" => "Versões inválidas para clonagem.", "resumo" => []];
        }

        $rs = query(
            "SELECT * FROM gam_programa_versao WHERE gav_nb_id IN (?, ?)",
            "ii",
            [$origemId, $destinoId]
        );
        $versaoOrigem = null;
        $versaoDestino = null;
        while ($rs && ($row = mysqli_fetch_assoc($rs))) {
            if (intval($row["gav_nb_id"]) === $origemId) {
                $versaoOrigem = $row;
            } else {
                $versaoDestino = $row;
            }
        }
        if (!$versaoOrigem || !$versaoDestino) {
            return ["ok" => false, "mensagem" => "Versão de origem ou destino não encontrada.", "resumo" => []];
        }
        if (intval($versaoOrigem["gav_nb_programa"]) !== intval($versaoDestino["gav_nb_programa"])) {
            return ["ok" => false, "mensagem" => "As versões não pertencem ao mesmo programa.", "resumo" => []];
        }
        if (!in_array(strval($versaoDestino["gav_tx_status"]), ["rascunho", "em_simulacao"], true)) {
            return ["ok" => false, "mensagem" => "A versão de destino precisa ser rascunho ou simulação.", "resumo" => []];
        }
        $rsAp = query("SELECT COUNT(*) AS total FROM gam_apuracao WHERE gap_nb_versao = ?", "i", [$destinoId]);
        if ($rsAp && intval(mysqli_fetch_assoc($rsAp)["total"]) > 0) {
            return ["ok" => false, "mensagem" => "A versão de destino já tem apuração e não pode ser reconfigurada.", "resumo" => []];
        }
        $rsPil = query("SELECT COUNT(*) AS total FROM gam_pilar WHERE gpi_nb_versao = ?", "i", [$destinoId]);
        if ($rsPil && intval(mysqli_fetch_assoc($rsPil)["total"]) > 0) {
            return ["ok" => false, "mensagem" => "A versão de destino já tem pilares.", "resumo" => []];
        }

        $rs = query(
            "SELECT * FROM gam_pilar WHERE gpi_nb_versao = ? ORDER BY gpi_nb_ordem, gpi_nb_id",
            "i",
            [$origemId]
        );
        $pilares = $rs ? mysqli_fetch_all($rs, MYSQLI_ASSOC) : [];
        if (empty($pilares)) {
            return ["ok" => false, "mensagem" => "A versão de origem não tem pilares para copiar.", "resumo" => []];
        }

        mysqli_begin_transaction($conn);
        $exec = function (string $sql, string $types = "", array $params = []) {
            $r = query($sql, $types, $params);
            $erro = trim(strval($GLOBALS["last_sql_error"] ?? ""));
            if ($r === false && $erro !== "") {
                throw new RuntimeException($erro . " | " . preg_replace('/\s+/', ' ', substr($sql, 0, 180)));
            }
            return $r;
        };

        try {
            $resumo = ["pilares" => 0, "metricas" => 0, "reguas" => 0, "metas" => 0, "elegibilidade" => 0];
            foreach ($pilares as $pilar) {
                $exec(
                    "INSERT INTO gam_pilar
                        (gpi_nb_versao, gpi_tx_codigo, gpi_tx_nome, gpi_tx_descricao, gpi_nb_pesoBp,
                         gpi_nb_tetoCentavos, gpi_nb_pisoCentavos, gpi_nb_pontosMax, gpi_tx_obrigatorio, gpi_nb_ordem, gpi_tx_status)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                    "isssiiiisis",
                    [$destinoId, $pilar["gpi_tx_codigo"], $pilar["gpi_tx_nome"], $pilar["gpi_tx_descricao"] ?? "",
                     intval($pilar["gpi_nb_pesoBp"]), intval($pilar["gpi_nb_tetoCentavos"]),
                     intval($pilar["gpi_nb_pisoCentavos"]), intval($pilar["gpi_nb_pontosMax"] ?? 100),
                     $pilar["gpi_tx_obrigatorio"] ?? "sim",
                     intval($pilar["gpi_nb_ordem"]), $pilar["gpi_tx_status"] ?? "ativo"]
                );
                $novoPilarId = intval(mysqli_insert_id($conn));
                $resumo["pilares"]++;

                $rsMetricas = $exec(
                    "SELECT * FROM gam_metrica WHERE gme_nb_pilar = ? ORDER BY gme_nb_id",
                    "i",
                    [intval($pilar["gpi_nb_id"])]
                );
                foreach (mysqli_fetch_all($rsMetricas, MYSQLI_ASSOC) as $metrica) {
                    $exec(
                        "INSERT INTO gam_metrica
                            (gme_nb_pilar, gme_tx_codigo, gme_tx_nome, gme_tx_tipo, gme_tx_fonte, gme_tx_campoFonte,
                             gme_tx_agregacao, gme_tx_sentido, gme_tx_filtroJson, gme_nb_pesoInternoBp,
                             gme_tx_obrigatoria, gme_tx_modo, gme_tx_status)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                        "issssssssisss",
                        [$novoPilarId, $metrica["gme_tx_codigo"], $metrica["gme_tx_nome"], $metrica["gme_tx_tipo"],
                         $metrica["gme_tx_fonte"], $metrica["gme_tx_campoFonte"] ?? "", $metrica["gme_tx_agregacao"] ?? "soma",
                         $metrica["gme_tx_sentido"] ?? "menor_melhor", $metrica["gme_tx_filtroJson"] ?? "[]",
                         intval($metrica["gme_nb_pesoInternoBp"] ?? 10000), $metrica["gme_tx_obrigatoria"] ?? "sim",
                         $metrica["gme_tx_modo"] ?? "todas", $metrica["gme_tx_status"] ?? "ativo"]
                    );
                    $novaMetricaId = intval(mysqli_insert_id($conn));
                    $resumo["metricas"]++;

                    $rsReguas = $exec(
                        "SELECT * FROM gam_regua WHERE gru_nb_metrica = ? ORDER BY gru_nb_ordem, gru_nb_id",
                        "i",
                        [intval($metrica["gme_nb_id"])]
                    );
                    foreach (mysqli_fetch_all($rsReguas, MYSQLI_ASSOC) as $regua) {
                        $exec(
                            "INSERT INTO gam_regua
                                (gru_nb_metrica, gru_tx_cargo, gru_nb_etapaInicio, gru_nb_etapaFim, gru_tx_nome, gru_tx_cor,
                                 gru_nb_ordem, gru_nb_limiteInferior, gru_nb_limiteSuperior, gru_nb_percentualBp,
                                 gru_nb_valorFixoCentavos, gru_tx_tipoLimite)
                             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                            "isiissiddiis",
                            [$novaMetricaId, $regua["gru_tx_cargo"], intval($regua["gru_nb_etapaInicio"]),
                             intval($regua["gru_nb_etapaFim"]), $regua["gru_tx_nome"], $regua["gru_tx_cor"] ?? "",
                             intval($regua["gru_nb_ordem"]), $regua["gru_nb_limiteInferior"],
                             $regua["gru_nb_limiteSuperior"], intval($regua["gru_nb_percentualBp"]),
                             $regua["gru_nb_valorFixoCentavos"], $regua["gru_tx_tipoLimite"] ?? "absoluto"]
                        );
                        $resumo["reguas"]++;
                    }

                    $rsMetas = $exec(
                        "SELECT * FROM gam_meta WHERE gmt_nb_versao = ? AND gmt_nb_metrica = ? ORDER BY gmt_nb_id",
                        "ii",
                        [$origemId, intval($metrica["gme_nb_id"])]
                    );
                    foreach (mysqli_fetch_all($rsMetas, MYSQLI_ASSOC) as $meta) {
                        $exec(
                            "INSERT INTO gam_meta
                                (gmt_nb_versao, gmt_nb_metrica, gmt_tx_cargo, gmt_tx_escopoTipo, gmt_nb_escopoId,
                                 gmt_nb_etapaInicio, gmt_nb_etapaFim, gmt_nb_valorMeta, gmt_tx_unidade, gmt_tx_status)
                             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                            "iissiiidss",
                            [$destinoId, $novaMetricaId, $meta["gmt_tx_cargo"], $meta["gmt_tx_escopoTipo"] ?? "empresa",
                             intval($meta["gmt_nb_escopoId"] ?? 0), intval($meta["gmt_nb_etapaInicio"]),
                             intval($meta["gmt_nb_etapaFim"]), $meta["gmt_nb_valorMeta"], $meta["gmt_tx_unidade"],
                             $meta["gmt_tx_status"] ?? "ativo"]
                        );
                        $resumo["metas"]++;
                    }
                }
            }

            $rsEleg = $exec(
                "SELECT * FROM gam_regra_elegibilidade WHERE gel_nb_versao = ? ORDER BY gel_nb_ordem, gel_nb_id",
                "i",
                [$origemId]
            );
            foreach (mysqli_fetch_all($rsEleg, MYSQLI_ASSOC) as $regra) {
                $exec(
                    "INSERT INTO gam_regra_elegibilidade
                        (gel_nb_versao, gel_tx_codigo, gel_tx_nome, gel_tx_tipo, gel_tx_fonte, gel_tx_condicaoJson, gel_nb_ordem, gel_tx_status)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
                    "isssssis",
                    [$destinoId, $regra["gel_tx_codigo"], $regra["gel_tx_nome"], $regra["gel_tx_tipo"],
                     $regra["gel_tx_fonte"], $regra["gel_tx_condicaoJson"] ?? "{}", intval($regra["gel_nb_ordem"]),
                     $regra["gel_tx_status"] ?? "ativo"]
                );
                $resumo["elegibilidade"]++;
            }

            $exec("UPDATE gam_programa_versao SET gav_dt_dataAtualiza = NOW() WHERE gav_nb_id = ?", "i", [$destinoId]);
            mysqli_commit($conn);
            gam_evento_registrar("versao_clonada", [
                "antes" => ["origem" => $origemId, "destino" => $destinoId],
                "depois" => ["origem" => $origemId, "destino" => $destinoId, "resumo" => $resumo],
            ]);
            return ["ok" => true, "mensagem" => "Versão clonada da anterior.", "resumo" => $resumo];
        } catch (Throwable $e) {
            mysqli_rollback($conn);
            return ["ok" => false, "mensagem" => "Falha ao clonar a versão: " . $e->getMessage(), "resumo" => []];
        }
    }
}
