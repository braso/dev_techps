<?php
/**
 * Réguas (faixas) de uma métrica.
 *
 * A tela trabalha com o conceito de "Até": o gestor informa o limite superior
 * de cada faixa e o sistema calcula o início da próxima. A última faixa fica
 * aberta (sem "Até") e representa "acima de...".
 */

if (!function_exists('gam_metrica_unidade')) {
    function gam_metrica_unidade(string $codigo, string $tipo): string
    {
        if ($tipo === "booleano") {
            return "cumprido";
        }
        if ($codigo === "ajustes_puniveis") {
            return "ajustes";
        }
        if ($codigo === "documentos_nao_assinados") {
            return "documentos";
        }
        return "ocorrencias";
    }
}

if (!function_exists('gam_penalidade_tipos')) {
    function gam_penalidade_tipos(): array
    {
        return [
            "advertencia_verbal" => "Advertência verbal",
            "advertencia_escrita" => "Advertência escrita",
            "suspensao" => "Suspensão",
        ];
    }
}

if (!function_exists('gam_penalidade_label')) {
    function gam_penalidade_label(string $tipo): string
    {
        $tipos = gam_penalidade_tipos();
        return $tipos[$tipo] ?? ucfirst(str_replace("_", " ", $tipo));
    }
}

if (!function_exists('gam_penalidade_tipos_formais')) {
    /**
     * Tipos que contam como advertência formal no Pilar 3.
     * A advertência verbal é registrada para histórico, mas não desconta o prêmio.
     */
    function gam_penalidade_tipos_formais(): array
    {
        return ["advertencia_escrita", "suspensao"];
    }
}

if (!function_exists('gam_etapa_label')) {
    function gam_etapa_label($inicio, $fim): string
    {
        $inicio = intval($inicio);
        $fim = intval($fim);
        if ($inicio === 1 && $fim === 1) return "1";
        if ($inicio === 2 && $fim === 2) return "2";
        if ($inicio >= 3 && $fim >= 999) return "3+";
        if ($fim >= 999) return $inicio . "+";
        if ($inicio === $fim) return (string) $inicio;
        return $inicio . "–" . $fim;
    }
}

if (!function_exists('gam_etapa_intervalo')) {
    /**
     * Converte o seletor "1", "2" ou "3+" em início/fim.
     * 3+ usa fim 999 para representar todos os meses seguintes.
     */
    function gam_etapa_intervalo(string $etapa): array
    {
        $etapa = trim($etapa);
        if ($etapa === "2") return [2, 2];
        if ($etapa === "3") return [3, 999];
        if ($etapa === "1mais" || $etapa === "1+") return [1, 999];
        return [1, 1];
    }
}

if (!function_exists('gam_regra_metricas_editaveis')) {
    /**
     * Métricas ativas (não informativas) de uma versão, em ordem de pilar.
     */
    function gam_regra_metricas_editaveis(int $versaoId): array
    {
        $rs = query(
            "SELECT m.*, p.gpi_tx_nome AS pilar_nome, p.gpi_nb_ordem AS pilar_ordem
               FROM gam_metrica m
               JOIN gam_pilar p ON p.gpi_nb_id = m.gme_nb_pilar
              WHERE p.gpi_nb_versao = ? AND m.gme_tx_status = 'ativo'
              ORDER BY p.gpi_nb_ordem, m.gme_nb_id",
            "i",
            [$versaoId]
        );
        return $rs ? mysqli_fetch_all($rs, MYSQLI_ASSOC) : [];
    }
}

if (!function_exists('gam_regra_buscar_metrica')) {
    function gam_regra_buscar_metrica(int $metricaId, int $versaoId): ?array
    {
        $rs = query(
            "SELECT m.*, p.gpi_nb_versao, p.gpi_tx_nome AS pilar_nome, p.gpi_nb_tetoCentavos AS pilar_teto
               FROM gam_metrica m
               JOIN gam_pilar p ON p.gpi_nb_id = m.gme_nb_pilar
              WHERE m.gme_nb_id = ? AND p.gpi_nb_versao = ? AND m.gme_tx_status = 'ativo'
              LIMIT 1",
            "ii",
            [$metricaId, $versaoId]
        );
        return $rs ? (mysqli_fetch_assoc($rs) ?: null) : null;
    }
}

if (!function_exists('gam_regra_grupos')) {
    /**
     * Agrupa as faixas de uma métrica por cargo + etapa.
     */
    function gam_regra_grupos(int $metricaId): array
    {
        $rs = query(
            "SELECT * FROM gam_regua WHERE gru_nb_metrica = ? ORDER BY CASE gru_tx_cargo WHEN 'Motorista' THEN 1 WHEN 'Ajudante' THEN 2 ELSE 3 END, gru_nb_etapaInicio, gru_nb_ordem",
            "i",
            [$metricaId]
        );
        $rows = $rs ? mysqli_fetch_all($rs, MYSQLI_ASSOC) : [];
        $grupos = [];
        foreach ($rows as $row) {
            $chave = $row["gru_tx_cargo"] . "|" . intval($row["gru_nb_etapaInicio"]) . "|" . intval($row["gru_nb_etapaFim"]);
            if (!isset($grupos[$chave])) {
                $grupos[$chave] = [
                    "cargo" => $row["gru_tx_cargo"],
                    "etapaInicio" => intval($row["gru_nb_etapaInicio"]),
                    "etapaFim" => intval($row["gru_nb_etapaFim"]),
                    "bandas" => [],
                ];
            }
            $grupos[$chave]["bandas"][] = $row;
        }
        return array_values($grupos);
    }
}

if (!function_exists('gam_regra_bandas')) {
    function gam_regra_bandas(int $metricaId, string $cargo, int $etapaInicio, int $etapaFim): array
    {
        $rs = query(
            "SELECT * FROM gam_regua
              WHERE gru_nb_metrica = ? AND gru_tx_cargo = ? AND gru_nb_etapaInicio = ? AND gru_nb_etapaFim = ?
              ORDER BY gru_nb_ordem",
            "isii",
            [$metricaId, $cargo, $etapaInicio, $etapaFim]
        );
        return $rs ? mysqli_fetch_all($rs, MYSQLI_ASSOC) : [];
    }
}

if (!function_exists('gam_meta_alvo_grupo')) {
    /**
     * Deriva a meta (Ouro) a partir das faixas salvas.
     * - menor_melhor: limite superior da faixa de 100%.
     * - maior_melhor/binária: limite inferior da faixa de 100%.
     */
    function gam_meta_alvo_grupo(array $bandas, string $sentido, string $tipo): float
    {
        foreach ($bandas as $b) {
            if (intval($b["gru_nb_percentualBp"]) !== 10000) {
                continue;
            }
            if ($tipo === "booleano" || $sentido === "maior_melhor") {
                return floatval($b["gru_nb_limiteInferior"]);
            }
            return $b["gru_nb_limiteSuperior"] !== null ? floatval($b["gru_nb_limiteSuperior"]) : 0.0;
        }
        return ($tipo === "booleano" || $sentido === "maior_melhor") ? 1.0 : 0.0;
    }
}

if (!function_exists('gam_meta_sincronizar_grupo')) {
    /**
     * Mantém gam_meta alinhada às faixas de um grupo (métrica + cargo + etapa).
     * Deve ser chamada dentro da transação de salvamento das faixas.
     */
    function gam_meta_sincronizar_grupo(int $metricaId, string $cargo, int $etapaInicio, int $etapaFim, array $bandas): void
    {
        $rs = query(
            "SELECT m.gme_tx_sentido, m.gme_tx_tipo, m.gme_tx_codigo, p.gpi_nb_versao
               FROM gam_metrica m
               JOIN gam_pilar p ON p.gpi_nb_id = m.gme_nb_pilar
              WHERE m.gme_nb_id = ? LIMIT 1",
            "i",
            [$metricaId]
        );
        $metrica = $rs ? mysqli_fetch_assoc($rs) : null;
        if (!$metrica) {
            return;
        }

        $alvo = gam_meta_alvo_grupo($bandas, strval($metrica["gme_tx_sentido"]), strval($metrica["gme_tx_tipo"]));
        $unidade = gam_metrica_unidade(strval($metrica["gme_tx_codigo"]), strval($metrica["gme_tx_tipo"]));

        query(
            "DELETE FROM gam_meta
              WHERE gmt_nb_metrica = ? AND gmt_tx_cargo = ? AND gmt_nb_etapaInicio = ? AND gmt_nb_etapaFim = ?",
            "isii",
            [$metricaId, $cargo, $etapaInicio, $etapaFim]
        );
        if (gam_sql_erro() !== "") {
            throw new RuntimeException("Falha ao limpar meta: " . gam_sql_erro());
        }

        query(
            "INSERT INTO gam_meta
                (gmt_nb_versao, gmt_nb_metrica, gmt_tx_cargo, gmt_tx_escopoTipo, gmt_nb_escopoId,
                 gmt_nb_etapaInicio, gmt_nb_etapaFim, gmt_nb_valorMeta, gmt_tx_unidade, gmt_tx_status)
             VALUES (?, ?, ?, 'empresa', 0, ?, ?, ?, ?, 'ativo')",
            "iisiids",
            [intval($metrica["gpi_nb_versao"]), $metricaId, $cargo, $etapaInicio, $etapaFim, $alvo, $unidade]
        );
        if (gam_sql_erro() !== "") {
            throw new RuntimeException("Falha ao gravar meta: " . gam_sql_erro());
        }
    }
}

if (!function_exists('gam_meta_excluir_grupo')) {
    function gam_meta_excluir_grupo(int $metricaId, string $cargo, int $etapaInicio, int $etapaFim): void
    {
        query(
            "DELETE FROM gam_meta
              WHERE gmt_nb_metrica = ? AND gmt_tx_cargo = ? AND gmt_nb_etapaInicio = ? AND gmt_nb_etapaFim = ?",
            "isii",
            [$metricaId, $cargo, $etapaInicio, $etapaFim]
        );
        if (gam_sql_erro() !== "") {
            throw new RuntimeException("Falha ao excluir meta: " . gam_sql_erro());
        }
    }
}

if (!function_exists('gam_meta_sincronizar_metrica')) {
    /**
     * Reconstrói todas as metas de uma métrica a partir das faixas existentes.
     * Usado na correção única de dados antigos.
     */
    function gam_meta_sincronizar_metrica(int $metricaId): void
    {
        query("DELETE FROM gam_meta WHERE gmt_nb_metrica = ?", "i", [$metricaId]);
        if (gam_sql_erro() !== "") {
            throw new RuntimeException("Falha ao limpar metas da métrica: " . gam_sql_erro());
        }
        foreach (gam_regra_grupos($metricaId) as $grupo) {
            gam_meta_sincronizar_grupo(
                $metricaId,
                strval($grupo["cargo"]),
                intval($grupo["etapaInicio"]),
                intval($grupo["etapaFim"]),
                $grupo["bandas"]
            );
        }
    }
}

if (!function_exists('gam_regra_exemplo_5')) {
    function gam_regra_exemplo_5(): array
    {
        return [
            ["ate" => 10, "pct" => 100, "nome" => "Ouro", "cor" => "#d97706"],
            ["ate" => 50, "pct" => 60, "nome" => "Prata", "cor" => "#6b7280"],
            ["ate" => 100, "pct" => 30, "nome" => "Bronze", "cor" => "#92400e"],
            ["ate" => 200, "pct" => 10, "nome" => "Atenção", "cor" => "#0ea5e9"],
            ["ate" => null, "pct" => 0, "nome" => "Fora", "cor" => "#dc2626"],
        ];
    }
}

if (!function_exists('gam_regra_sugestao')) {
    /**
     * Sugestão de 3 faixas para um grupo ainda sem régua.
     */
    function gam_regra_sugestao(string $codigo, string $cargo, int $etapaInicio): array
    {
        $ouro = null;
        $prata = null;
        if ($codigo === "ajustes_puniveis") {
            if ($cargo === "Ajudante") {
                $ouro = 6;
                $prata = 12;
            } elseif ($cargo === "Motorista") {
                if ($etapaInicio <= 1) {
                    $ouro = 80;
                    $prata = 130;
                } elseif ($etapaInicio === 2) {
                    $ouro = 40;
                    $prata = 70;
                } else {
                    $ouro = 15;
                    $prata = 30;
                }
            }
        }
        return [
            ["ate" => $ouro, "pct" => 100, "nome" => "Ouro", "cor" => "#d97706"],
            ["ate" => $prata, "pct" => 50, "nome" => "Prata", "cor" => "#6b7280"],
            ["ate" => null, "pct" => 0, "nome" => "Bronze", "cor" => "#92400e"],
        ];
    }
}

if (!function_exists('gam_regra_sugestao_por_metrica')) {
    /**
     * Sugestão válida para qualquer métrica de contagem.
     * Para "ajustes_puniveis" usa a escada conhecida; para as demais, uma
     * régua conservadora de 0 = 100% / acima de 0 = 0% (menor é melhor) ou
     * 0 = 0% / 1+ = 100% (maior é melhor).
     */
    function gam_regra_sugestao_por_metrica(array $metrica, string $cargo, int $etapaInicio): array
    {
        if (strval($metrica["gme_tx_codigo"] ?? "") === "ajustes_puniveis") {
            return gam_regra_sugestao("ajustes_puniveis", $cargo, $etapaInicio);
        }
        if (strval($metrica["gme_tx_sentido"] ?? "menor_melhor") === "maior_melhor") {
            return [
                ["ate" => 0, "pct" => 0, "nome" => "Não cumprido", "cor" => "#dc2626"],
                ["ate" => null, "pct" => 100, "nome" => "Cumprido", "cor" => "#059669"],
            ];
        }
        return [
            ["ate" => 0, "pct" => 100, "nome" => "Conforme", "cor" => "#059669"],
            ["ate" => null, "pct" => 0, "nome" => "Não conforme", "cor" => "#dc2626"],
        ];
    }
}

if (!function_exists('gam_regra_salvar')) {
    /**
     * Substitui as faixas de uma métrica/cargo/etapa.
     *
     * @param array $linhas cada linha: ['ate' => int|null, 'pct' => int, 'nome' => string, 'cor' => string]
     * @return array{ok:bool, mensagem:string, total:int}
     */
    function gam_regra_salvar(int $metricaId, string $cargo, int $etapaInicio, int $etapaFim, array $linhas): array
    {
        global $conn;
        $cargo = trim($cargo);
        if (!in_array($cargo, ["Motorista", "Ajudante", "todos"], true)) {
            return ["ok" => false, "mensagem" => "Cargo inválido.", "total" => 0];
        }
        if ($etapaInicio < 1 || $etapaFim < $etapaInicio) {
            return ["ok" => false, "mensagem" => "Etapa inválida.", "total" => 0];
        }
        $total = count($linhas);
        if ($total < 1 || $total > 5) {
            return ["ok" => false, "mensagem" => "Use de 1 a 5 faixas.", "total" => 0];
        }

        $normalizadas = [];
        $anterior = -1;
        foreach ($linhas as $i => $linha) {
            $ateRaw = trim(strval($linha["ate"] ?? ""));
            $pctRaw = trim(strval($linha["pct"] ?? ""));
            $pct = intval($pctRaw);
            $nome = trim(strval($linha["nome"] ?? ""));
            $cor = trim(strval($linha["cor"] ?? ""));
            $ehUltima = ($i === $total - 1);

            if (!preg_match('/^\d+$/', $pctRaw)) {
                return ["ok" => false, "mensagem" => "O percentual da faixa " . ($i + 1) . " deve ser um número inteiro.", "total" => 0];
            }
            if ($pct < 0 || $pct > 100) {
                return ["ok" => false, "mensagem" => "O percentual da faixa " . ($i + 1) . " deve estar entre 0 e 100.", "total" => 0];
            }

            if ($ateRaw === "") {
                if (!$ehUltima) {
                    return ["ok" => false, "mensagem" => "Só a última faixa pode ficar sem 'Até'.", "total" => 0];
                }
                $ate = null;
            } else {
                if (!preg_match('/^\d+$/', $ateRaw)) {
                    return ["ok" => false, "mensagem" => "O 'Até' da faixa " . ($i + 1) . " deve ser um número inteiro.", "total" => 0];
                }
                $ate = intval($ateRaw);
                if ($ate <= $anterior) {
                    return ["ok" => false, "mensagem" => "Os limites 'Até' devem ser crescentes e sem repetição.", "total" => 0];
                }
                $anterior = $ate;
            }

            if ($ate === null && !$ehUltima) {
                return ["ok" => false, "mensagem" => "Faixa aberta só pode ser a última.", "total" => 0];
            }

            $normalizadas[] = [
                "ate" => $ate,
                "pct" => $pct,
                "nome" => $nome !== "" ? $nome : ("Faixa " . ($i + 1)),
                "cor" => $cor !== "" ? $cor : "#6b7280",
                "ordem" => ($i + 1) * 10,
            ];
        }

        if ($normalizadas[count($normalizadas) - 1]["ate"] !== null) {
            return ["ok" => false, "mensagem" => "A última faixa deve ficar sem 'Até' (aberta, acima de...).", "total" => 0];
        }

        $rsSobreposto = query(
            "SELECT COUNT(*) AS total FROM gam_regua
              WHERE gru_nb_metrica = ? AND gru_tx_cargo = ?
                AND NOT (gru_nb_etapaFim < ? OR gru_nb_etapaInicio > ?)
                AND NOT (gru_nb_etapaInicio = ? AND gru_nb_etapaFim = ?)",
            "isiiii",
            [$metricaId, $cargo, $etapaInicio, $etapaFim, $etapaInicio, $etapaFim]
        );
        $sobreposto = $rsSobreposto ? intval(mysqli_fetch_assoc($rsSobreposto)["total"]) : 0;
        if ($sobreposto > 0) {
            return ["ok" => false, "mensagem" => "Já existe um grupo deste cargo com etapa sobreposta. Exclua o grupo antigo antes de criar outro.", "total" => 0];
        }

        $antes = gam_regra_bandas($metricaId, $cargo, $etapaInicio, $etapaFim);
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

            $exec(
                "DELETE FROM gam_regua WHERE gru_nb_metrica = ? AND gru_tx_cargo = ? AND gru_nb_etapaInicio = ? AND gru_nb_etapaFim = ?",
                "isii",
                [$metricaId, $cargo, $etapaInicio, $etapaFim]
            );

            $min = 0;
            foreach ($normalizadas as $linha) {
                $max = $linha["ate"];
                $exec(
                    "INSERT INTO gam_regua
                        (gru_nb_metrica, gru_tx_cargo, gru_nb_etapaInicio, gru_nb_etapaFim, gru_tx_nome, gru_tx_cor,
                         gru_nb_ordem, gru_nb_limiteInferior, gru_nb_limiteSuperior, gru_nb_percentualBp, gru_tx_tipoLimite)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'absoluto')",
                    "isiissiddi",
                    [$metricaId, $cargo, $etapaInicio, $etapaFim, $linha["nome"], $linha["cor"],
                     $linha["ordem"], $min, $max, $linha["pct"] * 100]
                );
                if ($max !== null) {
                    $min = $max + 1;
                }
            }

            $bandasSalvas = gam_regra_bandas($metricaId, $cargo, $etapaInicio, $etapaFim);
            gam_meta_sincronizar_grupo($metricaId, $cargo, $etapaInicio, $etapaFim, $bandasSalvas);

            $exec(
                "UPDATE gam_programa_versao SET gav_dt_dataAtualiza = NOW()
                  WHERE gav_nb_id = (SELECT gpi_nb_versao FROM gam_pilar WHERE gpi_nb_id = (SELECT gme_nb_pilar FROM gam_metrica WHERE gme_nb_id = ?))",
                "i",
                [$metricaId]
            );
            mysqli_commit($conn);

            gam_evento_registrar("reguas_salvas", [
                "antes" => ["metrica" => $metricaId, "cargo" => $cargo, "etapa" => $etapaInicio . "-" . $etapaFim, "bandas" => $antes],
                "depois" => ["metrica" => $metricaId, "cargo" => $cargo, "etapa" => $etapaInicio . "-" . $etapaFim, "bandas" => $normalizadas],
            ]);
            return ["ok" => true, "mensagem" => "Faixas salvas.", "total" => count($normalizadas)];
        } catch (Throwable $e) {
            mysqli_rollback($conn);
            return ["ok" => false, "mensagem" => "Falha ao salvar as faixas: " . $e->getMessage(), "total" => 0];
        }
    }
}

if (!function_exists('gam_regra_excluir')) {
    /**
     * Remove o grupo (todas as faixas de uma métrica/cargo/etapa).
     *
     * @return array{ok:bool, mensagem:string, total:int}
     */
    function gam_regra_excluir(int $metricaId, string $cargo, int $etapaInicio, int $etapaFim): array
    {
        global $conn;
        $cargo = trim($cargo);
        if (!in_array($cargo, ["Motorista", "Ajudante", "todos"], true)) {
            return ["ok" => false, "mensagem" => "Cargo inválido.", "total" => 0];
        }
        $antes = gam_regra_bandas($metricaId, $cargo, $etapaInicio, $etapaFim);
        if (empty($antes)) {
            return ["ok" => false, "mensagem" => "Este grupo não tem faixas para excluir.", "total" => 0];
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
            $exec(
                "DELETE FROM gam_regua WHERE gru_nb_metrica = ? AND gru_tx_cargo = ? AND gru_nb_etapaInicio = ? AND gru_nb_etapaFim = ?",
                "isii",
                [$metricaId, $cargo, $etapaInicio, $etapaFim]
            );
            gam_meta_excluir_grupo($metricaId, $cargo, $etapaInicio, $etapaFim);
            $exec(
                "UPDATE gam_programa_versao SET gav_dt_dataAtualiza = NOW()
                  WHERE gav_nb_id = (SELECT gpi_nb_versao FROM gam_pilar WHERE gpi_nb_id = (SELECT gme_nb_pilar FROM gam_metrica WHERE gme_nb_id = ?))",
                "i",
                [$metricaId]
            );
            mysqli_commit($conn);
            gam_evento_registrar("reguas_grupo_excluido", [
                "antes" => ["metrica" => $metricaId, "cargo" => $cargo, "etapa" => $etapaInicio . "-" . $etapaFim, "bandas" => $antes],
                "depois" => ["metrica" => $metricaId, "cargo" => $cargo, "etapa" => $etapaInicio . "-" . $etapaFim, "bandas" => []],
            ]);
            return ["ok" => true, "mensagem" => "Grupo excluído (" . count($antes) . " faixa(s)).", "total" => count($antes)];
        } catch (Throwable $e) {
            mysqli_rollback($conn);
            return ["ok" => false, "mensagem" => "Falha ao excluir o grupo: " . $e->getMessage(), "total" => 0];
        }
    }
}
