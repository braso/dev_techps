<?php
	/* Modo debug
		ini_set("display_errors", 1);
		error_reporting(E_ALL);

		header("Expires: 01 Jan 2001 00:00:00 GMT");
		header("Cache-Control: no-cache, no-store, must-revalidate"); // HTTP 1.1.
		header("Pragma: no-cache"); // HTTP 1.0.
	//*/

	/* ANTES do conecta.php, de propósito: o contex20/funcoes.php, que o
	   conecta inclui, executa o dispatcher do $_POST["acao"] ali dentro. Uma
	   função que a tela só carregue depois do conecta não existe na hora em
	   que a ação é chamada — a página renderizava só o título e morria com
	   "Call to undefined function". O funcoes_ponto.php tem a mesma nota no
	   topo, pelo mesmo motivo. */
	require_once __DIR__ . "/funcoes_dia_semana.php";

	include "conecta.php";

	// Verificação e criação da coluna turno
	if(mysqli_num_rows(query("SHOW COLUMNS FROM parametro LIKE 'para_tx_turno'")) == 0){
		query("ALTER TABLE parametro ADD COLUMN para_tx_turno CHAR(1) COMMENT 'M-Manhã, T-Tarde, V-Vespertino, N-Noite, D-Diurno'");
	}

	// Verificação e criação da coluna Categoria
	if(mysqli_num_rows(query("SHOW COLUMNS FROM parametro LIKE 'para_tx_categoria'")) == 0){
		query("ALTER TABLE parametro ADD COLUMN para_tx_categoria VARCHAR(100) COMMENT 'Categoria Sindical'");
	}

	// Verificação e criação da coluna Sindicato
	if(mysqli_num_rows(query("SHOW COLUMNS FROM parametro LIKE 'para_tx_sindicato'")) == 0){
		query("ALTER TABLE parametro ADD COLUMN para_tx_sindicato VARCHAR(100) COMMENT 'Sindicato'");
	}

	// Verificação e criação da coluna Pagar Adicional Noturno
	if(mysqli_num_rows(query("SHOW COLUMNS FROM parametro LIKE 'para_tx_pagarAdicNoturno'")) == 0){
		query("ALTER TABLE parametro ADD COLUMN para_tx_pagarAdicNoturno VARCHAR(3) DEFAULT 'sim' COMMENT 'Pagar Adicional Noturno (sim/nao)'");
	}

	/* A regra do DSR mora em funcoes_dia_semana.php, incluído no topo. Aqui só
	   as colunas, que dependem do query() do conecta. */
	diaSemanaGarantirColunasEscala();

	// Verificação e criação da coluna Abonar Feriado Escala
	if(mysqli_num_rows(query("SHOW COLUMNS FROM parametro LIKE 'para_tx_abonarFeriadoEscala'")) == 0){
		query("ALTER TABLE parametro ADD COLUMN para_tx_abonarFeriadoEscala ENUM('sim','nao') NOT NULL DEFAULT 'nao' COMMENT 'Feriado trabalhado na escala paga a faixa extraordinaria'");
	}

	// Criação da tabela feriado_parametro se não existir
	function ensureFeriadoParametroSchema(){
		$exists = mysqli_fetch_assoc(query(
			"SELECT 1 AS ok FROM information_schema.TABLES
				WHERE TABLE_SCHEMA = (SELECT DATABASE())
					AND TABLE_NAME = 'feriado_parametro'
				LIMIT 1"
		));
		if(empty($exists)){
			query(
				"CREATE TABLE IF NOT EXISTS feriado_parametro (
					feit_nb_id INT AUTO_INCREMENT PRIMARY KEY,
					feit_nb_parametro INT NOT NULL,
					feit_tx_titulo VARCHAR(255) NOT NULL,
					feit_tx_data DATE NOT NULL,
					feit_tx_status VARCHAR(10) DEFAULT 'ativo',
					feit_nb_userCadastro INT DEFAULT NULL,
					feit_tx_dataCadastro DATETIME DEFAULT NULL,
					KEY idx_parametro (feit_nb_parametro),
					KEY idx_data (feit_tx_data)
				) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_unicode_ci;"
			);
		}
	}

	function carregarJSFormParametro(){
		global $a_mod;

		$camposHora = [
			campo("Inicio", "horaInicio", "", 1, "MASCARA_HORA", "maxlength='4'"),
			campo("Fim", "horaFim", "", 1, "MASCARA_HORA", "maxlength='4'"),
			campo("Intervalos", "intervaloInterno", "", 1, "MASCARA_HORA", "maxlength='4'"),
		];

		echo 
			"<script>
				camposHora = ".json_encode($camposHora).";
				camposDsrEscala = ".json_encode(camposDsrEscalaDia($a_mod?? [])).";
				diasEscala = ".json_encode($a_mod["diasEscala"]?? []).";

				semana = ['(Dom)', '(Seg)', '(Ter)', '(Qua)', '(Qui)', '(Sex)', '(Sab)'];

				function atualizarDiaSemana(){
					qtdLinhas = document.getElementById('periodicidade').value;

					dataSelecionada = document.getElementById('dataInicio').value.split('-');
					dataSelecionada = new Date(dataSelecionada[0], parseInt(dataSelecionada[1])-1, dataSelecionada[2]);
					if(qtdLinhas == 7){
						semanaInvertida = (semana.slice(dataSelecionada.getDay())).concat(semana.slice(0, dataSelecionada.getDay()));
						console.log(semanaInvertida);
					}else{
						semanaInvertida = ['', '', '', '', '', '', ''];
					}
					
					for(f = 0; f < document.getElementsByClassName('diaSemana').length && f < 7; f++){
						document.getElementsByClassName('diaSemana')[f].innerHTML = semanaInvertida[f];
					}
					
				}

				function atualizarLinhasEscala(qtdLinhas){
					if(document.getElementsByClassName('linhaDiaEscala').length > qtdLinhas){
						for(i = document.getElementsByClassName('linhaDiaEscala').length; i > qtdLinhas ; i--){
							document.getElementById('linhaDiaEscala_'+i).remove();
						}
					}

					for(i = 1; i <= qtdLinhas; i++){
						if(document.getElementById('linhaDiaEscala_'+i) != null){
							continue;
						}
						
						var linha = document.createElement('div');
						linha.className = 'linhaDiaEscala';
						linha.id = 'linhaDiaEscala_'+i;
						linha.innerHTML = '<div class=\"labelDiaEscala\">Dia '+i+'<div class=\"diaSemana\"></div></div>'+camposHora[0] + camposHora[1] + camposHora[2]
							+ camposDsrEscala.replace(/__N__/g, i);

						/* appendChild, e nao innerHTML +=: o += reserializa o
						   container inteiro a cada volta, e valor digitado e
						   caixa marcada nao viajam no HTML \u2014 some tudo o que
						   estava nas linhas anteriores. */
						document.getElementById('divHorasEscala').appendChild(linha);
					}
					
					atualizarDiaSemana();

					linhasDiaEscala = document.getElementsByClassName('linhaDiaEscala');
					for(i = 1; i <= linhasDiaEscala.length; i++){
						linhasDiaEscala[i-1].getElementsByTagName('input')[0].name = 'horaInicio_'+i;
						linhasDiaEscala[i-1].getElementsByTagName('input')[1].name = 'horaFim_'+i;
						linhasDiaEscala[i-1].getElementsByTagName('input')[2].name = 'intervaloInterno_'+i;

						if(diasEscala[i-1] != undefined){
							linhasDiaEscala[i-1].getElementsByTagName('input')[0].value = diasEscala[i-1].esca_tx_horaInicio ?? diasEscala[i-1][0] ?? '';
							linhasDiaEscala[i-1].getElementsByTagName('input')[1].value = diasEscala[i-1].esca_tx_horaFim ?? diasEscala[i-1][1] ?? '';
							linhasDiaEscala[i-1].getElementsByTagName('input')[2].value = diasEscala[i-1].esca_tx_intervaloInterno ?? diasEscala[i-1][2] ?? '';

							/* O name do DSR ja sai numerado do PHP, por isso ele
							   nao entra na renomeacao acima. Aqui so volta o que
							   estava gravado. */
							var caixaDsr = linhasDiaEscala[i-1].querySelector('input[type=checkbox]');
							if(caixaDsr){
								caixaDsr.checked = ((diasEscala[i-1].esca_tx_ehDsr ?? diasEscala[i-1][3] ?? '') == 'sim');
							}

							var selPerc = linhasDiaEscala[i-1].querySelector('select');
							if(selPerc){
								selPerc.value = diasEscala[i-1].esca_nb_percTrabalhado ?? diasEscala[i-1][4] ?? '';
							}
						}
					}
				}

				function camposEscala(campoSelecionado){
					tipo = (campoSelecionado == 'escala')+(campoSelecionado == 'horas_por_dia')*2;
					
					if(campoSelecionado == 'escala'){
						atualizarLinhasEscala(document.getElementById('periodicidade').value);
					}else if(campoSelecionado == 'horas_por_dia'){
						document.getElementById('divHorasEscala').innerHTML = '';
					}

					document.getElementById('periodicidade').parentElement.hidden 	= !(tipo == 1);
					document.getElementById('dataInicio').parentElement.hidden 		= !(tipo == 1);
					if(document.getElementById('turno_wrapper')){
						document.getElementById('turno_wrapper').hidden = !(tipo == 1);
					}
					document.getElementsByName('divJornada')[0].hidden 	= !(tipo == 2);

					// Mostra checkbox de abonar feriado apenas no modo escala
					var divFeriado = document.getElementById('div_abonar_feriado_escala');
					if(divFeriado){
						divFeriado.style.display = (tipo == 1) ? 'block' : 'none';
					}
				}

				".(empty($a_mod["para_tx_tipo"])? "camposEscala('horas_por_dia')": "camposEscala('{$a_mod["para_tx_tipo"]}')").";

				function remover_arquivo(id, idArq, arquivo, acao ){
					if (confirm('Deseja realmente excluir o arquivo '+arquivo+'?')){
						document.form_excluir_arquivo.idParametro.value = id;
						document.form_excluir_arquivo.idArq.value = idArq;
						document.form_excluir_arquivo.acao.value = acao;
						document.form_excluir_arquivo.submit();
					}
				}

	function downloadArquivo(id, caminho, acao){
		document.form_download_arquivo.idParametro.value = id;
		document.form_download_arquivo.caminho.value = caminho;
		document.form_download_arquivo.acao.value = acao;
		document.form_download_arquivo.submit();
	}

				// Feriados CCT
				document.addEventListener('DOMContentLoaded', function(){
					var container = document.getElementById('containerFeriadosCCT');
					if(!container) return;

					document.getElementById('addFeriadoCCT').addEventListener('click', function(){
						var div = document.createElement('div');
						div.className = 'row-feriado-cct';
						div.style.cssText = 'display:flex; gap:10px; align-items:center; margin-bottom:8px;';
						div.innerHTML = '<div class=\"col-sm-4\"><label style=\"font-weight:normal;\">Título</label><input type=\"text\" name=\"feriado_titulo[]\" class=\"form-control input-sm\" maxlength=\"65\"></div><div class=\"col-sm-3\"><label style=\"font-weight:normal;\">Data</label><input type=\"date\" name=\"feriado_data[]\" class=\"form-control input-sm\"></div><div style=\"margin-top:22px;\"><button type=\"button\" class=\"btn btn-danger btn-sm remover-feriado\" title=\"Remover\">&times;</button></div>';
						container.appendChild(div);
					});

					container.addEventListener('click', function(e){
						if(e.target.classList.contains('remover-feriado')){
							e.target.closest('.row-feriado-cct').remove();
						}
					});
				});

				// Campos do totem facial: so ficam editaveis quando o Acordo Sindical esta
				// marcado como Sim. O Horario do almoco pre assinalado e a flag de jornada
				// minima de 6h so habilitam quando o select de almoco pre assinalado
				// tambem esta como Sim.
				function atualizarCamposAcordo(){
					var selAcordo = document.getElementsByName('acordo')[0];
					var selPre = document.getElementsByName('almocoPreAssinalado')[0];
					var acordoSim = !!(selAcordo && selAcordo.value === 'sim');
					var preSim = !!(selPre && selPre.value === 'sim');
					document.querySelectorAll('.campo-acordo-totem').forEach(function(bloco){
						var ehHorarioAlmoco = bloco.classList.contains('campo-almoco-pre');
						var habilitar = acordoSim && (!ehHorarioAlmoco || preSim);
						bloco.style.opacity = habilitar ? '1' : '0.55';
						bloco.querySelectorAll('input, select').forEach(function(el){ el.disabled = !habilitar; });
					});
				}

				// Lembrete de jornada: as opções acompanham o Acordo Sindical.
				// Com acordo: 10:00 a 11:30 (limite de 12:00). Sem acordo: 09:00 e 09:30 (limite de 10:00).
				function opcoesLembreteJornada(){
					var selAcordo = document.getElementsByName('acordo')[0];
					var acordoSim = !!(selAcordo && selAcordo.value === 'sim');
					return acordoSim ? ['10:00', '10:30', '11:00', '11:30'] : ['09:00', '09:30'];
				}

				function atualizarLembreteJornada(){
					var chk = document.querySelector('input[type=checkbox][name=lembreteJornada]');
					var sel = document.getElementsByName('lembreteJornadaTempo')[0];
					var div = document.getElementById('div_lembrete_jornada_tempo');
					if(!chk || !sel || !div) return;

					div.style.display = chk.checked ? 'block' : 'none';

					var opcoes = opcoesLembreteJornada();
					var valorAtual = sel.value;
					var valoresAtuais = Array.prototype.map.call(sel.options, function(o){ return o.value; });
					if(valoresAtuais.join('|') !== opcoes.join('|')){
						while(sel.options.length){ sel.remove(0); }
						opcoes.forEach(function(tempo){
							var opt = document.createElement('option');
							opt.value = tempo;
							opt.text = tempo;
							sel.appendChild(opt);
						});
						sel.value = opcoes.indexOf(valorAtual) >= 0 ? valorAtual : opcoes[0];
					}
				}

				(function(){
					var selAcordo = document.getElementsByName('acordo')[0];
					if(selAcordo){
						selAcordo.addEventListener('change', atualizarCamposAcordo);
						selAcordo.addEventListener('change', atualizarLembreteJornada);
					}
					var selPre = document.getElementsByName('almocoPreAssinalado')[0];
					if(selPre){ selPre.addEventListener('change', atualizarCamposAcordo); }
					atualizarCamposAcordo();
					atualizarLembreteJornada();
				})();
	</script>"
		;

	}

	function atualizarDocumento() {
		$idDoc = intval($_POST["idDoc"] ?? 0);
		$nome = $_POST["file-name-edit"] ?? '';
		$descricao = $_POST["description-text-edit"] ?? '';
		$visibilidade = $_POST["visibilidade-edit"] ?? 'nao';
		$dataVenc = $_POST["data_vencimento_edit"] ?? null;
		$doc = mysqli_fetch_assoc(query("SELECT * FROM documento_parametro WHERE docu_nb_id = {$idDoc} LIMIT 1;"));
		if (empty($doc)) {
			set_status("Registro não encontrado.");
			$_POST["id"] = $_POST["idParametro"];
			modificarParametro();
			exit;
		}
		$errorMsg = "";
		$novoTipo = isset($_POST["tipo_documento_edit"]) ? intval($_POST["tipo_documento_edit"]) : 0;
		$novoSetor = isset($_POST["setor-edit"]) ? intval($_POST["setor-edit"]) : 0;
		$novoSubSetor = isset($_POST["sub-setor-edit"]) ? intval($_POST["sub-setor-edit"]) : 0;
		$tipoUsado = $novoTipo > 0 ? $novoTipo : intval($doc["docu_tx_tipo"]);
		$subgrupoUsado = $novoSubSetor > 0 ? $novoSubSetor : 0;
		$obg = mysqli_fetch_assoc(query("SELECT tipo_tx_vencimento FROM tipos_documentos WHERE tipo_nb_id = {$tipoUsado} LIMIT 1;"));
		if (($obg["tipo_tx_vencimento"] ?? 'nao') === 'sim' && (empty($dataVenc) || $dataVenc === "0000-00-00")) {
			$errorMsg = "Campo obrigatório não preenchidos: Data de Vencimento";
		}
		if ($subgrupoUsado > 0) {
			$rows = mysqli_fetch_all(query(
				"SELECT docu_tx_nome FROM documento_parametro WHERE docu_tx_tipo = {$tipoUsado}
				AND docu_nb_sbgrupo = {$subgrupoUsado} AND para_nb_id = {$doc["para_nb_id"]}
				AND docu_nb_id <> {$idDoc}"), MYSQLI_ASSOC);
		} else {
			$rows = mysqli_fetch_all(query(
				"SELECT docu_tx_nome FROM documento_parametro WHERE docu_tx_tipo = {$tipoUsado}
				AND (docu_nb_sbgrupo IS NULL OR docu_nb_sbgrupo = 0) AND para_nb_id = {$doc["para_nb_id"]}
				AND docu_nb_id <> {$idDoc}"), MYSQLI_ASSOC);
		}
		$buscaNormalizada = normalizar($nome);
		$encontrado = array_filter(array_column($rows, 'docu_tx_nome'), fn($n) => normalizar($n) === $buscaNormalizada);
		if (!empty($encontrado)) {
			$errorMsg = "Já existe um documento com esse nome para o tipo selecionado.";
		}
		$novoCaminho = null;
		$novoAssinado = $doc["docu_tx_assinado"] ?? "nao";
		$arquivoEdit = $_FILES["file-edit"] ?? null;
		/* Entra quando um arquivo foi escolhido, mesmo que o envio tenha
		   falhado. Antes a condição exigia UPLOAD_ERR_OK: arquivo acima do
		   limite do servidor caía fora do if e a tela dizia "atualizado com
		   sucesso" mantendo o arquivo antigo, sem avisar nada. */
		if (!$errorMsg && $arquivoEdit && ($arquivoEdit["error"] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
			$conferencia = documentoValidarAnexo($arquivoEdit);
			if (!$conferencia["ok"]) {
				$errorMsg = $conferencia["erro"];
			} else {
				$extensaoArquivo = $conferencia["extensao"];
				$nomeSeguro = documentoNomeSeguro($arquivoEdit["name"] ?? "", $extensaoArquivo);
				$pasta = "arquivos/parametro/" . intval($doc["para_nb_id"]) . "/";
				if (!is_dir($pasta)) { mkdir($pasta, 0777, true); }
				$novoCaminho = $pasta . $nomeSeguro;
				if (file_exists($novoCaminho)) {
					$info = pathinfo($nomeSeguro);
					$base = $info["filename"];
					$ext = isset($info["extension"]) ? '.' . $info["extension"] : '';
					$nomeSeguro = $base . '_' . time() . $ext;
					$novoCaminho = $pasta . $nomeSeguro;
				}
				if ($extensaoArquivo === "pdf" && function_exists("temAssinaturaRapido")) {
					$novoAssinado = temAssinaturaRapido($arquivoEdit["tmp_name"]) ? "sim" : "nao";
				} else {
					$novoAssinado = "nao";
				}
				if (!move_uploaded_file($arquivoEdit["tmp_name"], $novoCaminho)) {
					$errorMsg = "Falha ao mover o arquivo para o diretório de destino.";
					$novoCaminho = null;
				}
			}
		}
		if (!empty($errorMsg)) {
			set_status("ERRO: ".$errorMsg);
			$_POST["id"] = $_POST["idParametro"];
			modificarParametro();
			exit;
		}
		$campos = ["docu_tx_nome","docu_tx_descricao","docu_tx_datavencimento","docu_tx_visivel","docu_tx_tipo","docu_nb_sbgrupo"];
		$valores = [$nome,$descricao,$dataVenc,$visibilidade,$tipoUsado,($subgrupoUsado > 0 ? $subgrupoUsado : null)];
		if ($novoCaminho) {
			$campos[] = "docu_tx_caminho";
			$campos[] = "docu_tx_assinado";
			$valores[] = $novoCaminho;
			$valores[] = $novoAssinado;
			if (!empty($doc["docu_tx_caminho"]) && $doc["docu_tx_caminho"] !== $novoCaminho && file_exists($doc["docu_tx_caminho"])) {
				@unlink($doc["docu_tx_caminho"]);
			}
		}
		atualizar("documento_parametro", $campos, $valores, $idDoc);
		set_status("Registro atualizado com sucesso.");
		$_POST["id"] = $doc["para_nb_id"];
		modificarParametro();
		exit;
	}
	
	function excluirParametro(){
		$usuariosParametro = mysqli_fetch_all(query(
			"SELECT enti_tx_nome FROM parametro"
				." JOIN entidade ON para_nb_id = enti_nb_parametro"
				." WHERE para_nb_id = ".$_POST["id"].";"
		), MYSQLI_ASSOC);

		if(empty($usuariosParametro)){
			inactivateById("parametro", $_POST["id"]);
		}else{
			$errorMsg = [];
			foreach($usuariosParametro as $usuarioParametro){
				$errorMsg[] = $usuarioParametro["enti_tx_nome"];
			}

			set_status("ERRO: Existem motoristas vinculados a esse parâmetro.<br><div style='text-align:left;'><br>- ".implode(",<br>- ", $errorMsg)."</div>");
		}
		index();
		exit;
	}

	function enviarDocumento() {
		global $a_mod;

		if(empty($a_mod)){
			$a_mod = carregar("parametro", $_POST["idRelacionado"]);
		}

		$errorMsg = "";
		if (isset($_POST["tipo_documento"]) && !empty($_POST["tipo_documento"])) {
			$obgVencimento = mysqli_fetch_all(query("
				SELECT tipo_tx_vencimento 
				FROM tipos_documentos 
				WHERE tipo_nb_id = " . intval($_POST["tipo_documento"])
			), MYSQLI_ASSOC);

			if($obgVencimento[0]['tipo_tx_vencimento'] == 'sim' && (empty($_POST["data_vencimento"]) || $_POST["data_vencimento"] == "0000-00-00")) {
				if (empty($_POST['data_vencimento'])) {
					$errorMsg = "Campo obrigatório não preenchido: Data de Vencimento";
				}
			}
		}

		if(!empty($_POST["tipo_documento"]) && !empty($_POST["sub-setor"])) {

			$nomes_documentos_subsetor = mysqli_fetch_all(query(
				"SELECT docu_tx_nome
				FROM documento_parametro
				WHERE docu_tx_tipo = {$_POST["tipo_documento"]} AND docu_nb_sbgrupo = {$_POST["sub-setor"]} AND para_nb_id = {$_POST["idRelacionado"]}" 
			), MYSQLI_ASSOC);

			$buscaNormalizada = normalizar($_POST["file-name"]);

			$encontrado = array_filter(
				array_column($nomes_documentos_subsetor, 'docu_tx_nome'),
				fn($nome) => normalizar($nome) === $buscaNormalizada
			);

			if (!empty($encontrado)) {
				$errorMsg = "Já existe um documento com esse nome para o tipo selecionado.";
			} 

		} else if(!empty($_POST["tipo_documento"])){

			$nomes_documentos_setor = mysqli_fetch_all(query(
				"SELECT docu_tx_nome
				FROM documento_parametro
				WHERE docu_tx_tipo = {$_POST["tipo_documento"]}
				AND (docu_nb_sbgrupo IS NULL OR docu_nb_sbgrupo = 0) AND para_nb_id = {$_POST["idRelacionado"]}"
			), MYSQLI_ASSOC);

			$buscaNormalizada = normalizar($_POST["file-name"]);

			$encontrado = array_filter(
				array_column($nomes_documentos_setor, 'docu_tx_nome'),
				fn($nome) => normalizar($nome) === $buscaNormalizada
			);

			if (!empty($encontrado)) {
				$errorMsg = "Já existe um documento com esse nome para o tipo selecionado.";
			} 

		}

		if(!empty($errorMsg)){
			set_status("ERRO: ".$errorMsg);
			$_POST["id"] = $_POST["idParametro"];
			modificarParametro();
			exit;
		}


		$novoParametro = [
			"para_nb_id" => (int) $_POST["idRelacionado"],
			"docu_tx_nome" => $_POST["file-name"] ?? '',
			"docu_tx_descricao" => $_POST["description-text"] ?? '',
			"docu_tx_dataCadastro" => date("Y-m-d H:i:s"),
			"docu_tx_datavencimento" => $_POST["data_vencimento"] ?? null,
			"docu_tx_tipo" => $_POST["tipo_documento"] ?? '',
			"docu_nb_sbgrupo" => (int) $_POST["sub-setor"] ?? null,
			"docu_tx_usuarioCadastro" => (int) $_POST["idUserCadastro"],
			"docu_tx_assinado" => "nao",
			"docu_tx_visivel" => $_POST["visibilidade"] ?? 'nao'
		];
		
		$arquivo = $_FILES["file"] ?? null;

		/* Formatos aceitos, tamanho e erros de envio: regra única em
		   contex20/formatos_documento.php, que o conecta.php carrega. */
		$conferencia = documentoValidarAnexo($arquivo);
		if (!$conferencia["ok"]) {
			set_status("ERRO: " . $conferencia["erro"]);
			visualizarCadastro();
			exit;
		}
		$extensaoArquivo = $conferencia["extensao"];

		/* Nome do arquivo em disco: uma extensão só e nada que confunda o
		   sistema de arquivos. O nome que aparece na tela é outro — o
		   digitado no formulário, guardado em docu_tx_nome. */
		$nomeSeguro = documentoNomeSeguro($arquivo["name"] ?? "", $extensaoArquivo);

		$pasta_funcionario = "arquivos/parametro/" . $novoParametro["para_nb_id"] . "/";
		if (!is_dir($pasta_funcionario)) {
			mkdir($pasta_funcionario, 0777, true);
		}

		// Caminho físico usa o nome original (sanitizado)
		$novoParametro["docu_tx_caminho"] = $pasta_funcionario . $nomeSeguro;

		// Se for PDF, verifica assinatura
		if ($extensaoArquivo === "pdf" && function_exists("temAssinaturaRapido")) {
			if (temAssinaturaRapido($arquivo["tmp_name"])) {
				$novoParametro["docu_tx_assinado"] = "sim";
			}
		}

		// Evita sobrescrever arquivos já existentes
		if (file_exists($novoParametro["docu_tx_caminho"])) {
			$info = pathinfo($nomeSeguro);
			$base = $info["filename"];
			$ext = isset($info["extension"]) ? '.' . $info["extension"] : '';
			$nomeSeguro = $base . '_' . time() . $ext;
			$novoParametro["docu_tx_caminho"] = $pasta_funcionario . $nomeSeguro;
		}

		// Move o arquivo e salva no banco
		if (move_uploaded_file($arquivo["tmp_name"], $novoParametro["docu_tx_caminho"])) {
			inserir("documento_parametro", array_keys($novoParametro), array_values($novoParametro));
			set_status("Registro inserido com sucesso.");
		} else {
			set_status("Falha ao mover o arquivo para o diretório de destino.");
		}

		set_status("Registro inserido com sucesso.");
		$_POST["id"] = $novoParametro["para_nb_id"];
		modificarParametro();
		exit;
	}

	function excluir_documento(){
		query("DELETE FROM documento_parametro WHERE docu_nb_id = {$_POST["idArq"]}");
		$_POST["id"] = $_POST["idParametro"];
		modificarParametro();
		exit;
	}

	function cadastrarEscala($idParametro){
		/* As colunas de DSR podem nao existir numa base que ainda nao abriu
		   esta tela; sem isto o INSERT abaixo quebraria. */
		diaSemanaGarantirColunasEscala();

		$escalaExistente = mysqli_fetch_assoc(query(
			"SELECT * FROM escala WHERE esca_nb_parametro = {$idParametro};"
		));

		$novaEscala = [
			"esca_nb_parametro" => $idParametro,
			"esca_tx_dataInicio" => $_POST["dataInicio"],
			"esca_nb_periodicidade" => $_POST["periodicidade"]
		];

		if(!empty($escalaExistente)){
			$diasEscala = mysqli_fetch_all(query(
				"SELECT * FROM escala_dia WHERE esca_nb_escala = {$escalaExistente["esca_nb_id"]};"
			), MYSQLI_ASSOC);
			
			if(count($_POST["diasEscala"]) > count($diasEscala)){ //Inserir os dias que ainda não existem
				for($f = count($diasEscala); $f < count($_POST["diasEscala"]); $f++){
					$diaEscala = [
						"esca_nb_escala" 			=> $escalaExistente["esca_nb_id"],
						"esca_nb_numeroDia" 		=> $f+1,
						"esca_tx_horaInicio" 		=> !empty($_POST["diasEscala"][$f][0])? $_POST["diasEscala"][$f][0]: NULL,
						"esca_tx_horaFim" 			=> !empty($_POST["diasEscala"][$f][1])? $_POST["diasEscala"][$f][1]: NULL,
						"esca_tx_intervaloInterno" 	=> !empty($_POST["diasEscala"][$f][2])? $_POST["diasEscala"][$f][2]: NULL,
						"esca_tx_ehDsr" 			=> (($_POST["diasEscala"][$f][3]?? "nao") == "sim")? "sim": "nao",
						"esca_nb_percTrabalhado" 	=> ($_POST["diasEscala"][$f][4]?? NULL) !== NULL? intval($_POST["diasEscala"][$f][4]): NULL,
					];
					
					$idDia = inserir("escala_dia", array_keys($diaEscala), array_values($diaEscala));

					$diaEscala["esca_nb_id"] = $idDia[0];
					$diasEscala[] = $diaEscala;
				}
			}elseif(count($_POST["diasEscala"]) < count($diasEscala)){// Remover os dias que não serão mais utilizados
				$primDiaExcluir = count($_POST["diasEscala"])+1;
				for($f = $primDiaExcluir; $f <= count($diasEscala); $f++){
					query(
						"DELETE FROM escala_dia 
							WHERE esca_nb_numeroDia = {$f} 
								AND esca_nb_escala = {$escalaExistente["esca_nb_id"]};"
					);
				}
			}


			atualizar("escala", array_keys($novaEscala), array_values($novaEscala), $escalaExistente["esca_nb_id"]);

			for($f = 0; $f < count($_POST["diasEscala"]); $f++){
				$diaEscala = [
					"esca_nb_escala" => $escalaExistente["esca_nb_id"],
					"esca_nb_numeroDia" => strval($f+1),
					"esca_tx_horaInicio" => !empty($_POST["diasEscala"][$f][0])? $_POST["diasEscala"][$f][0]: NULL,
					"esca_tx_horaFim" => !empty($_POST["diasEscala"][$f][1])? $_POST["diasEscala"][$f][1]: NULL,
					"esca_tx_intervaloInterno" => !empty($_POST["diasEscala"][$f][2])? $_POST["diasEscala"][$f][2]: NULL,
					"esca_tx_ehDsr" => (($_POST["diasEscala"][$f][3]?? "nao") == "sim")? "sim": "nao",
					"esca_nb_percTrabalhado" => ($_POST["diasEscala"][$f][4]?? NULL) !== NULL? intval($_POST["diasEscala"][$f][4]): NULL,
				];

				atualizar("escala_dia", array_keys($diaEscala), array_values($diaEscala), $diasEscala[$f]["esca_nb_id"]);
			}
		}else{
			$idEscala = inserir("escala", array_keys($novaEscala), array_values($novaEscala));
			
			$f = 1;
			foreach($_POST["diasEscala"] as $dia){
				$diaEscala = [
					"esca_nb_escala" => $idEscala[0],
					"esca_nb_numeroDia" => strval($f++),
					"esca_tx_horaInicio" => !empty($dia[0])? $dia[0]: NULL,
					"esca_tx_horaFim" => !empty($dia[1])? $dia[1]: NULL,
					"esca_tx_intervaloInterno" => !empty($dia[2])? $dia[2]: NULL,
					"esca_tx_ehDsr" => (($dia[3]?? "nao") == "sim")? "sim": "nao",
					"esca_nb_percTrabalhado" => ($dia[4]?? NULL) !== NULL? intval($dia[4]): NULL,
				];
				inserir("escala_dia", array_keys($diaEscala), array_values($diaEscala));
			}
		}
	}

	function duplicarParametro(){
		global $a_mod;
		$a_mod = carregar("parametro", $_POST["id"]);

		if($a_mod["para_tx_tipo"] == "escala"){
			$escalaExistente = mysqli_fetch_assoc(query(
				"SELECT * FROM escala WHERE esca_nb_parametro = {$_POST["id"]};"
			));

			if($escalaExistente){
				$escalaExistente["diasEscala"] = mysqli_fetch_all(query(
					"SELECT * FROM escala_dia WHERE esca_nb_escala = {$escalaExistente["esca_nb_id"]};"
				), MYSQLI_ASSOC);

				$diasEscala = [];
				foreach($escalaExistente["diasEscala"] as $diaEscala){
					$diasEscala[] = [
						$diaEscala["esca_tx_horaInicio"], $diaEscala["esca_tx_horaFim"], $diaEscala["esca_tx_intervaloInterno"],
						$diaEscala["esca_tx_ehDsr"]?? "nao", $diaEscala["esca_nb_percTrabalhado"]?? NULL,
					];
				}
				$a_mod = array_merge($a_mod, $escalaExistente);
				$a_mod["diasEscala"] = $diasEscala;	
			}
		}

		unset($a_mod['para_nb_id']);
		unset($_POST['id']);
		mostrarFormParametro();
		exit;
	}

	function modificarParametro(){
		global $a_mod;
		$a_mod = carregar("parametro", $_POST["id"]);
		mostrarFormParametro();
		exit;
	}

	function cadastrarParametro(){

		//Conferir se os campos obrigatórios estão preenchidos{
			$camposObrig = [];
			$camposObrig = array_merge($camposObrig, [
				"nome" => "Nome",
				"tipo" => "Tipo",
				// "tolerancia" => "Tolerância de atraso (Minutos)",
				"percHESemanal" => "Hora Extra Semanal",
				"percHEEx" => "Hora Extra Extraordinária",
				// "maxHESemanalDiario" => "Máx. de 'H.E. Semanal' por dia"
			]);

			if(!empty($_POST["acordo"]) && $_POST["acordo"] == "sim"){
				$camposObrig["inicioAcordo"] = "Início do Acordo";
				$camposObrig["fimAcordo"] = "Fim do Acordo";
			}
	
			if(!empty($_POST["banco"]) && $_POST["banco"] == "sim"){
				$camposObrig["quandDias"] = "Quantidade de Dias";
				$camposObrig["quandHoras"] = "Quantidade de Horas Limite";
			}

			if(!empty($_POST["tipo"])){
				if($_POST["tipo"] == "escala"){
					$camposObrig["periodicidade"] = "Periodicidade (em dias)";
					$camposObrig["dataInicio"] = "Dia 1";
					$camposObrig["diasEscala"] = "Horários de trabalho";

					$diasEscala = [];
					for($f = 1; $f <= intval($_POST["periodicidade"]); $f++){
						/* [3] e [4] sao o DSR do quadrado. Percentual em branco
						   fica NULL de proposito: NULL quer dizer "mantem a
						   regra padrao", enquanto 0 seria um percentual. */
						$percDia = trim(strval($_POST["percDia_".$f]?? ""));

						$diasEscala[] = [
							$_POST["horaInicio_".$f],
							$_POST["horaFim_".$f],
							$_POST["intervaloInterno_".$f],
							!empty($_POST["dsrDia_".$f])? "sim": "nao",
							$percDia !== ""? intval($percDia): NULL,
						];
					}
					$_POST["diasEscala"] = $diasEscala;
				}elseif($_POST["tipo"] == "horas_por_dia"){
					$camposObrig["jornadaSemanal"] = "Dias Úteis (Hr/dia)";
					$camposObrig["jornadaSabado"] = "Sábado";
				}
			}

			
			$errorMsg = conferirCamposObrig($camposObrig, $_POST);
			if(empty($_POST["tolerancia"]) && $_POST["tolerancia"] != "0"){
				$_POST["errorFields"][] = "tolerancia";
			}
			if(empty($_POST["maxHESemanalDiario"]) && $_POST["maxHESemanalDiario"] != "00:00"){
				$_POST["errorFields"][] = "maxHESemanalDiario";
			}

			
			$_POST["adi5322"] = (empty($_POST["adi5322_sim"]))? "nao": "sim";
			unset($_POST["adi5322_sim"]);
			
			if(!empty($errorMsg)){
				set_status("ERRO: ".$errorMsg);
				mostrarFormParametro();
				exit;
			}
			unset($camposObrig);
		//}

		//Conferir se as porcentagens de hora extra estão dentro do válido{
			// De acordo com a Lei n° 5452, artigo 59, parágrafo 1°
			if(intval($_POST["percHESemanal"]) < 50){
				$_POST["errorFields"][] = "percHESemanal";
				$errorMsg = "ERRO: O valor mínimo de Hora Extra Semanal é 50%.";
			}
			if(intval($_POST["percHEEx"]) < 50){
				$_POST["errorFields"][] = "percHEEx";
				$errorMsg = "ERRO: O valor mínimo de Hora Extra Extraodinária é 50%.";
			}
			if(!empty($errorMsg)){
				set_status($errorMsg);
				mostrarFormParametro();
				exit;
			}
		//}

		if(is_int(strpos(implode(",",array_keys($_POST)), "ignorarCampos"))){
			$campos = ["descanso", "espera", "repouso", "repousoEmbarcado", "mdc"];
			$_POST["ignorarCampos"] = [];
			foreach($campos as $campo){
				if(isset($_POST["ignorarCampos_".$campo])){
					$_POST["ignorarCampos"][] = $campo;
				}
			}
			$_POST["ignorarCampos"] = implode(",",$_POST["ignorarCampos"]);
		}else{
			$_POST["ignorarCampos"] = null;
		}

		/* Lembrete de jornada: as opções dependem do Acordo Sindical, pois o limite
		   máximo de jornada efetiva também depende dele (10:00 sem acordo / 12:00 com acordo).
		   O servidor valida a opção para não aceitar um tempo fora da faixa do acordo. */
		$acordoLembreteSim = (($_POST["acordo"] ?? "") === "sim");
		$opcoesLembreteJornada = $acordoLembreteSim ? ["10:00", "10:30", "11:00", "11:30"] : ["09:00", "09:30"];
		$lembreteJornadaTempo = trim(strval($_POST["lembreteJornadaTempo"] ?? ""));
		if(!in_array($lembreteJornadaTempo, $opcoesLembreteJornada, true)){
			$lembreteJornadaTempo = $opcoesLembreteJornada[0];
		}

		$novoParametro = [
			"para_tx_tipo" 						=> $_POST["tipo"],
			"para_tx_nome" 						=> $_POST["nome"],
			"para_tx_jornadaSemanal" 			=> $_POST["jornadaSemanal"],
			"para_tx_jornadaSabado" 			=> $_POST["jornadaSabado"],
			"para_tx_jornadaDomingoFacultativo" => (!empty($_POST["jornadaDomingoFacultativo"])? $_POST["jornadaDomingoFacultativo"]: null),
			"para_tx_percHESemanal" 			=> $_POST["percHESemanal"],
			"para_tx_percHEEx" 					=> $_POST["percHEEx"],
			"para_tx_maxHESemanalDiario" 		=> $_POST["maxHESemanalDiario"],
			"para_tx_lembreteJornada" 			=> (($_POST["lembreteJornada"] ?? "nao") === "sim")? "sim": "nao",
			"para_tx_lembreteJornadaTempo" 		=> $lembreteJornadaTempo,
			"para_tx_pagarHEExComPerNeg"    	=> $_POST["pagarHEExComPerNeg"],
			"para_tx_tolerancia" 				=> $_POST["tolerancia"],
			"para_tx_descFaltas" 				=> $_POST["descFaltas"],
			"para_tx_acordo" 					=> $_POST["acordo"],
			"para_tx_inicioAcordo" 				=> $_POST["inicioAcordo"],
			"para_tx_fimAcordo" 				=> $_POST["fimAcordo"],
			"para_tx_categoria" 				=> $_POST["categoria"],
			"para_tx_sindicato" 				=> $_POST["sindicato"],
			"para_tx_diariasCafe" 				=> $_POST["diariasCafe"],
			"para_tx_diariasAlmoco" 			=> $_POST["diariasAlmoco"],
			"para_tx_diariasJanta" 				=> $_POST["diariasJanta"],
			"para_tx_banco" 					=> $_POST["banco"],
			"para_nb_qDias" 					=> $_POST["quandDias"],
			"para_tx_horasLimite" 				=> $_POST["quandHoras"],
			"para_tx_Obs" 						=> $_POST["Obs"],
			"para_tx_adi5322" 					=> $_POST["adi5322"],
			"para_tx_status" 					=> "ativo",
			"para_tx_turno" 					=> $_POST["turno"] ?? null,
			"para_tx_pagarAdicNoturno" 			=> $_POST["pagarAdicNoturno"] ?? 'sim',
			"para_tx_abonarFeriadoEscala"		=> (($_POST["tipo"] ?? "") === "escala" && ($_POST["abonarFeriadoEscala"] ?? "") === "sim") ? "sim" : "nao",
			"para_tx_almocoInicio"				=> (!empty($_POST["almocoInicio"])? $_POST["almocoInicio"]: null),
			"para_tx_almocoFim"					=> (!empty($_POST["almocoFim"])? $_POST["almocoFim"]: null),
			"para_tx_permitirNovaJornadaDiaAnterior" => (($_POST["permitirNovaJornadaDiaAnterior"] ?? "nao") === "sim")? "sim": "nao",
			"para_tx_naoConverterEsperaEmRepouso" => (($_POST["naoConverterEsperaEmRepouso"] ?? "nao") === "sim")? "sim": "nao",
			"para_tx_almocoPreAssinalado"		=> (($_POST["almocoPreAssinalado"] ?? "nao") === "sim")? "sim": "nao",
			"para_tx_almocoPreJornada6h"		=> (!empty($_POST["almocoPreJornada6h"])? "sim": "nao"),
			"para_tx_almocoSemAlerta"			=> (($_POST["almocoSemAlerta"] ?? "nao") === "sim")? "sim": "nao",
		];

		// Flag do lembrete desligada: preserva o tempo já gravado para quando o gestor
		// voltar a ligar o lembrete (não altera nenhuma regra enquanto estiver desligada).
		if(($_POST["lembreteJornada"] ?? "nao") !== "sim"){
			unset($novoParametro["para_tx_lembreteJornadaTempo"]);
		}

		if(!empty($_POST["ignorarCampos"]) || $_POST["ignorarCampos"] == null){
			$novoParametro["para_tx_ignorarCampos"] = $_POST["ignorarCampos"];
		}

		if(!empty($_POST["banco"]) && $_POST["banco"] == "nao"){
			unset($novoParametro["para_nb_qDias"]);
			unset($novoParametro["para_tx_horasLimite"]);
		}

		if(!empty($_POST["acordo"]) && $_POST["acordo"] == "nao"){
			unset($novoParametro["para_tx_inicioAcordo"]);
			unset($novoParametro["para_tx_fimAcordo"]);
			// Campos do totem facial: so valem quando o acordo sindical esta marcado.
			unset($novoParametro["para_tx_almocoInicio"]);
			unset($novoParametro["para_tx_almocoFim"]);
			unset($novoParametro["para_tx_permitirNovaJornadaDiaAnterior"]);
			unset($novoParametro["para_tx_almocoPreAssinalado"]);
			unset($novoParametro["para_tx_almocoPreJornada6h"]);
			unset($novoParametro["para_tx_almocoSemAlerta"]);
		}

		if(($_POST["almocoPreAssinalado"] ?? "nao") !== "sim"){
			// Almoço pré assinalado desabilitado: preserva os valores já gravados dos
			// horários e da flag de jornada mínima de 6h.
			unset($novoParametro["para_tx_almocoInicio"]);
			unset($novoParametro["para_tx_almocoFim"]);
			unset($novoParametro["para_tx_almocoPreJornada6h"]);
		}
		

		
		if(!empty($_POST["id"])){ //Se está editando
			$novoParametro["para_nb_userAtualiza"] = $_SESSION["user_nb_id"];
			$novoParametro["para_tx_dataAtualiza"] = date("Y-m-d H:i:s");

			if($novoParametro["para_tx_tipo"] == "escala"){
				$novoParametro["para_tx_jornadaSemanal"] = NULL;
				$novoParametro["para_tx_jornadaSabado"] = NULL;
			}

			atualizar("parametro", array_keys($novoParametro),array_values($novoParametro),$_POST["id"]);

			/* O DSR vai dentro do cadastrarEscala(): ele mora na linha de
			   escala_dia de cada dia do ciclo. */
			if($novoParametro["para_tx_tipo"] == "escala"){
				cadastrarEscala($_POST["id"]);
			}else{
				query("DELETE FROM escala WHERE esca_nb_parametro = {$_POST["id"]};");
			}
			
			
			$motoristasNoParametro = mysqli_fetch_all(query(
				"SELECT * FROM entidade 
					WHERE enti_tx_status = 'ativo'
						AND enti_nb_parametro = '{$_POST["id"]}'"
			), MYSQLI_ASSOC);
			
			$aParametro = carregar("parametro", $_POST["id"]);

			foreach($motoristasNoParametro as $motorista){
				// Se o motorista estava dentro do padrão do parâmetro antes da atualização, atualiza os parâmetros do motorista junto.
				if($aParametro["para_nb_id"] == $motorista["enti_nb_parametro"]){
					atualizar(
						"entidade",
						["enti_tx_jornadaSemanal", "enti_tx_jornadaSabado", "enti_tx_percHESemanal", "enti_tx_percHEEx"],
						[$_POST["jornadaSemanal"], $_POST["jornadaSabado"], $_POST["percHESemanal"], $_POST["percHEEx"]],
						$motorista["enti_nb_id"]
					);
				}
			}
			set_status("Registro atualizado com sucesso.");
			
		} else {
			$novoParametro["para_tx_dataCadastro"] = date("Y-m-d");
			$novoParametro["para_nb_userCadastro"] = $_SESSION["user_nb_id"];

			
			$id = inserir("parametro", array_keys($novoParametro), array_values($novoParametro));

			$_POST["id"] = $id[0];

			if($novoParametro["para_tx_tipo"] == "escala"){
				cadastrarEscala($id[0]);
			}

			set_status("Registro inserido com sucesso.");
		}

		// Salva feriados CCT
		salvarFeriadosParametro($_POST["id"]);

		mostrarFormParametro();
		exit;
	}

	function salvarFeriadosParametro($idParametro){
		ensureFeriadoParametroSchema();
		$idParametro = intval($idParametro);
		if($idParametro <= 0) return;

		$titulos = $_POST["feriado_titulo"] ?? [];
		$datas = $_POST["feriado_data"] ?? [];
		$ids = $_POST["feriado_id"] ?? [];

		// Marca os existentes como inativo para depois reativar/inserir
		query("UPDATE feriado_parametro SET feit_tx_status = 'inativo' WHERE feit_nb_parametro = {$idParametro}");

		$count = 0;
		for($i = 0; $i < count($titulos); $i++){
			$titulo = trim($titulos[$i] ?? "");
			$data = trim($datas[$i] ?? "");
			if(empty($titulo) || empty($data)) continue;

			$idReg = !empty($ids[$i]) ? intval($ids[$i]) : 0;
			$dataCadastro = date("Y-m-d H:i:s");
			$userCad = !empty($_SESSION["user_nb_id"]) ? intval($_SESSION["user_nb_id"]) : null;

			if($idReg > 0){
				query(
					"UPDATE feriado_parametro SET feit_tx_titulo = ?, feit_tx_data = ?, feit_tx_status = 'ativo' WHERE feit_nb_id = ?",
					"ssi",
					[$titulo, $data, $idReg]
				);
			}else{
				query(
					"INSERT INTO feriado_parametro (feit_nb_parametro, feit_tx_titulo, feit_tx_data, feit_tx_status, feit_nb_userCadastro, feit_tx_dataCadastro) VALUES (?, ?, ?, 'ativo', ?, ?)",
					"issis",
					[$idParametro, $titulo, $data, $userCad, $dataCadastro]
				);
			}
			$count++;
		}
	}

	/**
	 * Legenda de cada secao do formulario de parametros.
	 *
	 * O texto descreve o que o codigo realmente faz hoje, com a origem entre
	 * parenteses quando a regra nao esta nesta tela. Tres campos estao
	 * marcados como apenas gravados porque uma busca no projeto inteiro nao
	 * encontrou nenhuma leitura deles em calculo: as tres diarias e a
	 * Quantidade de Horas Limite do banco de horas.
	 *
	 * Fica recolhida por padrao para nao atrapalhar quem ja conhece a tela.
	 */
	function legendaParametro(string $secao): string{
		$secoes = [
			"geral" => [
				["Tipo", 'Escala: os dias vêm de uma grade que repete a cada N dias, e isso libera Periodicidade, Dia 1 e as linhas de horário. Horas/Dia: jornada fixa, informada em Dias Úteis e Sábado.'],
				["Nome", 'Identifica o parâmetro na lista e na hora de vincular o funcionário.'],
				["Tolerância de atraso (minutos)", 'Perdoa apenas saldo <b>negativo</b>: se o saldo do dia ficar entre menos a tolerância e zero, vira 00:00. Não corta saldo positivo nenhum.'],
				["Dias Úteis (Hr/dia) e Sábado", 'Jornada prevista do dia. O saldo do dia é o trabalhado menos essa jornada, então mudar aqui muda todo o cálculo.'],
				["Domingo/Feriado (facultativo)", 'Preenchido, domingo e feriado passam a ter essa jornada prevista e o dia é tratado como facultativo: o saldo positivo do dia vai <b>todo</b> para a faixa extraordinária. Em branco, feriado tem jornada prevista 00:00.'],
				["Periodicidade (em dias) e Dia 1", 'Só valem para o tipo Escala: o tamanho do ciclo e a data em que o ciclo começa a contar.'],
				["Turno", 'Usado pela escala inteligente, pelo painel de escala e pela troca de turno. Não altera o cálculo do ponto.'],
			],
			"hora-extra" => [
				["Hora Extra Semanal (%)", 'O percentual que <b>nomeia</b> a faixa comum: é o número que aparece no título da coluna (H.E. 50%) e que vai para a integração da contabilidade. Ele não decide quantas horas caem em cada faixa &mdash; isso é o campo Máx. por dia, ao lado.'],
				["Hora Extra Extraordinária (%)", 'Mesma coisa para a faixa extraordinária (H.E. 100%). Os dois percentuais são copiados para o cadastro do funcionário quando o parâmetro é vinculado.'],
				["Máx. de H.E. Semanal por dia", '<b>Este sim divide as horas.</b> Num dia com jornada prevista e saldo positivo, as horas até esse limite vão para a H.E. Semanal e o que passar vai para a Extraordinária. Exemplo: limite 02:00 com saldo do dia de +03:30 dá 02:00 na semanal e 01:30 na extraordinária. Padrão 02:00.'],
				["Pagar H.E. Ex. mesmo com Período Neg.", 'Sim: no endosso, a H.E. 100% do período é paga em dinheiro mesmo que o período feche negativo. Não: período negativo não paga nada.'],
				["Pagar Adicional Noturno", 'Não: o adicional noturno continua sendo calculado, mas é zerado no espelho de ponto. Serve para regra de CCT em troca de turno.'],
				["Descontar horas por faltas não justificadas?", 'Sim: no endosso, cada dia sem batida de início de jornada é descontado pela <b>jornada prevista inteira</b>, e aquele dia não entra no saldo. Isso também reduz o máximo que pode ser pago.'],
			],
			"diarias" => [
				["Café da Manhã, Almoço e Jantar", 'Valores de diária gravados no parâmetro. Hoje são <b>apenas armazenados</b>: nenhum cálculo de ponto ou de endosso lê estes valores.'],
			],
			"acordo" => [
				["Acordo Sindical", 'Sim eleva o limite de jornada efetiva do dia de 10:00 para 12:00 e troca as opções do Lembrete de jornada (10:00 a 11:30 em vez de 09:00 a 09:30).'],
				["Início e Fim do Acordo", 'Vigência do acordo. Aparece na lista de parâmetros.'],
				["Categoria e Sindicato", 'Texto livre, só para identificação. Não entram em cálculo nenhum.'],
			],
			"outros" => [
				["Utilizar regime de banco de horas?", 'Sim libera os dois campos ao lado.'],
				["Quantidade de Dias", 'Tamanho do ciclo do banco de horas, em dias. Hoje é usado para mostrar o ciclo anterior e o próximo na tela de endosso.'],
				["Quantidade de Horas Limite", 'Teto de horas do banco. Hoje é <b>apenas gravado</b>: nenhum cálculo lê este valor.'],
				["Ignorar intervalos", 'Cada item marcado deixa de ser descontado da jornada no espelho de ponto. Marcar <b>MDC</b> desliga a checagem de máxima direção contínua (que só vale para Motorista e Ajudante).'],
				["Considerar a ADI 5322?", 'Sim faz a <b>espera contar como jornada</b> em vez de ser descontada dela, zera a espera indenizada e sobe o interstício mínimo entre jornadas para 11:00. Também é o que habilita a opção ao lado, de manter espera acima de 2h como espera.'],
				["Descrição", 'Texto livre, até 100 caracteres, só para registro.'],
			],
		];

		if(empty($secoes[$secao])){
			return "";
		}

		$linhas = "";
		foreach($secoes[$secao] as $item){
			$linhas .=
				"<tr>"
					."<td style='width:260px; vertical-align:top; font-weight:bold; padding:6px 10px 6px 0; border-top:1px solid #e5e5e5;'>".$item[0]."</td>"
					."<td style='vertical-align:top; padding:6px 0; border-top:1px solid #e5e5e5;'>".$item[1]."</td>"
				."</tr>"
			;
		}

		$id = "legendaParam_".$secao;

		return
			"<div class='col-md-12' style='margin-bottom:8px;'>
				<div class='alert alert-info' style='margin-bottom:0; padding:6px 12px;'>
					<a role='button' data-toggle='collapse' href='#{$id}' aria-expanded='false' style='cursor:pointer; font-weight:bold; text-decoration:none;'>
						<i class='fa fa-question-circle'></i> O que cada campo desta se&ccedil;&atilde;o faz
						<small style='font-weight:normal;'>(clique para abrir)</small>
					</a>
					<div class='collapse' id='{$id}' style='margin-top:8px;'>
						<table style='width:100%; font-size:12px; line-height:1.5;'>".$linhas."</table>
					</div>
				</div>
			</div>"
		;
	}

	function mostrarFormParametro(){
		global $a_mod;

		if(empty($a_mod) && !empty($_POST)){
			if(!empty($_POST["id"])){
				$a_mod = carregar("parametro", $_POST["id"]);
			}
			$campos = [
				"tipo", 
				"nome", "tolerancia", "jornadaSemanal", "jornadaSabado",
				"percHESemanal", "percHEEx", "maxHESemanalDiario", "diariasCafe", "diariasAlmoco", "diariasJanta",
				"acordo", "inicioAcordo", "fimAcordo", "banco", "adi5322", "Obs", "turno",
				"categoria", "sindicato", "pagarAdicNoturno",
				"permitirNovaJornadaDiaAnterior", "naoConverterEsperaEmRepouso",
				"lembreteJornada", "lembreteJornadaTempo"
			];
			foreach($campos as $campo){
				if(!empty($_POST[$campo])){
					$a_mod["para_tx_".$campo] = $_POST[$campo];
				}
			}

			$a_mod["esca_nb_periodicidade"] = $_POST["periodicidade"]?? null;
			$a_mod["esca_tx_dataInicio"] = $_POST["dataInicio"]?? null;

			if(!empty($a_mod["para_tx_ignorarCampos"])){
				foreach(explode(",", $a_mod["para_tx_ignorarCampos"]) as $campo){
					$_POST["ignorarCampos_".$campo] = true;
				}
			}
			if(!empty($_POST["quandDias"])){
				$a_mod["para_nb_qDias"] = $_POST["quandDias"];
			}
			if(!empty($_POST["quandHoras"])){
				$a_mod["para_tx_horasLimite"] = $_POST["quandHoras"];
			}
			
			unset($campos);
		}
		
		if(!empty($a_mod["para_tx_tipo"]) && $a_mod["para_tx_tipo"] == "escala"){
			if(!empty($_POST["periodicidade"])){
				$a_mod["esca_nb_periodicidade"] = $_POST["periodicidade"];
				$a_mod["esca_tx_dataInicio"] = $_POST["dataInicio"];
				$a_mod["diasEscala"] = $_POST["diasEscala"];
			}else{
				if(!empty($_POST["id"])){
					$escalaExistente = mysqli_fetch_assoc(query(
						"SELECT * FROM escala WHERE esca_nb_parametro = {$_POST["id"]};"
					));

					$escalaExistente["diasEscala"] = mysqli_fetch_all(query(
						"SELECT * FROM escala_dia WHERE esca_nb_escala = {$escalaExistente["esca_nb_id"]};"
					), MYSQLI_ASSOC);

					$diasEscala = [];
					foreach($escalaExistente["diasEscala"] as $diaEscala){
						$diasEscala[] = [
							$diaEscala["esca_tx_horaInicio"], $diaEscala["esca_tx_horaFim"], $diaEscala["esca_tx_intervaloInterno"],
							$diaEscala["esca_tx_ehDsr"]?? "nao", $diaEscala["esca_nb_percTrabalhado"]?? NULL,
						];
					}
					$a_mod = array_merge($a_mod, $escalaExistente);
					$a_mod["diasEscala"] = $diasEscala;	
				}
			}
		}

		cabecalho("Cadastro de Parâmetros");

		$aparecerDomingoFacultativo = true;
		$campoDomingoFacultativo = campo_hora("Domingo/Feriado (facultativo)", "jornadaDomingoFacultativo", ($a_mod["para_tx_jornadaDomingoFacultativo"]?? ""), 2);

		/* Opções do lembrete de jornada. Vazio/qualquer valor diferente de "nao" é
		   tratado como "sim" porque o combo de Acordo Sindical, quando não tem valor
		   gravado, deixa a primeira opção (Sim) selecionada no navegador. */
		$acordoLembreteSim = (($a_mod["para_tx_acordo"] ?? "") !== "nao");
		$opcoesLembreteJornada = $acordoLembreteSim ? ["10:00", "10:30", "11:00", "11:30"] : ["09:00", "09:30"];
		$lembreteJornadaTempoAtual = strval($a_mod["para_tx_lembreteJornadaTempo"] ?? "");
		if(!in_array($lembreteJornadaTempoAtual, $opcoesLembreteJornada, true)){
			$lembreteJornadaTempoAtual = $opcoesLembreteJornada[0];
		}
		$lembreteJornadaAtivo = (($a_mod["para_tx_lembreteJornada"] ?? "nao") === "sim");
		$opcoesLembreteJornadaHtml = "";
		foreach($opcoesLembreteJornada as $tempoLembrete){
			$opcoesLembreteJornadaHtml .= "<option value='{$tempoLembrete}' ".($tempoLembrete === $lembreteJornadaTempoAtual ? "selected" : "").">{$tempoLembrete}</option>";
		}

		$campos = [
			[
				"<div class='col-sm-12 margin-bottom-5 campo-fit-content' style='min-height: 50px;' id='tipo'>
					<div class='margin-bottom-5'>
						Tipo
					</div>"
					."<label>
						<input type='radio' name='tipo' value='escala' ".((!empty($a_mod["para_tx_tipo"]) && $a_mod["para_tx_tipo"] == "escala")? "checked": "")." onchange='camposEscala(\"escala\")'>
						Escala
					</label>"
					."<label>
						<input type='radio' name='tipo' value='horas_por_dia' ".((empty($a_mod["para_tx_tipo"]) || $a_mod["para_tx_tipo"] == "horas_por_dia")? "checked": "")." onchange='camposEscala(\"horas_por_dia\")'>
						Horas/Dia
					</label>
				</div>",
				"<div style='overflow: hidden;width: 100%;'>"
					.campo("Nome*", "nome", ($a_mod["para_tx_nome"]?? ""), 5)
					.campo("Tolerância de atraso (Minutos)*", "tolerancia", ($a_mod["para_tx_tolerancia"]?? ""), 2,"MASCARA_NUMERO", "maxlength='3'")
					."<div class='col-sm-5 margin-bottom-5 campo-fit-content' id='div_abonar_feriado_escala' style='display:none;'>
						<label style='font-weight:normal; margin-top:22px; display:flex; align-items:center; gap:6px; cursor:pointer;'>
							<input type='checkbox' name='abonarFeriadoEscala' value='sim' ".( (!empty($a_mod["para_tx_abonarFeriadoEscala"]) && $a_mod["para_tx_abonarFeriadoEscala"] == 'sim') ? 'checked' : '' ).">
							Feriado trabalhado paga a faixa extraordinária
						</label>
						<small class='text-muted' style='display:block; margin-top:4px; line-height:1.4;'><b>Marcado — regra geral:</b> feriado trabalhado paga a faixa extraordinária (100%). A jornada prevista do dia fica 00:00.<br><b>Desmarcado — quando a CCT trata a escala como regime próprio:</b> o feriado que cai em dia escalado conta como dia normal de trabalho e paga a faixa comum (50%); só o que passar do limite diário de H.E. vai para a extraordinária.<br><b>Nos dois casos:</b> feriado que cair em dia de folga do ciclo paga a extraordinária — quem muda isso é o <b>% se trab.</b> daquele dia da escala.</small>
					</div>"
				."</div>",
				"<div name='divJornada' style='margin-left: 15px; margin-right: 15px; width: fit-content; overflow: hidden;'>"
					."<div style='font-weight: bold;'>Jornada</div>"
					.campo_hora("Dias Úteis (Hr/dia)*", "jornadaSemanal", ($a_mod["para_tx_jornadaSemanal"]?? ""), 2)
					.campo_hora("Sábado*", "jornadaSabado", ($a_mod["para_tx_jornadaSabado"]?? ""), 2)
					.$campoDomingoFacultativo
				."</div>",
				"<div class='col-sm-4 margin-bottom-5' id='div_lembrete_jornada' style='min-width:0;'>
					<input type='hidden' name='lembreteJornada' value='nao'>
					<label style='font-weight:normal; margin-top:22px; display:flex; align-items:center; gap:6px; cursor:pointer;'>
						<input type='checkbox' name='lembreteJornada' value='sim' ".($lembreteJornadaAtivo ? "checked" : "")." onchange='atualizarLembreteJornada()'>
						Lembrete de jornada próxima do limite
					</label>
					<div id='div_lembrete_jornada_tempo' style='margin-top:6px; display:".($lembreteJornadaAtivo ? "block" : "none").";'>
						<select name='lembreteJornadaTempo' class='form-control input-sm' style='width:auto; min-width:90px;'>
							{$opcoesLembreteJornadaHtml}
						</select>
					</div>
					<small class='text-muted' style='display:block; margin-top:4px; overflow-wrap:break-word; word-break:break-word;'>Quando marcado, exibe um sino no espelho de ponto ao atingir o tempo selecionado, sem gerar não conformidade. As opções mudam conforme o Acordo Sindical: 10:00 a 11:30 (Acordo = Sim) ou 09:00 a 09:30 (Acordo = Não).</small>
				</div>",
				// campo("Periodicidade (em dias)*", "periodicidade", ($a_mod["esca_nb_periodicidade"]?? "1"), 2, "MASCARA_NUMERO", "max='31' min='1' onchange='atualizarLinhasEscala(this.value)"),
				"<div class='col-sm-2 margin-bottom-5 campo-fit-content'>
					<label>Periodicidade (em dias)*</label>
					<input name='periodicidade' id='periodicidade' value='".($a_mod["esca_nb_periodicidade"]?? "1")."' autocomplete='off' type='number' class='form-control input-sm campo-fit-content ".((!empty($_POST["errorFields"]) && in_array("periodicidade", $_POST["errorFields"]))? "error-field": "")."' max='31' min='1' onchange='atualizarLinhasEscala(this.value)'>
				</div>",
				campo_data("Dia 1*", "dataInicio", ($a_mod["esca_tx_dataInicio"]?? ""), 2, "onchange='atualizarDiaSemana()'"),
				"<div class='col-sm-2 margin-bottom-5 campo-fit-content' id='turno_wrapper'>
					<label>Turno</label>
					<select name='turno' class='form-control input-sm'>
						<option value=''>Selecione...</option>
						<option value='M' ".((isset($a_mod['para_tx_turno']) && $a_mod['para_tx_turno'] == 'M') ? 'selected' : '').">Manhã - M</option>
						<option value='T' ".((isset($a_mod['para_tx_turno']) && $a_mod['para_tx_turno'] == 'T') ? 'selected' : '').">Tarde - T</option>
						<option value='V' ".((isset($a_mod['para_tx_turno']) && $a_mod['para_tx_turno'] == 'V') ? 'selected' : '').">Vespertino - V</option>
						<option value='N' ".((isset($a_mod['para_tx_turno']) && $a_mod['para_tx_turno'] == 'N') ? 'selected' : '').">Noite - N</option>
						<option value='D' ".((isset($a_mod['para_tx_turno']) && $a_mod['para_tx_turno'] == 'D') ? 'selected' : '').">Diurno - D</option>
					</select>
				</div>",
				"<div id='divHorasEscala' class='col-sm-2 margin-bottom-5 campo-fit-content'></div>"
			],
			[
				campo("Hora Extra Semanal (%)*", "percHESemanal", ($a_mod["para_tx_percHESemanal"]?? ""), 3, "MASCARA_NUMERO", "maxlength='3'"),
				campo("Hora Extra Extraordinária (%)*", "percHEEx", ($a_mod["para_tx_percHEEx"]?? ""), 3, "MASCARA_NUMERO"),
				campo_hora("Máx. de \"H.E. Semanal\" por dia*", "maxHESemanalDiario", ($a_mod["para_tx_maxHESemanalDiario"]?? "02:00"), 3),
				combo("Pagar H.E. Ex. mesmo com Período Neg.*", "pagarHEExComPerNeg", ($a_mod["para_tx_pagarHEExComPerNeg"]?? "sim"), 3, ["sim" => "Sim", "nao" => "Não"]),
				combo("Pagar Adicional Noturno*", "pagarAdicNoturno", ($a_mod["para_tx_pagarAdicNoturno"]?? "sim"), 3, ["sim" => "Sim", "nao" => "Não"]),
				"<div class='col-sm-3 margin-bottom-5 campo-fit-content ".(!empty($_POST["errorFields"]) && in_array("descFaltas", $_POST["errorFields"]))."' style='min-width:fit-content; min-height: 50px;'>
					<label>Descontar horas por faltas não justificadas?</label><br>
					<label class='radio-inline'>
						<input type='radio' name='descFaltas' value='sim' ".((!empty($a_mod["para_tx_descFaltas"]) && $a_mod["para_tx_descFaltas"] == "sim")? "checked": "")."> Sim
					</label>
					<label class='radio-inline'>
						<input type='radio' name='descFaltas' value='nao' ".(empty($a_mod["para_tx_descFaltas"])? "checked": ((!empty($a_mod["para_tx_descFaltas"]) && $a_mod["para_tx_descFaltas"] == "nao")? "checked": ""))."> Não
					</label>
				</div>"
			],
			[
				campo("Café da Manhã", "diariasCafe", ($a_mod["para_tx_diariasCafe"]?? ""), 2, "MASCARA_DINHEIRO"),
				campo("Almoço", "diariasAlmoco", ($a_mod["para_tx_diariasAlmoco"]?? ""), 2, "MASCARA_DINHEIRO"),
				campo("Jantar", "diariasJanta", ($a_mod["para_tx_diariasJanta"]?? ""), 2, "MASCARA_DINHEIRO")
			],
			[
				combo("Acordo Sindical", "acordo", ($a_mod["para_tx_acordo"]?? ""), 1, ["sim" => "Sim", "nao" => "Não"]),
				campo_data("Início do Acordo*", "inicioAcordo", ($a_mod["para_tx_inicioAcordo"]?? ""), 1),
				campo_data("Fim do Acordo*", "fimAcordo", ($a_mod["para_tx_fimAcordo"]?? ""), 1),
				campo("Categoria", "categoria", ($a_mod["para_tx_categoria"]?? ""), 3),
				campo("Sindicato", "sindicato", ($a_mod["para_tx_sindicato"]?? ""), 3),
				"<div class='col-sm-4 margin-bottom-5 campo-acordo-totem campo-almoco-pre' style='min-width:0;'>
					<label>Horário do almoço pré assinalado</label>
					<div style='display:flex; align-items:center; gap:8px;'>
						<input type='time' name='almocoInicio' value='".substr(strval($a_mod["para_tx_almocoInicio"]?? "11:00:00"), 0, 5)."' class='form-control input-sm' style='width:auto;'>
						<span>até</span>
						<input type='time' name='almocoFim' value='".substr(strval($a_mod["para_tx_almocoFim"]?? "14:00:00"), 0, 5)."' class='form-control input-sm' style='width:auto;'>
					</div>
					<small class='text-muted' style='display:block; margin-top:4px; overflow-wrap:break-word; word-break:break-word;'>Usado quando 'Almoço pré assinalado?' = Sim: no Fim Jornada, o sistema registra o Início e o Fim Almoço nesses horários (se a jornada atravessar a janela). Padrão: 11:00 às 14:00.</small>
				</div>",
				"<div class='col-sm-3 margin-bottom-5 campo-acordo-totem' style='min-width:0;'>
					<label style='overflow-wrap:break-word;'>Permitir abrir nova jornada com a do dia anterior em aberto?</label>
					<select name='permitirNovaJornadaDiaAnterior' class='form-control input-sm' style='width:auto; min-width:90px;'>
						<option value='sim' ".((($a_mod["para_tx_permitirNovaJornadaDiaAnterior"]?? "nao") == "sim")? "selected": "").">Sim</option>
						<option value='nao' ".((($a_mod["para_tx_permitirNovaJornadaDiaAnterior"]?? "nao") == "nao")? "selected": "").">Não</option>
					</select>
					<small class='text-muted' style='display:block; margin-top:4px; overflow-wrap:break-word; word-break:break-word;'>Quando Sim, o funcionário pode iniciar uma nova jornada mesmo com a do dia anterior em aberto (a anterior fica para ajuste do gestor). Quando Não, precisa fechar a anterior. No mesmo dia, a jornada sempre precisa estar fechada.</small>
				</div>",
				"<div class='col-sm-3 margin-bottom-5 campo-acordo-totem' style='min-width:0;'>
					<label style='overflow-wrap:break-word;'>Almoço pré assinalado?</label>
					<select name='almocoPreAssinalado' class='form-control input-sm' style='width:auto; min-width:90px;'>
						<option value='nao' ".((($a_mod["para_tx_almocoPreAssinalado"]?? "nao") == "nao")? "selected": "").">Não</option>
						<option value='sim' ".((($a_mod["para_tx_almocoPreAssinalado"]?? "nao") == "sim")? "selected": "").">Sim</option>
					</select>
					<small class='text-muted' style='display:block; margin-top:4px; overflow-wrap:break-word; word-break:break-word;'>Quando Sim, o funcionário registra apenas Entrada e Fim Jornada; o almoço é registrado automaticamente nos horários acima. Se o Fim Jornada for antes da janela, a jornada é finalizada com observação.</small>
				</div>",
				"<div class='col-sm-4 margin-bottom-5 campo-acordo-totem campo-almoco-pre' style='min-width:0;'>
					<label style='font-weight:normal; margin-top:22px; display:flex; align-items:center; gap:6px; cursor:pointer;'>
						<input type='checkbox' name='almocoPreJornada6h' value='sim' ".((($a_mod["para_tx_almocoPreJornada6h"]?? "sim") == "sim")? "checked": "").">
						Almoço pré assinalado somente após 6h de jornada contínua
					</label>
					<small class='text-muted' style='display:block; margin-top:4px; overflow-wrap:break-word; word-break:break-word;'>Quando marcado e 'Almoço pré assinalado?' = Sim, o almoço automático só é lançado no Fim Jornada se a jornada contínua (Entrada até a batida) tiver cumprido 6 horas.</small>
				</div>",
				"<div class='col-sm-4 margin-bottom-5 campo-acordo-totem' style='min-width:0;'>
					<label style='font-weight:normal; margin-top:22px; display:flex; align-items:center; gap:6px; cursor:pointer;'>
						<input type='checkbox' name='almocoSemAlerta' value='sim' ".((($a_mod["para_tx_almocoSemAlerta"]?? "nao") == "sim")? "checked": "").">
						Registrar horário do almoço sem gerar alerta
					</label>
					<small class='text-muted' style='display:block; margin-top:4px; overflow-wrap:break-word; word-break:break-word;'>Quando marcado, o sistema apenas registra o horário do almoço no espelho de ponto, sem gerar alerta de não conformidade, independente do tempo de almoço. Quando desmarcado, segue o fluxo normal.</small>
				</div>"
			],
			[
				checkbox_banco("Utilizar regime de banco de horas?", "banco", ($a_mod["para_tx_banco"]?? ""), ($a_mod["para_nb_qDias"]?? ""), ($a_mod["para_tx_horasLimite"]?? ""),2),
				checkbox(
					"Ignorar intervalos",
					"ignorarCampos", (
						[
							"repouso" 			=> "Repouso", 
							"descanso" 			=> "Descanso",
							"espera" 			=> "Espera",
							"repousoEmbarcado" 	=> "Repouso Embarcado",
							"mdc" 				=> "MDC",
						]
					),
					12,
					"checkbox",
					"",
					$a_mod["para_tx_ignorarCampos"] ?? ""
				),
				checkbox(
					"Considerar a <a href='https://portal.trt3.jus.br/internet/jurisprudencia/repercussao-geral-e-controle-concentrado-adi-adc-e-adpf-stf/downloads/adi-5322-acordao.pdf'>ADI 5322</a>?",
					"adi5322",
					["sim" => "ADI 5322"],
					2,
					"checkbox",
					"",
					$a_mod["para_tx_adi5322"]?? "nao"
				),
				"<div class='col-sm-4 margin-bottom-5' style='min-width:0;'>
					<label style='font-weight:normal; margin-top:22px; display:flex; align-items:center; gap:6px; cursor:pointer;'>
						<input type='hidden' name='naoConverterEsperaEmRepouso' value='nao'>
						<input type='checkbox' name='naoConverterEsperaEmRepouso' value='sim' ".((($a_mod["para_tx_naoConverterEsperaEmRepouso"]?? "nao") == "sim")? "checked": "").">
						Não converter espera acima de 2h em repouso
					</label>
					<small class='text-muted' style='display:block; margin-top:4px; overflow-wrap:break-word; word-break:break-word;'>Quando marcado e o ADI 5322 estiver habilitado, a espera superior a 2h continua contabilizada como Espera no espelho de ponto, mesmo com o Acordo Sindical = Sim. Desmarcado, segue a regra padrão (espera acima de 2h passa a ser Repouso).</small>
				</div>",
				textarea("Descrição", "Obs", ($a_mod["para_tx_Obs"]?? ""), 12,"maxlength='100' style='min-width:fit-content; max-width: 100%;'")
			],
		];

		$botoes = [
			botao("Gravar","cadastrarParametro","id",($_POST["id"]?? ""),"","","btn btn-success"),
			criarBotaoVoltar()
		];
		
		echo abre_form("Dados dos Parâmetros");
		echo campo_hidden("HTTP_REFERER", $_POST["HTTP_REFERER"]);
		fieldset("Geral");
		echo legendaParametro("geral");
		echo linha_form($campos[0]);
		fieldset("Hora Extra");
		echo legendaParametro("hora-extra");
		echo linha_form($campos[1]);
		fieldset("Diárias");
		echo legendaParametro("diarias");
		echo linha_form($campos[2]);
		fieldset("Acordo Sindical");
		echo legendaParametro("acordo");
		echo linha_form($campos[3]);
		fieldset("Outros");
		echo legendaParametro("outros");
		echo linha_form($campos[4]);

		// Feriados CCT
		ensureFeriadoParametroSchema();
		$feriadosParametro = [];

		// Se veio POST (ex: erro de validação), usa os dados do formulário para não perder
		if(!empty($_POST["feriado_titulo"]) && is_array($_POST["feriado_titulo"])){
			$postTitulos = $_POST["feriado_titulo"];
			$postDatas = $_POST["feriado_data"] ?? [];
			$postIds = $_POST["feriado_id"] ?? [];
			foreach($postTitulos as $i => $titulo){
				$titulo = trim($titulo);
				$data = trim($postDatas[$i] ?? "");
				if(empty($titulo) && empty($data)) continue;
				$feriadosParametro[] = [
					"feit_tx_titulo" => $titulo,
					"feit_tx_data" => $data,
					"feit_nb_id" => intval($postIds[$i] ?? 0),
				];
			}
		}elseif(!empty($a_mod["para_nb_id"])){
			$resFeriados = query(
				"SELECT feit_nb_id, feit_tx_titulo, feit_tx_data FROM feriado_parametro
					WHERE feit_nb_parametro = ".intval($a_mod["para_nb_id"])."
						AND feit_tx_status = 'ativo'
					ORDER BY feit_tx_data ASC"
			);
			if($resFeriados !== false && $resFeriados !== true){
				$feriadosParametro = mysqli_fetch_all($resFeriados, MYSQLI_ASSOC);
			}
		}
		fieldset("Feriados CCT");
		echo "<div id='containerFeriadosCCT'>";
		if(!empty($feriadosParametro)){
			foreach($feriadosParametro as $idx => $f){
				echo "<div class='row-feriado-cct' style='display:flex; gap:10px; align-items:center; margin-bottom:8px;'>"
					. "<div class='col-sm-4'><label style='font-weight:normal;'>Título</label><input type='text' name='feriado_titulo[]' value='".htmlspecialchars($f["feit_tx_titulo"], ENT_QUOTES)."' class='form-control input-sm' maxlength='65'></div>"
					. "<div class='col-sm-3'><label style='font-weight:normal;'>Data</label><input type='date' name='feriado_data[]' value='".(!empty($f["feit_tx_data"]) ? $f["feit_tx_data"] : "")."' class='form-control input-sm'></div>"
					. "<input type='hidden' name='feriado_id[]' value='".intval($f["feit_nb_id"])."'>"
					. "<div style='margin-top:22px;'><button type='button' class='btn btn-danger btn-sm remover-feriado' title='Remover'>&times;</button></div>"
					. "</div>";
			}
		}
		echo "</div>";
		echo "<button type='button' id='addFeriadoCCT' class='btn btn-success btn-sm'>Adicionar Feriado CCT</button>";
		echo "<br><br>";

		if(!empty($a_mod["para_nb_userCadastro"])){
			$a_userCadastro = carregar("user", $a_mod["para_nb_userCadastro"]);
			if(!empty($a_userCadastro)){
				$cAtualiza = [
					texto(
						"Data de Cadastro",
						"Registro inserido por ".$a_userCadastro["user_tx_login"]." às ".data($a_mod["para_tx_dataCadastro"],1).".",
						5
					)
				];
				
				if($a_mod["para_nb_userAtualiza"] > 0){
					$a_userAtualiza = carregar("user",$a_mod["para_nb_userAtualiza"]);
					$cAtualiza[] = texto(
						"Última Atualização",
						"Registro atualizado por ".$a_userAtualiza["user_tx_login"]." às ".data($a_mod["para_tx_dataAtualiza"],1).".",
						5
					);
				}
				echo "<br>";
				echo linha_form($cAtualiza);
			}
		}

		echo fecha_form($botoes);

		if (!empty($a_mod["para_nb_id"])) {
			$arquivos = mysqli_fetch_all(query(
				"SELECT 
				documento_parametro.docu_nb_id,
				documento_parametro.para_nb_id,
				documento_parametro.docu_tx_dataCadastro,
				documento_parametro.docu_tx_dataVencimento,
				documento_parametro.docu_tx_caminho,
				documento_parametro.docu_tx_descricao,
				documento_parametro.docu_tx_nome,
				documento_parametro.docu_tx_visivel,
				documento_parametro.docu_tx_assinado,
				t.tipo_tx_nome,
				gd.grup_tx_nome,
				subg.sbgr_tx_nome,
				t.tipo_nb_id,
				gd.grup_nb_id,
				subg.sbgr_nb_id
				FROM documento_parametro
				LEFT JOIN tipos_documentos t 
				ON documento_parametro.docu_tx_tipo = t.tipo_nb_id
				LEFT JOIN grupos_documentos gd 
				ON t.tipo_nb_grupo = gd.grup_nb_id
				LEFT JOIN sbgrupos_documentos subg
				ON subg.sbgr_nb_id = documento_parametro.docu_nb_sbgrupo
				WHERE documento_parametro.para_nb_id = ".$a_mod["para_nb_id"]
			),MYSQLI_ASSOC);
			echo "</div><div class='col-md-12'><div class='col-md-12 col-sm-12'>".arquivosParametro("Documentos", $a_mod["para_nb_id"], $arquivos);
		}
		rodape();

		echo 
			"<form name='form_excluir_arquivo' method='post' action='cadastro_parametro.php'>
				<input type='hidden' name='idParametro' value=''>
				<input type='hidden' name='idArq' value=''>
				<input type='hidden' name='acao' value=''>
			</form>

			<form name='form_download_arquivo' method='post' action='cadastro_parametro.php'>
				<input type='hidden' name='idParametro' value=''>
				<input type='hidden' name='caminho' value=''>
				<input type='hidden' name='acao' value=''>
			</form>"
		;

		echo 
			"<style>
				div#divHorasEscala {
					padding-top: 30px;
					width: 100%;
					display: flex;
					justify-content: flex-start;
					flex-wrap: wrap;
				}

				.linhaDiaEscala {
					padding: 0px 5px 0px 5px;
					margin: 5px 5px 5px 5px;
					overflow: hidden;
					border: 1px solid rgb(194, 202, 216);
					border-radius: 3px;
				}

				.linhaDiaEscala>.labelDiaEscala {
					display: flex;
				}

				.diaSemana{
					width: min-content;
					margin-left: 15px;
				}

				#horaInicio::-webkit-calendar-picker-indicator, #horaFim::-webkit-calendar-picker-indicator, #intervaloInterno::-webkit-calendar-picker-indicator{
					display: none;
				}

				.linhaDiaEscala>.col-sm-1{
					padding: 0;
				}

				input#horaInicio, input#horaFim, input#intervaloInterno {
					text-align: center;
				}
			</style>"
		;

		carregarJSFormParametro();
	}

	function index(){
		
		//ARQUIVO QUE VALIDA A PERMISSAO VIA PERFIL DE USUARIO VINCULADO
        include "check_permission.php";
        // APATH QUE O USER ESTA TENTANDO ACESSAR PARA VERIFICAR NO PERFIL SE TEM ACESSO2
        verificaPermissao('/cadastro_parametro.php');
		
		cabecalho("Cadastro de Parâmetros");

		$campos = [
			campo("Código", "busca_codigo", $_POST["busca_codigo"]?? "", 2, "MASCARA_NUMERO", "maxlength='6'"),
			campo("Nome", 	"busca_nome_like", $_POST["busca_nome_like"]?? "", 4, "", "maxlength='65'"),
      		combo("Acordo", "busca_acordo", $_POST["busca_acordo"]?? "", 2, ["" => "Todos", "sim" => "Sim", "nao" => "Não"]),
			combo("Banco de Horas", "busca_banco", $_POST["busca_banco"]?? "", 2, ["" => "Todos", "sim" => "Sim", "nao" => "Não"]),
			campo("Categoria", "busca_categoria", $_POST["busca_categoria"]?? "", 2),
			campo("Sindicato", "busca_sindicato", $_POST["busca_sindicato"]?? "", 2),
			combo("Turno", "busca_turno", $_POST["busca_turno"]?? "", 2, ["" => "Todos", "M" => "Manhã", "T" => "Tarde", "V" => "Vespertino", "N" => "Noite", "D" => "Diurno"]),
			combo("Status", "busca_status", $_POST["busca_status"]?? "ativo", 2, ["" => "Todos", "ativo" => "Ativo", "inativo" => "Inativo"])
		];

		$botoes = [
			botao("Buscar", "index"),
			botao("Inserir", "mostrarFormParametro","","","","","btn btn-success"),
		];
		
		echo abre_form();
		echo linha_form($campos);
		echo fecha_form($botoes);

		//Grid dinâmico{
			$gridFields = [
				"CÓDIGO" 				=> "para_nb_id",
				"NOME" 					=> "para_tx_nome",
				"TIPO" 					=> "para_tx_tipo",
				"H.E. SEMANAL" 			=> "CONCAT(para_tx_percHESemanal, '%') AS para_tx_percHESemanal",
				"H.E. EX." 				=> "CONCAT(para_tx_percHEEx, '%') AS para_tx_percHEEx",
				"ACORDO" 				=> "para_tx_acordo",
				"INÍCIO" 				=> "DATE_FORMAT(para_tx_inicioAcordo, '%d/%m/%Y ')",
				"FIM" 					=> "DATE_FORMAT(para_tx_fimAcordo, '%d/%m/%Y ')",
				"CATEGORIA" 			=> "para_tx_categoria",
				"SINDICATO" 			=> "para_tx_sindicato",
				"TURNO" 				=> "para_tx_turno",
				"STATUS" 				=> "para_tx_status"
			];

			$camposBusca = [
				"busca_codigo"		=> "para_nb_id",
				"busca_nome_like"	=> "para_tx_nome",
				"busca_acordo"		=> "para_tx_acordo",
				"busca_banco"		=> "para_tx_banco",
				"busca_categoria"	=> "para_tx_categoria",
				"busca_sindicato"	=> "para_tx_sindicato",
				"busca_turno"		=> "para_tx_turno",
				"busca_status"		=> "para_tx_status"
			];

			$queryBase = 
				"SELECT ".implode(", ", array_values($gridFields))." FROM parametro
					LEFT JOIN escala ON para_nb_id = esca_nb_parametro"
			;

			$actions = criarIconesGrid(
				["glyphicon glyphicon-search search-view", "glyphicon glyphicon-duplicate search-duplicate", "glyphicon glyphicon-remove search-remove"],
				["cadastro_parametro.php", "cadastro_parametro.php", "cadastro_parametro.php"],
				["modificarParametro()", "duplicarParametro()", "excluirParametro()"],
				["", "", "Deseja realmente excluir este parâmetro?"]
			);
	
			$indiceStatus = array_search("STATUS", array_keys($gridFields));
			$actions["functions"][2] .= 
				"esconderInativar('glyphicon glyphicon-remove search-remove', {$indiceStatus});"
			;
	
			$gridFields["actions"] = $actions["tags"];
	
			$jsFunctions =
				"const funcoesInternas = function(){
					".implode(" ", $actions["functions"])."
				}"
			;

			echo gridDinamico("tabelaParametros", $gridFields, $camposBusca, $queryBase, $jsFunctions);
		//}

		rodape();

	}
