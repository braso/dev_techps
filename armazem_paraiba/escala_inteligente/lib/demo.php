<?php
/**
 * Demonstração pública da Escala Inteligente.
 *
 * Este arquivo NÃO usa dados reais de empresas/funcionários. O cálculo é feito
 * em memória com dados informados no formulário e o único dado persistido é o
 * lead do visitante que pede o PDF.
 */

if (!function_exists('esci_demo_db')) {
    function esci_demo_db()
    {
        static $conn = false;
        if ($conn !== false) {
            return $conn;
        }

        $host = $_ENV["DB_HOST"] ?? getenv("DB_HOST");
        $user = $_ENV["DB_USER"] ?? getenv("DB_USER");
        $pass = $_ENV["DB_PASSWORD"] ?? getenv("DB_PASSWORD");
        $name = $_ENV["DB_NAME"] ?? getenv("DB_NAME");

        try {
            $conn = @mysqli_connect($host, $user, $pass, $name);
        } catch (Throwable $e) {
            return null;
        }
        if (!$conn) {
            return null;
        }
        @mysqli_set_charset($conn, "utf8mb4");
        return $conn;
    }
}

if (!function_exists('esci_demo_ensure_lead_table')) {
    function esci_demo_ensure_lead_table($conn): bool
    {
        if (!$conn) {
            return false;
        }
        $sql = "CREATE TABLE IF NOT EXISTS esci_demo_lead (
                    esci_nb_id INT AUTO_INCREMENT PRIMARY KEY,
                    esci_tx_token CHAR(64) NOT NULL,
                    esci_tx_nome VARCHAR(160) NOT NULL,
                    esci_tx_empresa VARCHAR(160) NOT NULL,
                    esci_tx_email VARCHAR(190) NOT NULL,
                    esci_tx_telefone VARCHAR(40) NOT NULL,
                    esci_tx_consentimento TINYINT(1) NOT NULL DEFAULT 0,
                    esci_tx_ip VARCHAR(45) NULL,
                    esci_tx_userAgent VARCHAR(255) NULL,
                    esci_tx_cenario LONGTEXT NOT NULL,
                    esci_tx_origem VARCHAR(40) NOT NULL DEFAULT 'demo_publico',
                    esci_tx_status VARCHAR(20) NOT NULL DEFAULT 'novo',
                    esci_tx_dataCadastro DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    UNIQUE KEY uk_esci_demo_token (esci_tx_token),
                    KEY idx_esci_demo_email (esci_tx_email)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci";
        try {
            return (bool) @mysqli_query($conn, $sql);
        } catch (Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('esci_demo_funcoes_disponiveis')) {
    function esci_demo_funcoes_disponiveis(): array
    {
        return [
            "Atendente" => ["tipo" => "caixa", "custo" => 15.00],
            "Caixa" => ["tipo" => "caixa", "custo" => 15.00],
            "Vendedor" => ["tipo" => "outro", "custo" => 16.00],
            "Estoquista / Reposição" => ["tipo" => "loja", "custo" => 15.00],
            "Gerente / Supervisor" => ["tipo" => "gerente", "custo" => 22.00],
            "Cozinha / Produção" => ["tipo" => "outro", "custo" => 16.00],
            "Auxiliar de Limpeza" => ["tipo" => "outro", "custo" => 14.00],
            "Frentista" => ["tipo" => "frentista", "custo" => 16.00],
            "Lavagem / Troca de óleo" => ["tipo" => "lavagem", "custo" => 16.00],
        ];
    }
}

if (!function_exists('esci_demo_defaults')) {
    function esci_demo_defaults(): array
    {
        return [
            "nome_negocio" => "Meu negócio",
            "dias" => "todos",
            "horario" => "16h",
            "abre" => "06:00",
            "fecha" => "22:00",
            "funcoes" => [
                ["nome" => "Atendente", "pessoas" => 1, "intervalo" => 60],
                ["nome" => "Caixa", "pessoas" => 1, "intervalo" => 60],
            ],
        ];
    }
}

if (!function_exists('esci_demo_texto')) {
    function esci_demo_texto($valor, int $max): string
    {
        $texto = trim(strval($valor ?? ""));
        if (function_exists("mb_substr")) {
            $texto = mb_substr($texto, 0, $max, "UTF-8");
        } else {
            $texto = substr($texto, 0, $max);
        }
        return $texto;
    }
}

if (!function_exists('esci_demo_normalizar')) {
    function esci_demo_normalizar(array $post): array
    {
        $dados = esci_demo_defaults();
        $dados["nome_negocio"] = esci_demo_texto($post["nome_negocio"] ?? $dados["nome_negocio"], 80);
        if ($dados["nome_negocio"] === "") {
            $dados["nome_negocio"] = "Meu negócio";
        }

        $diasPermitidos = ["todos", "seg_sab", "seg_sex"];
        if (!in_array(strval($post["dias"] ?? ""), $diasPermitidos, true)) {
            $dados["dias"] = "todos";
        } else {
            $dados["dias"] = strval($post["dias"]);
        }

        $horariosPermitidos = ["24h", "16h", "12h", "custom"];
        if (!in_array(strval($post["horario"] ?? ""), $horariosPermitidos, true)) {
            $dados["horario"] = "16h";
        } else {
            $dados["horario"] = strval($post["horario"]);
        }

        if ($dados["horario"] === "24h") {
            $dados["abre"] = "00:00";
            $dados["fecha"] = "24:00";
        } elseif ($dados["horario"] === "16h") {
            $dados["abre"] = "06:00";
            $dados["fecha"] = "22:00";
        } elseif ($dados["horario"] === "12h") {
            $dados["abre"] = "08:00";
            $dados["fecha"] = "20:00";
        } else {
            $dados["abre"] = trim(strval($post["abre"] ?? "08:00"));
            $dados["fecha"] = trim(strval($post["fecha"] ?? "18:00"));
        }

        $disponiveis = esci_demo_funcoes_disponiveis();
        $dados["funcoes"] = [];
        for ($i = 0; $i < 2; $i++) {
            $nome = trim(strval($post["funcoes"][$i]["nome"] ?? ""));
            if (!isset($disponiveis[$nome])) {
                $nome = $i === 0 ? "Atendente" : "Caixa";
            }
            $pessoas = intval($post["funcoes"][$i]["pessoas"] ?? 1);
            $intervalo = intval($post["funcoes"][$i]["intervalo"] ?? 60);
            $dados["funcoes"][] = [
                "nome" => $nome,
                "pessoas" => max(1, min(20, $pessoas)),
                "intervalo" => max(15, min(240, $intervalo)),
            ];
        }

        return $dados;
    }
}

if (!function_exists('esci_demo_validar')) {
    function esci_demo_validar(array $dados): array
    {
        $erros = [];
        $disponiveis = esci_demo_funcoes_disponiveis();

        if ($dados["nome_negocio"] === "") {
            $erros[] = "Informe um nome para o negócio.";
        }

        if (count($dados["funcoes"]) !== 2) {
            $erros[] = "Escolha exatamente 2 funções.";
        } else {
            $nomes = [];
            foreach ($dados["funcoes"] as $funcao) {
                if (!isset($disponiveis[$funcao["nome"]])) {
                    $erros[] = "Função inválida.";
                }
                if (in_array($funcao["nome"], $nomes, true)) {
                    $erros[] = "Escolha duas funções diferentes.";
                }
                $nomes[] = $funcao["nome"];
                if ($funcao["pessoas"] < 1 || $funcao["pessoas"] > 20) {
                    $erros[] = "A quantidade de pessoas deve ficar entre 1 e 20.";
                }
                if ($funcao["intervalo"] < 15 || $funcao["intervalo"] > 240) {
                    $erros[] = "O intervalo deve ficar entre 15 e 240 minutos.";
                }
            }
        }

        if ($dados["horario"] === "custom") {
            $abre = esci_time_to_min($dados["abre"], -1);
            $fecha = esci_time_to_min($dados["fecha"], -1);
            if ($abre < 0 || $fecha < 0 || $fecha <= $abre) {
                $erros[] = "No horário personalizado, o fechamento precisa ser maior que a abertura.";
            }
        }

        return array_values(array_unique($erros));
    }
}

if (!function_exists('esci_demo_cenario')) {
    function esci_demo_cenario(array $dados): array
    {
        // Premissa ilustrativa: base 42h com acordo para 8h24. Não representa
        // uma CCT real; serve para mostrar o 5x2 em 8h24 na demonstração.
        return [
            "esci_nb_id" => 0,
            "esci_nb_empresa" => 0,
            "esci_tx_nome" => $dados["nome_negocio"],
            "esci_dt_inicio" => "2027-06-01",
            "esci_dt_fim" => "2027-06-30",
            "esci_tx_status" => "demo",
            "esci_nb_jornada" => 42.00,
            "esci_tx_baseJornada" => "42",
            "esci_nb_absenteismo" => 0.00,
            "esci_tx_possuiCct" => 1,
            "esci_tx_cctResumo" => "Premissa ilustrativa da demonstração",
            "esci_tx_base8h24" => "cct",
            "esci_tx_escalaMinima" => 0,
            "esci_tx_observacoes" => "Demonstração pública",
        ];
    }
}

if (!function_exists('esci_demo_operacao')) {
    function esci_demo_operacao(array $dados): array
    {
        $diasAbertos = [];
        if ($dados["dias"] === "todos") {
            $diasAbertos = [0, 1, 2, 3, 4, 5, 6];
        } elseif ($dados["dias"] === "seg_sab") {
            $diasAbertos = [1, 2, 3, 4, 5, 6];
        } else {
            $diasAbertos = [1, 2, 3, 4, 5];
        }

        $abre = esci_time_to_min($dados["abre"], 480);
        $fecha = esci_time_to_min($dados["fecha"], 1080);
        $is24 = $dados["horario"] === "24h";
        if ($is24) {
            $abre = 0;
            $fecha = 1440;
        }

        $operacao = [];
        for ($dia = 0; $dia < 7; $dia++) {
            $aberto = in_array($dia, $diasAbertos, true) ? 1 : 0;
            $operacao[$dia] = [
                "aberto" => $aberto,
                "24h" => $aberto && $is24 ? 1 : 0,
                "abre" => $aberto ? $abre : 0,
                "fecha" => $aberto ? $fecha : 0,
            ];
        }
        return $operacao;
    }
}

if (!function_exists('esci_demo_funcoes')) {
    function esci_demo_funcoes(array $dados, string $regime): array
    {
        $disponiveis = esci_demo_funcoes_disponiveis();
        $funcoes = [];
        foreach ($dados["funcoes"] as $indice => $funcao) {
            $meta = $disponiveis[$funcao["nome"]] ?? ["custo" => 16.00];
            $funcoes[] = [
                "esci_nb_id" => $indice + 1,
                "esci_nb_cenario" => 0,
                "esci_tx_nome" => $funcao["nome"],
                "esci_tx_tipo" => esci_classe_funcao($funcao["nome"], ""),
                "esci_tx_cargo" => "",
                "esci_nb_minimo" => 1,
                "esci_nb_postos" => 0,
                "esci_nb_pessoas" => floatval($funcao["pessoas"]),
                "esci_nb_intervaloMin" => floatval($funcao["intervalo"]),
                "esci_nb_tempoMedio" => 5,
                "esci_nb_ocupacao" => 80,
                "esci_nb_custoHora" => floatval($meta["custo"] ?? 16.00),
                "esci_nb_encargos" => 70,
                "esci_nb_adicNoturno" => 20,
                "esci_nb_adicDomFeriado" => 100,
                "esci_tx_permite5x2" => $regime === "5x2" ? 1 : 0,
                "esci_tx_permite12x36" => $regime === "12x36" ? 1 : 0,
                "esci_tx_permite6x1" => 0,
                "esci_nb_ordem" => $indice,
                "esci_tx_ativo" => 1,
            ];
        }
        return $funcoes;
    }
}

if (!function_exists('esci_demo_calcular_proposta')) {
    /**
     * Cálculo puro, sem persistência. Espelha a parte de cálculo da proposta
     * interna, mas recebe todos os dados por parâmetro.
     */
    function esci_demo_calcular_proposta(array $cenario, array $funcoes, array $operacao, array $faixas = []): array
    {
        $demanda = esci_calcular_demanda($cenario, $funcoes, $operacao, $faixas);
        $selecionados = [];
        $coberturaPorFuncao = [];
        $funcoesPorId = [];

        foreach ($funcoes as $funcao) {
            $fid = intval($funcao["esci_nb_id"]);
            $funcoesPorId[$fid] = $funcao;
            $req = $demanda["por_funcao"][$fid] ?? array_fill(0, ESCI_TOTAL_BUCKETS, 0.0);
            $exato = $demanda["exato"][$fid] ?? array_fill(0, ESCI_TOTAL_BUCKETS, 0);
            $janelas = esci_janela_operacao_funcao($operacao, $funcao);
            $candidatos = esci_gerar_candidatos($cenario, $funcao, $operacao, $req);
            $selecionadosFuncao = esci_melhor_selecao($req, $candidatos, $exato, $janelas);
            foreach ($selecionadosFuncao as &$cand) {
                $custo = esci_custo_candidato($cenario, $funcao, $cand);
                $cand["custo_semana"] = $custo["semana"];
                $cand["custo_mes"] = $custo["mes"];
                $cand["horas_semana"] = $custo["horas_semana"];
                $cand["horas_presenca"] = $custo["horas_presenca"];
                $cand["horas_noturnas"] = $custo["horas_noturnas"];
                $cand["horas_domingo"] = $custo["horas_domingo"];
                $cand["funcao_id"] = $fid;
                $cand["funcao_nome"] = esci_funcao_label($funcao);
                $selecionados[] = $cand;
            }
            unset($cand);

            $cobertura = array_fill(0, ESCI_TOTAL_BUCKETS, 0.0);
            foreach ($selecionadosFuncao as $cand) {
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
        foreach ($funcoes as $funcao) {
            $fid = intval($funcao["esci_nb_id"]);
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
        $reserva = 0;
        $custoTotal = $custoBase;
        $jornada = max(1, floatval($cenario["esci_nb_jornada"] ?? 42));
        $fteNominal = $demanda["horas"] / $jornada;

        $metricas = [
            "horas" => $demanda["horas"],
            "horas_funcao" => $demanda["horas_funcao"],
            "headcount_base" => $headcountBase,
            "headcount_reserva" => $reserva,
            "headcount_total" => $headcountBase,
            "fte_nominal" => round($fteNominal, 2),
            "fte_ajustado" => round($fteNominal, 2),
            "custo_base" => round($custoBase, 2),
            "custo_reserva" => 0,
            "custo_total" => round($custoTotal, 2),
            "cobertura" => round($coberturaPct, 2),
            "deficit_horas" => round($deficitHoras, 2),
            "sobra_horas" => round($sobraHoras, 2),
        ];

        $validacoes = esci_validar_proposta($cenario, $funcoesPorId, $selecionados, $metricas, $demanda, $operacao);
        $validacoes = array_map(function ($v) {
            return [
                "codigo" => $v["codigo"] ?? "",
                "severidade" => $v["severidade"] ?? "info",
                "mensagem" => $v["mensagem"] ?? "",
                "entidade" => $v["entidade"] ?? "",
                "esci_tx_codigo" => $v["codigo"] ?? "",
                "esci_tx_severidade" => $v["severidade"] ?? "info",
                "esci_tx_mensagem" => $v["mensagem"] ?? "",
                "esci_tx_entidade" => $v["entidade"] ?? "",
            ];
        }, $validacoes);

        return [
            "metricas" => $metricas,
            "validacoes" => $validacoes,
            "selecionados" => $selecionados,
            "demanda" => $demanda,
            "funcoes" => $funcoesPorId,
        ];
    }
}

if (!function_exists('esci_demo_agrupar_turnos')) {
    function esci_demo_agrupar_turnos(array $selecionados): array
    {
        $grupos = [];
        foreach ($selecionados as $cand) {
            $chave = implode("|", [
                $cand["funcao_id"], $cand["regime"], $cand["inicio"], $cand["fim"],
                $cand["dias_str"], $cand["codigo"],
            ]);
            if (!isset($grupos[$chave])) {
                $grupos[$chave] = [
                    "esci_nb_funcao" => $cand["funcao_id"],
                    "esci_tx_funcao" => $cand["funcao_nome"],
                    "esci_tx_regime" => $cand["regime"],
                    "esci_tx_codigoPadrao" => $cand["codigo"],
                    "esci_nb_inicioMin" => $cand["inicio"],
                    "esci_nb_fimMin" => $cand["fim"],
                    "esci_tx_dias" => $cand["dias_str"],
                    "esci_nb_vagas" => 0,
                    "esci_nb_headcount" => 0,
                    "esci_nb_horasSemana" => 0,
                    "esci_nb_custoMes" => 0,
                    "esci_tx_detalhe" => json_encode([
                        "duracao" => $cand["duracao"],
                        "duracao_presenca" => $cand["duracao_presenca"] ?? $cand["duracao"],
                        "duracao_efetiva" => $cand["duracao_efetiva"] ?? $cand["duracao"],
                        "intervalo" => $cand["intervalo"],
                        "horas_empregado" => $cand["horas_empregado"],
                        "horas_presenca" => $cand["horas_presenca"] ?? null,
                        "horas_noturnas" => $cand["horas_noturnas"],
                        "horas_domingo" => $cand["horas_domingo"],
                    ], JSON_UNESCAPED_UNICODE),
                ];
            }
            $grupos[$chave]["esci_nb_vagas"]++;
            $grupos[$chave]["esci_nb_headcount"] += intval($cand["headcount"]);
            $grupos[$chave]["esci_nb_horasSemana"] += floatval($cand["horas_semana"]);
            $grupos[$chave]["esci_nb_custoMes"] += floatval($cand["custo_mes"]);
        }
        return array_values($grupos);
    }
}

if (!function_exists('esci_demo_calcular_tudo')) {
    function esci_demo_calcular_tudo(array $dados): array
    {
        $cenario = esci_demo_cenario($dados);
        $operacao = esci_demo_operacao($dados);
        $resultados = [];
        foreach (["5x2", "12x36"] as $regime) {
            $funcoes = esci_demo_funcoes($dados, $regime);
            $calculo = esci_demo_calcular_proposta($cenario, $funcoes, $operacao, []);
            $resultados[$regime] = [
                "regime" => $regime,
                "funcoes" => $funcoes,
                "turnos" => esci_demo_agrupar_turnos($calculo["selecionados"]),
                "metricas" => $calculo["metricas"],
                "validacoes" => $calculo["validacoes"],
                "selecionados" => $calculo["selecionados"],
            ];
        }
        return [
            "dados" => $dados,
            "cenario" => $cenario,
            "operacao" => $operacao,
            "resultados" => $resultados,
        ];
    }
}

if (!function_exists('esci_demo_lead_validar')) {
    function esci_demo_lead_validar(array $post): array
    {
        $erros = [];
        $nome = trim(strval($post["lead_nome"] ?? ""));
        $empresa = trim(strval($post["lead_empresa"] ?? ""));
        $email = trim(strval($post["lead_email"] ?? ""));
        $telefone = trim(strval($post["lead_telefone"] ?? ""));
        $consentimento = !empty($post["lead_consentimento"]);

        if (strlen($nome) < 2 || strlen($nome) > 160) {
            $erros[] = "Informe seu nome.";
        }
        if (strlen($empresa) < 2 || strlen($empresa) > 160) {
            $erros[] = "Informe o nome da empresa.";
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
            $erros[] = "Informe um e-mail válido.";
        }
        $digitos = preg_replace('/\D+/', '', $telefone);
        if (strlen($digitos) < 8 || strlen($digitos) > 20) {
            $erros[] = "Informe um telefone válido.";
        }
        if (!$consentimento) {
            $erros[] = "É necessário autorizar o contato para liberar o PDF.";
        }
        if (trim(strval($post["site"] ?? "")) !== "") {
            $erros[] = "Não foi possível validar o cadastro.";
        }

        return array_values(array_unique($erros));
    }
}

if (!function_exists('esci_demo_lead_salvar')) {
    function esci_demo_lead_salvar($conn, array $dados, array $post): array
    {
        if (!$conn) {
            return ["ok" => false, "erro" => "Cadastro temporariamente indisponível."];
        }
        if (!esci_demo_ensure_lead_table($conn)) {
            return ["ok" => false, "erro" => "Cadastro temporariamente indisponível."];
        }

        $token = bin2hex(random_bytes(32));
        $nome = trim(strval($post["lead_nome"] ?? ""));
        $empresa = trim(strval($post["lead_empresa"] ?? ""));
        $email = trim(strval($post["lead_email"] ?? ""));
        $telefone = trim(strval($post["lead_telefone"] ?? ""));
        $ip = substr(strval($_SERVER["REMOTE_ADDR"] ?? ""), 0, 45);
        $ua = substr(strval($_SERVER["HTTP_USER_AGENT"] ?? ""), 0, 255);
        $cenarioJson = json_encode($dados, JSON_UNESCAPED_UNICODE);

        $sql = "INSERT INTO esci_demo_lead
                    (esci_tx_token, esci_tx_nome, esci_tx_empresa, esci_tx_email, esci_tx_telefone,
                     esci_tx_consentimento, esci_tx_ip, esci_tx_userAgent, esci_tx_cenario, esci_tx_origem, esci_tx_status)
                VALUES (?,?,?,?,?,?,?,?,?, 'demo_publico', 'novo')";
        try {
            $stmt = @mysqli_prepare($conn, $sql);
            if (!$stmt) {
                return ["ok" => false, "erro" => "Não foi possível salvar o cadastro."];
            }
            $consentimento = 1;
            mysqli_stmt_bind_param(
                $stmt,
                "sssssisss",
                $token,
                $nome,
                $empresa,
                $email,
                $telefone,
                $consentimento,
                $ip,
                $ua,
                $cenarioJson
            );
            if (!@mysqli_stmt_execute($stmt)) {
                return ["ok" => false, "erro" => "Não foi possível salvar o cadastro."];
            }
            mysqli_stmt_close($stmt);
        } catch (Throwable $e) {
            return ["ok" => false, "erro" => "Não foi possível salvar o cadastro."];
        }

        return ["ok" => true, "token" => $token];
    }
}

if (!function_exists('esci_demo_lead_por_token')) {
    function esci_demo_lead_por_token($conn, string $token): ?array
    {
        if (!$conn || !preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }
        esci_demo_ensure_lead_table($conn);
        try {
            $stmt = @mysqli_prepare($conn, "SELECT * FROM esci_demo_lead WHERE esci_tx_token = ? LIMIT 1");
            if (!$stmt) {
                return null;
            }
            mysqli_stmt_bind_param($stmt, "s", $token);
            mysqli_stmt_execute($stmt);
            $result = mysqli_stmt_get_result($stmt);
            $row = $result ? mysqli_fetch_assoc($result) : null;
            mysqli_stmt_close($stmt);
            return $row ?: null;
        } catch (Throwable $e) {
            return null;
        }
    }
}
