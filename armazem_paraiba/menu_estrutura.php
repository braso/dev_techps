<?php
	/* ============================================================
	   Estrutura do menu do sistema — fonte única.
	   Usada pelo menu padrão (menu.php, layout Metronic) e pelo
	   cabeçalho próprio do módulo de assinatura
	   (assinatura/componentes/layout_header.php, layout Tailwind).
	   Aplica todas as regras de visibilidade — domínio, placas
	   cadastradas, arquivo existente, perfil de acesso e nível — e
	   devolve só dados; cada tela desenha com o próprio HTML.
	   ============================================================ */

	include_once __DIR__."/check_permission.php";

	if(!function_exists("menu_estrutura_do_nivel")){
		/**
		 * Nós do menu, já na ordem de exibição. Cada nó é:
		 *  - ["tipo" => "secao", "chave", "titulo", "paths" (todas as páginas da seção,
		 *     para marcar a ativa), "itens" => [["path", "label", "iti"]], "duas_colunas"]
		 *  - ["tipo" => "link", "path", "label"]  (atalho solto, sem dropdown)
		 */
		function menu_estrutura_do_nivel($nivel): array{
			// Normaliza o nível para comparação estável e sem depender de caixa alta/baixa.
			$nivelNormalizado = mb_strtolower(trim(strval($nivel ?? "")));
			// Considera as duas grafias encontradas no sistema para o mesmo perfil.
			$ehTerceirizado = in_array($nivelNormalizado, ["terceirizado"], true);
			// Nome da seção principal do menu para este perfil.
			$rotuloSecaoPonto = $ehTerceirizado ? "Produção" : "Ponto";
			// Traduz apenas os textos exibidos no menu; caminhos e permissões permanecem inalterados.
			$rotuloMenuPonto = function(string $label) use ($ehTerceirizado): string {
				if(!$ehTerceirizado){
					return $label;
				}
				$mapa = [
					"Registrar Ponto" => "Registrar Produção",
					"Espelhos de Ponto" => "Espelhos de Produção",
					"Meu Espelho de Ponto" => "Meu Espelho de Produção",
					"Integrações de Ponto" => "Integrações de Produção",
					"Pontos" => "Produções"
				];
				return $mapa[$label] ?? $label;
			};

			$camposOcultosProdução = [];
			if(is_int(strpos($_SERVER["REQUEST_URI"], 'dev'))){
				$camposOcultosProdução = [
					"/paineis/disponibilidade.php" 	  => "Disponibilidade",
				];
			}

			$paginas = [
				"cadastros" => [
					"/cadastro_rfid.php" 		=> "RFID",
					"/cadastro_celular.php" 	=> "Celular",
					"/cadastro_empresa.php" 	=> "Empresa/Filial",
					"/observacoes_empresa.php"	=> "Observações da Empresa",
					"/cadastro_endosso.php" 	=> "Endosso",
					"/cadastro_feriado.php" 	=> "Feriado",
					"/cadastro_ferias.php" 		=> "Férias",
					"/cadastro_funcionario.php"	=> "Funcionário",
					"/ficha_qrcode.php"          => "Ficha Funcional (QR)",
					"/correcao_funcionario.php" => "Corrigir Funcionário",
					"/cadastro_facial.php"      => "Facial",
					"/cadastro_abono.php"		=> "Abono",
					"/cadastro_macro.php" 		=> "Macro",
					"/cadastro_motivo.php" 		=> "Motivo",
					"/cadastro_operacao.php" 	=> "Cargo",
					"/cadastro_parametro.php" 	=> "Parâmetro",
					"/cadastro_placa.php" 		=> "Placas",
					"/cadastro_setor.php" 		=> "Setor",
					"/cadastro_tipo_doc.php" 	=> "Tipo de Documento",
					"/documentos/cadastro_documento.php" => "Gestão de Documentos",
					"/documentos/termos/modelos_termo.php" => "Modelos de Termos",
					"/documentos/termos/gerar_termos.php" => "Gerar Termos",
					"/documentos/termos/listar_termos.php" => "Termos Gerados",
					"/documentos/pop/index.php" => "Biblioteca de POPs",
					"/cadastro_usuario.php" 	=> "Usuário",
					"/cadastro_habilidade_tecnica.php" 	=> "Habilidades Técnicas",
					"/cadastro_habilidade_comportamental.php" 	=> "Habilidades Comportamentais",
					"/cadastro_perfil_acesso.php" 	=> "Perfil de Acesso",
					"/cadastro_usuario_perfil.php" 	=> "Permisoes de usuarios",
					"/app_versao.php" 	=> "Versões do App",
				   // "/cadastro_comunicado_interno.php" 	=> "Comunicado Interno",
				],
				"ponto" => [
					"/batida_ponto.php"     => "Registrar Ponto",
					"/ajuste_pontofuncionario.php" => "Solicitar Ajuste",
					"/endosso.php" 			=> "Consultar Endossos",
					"/espelho_ponto.php" 	=> "Espelhos de Ponto",
					"/carregar_ponto.php" 	=> "Integrações de Ponto",
					"/nao_cadastrados.php" 	=> "Não Cadastrados",
					"/nao_conformidade.php" => "Não Conformidades",
					"/ponto_auditoria.php" => "Auditoria",
					"/telas/gerenciar_ajustes.php" => "Gerenciar Ajustes",
					"/trocadeturno/gestao_troca_turno.php" => "Gestão de Turno",
					"/trocadeturno/solicitar_troca_turno.php" => "Troca de Turno"
				],
				"diárias" => [
					"/diarias/gestao_diarias.php" => "Gestão de Diárias",
					"/diarias/bases_diarias.php" => "Bases de Diárias",
					"/diarias/parametros_diarias.php" => "Parâmetros de Diárias"
				],
				"painel" => [
					"/dashboard.php"				=> "Torre de Comando",
					"/escala_inteligente/index.php"	=> "Escala Inteligente",
					"/paineis/ajustes.php"			=> "Ajustes",
					"/paineis/disponibilidade.php"	=> "Disponibilidade",
					"/paineis/endosso.php"			=> "Endosso",
					"/paineis/jornada.php"			=> "Jornada Aberta",
					"/paineis/nc_juridica.php"		=> "Não Conformidades Jurídicas",
					"/paineis/saldo.php"			=> "Saldo",
					"/paineis/escala_parametro.php"	=> "Escalas"
				] + $camposOcultosProdução,
				"logística" => [
					"/cadastro_poi.php"  => "POI",

				],
				"relatórios" => [
						"/relatorio_pontos.php" => "Pontos"
				],
				"assinatura" => [
					"/assinatura/index.php"             => "Dashboard",
					"/assinatura/nova_assinatura.php"   => "Nova Assinatura",
					"/assinatura/governanca.php"        => "Assinatura com Governança",
					"/assinatura/documentos.php"        => "Documentos",
					"/assinatura/consultar.php"         => "Consultar",
					"/assinatura/cadastro_signatario.php" => "Signatários Externos",
					"#iti"                              => "Validar Assinatura",
				],
				"epi" => [
					"/saude_seguranca/cadastro_epi.php" => "Cadastro de EPI",
					"/saude_seguranca/entrega_epi.php"  => "Entrega de EPI",
					"/saude_seguranca/estoque_epi.php"  => "Estoque de EPI"
				],
				"suporte" => [
					"/suporte/index.php" => "Chamados de Suporte",
				],
				"assistente" => [
					"/assistente_virtual/index.php" => "Assistente Virtual",
					"/assistente_virtual/admin.php" => "Base de Conhecimento (IA)",
				],
				"treinamento" => [
					"/treinamento/cadastro_treinamento.php" => "Gerenciar Treinamentos",
					"/treinamento/treinamento_assistir.php" => "Meus Treinamentos",
					"/treinamento/treinamento_chat_gestao.php" => "Conversas de Treinamentos",
				],
				"whatsapp" => [
					"/whatsapp/index.php"              => "Chat",
					"/whatsapp/contatos.php"           => "Contatos",
					"/whatsapp/lote.php"               => "Envio em Lote",
					"/whatsapp/mensagens_prontas.php"  => "Mensagens Prontas",
					"/whatsapp/configuracoes.php"      => "Configurações",
				],
				"roleta" => [
					"/roleta/index.php" => "Roleta",
					"/roleta/admin.php" => "Administrar Roleta",
				],
			];
			$ehSuperAdmin = (
				(function_exists('ehSuperAdmin') && ehSuperAdmin()) ||
				stripos(strval($_SESSION["user_tx_nivel"] ?? ""), "super administrador") !== false ||
				stripos(strval($nivel ?? ""), "super administrador") !== false ||
				intval($_SESSION["user_nb_superadmin"] ?? 0) === 1
			);

			// Logs do Sistema: atalho apenas para Super Administrador, na aba de Relatórios.
			if($ehSuperAdmin){
				if(!isset($paginas["relatórios"])) $paginas["relatórios"] = [];
				$paginas["relatórios"]["/logs_sistema.php"] = "Logs do Sistema";
			}

			// Gamificação & Bonificação: visível se habilitada no .env do tenant; Super Administrador sempre vê.
			$gamHabilitado = trim(strval($_ENV["GAMIFICACAO_ENABLED"] ?? "")) === "1";
			if ($gamHabilitado || $ehSuperAdmin) {
				$paginas["painel"]["/gamificacao/index.php"] = "Gamificação";
				if (is_file(__DIR__ . "/gamificacao/extrato_equipe.php")) {
					$paginas["painel"]["/gamificacao/extrato_equipe.php"] = "Extratos da equipe";
				}
				if (is_file(__DIR__ . "/gamificacao/meu_extrato.php")) {
					$paginas["ponto"]["/gamificacao/meu_extrato.php"] = "Meu Extrato";
				}
			}
			$path = strtolower($_SERVER['REQUEST_URI']);
			$showComunicado = (strpos($path, "/techps") !== false);

			// Gestão de Suporte: visível nos domínios TechPS (produção) e Demo (desenvolvimento).
			if (strpos($path, "/techps") !== false || strpos($path, "/demo") !== false) {
				$paginas["suporte"]["/suporte/gestao.php"] = "Gestão de Suporte";
				$paginas["suporte"]["/suporte/dashboard.php"] = "Dashboard de Suporte";
			}

			if ($showComunicado) {
				$paginas["cadastros"]["/cadastro_comunicado.php"] = "Comunicado";
			}

			/* ── Módulos ligados por .env: CRM - TECHPS (WhatsApp) e Assistente ──
			   O flag do tenant liga o módulo para todo mundo daquele cliente. Mas o
			   perfil de acesso vale POR SI: quem tem o item marcado em Permissões de
			   Usuário entra mesmo com o flag desligado — era o caso de marcar o item,
			   confiar, e ele não aparecer no menu, sem nada dizendo por quê.

			   Não vale para as telas presas a /techps e /demo (Comunicado, Gestão e
			   Dashboard de Suporte): aquelas são da TechPS, não do cliente, e seguem
			   como estavam.

			   A conferência é do item EXPLÍCITO no perfil (temPermissaoMenu), não do
			   atalho de nível "Administrador". Assim um cliente que nunca contratou o
			   módulo não o ganha de brinde só por ter administradores. */
			$moduloLiberadoPorPerfil = function(string $flag, array $itens) use ($ehSuperAdmin): bool {
				if ($ehSuperAdmin) { return true; }
				if (trim(strval($_ENV[$flag] ?? "")) === "1") { return true; }
				if (!function_exists('temPermissaoMenu')) { return false; }
				foreach ($itens as $caminho) {
					if (temPermissaoMenu($caminho)) { return true; }
				}
				return false;
			};

			if (!$moduloLiberadoPorPerfil("WHATSAPP_ENABLED", array_keys($paginas["whatsapp"] ?? []))) {
				unset($paginas["whatsapp"]);
			}

			// Assistente Virtual: mesma regra do WhatsApp acima, e o portão da tela
			// (ia_pode_ver_assistente) foi alinhado a ela, para o menu e a tela não
			// voltarem a discordar.
			if (!$moduloLiberadoPorPerfil("ASSISTENTE_ENABLED", array_keys($paginas["assistente"] ?? []))) {
				unset($paginas["assistente"]);
			}

			// Criação automática de empresas: só no domínio mestre (PROVISIONAMENTO_HABILITADO=1 no .env)
			if (trim(strval($_ENV["PROVISIONAMENTO_HABILITADO"] ?? "")) === "1") {
				$paginas["cadastros"]["/provisionamento_empresa.php"] = "Nova Empresa (automático)";
			}

			// Perfil vinculado ao usuário (se existir)
			$perfilId = 0;
			if(!empty($_SESSION["user_nb_id"])){
				$rsPerfil = query("SELECT perfil_nb_id FROM usuario_perfil WHERE ativo = 1 AND user_nb_id = ? LIMIT 1", "i", [$_SESSION["user_nb_id"]]);
				$rowPerfil = $rsPerfil ? mysqli_fetch_assoc($rsPerfil) : null;
				if(!empty($rowPerfil["perfil_nb_id"])) $perfilId = (int)$rowPerfil["perfil_nb_id"];
			}

			$allowedBySecao = [];
			$labelsIndex = [];
			foreach($paginas as $secName => $secao){
				foreach($secao as $key => $label){
					if(!isset($labelsIndex[$label])) $labelsIndex[$label] = [];
					$labelsIndex[$label][] = strtolower($secName);
				}
			}
			if($perfilId > 0){
				$rs = query(
					"SELECT m.menu_tx_label FROM perfil_menu_item p"
					." JOIN menu_item m ON m.menu_nb_id = p.menu_nb_id"
					." WHERE p.perfil_nb_id = ? AND p.perm_ver = 1 AND m.menu_tx_ativo = 1",
					"i",
					[$perfilId]
				);
				while($rs && ($r = mysqli_fetch_assoc($rs))){
					$label = $r["menu_tx_label"];
					if(!empty($labelsIndex[$label])){
						foreach($labelsIndex[$label] as $sec){
							if(!isset($allowedBySecao[$sec])) $allowedBySecao[$sec] = [];
							$allowedBySecao[$sec][] = $label;
						}
					}
				}
			}

			// Verifica se existe pelo menos uma placa cadastrada para mostrar o menu Logística.
			$temPlacaCadastrada = false;
			$rsPlacas = query("SELECT 1 FROM placa LIMIT 1");
			if($rsPlacas && mysqli_num_rows($rsPlacas) > 0){
				$temPlacaCadastrada = true;
			}

			// Remove a seção logística antes do loop se não houver placas cadastradas
			if(!$temPlacaCadastrada){
				unset($paginas["logística"]);
			}

			$secoes = [];
			foreach($paginas as $title => $secao){
				$itens = [];
				$secKey = strtolower($title);
				$parentAllowed = false;
				if($perfilId > 0){
					$parentAllowed = !empty($allowedBySecao[$secKey]) && in_array(ucfirst($title), $allowedBySecao[$secKey]);
				}
				foreach($secao as $key => $value){
					if ($key !== "#iti") {
						$full = __DIR__.$key;
						if(!file_exists($full)){
							continue;
						}
					}
					// Filtra filhos por permissões diretas do menu
					if($perfilId > 0 && !$ehSuperAdmin){
						$nivelUser = $_SESSION["user_tx_nivel"] ?? "";
						$isAdminUser = (is_int(strpos($nivelUser, "Administrador")) || is_int(strpos($nivelUser, "Super Administrador")));
						if(function_exists('temPermissaoMenu') && !$isAdminUser){
							if(!temPermissaoMenu($key)){
								continue;
							}
						}
					}
					// Só altera a apresentação da seção "ponto" para usuários terceirizados.
					$itens[] = [
						"path"  => $key,
						"label" => ($secKey === "ponto") ? $rotuloMenuPonto($value) : $value,
						"iti"   => ($key === "#iti"),
					];
				}

				// Atalho "Meu Espelho de Ponto": quem pode registrar ponto mas não tem a
				// permissão explícita de espelho enxerga apenas o próprio espelho (somente
				// leitura). Fica junto dos demais itens liberados da seção Ponto.
				if($secKey === "ponto"){
					$temItemEspelho = false;
					foreach($itens as $item){
						if($item["path"] === "/espelho_ponto.php"){
							$temItemEspelho = true;
							break;
						}
					}
					if(!$temItemEspelho && $perfilId > 0 && function_exists('temPermissaoMenu')
						&& temPermissaoMenu('/batida_ponto.php') && !temPermissaoMenu('/espelho_ponto.php')){
						$itens[] = [
							"path"  => "/espelho_ponto.php?acao=buscarEspelho()",
							"label" => $rotuloMenuPonto("Meu Espelho de Ponto"),
							"iti"   => false,
						];
					}
				}
				// Se houver perfil vinculado, mostra a seção se houver filhos OU se o PAI estiver permitido (sempre visível para Super Admin)
				$showSection = true;
				if($perfilId > 0 && !$ehSuperAdmin){
					$showSection = (!empty($itens) || $parentAllowed);
				}
				if($showSection){
					$secoes[$title] = [
						"tipo"         => "secao",
						"chave"        => $title,
						// Mantém o título original das demais seções e personaliza apenas Ponto e CRM - TECHPS.
						"titulo"       => ($secKey === "ponto") ? $rotuloSecaoPonto : (($secKey === "whatsapp") ? "CRM - TECHPS" : ucfirst($title)),
						"paths"        => array_keys($secao),
						"itens"        => $itens,
						"duas_colunas" => count($itens) > 10,
					];
				}
			}

			// Ordem de exibição das seções (diferente da ordem de definição acima).
			$ordem = ["cadastros", "ponto", "painel", "logística", "epi", "assinatura", "diárias", "suporte", "assistente", "relatórios", "treinamento", "whatsapp", "roleta"];
			$todas = [];
			foreach($ordem as $chave){
				if(isset($secoes[$chave])){
					$todas[] = $secoes[$chave];
				}
			}

			$niveisOperacionais = ["Motorista", "Ajudante", "Funcionário", "Terceirizado"];
			$isAdmin = is_int(strpos($nivel, "Administrador"));
			$isSuperAdmin = $ehSuperAdmin || is_int(strpos($nivel, "Super Administrador"));
			if ($isSuperAdmin) {
				return $todas;
			}
			if ($perfilId > 0) {
				// Tendo perfil, o menu mostra exatamente o que o perfil libera — inclusive
				// o espelho de ponto, que antes entrava por nível mesmo sem permissão.
				return $todas;
			}
			if ($isAdmin) {
				return $todas;
			}
			if (is_int(strpos($nivel, "Supervisão"))) {
				return array_values(array_filter($todas, fn($sec) => in_array($sec["chave"], ["cadastros", "ponto"], true)));
			}
			// Menu enxuto para perfis operacionais (inclui terceirizado).
			if(in_array($nivel, $niveisOperacionais)){
				return [
					["tipo" => "link", "path" => "/batida_ponto.php",  "label" => $rotuloMenuPonto("Registrar Ponto")],
					["tipo" => "link", "path" => "/ajuste_pontofuncionario.php", "label" => $rotuloMenuPonto("Solicitar Ajuste")],
					["tipo" => "link", "path" => "/espelho_ponto.php", "label" => $rotuloMenuPonto("Espelhos de Ponto")],
				];
			}

			return [];
		}
	}
