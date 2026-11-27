<!DOCTYPE html>
<!--[if IE 8]> <html lang="pt-br" class="ie8 no-js"> <![endif]-->
<!--[if IE 9]> <html lang="pt-br" class="ie9 no-js"> <![endif]-->
<!--[if !IE]><!-->
<html lang="pt-br">
<!--<![endif]-->
<!-- INICIO HEAD -->

<head>
	<meta charset="UTF-8" />
	<?php
		if(!isset($_SESSION)) {
			ini_set('session.gc_maxlifetime', 12*60*60); //Antes do session_start: a coleta usa o valor de quem a sorteia
			session_start();
		}
		$empresaTitulo = trim(strval($_SESSION["empr_tx_nome"] ?? ""));
		if($empresaTitulo === "" && isset($GLOBALS["conn"]) && ($GLOBALS["conn"] instanceof mysqli)){
			$resEmp = @mysqli_query($GLOBALS["conn"], "SELECT empr_tx_nome FROM empresa LIMIT 1");
			if($resEmp){
				$rowEmp = mysqli_fetch_assoc($resEmp);
				$empresaTitulo = trim(strval($rowEmp["empr_tx_nome"] ?? ""));
				if($empresaTitulo !== ""){
					$_SESSION["empr_tx_nome"] = $empresaTitulo;
				}
			}
		}
		$empresaTituloSafe = htmlspecialchars($empresaTitulo, ENT_QUOTES, "UTF-8");
	?>
	<title><?php echo $empresaTituloSafe !== "" ? ("TechPS | " . $empresaTituloSafe) : "TechPS"; ?></title>
	<meta http-equiv="X-UA-Compatible" content="IE=edge">
	<meta content="width=device-width, initial-scale=1" name="viewport" />
	<meta content="" name="description" />
	<meta content="" name="author" />

	<!-- INICIO GLOBAL MANDATORY STYLES -->
	<script src="<?=$_ENV["URL_BASE"].$_ENV["APP_PATH"]?>/contex20/assets/global/plugins/jquery.min.js" type="text/javascript"></script>

	<link href="<?=$_ENV["URL_BASE"].$_ENV["APP_PATH"]?>/contex20/assets/global/plugins/select2/css/select2.min.css" rel="stylesheet" />
	<script src="<?=$_ENV["URL_BASE"].$_ENV["APP_PATH"]?>/contex20/assets/global/plugins/select2/js/select2.min.js"></script>
	<script src="<?=$_ENV["URL_BASE"].$_ENV["APP_PATH"]?>/contex20/assets/global/plugins/select2/js/i18n/pt-BR.js" type="text/javascript"></script>

	<script src="<?=$_ENV["URL_BASE"].$_ENV["APP_PATH"]?>/contex20/assets/global/plugins/jquery-inputmask/jquery.inputmask.bundle.min.js" type="text/javascript"></script>
	<script src="<?=$_ENV["URL_BASE"].$_ENV["APP_PATH"]?>/contex20/assets/global/plugins/jquery-inputmask/inputmask/jquery.inputmask.js" type="text/javascript"></script>
	<script src="<?=$_ENV["URL_BASE"].$_ENV["APP_PATH"]?>/contex20/assets/global/plugins/jquery-inputmask/maskMoney.js" type="text/javascript"></script>

	<script src='https://cdn.jsdelivr.net/npm/sweetalert2@11'></script>

	<link href="https://fonts.googleapis.com/css?family=Open+Sans:400,300,600,700&subset=all" rel="stylesheet" type="text/css" />
	<link href="<?=$_ENV["URL_BASE"].$_ENV["APP_PATH"]?>/contex20/assets/global/plugins/font-awesome/css/font-awesome.min.css" rel="stylesheet" type="text/css" />
	<link href="<?=$_ENV["URL_BASE"].$_ENV["APP_PATH"]?>/contex20/assets/global/plugins/simple-line-icons/simple-line-icons.min.css" rel="stylesheet" type="text/css" />
	<link href="<?=$_ENV["URL_BASE"].$_ENV["APP_PATH"]?>/contex20/assets/global/plugins/bootstrap/css/bootstrap.min.css" rel="stylesheet" type="text/css" />
	<link href="<?=$_ENV["URL_BASE"].$_ENV["APP_PATH"]?>/contex20/assets/global/plugins/uniform/css/uniform.default.css" rel="stylesheet" type="text/css" />
	<link href="<?=$_ENV["URL_BASE"].$_ENV["APP_PATH"]?>/contex20/assets/global/plugins/bootstrap-switch/css/bootstrap-switch.min.css" rel="stylesheet" type="text/css" />
	<!-- FIM GLOBAL MANDATORY STYLES -->

	<script src="<?=$_ENV["URL_BASE"].$_ENV["APP_PATH"]?>/contex20/assets/global/plugins/datatables/datatables.min.js" type="text/javascript"></script>
	<script src="<?=$_ENV["URL_BASE"].$_ENV["APP_PATH"]?>/contex20/assets/global/plugins/datatables/plugins/bootstrap/datatables.bootstrap.js" type="text/javascript"></script>
	<link href="<?=$_ENV["URL_BASE"].$_ENV["APP_PATH"]?>/contex20/assets/global/plugins/datatables/datatables.min.css" rel="stylesheet" type="text/css" />
	<link href="<?=$_ENV["URL_BASE"].$_ENV["APP_PATH"]?>/contex20/assets/global/plugins/datatables/plugins/bootstrap/datatables.bootstrap.css" rel="stylesheet" type="text/css" />

	<link href="<?=$_ENV["URL_BASE"].$_ENV["APP_PATH"]?>/contex20/assets/global/plugins/select2/css/select2.min.css" rel="stylesheet" type="text/css" />
	<link href="<?=$_ENV["URL_BASE"].$_ENV["APP_PATH"]?>/contex20/assets/global/plugins/select2/css/select2-bootstrap.min.css" rel="stylesheet" type="text/css" />

	<!-- INICIO TEMA GLOBAL STYLES -->
	<link href="<?=$_ENV["URL_BASE"].$_ENV["APP_PATH"]?>/contex20/assets/global/css/components.min.css" rel="stylesheet" id="style_components" type="text/css" />
	<link href="<?=$_ENV["URL_BASE"].$_ENV["APP_PATH"]?>/contex20/assets/global/css/plugins.min.css" rel="stylesheet" type="text/css" />
	<!-- FIM TEMA GLOBAL STYLES -->
	<!-- INICIO TEMA LAYOUT STYLES -->
	<link href="<?=$_ENV["URL_BASE"].$_ENV["APP_PATH"]?>/contex20/assets/layout/css/layout.min.css" rel="stylesheet" type="text/css" />
	<link href="<?=$_ENV["URL_BASE"].$_ENV["APP_PATH"]?>/contex20/assets/layout/css/themes/default.min.css" rel="stylesheet" type="text/css" id="style_color" />
	<link href="<?=$_ENV["URL_BASE"].$_ENV["APP_PATH"]?>/contex20/assets/layout/css/custom.min.css" rel="stylesheet" type="text/css" />
	<!-- FIM TEMA LAYOUT STYLES -->
	<link rel="apple-touch-icon" sizes="180x180" href="<?=$_ENV["URL_BASE"].$_ENV["APP_PATH"]?>/contex20/img/favicon/apple-touch-icon.png">
	<link rel="icon" type="image/png" sizes="32x32" href="<?=$_ENV["URL_BASE"].$_ENV["APP_PATH"]?>/contex20/img/favicon/favicon-32x32.png">
	<link rel="icon" type="image/png" sizes="16x16" href="<?=$_ENV["URL_BASE"].$_ENV["APP_PATH"]?>/contex20/img/favicon/favicon-16x16.png">
	<link rel="shortcut icon" type="image/x-icon" href="<?=$_ENV["URL_BASE"].$_ENV["APP_PATH"]?>/contex20/img/favicon/favicon-32x32.png?v=2">
	<link rel="manifest" href="<?=$_ENV["URL_BASE"].$_ENV["APP_PATH"]?>/contex20/img/favicon/site.webmanifest">
	<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/7.0.1/css/all.min.css">

	<style>

		*{
			transition: background-color .3s;
		}

		body {
			--img_path: url("<?=$CONTEX["path"]?>/imagens/logo_topo_cliente.png");
		}

		.logo-default{
			transition: filter .3s;
		}

		.logo-default:hover{
			filter: brightness(1.5);
			transition: filter .5s;
		}

		.dropdown-toggle{
			height: -webkit-fill-available;
		}

		.page-container{
			height: calc(100vh - 140px);
			width: -webkit-fill-available;
		}

		/* ── Painel do sino de notificações ──
		   No computador é uma caixa de 320px; no celular ocupa a largura da tela
		   (posicionado por JS logo abaixo do sino) em vez de ficar cortado. */
		.notif-sino-menu{
			width: 320px;
			max-width: calc(100vw - 20px);
			max-height: 420px;
			overflow-y: auto;
			padding: 0;
		}

		.notif-sino-menu > li > a{
			white-space: normal !important;   /* texto longo quebra linha em vez de ser cortado */
			word-break: break-word;
		}

		.form-actions {
			display: flex;
			flex-wrap: wrap;
		}

		.imageForm .row {
			display: grid;
			justify-items: center;
		}

		.row {
			margin: 0px 0px 25px 0px;
		}

		@media(max-width:768px) {
			.row div {
				min-width: auto;
			}
			
			.page-header-top .container-fluid{
				display: flex;
				align-items: center;
				flex-wrap: nowrap;
			}
			
			.page-header-top .page-logo{
				flex: 0 0 auto;
			}
			
			.page-header-top .menu-options{
				margin-left: auto;
				display: flex;
				align-items: center;
			}
			
			.page-header-top .top-menu{
				display: flex;
				align-items: center;
			}
			
			.page-header-top .top-menu .navbar-nav{
				display: flex !important;
				flex-direction: row !important;
				flex-wrap: nowrap !important;
				align-items: center !important;
				margin: 0 !important;
			}
			
			.page-header-top .top-menu .navbar-nav.pull-right{
				float: none !important;
			}
			
			.page-header-top .top-menu .navbar-nav > li{
				float: none !important;
			}
			
			.page-header-top .top-menu .navbar-nav > li > a{
				padding: 12px 6px !important;
			}

			/* Nenhum menu do cabeçalho pode passar da largura da tela. */
			.page-header-top .top-menu .dropdown-menu{
				max-width: calc(100vw - 20px);
			}

		}

		/* Celular e tablet: o painel do sino sai do fluxo do cabeçalho para não ser cortado. */
		@media(max-width:991px) {
			/* Painel do sino: fixo na tela, da borda esquerda à direita. */
			.notif-sino-menu{
				position: fixed !important;
				left: 10px !important;
				right: 10px !important;
				width: auto !important;
				max-width: none !important;
				max-height: calc(100vh - 130px);
				overflow-y: auto;
				overflow-x: hidden;
				z-index: 10001;
				border-radius: 8px;
				box-shadow: 0 6px 24px rgba(0,0,0,.25);
				margin: 0 !important;   /* o tema empurra o menu 7px para a esquerda */
			}

			/* A setinha do tema aponta para o canto: não faz sentido no painel largo. */
			.notif-sino-menu:before,
			.notif-sino-menu:after{
				display: none !important;
			}

			/* Modal de configuração do sino: margem pequena e rolagem própria. */
			#modalConfigurarNotificacoes .modal-dialog{
				margin: 10px;
			}

			#modalConfigurarNotificacoes .modal-body{
				max-height: calc(100vh - 200px);
				overflow-y: auto;
			}
		}

		.row div label {
			margin: 0px 10px;
			background-color: white;
			z-index: 1;
			position: relative;
			padding: 0px 5px;
			border-radius: 10px;
			text-wrap: nowrap;
		}

		.row div p {
			padding: 10px;
			text-align: center;
			align-content: center;
			border-top: 1px solid #c2cad8;
			border-bottom: 1px solid #c2cad8;
		}

		.portlet{
			border-radius: 20px;
		}

		.portlet.light {
			box-shadow: 0px 5px 10px rgba(0, 0, 0, 0.2);
		}

		.portlet>.portlet-body p {
			margin-top: -10px;
		}

		.img-section {
			float: left;
			width: 25%;
			margin-bottom: 20px;
		}

		.img-section div {
			width: 100%;
		}

		.img-section .text-left {
			margin-bottom: 10px;
		}

		.img-section .text-left img {
			width: 100%;
		}

		.row div img {
			max-width: 200px;
		}

		.input-sm,
		select.input-sm,
		span.select2-selection.select2-selection--single {
			height: 40px;
			margin-top: -10px;
			align-content: center;
		}

		.campo-fit-content{
			min-width: fit-content;
		}

		.error-field, .select-error-field span.select2-selection.select2-selection--single {
			border-color: red;
		}

		.fecha-form-btn {
			margin: 0.5rem;
			width: fit-content;
			height: fit-content;
			text-align: -webkit-center;
			text-align: -moz-center;
		}

		.portlet-body button .glyphicon{
			top: 0px;
			width: calc(100% - 2px);
		}

		#botaoContexVoltar:focus,
		#botaoContexVoltar:hover {
			background-color: darkgray;
		}

		.msg-status-text {
			width: -webkit-fill-available;
			text-align: center;
			margin: 1rem;
			font-weight: bold;
			animation: grow 0.5s cubic-bezier(0.36, 0.17, 0.17, 1.97);
		}

		@keyframes grow {
			0% {
				font-size: 5px;
			}

			100% {
				font-size: 14px;
			}
		}

		@media(max-width: 992px) {
			body {
				--img_path: url("<?=$CONTEX["path"]?>/imagens/logo_mobile.png");
			}

			.page-container{
				height: calc(100vh - 110px);
			}

			.img-section {
				width: 100%;
			}

			.img-section .text-left img {
				width: 25%;
			}

			.row>div, .row>div>div {
				padding: 0px;
			}
		}

		@media(max-width: 480px){
			.page-container{
				height: 100vh;
			}

			.page-footer{
				display: none;
			}
		}

		@media(max-width: 1100px){
			.company-name{
				display: none !important;
			}
		}
	</style>

	<script type="text/javascript">
		if(typeof window.updateTimer !== "function"){
			window.updateTimer = function(){};
		}
		function validChar(e, pattern = '[a-zA-z0-9]'){
			char = String.fromCharCode(e.keyCode);
			return (char.match(pattern));
		};
		function contex_foco(elemento){
			try{
				if(!document.forms || document.forms.length === 0){
					return;
				}
				var form0 = document.forms[0];
				if(!form0 || !form0.elements){
					return;
				}
				var idx = <?=$foco?>;
				var campoFoco = form0.elements[idx];
				if (campoFoco && typeof campoFoco.focus === "function"){
					campoFoco.focus();
				}
			}catch(e){
				return;
			}
		}
	</script>

</head>
<!-- FIM HEAD -->

<!-- <body style="zoom:100%;" class="page-container-bg-solid page-boxed"> -->

<body onload="try{contex_foco()}catch(e){}" onclick="try{updateTimer()}catch(e){}" onkeydown="try{updateTimer()}catch(e){}" style="zoom:100%; margin-bottom:45px;" class="page-container-bg-solid page-boxed">
	
	<!-- INICIO HEADER -->
	<div class="page-header">
		<!-- INICIO HEADER TOP -->
		<div class="page-header-top">
			<div class="container-fluid" style="position: relative;">
				<!-- INICIO LOGO -->
				<div class="page-logo">
					<a href="<?=$CONTEX["path"]?>/index.php">
						<div class="logo-default"></div>
					</a>
	
				</div>
				<!-- FIM LOGO -->
				<div class="company-name" style="position: absolute; left: 50%; top: 50%; transform: translate(-50%, -50%); font-size: 18px; font-weight: bold; color: #53575aff; white-space: nowrap; z-index: 999;">
					    <?php
        // Verifica se a variável de sessão empr_tx_nome está vazia e busca no banco se necessário
        
            $empresa_cabecalho = mysqli_fetch_assoc(query("SELECT empr_tx_nome FROM empresa WHERE empr_nb_id  LIMIT 1"));
            $_SESSION['empr_tx_nome'] = $empresa_cabecalho['empr_tx_nome'];
        
        echo $_SESSION['empr_tx_nome'] ?? "TechPS";
    ?>
				</div>
				<div class="menu-options"  >
					<!-- INICIO TOP NAVIGATION MENU -->
					<div class="top-menu">
						<?php
							$assinPendCount = 0;
							$entiSess = intval($_SESSION["user_nb_entidade"] ?? 0);
							$connLocal = $GLOBALS["conn"] ?? null;
							if($entiSess > 0 && $connLocal){
								$hasAss = mysqli_query($connLocal, "SHOW TABLES LIKE 'assinantes'");
								$hasSol = mysqli_query($connLocal, "SHOW TABLES LIKE 'solicitacoes_assinatura'");
								if($hasAss && mysqli_num_rows($hasAss) > 0 && $hasSol && mysqli_num_rows($hasSol) > 0){
									$hasExp = mysqli_query($connLocal, "SHOW COLUMNS FROM solicitacoes_assinatura LIKE 'expires_at'");
									if($hasExp && mysqli_num_rows($hasExp) == 0){
										@mysqli_query($connLocal, "ALTER TABLE solicitacoes_assinatura ADD COLUMN expires_at DATETIME NULL");
									}
									$sqlPend = "
										SELECT COUNT(*) AS total
										FROM assinantes a
										JOIN solicitacoes_assinatura s ON s.id = a.id_solicitacao
										WHERE a.enti_nb_id = ?
											AND LOWER(TRIM(a.status)) = 'pendente'
											AND a.ordem = (
												SELECT MIN(a2.ordem)
												FROM assinantes a2
												WHERE a2.id_solicitacao = a.id_solicitacao
													AND LOWER(TRIM(a2.status)) = 'pendente'
											)
											AND (s.status = 'pendente' OR s.status = 'em_progresso')
											AND (
												s.expires_at IS NULL
												OR s.expires_at = '0000-00-00 00:00:00'
												OR UTC_TIMESTAMP() <= s.expires_at
											)
									";
									$stmtPend = mysqli_prepare($connLocal, $sqlPend);
									if($stmtPend){
										mysqli_stmt_bind_param($stmtPend, "i", $entiSess);
										mysqli_stmt_execute($stmtPend);
										$resPend = mysqli_stmt_get_result($stmtPend);
										$rowPend = $resPend ? mysqli_fetch_assoc($resPend) : null;
										$assinPendCount = intval($rowPend["total"] ?? 0);
									}
								}
							}

							// ── Notificações do funcionário (tabela notificacoes) ──
							// Usadas pelos documentos notificados para visualização (módulo de termos) e
							// por outros avisos que registram o destinatário na entidade.
							$__docNotifItens = [];
							if($entiSess > 0 && $connLocal){
								$hasNotf = mysqli_query($connLocal, "SHOW TABLES LIKE 'notificacoes'");
								if($hasNotf && mysqli_num_rows($hasNotf) > 0){
									$stmtDocNotf = mysqli_prepare($connLocal, "SELECT notf_nb_id, notf_tx_titulo, notf_tx_mensagem, notf_tx_link, notf_tx_dataCadastro
										FROM notificacoes
										WHERE notf_nb_entidade = ? AND LOWER(TRIM(notf_tx_status)) = 'nao_lida'
										ORDER BY notf_nb_id DESC LIMIT 5");
									if($stmtDocNotf){
										mysqli_stmt_bind_param($stmtDocNotf, "i", $entiSess);
										mysqli_stmt_execute($stmtDocNotf);
										$resDocNotf = mysqli_stmt_get_result($stmtDocNotf);
										while($resDocNotf && ($rowDocNotf = mysqli_fetch_assoc($resDocNotf))){
											$__docNotifItens[] = $rowDocNotf;
										}
										mysqli_stmt_close($stmtDocNotf);
									}
								}
							}

							// ── Sino de notificações de gestão (não conformidade, jornada crítica, CNH, férias) ──
							// Só para quem não é operacional (mesmo público da Torre de Comando) e só se o
							// tenant atual tiver o motor de notificações (armazem_paraiba/notificacoes.php).
							$__notifItens = [];
							$__notifPref = ["categorias" => [], "email_ativo" => false, "email" => ""];
							$__notifCategorias = [];
							$__nivelAtual = strval($_SESSION["user_tx_nivel"] ?? "");
							$__ehOperacional = in_array($__nivelAtual, ["Motorista", "Ajudante", "Funcionário", "Terceirizado"], true);
							$__caminhoNotificacoes = $_SERVER["DOCUMENT_ROOT"].$_ENV["APP_PATH"].$_ENV["CONTEX_PATH"]."/notificacoes.php";
							if($connLocal && file_exists($__caminhoNotificacoes)){
								include_once $__caminhoNotificacoes;
								if(function_exists("notificacao_carregar_preferencia")){
									$__usuarioIdSessao = intval($_SESSION["user_nb_id"] ?? 0);
									$__notifPref = notificacao_carregar_preferencia($__usuarioIdSessao);
									// Funcionários (operacionais) sempre recebem avisos de treinamento
									if($__ehOperacional && !in_array("treinamento", $__notifPref["categorias"], true)){
										$__notifPref["categorias"][] = "treinamento";
									}
									$__notifCategorias = notificacao_categorias_disponiveis();
									$__notifItens = notificacao_calcular($__notifPref["categorias"]);
								}
							}
							$__docNotifCount = count($__docNotifItens);
							$__notifTotal = $assinPendCount + $__docNotifCount + count($__notifItens);
						?>
						<ul class="nav navbar-nav pull-right">
							<li class="droddown dropdown-separator">

							</li>
							<?php if(!empty($__notifCategorias)): ?>
							<!-- INICIO SINO DE NOTIFICAÇÕES (gestão) -->
							<li class="dropdown dropdown-separator">
								<a href="javascript:;" id="notifSinoToggle" class="dropdown-toggle" data-toggle="dropdown" data-hover="dropdown" data-close-others="true" style="text-decoration: none; margin: 0px 5px; display: flex; align-items: center; justify-content: center; position: relative;" title="Notificações">
									<i class="fa fa-bell" style="font-size: 18px; color: <?=($__notifTotal > 0 ? "#F3C200" : "#9aa3ad")?>;"></i>
									<?php if($__notifTotal > 0): ?>
										<span class="badge badge-danger" style="position:absolute; top:-2px; right:-4px; font-size:10px; padding:2px 5px; border-radius:10px;"><?=intval($__notifTotal)?></span>
									<?php endif; ?>
								</a>
								<ul id="notifSinoMenu" class="dropdown-menu dropdown-menu-default notif-sino-menu">
									<li style="padding:10px 14px; border-bottom:1px solid #eee; font-weight:600; color:#333;">Notificações</li>
									<?php if($assinPendCount > 0): ?>
										<li>
											<a href="<?=$CONTEX["path"]?>/assinatura/pendentes.php" style="display:block; padding:10px 14px; border-bottom:1px solid #f2f2f2;">
												<div style="font-weight:600; color:#333; font-size:13px;"><i class="fa fa-file-text-o" style="color:#F3C200; margin-right:6px;"></i><?=$assinPendCount?> documento(s) pendente(s)</div>
												<div style="font-size:12px; color:#888; margin-top:2px;">Aguardando sua assinatura</div>
											</a>
										</li>
									<?php endif; ?>
									<?php foreach($__docNotifItens as $__docNotf): ?>
										<?php
											$__docNotfLink = trim(strval($__docNotf["notf_tx_link"] ?? ""));
											if($__docNotfLink === ""){
												$__docNotfLink = $CONTEX["path"] . "/meus_documentos.php";
											}
										?>
										<li>
											<a href="<?=htmlspecialchars($__docNotfLink, ENT_QUOTES, "UTF-8")?>" style="display:block; padding:10px 14px; border-bottom:1px solid #f2f2f2;">
												<div style="font-weight:600; color:#333; font-size:13px;"><i class="fa fa-bell-o" style="color:#2f6fa3; margin-right:6px;"></i><?=htmlspecialchars(strval($__docNotf["notf_tx_titulo"] ?? ""), ENT_QUOTES, "UTF-8")?></div>
												<div style="font-size:12px; color:#888; margin-top:2px;"><?=htmlspecialchars(strval($__docNotf["notf_tx_mensagem"] ?? ""), ENT_QUOTES, "UTF-8")?></div>
											</a>
										</li>
									<?php endforeach; ?>
									<?php foreach($__notifItens as $__item): ?>
										<li>
											<a href="<?=$CONTEX["path"]?>/<?=htmlspecialchars($__item["link"])?>" style="display:block; padding:10px 14px; border-bottom:1px solid #f2f2f2;">
												<div style="font-weight:600; color:#333; font-size:13px;"><i class="fa <?=htmlspecialchars($__item["icone"])?>" style="color:<?=htmlspecialchars($__item["cor"])?>; margin-right:6px;"></i><?=htmlspecialchars($__item["titulo"])?></div>
												<div style="font-size:12px; color:#888; margin-top:2px;"><?=htmlspecialchars($__item["texto"])?></div>
											</a>
										</li>
									<?php endforeach; ?>
									<?php if($__notifTotal == 0): ?>
										<li style="padding:16px 14px; text-align:center; color:#999; font-size:12.5px;">Nenhuma notificação no momento.</li>
									<?php endif; ?>
									<li style="padding:8px 14px; text-align:center; border-top:1px solid #eee;">
										<a href="javascript:;" id="btnConfigurarNotificacoes" style="font-size:12.5px; font-weight:600; color:#2f6fa3;">
											<i class="fa fa-cog"></i> Configurar notificações
										</a>
									</li>
								</ul>
							</li>
							<!-- FIM SINO DE NOTIFICAÇÕES (gestão) -->
							<script>
							/* Sino no celular/tablet:
							   1) o abre-e-fecha sozinho vinha do plugin de "hover" do tema (data-hover),
							      que abria no toque e o clique em seguida fechava. Em tela pequena o
							      clique passa a ser controlado aqui, sem o Bootstrap nem o hover;
							   2) o painel é posicionado fixo na tela, logo abaixo do sino, para não
							      ser cortado pelas bordas do cabeçalho. */
							(function(){
								if(!window.jQuery) return;
								jQuery(function($){
									var $sino = $("#notifSinoToggle");
									var $menu = $("#notifSinoMenu");
									if(!$sino.length || !$menu.length) return;
									var $item = $sino.closest("li");

									function telaPequena(){
										return window.innerWidth <= 991;
									}

									function posicionarMenuSino(){
										if(!telaPequena()){
											$menu.css("top", "");
											return;
										}
										var area = $sino[0].getBoundingClientRect();
										$menu.css("top", Math.round(area.bottom + 6) + "px");
									}

									// Em tela pequena, tira o sino das mãos do Bootstrap e do plugin de hover.
									if(telaPequena()){
										$sino.removeAttr("data-toggle").removeAttr("data-hover").attr("data-close-others", "false");
									}

									$sino.on("click", function(evento){
										if(!telaPequena()){
											setTimeout(posicionarMenuSino, 0);
											return;
										}
										evento.preventDefault();
										evento.stopPropagation();
										var vaiAbrir = !$item.hasClass("open");
										$(".dropdown.open").removeClass("open");
										$item.toggleClass("open", vaiAbrir);
										if(vaiAbrir) posicionarMenuSino();
									});

									// Fecha ao tocar fora, ao rolar a página ou com Esc.
									$(document).on("click touchstart", function(evento){
										if(!telaPequena() || !$item.hasClass("open")) return;
										if(!$(evento.target).closest($item).length) $item.removeClass("open");
									});
									$(document).on("keyup", function(evento){
										if(evento.key === "Escape") $item.removeClass("open");
									});

									$item.on("shown.bs.dropdown", posicionarMenuSino);
									$(window).on("resize orientationchange", function(){
										if(!telaPequena()) $item.removeClass("open");
										posicionarMenuSino();
									});
								});
							})();
							</script>
							<?php else: ?>
							<li class="dropdown dropdown-separator ">
								<a href="<?=$CONTEX["path"]?>/assinatura/pendentes.php" style="text-decoration: none; margin: 0px 5px; display: flex; align-items: center; justify-content: center; position: relative;" title="Documentos pendentes de assinatura">
									<i class="fa fa-bell" style="font-size: 18px; color: <?=($assinPendCount > 0 ? "#F3C200" : "#9aa3ad")?>;"></i>
									<?php if($assinPendCount > 0): ?>
										<span class="badge badge-danger" style="position:absolute; top:-2px; right:-4px; font-size:10px; padding:2px 5px; border-radius:10px;"><?=intval($assinPendCount)?></span>
									<?php endif; ?>
								</a>
							</li>
							<?php endif; ?>


							<!-- INICIO USER LOGIN DROPDOWN -->
							<li class="dropdown dropdown-user dropdown-dark">
								<a href="javascript:;" class="dropdown-toggle" data-toggle="dropdown" data-hover="dropdown" data-close-others="true">
									<img alt="" class="img-circle" src="<?=(!empty($_SESSION["user_tx_foto"])? $_ENV["APP_PATH"].$_ENV["CONTEX_PATH"]."/".$_SESSION["user_tx_foto"]: $_ENV["APP_PATH"]."/contex20/img/user.png")?>">
									<span class="username username-hide-mobile"><?=$_SESSION["user_tx_login"]?></span>
								</a>
								<ul class="dropdown-menu dropdown-menu-default">
									<li>
										<a href="<?=$CONTEX["path"]?>/cadastro_usuario.php?id=<?=$_SESSION["user_nb_id"]?>">
											<i class="icon-user"></i> Perfil </a>
									</li>
									<?php if(file_exists($_SERVER["DOCUMENT_ROOT"].$_ENV["APP_PATH"].$_ENV["CONTEX_PATH"]."/meus_documentos.php")): ?>
									<li>
										<a href="<?=$CONTEX["path"]?>/meus_documentos.php">
											<i class="icon-docs"></i> Meus documentos </a>
									</li>
									<?php endif; ?>
									<li class="divider"> </li>
									<li>
										<a href="<?=$CONTEX["path"]?>/logout.php">
											<i class="icon-key"></i> Sair </a>
									</li>
									
								</ul>
								<li class="dropdown dropdown-separator ">
								<a href="<?=$CONTEX["path"]?>/logout.php" style="color: #F3565D; text-decoration: none; margin: 0px 5px; display: flex; align-items: center; justify-content: center;" title="Sair">
									<i class="icon-logout" style="font-size: 20px;"></i>
								</a>
							</li>
							</li>
							<!-- FIM USER LOGIN DROPDOWN -->
							<!-- INICIO QUICK SIDEBAR TOGGLER -->
							<!-- <li class="dropdown dropdown-extended quick-sidebar-toggler">
												<i class="icon-logout"></i>
											</li> -->
							<!-- FIM QUICK SIDEBAR TOGGLER -->
						</ul>

						<?php if(!$__ehOperacional && !empty($__notifCategorias)): ?>
						<!-- INICIO MODAL: CONFIGURAR NOTIFICAÇÕES -->
						<div class="modal fade" id="modalConfigurarNotificacoes" tabindex="-1" role="dialog">
							<div class="modal-dialog">
								<div class="modal-content">
									<div class="modal-header">
										<button type="button" class="close" data-dismiss="modal">&times;</button>
										<h4 class="modal-title"><i class="fa fa-bell"></i> Configurar notificações</h4>
									</div>
									<div class="modal-body">
										<p style="color:#777; font-size:12.5px;">Escolha o que deve aparecer no sino.</p>
										<?php foreach($__notifCategorias as $__chave => $__rotulo): ?>
											<div class="checkbox-list" style="margin-bottom:8px;">
												<label style="font-weight:normal;">
													<input type="checkbox" class="notif-categoria" value="<?=htmlspecialchars($__chave)?>" <?=in_array($__chave, $__notifPref["categorias"], true) ? "checked" : ""?>>
													<?=htmlspecialchars($__rotulo)?>
												</label>
											</div>
										<?php endforeach; ?>
										<hr>
										<div class="checkbox-list" style="margin-bottom:8px;">
											<label style="font-weight:normal;">
												<input type="checkbox" id="notifEmailAtivo" <?=$__notifPref["email_ativo"] ? "checked" : ""?>>
												Também quero receber por e-mail
											</label>
										</div>
										<div class="form-group">
											<label>E-mail para receber as notificações</label>
											<input type="email" class="form-control" id="notifEmailEndereco" placeholder="seuemail@empresa.com.br" value="<?=htmlspecialchars($__notifPref["email"])?>">
										</div>
									</div>
									<div class="modal-footer">
										<button type="button" class="btn btn-default" data-dismiss="modal">Cancelar</button>
										<button type="button" class="btn blue" id="btnSalvarNotificacoes">Salvar</button>
									</div>
								</div>
							</div>
						</div>
						<!-- FIM MODAL: CONFIGURAR NOTIFICAÇÕES -->
						<script>
						(function(){
							if(!window.jQuery) return;
							jQuery(function($){
								$("#btnConfigurarNotificacoes").on("click", function(){
									$("#modalConfigurarNotificacoes").modal("show");
								});
								$("#btnSalvarNotificacoes").on("click", function(){
									var categorias = [];
									$(".notif-categoria:checked").each(function(){ categorias.push($(this).val()); });
									var emailAtivo = $("#notifEmailAtivo").is(":checked");
									var email = $("#notifEmailEndereco").val();
									if(emailAtivo && !email){
										alert("Informe um e-mail para ativar o envio por e-mail.");
										return;
									}
									var $btn = $(this);
									$btn.prop("disabled", true).text("Salvando...");
									$.ajax({
										url: "<?=$CONTEX["path"]?>/notificacao_preferencia_salvar.php",
										method: "POST",
										contentType: "application/json",
										data: JSON.stringify({ categorias: categorias, email_ativo: emailAtivo, email: email }),
										dataType: "json"
									}).done(function(json){
										if(json && json.ok){
											window.location.reload();
										}else{
											alert((json && json.msg) ? json.msg : "Não foi possível salvar. Tente novamente.");
											$btn.prop("disabled", false).text("Salvar");
										}
									}).fail(function(){
										alert("Sem comunicação com o servidor.");
										$btn.prop("disabled", false).text("Salvar");
									});
								});
							});
						})();
						</script>
						<?php endif; ?>
					</div>
					<!-- INICIO RESPONSIVE MENU TOGGLER -->
					<a href="javascript:;" class="menu-toggler"></a>
					<!-- FIM RESPONSIVE MENU TOGGLER -->
				</div>
				<!-- FIM TOP NAVIGATION MENU -->
			</div>
		</div>
		<!-- FIM HEADER TOP -->
		<?php include($_SERVER["DOCUMENT_ROOT"].$_ENV["APP_PATH"].$_ENV["CONTEX_PATH"]."/menu.php");?>
	</div>
	<!-- FIM HEADER -->

	<?php
	/*Descomentar quando for utilizar.
		if ($relatorio == "1") {
			echo
				"<style>
					@media print {
						body {
							zoom: 70%;
							margin: 0;
							padding: 0;
						}
						table {
							zoom: 70%;
						}
					}
				</style>"
			;
		}
	*/
	?>

	<!-- INICIO CONTAINER -->
	<div class="page-container">
		<!-- INICIO CONTENT -->
		<div class="page-content-wrapper">
			<!-- INICIO CONTENT BODY -->
			<!-- INICIO PAGE HEAD-->
			<div class="page-head">
				<div class="container-fluid">
					<!-- INICIO PAGE TITLE -->
					<div class="page-title">
						<h1><?=$nome_pagina.(is_int(strpos($_SERVER["REQUEST_URI"], "dev")) ? " (Dev)" : "")?> </h1>
					</div>
					<!-- FIM PAGE TITLE -->
				</div>
			</div>
			<!-- FIM PAGE HEAD-->

			<!-- INICIO PAGE CONTENT BODY -->
			<div class="page-content">
				<div class="container-fluid">
					<!-- INICIO PAGE CONTENT INNER -->
					<div class="page-content-inner">
						<div class="row ">
							<div class="col-md-12">
