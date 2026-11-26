<?php

		ini_set("display_errors", 1);
		error_reporting(E_ALL);

		header("Cache-Control: no-cache, no-store, must-revalidate"); // HTTP 1.1.
		header("Pragma: no-cache"); // HTTP 1.0.
		header("Expires: 0");


	/* Mesmas travas e mesmo diretório de sessão de todo o resto do sistema. */
	include_once dirname(__DIR__)."/contex20/sessao.php";
	$started = iniciarSessao();
	
	include_once "load_env.php";

	if(empty($_POST["getSessionValues"])){
		echo "<style>";
		include "css/index.css";
		echo "</style>";
	}

	$turnos = ["Noite", "Manhã", "Tarde", "Noite"];
	$turnoAtual = $turnos[intval((intval(date("H"))-3)/6)];

	function index(){
		global $turnoAtual;

		
		if(array_values(array_intersect(array_keys($_SESSION), ["user_tx_nome", "user_tx_login", "user_tx_nivel", "horaEntrada"])) != ["user_tx_login", "user_tx_nome", "user_tx_nivel", "horaEntrada"]){
			logar();
		}

		include_once "conecta.php";
	include_once "comunicado_popup.php";
	cabecalho("");
		showWelcome($_SESSION["user_tx_nome"],$turnoAtual,$_SESSION["horaEntrada"]);
		mostrarComunicadoPopup();
		rodape();
		exit;
	}

	function showWelcome($usuario, $turnoAtual, $horaEntrada) {
		global $turnoAtual;

		// A Torre de Comando embutida aqui só aparece para quem tem a flag
		// "Torre de Comando" (/dashboard.php) liberada no perfil de acesso, ou
		// para Administrador/Super Administrador. Quem não tem segue para a tela
		// inicial que o perfil permite: batida de ponto para quem bate ponto,
		// boas-vindas (bem_vindo.php) para quem não bate.
		include_once __DIR__."/check_permission.php";
		$nivel = $_SESSION["user_tx_nivel"] ?? "";
		$isAdmin = (bool) preg_match('/administrador/i', $nivel);
		$temTorreComando = function_exists('temPermissaoMenu') && temPermissaoMenu('/dashboard.php');

		if (!$isAdmin && !$temTorreComando) {
			echo "<meta http-equiv='refresh' content='0; url=.".paginaInicialPermitida()."'/>";
			exit;
		}

		// Torre de Comando embutida direto na tela de boas-vindas — sem
		// precisar navegar/clicar em nada para ver o dashboard.
		include_once "torre_comando.php";
		renderTorreDeComando();
	}

	if(!empty($_SESSION["user_nb_id"]) && empty($_POST["user"]) && empty($_POST["password"])){ //Se já há um usuário logado e não está tentando um novo login
		$interno = true;
		include_once "conecta.php";
		include_once "comunicado_popup.php";
		cabecalho("");
		showWelcome($_SESSION["user_tx_nome"],$turnoAtual,$_SESSION["horaEntrada"]);
		mostrarComunicadoPopup();
		rodape();
		exit;
	}

	/**
	 * Transforma um $_POST guardado em campos ocultos, para reenviar a
	 * requisicao que ficou pendente no login.
	 *
	 * Escapa nome e valor: o dado veio do navegador, mesmo tendo ficado
	 * guardado na sessao. Array vira nome[chave], que e como o PHP devolve
	 * o array do outro lado - inclusive com as chaves originais.
	 */
	function camposOcultosRequisicao($valores, string $prefixo = ""): string{
		$html = "";

		foreach((array)$valores as $chave => $valor){
			$nome = ($prefixo === "")? strval($chave): $prefixo."[".$chave."]";

			if(is_array($valor)){
				$html .= camposOcultosRequisicao($valor, $nome);
				continue;
			}

			$html .=
				"<input type='hidden' name='".htmlspecialchars($nome, ENT_QUOTES, 'UTF-8')."'"
				." value='".htmlspecialchars(strval($valor), ENT_QUOTES, 'UTF-8')."'>"
			;
		}

		return $html;
	}

	function logar(){
	    
		global $turnoAtual;
		if(empty($_POST["user"]) && !empty($_POST["username"])){
			$_POST["user"] = $_POST["username"];
		}
	
		$error = "emptyfields";
	
		if(!empty($_POST["user"]) && !empty($_POST["password"])){//Tentando logar
			if(!empty($_SESSION["user_tx_login"]) && $_SESSION["user_tx_login"] != $_POST["user"]){ //Se já há um usuário logado
				$_SESSION = [];
				session_destroy();
			}else{
				$_SESSION["user_tx_login"] = $_POST["user"];
			}
	
			
			$interno = true; //Utilizado em conecta.php;
			include_once "conecta.php";
			include_once "comunicado_popup.php";
			include_once $_SERVER["DOCUMENT_ROOT"].$_ENV["APP_PATH"]."/contex20/funcoes_form.php";
			
			$resUsuario = query(
				"SELECT * FROM user"
					." WHERE user_tx_status = 'ativo'"
						." AND user_tx_login = ?"
						." AND user_tx_senha = ?;",
				"ss",
				[$_POST["user"], $_POST["password"]]
			);
			$usuario = $resUsuario ? mysqli_fetch_assoc($resUsuario) : null;
			
			if(!empty($usuario)){ //Se encontrou um usuário

				if (!empty($usuario["user_tx_expiracao"]) && strtotime($usuario["user_tx_expiracao"]) < strtotime(date("Y-m-d"))){
					$error = "expireduser";
					$_POST["HTTP_REFERER"] = $_ENV["APP_PATH"]."/index.php?error=".$error;
					$_POST["returnValues"] = json_encode([
						"HTTP_REFERER" => $_POST["HTTP_REFERER"],
						"empresa" => $_POST["empresa"],
						"user" => $_POST["user"],
						"password" => $_POST["password"]
					]);
					voltar();
					exit;
				}
	
			foreach($usuario as $key => $value){
				$_SESSION[$key] = $value;
			}

			// Login veio do totem de ponto: no logout o kiosk volta para o totem,
			// somente para perfis habilitados no registro facial. Os demais perfis
			// continuam voltando para a tela de login normal.
			$_SESSION["origem_totem"] = 0;
			if(!empty($_POST["origem_totem"])){
				include_once __DIR__."/check_permission.php";
				$_SESSION["origem_totem"] = perfilUsaPontoFacial(intval($usuario["user_nb_id"])) ? 1 : 0;
			}


				if(!isset($_SESSION["horaEntrada"])){
					$_SESSION["horaEntrada"] = date("H:i");
				}
				if(!empty($_POST["getSessionValues"])){
					echo json_encode($_SESSION);
					exit;
				}
				/* Voltar para a tela que a pessoa tentou abrir, COM o que ela mandou.
				   O conecta.php guardou o POST na sessao quando barrou o acesso e o
				   logout.php o trouxe para a sessao nova. Antes voltava so a URL, num
				   form sem method - um GET sem campo nenhum -, e o ajuste_ponto.php
				   respondia "Deve ser selecionado um funcionario e uma data para
				   ajustar." porque chegava sem idMotorista e sem data. */
				$requisicaoPendente = $_SESSION["requisicaoPendente"] ?? null;
				unset($_SESSION["requisicaoPendente"]);

				if(!empty($requisicaoPendente["url"]) && is_array($requisicaoPendente["post"] ?? null)){
					$destinoPendente = strval($requisicaoPendente["url"]);
					$dentroDoApp = is_int(strpos($destinoPendente, $_ENV["APP_PATH"].$_ENV["CONTEX_PATH"]));

					/* Quinze minutos: sobra para quem logou de novo na hora, e e pouco
					   para um POST velho ressurgir numa visita seguinte - ou na mao de
					   outra pessoa que se logue neste mesmo navegador. */
					$recente = (time() - intval($requisicaoPendente["ts"] ?? 0)) <= 900;

					if($dentroDoApp && $recente){
						/* Volta sozinha, inclusive quando a acao grava: tela de confirmar
						   e pedagio que a pessoa nao tem de pagar por um problema do
						   sistema. O POST original nem chegou a rodar (o conecta.php barra
						   antes do dispatcher), entao reenviar executa a acao uma vez so -
						   neste navegador, dentro da janela acima, e uma vez por registro
						   (o unset acima consome).

						   Anexo nao volta: o conecta.php guarda o $_POST, e arquivo chega
						   em $_FILES. Com o contex20/sessao.php no lugar, cair aqui ja e
						   excecao; se um dia virar regra numa tela de upload, o arquivo
						   precisa ser guardado junto. */
						$destinoSeguro = htmlspecialchars($destinoPendente, ENT_QUOTES, 'UTF-8');

						echo
							"<form name='goToSourceForm' method='post' action='{$destinoSeguro}'>"
								.camposOcultosRequisicao($requisicaoPendente["post"])
							."</form>"
							."<script>document.goToSourceForm.submit();</script>"
						;

						exit;
					}
				}

				// Quem tem a flag da Torre de Comando (/dashboard.php) liberada no
				// perfil de acesso entra nela (showWelcome, abaixo). Os demais seguem
				// para a tela inicial que o perfil permite: batida de ponto para quem
				// bate ponto, boas-vindas (bem_vindo.php) para quem não bate.
				include_once __DIR__."/check_permission.php";
				$temTorreComando = temPermissaoMenu('/dashboard.php');
				if(!$temTorreComando && in_array($_SESSION["user_tx_nivel"], ["Motorista", "Ajudante", "Funcionário", "Terceirizado"])){
					$paginaInicial = paginaInicialPermitida();
					if ($paginaInicial !== ""){
						echo "<meta http-equiv='refresh' content='0; url=.".$paginaInicial."'/>";
						exit;
					}
					cabecalho("");
					showWelcome($usuario["user_tx_nome"], $turnoAtual, $_SESSION["horaEntrada"]);
					mostrarComunicadoPopup();
					rodape();
					exit;
				}
	
				if(!empty($_POST["sourcePage"]) && is_int(strpos($_POST["sourcePage"], $_ENV["APP_PATH"].$_ENV["CONTEX_PATH"]))){
					echo 
						"<form name='goToSourceForm' action='".$_POST["sourcePage"]."'></form>"
						."<script>document.goToSourceForm.submit();</script>"
					;
				}
	
			cabecalho("");
			showWelcome($usuario["user_tx_nome"], $turnoAtual, $_SESSION["horaEntrada"]);
			mostrarComunicadoPopup();
			rodape();
			exit;
		}
		}
        
        include_once $_SERVER["DOCUMENT_ROOT"].$_ENV["APP_PATH"]."/contex20/funcoes_form.php";
        $error = (empty($_POST["user"]) || empty($_POST["password"])) ? "emptyfields" : "notfound";
        $_POST["HTTP_REFERER"] = $_ENV["APP_PATH"]."/index.php?error=".$error;
        $_POST["returnValues"] = json_encode([
            "HTTP_REFERER" => $_POST["HTTP_REFERER"],
            "empresa" => $_POST["empresa"],
            "user" => $_POST["user"],
            "password" => $_POST["password"]
        ]);

        voltar();
        exit;
    }

	logar();
