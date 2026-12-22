<?php
/**
 * Estrutura e dados iniciais do módulo Escala Inteligente.
 *
 * O módulo é independente das tabelas de escala/ponto existentes: ele lê a
 * empresa e serve de laboratório de dimensionamento. Nada aqui altera
 * `parametro`, `escala`, `escala_dia` ou a folha.
 */

if (!function_exists('esci_ensure_schema')) {
    function esci_ensure_schema(): void
    {
        global $conn;

        $tabelas = [
            "CREATE TABLE IF NOT EXISTS esci_cenario (
                esci_nb_id INT AUTO_INCREMENT PRIMARY KEY,
                esci_nb_empresa INT NOT NULL,
                esci_tx_nome VARCHAR(160) NOT NULL,
                esci_dt_inicio DATE NOT NULL,
                esci_dt_fim DATE NOT NULL,
                esci_tx_status VARCHAR(20) NOT NULL DEFAULT 'rascunho',
                esci_nb_jornada DECIMAL(5,2) NOT NULL DEFAULT 42.00,
                esci_tx_baseJornada VARCHAR(10) NOT NULL DEFAULT 'auto',
                esci_nb_absenteismo DECIMAL(5,2) NOT NULL DEFAULT 10.00,
                esci_tx_possuiCct TINYINT(1) NOT NULL DEFAULT 0,
                esci_tx_cctResumo VARCHAR(255) NULL,
                esci_tx_base8h24 VARCHAR(20) NOT NULL DEFAULT 'nenhuma',
                esci_tx_escalaMinima TINYINT(1) NOT NULL DEFAULT 1,
                esci_tx_integrarCadastro TINYINT(1) NOT NULL DEFAULT 0,
                esci_tx_gerarCadastro TINYINT(1) NOT NULL DEFAULT 0,
                esci_tx_observacoes TEXT NULL,
                esci_nb_userCadastro INT NULL,
                esci_tx_dataCadastro DATETIME NULL,
                esci_tx_dataAtualiza DATETIME NULL,
                KEY idx_esci_cenario_empresa (esci_nb_empresa)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

            "CREATE TABLE IF NOT EXISTS esci_operacao_dia (
                esci_nb_id INT AUTO_INCREMENT PRIMARY KEY,
                esci_nb_cenario INT NOT NULL,
                esci_nb_dia TINYINT NOT NULL,
                esci_tx_aberto TINYINT(1) NOT NULL DEFAULT 1,
                esci_nb_abreMin SMALLINT NOT NULL DEFAULT 0,
                esci_nb_fechaMin SMALLINT NOT NULL DEFAULT 1440,
                esci_tx_24h TINYINT(1) NOT NULL DEFAULT 1,
                UNIQUE KEY uk_esci_operacao (esci_nb_cenario, esci_nb_dia)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

            "CREATE TABLE IF NOT EXISTS esci_funcao (
                esci_nb_id INT AUTO_INCREMENT PRIMARY KEY,
                esci_nb_cenario INT NOT NULL,
                esci_tx_nome VARCHAR(120) NOT NULL,
                esci_tx_tipo VARCHAR(40) NOT NULL DEFAULT 'outro',
                esci_tx_cargo VARCHAR(160) NULL,
                esci_nb_minimo DECIMAL(6,2) NOT NULL DEFAULT 1.00,
                esci_nb_postos INT NOT NULL DEFAULT 0,
                esci_nb_pessoas DECIMAL(6,2) NOT NULL DEFAULT 0.00,
                esci_tx_horarioProprio TINYINT(1) NOT NULL DEFAULT 0,
                esci_nb_abreMin SMALLINT NOT NULL DEFAULT 0,
                esci_nb_fechaMin SMALLINT NOT NULL DEFAULT 1440,
                esci_tx_diasProprios VARCHAR(20) NOT NULL DEFAULT '0,1,2,3,4,5,6',
                esci_nb_intervaloMin DECIMAL(5,2) NOT NULL DEFAULT 60.00,
                esci_nb_tempoMedio DECIMAL(6,2) NOT NULL DEFAULT 5.00,
                esci_nb_ocupacao DECIMAL(5,2) NOT NULL DEFAULT 80.00,
                esci_nb_custoHora DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                esci_nb_encargos DECIMAL(5,2) NOT NULL DEFAULT 0.00,
                esci_nb_adicNoturno DECIMAL(5,2) NOT NULL DEFAULT 0.00,
                esci_nb_adicDomFeriado DECIMAL(5,2) NOT NULL DEFAULT 0.00,
                esci_tx_permite5x2 TINYINT(1) NOT NULL DEFAULT 1,
                esci_tx_permite12x36 TINYINT(1) NOT NULL DEFAULT 1,
                esci_tx_permite6x1 TINYINT(1) NOT NULL DEFAULT 0,
                esci_nb_ordem INT NOT NULL DEFAULT 0,
                esci_tx_ativo TINYINT(1) NOT NULL DEFAULT 1,
                KEY idx_esci_funcao_cenario (esci_nb_cenario)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

            "CREATE TABLE IF NOT EXISTS esci_demanda_faixa (
                esci_nb_id INT AUTO_INCREMENT PRIMARY KEY,
                esci_nb_cenario INT NOT NULL,
                esci_nb_funcao INT NOT NULL,
                esci_nb_ordem INT NOT NULL DEFAULT 0,
                esci_nb_inicioMin SMALLINT NOT NULL,
                esci_nb_fimMin SMALLINT NOT NULL,
                esci_tx_modo VARCHAR(20) NOT NULL DEFAULT 'pessoas',
                esci_tx_valores LONGTEXT NULL,
                KEY idx_esci_demanda_funcao (esci_nb_funcao),
                KEY idx_esci_demanda_cenario (esci_nb_cenario)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

            "CREATE TABLE IF NOT EXISTS esci_padrao (
                esci_nb_id INT AUTO_INCREMENT PRIMARY KEY,
                esci_tx_codigo VARCHAR(40) NOT NULL,
                esci_tx_nome VARCHAR(120) NOT NULL,
                esci_tx_regime VARCHAR(20) NOT NULL,
                esci_nb_cicloDias INT NOT NULL DEFAULT 7,
                esci_nb_diasTrabalho INT NOT NULL DEFAULT 5,
                esci_nb_diasFolga INT NOT NULL DEFAULT 2,
                esci_nb_horasSemana DECIMAL(5,2) NOT NULL,
                esci_nb_duracao DECIMAL(5,2) NOT NULL,
                esci_nb_intervaloMin INT NOT NULL DEFAULT 60,
                esci_nb_inicioMin INT NOT NULL DEFAULT 0,
                esci_nb_fimMin INT NOT NULL DEFAULT 0,
                esci_tx_baseLegal VARCHAR(255) NULL,
                esci_tx_ativo TINYINT(1) NOT NULL DEFAULT 1,
                UNIQUE KEY uk_esci_padrao_codigo (esci_tx_codigo)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

            "CREATE TABLE IF NOT EXISTS esci_proposta (
                esci_nb_id INT AUTO_INCREMENT PRIMARY KEY,
                esci_nb_cenario INT NOT NULL,
                esci_nb_versao INT NOT NULL DEFAULT 1,
                esci_tx_status VARCHAR(20) NOT NULL DEFAULT 'calculada',
                esci_nb_headcountBase INT NOT NULL DEFAULT 0,
                esci_nb_headcountReserva INT NOT NULL DEFAULT 0,
                esci_nb_headcountTotal INT NOT NULL DEFAULT 0,
                esci_nb_fteNominal DECIMAL(10,2) NOT NULL DEFAULT 0,
                esci_nb_fteAjustado DECIMAL(10,2) NOT NULL DEFAULT 0,
                esci_nb_custoBase DECIMAL(12,2) NOT NULL DEFAULT 0,
                esci_nb_custoTotal DECIMAL(12,2) NOT NULL DEFAULT 0,
                esci_nb_cobertura DECIMAL(6,2) NOT NULL DEFAULT 0,
                esci_nb_deficitHoras DECIMAL(10,2) NOT NULL DEFAULT 0,
                esci_nb_sobraHoras DECIMAL(10,2) NOT NULL DEFAULT 0,
                esci_tx_resumo LONGTEXT NULL,
                esci_tx_escalaMinima TINYINT(1) NOT NULL DEFAULT 0,
                esci_tx_dataCadastro DATETIME NULL,
                KEY idx_esci_proposta_cenario (esci_nb_cenario)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

            "CREATE TABLE IF NOT EXISTS esci_proposta_turno (
                esci_nb_id INT AUTO_INCREMENT PRIMARY KEY,
                esci_nb_proposta INT NOT NULL,
                esci_nb_funcao INT NOT NULL,
                esci_tx_funcao VARCHAR(120) NOT NULL,
                esci_tx_regime VARCHAR(20) NOT NULL,
                esci_tx_codigoPadrao VARCHAR(40) NULL,
                esci_nb_inicioMin INT NOT NULL,
                esci_nb_fimMin INT NOT NULL,
                esci_tx_dias VARCHAR(20) NOT NULL,
                esci_nb_vagas INT NOT NULL DEFAULT 1,
                esci_nb_headcount INT NOT NULL DEFAULT 1,
                esci_nb_horasSemana DECIMAL(10,2) NOT NULL DEFAULT 0,
                esci_nb_custoMes DECIMAL(12,2) NOT NULL DEFAULT 0,
                esci_tx_detalhe LONGTEXT NULL,
                KEY idx_esci_turno_proposta (esci_nb_proposta)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

            "CREATE TABLE IF NOT EXISTS esci_validacao (
                esci_nb_id INT AUTO_INCREMENT PRIMARY KEY,
                esci_nb_proposta INT NOT NULL,
                esci_tx_codigo VARCHAR(60) NOT NULL,
                esci_tx_severidade VARCHAR(20) NOT NULL DEFAULT 'alerta',
                esci_tx_mensagem VARCHAR(500) NOT NULL,
                esci_tx_entidade VARCHAR(160) NULL,
                esci_tx_detalhe LONGTEXT NULL,
                KEY idx_esci_validacao_proposta (esci_nb_proposta)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

            "CREATE TABLE IF NOT EXISTS esci_demo_lead (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

            "CREATE TABLE IF NOT EXISTS esci_regra_legal (
                esci_nb_id INT AUTO_INCREMENT PRIMARY KEY,
                esci_tx_codigo VARCHAR(60) NOT NULL,
                esci_tx_titulo VARCHAR(180) NOT NULL,
                esci_tx_fonte VARCHAR(255) NOT NULL,
                esci_dt_inicio DATE NULL,
                esci_dt_fim DATE NULL,
                esci_tx_tipo VARCHAR(20) NOT NULL DEFAULT 'hard',
                esci_tx_parametros LONGTEXT NULL,
                esci_tx_ativo TINYINT(1) NOT NULL DEFAULT 1,
                UNIQUE KEY uk_esci_regra_codigo (esci_tx_codigo)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",
        ];

        foreach ($tabelas as $sql) {
            if (!@mysqli_query($conn, $sql)) {
                error_log("[escala_inteligente] falha ao criar tabela: " . mysqli_error($conn));
            }
        }

        // Migração: a versão inicial não tinha o tempo de almoço/intervalo por
        // função. Ao adicionar a coluna em uma base existente, o gerente começa
        // com 2h e as demais funções com 1h; depois o gestor pode ajustar.
        if (function_exists('bancoColunaExiste') && function_exists('bancoGarantirColuna')) {
            $tinhaIntervalo = bancoColunaExiste($conn, "esci_funcao", "esci_nb_intervaloMin");
            if (!$tinhaIntervalo) {
                bancoGarantirColuna(
                    $conn,
                    "esci_funcao",
                    "esci_nb_intervaloMin",
                    "DECIMAL(5,2) NOT NULL DEFAULT 60.00 COMMENT 'Almoço/intervalo em minutos'"
                );
                query("UPDATE esci_funcao SET esci_nb_intervaloMin = 120 WHERE esci_tx_tipo = 'gerente'");
            }

            // Migração: postos de trabalho e pessoas desejadas por função.
            $tinhaPostos = bancoColunaExiste($conn, "esci_funcao", "esci_nb_postos");
            if (!$tinhaPostos) {
                bancoGarantirColuna(
                    $conn,
                    "esci_funcao",
                    "esci_nb_postos",
                    "INT NOT NULL DEFAULT 0 COMMENT 'Postos de trabalho da função'"
                );
                // A regra de base mudou; propostas antigas precisam ser
                // recalculadas para refletir Postos/Pessoas.
                query("UPDATE esci_cenario SET esci_tx_status = 'rascunho', esci_tx_dataAtualiza = NOW()");
            }
            $tinhaPessoas = bancoColunaExiste($conn, "esci_funcao", "esci_nb_pessoas");
            if (!$tinhaPessoas) {
                bancoGarantirColuna(
                    $conn,
                    "esci_funcao",
                    "esci_nb_pessoas",
                    "DECIMAL(6,2) NOT NULL DEFAULT 0.00 COMMENT 'Pessoas desejadas para a função'"
                );
            }
            $tinhaCargo = bancoColunaExiste($conn, "esci_funcao", "esci_tx_cargo");
            if (!$tinhaCargo) {
                bancoGarantirColuna(
                    $conn,
                    "esci_funcao",
                    "esci_tx_cargo",
                    "VARCHAR(160) NULL COMMENT 'Cargo do cadastro de operacao'"
                );
            }
            $tinhaHorarioFuncao = bancoColunaExiste($conn, "esci_funcao", "esci_tx_horarioProprio");
            if (!$tinhaHorarioFuncao) {
                bancoGarantirColuna(
                    $conn,
                    "esci_funcao",
                    "esci_tx_horarioProprio",
                    "TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Usa horário diferente da operação'"
                );
                bancoGarantirColuna(
                    $conn,
                    "esci_funcao",
                    "esci_nb_abreMin",
                    "SMALLINT NOT NULL DEFAULT 0 COMMENT 'Abertura da janela da função'"
                );
                bancoGarantirColuna(
                    $conn,
                    "esci_funcao",
                    "esci_nb_fechaMin",
                    "SMALLINT NOT NULL DEFAULT 1440 COMMENT 'Fechamento da janela da função'"
                );
                bancoGarantirColuna(
                    $conn,
                    "esci_funcao",
                    "esci_tx_diasProprios",
                    "VARCHAR(20) NOT NULL DEFAULT '0,1,2,3,4,5,6' COMMENT 'Dias da janela da função'"
                );
            }
            if (!bancoColunaExiste($conn, "esci_funcao", "esci_tx_diasProprios")) {
                bancoGarantirColuna(
                    $conn,
                    "esci_funcao",
                    "esci_tx_diasProprios",
                    "VARCHAR(20) NOT NULL DEFAULT '0,1,2,3,4,5,6' COMMENT 'Dias da janela da função'"
                );
            }
            $tinhaBaseJornada = bancoColunaExiste($conn, "esci_cenario", "esci_tx_baseJornada");
            if (!$tinhaBaseJornada) {
                bancoGarantirColuna(
                    $conn,
                    "esci_cenario",
                    "esci_tx_baseJornada",
                    "VARCHAR(10) NOT NULL DEFAULT 'auto' COMMENT 'auto, 42 ou 40'"
                );
            }
            $tinhaIntegrarCadastro = bancoColunaExiste($conn, "esci_cenario", "esci_tx_integrarCadastro");
            if (!$tinhaIntegrarCadastro) {
                bancoGarantirColuna(
                    $conn,
                    "esci_cenario",
                    "esci_tx_integrarCadastro",
                    "TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = usar funcionarios e horarios cadastrados na escala mensal'"
                );
            }
            $tinhaGerarCadastro = bancoColunaExiste($conn, "esci_cenario", "esci_tx_gerarCadastro");
            if (!$tinhaGerarCadastro) {
                bancoGarantirColuna(
                    $conn,
                    "esci_cenario",
                    "esci_tx_gerarCadastro",
                    "TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = gerar escala 5x2 com todo o cadastro, incluindo motoristas'"
                );
            }

            // Converte faixas antigas em Veíc./hora para pessoas, usando o
            // tempo médio/ocupação que existia na função. Depois disso a tela
            // trabalha somente com pessoas.
            $rsVol = query("SELECT * FROM esci_demanda_faixa WHERE esci_tx_modo = 'volume'");
            $volumes = [];
            $cenariosVolume = [];
            while ($rsVol && ($vol = mysqli_fetch_assoc($rsVol))) {
                $volumes[] = $vol;
                $cenariosVolume[intval($vol["esci_nb_cenario"])] = true;
            }
            foreach ($volumes as $vol) {
                $frs = query(
                    "SELECT esci_nb_tempoMedio, esci_nb_ocupacao FROM esci_funcao WHERE esci_nb_id = ? LIMIT 1",
                    "i",
                    [intval($vol["esci_nb_funcao"])]
                );
                $funcaoLegada = $frs ? mysqli_fetch_assoc($frs) : null;
                $tempo = max(0.1, floatval($funcaoLegada["esci_nb_tempoMedio"] ?? 5));
                $ocupacao = max(1, min(100, floatval($funcaoLegada["esci_nb_ocupacao"] ?? 80))) / 100;
                $valores = json_decode(strval($vol["esci_tx_valores"] ?? ""), true);
                if (!is_array($valores)) {
                    continue;
                }
                $convertidos = [];
                foreach ($valores as $dia => $valor) {
                    $convertidos[(string)$dia] = max(0, intval(ceil(floatval($valor) * $tempo / (60 * $ocupacao))));
                }
                query(
                    "UPDATE esci_demanda_faixa
                        SET esci_tx_modo = 'pessoas', esci_tx_valores = ?
                      WHERE esci_nb_id = ?",
                    "si",
                    [json_encode($convertidos, JSON_UNESCAPED_UNICODE), intval($vol["esci_nb_id"])]
                );
            }
            if (!empty($cenariosVolume)) {
                $idsVolume = array_map("intval", array_keys($cenariosVolume));
                query(
                    "UPDATE esci_cenario
                        SET esci_tx_status = 'rascunho', esci_tx_dataAtualiza = NOW()
                      WHERE esci_nb_id IN (" . implode(",", $idsVolume) . ")"
                );
            }

            // Migração: escala mínima sem demanda detalhada. Cenários que já
            // possuem faixas continuam usando a demanda existente; cenários
            // novos nascem com o modo mínimo marcado.
            $tinhaEscalaMinima = bancoColunaExiste($conn, "esci_cenario", "esci_tx_escalaMinima");
            if (!$tinhaEscalaMinima) {
                bancoGarantirColuna(
                    $conn,
                    "esci_cenario",
                    "esci_tx_escalaMinima",
                    "TINYINT(1) NOT NULL DEFAULT 1 COMMENT '1 = usar somente o mínimo das funções'"
                );
                query("UPDATE esci_cenario
                          SET esci_tx_escalaMinima = 0
                        WHERE esci_nb_id IN (
                            SELECT DISTINCT esci_nb_cenario FROM esci_demanda_faixa
                        )");
            }

            // A proposta guarda o modo usado no cálculo. Assim o resultado não
            // muda se o gestor alterar a flag depois de gerar a versão.
            $tinhaEscalaMinimaProposta = bancoColunaExiste($conn, "esci_proposta", "esci_tx_escalaMinima");
            if (!$tinhaEscalaMinimaProposta) {
                bancoGarantirColuna(
                    $conn,
                    "esci_proposta",
                    "esci_tx_escalaMinima",
                    "TINYINT(1) NOT NULL DEFAULT 0"
                );
            }
        }

        esci_seed_padroes();
        esci_seed_regras();
        esci_seed_menu();
    }
}

if (!function_exists('esci_seed_padroes')) {
    function esci_seed_padroes(): void
    {
        $padroes = [
            [
                "codigo" => "5X2_40H",
                "nome" => "5x2 — 8h/dia (40h)",
                "regime" => "5x2",
                "ciclo" => 7,
                "trabalho" => 5,
                "folga" => 2,
                "horas" => 40.00,
                "duracao" => 8.00,
                "intervalo" => 60,
                "inicio" => 480,
                "fim" => 960,
                "base" => "CLT art. 59 e EC 141/2026",
            ],
            [
                "codigo" => "5X2_42H",
                "nome" => "5x2 — 8h24/dia (42h)",
                "regime" => "5x2",
                "ciclo" => 7,
                "trabalho" => 5,
                "folga" => 2,
                "horas" => 42.00,
                "duracao" => 8.40,
                "intervalo" => 60,
                "inicio" => 480,
                "fim" => 984,
                "base" => "EC 141/2026, art. 7º (CCT ou decisão judicial)",
            ],
            [
                "codigo" => "12X36_DIA",
                "nome" => "12x36 — diurno",
                "regime" => "12x36",
                "ciclo" => 2,
                "trabalho" => 1,
                "folga" => 1,
                "horas" => 42.00,
                "duracao" => 12.00,
                "intervalo" => 60,
                "inicio" => 420,
                "fim" => 1140,
                "base" => "CLT art. 59-A; Decreto 13.173/2026",
            ],
            [
                "codigo" => "12X36_NOITE",
                "nome" => "12x36 — noturno",
                "regime" => "12x36",
                "ciclo" => 2,
                "trabalho" => 1,
                "folga" => 1,
                "horas" => 42.00,
                "duracao" => 12.00,
                "intervalo" => 60,
                "inicio" => 1140,
                "fim" => 420,
                "base" => "CLT art. 59-A; Decreto 13.173/2026",
            ],
            [
                "codigo" => "6X1_44H",
                "nome" => "6x1 — legado (44h)",
                "regime" => "6x1",
                "ciclo" => 7,
                "trabalho" => 6,
                "folga" => 1,
                "horas" => 44.00,
                "duracao" => 7.33,
                "intervalo" => 60,
                "inicio" => 480,
                "fim" => 920,
                "base" => "Regra em extinção — usar apenas para diagnóstico até 15/12/2026",
            ],
        ];

        foreach ($padroes as $p) {
            $rs = query("SELECT esci_nb_id FROM esci_padrao WHERE esci_tx_codigo = ? LIMIT 1", "s", [$p["codigo"]]);
            if ($rs && mysqli_num_rows($rs) > 0) {
                continue;
            }
            query(
                "INSERT INTO esci_padrao
                    (esci_tx_codigo, esci_tx_nome, esci_tx_regime, esci_nb_cicloDias, esci_nb_diasTrabalho,
                     esci_nb_diasFolga, esci_nb_horasSemana, esci_nb_duracao, esci_nb_intervaloMin,
                     esci_nb_inicioMin, esci_nb_fimMin, esci_tx_baseLegal, esci_tx_ativo)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,1)",
                "sssiiiddiiis",
                [
                    $p["codigo"], $p["nome"], $p["regime"], $p["ciclo"], $p["trabalho"],
                    $p["folga"], $p["horas"], $p["duracao"], $p["intervalo"],
                    $p["inicio"], $p["fim"], $p["base"],
                ]
            );
        }
    }
}

if (!function_exists('esci_seed_regras')) {
    function esci_seed_regras(): void
    {
        $regras = [
            [
                "codigo" => "PRE_EC141_44",
                "titulo" => "Jornada de 44h semanais (legado)",
                "fonte" => "CLT art. 58, regra anterior à EC 141/2026",
                "inicio" => null,
                "fim" => "2026-12-15",
                "tipo" => "hard",
                "parametros" => ["horas_semana" => 44],
            ],
            [
                "codigo" => "EC141_JORNADA_42",
                "titulo" => "Jornada máxima de 42h semanais",
                "fonte" => "EC 141/2026, art. 6º, I",
                "inicio" => "2026-12-16",
                "fim" => "2027-12-15",
                "tipo" => "hard",
                "parametros" => ["horas_semana" => 42],
            ],
            [
                "codigo" => "EC141_JORNADA_40",
                "titulo" => "Jornada máxima de 40h semanais",
                "fonte" => "EC 141/2026, art. 6º, II",
                "inicio" => "2027-12-16",
                "fim" => null,
                "tipo" => "hard",
                "parametros" => ["horas_semana" => 40],
            ],
            [
                "codigo" => "EC141_DOIS_RSR",
                "titulo" => "Dois dias de repouso semanal remunerado",
                "fonte" => "EC 141/2026, art. 7º, XV e §§ 1º e 2º",
                "inicio" => "2026-12-16",
                "fim" => null,
                "tipo" => "hard",
                "parametros" => ["dias_semana" => 2],
            ],
            [
                "codigo" => "EC141_6X1_FIM",
                "titulo" => "Fim da escala 6x1 como regra geral",
                "fonte" => "EC 141/2026, art. 7º, XV",
                "inicio" => "2026-12-16",
                "fim" => null,
                "tipo" => "hard",
                "parametros" => [],
            ],
            [
                "codigo" => "EC141_12X36_2027",
                "titulo" => "12x36 após o teto de 40h",
                "fonte" => "EC 141/2026; Decreto 13.173/2026, art. 3º",
                "inicio" => "2027-12-16",
                "fim" => null,
                "tipo" => "alerta",
                "parametros" => ["horas_semana" => 40],
            ],
            [
                "codigo" => "CLT_11H",
                "titulo" => "Descanso mínimo de 11h entre jornadas",
                "fonte" => "CLT art. 66",
                "inicio" => null,
                "fim" => null,
                "tipo" => "hard",
                "parametros" => ["horas" => 11],
            ],
            [
                "codigo" => "CLT_INTERVALO",
                "titulo" => "Intervalo intrajornada",
                "fonte" => "CLT art. 71",
                "inicio" => null,
                "fim" => null,
                "tipo" => "hard",
                "parametros" => ["minutos_acima_6h" => 60, "minutos_4h_6h" => 15],
            ],
            [
                "codigo" => "CLT_12X36",
                "titulo" => "Jornada 12x36",
                "fonte" => "CLT art. 59-A",
                "inicio" => null,
                "fim" => null,
                "tipo" => "info",
                "parametros" => ["horas_trabalho" => 12, "horas_descanso" => 36],
            ],
            [
                "codigo" => "CLT_NOTURNO",
                "titulo" => "Adicional noturno",
                "fonte" => "CLT art. 73",
                "inicio" => null,
                "fim" => null,
                "tipo" => "info",
                "parametros" => ["inicio" => "22:00", "fim" => "05:00", "percentual" => 20],
            ],
            [
                "codigo" => "DECRETO_13173",
                "titulo" => "Regulamentação da EC 141/2026",
                "fonte" => "Decreto 13.173/2026",
                "inicio" => "2026-11-19",
                "fim" => null,
                "tipo" => "info",
                "parametros" => ["divisor_42" => 210, "divisor_40" => 200],
            ],
        ];

        foreach ($regras as $r) {
            $rs = query("SELECT esci_nb_id FROM esci_regra_legal WHERE esci_tx_codigo = ? LIMIT 1", "s", [$r["codigo"]]);
            if ($rs && mysqli_num_rows($rs) > 0) {
                continue;
            }
            query(
                "INSERT INTO esci_regra_legal
                    (esci_tx_codigo, esci_tx_titulo, esci_tx_fonte, esci_dt_inicio, esci_dt_fim, esci_tx_tipo, esci_tx_parametros, esci_tx_ativo)
                 VALUES (?,?,?,?,?,?,?,1)",
                "sssssss",
                [
                    $r["codigo"], $r["titulo"], $r["fonte"], $r["inicio"], $r["fim"],
                    $r["tipo"], json_encode($r["parametros"], JSON_UNESCAPED_UNICODE),
                ]
            );
        }
    }
}

if (!function_exists('esci_seed_menu')) {
    function esci_seed_menu(): void
    {
        $path = "/escala_inteligente/index.php";
        $rs = query("SELECT menu_nb_id FROM menu_item WHERE menu_tx_path = ? LIMIT 1", "s", [$path]);
        if ($rs && mysqli_num_rows($rs) > 0) {
            return;
        }
        query(
            "INSERT INTO menu_item (menu_tx_secao, menu_tx_label, menu_tx_path, menu_tx_chave, menu_tx_ativo, menu_tx_ordem)
             VALUES ('painel', 'Escala Inteligente', ?, 'escala_inteligente', 1, 90)",
            "s",
            [$path]
        );
    }
}
