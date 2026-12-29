<?php
/**
 * Conectores de leitura das fontes do módulo.
 *
 * Nada aqui altera ponto, endosso, assinatura ou NC. O módulo só lê e
 * normaliza o dado para o motor de apuração.
 */

if (!function_exists('gam_fonte_intervalo_empresa')) {
    /**
     * Intervalo de datas civis da competência para a empresa.
     *
     * Usa a mesma regra do espelho e dos relatórios: respeita o período
     * personalizado da empresa quando a competência já está na vigência (ou
     * foi fechada com ele) e mantém o mês civil quando ainda não entrou no
     * período personalizado.
     *
     * @return array{inicio:string, fim:string, origem:string}
     */
    function gam_fonte_intervalo_empresa(int $empresaId, string $competencia): array
    {
        $competencia = gam_competencia_parse($competencia);
        if ($competencia === "") {
            $competencia = gam_competencia_atual();
        }
        $inicio = $competencia . "-01";
        $fim = date("Y-m-t", strtotime($inicio));
        if ($empresaId <= 0) {
            return ["inicio" => $inicio, "fim" => $fim, "origem" => "civil"];
        }

        if (!function_exists("periodoFechamentoEmpresaCompetencia") || !function_exists("periodoEndossoPeriodoRelatorio")) {
            $arquivo = dirname(__DIR__, 3) . "/contex20/periodo_endosso.php";
            if (is_file($arquivo)) {
                require_once $arquivo;
            }
        }

        if (function_exists("periodoFechamentoEmpresaCompetencia")) {
            $fechamento = periodoFechamentoEmpresaCompetencia($empresaId, $competencia);
            $inicioFechamento = substr(strval($fechamento["inicio"] ?? ""), 0, 10);
            $fimFechamento = substr(strval($fechamento["fim"] ?? ""), 0, 10);
            if ($inicioFechamento !== "" && $fimFechamento !== "") {
                return [
                    "inicio" => $inicioFechamento,
                    "fim" => $fimFechamento,
                    "origem" => strval($fechamento["origem"] ?? "personalizado"),
                ];
            }
        }

        if (function_exists("periodoEndossoPeriodoRelatorio")) {
            $periodo = periodoEndossoPeriodoRelatorio($empresaId, $competencia);
            $inicioPeriodo = substr(strval($periodo["inicio"] ?? ""), 0, 10);
            $fimPeriodo = substr(strval($periodo["fim"] ?? ""), 0, 10);
            if ($inicioPeriodo !== "" && $fimPeriodo !== "") {
                return [
                    "inicio" => $inicioPeriodo,
                    "fim" => $fimPeriodo,
                    "origem" => !empty($periodo["ativo"]) ? "personalizado" : "civil",
                ];
            }
        }

        return ["inicio" => $inicio, "fim" => $fim, "origem" => "civil"];
    }
}

if (!function_exists('gam_fonte_intervalo')) {
    /**
     * Intervalo fechado da competência (AAAA-MM), com horário para os filtros
     * de ponto e assinatura. Quando a empresa é informada, respeita o período
     * de fechamento personalizado dela.
     *
     * @return array{inicio:string, fim:string}
     */
    function gam_fonte_intervalo(string $competencia, int $empresaId = 0): array
    {
        $periodo = gam_fonte_intervalo_empresa($empresaId, $competencia);
        return [
            "inicio" => $periodo["inicio"] . " 00:00:00",
            "fim" => $periodo["fim"] . " 23:59:59",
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
            "SELECT enti_tx_matricula, enti_nb_empresa FROM entidade WHERE enti_nb_id = ? LIMIT 1",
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

        $empresaPeriodo = $empresaId > 0 ? $empresaId : intval($entidade["enti_nb_empresa"] ?? 0);
        $intervalo = gam_fonte_intervalo($competencia, $empresaPeriodo);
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
                "periodo_inicio" => substr($intervalo["inicio"], 0, 10),
                "periodo_fim" => substr($intervalo["fim"], 0, 10),
            ],
        ];
    }
}

if (!function_exists('gam_fonte_doc_normalizar_arquivo')) {
    /**
     * Normaliza o nome de um arquivo/documento para comparar vínculos entre
     * `documento_funcionario` e `solicitacoes_assinatura` sem depender de
     * caixa, acentos, espaços ou pontuação do nome.
     */
    function gam_fonte_doc_normalizar_arquivo(string $nome): string
    {
        $nome = trim($nome);
        if ($nome === "") {
            return "";
        }
        $nome = str_replace("\\", "/", $nome);
        $partes = explode("/", $nome);
        $base = trim(strval(end($partes)));
        if ($base === "") {
            return "";
        }
        $base = preg_replace('/\.[A-Za-z0-9]{1,6}$/', '', $base) ?? $base;
        $base = function_exists("mb_strtolower") ? mb_strtolower($base, "UTF-8") : strtolower($base);
        $base = preg_replace('/[^\p{L}\p{N}]+/u', '_', $base) ?? $base;
        return trim($base, "_");
    }
}

if (!function_exists('gam_fonte_doc_normalizar_cpf')) {
    function gam_fonte_doc_normalizar_cpf(string $cpf): string
    {
        return preg_replace('/\D+/', '', $cpf) ?? "";
    }
}

if (!function_exists('gam_fonte_doc_df_caminho_exato')) {
    function gam_fonte_doc_df_caminho_exato(array $df, array $sol): bool
    {
        $caminhoDf = str_replace("\\", "/", trim(strval($df["docu_tx_caminho"] ?? "")));
        $caminhoSol = str_replace("\\", "/", trim(strval($sol["caminho_arquivo"] ?? "")));
        return $caminhoDf !== "" && $caminhoSol !== "" && $caminhoDf === $caminhoSol;
    }
}

if (!function_exists('gam_fonte_doc_df_corresponde')) {
    /**
     * Verifica se um registro de `documento_funcionario` corresponde à
     * solicitação de assinatura pelo arquivo (caminho exato ou nome normalizado
     * + tipo compatível).
     */
    function gam_fonte_doc_df_corresponde(array $df, array $sol): bool
    {
        $tipoDf = intval($df["docu_tx_tipo"] ?? 0);
        $tipoSol = intval($sol["tipo_documento_id"] ?? 0);
        if ($tipoDf > 0 && $tipoSol > 0 && $tipoDf !== $tipoSol) {
            return false;
        }

        if (gam_fonte_doc_df_caminho_exato($df, $sol)) {
            return true;
        }

        $caminhoDf = str_replace("\\", "/", trim(strval($df["docu_tx_caminho"] ?? "")));
        $caminhoSol = str_replace("\\", "/", trim(strval($sol["caminho_arquivo"] ?? "")));

        $nomesDf = [];
        foreach ([$caminhoDf, strval($df["docu_tx_nome"] ?? "")] as $origemDf) {
            $norm = gam_fonte_doc_normalizar_arquivo($origemDf);
            if ($norm !== "") {
                $nomesDf[$norm] = true;
            }
        }
        $nomesSol = [];
        foreach ([strval($sol["nome_arquivo_original"] ?? ""), $caminhoSol] as $origemSol) {
            $norm = gam_fonte_doc_normalizar_arquivo($origemSol);
            if ($norm !== "") {
                $nomesSol[$norm] = true;
            }
        }
        foreach ($nomesDf as $norm => $_) {
            if (isset($nomesSol[$norm])) {
                return true;
            }
        }
        return false;
    }
}

if (!function_exists('gam_fonte_doc_assinante_concluido')) {
    /**
     * Assinatura concluída para um signatário específico até o fim da
     * competência: assinou (com data até o corte) ou foi dispensado.
     */
    function gam_fonte_doc_assinante_concluido(array $assinante, string $fim): bool
    {
        $status = strtolower(trim(strval($assinante["status"] ?? "")));
        if ($status === "dispensado") {
            return true;
        }
        if ($status !== "assinado") {
            return false;
        }
        $dataAssinatura = trim(strval($assinante["data_assinatura"] ?? ""));
        return $dataAssinatura !== "" && $dataAssinatura <= $fim;
    }
}

if (!function_exists('gam_fonte_doc_solicitacao_concluida')) {
    /**
     * Documento concluído quando TODOS os signatários já assinaram (ou foram
     * dispensados) até o fim da competência. Usado apenas quando o funcionário
     * está vinculado como dono/documento, sem ser signatário: para quem é
     * signatário, a avaliação é feita pela própria assinatura.
     */
    function gam_fonte_doc_solicitacao_concluida(array $sol, string $fim): bool
    {
        $assinantes = $sol["assinantes"] ?? [];
        if (!empty($assinantes)) {
            foreach ($assinantes as $assinante) {
                if (!gam_fonte_doc_assinante_concluido($assinante, $fim)) {
                    return false;
                }
            }
            return true;
        }

        // Fallback para solicitações antigas sem linha em `assinantes`.
        $statusSol = strtolower(trim(strval($sol["status"] ?? "")));
        $statusFinal = strtolower(trim(strval($sol["status_final"] ?? "")));
        $concluidos = ["assinado", "finalizado", "concluido", "concluído", "dispensado"];
        if (!in_array($statusSol, $concluidos, true) && !in_array($statusFinal, $concluidos, true)) {
            return false;
        }
        $dataSol = trim(strval($sol["data_assinatura"] ?? ""));
        if ($dataSol !== "" && $dataSol > $fim) {
            return false;
        }
        return true;
    }
}

if (!function_exists('gam_fonte_doc_carregar_solicitacoes')) {
    /**
     * Carrega as solicitações de assinatura até o fim da competência com todos
     * os seus signatários e o status de conclusão de cada documento.
     * O cache evita repetir a consulta para cada colaborador da apuração.
     */
    function gam_fonte_doc_carregar_solicitacoes(string $fim): array
    {
        static $cache = [];
        if (isset($cache[$fim])) {
            return $cache[$fim];
        }

        $solicitacoes = [];
        $rs = query(
            "SELECT s.id AS solic_id, s.enti_nb_id AS solic_enti,
                    s.status AS solic_status, s.status_final,
                    s.caminho_arquivo, s.nome_arquivo_original, s.tipo_documento_id,
                    s.data_assinatura AS solic_data_assinatura, s.email AS solic_email,
                    a.id AS ass_id, a.enti_nb_id AS ass_enti, a.nome AS ass_nome,
                    a.email AS ass_email, a.cpf AS ass_cpf, a.funcao AS ass_funcao,
                    a.ordem AS ass_ordem, a.status AS ass_status,
                    a.data_assinatura AS ass_data_assinatura
               FROM solicitacoes_assinatura s
               LEFT JOIN assinantes a ON a.id_solicitacao = s.id
              WHERE s.data_solicitacao IS NOT NULL
                AND s.data_solicitacao <= ?
              ORDER BY s.id, a.ordem, a.id",
            "s",
            [$fim]
        );

        if ($rs) {
            while ($row = mysqli_fetch_assoc($rs)) {
                $sid = intval($row["solic_id"] ?? 0);
                if ($sid <= 0) {
                    continue;
                }
                if (!isset($solicitacoes[$sid])) {
                    $solicitacoes[$sid] = [
                        "id" => $sid,
                        "enti_nb_id" => intval($row["solic_enti"] ?? 0),
                        "status" => strval($row["solic_status"] ?? ""),
                        "status_final" => strval($row["status_final"] ?? ""),
                        "data_assinatura" => strval($row["solic_data_assinatura"] ?? ""),
                        "caminho_arquivo" => strval($row["caminho_arquivo"] ?? ""),
                        "nome_arquivo_original" => strval($row["nome_arquivo_original"] ?? ""),
                        "tipo_documento_id" => intval($row["tipo_documento_id"] ?? 0),
                        "email" => strval($row["solic_email"] ?? ""),
                        "assinantes" => [],
                    ];
                }
                $aid = intval($row["ass_id"] ?? 0);
                if ($aid > 0) {
                    $solicitacoes[$sid]["assinantes"][] = [
                        "id" => $aid,
                        "enti_nb_id" => intval($row["ass_enti"] ?? 0),
                        "cpf" => strval($row["ass_cpf"] ?? ""),
                        "email" => strval($row["ass_email"] ?? ""),
                        "status" => strval($row["ass_status"] ?? ""),
                        "data_assinatura" => strval($row["ass_data_assinatura"] ?? ""),
                    ];
                }
            }
        }

        foreach ($solicitacoes as $sid => $sol) {
            $cancelada = strtolower(trim(strval($sol["status"] ?? ""))) === "cancelada";
            $solicitacoes[$sid]["cancelada"] = $cancelada;
            $solicitacoes[$sid]["concluida"] = gam_fonte_doc_solicitacao_concluida($sol, $fim);
        }
        $cache[$fim] = $solicitacoes;
        return $solicitacoes;
    }
}

if (!function_exists('gam_fonte_doc_email_unico')) {
    /**
     * Alguns cadastros compartilham o mesmo e-mail (ex.: e-mail da empresa).
     * O e-mail só é usado como vínculo alternativo quando identifica uma única
     * entidade; caso contrário, prevalecem `enti_nb_id` e CPF.
     */
    function gam_fonte_doc_email_unico(string $email): bool
    {
        static $cache = null;
        $email = strtolower(trim($email));
        if ($email === "") {
            return false;
        }
        if ($cache === null) {
            $cache = [];
            $rs = query(
                "SELECT LOWER(TRIM(COALESCE(enti_tx_email, ''))) AS email, COUNT(*) AS total
                   FROM entidade
                  WHERE TRIM(COALESCE(enti_tx_email, '')) <> ''
                  GROUP BY LOWER(TRIM(COALESCE(enti_tx_email, '')))"
            );
            while ($rs && ($row = mysqli_fetch_assoc($rs))) {
                $cache[strval($row["email"] ?? "")] = intval($row["total"] ?? 0);
            }
        }
        return intval($cache[$email] ?? 0) === 1;
    }
}

if (!function_exists('gam_fonte_documentos_nao_assinados')) {
    /**
     * Conta documentos vinculados ao colaborador no módulo de assinatura que
     * não estavam com assinatura concluída até o fechamento da competência.
     *
     * Vínculos considerados:
     * - signatário da solicitação (`assinantes.enti_nb_id`, com fallback de CPF
     *   e e-mail único quando o signatário não tem entidade vinculada);
     * - dono da solicitação (`solicitacoes_assinatura.enti_nb_id`);
     * - documento salvo na pasta do funcionário (`documento_funcionario`) que
     *   corresponda ao arquivo da solicitação.
     *
     * Regras:
     * - para quem é signatário, vale a própria assinatura: se o colaborador já
     *   assinou (ou foi dispensado) até o corte, o documento está OK para ele,
     *   mesmo que outro signatário ainda esteja pendente;
     * - quando o colaborador está vinculado apenas como dono/documento (sem ser
     *   signatário), o documento só fica OK quando todos os signatários
     *   concluíram até o corte;
     * - documento do funcionário com tipo que exige assinatura
     *   (`tipos_documentos.tipo_tx_assinatura='sim'`) e ainda pendente também
     *   conta, mesmo quando não há solicitação registrada;
     * - documentos sem exigência de assinatura (CNH, atestado etc.) e
     *   solicitações canceladas não entram.
     */
    function gam_fonte_documentos_nao_assinados(int $entidadeId, string $competencia, int $empresaId = 0, array $filtro = []): array
    {
        $entidade = null;
        $rsEntidade = query(
            "SELECT enti_nb_id, enti_tx_cpf, enti_tx_email, enti_nb_empresa FROM entidade WHERE enti_nb_id = ? LIMIT 1",
            "i",
            [$entidadeId]
        );
        if ($rsEntidade) {
            $entidade = mysqli_fetch_assoc($rsEntidade);
        }

        $empresaPeriodo = $empresaId > 0 ? $empresaId : intval($entidade["enti_nb_empresa"] ?? 0);
        $intervalo = gam_fonte_intervalo($competencia, $empresaPeriodo);
        $fim = $intervalo["fim"];
        $fimData = substr($fim, 0, 10);

        $cpfEntidade = gam_fonte_doc_normalizar_cpf(strval($entidade["enti_tx_cpf"] ?? ""));
        $emailEntidade = strtolower(trim(strval($entidade["enti_tx_email"] ?? "")));
        $emailEntidadeUnico = $emailEntidade !== "" && gam_fonte_doc_email_unico($emailEntidade);

        $dfRows = [];
        $rsDf = query(
            "SELECT df.docu_nb_id, df.docu_tx_tipo, df.docu_tx_caminho, df.docu_tx_nome,
                    df.docu_tx_dataCadastro, df.docu_tx_assinado,
                    LOWER(TRIM(COALESCE(t.tipo_tx_assinatura, 'nao'))) AS exige_assinatura
               FROM documento_funcionario df
               LEFT JOIN tipos_documentos t ON t.tipo_nb_id = df.docu_tx_tipo
              WHERE df.docu_nb_entidade = ?
              ORDER BY df.docu_nb_id",
            "i",
            [$entidadeId]
        );
        if ($rsDf) {
            while ($row = mysqli_fetch_assoc($rsDf)) {
                $dfRows[] = $row;
            }
        }

        $solicitacoes = gam_fonte_doc_carregar_solicitacoes($fim);
        $solicitacoesVinculadas = [];
        $solicitacoesPendentes = [];
        $dfVinculados = [];

        foreach ($solicitacoes as $sol) {
            $donoOuSolicitante = intval($sol["enti_nb_id"] ?? 0) === $entidadeId;
            $assinanteVinculado = false;
            $assinaturaColaboradorOk = true;

            foreach (($sol["assinantes"] ?? []) as $assinante) {
                $assEnti = intval($assinante["enti_nb_id"] ?? 0);
                $correspondeColaborador = ($assEnti === $entidadeId);
                if (!$correspondeColaborador && $assEnti <= 0) {
                    $assCpf = gam_fonte_doc_normalizar_cpf(strval($assinante["cpf"] ?? ""));
                    if ($cpfEntidade !== "" && $assCpf !== "" && $assCpf === $cpfEntidade) {
                        $correspondeColaborador = true;
                    }
                    $assEmail = strtolower(trim(strval($assinante["email"] ?? "")));
                    $cpfConflita = $cpfEntidade !== "" && $assCpf !== "" && $cpfEntidade !== $assCpf;
                    if (!$correspondeColaborador && !$cpfConflita && $emailEntidadeUnico && $assEmail === $emailEntidade) {
                        $correspondeColaborador = true;
                    }
                }
                if ($correspondeColaborador) {
                    $assinanteVinculado = true;
                    // Vale a assinatura do próprio colaborador; pendências de
                    // outros signatários não o penalizam.
                    if (!gam_fonte_doc_assinante_concluido($assinante, $fim)) {
                        $assinaturaColaboradorOk = false;
                    }
                }
            }

            $vinculada = $donoOuSolicitante || $assinanteVinculado;

            foreach ($dfRows as $df) {
                if (gam_fonte_doc_df_caminho_exato($df, $sol)) {
                    $vinculada = true;
                    $dfVinculados[intval($df["docu_nb_id"] ?? 0)] = true;
                }
            }
            if ($vinculada) {
                foreach ($dfRows as $df) {
                    if (gam_fonte_doc_df_corresponde($df, $sol)) {
                        $dfVinculados[intval($df["docu_nb_id"] ?? 0)] = true;
                    }
                }
            }

            if ($vinculada) {
                $sid = intval($sol["id"] ?? 0);
                $solicitacoesVinculadas[$sid] = true;
                $pendenteParaColaborador = $assinanteVinculado
                    ? !$assinaturaColaboradorOk
                    : empty($sol["concluida"]);
                if (empty($sol["cancelada"]) && $pendenteParaColaborador) {
                    $solicitacoesPendentes[$sid] = true;
                }
            }
        }

        $dfPendentes = [];
        foreach ($dfRows as $df) {
            $dfId = intval($df["docu_nb_id"] ?? 0);
            if ($dfId <= 0) {
                continue;
            }
            $assinado = strtolower(trim(strval($df["docu_tx_assinado"] ?? "nao"))) === "sim";
            if ($assinado) {
                continue;
            }
            $exigeAssinatura = strtolower(trim(strval($df["exige_assinatura"] ?? "nao"))) === "sim";
            if (!$exigeAssinatura) {
                continue;
            }
            $dataCadastro = trim(strval($df["docu_tx_dataCadastro"] ?? ""));
            if ($dataCadastro !== "" && substr($dataCadastro, 0, 10) > $fimData) {
                continue;
            }
            if (isset($dfVinculados[$dfId])) {
                continue;
            }
            $nomeNorm = gam_fonte_doc_normalizar_arquivo(strval($df["docu_tx_caminho"] ?? ""));
            if ($nomeNorm === "") {
                $nomeNorm = gam_fonte_doc_normalizar_arquivo(strval($df["docu_tx_nome"] ?? ""));
            }
            if ($nomeNorm === "") {
                $nomeNorm = "doc_" . $dfId;
            }
            $chaveDf = $nomeNorm . "|" . intval($df["docu_tx_tipo"] ?? 0);
            if (!isset($dfPendentes[$chaveDf])) {
                $dfPendentes[$chaveDf] = $dfId;
            }
        }

        $total = count($solicitacoesPendentes) + count($dfPendentes);
        return [
            "valor" => $total,
            "status" => "ok",
            "detalhe" => "Documentos vinculados ao colaborador no módulo de assinatura com assinatura pendente até o fim da competência.",
            "evidencia" => [
                "solicitacoes_vinculadas" => array_keys($solicitacoesVinculadas),
                "solicitacoes_pendentes" => array_keys($solicitacoesPendentes),
                "documentos_pendentes" => array_values($dfPendentes),
                "via_assinantes" => count($solicitacoesPendentes),
                "via_documento" => count($dfPendentes),
                "total" => $total,
                "corte" => $fim,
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
