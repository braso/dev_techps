<?php
/**
 * Estrutura do módulo Gamificação & Bonificação.
 *
 * O módulo é independente das tabelas de ponto, espelho, endosso e assinatura:
 * ele apenas lê essas fontes e guarda configuração, apuração, exceções,
 * contestações e pagamentos.
 *
 * Todas as tabelas usam utf8mb4/InnoDB. Valores monetários são BIGINT em
 * centavos e percentuais são INT em basis points (10000 = 100%).
 */

if (!function_exists('gam_ensure_schema')) {
    function gam_ensure_schema(): void
    {
        static $executado = false;
        if ($executado) {
            return;
        }
        $executado = true;
        global $conn;
        if (!isset($conn) || !($conn instanceof mysqli)) {
            return;
        }

        if (!defined("GAM_SCHEMA_VERSION")) {
            define("GAM_SCHEMA_VERSION", 3);
        }

        // Controle de versão do schema: evita 23 CREATE TABLE em cada request.
        bancoCriarTabela($conn, "CREATE TABLE IF NOT EXISTS gam_schema_controle (
            gsc_nb_id INT NOT NULL PRIMARY KEY,
            gsc_nb_versao INT NOT NULL,
            gsc_dt_atualizacao DATETIME NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
        $rsControle = query("SELECT gsc_nb_versao FROM gam_schema_controle WHERE gsc_nb_id = 1 LIMIT 1");
        if ($rsControle && ($rowControle = mysqli_fetch_assoc($rsControle))) {
            if (intval($rowControle["gsc_nb_versao"]) === intval(GAM_SCHEMA_VERSION) && bancoTabelaExiste($conn, "gam_programa")) {
                return;
            }
        }

        $tabelas = [
            "CREATE TABLE IF NOT EXISTS gam_programa (
                gpr_nb_id INT AUTO_INCREMENT PRIMARY KEY,
                gpr_nb_empresa INT NOT NULL DEFAULT 0,
                gpr_tx_nome VARCHAR(160) NOT NULL,
                gpr_tx_descricao TEXT NULL,
                gpr_tx_status VARCHAR(20) NOT NULL DEFAULT 'rascunho',
                gpr_nb_valorMaxCentavos BIGINT NOT NULL DEFAULT 20000,
                gpr_tx_rubrica VARCHAR(40) NULL,
                gpr_nb_centroCusto INT NULL,
                gpr_nb_userCadastro INT NULL,
                gpr_dt_dataCadastro DATETIME NULL,
                gpr_dt_dataAtualiza DATETIME NULL,
                KEY idx_gpr_empresa (gpr_nb_empresa),
                KEY idx_gpr_status (gpr_tx_status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

            "CREATE TABLE IF NOT EXISTS gam_programa_versao (
                gav_nb_id INT AUTO_INCREMENT PRIMARY KEY,
                gav_nb_programa INT NOT NULL,
                gav_nb_versao INT NOT NULL,
                gav_tx_rotulo VARCHAR(120) NULL,
                gav_dt_vigenciaInicio DATE NOT NULL,
                gav_dt_vigenciaFim DATE NULL,
                gav_tx_status VARCHAR(20) NOT NULL DEFAULT 'rascunho',
                gav_tx_hashRegra VARCHAR(64) NULL,
                gav_nb_userCriacao INT NULL,
                gav_nb_userAprovacao INT NULL,
                gav_dt_aprovacao DATETIME NULL,
                gav_nb_userPublicacao INT NULL,
                gav_dt_publicacao DATETIME NULL,
                gav_tx_observacoes TEXT NULL,
                gav_dt_dataCadastro DATETIME NULL,
                gav_dt_dataAtualiza DATETIME NULL,
                UNIQUE KEY uk_gav_programa_versao (gav_nb_programa, gav_nb_versao),
                KEY idx_gav_status (gav_tx_status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

            "CREATE TABLE IF NOT EXISTS gam_pilar (
                gpi_nb_id INT AUTO_INCREMENT PRIMARY KEY,
                gpi_nb_versao INT NOT NULL,
                gpi_tx_codigo VARCHAR(40) NOT NULL,
                gpi_tx_nome VARCHAR(120) NOT NULL,
                gpi_tx_descricao TEXT NULL,
                gpi_nb_pesoBp INT NOT NULL DEFAULT 0,
                gpi_nb_tetoCentavos BIGINT NOT NULL DEFAULT 0,
                gpi_nb_pisoCentavos BIGINT NOT NULL DEFAULT 0,
                gpi_nb_pontosMax INT NOT NULL DEFAULT 100,
                gpi_tx_obrigatorio VARCHAR(3) NOT NULL DEFAULT 'nao',
                gpi_nb_ordem INT NOT NULL DEFAULT 10,
                gpi_tx_status VARCHAR(20) NOT NULL DEFAULT 'ativo',
                UNIQUE KEY uk_gpi_versao_codigo (gpi_nb_versao, gpi_tx_codigo),
                KEY idx_gpi_versao (gpi_nb_versao)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

            "CREATE TABLE IF NOT EXISTS gam_metrica (
                gme_nb_id INT AUTO_INCREMENT PRIMARY KEY,
                gme_nb_pilar INT NOT NULL,
                gme_tx_codigo VARCHAR(60) NOT NULL,
                gme_tx_nome VARCHAR(120) NOT NULL,
                gme_tx_tipo VARCHAR(30) NOT NULL DEFAULT 'contagem',
                gme_tx_fonte VARCHAR(60) NOT NULL,
                gme_tx_campoFonte VARCHAR(120) NULL,
                gme_tx_agregacao VARCHAR(30) NOT NULL DEFAULT 'soma',
                gme_tx_sentido VARCHAR(20) NOT NULL DEFAULT 'menor_melhor',
                gme_tx_filtroJson TEXT NULL,
                gme_nb_pesoInternoBp INT NOT NULL DEFAULT 10000,
                gme_tx_obrigatoria VARCHAR(3) NOT NULL DEFAULT 'sim',
                gme_tx_modo VARCHAR(30) NOT NULL DEFAULT 'todas',
                gme_tx_status VARCHAR(20) NOT NULL DEFAULT 'ativo',
                UNIQUE KEY uk_gme_pilar_codigo (gme_nb_pilar, gme_tx_codigo),
                KEY idx_gme_pilar (gme_nb_pilar)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

            "CREATE TABLE IF NOT EXISTS gam_regua (
                gru_nb_id INT AUTO_INCREMENT PRIMARY KEY,
                gru_nb_metrica INT NOT NULL,
                gru_tx_cargo VARCHAR(60) NOT NULL DEFAULT 'todos',
                gru_nb_etapaInicio INT NOT NULL DEFAULT 1,
                gru_nb_etapaFim INT NOT NULL DEFAULT 999,
                gru_tx_nome VARCHAR(60) NOT NULL,
                gru_tx_cor VARCHAR(20) NULL,
                gru_nb_ordem INT NOT NULL DEFAULT 10,
                gru_nb_limiteInferior DECIMAL(12,2) NOT NULL DEFAULT 0,
                gru_nb_limiteSuperior DECIMAL(12,2) NULL,
                gru_nb_percentualBp INT NOT NULL DEFAULT 0,
                gru_nb_valorFixoCentavos BIGINT NULL,
                gru_tx_tipoLimite VARCHAR(20) NOT NULL DEFAULT 'absoluto',
                UNIQUE KEY uk_gru_metrica_cargo_etapa_ordem (gru_nb_metrica, gru_tx_cargo, gru_nb_etapaInicio, gru_nb_ordem),
                KEY idx_gru_metrica (gru_nb_metrica)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

            "CREATE TABLE IF NOT EXISTS gam_meta (
                gmt_nb_id INT AUTO_INCREMENT PRIMARY KEY,
                gmt_nb_versao INT NOT NULL,
                gmt_nb_metrica INT NOT NULL,
                gmt_tx_cargo VARCHAR(60) NOT NULL,
                gmt_tx_escopoTipo VARCHAR(30) NOT NULL DEFAULT 'empresa',
                gmt_nb_escopoId INT NOT NULL DEFAULT 0,
                gmt_nb_etapaInicio INT NOT NULL DEFAULT 1,
                gmt_nb_etapaFim INT NOT NULL DEFAULT 1,
                gmt_nb_valorMeta DECIMAL(12,2) NOT NULL DEFAULT 0,
                gmt_tx_unidade VARCHAR(20) NOT NULL DEFAULT 'ajustes',
                gmt_tx_status VARCHAR(20) NOT NULL DEFAULT 'ativo',
                KEY idx_gmt_versao (gmt_nb_versao),
                KEY idx_gmt_metrica (gmt_nb_metrica),
                KEY idx_gmt_cargo (gmt_tx_cargo)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

            "CREATE TABLE IF NOT EXISTS gam_participante (
                gpa_nb_id INT AUTO_INCREMENT PRIMARY KEY,
                gpa_nb_programa INT NOT NULL,
                gpa_nb_entidade INT NOT NULL,
                gpa_tx_cargo VARCHAR(60) NULL,
                gpa_dt_adesao DATE NOT NULL,
                gpa_dt_saida DATE NULL,
                gpa_nb_etapaManual INT NULL,
                gpa_tx_status VARCHAR(20) NOT NULL DEFAULT 'ativo',
                UNIQUE KEY uk_gpa_programa_entidade (gpa_nb_programa, gpa_nb_entidade),
                KEY idx_gpa_entidade (gpa_nb_entidade)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

            "CREATE TABLE IF NOT EXISTS gam_regra_elegibilidade (
                gel_nb_id INT AUTO_INCREMENT PRIMARY KEY,
                gel_nb_versao INT NOT NULL,
                gel_tx_codigo VARCHAR(60) NOT NULL,
                gel_tx_nome VARCHAR(160) NOT NULL,
                gel_tx_tipo VARCHAR(30) NOT NULL DEFAULT 'bloqueio_total',
                gel_tx_fonte VARCHAR(60) NOT NULL,
                gel_tx_condicaoJson TEXT NULL,
                gel_nb_ordem INT NOT NULL DEFAULT 10,
                gel_tx_status VARCHAR(20) NOT NULL DEFAULT 'ativo',
                UNIQUE KEY uk_gel_versao_codigo (gel_nb_versao, gel_tx_codigo),
                KEY idx_gel_versao (gel_nb_versao)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

            "CREATE TABLE IF NOT EXISTS gam_documento_regra (
                gdr_nb_id INT AUTO_INCREMENT PRIMARY KEY,
                gdr_nb_versao INT NOT NULL,
                gdr_nb_modeloTermo INT NULL,
                gdr_tx_tipoDoc VARCHAR(60) NULL,
                gdr_tx_obrigatorio VARCHAR(3) NOT NULL DEFAULT 'sim',
                gdr_tx_prazoDias INT NULL,
                gdr_tx_status VARCHAR(20) NOT NULL DEFAULT 'ativo',
                KEY idx_gdr_versao (gdr_nb_versao)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

            "CREATE TABLE IF NOT EXISTS gam_excecao (
                gex_nb_id INT AUTO_INCREMENT PRIMARY KEY,
                gex_nb_empresa INT NOT NULL,
                gex_tx_competencia CHAR(7) NOT NULL,
                gex_nb_entidade INT NOT NULL,
                gex_tx_tipo VARCHAR(40) NOT NULL,
                gex_tx_motivo TEXT NOT NULL,
                gex_tx_evidencia VARCHAR(500) NULL,
                gex_tx_status VARCHAR(20) NOT NULL DEFAULT 'solicitada',
                gex_nb_userSolicitacao INT NULL,
                gex_nb_userAprovacao INT NULL,
                gex_dt_solicitacao DATETIME NULL,
                gex_dt_aprovacao DATETIME NULL,
                gex_nb_impactoCentavos BIGINT NOT NULL DEFAULT 0,
                KEY idx_gex_comp (gex_tx_competencia, gex_nb_empresa),
                KEY idx_gex_entidade (gex_nb_entidade)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

            "CREATE TABLE IF NOT EXISTS gam_excecao_item (
                gei_nb_id INT AUTO_INCREMENT PRIMARY KEY,
                gei_nb_excecao INT NOT NULL,
                gei_tx_origem VARCHAR(30) NOT NULL,
                gei_nb_origemId INT NOT NULL,
                gei_tx_detalhe VARCHAR(255) NULL,
                KEY idx_gei_excecao (gei_nb_excecao)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

            "CREATE TABLE IF NOT EXISTS gam_penalidade (
                gpe_nb_id INT AUTO_INCREMENT PRIMARY KEY,
                gpe_nb_entidade INT NOT NULL,
                gpe_tx_competencia CHAR(7) NOT NULL,
                gpe_tx_tipo VARCHAR(30) NOT NULL,
                gpe_tx_descricao TEXT NULL,
                gpe_tx_evidencia VARCHAR(500) NULL,
                gpe_nb_userCadastro INT NULL,
                gpe_dt_dataCadastro DATETIME NULL,
                gpe_tx_status VARCHAR(20) NOT NULL DEFAULT 'ativo',
                KEY idx_gpe_entidade_comp (gpe_nb_entidade, gpe_tx_competencia)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

            "CREATE TABLE IF NOT EXISTS gam_apuracao (
                gap_nb_id INT AUTO_INCREMENT PRIMARY KEY,
                gap_nb_programa INT NOT NULL,
                gap_nb_versao INT NOT NULL,
                gap_tx_competencia CHAR(7) NOT NULL,
                gap_nb_empresa INT NOT NULL,
                gap_nb_revisao INT NOT NULL DEFAULT 1,
                gap_tx_status VARCHAR(20) NOT NULL DEFAULT 'aberta',
                gap_tx_hashDados VARCHAR(64) NULL,
                gap_nb_totalColaboradores INT NOT NULL DEFAULT 0,
                gap_nb_totalElegiveis INT NOT NULL DEFAULT 0,
                gap_nb_totalBloqueados INT NOT NULL DEFAULT 0,
                gap_nb_valorTotalCentavos BIGINT NOT NULL DEFAULT 0,
                gap_dt_inicio DATETIME NULL,
                gap_dt_calculo DATETIME NULL,
                gap_dt_fechamento DATETIME NULL,
                gap_nb_userAprovacao INT NULL,
                gap_dt_aprovacao DATETIME NULL,
                gap_tx_observacoes TEXT NULL,
                UNIQUE KEY uk_gap_comp_revisao (gap_nb_programa, gap_tx_competencia, gap_nb_empresa, gap_nb_revisao),
                KEY idx_gap_comp (gap_tx_competencia, gap_nb_empresa)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

            "CREATE TABLE IF NOT EXISTS gam_apuracao_item (
                gai_nb_id INT AUTO_INCREMENT PRIMARY KEY,
                gai_nb_apuracao INT NOT NULL,
                gai_nb_entidade INT NOT NULL,
                gai_tx_cargo VARCHAR(60) NULL,
                gai_nb_etapa INT NOT NULL DEFAULT 1,
                gai_tx_elegivel VARCHAR(3) NOT NULL DEFAULT 'sim',
                gai_tx_status VARCHAR(20) NOT NULL DEFAULT 'calculado',
                gai_nb_valorBrutoCentavos BIGINT NOT NULL DEFAULT 0,
                gai_nb_valorBloqueadoCentavos BIGINT NOT NULL DEFAULT 0,
                gai_nb_valorLiquidoCentavos BIGINT NOT NULL DEFAULT 0,
                gai_nb_pontosTotal INT NOT NULL DEFAULT 0,
                gai_tx_detalheJson MEDIUMTEXT NULL,
                gai_tx_evidenciasJson TEXT NULL,
                gai_tx_hashDetalhe VARCHAR(64) NULL,
                UNIQUE KEY uk_gai_apuracao_entidade (gai_nb_apuracao, gai_nb_entidade),
                KEY idx_gai_apuracao (gai_nb_apuracao)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

            "CREATE TABLE IF NOT EXISTS gam_apuracao_item_pilar (
                gip_nb_id INT AUTO_INCREMENT PRIMARY KEY,
                gip_nb_item INT NOT NULL,
                gip_nb_pilar INT NOT NULL,
                gip_nb_metrica INT NOT NULL,
                gip_nb_valorMedido DECIMAL(12,2) NOT NULL DEFAULT 0,
                gip_tx_faixa VARCHAR(60) NULL,
                gip_nb_percentualBp INT NOT NULL DEFAULT 0,
                gip_nb_valorCentavos BIGINT NOT NULL DEFAULT 0,
                gip_tx_origemJson TEXT NULL,
                KEY idx_gip_item (gip_nb_item)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

            "CREATE TABLE IF NOT EXISTS gam_evento (
                gev_nb_id INT AUTO_INCREMENT PRIMARY KEY,
                gev_nb_apuracao INT NULL,
                gev_nb_item INT NULL,
                gev_tx_tipo VARCHAR(60) NOT NULL,
                gev_tx_ator VARCHAR(160) NULL,
                gev_nb_user INT NULL,
                gev_tx_antesJson MEDIUMTEXT NULL,
                gev_tx_depoisJson MEDIUMTEXT NULL,
                gev_tx_ip VARCHAR(45) NULL,
                gev_tx_userAgent TEXT NULL,
                gev_tx_hash VARCHAR(64) NULL,
                gev_dt_data DATETIME NULL,
                KEY idx_gev_apuracao (gev_nb_apuracao, gev_nb_item),
                KEY idx_gev_tipo (gev_tx_tipo),
                KEY idx_gev_data (gev_dt_data)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

            "CREATE TABLE IF NOT EXISTS gam_contestacao (
                gco_nb_id INT AUTO_INCREMENT PRIMARY KEY,
                gco_nb_item INT NOT NULL,
                gco_nb_entidade INT NOT NULL,
                gco_tx_motivo VARCHAR(120) NOT NULL,
                gco_tx_detalhe TEXT NULL,
                gco_tx_anexo VARCHAR(500) NULL,
                gco_tx_status VARCHAR(20) NOT NULL DEFAULT 'aberta',
                gco_dt_prazo DATETIME NULL,
                gco_dt_resposta DATETIME NULL,
                gco_tx_resposta TEXT NULL,
                gco_nb_userResposta INT NULL,
                gco_nb_ajusteCentavos BIGINT NOT NULL DEFAULT 0,
                KEY idx_gco_item (gco_nb_item),
                KEY idx_gco_entidade (gco_nb_entidade)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

            "CREATE TABLE IF NOT EXISTS gam_pagamento_lote (
                gpl_nb_id INT AUTO_INCREMENT PRIMARY KEY,
                gpl_nb_apuracao INT NOT NULL,
                gpl_tx_competencia CHAR(7) NOT NULL,
                gpl_tx_status VARCHAR(20) NOT NULL DEFAULT 'gerado',
                gpl_nb_totalCentavos BIGINT NOT NULL DEFAULT 0,
                gpl_nb_userGeracao INT NULL,
                gpl_dt_geracao DATETIME NULL,
                gpl_tx_arquivo VARCHAR(500) NULL,
                gpl_tx_hash VARCHAR(64) NULL,
                KEY idx_gpl_apuracao (gpl_nb_apuracao)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

            "CREATE TABLE IF NOT EXISTS gam_pagamento (
                gpg_nb_id INT AUTO_INCREMENT PRIMARY KEY,
                gpg_nb_lote INT NOT NULL,
                gpg_nb_apuracao INT NOT NULL,
                gpg_nb_entidade INT NOT NULL,
                gpg_nb_valorCentavos BIGINT NOT NULL DEFAULT 0,
                gpg_tx_rubrica VARCHAR(40) NULL,
                gpg_tx_status VARCHAR(20) NOT NULL DEFAULT 'pendente',
                gpg_tx_referenciaFolha VARCHAR(120) NULL,
                gpg_dt_pagamento DATETIME NULL,
                gpg_tx_comprovante VARCHAR(500) NULL,
                gpg_tx_hash VARCHAR(64) NULL,
                UNIQUE KEY uk_gpg_apuracao_entidade (gpg_nb_apuracao, gpg_nb_entidade),
                KEY idx_gpg_lote (gpg_nb_lote)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

            "CREATE TABLE IF NOT EXISTS gam_notificacao (
                gno_nb_id INT AUTO_INCREMENT PRIMARY KEY,
                gno_nb_entidade INT NOT NULL,
                gno_tx_competencia CHAR(7) NULL,
                gno_tx_tipo VARCHAR(40) NOT NULL,
                gno_tx_canal VARCHAR(30) NOT NULL DEFAULT 'sistema',
                gno_tx_status VARCHAR(20) NOT NULL DEFAULT 'agendada',
                gno_dt_agendada DATETIME NULL,
                gno_dt_enviada DATETIME NULL,
                gno_tx_payloadJson TEXT NULL,
                gno_tx_erro TEXT NULL,
                KEY idx_gno_entidade (gno_nb_entidade),
                KEY idx_gno_status (gno_tx_status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

            "CREATE TABLE IF NOT EXISTS gam_simulacao (
                gsi_nb_id INT AUTO_INCREMENT PRIMARY KEY,
                gsi_nb_programa INT NOT NULL,
                gsi_nb_versao INT NOT NULL,
                gsi_tx_competencia CHAR(7) NOT NULL,
                gsi_tx_parametrosJson TEXT NULL,
                gsi_tx_resultadoJson MEDIUMTEXT NULL,
                gsi_nb_user INT NULL,
                gsi_dt_data DATETIME NULL,
                KEY idx_gsi_programa (gsi_nb_programa)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

            "CREATE TABLE IF NOT EXISTS gam_aceite (
                gac_nb_id INT AUTO_INCREMENT PRIMARY KEY,
                gac_nb_entidade INT NOT NULL,
                gac_tx_competencia CHAR(7) NOT NULL,
                gac_tx_tipo VARCHAR(40) NOT NULL,
                gac_tx_referencia VARCHAR(120) NULL,
                gac_dt_notificacao DATETIME NULL,
                gac_dt_aceite DATETIME NULL,
                gac_tx_canal VARCHAR(30) NULL,
                gac_tx_hash VARCHAR(64) NULL,
                UNIQUE KEY uk_gac_entidade_comp_tipo (gac_nb_entidade, gac_tx_competencia, gac_tx_tipo),
                KEY idx_gac_comp (gac_tx_competencia)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

            "CREATE TABLE IF NOT EXISTS gam_regulamento (
                gre_nb_id INT AUTO_INCREMENT PRIMARY KEY,
                gre_nb_versao INT NOT NULL,
                gre_nb_modeloTermo INT NULL,
                gre_tx_versaoTexto VARCHAR(40) NULL,
                gre_dt_publicacao DATETIME NULL,
                gre_tx_status VARCHAR(20) NOT NULL DEFAULT 'rascunho',
                KEY idx_gre_versao (gre_nb_versao)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",
        ];

        foreach ($tabelas as $sql) {
            bancoCriarTabela($conn, $sql);
        }

        // v2: remove a antiga política de bloqueio total do programa.
        if (bancoColunaExiste($conn, "gam_programa", "gpr_tx_bloqueioTotal")) {
            @mysqli_query($conn, "ALTER TABLE gam_programa DROP COLUMN gpr_tx_bloqueioTotal");
        }

        // v3: pontuação por pilar e total de pontos no item da apuração.
        if (!bancoColunaExiste($conn, "gam_pilar", "gpi_nb_pontosMax")) {
            @mysqli_query($conn, "ALTER TABLE gam_pilar ADD COLUMN gpi_nb_pontosMax INT NOT NULL DEFAULT 100");
            @mysqli_query($conn, "UPDATE gam_pilar SET gpi_nb_pontosMax = GREATEST(1, ROUND(gpi_nb_pesoBp / 100))");
        }
        if (!bancoColunaExiste($conn, "gam_apuracao_item", "gai_nb_pontosTotal")) {
            @mysqli_query($conn, "ALTER TABLE gam_apuracao_item ADD COLUMN gai_nb_pontosTotal INT NOT NULL DEFAULT 0");
        }

        query(
            "INSERT INTO gam_schema_controle (gsc_nb_id, gsc_nb_versao, gsc_dt_atualizacao)
             VALUES (1, ?, NOW())
             ON DUPLICATE KEY UPDATE gsc_nb_versao = VALUES(gsc_nb_versao), gsc_dt_atualizacao = NOW()",
            "i",
            [intval(GAM_SCHEMA_VERSION)]
        );
    }
}

if (!function_exists('gam_seed_menu')) {
    /**
     * Garante os itens de menu do módulo. Não concede permissão ao menu de
     * gestão: isso é feito em Cadastros → Perfil de Acesso.
     *
     * O "Meu Extrato" é pessoal e é liberado automaticamente para os perfis que
     * já acessam o Registro de Ponto, para o colaborador conseguir abrir o
     * próprio extrato sem configuração extra.
     */
    function gam_seed_menu(): void
    {
        global $conn;

        $itens = [
            [
                "secao" => "painel",
                "label" => "Gamificação",
                "path" => "/gamificacao/index.php",
                "chave" => "gamificacao",
                "ordem" => 95,
            ],
            [
                "secao" => "painel",
                "label" => "Extratos da equipe",
                "path" => "/gamificacao/extrato_equipe.php",
                "chave" => "gamificacao_extrato_equipe",
                "ordem" => 96,
            ],
            [
                "secao" => "ponto",
                "label" => "Meu Extrato",
                "path" => "/gamificacao/meu_extrato.php",
                "chave" => "gamificacao_extrato",
                "ordem" => 12,
            ],
        ];

        foreach ($itens as $item) {
            $rs = query("SELECT menu_nb_id FROM menu_item WHERE menu_tx_path = ? LIMIT 1", "s", [$item["path"]]);
            $menuId = 0;
            $novo = false;

            if ($rs && ($row = mysqli_fetch_assoc($rs))) {
                $menuId = intval($row["menu_nb_id"]);
            } else {
                query(
                    "INSERT INTO menu_item
                        (menu_tx_secao, menu_tx_label, menu_tx_path, menu_tx_chave, menu_tx_ativo, menu_tx_ordem)
                     VALUES (?, ?, ?, ?, 1, ?)",
                    "ssssi",
                    [$item["secao"], $item["label"], $item["path"], $item["chave"], intval($item["ordem"])]
                );
                $menuId = intval(mysqli_insert_id($conn));
                $novo = true;
            }

            if ($novo && $menuId > 0 && $item["path"] === "/gamificacao/meu_extrato.php") {
                $rsBatida = query("SELECT menu_nb_id FROM menu_item WHERE menu_tx_path = '/batida_ponto.php' LIMIT 1");
                $batidaId = $rsBatida ? intval(mysqli_fetch_assoc($rsBatida)["menu_nb_id"] ?? 0) : 0;
                if ($batidaId > 0) {
                    query(
                        "INSERT INTO perfil_menu_item
                            (perfil_nb_id, menu_nb_id, perm_ver, perm_inserir, perm_editar, perm_excluir)
                         SELECT p.perfil_nb_id, ?, 1, 0, 0, 0
                           FROM perfil_menu_item p
                          WHERE p.menu_nb_id = ?
                            AND p.perm_ver = 1
                            AND NOT EXISTS (
                                SELECT 1 FROM perfil_menu_item x
                                 WHERE x.perfil_nb_id = p.perfil_nb_id
                                   AND x.menu_nb_id = ?
                            )",
                        "iii",
                        [$menuId, $batidaId, $menuId]
                    );
                }
            }

            // A visão da equipe nasce liberada para os perfis de gestão/administração.
            // O administrador pode ajustar depois em Cadastros → Perfil de Acesso.
            if ($novo && $menuId > 0 && $item["path"] === "/gamificacao/extrato_equipe.php") {
                query(
                    "INSERT INTO perfil_menu_item
                        (perfil_nb_id, menu_nb_id, perm_ver, perm_inserir, perm_editar, perm_excluir)
                     SELECT pa.perfil_nb_id, ?, 1, 0, 0, 0
                       FROM perfil_acesso pa
                      WHERE pa.perfil_tx_status = 'ativo'
                        AND (pa.perfil_tx_nome LIKE '%ADM%'
                             OR pa.perfil_tx_nome LIKE '%Gest%'
                             OR pa.perfil_tx_nome LIKE '%Administrador%'
                             OR pa.perfil_tx_nome LIKE '%Gerente%')
                        AND NOT EXISTS (
                            SELECT 1 FROM perfil_menu_item x
                             WHERE x.perfil_nb_id = pa.perfil_nb_id
                               AND x.menu_nb_id = ?
                        )",
                    "ii",
                    [$menuId, $menuId]
                );
            }
        }
    }
}
