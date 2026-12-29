<?php
	/* Modo debug
		ini_set("display_errors", 1);
		error_reporting(E_ALL);
	//*/
    /* Endpoints internos de consulta (ex.: contex20/select2.php) só precisam
       do banco; podem rodar em outra versão de PHP que não enxerga a sessão do
       cliente (dev: pastas dos clientes em 8.1 x contex20 em 8.2). Nesses
       endpoints a sessão não pode ser aberta: com session.use_strict_mode um
       id que o PHP não encontra vira sessão nova vazia E UM COOKIE NOVO, o
       que desloga quem está preenchendo a tela. */
    $techpsSemSessao = defined('TECHPS_NO_SESSION') && TECHPS_NO_SESSION;
    if(!$techpsSemSessao && empty(session_id())){
        //Sessão sem limite prático de inatividade: o logout por inatividade fica só na
        //batida_ponto.php (timer de 15s no próprio HTML da tela).
        $lifetime = 12*60*60;
        ini_set('session.gc_maxlifetime', $lifetime);
    }
    if(!$techpsSemSessao && empty(session_id())){
        // Endurecimento do cookie de sessão (aplicado antes de session_start).
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_strict_mode', '1');
        ini_set('session.cookie_httponly', '1');
        ini_set('session.cookie_samesite', 'Lax');
        $httpsSessao = (!empty($_SERVER['HTTPS']) && strtolower(strval($_SERVER['HTTPS'])) !== 'off')
            || strtolower(strval($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
        if ($httpsSessao) {
            ini_set('session.cookie_secure', '1');
        }
        session_start();
    }
    if($techpsSemSessao && !isset($_SESSION)){
        $_SESSION = [];
    }

	
	include_once __DIR__."/load_env.php";
	
	global $_SESSION, $CONTEX, $conn;
	date_default_timezone_set('America/Fortaleza');
	
	$CONTEX['path'] = $_ENV["APP_PATH"].$_ENV["CONTEX_PATH"];
	
	
	// session_cache_limiter("public, no-store");
	
	if(!$techpsSemSessao && isset($_SESSION['user_tx_login']) && !isset($_SESSION['domain'])){
		$_SESSION['domain'] = $CONTEX['path'];
	}

	if(!$techpsSemSessao && !isset($interno) && !isset($_POST['interno'])){
		if(
			(empty($_SESSION['domain']) || $_SESSION['domain'] != $CONTEX['path'])	//Se não há login ou o login é relacionado a outro domínio
		){
			if (defined('WA_API_REQUEST') && WA_API_REQUEST) {
				http_response_code(401);
				header('Content-Type: application/json; charset=utf-8');
				header('Cache-Control: no-store, private');
				echo json_encode(['success' => false, 'message' => 'Não autenticado.'], JSON_UNESCAPED_UNICODE);
				exit;
			}
			$sourcePage = htmlspecialchars(strval($_SERVER["REQUEST_URI"] ?? ''), ENT_QUOTES, 'UTF-8');
			$logoutUrl = htmlspecialchars(strval($_ENV["URL_BASE"] ?? '') . $CONTEX['path'] . "/logout.php", ENT_QUOTES, 'UTF-8');
			echo 
				"<form action='".$logoutUrl."' name='form_logout' method='post'>
					<input name='sourcePage' type='hidden' value='".$sourcePage."'>
				</form>"
			;
			echo "<script>document.form_logout.submit();</script>";
			exit;
		}
	}

	if(!$techpsSemSessao){
		$_SESSION['last_activity'] = time();
	}
	
	//CONEXÃO BASE DE DADOS{
		$dbHost = $_ENV["DB_HOST"] ?? getenv("DB_HOST");
		$dbUser = $_ENV["DB_USER"] ?? getenv("DB_USER");
		$dbPass = $_ENV["DB_PASSWORD"] ?? getenv("DB_PASSWORD");
		$dbName = $_ENV["DB_NAME"] ?? getenv("DB_NAME");

		$conn = mysqli_connect(
			$dbHost,
			$dbUser,
			$dbPass,
			$dbName
		) or die("Connection failed: ".mysqli_connect_error());
		$conn->set_charset("utf8mb4");
	//}
	
    // INICIALIZAÇÃO DE TABELAS (GARANTE A ESTRUTURA PARA CLIENTES NOVOS)

    /* As migrações abaixo rodam a cada acesso. Como o mysqli está em modo de exceção,
       um "SHOW COLUMNS" numa tabela que ainda não existe derrubava o sistema inteiro
       com Fatal error. Estas funções fazem a migração só quando a tabela existe, e
       criam o que falta — nenhum cliente fica sem entrar por causa de estrutura. */
    if (!function_exists("bancoTabelaExiste")) {
        function bancoTabelaExiste($conn, string $tabela): bool {
            $rs = @mysqli_query($conn, "SHOW TABLES LIKE '".mysqli_real_escape_string($conn, $tabela)."'");
            return ($rs instanceof mysqli_result) && mysqli_num_rows($rs) > 0;
        }
    }

    if (!function_exists("bancoColunaExiste")) {
        function bancoColunaExiste($conn, string $tabela, string $coluna): bool {
            if (!bancoTabelaExiste($conn, $tabela)) {
                return false;
            }
            $rs = @mysqli_query($conn, "SHOW COLUMNS FROM `{$tabela}` LIKE '".mysqli_real_escape_string($conn, $coluna)."'");
            return ($rs instanceof mysqli_result) && mysqli_num_rows($rs) > 0;
        }
    }

    if (!function_exists("bancoCriarTabela")) {
        /* Cria a tabela. Se o banco recusar por causa de uma chave estrangeira
           (alvo MyISAM, tabela da base ausente, tipo diferente), cria sem as chaves
           em vez de abortar o acesso — a tabela existir é o que importa. */
        function bancoCriarTabela($conn, string $sql): bool {
            if (@mysqli_query($conn, $sql)) {
                return true;
            }
            $erro = mysqli_error($conn);
            $semChaves = preg_replace(
                '/,\s*(CONSTRAINT\s+`?\w+`?\s+)?FOREIGN KEY\s*\([^)]*\)\s*REFERENCES\s*`?\w+`?\s*\([^)]*\)(\s*ON DELETE\s+[A-Z ]+)?(\s*ON UPDATE\s+[A-Z ]+)?/i',
                '',
                $sql
            );
            if ($semChaves !== $sql && @mysqli_query($conn, $semChaves)) {
                error_log("[conecta] tabela criada sem chaves estrangeiras: ".$erro);
                return true;
            }
            error_log("[conecta] nao foi possivel criar tabela: ".$erro);
            return false;
        }
    }

    // A partir daqui as falhas de estrutura só vão para o log: uma tabela que não
    // pode ser criada não pode mais derrubar o sistema com Fatal error.
    mysqli_report(MYSQLI_REPORT_OFF);

    if (!function_exists("bancoGarantirColuna")) {
        /** Cria a coluna se a tabela existir e a coluna faltar. Devolve true se criou. */
        function bancoGarantirColuna($conn, string $tabela, string $coluna, string $definicao): bool {
            if (!bancoTabelaExiste($conn, $tabela) || bancoColunaExiste($conn, $tabela, $coluna)) {
                return false;
            }
            return (bool) @mysqli_query($conn, "ALTER TABLE `{$tabela}` ADD COLUMN {$coluna} {$definicao}");
        }
    }


    // Solicitações de ajuste de ponto (a tela de ajuste criava a tabela só quando era
    // aberta; quem entrava antes dela batia num Fatal error nas migrações abaixo).
    bancoCriarTabela($conn, "CREATE TABLE IF NOT EXISTS solicitacoes_ajuste (
        id INT AUTO_INCREMENT PRIMARY KEY,
        id_motorista INT NOT NULL,
        data_ajuste DATE NOT NULL,
        hora_ajuste TIME NOT NULL,
        id_macro INT NOT NULL,
        id_motivo INT NOT NULL,
        justificativa TEXT NULL,
        status VARCHAR(20) DEFAULT 'rascunho',
        data_solicitacao DATETIME NOT NULL,
        id_usuario_solicitante INT NOT NULL,
        cargo_usuario VARCHAR(100) NULL,
        setor_usuario VARCHAR(100) NULL,
        subsetor_usuario VARCHAR(100) NULL,
        data_decisao DATETIME NULL,
        id_superior INT NULL,
        justificativa_gestor TEXT NULL,
        data_visualizacao DATETIME NULL,
        data_envio_documento DATETIME NULL,
        id_instancia_documento INT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;");

    // Módulo de documentos: as três tabelas só nasciam ao rodar
    // documentos/setup_documentos.php na mão. Onde as chaves estrangeiras não puderem
    // ser criadas, a tabela nasce sem elas (bancoCriarTabela cuida disso).
    {
        @bancoCriarTabela($conn, "CREATE TABLE IF NOT EXISTS camp_documento_modulo (
            camp_nb_id INT(11) AUTO_INCREMENT PRIMARY KEY,
            camp_nb_tipo_doc INT(11) NOT NULL,
            camp_tx_label VARCHAR(255) NOT NULL,
            camp_tx_tipo ENUM('texto_curto', 'texto_longo', 'data', 'selecao', 'usuario', 'setor', 'number') NOT NULL,
            camp_tx_opcoes TEXT DEFAULT NULL,
            camp_nb_ordem INT(11) DEFAULT 0,
            camp_tx_obrigatorio ENUM('sim', 'nao') DEFAULT 'nao',
            camp_tx_placeholder VARCHAR(255) DEFAULT NULL,
            camp_tx_status ENUM('ativo', 'inativo') DEFAULT 'ativo',
            FOREIGN KEY (camp_nb_tipo_doc) REFERENCES tipos_documentos(tipo_nb_id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8;");

        @bancoCriarTabela($conn, "CREATE TABLE IF NOT EXISTS inst_documento_modulo (
            inst_nb_id INT(11) AUTO_INCREMENT PRIMARY KEY,
            inst_nb_tipo_doc INT(11) NOT NULL,
            inst_nb_user INT(11) NOT NULL,
            inst_dt_criacao DATETIME DEFAULT CURRENT_TIMESTAMP,
            inst_tx_status ENUM('ativo', 'inativo') DEFAULT 'ativo',
            FOREIGN KEY (inst_nb_tipo_doc) REFERENCES tipos_documentos(tipo_nb_id) ON DELETE CASCADE,
            FOREIGN KEY (inst_nb_user) REFERENCES user(user_nb_id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8;");

        @bancoCriarTabela($conn, "CREATE TABLE IF NOT EXISTS valo_documento_modulo (
            valo_nb_id INT(11) AUTO_INCREMENT PRIMARY KEY,
            valo_nb_instancia INT(11) NOT NULL,
            valo_nb_campo INT(11) NOT NULL,
            valo_tx_valor TEXT DEFAULT NULL,
            valo_tx_status ENUM('ativo', 'inativo') DEFAULT 'ativo',
            FOREIGN KEY (valo_nb_instancia) REFERENCES inst_documento_modulo(inst_nb_id) ON DELETE CASCADE,
            FOREIGN KEY (valo_nb_campo) REFERENCES camp_documento_modulo(camp_nb_id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8;");
    }

    // Tabela Principal de RFIDs
    bancoCriarTabela($conn, "CREATE TABLE IF NOT EXISTS rfids (
        rfids_nb_id INT(11) AUTO_INCREMENT PRIMARY KEY,
        rfids_tx_uid VARCHAR(255) NOT NULL UNIQUE,
        rfids_nb_user_id INT(11) DEFAULT NULL,
        rfids_tx_status ENUM('ativo', 'disponivel', 'excluido') DEFAULT 'disponivel',
        rfids_tx_motivo_exclusao VARCHAR(100) DEFAULT NULL,
        rfids_tx_descricao TEXT,
        rfid_dt_created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    );");

    // Tabela de Log de Auditoria (Já nasce com os nomes de colunas novos)
    bancoCriarTabela($conn, "CREATE TABLE IF NOT EXISTS rfids_log (
        rlog_nb_id INT(11) AUTO_INCREMENT PRIMARY KEY,
        rlog_nb_rfid_id INT(11) NOT NULL,
        rlog_tx_acao VARCHAR(50) NOT NULL,
        rlog_tx_status_anterior VARCHAR(20) DEFAULT NULL,
        rlog_tx_status_novo VARCHAR(20) DEFAULT NULL,
        rlog_nb_user_anterior INT(11) DEFAULT NULL,
        rlog_nb_user_novo INT(11) DEFAULT NULL,
        rlog_tx_motivo TEXT DEFAULT NULL,
        rlog_nb_user_atualiza INT(11) NOT NULL,
        rlog_dt_data DATETIME DEFAULT CURRENT_TIMESTAMP
    );");
    
    // Migração Segura da tabela RFIDs
    if (bancoTabelaExiste($conn, "rfids") && !bancoColunaExiste($conn, "rfids", "rfids_tx_motivo_exclusao")) {
        
        // Passo 1: Cria a nova coluna para guardar a justificativa
        mysqli_query($conn, "ALTER TABLE rfids ADD COLUMN rfids_tx_motivo_exclusao VARCHAR(100) DEFAULT NULL AFTER rfids_tx_status;");
        
        // Passo 2: SALVA OS DADOS! Se estava 'perdido', o motivo vira 'perdido' e o status vira 'excluido'.
        mysqli_query($conn, "UPDATE rfids 
                             SET rfids_tx_motivo_exclusao = rfids_tx_status, 
                                 rfids_tx_status = 'excluido' 
                             WHERE rfids_tx_status IN ('bloqueado', 'perdido', 'quebrado');");
        
        // Passo 3: Com os dados a salvo, restringe o ENUM para o novo padrão do sistema
        mysqli_query($conn, "ALTER TABLE rfids MODIFY COLUMN rfids_tx_status ENUM('ativo', 'disponivel', 'excluido') DEFAULT 'disponivel';");
    };

    // 2. Tabela rfids_log: Atualiza entidade_anterior para user_anterior
    if (bancoColunaExiste($conn, "rfids_log", "rlog_nb_entidade_anterior")) {
        mysqli_query($conn, "ALTER TABLE rfids_log CHANGE rlog_nb_entidade_anterior rlog_nb_user_anterior INT(11) DEFAULT NULL;");
    };

    // 3. Tabela rfids_log: Atualiza entidade_nova para user_novo
    if (bancoColunaExiste($conn, "rfids_log", "rlog_nb_entidade_nova")) {
        mysqli_query($conn, "ALTER TABLE rfids_log CHANGE rlog_nb_entidade_nova rlog_nb_user_novo INT(11) DEFAULT NULL;");
    };

    // Migração da tabela de ajustes: chave de lote para agrupar um unico PDF por envio.
    if (bancoTabelaExiste($conn, "solicitacoes_ajuste") && !bancoColunaExiste($conn, "solicitacoes_ajuste", "data_envio_documento")) {
        mysqli_query($conn, "ALTER TABLE solicitacoes_ajuste ADD COLUMN data_envio_documento DATETIME NULL AFTER data_visualizacao;");
    };

    // Migração da tabela de instancias de documento: suporte ao vinculo por entidade e data de referencia.
    if (bancoTabelaExiste($conn, "inst_documento_modulo") && !bancoColunaExiste($conn, "inst_documento_modulo", "inst_nb_entidade")) {
        mysqli_query($conn, "ALTER TABLE inst_documento_modulo ADD COLUMN inst_nb_entidade INT NULL AFTER inst_nb_user;");
    };

    if (bancoTabelaExiste($conn, "inst_documento_modulo") && !bancoColunaExiste($conn, "inst_documento_modulo", "inst_tx_data_referencia")) {
        mysqli_query($conn, "ALTER TABLE inst_documento_modulo ADD COLUMN inst_tx_data_referencia DATE NULL AFTER inst_nb_entidade;");
    };

    // Migração da tabela tipos_documentos: cabeçalho, rodapé e logo usados na geração de PDF
    $__checkTiposDoc = mysqli_query($conn, "SHOW TABLES LIKE 'tipos_documentos'");
    if ($__checkTiposDoc && mysqli_num_rows($__checkTiposDoc) > 0) {
        $__colTiposDoc = [
            "tipo_tx_logo" => "VARCHAR(255) DEFAULT NULL",
            "tipo_tx_cabecalho" => "TEXT DEFAULT NULL",
            "tipo_tx_rodape" => "TEXT DEFAULT NULL",
            "tipo_tx_ativo" => "ENUM('sim','nao') NOT NULL DEFAULT 'nao'"
        ];
        foreach ($__colTiposDoc as $__col => $__tipo) {
            if (bancoTabelaExiste($conn, "tipos_documentos") && !bancoColunaExiste($conn, "tipos_documentos", $__col)) {
                @mysqli_query($conn, "ALTER TABLE tipos_documentos ADD COLUMN {$__col} {$__tipo}");
            }
        }
    };

    // Migração da tabela documento_funcionario: registro da visualização dos documentos
    // notificados (quando o funcionário abre/confirma a leitura para auditoria).
    if (bancoTabelaExiste($conn, "documento_funcionario") && !bancoColunaExiste($conn, "documento_funcionario", "docu_tx_visualizado")) {
        mysqli_query($conn, "ALTER TABLE documento_funcionario ADD COLUMN docu_tx_visualizado ENUM('sim','nao') NOT NULL DEFAULT 'nao' AFTER docu_tx_assinado");
    }
    if (bancoTabelaExiste($conn, "documento_funcionario") && !bancoColunaExiste($conn, "documento_funcionario", "docu_tx_dataVisualizacao")) {
        mysqli_query($conn, "ALTER TABLE documento_funcionario ADD COLUMN docu_tx_dataVisualizacao DATETIME NULL AFTER docu_tx_visualizado");
    }

    // Migração da tabela parametro: coluna para abonar feriados automaticamente na escala
    if (bancoTabelaExiste($conn, "parametro") && !bancoColunaExiste($conn, "parametro", "para_tx_abonarFeriadoEscala")) {
        mysqli_query($conn, "ALTER TABLE parametro ADD COLUMN para_tx_abonarFeriadoEscala ENUM('sim','nao') NOT NULL DEFAULT 'nao' COMMENT 'Abonar automaticamente feriados na escala'");
    };

    // Migração da tabela celular: o cadastro de ativos permite celular sem responsável,
    // então a coluna de entidade precisa aceitar NULL.
    if (bancoTabelaExiste($conn, "celular") && bancoColunaExiste($conn, "celular", "celu_nb_entidade")) {
        $__celularNulo = @mysqli_query(
            $conn,
            "SELECT IS_NULLABLE FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = 'celular'
               AND COLUMN_NAME = 'celu_nb_entidade'"
        );
        $__celularNuloRow = ($__celularNulo instanceof mysqli_result) ? mysqli_fetch_assoc($__celularNulo) : null;
        if (!empty($__celularNuloRow) && strtoupper(strval($__celularNuloRow["IS_NULLABLE"] ?? "NO")) === "NO") {
            if (!@mysqli_query($conn, "ALTER TABLE celular MODIFY COLUMN celu_nb_entidade INT(11) NULL DEFAULT NULL")) {
                error_log("[conecta] nao foi possivel permitir NULL em celular.celu_nb_entidade: " . mysqli_error($conn));
            }
        }
    }

    // Migração da tabela celular: novos campos do cadastro de ativos (termo de responsabilidade).
    foreach ([
        "celu_tx_tipo"              => "VARCHAR(50) NULL",
        "celu_tx_marca"             => "VARCHAR(100) NULL",
        "celu_tx_modelo"            => "VARCHAR(100) NULL",
        "celu_tx_imei2"             => "VARCHAR(50) NULL",
        "celu_tx_numeroSerie"       => "VARCHAR(100) NULL",
        "celu_tx_numero2"           => "VARCHAR(20) NULL",
        "celu_tx_acessorios"        => "VARCHAR(255) NULL",
        "celu_tx_acessoriosOutros"  => "VARCHAR(255) NULL",
        "celu_tx_aplicativos"       => "VARCHAR(255) NULL",
        "celu_tx_aplicativosOutros" => "VARCHAR(255) NULL",
        "celu_tx_estadoConservacao" => "VARCHAR(50) NULL",
        "celu_tx_observacoes"       => "TEXT NULL",
        "celu_tx_valorEstimado"     => "VARCHAR(30) NULL",
        "celu_dt_dataEntrega"       => "DATE NULL",
        // Vínculo do equipamento com um modelo de termo (módulo documentos/termos).
        // O vínculo é feito na tela de Cadastro de Celulares; na geração do termo os
        // campos do equipamento são preenchidos com os dados deste aparelho.
        "celu_nb_modelo_termo"      => "INT NULL",
    ] as $__colCelular => $__tipoCelular) {
        bancoGarantirColuna($conn, "celular", $__colCelular, $__tipoCelular);
    }

    // Migração da tabela celular: controle gerencial de aparelhos (status, devolução, auditoria).
    foreach ([
        "celu_tx_status"          => "ENUM('disponivel','em_uso','devolvido','extraviado','manutencao','descartado') NOT NULL DEFAULT 'disponivel'",
        "celu_dt_dataDevolucao"   => "DATE NULL",
        "celu_tx_motivo_status"   => "VARCHAR(255) NULL",
    ] as $__colCelStatus => $__tipoCelStatus) {
        bancoGarantirColuna($conn, "celular", $__colCelStatus, $__tipoCelStatus);
    }
    if (bancoTabelaExiste($conn, "celular") && bancoColunaExiste($conn, "celular", "celu_tx_status") && bancoColunaExiste($conn, "celular", "celu_nb_entidade")) {
        @mysqli_query($conn, "UPDATE celular SET celu_tx_status = 'em_uso' WHERE celu_tx_status = 'disponivel' AND celu_nb_entidade IS NOT NULL AND celu_nb_entidade > 0");
    }

    // Tabela N:N: um aparelho pode ter vários termos vinculados.
    bancoCriarTabela($conn, "CREATE TABLE IF NOT EXISTS celular_termo (
        cetm_nb_id INT AUTO_INCREMENT PRIMARY KEY,
        cetm_nb_celular INT NOT NULL,
        cetm_nb_modelo INT NOT NULL,
        cetm_dt_dataCadastro DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uk_celular_modelo (cetm_nb_celular, cetm_nb_modelo),
        KEY idx_celular (cetm_nb_celular),
        KEY idx_modelo (cetm_nb_modelo)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
    // Migração: copia vínculo único existente para a nova tabela.
    if (bancoTabelaExiste($conn, "celular") && bancoTabelaExiste($conn, "celular_termo") && bancoColunaExiste($conn, "celular", "celu_nb_modelo_termo")) {
        @mysqli_query($conn, "INSERT IGNORE INTO celular_termo (cetm_nb_celular, cetm_nb_modelo) SELECT celu_nb_id, celu_nb_modelo_termo FROM celular WHERE celu_nb_modelo_termo IS NOT NULL AND celu_nb_modelo_termo > 0");
    }

    // Tabela de auditoria de movimentações de aparelhos (padrão rfids_log).
    bancoCriarTabela($conn, "CREATE TABLE IF NOT EXISTS celular_movimentacao (
        movi_nb_id INT AUTO_INCREMENT PRIMARY KEY,
        movi_nb_celular INT NOT NULL,
        movi_nb_entidade_anterior INT NULL,
        movi_nb_entidade_novo INT NULL,
        movi_tx_status_anterior VARCHAR(30) NULL,
        movi_tx_status_novo VARCHAR(30) NULL,
        movi_tx_motivo TEXT NULL,
        movi_nb_user INT NOT NULL,
        movi_dt_data DATETIME DEFAULT CURRENT_TIMESTAMP,
        KEY idx_celular (movi_nb_celular),
        KEY idx_data (movi_dt_data)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

    // Migração da tabela endosso: colunas necessárias para o cadastro atual
    if (bancoTabelaExiste($conn, "endosso") && !bancoColunaExiste($conn, "endosso", "endo_tx_nome")) {
        mysqli_query($conn, "ALTER TABLE endosso ADD COLUMN endo_tx_nome VARCHAR(255) NULL AFTER endo_nb_entidade");
    };
    if (bancoTabelaExiste($conn, "endosso") && !bancoColunaExiste($conn, "endosso", "endo_nb_empresa")) {
        mysqli_query($conn, "ALTER TABLE endosso ADD COLUMN endo_nb_empresa INT NULL AFTER endo_tx_nome");
    };
    if (bancoTabelaExiste($conn, "endosso") && !bancoColunaExiste($conn, "endosso", "endo_tx_pontos")) {
        mysqli_query($conn, "ALTER TABLE endosso ADD COLUMN endo_tx_pontos LONGTEXT NULL AFTER endo_tx_max50APagar");
    };
    if (bancoTabelaExiste($conn, "endosso") && !bancoColunaExiste($conn, "endosso", "totalResumo")) {
        mysqli_query($conn, "ALTER TABLE endosso ADD COLUMN totalResumo LONGTEXT NULL AFTER endo_tx_pontos");
    };
    // Migração da tabela endosso: auditoria da exclusão (soft delete).
    bancoGarantirColuna($conn, "endosso", "endo_tx_dataExclusao", "DATETIME NULL");
    bancoGarantirColuna($conn, "endosso", "endo_tx_justificativaExclusao", "TEXT NULL");
    bancoGarantirColuna($conn, "endosso", "endo_nb_userExclusao", "INT NULL");

    // Migração da tabela empresa: período personalizado de fechamento do endosso.
    bancoGarantirColuna($conn, "empresa", "empr_tx_periodoAtivo", "ENUM('sim','nao') NOT NULL DEFAULT 'nao'");
    bancoGarantirColuna($conn, "empresa", "empr_nb_periodoDiaInicio", "TINYINT UNSIGNED NULL");
    bancoGarantirColuna($conn, "empresa", "empr_nb_periodoDiaFim", "TINYINT UNSIGNED NULL");
    bancoGarantirColuna($conn, "empresa", "empr_dt_inicioPeriodoPersonalizado", "DATE NULL");

    // Migração da tabela endosso: período de referência, snapshot dos limites e tipo (final/prévia).
    bancoGarantirColuna($conn, "endosso", "endo_tx_periodoRef", "DATE NULL");
    bancoGarantirColuna($conn, "endosso", "endo_tx_periodoInicio", "DATE NULL");
    bancoGarantirColuna($conn, "endosso", "endo_tx_periodoFim", "DATE NULL");
    bancoGarantirColuna($conn, "endosso", "endo_tx_tipo", "ENUM('final','parcial') NOT NULL DEFAULT 'final'");
    bancoGarantirColuna($conn, "endosso", "endo_nb_consolidadoEm", "INT NULL");
    // A competencia de referencia passou a ser o mes de fechamento (fim do periodo).
    // Ajusta registros personalizados gravados antes dessa regra.
    if (bancoTabelaExiste($conn, "endosso") && bancoColunaExiste($conn, "endosso", "endo_tx_periodoRef") && bancoColunaExiste($conn, "endosso", "endo_tx_periodoFim")) {
        @mysqli_query($conn, "UPDATE endosso
            SET endo_tx_periodoRef = DATE_FORMAT(endo_tx_periodoFim, '%Y-%m-01'),
                endo_tx_mes = DATE_FORMAT(endo_tx_periodoFim, '%Y-%m-01')
            WHERE endo_tx_periodoRef IS NOT NULL
              AND endo_tx_periodoFim IS NOT NULL
              AND endo_tx_periodoRef <> DATE_FORMAT(endo_tx_periodoFim, '%Y-%m-01')");
    }

    // Migração da tabela entidade: aumentar o tamanho do saldo de horas para varchar(15)
    $checkBancoCol = bancoTabelaExiste($conn, "entidade")
        ? mysqli_query($conn, "SHOW COLUMNS FROM entidade LIKE 'enti_tx_banco'")
        : null;
    if ($checkBancoCol && $row = mysqli_fetch_assoc($checkBancoCol)) {
        if ($row['Type'] === 'varchar(8)') {
            mysqli_query($conn, "ALTER TABLE entidade MODIFY COLUMN enti_tx_banco VARCHAR(15) DEFAULT '00:00';");
        }
    }

    // Migração da tabela entidade: colunas de responsável (usadas por assinatura/governança
    // e pelo e-mail/acompanhamento de chamados de suporte pelo responsável do funcionário).
    foreach ([
        "enti_respSetor_id"      => "INT NULL",
        "enti_respCargo_id"      => "INT NULL",
        "enti_respSetor_ids"     => "TEXT NULL",
        "enti_respCargo_ids"     => "TEXT NULL",
        "enti_respFuncionario_id"  => "INT NULL",
        "enti_respFuncionario_ids" => "TEXT NULL",
    ] as $__respCol => $__respTipo) {
        if (bancoTabelaExiste($conn, "entidade") && !bancoColunaExiste($conn, "entidade", $__respCol)) {
            mysqli_query($conn, "ALTER TABLE entidade ADD COLUMN {$__respCol} {$__respTipo}");
        }
    }

    // Migração da tabela perfil_acesso: coluna pra esconder o campo de salário do
    // funcionário para quem estiver incluído em perfis marcados com essa opção.
    if (bancoTabelaExiste($conn, "perfil_acesso") && !bancoColunaExiste($conn, "perfil_acesso", "perfil_tx_esconderSalario")) {
        mysqli_query($conn, "ALTER TABLE perfil_acesso ADD COLUMN perfil_tx_esconderSalario ENUM('sim','nao') NOT NULL DEFAULT 'nao'");
    };

    // Migração da tabela perfil_acesso: flag que libera o mês corrente completo no espelho
    // de ponto do próprio funcionário. Sem a flag, valem as últimas 48 horas (somente leitura).
    if (bancoTabelaExiste($conn, "perfil_acesso") && !bancoColunaExiste($conn, "perfil_acesso", "perfil_tx_espelhoMes")) {
        mysqli_query($conn, "ALTER TABLE perfil_acesso ADD COLUMN perfil_tx_espelhoMes ENUM('sim','nao') NOT NULL DEFAULT 'nao'");
    };

    // Migração da tabela perfil_acesso: flag que libera o perfil para registrar ponto
    // pelo totem de biometria facial.
    if (bancoTabelaExiste($conn, "perfil_acesso") && !bancoColunaExiste($conn, "perfil_acesso", "perfil_tx_pontoFacial")) {
        mysqli_query($conn, "ALTER TABLE perfil_acesso ADD COLUMN perfil_tx_pontoFacial ENUM('sim','nao') NOT NULL DEFAULT 'nao'");
    };

    // Migração da tabela ponto: distância facial apurada no registro pelo totem (auditoria).
    bancoGarantirColuna($conn, "ponto", "pont_tx_faceDistancia", "DECIMAL(6,4) NULL");

    // Migração da tabela parametro: janela de almoço usada pelo totem facial automático.
    // Dentro da janela (e sem almoço na jornada) o totem registra Início Almoço; fora dela
    // registra Fim Jornada.
    bancoGarantirColuna($conn, "parametro", "para_tx_almocoInicio", "TIME NULL DEFAULT '11:00:00'");
    bancoGarantirColuna($conn, "parametro", "para_tx_almocoFim", "TIME NULL DEFAULT '14:00:00'");

    // Migração da tabela parametro: habilita abrir nova jornada mesmo com a jornada do dia
    // anterior em aberto (padrão: nao). O bloqueio do MESMO DIA continua valendo sempre.
    bancoGarantirColuna($conn, "parametro", "para_tx_permitirNovaJornadaDiaAnterior", "ENUM('sim','nao') NOT NULL DEFAULT 'nao'");

    // Migração da tabela parametro: o padrão de "permitir nova jornada" passou de "sim"
    // para "nao". O cadastro sempre envia o valor escolhido; isto ajusta apenas o DEFAULT
    // das bases que receberam a coluna com o padrão antigo.
    if (bancoTabelaExiste($conn, "parametro")) {
        $__paramNovaJornadaDefault = @mysqli_query($conn, "SELECT COLUMN_DEFAULT FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'parametro'
              AND COLUMN_NAME = 'para_tx_permitirNovaJornadaDiaAnterior'");
        $__paramNovaJornadaDefaultRow = ($__paramNovaJornadaDefault instanceof mysqli_result) ? mysqli_fetch_assoc($__paramNovaJornadaDefault) : null;
        $__paramNovaJornadaDefaultAtual = strtolower(trim(strval($__paramNovaJornadaDefaultRow["COLUMN_DEFAULT"] ?? ""), "'\""));
        if ($__paramNovaJornadaDefaultAtual === "sim") {
            @mysqli_query($conn, "ALTER TABLE parametro MODIFY COLUMN para_tx_permitirNovaJornadaDiaAnterior ENUM('sim','nao') NOT NULL DEFAULT 'nao'");
        }
    }

    // Migração da tabela parametro: flag para manter a espera acima de 2h como espera,
    // sem converter em repouso, quando o ADI 5322 estiver habilitado. Padrão: nao (regra normal).
    bancoGarantirColuna($conn, "parametro", "para_tx_naoConverterEsperaEmRepouso", "ENUM('sim','nao') NOT NULL DEFAULT 'nao'");

    // Migração da tabela parametro: lembrete visual de jornada próxima do limite.
    // Não altera nenhuma regra de cálculo/não conformidade; apenas exibe um sino no espelho.
    bancoGarantirColuna($conn, "parametro", "para_tx_lembreteJornada", "ENUM('sim','nao') NOT NULL DEFAULT 'nao'");
    bancoGarantirColuna($conn, "parametro", "para_tx_lembreteJornadaTempo", "VARCHAR(5) NULL DEFAULT NULL");

    // Migração da tabela parametro: flag "Almoço pré assinalado". Com ela ligada, o
    // funcionário registra apenas Entrada e Fim Jornada e o almoço entra automático.
    bancoGarantirColuna($conn, "parametro", "para_tx_almocoPreAssinalado", "ENUM('sim','nao') NOT NULL DEFAULT 'nao'");

    // Migração da tabela parametro: exigência de jornada contínua mínima (6h) para o almoço
    // pré assinalado. Com a flag ligada (padrão), o almoço automático só é lançado no Fim
    // Jornada se a jornada contínua (Entrada até a batida) tiver cumprido 6 horas.
    bancoGarantirColuna($conn, "parametro", "para_tx_almocoPreJornada6h", "ENUM('sim','nao') NOT NULL DEFAULT 'sim'");

    // Tabela unica de logs do sistema (multi-modulo). Substitui os arquivos de log
    // (ex.: documentos/termos/logs/*.txt) por persistencia em banco.
    bancoCriarTabela($conn, "CREATE TABLE IF NOT EXISTS log_sistema (
        log_nb_id BIGINT AUTO_INCREMENT PRIMARY KEY,
        log_tx_modulo VARCHAR(50) NOT NULL,
        log_tx_evento VARCHAR(100) NOT NULL,
        log_tx_nivel ENUM('debug','info','warning','error','critical') NOT NULL DEFAULT 'info',
        log_tx_detalhe LONGTEXT NULL,
        log_tx_extra LONGTEXT NULL,
        log_nb_usuario INT NULL,
        log_tx_login VARCHAR(150) NULL,
        log_tx_ip VARCHAR(64) NULL,
        log_tx_origem VARCHAR(255) NULL,
        log_tx_recurso_tipo VARCHAR(50) NULL,
        log_nb_recurso INT NULL,
        log_tx_metodo VARCHAR(10) NULL,
        log_tx_uri VARCHAR(500) NULL,
        log_tx_user_agent VARCHAR(255) NULL,
        log_tx_session VARCHAR(128) NULL,
        log_tx_dataCadastro DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_modulo (log_tx_modulo),
        KEY idx_evento (log_tx_evento),
        KEY idx_nivel (log_tx_nivel),
        KEY idx_usuario (log_nb_usuario),
        KEY idx_data (log_tx_dataCadastro),
        KEY idx_modulo_data (log_tx_modulo, log_tx_dataCadastro)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
    // Migração da tabela parametro: flag para registrar o horário do almoço sem gerar
    // alerta de não conformidade (independente do tempo de almoço). Quando ligada, o
    // sistema apenas registra o almoço no espelho, sem alerta. Padrão: nao (fluxo normal).
    bancoGarantirColuna($conn, "parametro", "para_tx_almocoSemAlerta", "ENUM('sim','nao') NOT NULL DEFAULT 'nao'");
    // Migração da tabela parametro: regra de faltas nao justificadas.
    // A falta abate das horas 50% a receber; a sobra pode abater o saldo de horas
    // (padrao sim) ou virar saldo negativo (padrao sim). Regra geral desligada = perdao.
    bancoGarantirColuna($conn, "parametro", "para_tx_faltaNegativa", "ENUM('sim','nao') NOT NULL DEFAULT 'sim'");
    bancoGarantirColuna($conn, "parametro", "para_tx_faltaDescontaSaldo", "ENUM('sim','nao') NOT NULL DEFAULT 'sim'");
    // Criação da tabela feriado_funcionario se não existir
    bancoCriarTabela($conn, "CREATE TABLE IF NOT EXISTS feriado_funcionario (
        fefi_nb_id INT AUTO_INCREMENT PRIMARY KEY,
        fefi_tx_nome VARCHAR(255) NOT NULL,
        fefi_tx_data DATE NOT NULL,
        fefi_nb_entidade INT NOT NULL,
        fefi_tx_status VARCHAR(10) DEFAULT 'ativo',
        fefi_nb_userCadastro INT DEFAULT NULL,
        fefi_tx_dataCadastro DATETIME DEFAULT NULL,
        UNIQUE KEY uk_feriado_funcionario_data_entidade (fefi_tx_data, fefi_nb_entidade)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_unicode_ci;");

    // Criação da tabela feriado_parametro se não existir
    bancoCriarTabela($conn, "CREATE TABLE IF NOT EXISTS feriado_parametro (
        feit_nb_id INT AUTO_INCREMENT PRIMARY KEY,
        feit_nb_parametro INT NOT NULL,
        feit_tx_titulo VARCHAR(255) NOT NULL,
        feit_tx_data DATE NOT NULL,
        feit_tx_status VARCHAR(10) DEFAULT 'ativo',
        feit_nb_userCadastro INT DEFAULT NULL,
        feit_tx_dataCadastro DATETIME DEFAULT NULL,
        KEY idx_parametro (feit_nb_parametro),
        KEY idx_data (feit_tx_data)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_unicode_ci;");

    // =====================================================
    // MÓDULO DE TREINAMENTO - Migrações
    // =====================================================

    // Tabela principal de treinamentos
    bancoCriarTabela($conn, "CREATE TABLE IF NOT EXISTS treinamento (
        trei_nb_id INT AUTO_INCREMENT PRIMARY KEY,
        trei_tx_titulo VARCHAR(255) NOT NULL,
        trei_tx_descricao TEXT,
        trei_tx_conteudo_programatico TEXT,
        trei_tx_tipo ENUM('dss','treinamento') DEFAULT 'treinamento',
        trei_tx_tipo_treinamento ENUM('inicial','periodico','eventual') DEFAULT 'eventual',
        trei_tx_tipo_usuario_permitido TEXT,
        trei_tx_url_video VARCHAR(500),
        trei_tx_tipo_video ENUM('youtube','vimeo','upload') DEFAULT 'youtube',
        trei_nb_carga_horaria INT DEFAULT 0,
        trei_nb_dias_validade INT DEFAULT 365,
        trei_tx_thumbnail VARCHAR(500),
        trei_dt_data_publicacao DATETIME,
        trei_dt_data_liberacao DATETIME,
        trei_tx_status ENUM('ativo','inativo') DEFAULT 'ativo',
        trei_nb_obrigatorio TINYINT(1) DEFAULT 0,
        trei_tx_avaliacao_pergunta TEXT,
        trei_tx_avaliacao_opcoes TEXT,
        trei_nb_avaliacao_resposta_correta INT,
        trei_nb_quantidade_questoes_prova INT DEFAULT 5,
        trei_nb_nota_minima_aprovacao INT DEFAULT 70,
        trei_dt_data_cadastro DATETIME,
        trei_dt_data_atualiza DATETIME
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

    // Campo de notificação de novo treinamento (migração segura para tabelas existentes)
    if (bancoTabelaExiste($conn, "treinamento") && !bancoColunaExiste($conn, "treinamento", "trei_tx_gerar_notificacao")) {
        mysqli_query($conn, "ALTER TABLE treinamento ADD COLUMN trei_tx_gerar_notificacao ENUM('sim','nao') NOT NULL DEFAULT 'nao' AFTER trei_tx_status");
    }

    // Máximo de tentativas da avaliação (0 = ilimitado com segurança: 10 tentativas + bloqueio de 1h)
    if (bancoTabelaExiste($conn, "treinamento") && !bancoColunaExiste($conn, "treinamento", "trei_nb_max_tentativas")) {
        mysqli_query($conn, "ALTER TABLE treinamento ADD COLUMN trei_nb_max_tentativas INT NOT NULL DEFAULT 2 AFTER trei_nb_nota_minima_aprovacao");
    }

    // Tabela de materiais de apoio
    bancoCriarTabela($conn, "CREATE TABLE IF NOT EXISTS treinamento_material (
        tram_nb_id INT AUTO_INCREMENT PRIMARY KEY,
        tram_nb_treinamento_id INT NOT NULL,
        tram_tx_nome VARCHAR(255),
        tram_tx_descricao TEXT,
        tram_tx_arquivo VARCHAR(500),
        tram_tx_tipo_arquivo VARCHAR(50),
        tram_nb_tamanho INT,
        tram_nb_ordem INT DEFAULT 0,
        tram_tx_status ENUM('ativo','inativo') DEFAULT 'ativo',
        tram_dt_data_cadastro DATETIME DEFAULT CURRENT_TIMESTAMP,
        KEY idx_treinamento (tram_nb_treinamento_id),
        FOREIGN KEY (tram_nb_treinamento_id) REFERENCES treinamento(trei_nb_id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

    // Tabela de questões (banco de provas)
    bancoCriarTabela($conn, "CREATE TABLE IF NOT EXISTS treinamento_questao (
        treq_nb_id INT AUTO_INCREMENT PRIMARY KEY,
        treq_nb_treinamento_id INT NOT NULL,
        treq_tx_pergunta TEXT NOT NULL,
        treq_tx_opcoes JSON NOT NULL,
        treq_nb_resposta_correta INT NOT NULL,
        treq_nb_ordem INT DEFAULT 0,
        treq_tx_status ENUM('ativo','inativo') DEFAULT 'ativo',
        treq_dt_data_cadastro DATETIME DEFAULT CURRENT_TIMESTAMP,
        KEY idx_treinamento (treq_nb_treinamento_id),
        FOREIGN KEY (treq_nb_treinamento_id) REFERENCES treinamento(trei_nb_id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

    // Tabela de progresso do usuário (já nasce com a estrutura final, incluindo progresso por episódio/série)
    bancoCriarTabela($conn, "CREATE TABLE IF NOT EXISTS treinamento_progresso (
        trepr_nb_id INT AUTO_INCREMENT PRIMARY KEY,
        trepr_nb_usuario_id INT NOT NULL,
        trepr_nb_treinamento_id INT NOT NULL,
        trepr_nb_episodio_id INT NULL,
        trepr_dt_data_inicio DATETIME,
        trepr_nb_tempo_assistido INT DEFAULT 0,
        trepr_nb_porcentagem_assistida DECIMAL(5,2) DEFAULT 0,
        trepr_nb_avaliacao_aprovada TINYINT(1) DEFAULT 0,
        trepr_nb_avaliacao_tentativas INT DEFAULT 0,
        trepr_tx_avaliacao_respostas_json JSON,
        trepr_nb_avaliacao_nota DECIMAL(5,2),
        trepr_dt_data_ultima_avaliacao DATETIME NULL,
        trepr_nb_concluido TINYINT(1) DEFAULT 0,
        trepr_dt_data_conclusao DATETIME,
        trepr_dt_data_cadastro DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uk_usuario_episodio (trepr_nb_usuario_id, trepr_nb_treinamento_id, trepr_nb_episodio_id),
        KEY idx_treinamento (trepr_nb_treinamento_id),
        FOREIGN KEY (trepr_nb_usuario_id) REFERENCES user(user_nb_id) ON DELETE CASCADE,
        FOREIGN KEY (trepr_nb_treinamento_id) REFERENCES treinamento(trei_nb_id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

    // Migração: progresso por episódio (séries) em tabelas já existentes
    if (bancoTabelaExiste($conn, "treinamento_progresso") && !bancoColunaExiste($conn, "treinamento_progresso", "trepr_nb_episodio_id")) {
        mysqli_query($conn, "ALTER TABLE treinamento_progresso ADD COLUMN trepr_nb_episodio_id INT NULL AFTER trepr_nb_treinamento_id");
    }
    // Garante a unique por episódio mesmo que a coluna já existisse sem o índice
    $__checkUkEpisodio = mysqli_query($conn, "SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'treinamento_progresso' AND INDEX_NAME = 'uk_usuario_episodio'");
    if ($__checkUkEpisodio && mysqli_num_rows($__checkUkEpisodio) === 0) {
        mysqli_query($conn, "ALTER TABLE treinamento_progresso ADD UNIQUE KEY uk_usuario_episodio (trepr_nb_usuario_id, trepr_nb_treinamento_id, trepr_nb_episodio_id)");
    }

    // Data da última tentativa de avaliação (para o bloqueio de 1h no modo 0)
    if (bancoTabelaExiste($conn, "treinamento_progresso") && !bancoColunaExiste($conn, "treinamento_progresso", "trepr_dt_data_ultima_avaliacao")) {
        mysqli_query($conn, "ALTER TABLE treinamento_progresso ADD COLUMN trepr_dt_data_ultima_avaliacao DATETIME NULL AFTER trepr_nb_avaliacao_nota");
    }

    // Remover a unique antiga que impede múltiplos registros por treinamento (necessário para séries)
    $__checkUkAntiga = mysqli_query($conn, "SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'treinamento_progresso' AND INDEX_NAME = 'uk_usuario_treinamento'");
    if ($__checkUkAntiga && mysqli_num_rows($__checkUkAntiga) > 0) {
        mysqli_query($conn, "ALTER TABLE treinamento_progresso DROP INDEX uk_usuario_treinamento");
    }

    // Migração: campo série no treinamento
    if (bancoTabelaExiste($conn, "treinamento") && !bancoColunaExiste($conn, "treinamento", "trei_tx_serie")) {
        mysqli_query($conn, "ALTER TABLE treinamento ADD COLUMN trei_tx_serie ENUM('sim','nao') NOT NULL DEFAULT 'nao' AFTER trei_tx_status");
    }

    // Migração: empresas habilitadas por treinamento (JSON de ids; NULL/vazio = todas)
    if (bancoTabelaExiste($conn, "treinamento") && !bancoColunaExiste($conn, "treinamento", "trei_tx_empresas_habilitadas")) {
        mysqli_query($conn, "ALTER TABLE treinamento ADD COLUMN trei_tx_empresas_habilitadas TEXT NULL AFTER trei_tx_tipo_usuario_permitido");
    }

    // Migração: instrutor responsável e criador do treinamento
    if (bancoTabelaExiste($conn, "treinamento") && !bancoColunaExiste($conn, "treinamento", "trei_tx_instrutor_tipo")) {
        mysqli_query($conn, "ALTER TABLE treinamento
            ADD COLUMN trei_tx_instrutor_tipo ENUM('funcionario','externo') NOT NULL DEFAULT 'funcionario' AFTER trei_nb_obrigatorio,
            ADD COLUMN trei_nb_instrutor_entidade_id INT NULL AFTER trei_tx_instrutor_tipo,
            ADD COLUMN trei_tx_instrutor_nome VARCHAR(200) NULL AFTER trei_nb_instrutor_entidade_id,
            ADD COLUMN trei_tx_instrutor_cpf VARCHAR(20) NULL AFTER trei_tx_instrutor_nome,
            ADD COLUMN trei_tx_instrutor_capacitacao VARCHAR(255) NULL AFTER trei_tx_instrutor_cpf,
            ADD COLUMN trei_nb_user_cadastro INT NULL AFTER trei_tx_instrutor_capacitacao,
            ADD COLUMN trei_tx_criador_nome VARCHAR(200) NULL AFTER trei_nb_user_cadastro,
            ADD COLUMN trei_tx_criador_cargo VARCHAR(200) NULL AFTER trei_tx_criador_nome,
            ADD COLUMN trei_tx_criador_setor VARCHAR(200) NULL AFTER trei_tx_criador_cargo");
    }

    // Tabela de episódios (séries de vídeos)
    bancoCriarTabela($conn, "CREATE TABLE IF NOT EXISTS treinamento_episodio (
        trepi_nb_id INT AUTO_INCREMENT PRIMARY KEY,
        trepi_nb_treinamento_id INT NOT NULL,
        trepi_nb_ordem INT NOT NULL DEFAULT 1,
        trepi_tx_titulo VARCHAR(255) NOT NULL,
        trepi_tx_descricao TEXT,
        trepi_tx_url_video VARCHAR(500),
        trepi_tx_tipo_video ENUM('youtube','vimeo','upload') DEFAULT 'youtube',
        trepi_nb_carga_horaria INT DEFAULT 0,
        trepi_nb_nota_minima_aprovacao INT DEFAULT NULL,
        trepi_tx_status ENUM('ativo','inativo') DEFAULT 'ativo',
        trepi_dt_data_cadastro DATETIME DEFAULT CURRENT_TIMESTAMP,
        KEY idx_treinamento (trepi_nb_treinamento_id),
        FOREIGN KEY (trepi_nb_treinamento_id) REFERENCES treinamento(trei_nb_id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

    // Tabela de questões por episódio
    bancoCriarTabela($conn, "CREATE TABLE IF NOT EXISTS treinamento_episodio_questao (
        trepq_nb_id INT AUTO_INCREMENT PRIMARY KEY,
        trepq_nb_episodio_id INT NOT NULL,
        trepq_tx_pergunta TEXT NOT NULL,
        trepq_tx_opcoes JSON NOT NULL,
        trepq_nb_resposta_correta INT NOT NULL,
        trepq_nb_ordem INT DEFAULT 0,
        trepq_tx_status ENUM('ativo','inativo') DEFAULT 'ativo',
        trepq_dt_data_cadastro DATETIME DEFAULT CURRENT_TIMESTAMP,
        KEY idx_episodio (trepq_nb_episodio_id),
        FOREIGN KEY (trepq_nb_episodio_id) REFERENCES treinamento_episodio(trepi_nb_id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

    // Tabela de atribuições (treinamento x usuário)
    bancoCriarTabela($conn, "CREATE TABLE IF NOT EXISTS treinamento_atribuicao (
        treate_nb_id INT AUTO_INCREMENT PRIMARY KEY,
        treate_nb_treinamento_id INT NOT NULL,
        treate_nb_usuario_id INT NOT NULL,
        treate_dt_data_cadastro DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uk_treinamento_usuario (treate_nb_treinamento_id, treate_nb_usuario_id),
        KEY idx_usuario (treate_nb_usuario_id),
        FOREIGN KEY (treate_nb_treinamento_id) REFERENCES treinamento(trei_nb_id) ON DELETE CASCADE,
        FOREIGN KEY (treate_nb_usuario_id) REFERENCES user(user_nb_id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

    // Tabela de logs de auditoria
    bancoCriarTabela($conn, "CREATE TABLE IF NOT EXISTS treinamento_log (
        trelog_nb_id INT AUTO_INCREMENT PRIMARY KEY,
        trelog_nb_treinamento_id INT NOT NULL,
        trelog_nb_usuario_id INT NOT NULL,
        trelog_tx_evento VARCHAR(100),
        trelog_tx_detalhe TEXT,
        trelog_tx_ip VARCHAR(45),
        trelog_tx_user_agent TEXT,
        trelog_dt_data_cadastro DATETIME DEFAULT CURRENT_TIMESTAMP,
        KEY idx_treinamento (trelog_nb_treinamento_id),
        KEY idx_usuario (trelog_nb_usuario_id),
        FOREIGN KEY (trelog_nb_treinamento_id) REFERENCES treinamento(trei_nb_id) ON DELETE CASCADE,
        FOREIGN KEY (trelog_nb_usuario_id) REFERENCES user(user_nb_id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

    // Tabela de bloqueios individuais (usuário desmarcado não vê o treinamento mesmo com perfil)
    bancoCriarTabela($conn, "CREATE TABLE IF NOT EXISTS treinamento_bloqueio (
        trebl_nb_id INT AUTO_INCREMENT PRIMARY KEY,
        trebl_nb_treinamento_id INT NOT NULL,
        trebl_nb_usuario_id INT NOT NULL,
        trebl_dt_data_cadastro DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uk_treinamento_usuario (trebl_nb_treinamento_id, trebl_nb_usuario_id),
        KEY idx_usuario (trebl_nb_usuario_id),
        FOREIGN KEY (trebl_nb_treinamento_id) REFERENCES treinamento(trei_nb_id) ON DELETE CASCADE,
        FOREIGN KEY (trebl_nb_usuario_id) REFERENCES user(user_nb_id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

    // Tabela de mensagens da conversa do treinamento (chat + auditoria)
    bancoCriarTabela($conn, "CREATE TABLE IF NOT EXISTS treinamento_mensagem (
        trem_nb_id INT AUTO_INCREMENT PRIMARY KEY,
        trem_nb_treinamento_id INT NOT NULL,
        trem_nb_usuario_id INT NOT NULL,
        trem_tx_usuario_nome VARCHAR(200),
        trem_tx_usuario_login VARCHAR(100),
        trem_tx_usuario_nivel VARCHAR(50),
        trem_tx_tipo ENUM('texto','audio','imagem') DEFAULT 'texto',
        trem_tx_mensagem TEXT,
        trem_tx_arquivo VARCHAR(300),
        trem_dt_data_cadastro DATETIME DEFAULT CURRENT_TIMESTAMP,
        KEY idx_treinamento (trem_nb_treinamento_id),
        FOREIGN KEY (trem_nb_treinamento_id) REFERENCES treinamento(trei_nb_id) ON DELETE CASCADE,
        FOREIGN KEY (trem_nb_usuario_id) REFERENCES user(user_nb_id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

    // Controle de leitura da conversa por gestor (marca até onde cada gestor visualizou)
    bancoCriarTabela($conn, "CREATE TABLE IF NOT EXISTS treinamento_mensagem_leitura (
        trei_nb_id INT NOT NULL,
        user_nb_id INT NOT NULL,
        trel_nb_ultimo_id_lido INT NOT NULL DEFAULT 0,
        trel_dt_data_leitura DATETIME DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (trei_nb_id, user_nb_id),
        FOREIGN KEY (trei_nb_id) REFERENCES treinamento(trei_nb_id) ON DELETE CASCADE,
        FOREIGN KEY (user_nb_id) REFERENCES user(user_nb_id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

    // Certificados de conclusão (um por treinamento/usuário) gerados automaticamente
    bancoCriarTabela($conn, "CREATE TABLE IF NOT EXISTS treinamento_certificado (
        trece_nb_id INT AUTO_INCREMENT PRIMARY KEY,
        trece_nb_treinamento_id INT NOT NULL,
        trece_nb_usuario_id INT NOT NULL,
        trece_nb_entidade_id INT NULL,
        trece_nb_tipo_documento INT NULL,
        trece_tx_nome_arquivo VARCHAR(255) NULL,
        trece_tx_caminho VARCHAR(500) NULL,
        trece_nb_documento_funcionario INT NULL,
        trece_nb_solicitacao_assinatura INT NULL,
        trece_tx_id_documento VARCHAR(100) NULL,
        trece_tx_codigo_autenticacao VARCHAR(60) NULL,
        trece_tx_status ENUM('gerado','aguardando_assinatura','assinado','erro') DEFAULT 'gerado',
        trece_tx_detalhe TEXT NULL,
        trece_dt_data_conclusao DATETIME NULL,
        trece_dt_data_assinatura DATETIME NULL,
        trece_dt_data_cadastro DATETIME DEFAULT CURRENT_TIMESTAMP,
        trece_dt_data_atualiza DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uk_treinamento_usuario (trece_nb_treinamento_id, trece_nb_usuario_id),
        KEY idx_usuario (trece_nb_usuario_id),
        KEY idx_solicitacao (trece_nb_solicitacao_assinatura)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

    // Ficha funcional pública: código único por funcionário usado no QR Code.
    bancoCriarTabela($conn, "CREATE TABLE IF NOT EXISTS funcionario_ficha_publica (
        ffp_nb_id INT AUTO_INCREMENT PRIMARY KEY,
        ffp_nb_entidade INT NOT NULL,
        ffp_tx_codigo CHAR(10) NOT NULL,
        ffp_tx_status ENUM('ativo','inativo') NOT NULL DEFAULT 'ativo',
        ffp_dt_dataCadastro DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        ffp_nb_userCadastro INT NULL,
        ffp_dt_dataAtualiza DATETIME NULL,
        ffp_nb_userAtualiza INT NULL,
        UNIQUE KEY uk_codigo (ffp_tx_codigo),
        KEY idx_entidade_status (ffp_nb_entidade, ffp_tx_status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

    // Índices de apoio para as consultas da ficha pública (EPIs e treinamentos).
    if (bancoTabelaExiste($conn, "ss_epi_entrega")) {
        $idxFichaEpi = @mysqli_query($conn, "SHOW INDEX FROM ss_epi_entrega WHERE Key_name = 'idx_ficha_colaborador_status'");
        if ($idxFichaEpi && mysqli_num_rows($idxFichaEpi) === 0) {
            @mysqli_query($conn, "ALTER TABLE ss_epi_entrega ADD INDEX idx_ficha_colaborador_status (ss_e_nb_colaborador_id, ss_e_tx_status)");
        }

        $idxFichaEpiItem = @mysqli_query($conn, "SHOW INDEX FROM ss_epi_entrega WHERE Key_name = 'idx_ficha_colaborador_epi'");
        if ($idxFichaEpiItem && mysqli_num_rows($idxFichaEpiItem) === 0) {
            @mysqli_query($conn, "ALTER TABLE ss_epi_entrega ADD INDEX idx_ficha_colaborador_epi (ss_e_nb_colaborador_id, ss_e_nb_epi_id, ss_e_tx_variacao)");
        }
    }

    if (bancoTabelaExiste($conn, "user")) {
        $idxFichaUser = @mysqli_query($conn, "SHOW INDEX FROM user WHERE Key_name = 'idx_ficha_entidade'");
        if ($idxFichaUser && mysqli_num_rows($idxFichaUser) === 0) {
            @mysqli_query($conn, "ALTER TABLE user ADD INDEX idx_ficha_entidade (user_nb_entidade)");
        }
    }

    // Fim da estrutura: o restante do sistema volta a reportar erros de SQL.
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

    // =====================================================
    // PADRÕES DE GRID (3 por usuário, aplicados em todos os grids)
    // =====================================================

    function grid_ensure_padroes(int $userId): void {
        global $conn;
        if ($userId <= 0) return;
        $existe = mysqli_query($conn, "SHOW TABLES LIKE 'grid_user_padrao'");
        if (mysqli_num_rows($existe) == 0) {
            bancoCriarTabela($conn, "CREATE TABLE IF NOT EXISTS grid_user_padrao (
                gup_nb_id INT AUTO_INCREMENT PRIMARY KEY,
                gup_nb_user INT NOT NULL,
                gup_nb_ordem TINYINT NOT NULL DEFAULT 1,
                gup_tx_nome VARCHAR(100) NOT NULL,
                gup_tx_configs LONGTEXT NOT NULL,
                gup_tx_ativo ENUM('sim','nao') NOT NULL DEFAULT 'nao',
                gup_dt_dataAtualiza DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY unique_user_ordem (gup_nb_user, gup_nb_ordem)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }
        $cnt = mysqli_fetch_assoc(query("SELECT COUNT(*) AS c FROM grid_user_padrao WHERE gup_nb_user = ?", "i", [$userId]));
        if ((int)($cnt["c"] ?? 0) < 3) {
            for ($ordem = 1; $ordem <= 3; $ordem++) {
                $exists = mysqli_fetch_assoc(query("SELECT 1 AS ok FROM grid_user_padrao WHERE gup_nb_user = ? AND gup_nb_ordem = ?", "ii", [$userId, $ordem]));
                if (empty($exists)) {
                    query(
                        "INSERT INTO grid_user_padrao (gup_nb_user, gup_nb_ordem, gup_tx_nome, gup_tx_configs, gup_tx_ativo) VALUES (?, ?, ?, ?, ?)",
                        "iisss",
                        [$userId, $ordem, "Padrão {$ordem}", "{}", $ordem === 1 ? "sim" : "nao"]
                    );
                }
            }
        }
        // Migra configurações antigas (grid_user_config) para o padrão ativo, somente na primeira vez (padrão recém-criado e vazio)
        $ativo = mysqli_fetch_assoc(query("SELECT gup_nb_id, gup_tx_configs FROM grid_user_padrao WHERE gup_nb_user = ? AND gup_tx_ativo = 'sim' LIMIT 1", "i", [$userId]));
        if (!empty($ativo) && trim(strval($ativo["gup_tx_configs"] ?? "")) === "{}") {
            $configs = json_decode(strval($ativo["gup_tx_configs"] ?? "{}"), true);
            if (!is_array($configs)) $configs = [];
            $rsLegado = query("SELECT guc_tx_grid, guc_tx_columns FROM grid_user_config WHERE guc_nb_user = ?", "i", [$userId]);
            while ($rsLegado && ($r = mysqli_fetch_assoc($rsLegado))) {
                $grid = strval($r["guc_tx_grid"] ?? "");
                if ($grid !== "" && !isset($configs[$grid])) {
                    $configs[$grid] = json_decode(strval($r["guc_tx_columns"] ?? "[]"), true);
                }
            }
            query("UPDATE grid_user_padrao SET gup_tx_configs = ? WHERE gup_nb_id = ?", "si", [json_encode($configs), $ativo["gup_nb_id"]]);
        }
    }

    function grid_padrao_ativo(int $userId): ?array {
        if ($userId <= 0) return null;
        grid_ensure_padroes($userId);
        $rs = query("SELECT * FROM grid_user_padrao WHERE gup_nb_user = ? AND gup_tx_ativo = 'sim' LIMIT 1", "i", [$userId]);
        $padrao = ($rs) ? mysqli_fetch_assoc($rs) : null;
        return $padrao ?: null;
    }

    function grid_padroes_usuario(int $userId): array {
        if ($userId <= 0) return [];
        grid_ensure_padroes($userId);
        $padroes = [];
        $rs = query("SELECT gup_nb_id, gup_nb_ordem, gup_tx_nome, gup_tx_ativo FROM grid_user_padrao WHERE gup_nb_user = ? ORDER BY gup_nb_ordem ASC", "i", [$userId]);
        while ($rs && ($r = mysqli_fetch_assoc($rs))) {
            $padroes[] = [
                "ordem" => (int)$r["gup_nb_ordem"],
                "nome"  => strval($r["gup_tx_nome"]),
                "ativo" => strval($r["gup_tx_ativo"]) === "sim",
            ];
        }
        return $padroes;
    }

	include_once $_SERVER["DOCUMENT_ROOT"].$_ENV["APP_PATH"]."/contex20/funcoes_grid.php";
	include_once $_SERVER["DOCUMENT_ROOT"].$_ENV["APP_PATH"]."/contex20/funcoes_form.php";
	include_once $_SERVER["DOCUMENT_ROOT"].$_ENV["APP_PATH"]."/contex20/funcoes.php";
	include_once __DIR__."/funcoes_log.php";