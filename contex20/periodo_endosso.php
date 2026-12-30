<?php
/**
 * Regras do periodo de fechamento do endosso.
 *
 * O parametro fica no cadastro da empresa:
 *   - empr_tx_periodoAtivo
 *   - empr_nb_periodoDiaInicio
 *   - empr_nb_periodoDiaFim
 *
 * Regra:
 *   - dia_fim < dia_inicio  => periodo da competencia M vai do dia dia_inicio
 *                              de M ate o dia dia_fim de M+1 (ex.: 26 -> 25).
 *   - dia_fim >= dia_inicio => periodo no mesmo mes (ex.: 1 -> 31 = mes civil).
 *
 * O helper puro fica aqui para ser usado tambem nos testes de regressao.
 */

require_once __DIR__ . "/calculo_endosso.php";

if (!function_exists("periodoEndossoConfigNormalizar")) {
    /**
     * Normaliza a configuracao vinda da tabela empresa ou de um array de teste.
     *
     * @param array $empresa Linha com empr_tx_periodoAtivo/empr_nb_periodoDiaInicio/empr_nb_periodoDiaFim
     *                       ou array com ativo/dia_inicio/dia_fim.
     * @return array{ativo:bool,dia_inicio:?int,dia_fim:?int}
     */
    function periodoEndossoConfigNormalizar(array $empresa): array
    {
        $ativoRaw = $empresa["empr_tx_periodoAtivo"] ?? ($empresa["periodoAtivo"] ?? ($empresa["ativo"] ?? "nao"));
        $ativo = ($ativoRaw === true || $ativoRaw === 1 || $ativoRaw === "1" || $ativoRaw === "sim");

        $inicioRaw = $empresa["empr_nb_periodoDiaInicio"] ?? ($empresa["periodoDiaInicio"] ?? ($empresa["dia_inicio"] ?? null));
        $fimRaw    = $empresa["empr_nb_periodoDiaFim"]    ?? ($empresa["periodoDiaFim"]    ?? ($empresa["dia_fim"]    ?? null));
        $vigenciaRaw = $empresa["empr_dt_inicioPeriodoPersonalizado"] ?? ($empresa["inicio_vigencia"] ?? ($empresa["periodoInicioVigencia"] ?? ""));

        $inicio = ($inicioRaw === null || $inicioRaw === "") ? null : intval($inicioRaw);
        $fim    = ($fimRaw    === null || $fimRaw    === "") ? null : intval($fimRaw);
        $vigencia = trim(strval($vigenciaRaw));
        if ($vigencia === "" || $vigencia === "0000-00-00") {
            $vigencia = null;
        }

        return [
            "ativo"           => $ativo,
            "dia_inicio"      => $inicio,
            "dia_fim"         => $fim,
            "inicio_vigencia" => $vigencia,
        ];
    }
}

if (!function_exists("periodoEndossoCalcular")) {
    /**
     * Calcula as datas de um periodo para uma competencia (mes de referencia).
     *
     * @param array  $config   Configuracao normalizada (ou linha da empresa).
     * @param string $refYm    YYYY-MM ou YYYY-MM-DD.
     * @return array
     */
    function periodoEndossoCalcular(array $config, string $refYm): array
    {
        if (isset($config["empr_tx_periodoAtivo"]) || isset($config["periodoAtivo"]) || isset($config["ativo"])) {
            $config = periodoEndossoConfigNormalizar($config);
        }

        $refYm = trim($refYm);
        if (!preg_match('/^(\d{4})-(\d{2})/', $refYm, $m)) {
            return ["erro" => "Competencia invalida."];
        }
        $ano = intval($m[1]);
        $mes = intval($m[2]);
        if ($mes < 1 || $mes > 12) {
            return ["erro" => "Competencia invalida."];
        }
        $ref = sprintf("%04d-%02d-01", $ano, $mes);

        if (empty($config["ativo"])) {
            return [
                "ativo"      => false,
                "modo"       => "legado",
                "ref"        => $ref,
                "inicio"     => $ref,
                "fim"        => date("Y-m-t", strtotime($ref)),
                "dia_inicio" => null,
                "dia_fim"    => null,
                "erro"       => "",
            ];
        }

        $diaInicio = intval($config["dia_inicio"] ?? 0);
        $diaFim    = intval($config["dia_fim"] ?? 0);
        if ($diaInicio < 1 || $diaInicio > 31 || $diaFim < 1 || $diaFim > 31) {
            return ["erro" => "Os dias do periodo personalizado devem estar entre 1 e 31."];
        }
        $vigencia = null;
        $vigenciaRaw = trim(strval($config["inicio_vigencia"] ?? ""));
        if ($vigenciaRaw !== "" && $vigenciaRaw !== "0000-00-00") {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $vigenciaRaw)) {
                return ["erro" => "Informe uma data válida de início do período personalizado."];
            }
            $vigencia = $vigenciaRaw;
        }

        // A competencia de referencia e o mes de FECHAMENTO (mes em que o
        // periodo termina), conforme a rotina de RH/DP:
        // competencia 11/2026 com 26 -> 25 = 26/10/2026 a 25/11/2026.
        $diasMesFim = intval(date("t", strtotime($ref)));
        $fim = sprintf("%04d-%02d-%02d", $ano, $mes, min($diaFim, $diasMesFim));

        if ($diaFim < $diaInicio) {
            $refInicio = date("Y-m-01", strtotime($ref . " -1 month"));
        } else {
            $refInicio = $ref;
        }
        $anoIni = intval(date("Y", strtotime($refInicio)));
        $mesIni = intval(date("n", strtotime($refInicio)));
        $diasMesInicio = intval(date("t", strtotime($refInicio)));
        $inicio = sprintf("%04d-%02d-%02d", $anoIni, $mesIni, min($diaInicio, $diasMesInicio));

        // Inicio de vigencia do periodo personalizado: na primeira competencia
        // (ex.: empresa fechou outubro 01-31 e comeca em 01/11), o primeiro
        // ciclo comeca na vigencia e termina no dia de fechamento seguinte.
        if ($vigencia !== null) {
            if ($fim < $vigencia) {
                return ["erro" => "Competência anterior ao início do período personalizado (" . date("d/m/Y", strtotime($vigencia)) . ")."];
            }
            if ($inicio < $vigencia) {
                $inicio = $vigencia;
            }
        }

        if ($fim < $inicio) {
            return ["erro" => "O fim do periodo ficou anterior ao inicio."];
        }

        return [
            "ativo"      => true,
            "modo"       => "personalizado",
            "ref"        => $ref,
            "inicio"     => $inicio,
            "fim"        => $fim,
            "dia_inicio" => $diaInicio,
            "dia_fim"    => $diaFim,
            "erro"       => "",
        ];
    }
}

if (!function_exists("periodoEndossoValidarConfig")) {
    /**
     * Valida a configuracao do periodo personalizado.
     *
     * Testa ciclos consecutivos (24 meses, incluindo fevereiro bissexto e comum)
     * para garantir que cada periodo comeca exatamente no dia seguinte ao fim do
     * anterior: sem sobreposicao e sem buracos.
     *
     * @return string[] Lista de mensagens de erro (vazia = valido).
     */
    function periodoEndossoValidarConfig(array $config): array
    {
        $cfg = periodoEndossoConfigNormalizar($config);
        if (empty($cfg["ativo"])) {
            return [];
        }

        $erros = [];
        $inicioDia = $cfg["dia_inicio"];
        $fimDia    = $cfg["dia_fim"];
        if ($inicioDia === null || $fimDia === null || $inicioDia < 1 || $inicioDia > 31 || $fimDia < 1 || $fimDia > 31) {
            return ["Informe os dias inicial e final do periodo entre 1 e 31."];
        }
        $vigencia = trim(strval($cfg["inicio_vigencia"] ?? ""));
        if ($vigencia !== "" && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $vigencia)) {
            return ["Informe uma data válida de início do período personalizado."];
        }
        // A validacao dos ciclos e feita sem a vigencia (que so recorta o primeiro ciclo).
        $cfgCiclo = $cfg;
        $cfgCiclo["inicio_vigencia"] = null;

        $anterior = null;
        $falha = null;
        for ($i = 0; $i < 24; $i++) {
            $ts = strtotime("2024-01-01 +{$i} months");
            $refYm = date("Y-m", $ts);
            $p = periodoEndossoCalcular($cfgCiclo, $refYm);
            if (!empty($p["erro"])) {
                $erros[] = $p["erro"];
                return $erros;
            }
            if ($anterior !== null) {
                $esperado = date("Y-m-d", strtotime($anterior["fim"] . " +1 day"));
                if ($p["inicio"] !== $esperado) {
                    $falha = ["anterior" => $anterior, "atual" => $p];
                    break;
                }
            }
            $anterior = $p;
        }

        if ($falha === null) {
            return [];
        }

        $mesFalha = intval(substr($falha["atual"]["inicio"], 5, 2));
        $diasFalha = intval(date("t", strtotime($falha["atual"]["inicio"])));

        if ($inicioDia === 1 && $fimDia === 30) {
            $erros[] = "Os dias 1 a 30 deixam o dia 31 sem fechamento nos meses de 31 dias. "
                . "Deixe o parametro desativado para usar o mes civil ou use 1 a 31.";
        } elseif ($fimDia > $inicioDia) {
            $erros[] = "Os dias {$inicioDia} a {$fimDia} deixam dias sem fechamento ou geram sobreposicao entre ciclos consecutivos"
                . " (ex.: em um mes com {$diasFalha} dias o periodo terminaria em " . substr($falha["atual"]["fim"], 8, 2) . "/{$mesFalha}). "
                . "O dia do mes seguinte nao pode ser maior nem igual ao dia inicial do mes atual, para nao gerar sobreposicao de datas "
                . "(ex.: use 26 a 25). Para o mes civil, deixe o parametro desativado ou use 1 a 31.";
        } elseif ($fimDia === $inicioDia) {
            $erros[] = "Os dias inicial e final iguais ({$inicioDia}) geram sobreposicao entre um ciclo e o seguinte. "
                . "Use um dia final menor que o inicial (ex.: 26 a 25).";
        } else {
            $erros[] = "Os dias {$inicioDia} a {$fimDia} geram sobreposicao ou dias sem fechamento entre ciclos consecutivos"
                . " (na competencia " . substr($falha["atual"]["ref"], 0, 7) . ", o periodo ficaria "
                . substr($falha["atual"]["inicio"], 8, 2) . "/" . substr($falha["atual"]["inicio"], 5, 2) . " a "
                . substr($falha["atual"]["fim"], 8, 2) . "/" . substr($falha["atual"]["fim"], 5, 2) . "). "
                . "Use dias consecutivos, por exemplo 26 a 25.";
        }

        return $erros;
    }
}

if (!function_exists("periodoEndossoPorData")) {
    /**
     * Localiza o periodo personalizado que contem uma data (YYYY-MM-DD).
     *
     * @return array|null
     */
    function periodoEndossoPorData(array $config, string $data): ?array
    {
        $cfg = periodoEndossoConfigNormalizar($config);
        if (empty($cfg["ativo"])) {
            return null;
        }
        $data = substr(trim($data), 0, 10);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $data)) {
            return null;
        }
        $ts = strtotime($data);
        foreach ([0, 1, -1] as $offset) {
            $refYm = date("Y-m", strtotime(date("Y-m-01", $ts) . " {$offset} month"));
            $p = periodoEndossoCalcular($cfg, $refYm);
            if (!empty($p["erro"])) {
                continue;
            }
            if ($data >= $p["inicio"] && $data <= $p["fim"]) {
                return $p;
            }
        }
        return null;
    }
}

if (!function_exists("periodoEndossoReferenciaPadrao")) {
    /**
     * Competencia (mes de fechamento) mais recente cujo periodo ja terminou
     * antes de hoje. E o ultimo periodo fechavel pela regra de nao incluir
     * o dia atual nem datas futuras.
     */
    function periodoEndossoReferenciaPadrao(array $config, ?string $hoje = null): string
    {
        $cfg = periodoEndossoConfigNormalizar($config);
        $hoje = ($hoje !== null && $hoje !== "") ? substr($hoje, 0, 10) : date("Y-m-d");
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $hoje)) {
            $hoje = date("Y-m-d");
        }
        $tsBase = strtotime(date("Y-m-01", strtotime($hoje)));
        if (empty($cfg["ativo"])) {
            // No mes civil, a ultima competencia fechavel e o ultimo mes cujo
            // ultimo dia ja passou (ex.: em 29/12/2026 -> 11/2026, pois 12/2026
            // ainda inclui o dia atual).
            for ($i = 0; $i < 24; $i++) {
                $refYm = date("Y-m", strtotime(date("Y-m-01", $tsBase) . " -{$i} month"));
                $p = periodoEndossoCalcular($cfg, $refYm);
                if (empty($p["erro"]) && $p["fim"] < $hoje) {
                    return $refYm;
                }
            }
            return date("Y-m", strtotime(date("Y-m-01", $tsBase) . " -1 month"));
        }
        for ($i = 0; $i < 24; $i++) {
            $refYm = date("Y-m", strtotime(date("Y-m-01", $tsBase) . " -{$i} month"));
            $p = periodoEndossoCalcular($cfg, $refYm);
            if (!empty($p["erro"])) {
                continue;
            }
            if ($p["fim"] < $hoje) {
                return $refYm;
            }
        }
        $vigencia = trim(strval($cfg["inicio_vigencia"] ?? ""));
        if ($vigencia !== "" && preg_match('/^\d{4}-\d{2}-\d{2}$/', $vigencia)) {
            return substr($vigencia, 0, 7);
        }
        return date("Y-m", $tsBase);
    }
}

if (!function_exists("periodoEndossoPrimeiraCompetenciaFechavel")) {
    /**
     * Primeira competencia valida (a partir da vigencia, quando informada)
     * cujo periodo ja terminou antes de hoje. Usada no primeiro uso do
     * periodo personalizado para sugerir a competencia de transicao.
     */
    function periodoEndossoPrimeiraCompetenciaFechavel(array $config, ?string $hoje = null): string
    {
        $cfg = periodoEndossoConfigNormalizar($config);
        $hoje = ($hoje !== null && $hoje !== "") ? substr($hoje, 0, 10) : date("Y-m-d");
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $hoje)) {
            $hoje = date("Y-m-d");
        }
        $refYm = (empty($cfg["ativo"])) ? date("Y-m") : periodoEndossoReferenciaPadrao($cfg, $hoje);
        $vigencia = trim(strval($cfg["inicio_vigencia"] ?? ""));
        if (!empty($cfg["ativo"]) && $vigencia !== "" && preg_match('/^\d{4}-\d{2}-\d{2}$/', $vigencia)) {
            $refYm = substr($vigencia, 0, 7);
        }
        for ($i = 0; $i < 36; $i++) {
            $p = periodoEndossoCalcular($cfg, $refYm);
            if (empty($p["erro"]) && $p["fim"] < $hoje) {
                return $refYm;
            }
            if (empty($p["erro"]) && $p["inicio"] > $hoje) {
                break;
            }
            $refYm = date("Y-m", strtotime($refYm . "-01 +1 month"));
        }
        return periodoEndossoReferenciaPadrao($cfg, $hoje);
    }
}

if (!function_exists("periodoEndossoInicioEfetivo")) {
    /**
     * Primeiro dia que o funcionario pode ter no periodo: respeita admissao.
     */
    function periodoEndossoInicioEfetivo(array $periodo, string $admissao = ""): string
    {
        $inicio = $periodo["inicio"] ?? "";
        $admissao = substr(trim($admissao), 0, 10);
        if ($inicio !== "" && preg_match('/^\d{4}-\d{2}-\d{2}$/', $admissao) && $admissao > $inicio) {
            return $admissao;
        }
        return $inicio;
    }
}

if (!function_exists("periodoEndossoLinhaEhFinal")) {
    function periodoEndossoLinhaEhFinal(array $linha): bool
    {
        $status = strval($linha["endo_tx_status"] ?? "ativo");
        if ($status !== "ativo") {
            return false;
        }
        $consolidado = $linha["endo_nb_consolidadoEm"] ?? ($linha["endo_nb_consolidado_em"] ?? null);
        if ($consolidado !== null && $consolidado !== "" && intval($consolidado) > 0) {
            return false;
        }
        $tipo = strval($linha["endo_tx_tipo"] ?? "final");
        return $tipo === "" || $tipo === "final";
    }
}

if (!function_exists("periodoEndossoLinhaEhParcialAtiva")) {
    function periodoEndossoLinhaEhParcialAtiva(array $linha): bool
    {
        $status = strval($linha["endo_tx_status"] ?? "ativo");
        if ($status !== "ativo") {
            return false;
        }
        $consolidado = $linha["endo_nb_consolidadoEm"] ?? ($linha["endo_nb_consolidado_em"] ?? null);
        if ($consolidado !== null && $consolidado !== "" && intval($consolidado) > 0) {
            return false;
        }
        return strval($linha["endo_tx_tipo"] ?? "final") === "parcial";
    }
}

if (!function_exists("periodoEndossoClassificar")) {
    /**
     * Classifica as linhas ativas de um periodo.
     *
     * @return array{status:string,tem_final:bool,tem_parcial:bool,final:?array,parciais:array,antecipado:bool}
     */
    function periodoEndossoClassificar(array $linhas, ?array $periodo = null): array
    {
        $final = null;
        $parciais = [];
        foreach ($linhas as $linha) {
            if (!is_array($linha)) {
                continue;
            }
            if (periodoEndossoLinhaEhFinal($linha)) {
                if ($final === null || strcmp(strval($linha["endo_tx_ate"] ?? ""), strval($final["endo_tx_ate"] ?? "")) >= 0) {
                    $final = $linha;
                }
            } elseif (periodoEndossoLinhaEhParcialAtiva($linha)) {
                $parciais[] = $linha;
            }
        }
        usort($parciais, function ($a, $b) {
            $cmp = strcmp(strval($a["endo_tx_de"] ?? ""), strval($b["endo_tx_de"] ?? ""));
            if ($cmp !== 0) {
                return $cmp;
            }
            return intval($a["endo_nb_id"] ?? 0) <=> intval($b["endo_nb_id"] ?? 0);
        });

        $antecipado = false;
        if ($final !== null) {
            $fim = strval($final["endo_tx_ate"] ?? "");
            $fimPeriodo = strval($final["endo_tx_periodoFim"] ?? ($periodo["fim"] ?? ""));
            if ($fim !== "" && $fimPeriodo !== "" && $fim < $fimPeriodo) {
                $antecipado = true;
            }
        }

        $status = "N";
        if ($final !== null) {
            $status = "E";
        } elseif (!empty($parciais)) {
            $status = "EP";
        }

        return [
            "status"      => $status,
            "tem_final"   => $final !== null,
            "tem_parcial" => !empty($parciais),
            "final"       => $final,
            "parciais"    => $parciais,
            "antecipado"  => $antecipado,
        ];
    }
}

if (!function_exists("periodoEndossoConfigEmpresa")) {
    /**
     * Le a configuracao de periodo da empresa (com cache por request).
     */
    function periodoEndossoConfigEmpresa(int $empresaId): array
    {
        static $cache = [];
        $empresaId = intval($empresaId);
        if ($empresaId <= 0) {
            return periodoEndossoConfigNormalizar([]);
        }
        if (isset($cache[$empresaId])) {
            return $cache[$empresaId];
        }
        if (!function_exists("query")) {
            return periodoEndossoConfigNormalizar([]);
        }
        $rs = query("SELECT * FROM empresa WHERE empr_nb_id = ? LIMIT 1", "i", [$empresaId]);
        $row = ($rs instanceof mysqli_result) ? mysqli_fetch_assoc($rs) : null;
        $cache[$empresaId] = periodoEndossoConfigNormalizar(is_array($row) ? $row : []);
        return $cache[$empresaId];
    }
}

if (!function_exists("periodoEndossoConfigMotorista")) {
    /**
     * Configuracao do periodo da empresa do funcionario.
     */
    function periodoEndossoConfigMotorista(array $motorista): array
    {
        if (isset($motorista["empr_tx_periodoAtivo"]) || isset($motorista["periodoAtivo"])) {
            return periodoEndossoConfigNormalizar($motorista);
        }
        $empresaId = intval($motorista["enti_nb_empresa"] ?? ($motorista["empr_nb_id"] ?? 0));
        return periodoEndossoConfigEmpresa($empresaId);
    }
}

if (!function_exists("periodoEndossoGarantirColunas")) {
    /**
     * Migracao defensiva das colunas novas (usada por telas que consultam
     * direto a tabela antes de qualquer migracao global).
     */
    function periodoEndossoGarantirColunas(): void
    {
        global $conn;
        if (!isset($conn) || !($conn instanceof mysqli) || !function_exists("bancoGarantirColuna")) {
            return;
        }
        bancoGarantirColuna($conn, "empresa", "empr_tx_periodoAtivo", "ENUM('sim','nao') NOT NULL DEFAULT 'nao'");
        bancoGarantirColuna($conn, "empresa", "empr_nb_periodoDiaInicio", "TINYINT UNSIGNED NULL");
        bancoGarantirColuna($conn, "empresa", "empr_nb_periodoDiaFim", "TINYINT UNSIGNED NULL");
        bancoGarantirColuna($conn, "empresa", "empr_dt_inicioPeriodoPersonalizado", "DATE NULL");
        bancoGarantirColuna($conn, "endosso", "endo_tx_periodoRef", "DATE NULL");
        bancoGarantirColuna($conn, "endosso", "endo_tx_periodoInicio", "DATE NULL");
        bancoGarantirColuna($conn, "endosso", "endo_tx_periodoFim", "DATE NULL");
        bancoGarantirColuna($conn, "endosso", "endo_tx_tipo", "ENUM('final','parcial') NOT NULL DEFAULT 'final'");
        bancoGarantirColuna($conn, "endosso", "endo_nb_consolidadoEm", "INT NULL");
        if (function_exists("query")) {
            @query(
                "UPDATE endosso
                    SET endo_tx_periodoRef = DATE_FORMAT(endo_tx_periodoFim, '%Y-%m-01'),
                        endo_tx_mes = DATE_FORMAT(endo_tx_periodoFim, '%Y-%m-01')
                  WHERE endo_tx_periodoRef IS NOT NULL
                    AND endo_tx_periodoFim IS NOT NULL
                    AND endo_tx_periodoRef <> DATE_FORMAT(endo_tx_periodoFim, '%Y-%m-01')"
            );
        }
    }
}

if (!function_exists("periodoEndossoExisteLinhaPersonalizada")) {
    function periodoEndossoExisteLinhaPersonalizada(array $motorista): bool
    {
        static $cache = [];
        $id = intval($motorista["enti_nb_id"] ?? 0);
        if ($id <= 0) {
            return false;
        }
        if (array_key_exists($id, $cache)) {
            return $cache[$id];
        }
        $rs = query(
            "SELECT 1 FROM endosso
              WHERE endo_tx_status = 'ativo'
                AND endo_nb_entidade = ?
                AND (endo_nb_consolidadoEm IS NULL OR endo_nb_consolidadoEm = 0)
                AND endo_tx_periodoRef IS NOT NULL
              LIMIT 1",
            "i",
            [$id]
        );
        $cache[$id] = ($rs instanceof mysqli_result && mysqli_num_rows($rs) > 0);
        return $cache[$id];
    }
}

if (!function_exists("periodoEndossoLinhasAtivas")) {
    /**
     * Linhas ativas e nao consolidadas de um funcionario (opcionalmente de um
     * periodo de referencia).
     */
    function periodoEndossoLinhasAtivas(array $motorista, ?string $periodoRef = null): array
    {
        $id = intval($motorista["enti_nb_id"] ?? 0);
        if ($id <= 0) {
            return [];
        }
        $sql = "SELECT * FROM endosso
                WHERE endo_tx_status = 'ativo'
                  AND endo_nb_entidade = ?
                  AND (endo_nb_consolidadoEm IS NULL OR endo_nb_consolidadoEm = 0)";
        $types = "i";
        $params = [$id];
        if ($periodoRef !== null && $periodoRef !== "") {
            $sql .= " AND endo_tx_periodoRef = ?";
            $types .= "s";
            $params[] = substr($periodoRef, 0, 10);
        }
        $sql .= " ORDER BY endo_tx_de ASC, endo_nb_id ASC";
        $rs = query($sql, $types, $params);
        if (!($rs instanceof mysqli_result)) {
            return [];
        }
        return mysqli_fetch_all($rs, MYSQLI_ASSOC) ?: [];
    }
}

if (!function_exists("periodoEndossoLinhaComCsv")) {
    /**
     * Junta a linha do banco com o conteudo do CSV do endosso.
     */
    function periodoEndossoLinhaComCsv(array $row): array
    {
        $filename = trim(strval($row["endo_tx_filename"] ?? ""));
        if ($filename === "" || !function_exists("lerEndossoCSV")) {
            return [];
        }
        $path = ($_SERVER["DOCUMENT_ROOT"] ?? "") . ($_ENV["APP_PATH"] ?? "") . ($_ENV["CONTEX_PATH"] ?? "") . "/arquivos/endosso/" . $filename . ".csv";
        if (!is_file($path)) {
            return [];
        }
        $csv = lerEndossoCSV($filename);
        if (!is_array($csv)) {
            return [];
        }
        foreach ([
            "endo_nb_id", "endo_nb_entidade", "endo_nb_empresa", "endo_tx_matricula",
            "endo_tx_status", "endo_tx_tipo", "endo_tx_periodoRef", "endo_tx_periodoInicio",
            "endo_tx_periodoFim", "endo_nb_consolidadoEm", "endo_tx_mes", "endo_tx_de", "endo_tx_ate"
        ] as $k) {
            if (array_key_exists($k, $row) && $row[$k] !== null && $row[$k] !== "") {
                $csv[$k] = $row[$k];
            }
        }
        if (empty($csv["endo_tx_pontos"]) || !is_array($csv["endo_tx_pontos"])) {
            $csv["endo_tx_pontos"] = [];
        }
        if (empty($csv["totalResumo"]) || !is_array($csv["totalResumo"])) {
            $csv["totalResumo"] = [];
        }
        return $csv;
    }
}

if (!function_exists("periodoEndossoSaldoAnteriorOficial")) {
    /**
     * Saldo anterior oficial: ignora parciais, usa somente o ultimo final ativo
     * com fim anterior ao inicio do periodo/endosso.
     */
    function periodoEndossoSaldoAnteriorOficial(array $motorista, string $dataInicio): string
    {
        $id = intval($motorista["enti_nb_id"] ?? 0);
        $dataInicio = substr(trim($dataInicio), 0, 10);
        $fallback = trim(strval($motorista["enti_tx_banco"] ?? ""));
        if ($fallback === "") {
            $fallback = "00:00";
        }
        if ($id <= 0 || $dataInicio === "") {
            return $fallback;
        }
        $rs = query(
            "SELECT * FROM endosso
              WHERE endo_tx_status = 'ativo'
                AND endo_nb_entidade = ?
                AND endo_tx_ate < ?
                AND (endo_tx_tipo IS NULL OR endo_tx_tipo = 'final')
                AND (endo_nb_consolidadoEm IS NULL OR endo_nb_consolidadoEm = 0)
              ORDER BY endo_tx_ate DESC, endo_nb_id DESC
              LIMIT 1",
            "is",
            [$id, $dataInicio]
        );
        if ($rs instanceof mysqli_result) {
            $row = mysqli_fetch_assoc($rs);
            if (!empty($row)) {
                $csv = periodoEndossoLinhaComCsv($row);
                $saldo = $csv["totalResumo"]["saldoFinal"] ?? "";
                if ($saldo !== "") {
                    return $saldo;
                }
            }
        }
        return $fallback;
    }
}

if (!function_exists("periodoEndossoSomarPrevia")) {
    /**
     * Soma os totais brutos de parciais, sem aplicar pagamento/desconto.
     */
    function periodoEndossoSomarPrevia(array $base, array $novo): array
    {
        foreach ($novo as $key => $value) {
            if (in_array($key, ["saldoAnterior", "saldoBruto", "saldoFinal"], true)) {
                continue;
            }
            if (!array_key_exists($key, $base) || $base[$key] === "") {
                $base[$key] = $value;
                continue;
            }
            $ehHoraBase = is_string($base[$key]) && preg_match('/^-?\d{1,10}:\d{2}$/', trim($base[$key]));
            $ehHoraNovo = is_string($value) && preg_match('/^-?\d{1,10}:\d{2}$/', trim($value));
            if ($ehHoraBase && $ehHoraNovo) {
                $m1 = endossoMinutosOuNulo($base[$key]) ?? 0;
                $m2 = endossoMinutosOuNulo($value) ?? 0;
                $base[$key] = endossoHoras($m1 + $m2);
            }
        }
        return $base;
    }
}

if (!function_exists("periodoEndossoMontar")) {
    /**
     * Monta o endosso consolidado de um periodo personalizado.
     *
     * Se existir final ativo, ele e a fonte oficial.
     * Se so existirem parciais ativos, devolve a previa agregada (sem pagamentos
     * e sem descontos efetivos).
     */
    function periodoEndossoMontar(array $motorista, string $refYm): array
    {
        $cfg = periodoEndossoConfigMotorista($motorista);
        $periodo = [];
        if (!empty($cfg["ativo"])) {
            $periodo = periodoEndossoCalcular($cfg, $refYm);
            if (!empty($periodo["erro"])) {
                return [];
            }
        } else {
            $refBase = preg_match('/^(\d{4})-(\d{2})/', $refYm, $m)
                ? sprintf("%04d-%02d-01", intval($m[1]), intval($m[2]))
                : date("Y-m-01");
            $periodo = periodoEndossoCalcular(["ativo" => false], $refBase);
        }
        $rows = periodoEndossoLinhasAtivas($motorista, $periodo["ref"]);
        if (empty($rows)) {
            return [];
        }
        // Se a empresa desativou o parametro depois de ja ter fechado periodos
        // personalizados, ainda assim le esses periodos pelo snapshot gravado.
        if (empty($cfg["ativo"])) {
            $primeira = $rows[0];
            $inicioSnap = substr(strval($primeira["endo_tx_periodoInicio"] ?? ""), 0, 10);
            $fimSnap = substr(strval($primeira["endo_tx_periodoFim"] ?? ""), 0, 10);
            if($inicioSnap !== "" && $fimSnap !== ""){
                $periodo["inicio"] = $inicioSnap;
                $periodo["fim"] = $fimSnap;
                $periodo["ref"] = $periodo["ref"] ?: substr($inicioSnap, 0, 8) . "01";
            }
        }
        $linhas = [];
        foreach ($rows as $row) {
            $csv = periodoEndossoLinhaComCsv($row);
            if (!empty($csv)) {
                $linhas[] = $csv;
            }
        }
        $class = periodoEndossoClassificar($linhas, $periodo);
        if ($class["tem_final"] && !empty($class["final"])) {
            $resultado = $class["final"];
            $resultado["_status"] = "E";
            $resultado["_eh_previa"] = false;
            $resultado["_antecipado"] = !empty($class["antecipado"]);
            $resultado["_periodo"] = $periodo;
            $resultado["_final_id"] = $resultado["endo_nb_id"] ?? null;
            $resultado["_parciais"] = [];
            return $resultado;
        }
        if (empty($class["parciais"])) {
            return [];
        }

        $parciais = $class["parciais"];
        $base = $parciais[0];
        $pontos = [];
        $total = [];
        $saldoAnterior = null;
        $primeiroDe = "";
        $ultimoAte = "";
        foreach ($parciais as $idx => $parcial) {
            $pontos = array_merge($pontos, $parcial["endo_tx_pontos"] ?? []);
            $tr = $parcial["totalResumo"] ?? [];
            if ($saldoAnterior === null && isset($tr["saldoAnterior"]) && $tr["saldoAnterior"] !== "") {
                $saldoAnterior = $tr["saldoAnterior"];
            }
            if ($idx === 0) {
                $total = $tr;
            } else {
                $total = periodoEndossoSomarPrevia($total, $tr);
            }
            $de = strval($parcial["endo_tx_de"] ?? "");
            $ate = strval($parcial["endo_tx_ate"] ?? "");
            if ($de !== "" && ($primeiroDe === "" || $de < $primeiroDe)) {
                $primeiroDe = $de;
            }
            if ($ate !== "" && $ate > $ultimoAte) {
                $ultimoAte = $ate;
            }
            $base = $parcial;
        }

        if ($saldoAnterior === null || $saldoAnterior === "") {
            $saldoAnterior = periodoEndossoSaldoAnteriorOficial($motorista, $primeiroDe !== "" ? $primeiroDe : $periodo["inicio"]);
        }
        $diff = $total["diffSaldo"] ?? "00:00";
        $total["saldoAnterior"] = $saldoAnterior;
        $total["diffSaldo"] = $diff;
        $total["saldoBruto"] = endossoHoras(
            (endossoMinutosOuNulo($saldoAnterior) ?? 0) + (endossoMinutosOuNulo($diff) ?? 0)
        );
        $total["saldoFinal"] = $total["saldoBruto"];

        foreach ([
            "he50APagar", "he100APagar", "pago_banco", "desconto_manual",
            "desconto_faltas_nao_justificadas", "saldo_perdoado", "faltas_abatidas_he50",
            "faltas_abatidas_saldo", "faltas_saldo_negativo", "faltas_absorvidas", "faltas_perdoadas"
        ] as $k) {
            $total[$k] = "00:00";
        }
        $total["eh_previa"] = "sim";
        $total["tipo_endosso"] = "parcial";
        $total["regra_pagamento"] = "";
        $total["HESemanalAPagar"] = "00:00";
        $total["HEExAPagar"] = "00:00";

        $resultado = $base;
        $resultado["endo_tx_pontos"] = $pontos;
        $resultado["totalResumo"] = $total;
        $resultado["endo_tx_de"] = $primeiroDe !== "" ? $primeiroDe : ($base["endo_tx_de"] ?? "");
        $resultado["endo_tx_ate"] = $ultimoAte !== "" ? $ultimoAte : ($base["endo_tx_ate"] ?? "");
        $resultado["endo_tx_tipo"] = "parcial";
        $resultado["endo_tx_periodoRef"] = $periodo["ref"];
        $resultado["endo_tx_periodoInicio"] = $periodo["inicio"];
        $resultado["endo_tx_periodoFim"] = $periodo["fim"];
        $resultado["_status"] = "EP";
        $resultado["_eh_previa"] = true;
        $resultado["_antecipado"] = false;
        $resultado["_periodo"] = $periodo;
        $resultado["_parciais"] = $parciais;
        return $resultado;
    }
}

if (!function_exists("periodoEndossoPontosArmazenados")) {
    /**
     * Devolve as linhas de ponto ja gravadas em endossos ativos (finais ou
     * parciais nao consolidados) que cruzam um intervalo de datas.
     *
     * @return array{por_data:array<string,array>,tem_previa:bool}
     */
    function periodoEndossoPontosArmazenados(array $motorista, string $dataInicio, string $dataFim): array
    {
        $id = intval($motorista["enti_nb_id"] ?? 0);
        $dataInicio = substr(trim($dataInicio), 0, 10);
        $dataFim = substr(trim($dataFim), 0, 10);
        $ret = ["por_data" => [], "tem_previa" => false];
        if ($id <= 0 || $dataInicio === "" || $dataFim === "") {
            return $ret;
        }
        $rs = query(
            "SELECT * FROM endosso
              WHERE endo_tx_status = 'ativo'
                AND endo_nb_entidade = ?
                AND (endo_nb_consolidadoEm IS NULL OR endo_nb_consolidadoEm = 0)
                AND endo_tx_de <= ?
                AND endo_tx_ate >= ?
              ORDER BY endo_tx_de ASC, endo_nb_id ASC",
            "iss",
            [$id, $dataFim, $dataInicio]
        );
        if (!($rs instanceof mysqli_result)) {
            return $ret;
        }
        $rows = mysqli_fetch_all($rs, MYSQLI_ASSOC) ?: [];
        foreach ($rows as $row) {
            $csv = periodoEndossoLinhaComCsv($row);
            if (empty($csv)) {
                continue;
            }
            $ehParcial = strval($csv["endo_tx_tipo"] ?? "final") === "parcial";
            if ($ehParcial) {
                $ret["tem_previa"] = true;
            }
            foreach (($csv["endo_tx_pontos"] ?? []) as $linha) {
                if (!is_array($linha)) {
                    continue;
                }
                $data = strval($linha["data"] ?? "");
                if ($data === "") {
                    continue;
                }
                $dtLinha = DateTime::createFromFormat("d/m/Y", $data);
                if (!$dtLinha) {
                    continue;
                }
                $dtLinhaIso = $dtLinha->format("Y-m-d");
                if ($dtLinhaIso < $dataInicio || $dtLinhaIso > $dataFim) {
                    continue;
                }
                // Final prevalece sobre parcial se houver sobreposicao residual.
                if (!isset($ret["por_data"][$data]) || !$ehParcial) {
                    $ret["por_data"][$data] = $linha;
                }
            }
        }
        return $ret;
    }
}

if (!function_exists("periodoFechamentoEmpresaCompetencia")) {
    /**
     * Descobre como a competencia foi fechada na empresa. Se houver endosso
     * personalizado ativo para a competencia, usa as datas do periodo
     * personalizado; se houver apenas endosso civil, mantem o mes civil.
     * Sem nenhum endosso, devolve vazio para o chamador decidir pela configuracao.
     *
     * @return array{inicio:string,fim:string,origem:string}
     */
    function periodoFechamentoEmpresaCompetencia(int $empresaId, string $mesRef): array
    {
        $mesRef = substr(trim($mesRef), 0, 7);
        if ($empresaId <= 0 || !preg_match('/^\d{4}-\d{2}$/', $mesRef) || !function_exists("query")) {
            return [];
        }
        $rs = @query(
            "SELECT endo_tx_periodoInicio, endo_tx_periodoFim, endo_tx_periodoRef
               FROM endosso
               JOIN entidade ON enti_nb_id = endo_nb_entidade
              WHERE endo_tx_status = 'ativo'
                AND enti_nb_empresa = ?
                AND (endo_nb_consolidadoEm IS NULL OR endo_nb_consolidadoEm = 0)
                AND DATE_FORMAT(endo_tx_mes, '%Y-%m') = ?
              ORDER BY endo_tx_ate DESC, endo_nb_id DESC",
            "is",
            [$empresaId, $mesRef]
        );
        if (!($rs instanceof mysqli_result)) {
            return [];
        }
        $temCivil = false;
        $temPersonalizado = false;
        $inicioPersonalizado = "";
        $fimPersonalizado = "";
        $civilInicio = $mesRef . "-01";
        $civilFim = date("Y-m-t", strtotime($civilInicio));
        while ($row = mysqli_fetch_assoc($rs)) {
            if (!is_array($row)) {
                continue;
            }
            $inicio = substr(strval($row["endo_tx_periodoInicio"] ?? ""), 0, 10);
            $fim = substr(strval($row["endo_tx_periodoFim"] ?? ""), 0, 10);
            $temSnapshot = !empty($row["endo_tx_periodoRef"]) || $inicio !== "" || $fim !== "";
            $ehCivilSnapshot = ($inicio === $civilInicio && $fim === $civilFim);
            $ehPersonalizado = $temSnapshot && !$ehCivilSnapshot;
            if (!$ehPersonalizado) {
                $temCivil = true;
                continue;
            }
            $temPersonalizado = true;
            if ($inicioPersonalizado === ""
                && preg_match('/^\d{4}-\d{2}-\d{2}$/', $inicio)
                && preg_match('/^\d{4}-\d{2}-\d{2}$/', $fim)) {
                $inicioPersonalizado = $inicio;
                $fimPersonalizado = $fim;
            }
        }
        // Um mes com fechamento civil ativo continua civil (meses antigos
        // fechados antes de a empresa adotar o periodo personalizado, ou
        // fechamentos feitos no proprio mes civil com snapshot).
        if ($temCivil) {
            return [
                "inicio" => $civilInicio,
                "fim" => $civilFim,
                "origem" => "civil",
            ];
        }
        if ($temPersonalizado) {
            if ($inicioPersonalizado !== "" && $fimPersonalizado !== "") {
                return ["inicio" => $inicioPersonalizado, "fim" => $fimPersonalizado, "origem" => "personalizado"];
            }
            $periodo = periodoEndossoPeriodoRelatorio($empresaId, $mesRef);
            return ["inicio" => $periodo["inicio"], "fim" => $periodo["fim"], "origem" => "personalizado"];
        }
        return [];
    }
}

if (!function_exists("periodoEndossoIntervaloRelatorio")) {
    /**
     * Intervalo de datas (ISO Y-m-d) para a legenda do relatorio da competencia.
     * Com periodo personalizado ativo devolve o intervalo configurado (ex.: 26->25
     * na competencia 12/2026 = 26/11/2026 a 25/12/2026); sem ele, o mes civil.
     *
     * @return array{inicio:string,fim:string,ativo:bool}
     */
    function periodoEndossoIntervaloRelatorio(array $config, string $refYm): array
    {
        $refYm = trim($refYm);
        $refBase = preg_match('/^(\d{4})-(\d{2})/', $refYm, $m)
            ? sprintf("%04d-%02d-01", intval($m[1]), intval($m[2]))
            : date("Y-m-01");
        $periodo = periodoEndossoCalcular($config, $refBase);
        if (!empty($periodo["erro"]) || empty($periodo["inicio"]) || empty($periodo["fim"])) {
            $periodo = periodoEndossoCalcular(["ativo" => false], $refBase);
        }
        return [
            "inicio" => substr(strval($periodo["inicio"] ?? $refBase), 0, 10),
            "fim" => substr(strval($periodo["fim"] ?? date("Y-m-t", strtotime($refBase))), 0, 10),
            "ativo" => !empty($periodo["ativo"]),
        ];
    }
}

if (!function_exists("periodoEndossoPeriodoRelatorio")) {
    /**
     * Mesmo intervalo de periodoEndossoIntervaloRelatorio(), lendo a
     * configuracao de periodo personalizado da empresa pelo id.
     *
     * @return array{inicio:string,fim:string,ativo:bool}
     */
    function periodoEndossoPeriodoRelatorio(int $empresaId, string $refYm): array
    {
        $config = $empresaId > 0
            ? periodoEndossoConfigEmpresa($empresaId)
            : periodoEndossoConfigNormalizar([]);
        return periodoEndossoIntervaloRelatorio($config, $refYm);
    }
}
