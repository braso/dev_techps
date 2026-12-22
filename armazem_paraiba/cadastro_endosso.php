<?php
/*
		ini_set("display_errors", 1);
		error_reporting(E_ALL);
*/
		header("Cache-Control: no-cache, no-store, must-revalidate"); // HTTP 1.1.
		header("Pragma: no-cache"); // HTTP 1.0.
		header("Expires: 0");

	date_default_timezone_set('America/Sao_Paulo');

	require_once __DIR__."/funcoes_ponto.php"; // conecta.php importado dentro de funcoes_ponto
	include_once "check_permission.php";
	
	$chkEndossoEmpresa = query("SHOW COLUMNS FROM endosso LIKE 'endo_nb_empresa';");
	if(!is_string($chkEndossoEmpresa) && $chkEndossoEmpresa && mysqli_num_rows($chkEndossoEmpresa) == 0){
		@query("ALTER TABLE endosso ADD COLUMN endo_nb_empresa INT NULL AFTER endo_nb_entidade;");
	}

	function conferirErros($modo = 0, $idMotorista = null): string{
		//Modo = 0: Conferência geral dos parâmetros do formulário.
		//Modo = 1: Conferência do caso de um motorista específico.
		
		if($modo == 0){
			//Conferir se os campos obrigatórios estão preenchidos corretamente{
				$baseErrMsg = "Há campos obrigatórios incorretos: ";
				$errorMsg = $baseErrMsg;
				if(!isset($_POST["empresa"])){
					if(!isset($_POST["busca_motorista"])){
						if($_SESSION["user_tx_nivel"] == "Super Administrador"){
							$_POST["errorFields"][] = "empresa";
							$errorMsg .= "Empresa, ";
						}else{
							$_POST["empresa"] = $_SESSION["user_nb_empresa"];
						}
					}else{
						$empresa = mysqli_fetch_assoc(query(
							"SELECT empresa.empr_nb_id FROM empresa JOIN entidade ON empr_nb_id = enti_nb_empresa WHERE enti_nb_id = ".$_POST["busca_motorista"]." LIMIT 1;"
						));
						$_POST["empresa"] = $empresa["empr_nb_id"];
					}
				}
				if(empty($_POST["data_de"]) || empty($_POST["data_ate"]) || !preg_match("/^\d{4}-\d{2}-\d{2}$/", $_POST["data_de"]) || !preg_match("/^\d{4}-\d{2}-\d{2}$/", $_POST["data_ate"])){
					$errorMsg .= "Data, ";
					$_POST["errorFields"][] = "data_de";
					$_POST["errorFields"][] = "data_ate";
				}
				if($errorMsg != $baseErrMsg){
					return "ERRO: ".substr($errorMsg, 0, strlen($errorMsg)-2);
				}
	
				if(!empty($_POST["extraPago"]) && !preg_match("/^\d{2,4}:\d{2}$/", $_POST["extraPago"])){
					$errorMsg = "Máximo de horas preenchido incorretamente. ";
					$_POST["errorFields"][] = "extraPago";
				}
				if(!empty($_POST["horas_a_descontar"]) && !preg_match("/^\d{2,4}:\d{2}$/", $_POST["horas_a_descontar"])){
					$errorMsg = "Horas a descontar preenchido incorretamente. ";
					$_POST["errorFields"][] = "horas_a_descontar";
				}
				if($errorMsg != $baseErrMsg){
					return "ERRO: ".substr($errorMsg, 0, strlen($errorMsg)-2);
				}
			//}
	
			//Conferir se o endosso tem mais de um mês{
				$difference = strtotime($_POST["data_ate"]) - strtotime($_POST["data_de"]);
				$dateDiff = date_diff(DateTime::createFromFormat("Y-m-d", $_POST["data_ate"]), DateTime::createFromFormat("Y-m-d", $_POST["data_de"]));
				if($dateDiff->m > 0){
					$errorMsg = "Não é possível cadastrar um endosso com mais de um mês.";
				}
				unset($difference);
			//}

			//Conferir se o endosso passa da data atual{
				if($_POST["data_de"] >= date("Y-m-d") || $_POST["data_ate"] >= date("Y-m-d")){
					$errorMsg = "Não é possível cadastrar um endosso que inclua a data atual ou datas futuras.";
					$_POST["errorFields"][] = "data_de";
					$_POST["errorFields"][] = "data_ate";
				}
			//}

			if($errorMsg != $baseErrMsg){
				return "ERRO: ".$errorMsg;
			}
		}elseif($modo == 1){
			if(empty($idMotorista)){
				return "ERRO: parâmetros de conferirErros() incorretos.  ";
			}
			
			$motorista = mysqli_fetch_assoc(query(
				"SELECT * FROM entidade "
				." WHERE enti_tx_status = 'ativo'"
					." AND enti_nb_id = ".$idMotorista
					." AND EXISTS (
						SELECT 1
						FROM user u
						JOIN usuario_perfil up ON u.user_nb_id = up.user_nb_id AND up.ativo = 1
						JOIN perfil_menu_item p ON up.perfil_nb_id = p.perfil_nb_id AND p.perm_ver = 1
						JOIN menu_item m ON p.menu_nb_id = m.menu_nb_id AND m.menu_tx_ativo = 1 AND m.menu_tx_path = '/batida_ponto.php'
						WHERE u.user_nb_entidade = entidade.enti_nb_id AND u.user_tx_status = 'ativo'
					);"
			));

			if(empty($motorista)){
				return "Funcionário não encontrado, inativo ou não registra ponto.  ";
			}

			$motErrMsg = "";

			//Conferir se está tentando endossar meses anteriores ao cadastro do motorista{
				$dataCadastro = new DateTime($motorista["enti_tx_admissao"]." 00:00:00");
				if($_POST["data_de"] < $dataCadastro->format("Y-m-01")){
					$motErrMsg = "Não é possível cadastrar um endosso antes do mês de admissão (".$dataCadastro->format("m/Y")."). ";
					$_POST["errorFields"][] = "data_de";
				}
			//}

			if(empty($motErrMsg)){
				//Conferir se está entrelaçado com outro endosso{
					$endossosMotorista = mysqli_fetch_assoc(query(
						"SELECT endo_tx_de, endo_tx_ate FROM endosso"
							." WHERE endo_nb_entidade = ".$motorista["enti_nb_id"].""
								." AND ("
									." (endo_tx_ate >= '".$_POST["data_de"]."')"
									." AND ('".$_POST["data_ate"]."' >= endo_tx_de)"
								." )"
								." AND endo_tx_status = 'ativo'"
							." LIMIT 1;"
					));
					if(!empty($endossosMotorista)){
						$endossosMotorista["endo_tx_de"]  = vsprintf("%02d/%02d/%04d", array_reverse(explode("-", $endossosMotorista["endo_tx_de"])));
						$endossosMotorista["endo_tx_ate"] = vsprintf("%02d/%02d/%04d", array_reverse(explode("-", $endossosMotorista["endo_tx_ate"])));
						$motErrMsg = "Já endossado de ".$endossosMotorista["endo_tx_de"]." até ".$endossosMotorista["endo_tx_ate"].".  ";
						$_POST["errorFields"][] = "data_de";
						$_POST["errorFields"][] = "data_ate";
					}
					unset($endossosMotorista);
				//}

				$possuiEndoPosterior = false;
			
				//Conferir se está tentando endossar antes de outro endosso{
					$possuiEndoPosterior = mysqli_fetch_all(query(
							"SELECT endo_tx_de FROM endosso"
								." WHERE endo_nb_entidade = '".$motorista["enti_nb_id"]."'"
									." AND endo_tx_status = 'ativo'"
								." ORDER BY endo_tx_de DESC"
								." LIMIT 1;"
					),MYSQLI_ASSOC);
					if((count($possuiEndoPosterior) > 0)){
						//Conferir se o endosso que está sendo feito vem antes do primeiro{
							if($_POST["data_ate"] < $possuiEndoPosterior[0]["endo_tx_de"]){
								$motErrMsg = "Já existe um endosso depois de ".vsprintf("%02d/%02d/%04d", array_reverse(explode("-", $_POST["data_ate"]))).".  ";
								$_POST["errorFields"][] = "data_ate";
							}
						//}
					}
					$possuiEndoPosterior = (count($possuiEndoPosterior) == 0);
				//}
			}

			

			if(empty($motErrMsg)){
				//Conferir se tem espaço entre o último endosso e o endosso atual{
					$ultimoEndosso = mysqli_fetch_all(
						query(
							"SELECT * FROM endosso
								WHERE endo_nb_entidade = '".$motorista["enti_nb_id"]."'
									AND endo_tx_ate < '".$_POST["data_de"]."'
									AND endo_tx_status = 'ativo'
								ORDER BY endo_tx_ate DESC
								LIMIT 1;"
						),
						MYSQLI_ASSOC
					);

					if(is_array($ultimoEndosso) && count($ultimoEndosso) > 0 && !$possuiEndoPosterior){ //Se possui um último Endosso
						$ultimoEndosso = $ultimoEndosso[0];
						$ultimoEndosso["endo_tx_ate"] = DateTime::createFromFormat("Y-m-d", $ultimoEndosso["endo_tx_ate"]);
						$dataDe = DateTime::createFromFormat("Y-m-d", $_POST["data_de"]);
						$qtdDias = date_diff($ultimoEndosso["endo_tx_ate"], $dataDe);
						if($qtdDias->days > 1){
							$motErrMsg = "Há um tempo não endossado entre ".$ultimoEndosso["endo_tx_ate"]->format("d/m/Y")." e ".$dataDe->format("d/m/Y").".  ";
							$_POST["errorFields"][] = "data_de";
						}
					}else{ //Se é o primeiro endosso sendo feito para este motorista
						if(isset($motorista["enti_tx_banco"])){
							$ultimoEndosso["endo_tx_saldo"] = $motorista["enti_tx_banco"];
						}else{
							$ultimoEndosso["endo_tx_saldo"] = "00:00";
						}
					}
				//}
			}

			if(!empty($motErrMsg)){
				return $motErrMsg;
			}
		}else{
			return "Modo incorreto em conferirErros.";
		}

		//String vazia significa "Sem Erros";
		return "";
	}

	function pegarSaldoPeriodoNegativo(){
		$err = conferirErros();
		if(!empty($err)){
			set_status($err);
			index();
			exit;	
		}

		if(empty($_POST["busca_motorista"])){
			set_status("ERRO: Insira o motorista para consultar seu saldo.");
			index();
			exit;
		}

		$err = conferirErros(1, $_POST["busca_motorista"]);
		if(!empty($err)){
			set_status("ERRO: ".$err);
			index();
			exit;
		}

		$motorista = mysqli_fetch_assoc(query(
			"SELECT * FROM entidade
			 LEFT JOIN empresa ON entidade.enti_nb_empresa = empresa.empr_nb_id
			 LEFT JOIN cidade  ON empresa.empr_nb_cidade = cidade.cida_nb_id
			 LEFT JOIN parametro ON enti_nb_parametro = para_nb_id
			 WHERE enti_tx_status = 'ativo'
				 AND enti_nb_id = '{$_POST["busca_motorista"]}'
			 LIMIT 1;"
		));

		$configFalta = parametroFaltaConfig($motorista);
		$descFaltasNaoJustificadas = "00:00";
		$saldoRestante = "00:00";
		for($dia = new DateTime($_POST["data_de"]); $dia <= new DateTime($_POST["data_ate"]); $dia->add(DateInterval::createFromDateString("1 day"))){
			$row = diaDetalhePonto($motorista, $dia->format("Y-m-d"));
			if(diaDetalheEhFaltaNaoJustificada($row)){
				$descFaltasNaoJustificadas = operarHorarios([$descFaltasNaoJustificadas, diaDetalheHorasFaltaNaoJustificada($row)], "+");
			}else{
				$saldoRestante = operarHorarios([$saldoRestante, $row["diffSaldo"]], "+");
			}
		}
		
		if($saldoRestante[0] == "-"){
			$_POST["horas_a_descontar"] = $saldoRestante;
		}else{
			$_POST["horas_a_descontar"] = "00:00";
		}

		if($descFaltasNaoJustificadas != "00:00"){
			if(!$configFalta["ativa"]){
				set_status("Além desse, há um período de {$descFaltasNaoJustificadas} em faltas não justificadas que será perdoado (regra geral desligada).");
			}else{
				set_status("Além desse, há um período de {$descFaltasNaoJustificadas} que já será descontado por faltas não justificadas.");
			}
		}

		index();
		exit;
	}

	function pegarSaldoPeriodo(){
		pegarSaldoTotal(true);
	}

	function pegarSaldoTotal($somentePeriodo = false){

		
		if(empty($_POST["busca_motorista"])){
			set_status("ERRO: Insira o motorista para consultar seu saldo.");
			index();
			exit;
		}

		$err = conferirErros(1, $_POST["busca_motorista"]);

		if(!empty($err)){
			set_status("ERRO: ".$err);
			index();
			exit;
		}

		$_POST["extraPago"] = "00:00";

		if(empty($_POST["busca_motorista"]) || empty($_POST["data_de"]) || empty($_POST["data_ate"])){
			set_status("ERRO: Insira funcionário e datas para inserir o saldo possível.");
			index();
			exit;
		}


		$motorista = mysqli_fetch_assoc(query(
			"SELECT * FROM entidade
			 LEFT JOIN empresa ON entidade.enti_nb_empresa = empresa.empr_nb_id
			 LEFT JOIN cidade  ON empresa.empr_nb_cidade = cidade.cida_nb_id
			 LEFT JOIN parametro ON enti_nb_parametro = para_nb_id
			 WHERE enti_tx_status = 'ativo'
				 AND enti_nb_id = '{$_POST["busca_motorista"]}'
			 LIMIT 1;"
		));


		$ultimoEndosso = mysqli_fetch_assoc(query(
			"SELECT enti_tx_matricula, endo_tx_filename FROM endosso "
				." JOIN entidade ON enti_nb_id = endo_nb_entidade"
				." WHERE endo_tx_status = 'ativo'"
					." AND endo_nb_entidade = ".$_POST["busca_motorista"]
				." ORDER BY endo_tx_ate DESC, endo_nb_id DESC"
				." LIMIT 1;"
		));

		
		if(!empty($ultimoEndosso["endo_tx_filename"]) && file_exists($_SERVER["DOCUMENT_ROOT"].$_ENV["APP_PATH"].$_ENV["CONTEX_PATH"]."/arquivos/endosso/".$ultimoEndosso["endo_tx_filename"].".csv")){
			$ultimoEndosso = lerEndossoCSV($ultimoEndosso["endo_tx_filename"]);
			$saldoAnterior = $ultimoEndosso["totalResumo"]["saldoFinal"];

			$dataDe = new DateTime($ultimoEndosso["endo_tx_ate"]);
			$dataDe->modify("+1 day");
		}else{
			$saldoAnterior = $motorista["enti_tx_banco"];
			$dataDe = new DateTime($_POST["data_de"]);
		}
		$dataAte = new DateTime($_POST["data_ate"]);
		
		$rows = [];


		$configFalta = parametroFaltaConfig($motorista);
		$descFaltasNaoJustificadas = "00:00";

		for(
			$date = $dataDe;
			date_diff($date, $dataAte)->days >= 0 && !(date_diff($date, $dataAte)->invert);
			$date = date_add($date, DateInterval::createFromDateString("1 day"))
		){
			$row = diaDetalhePonto($motorista, $date->format("Y-m-d"));
			if(diaDetalheEhFaltaNaoJustificada($row)){
				$descFaltasNaoJustificadas = operarHorarios([$descFaltasNaoJustificadas, diaDetalheHorasFaltaNaoJustificada($row)], "+");
				/* O dia de falta nao entra no saldo do periodo: com a regra geral
				   ligada o desconto e aplicado pelo nucleo; desligada, a falta e
				   perdoada (nao desconta de nada). */
				$row["diffSaldo"] = "00:00";
			}

			$rows[] = $row;
		}

		

		$totalResumo = setTotalResumo(array_slice(array_keys($rows[0]), 7));
		somarTotais($totalResumo, $rows);

		/* ── Previa do fechamento ─────────────────────────────────────────
		   Chama o MESMO nucleo que a gravacao vai chamar, com as mesmas
		   entradas. Antes aqui se calculava com teto "999:59" e sem olhar os
		   parametros, entao o numero conferido na tela nao era o numero
		   gravado depois. */
		$previa = endossoOrdemPagamento([
			"saldoAnterior"             => $saldoAnterior,
			"saldoPeriodo"              => $totalResumo["diffSaldo"],
			"he50"                      => $totalResumo["he50"],
			"he100"                     => $totalResumo["he100"],
			"regimeBancoHoras"          => (($motorista["para_tx_banco"] ?? "") === "sim"),
			"pagarHEComPeriodoNegativo" => (($motorista["para_tx_pagarHEExComPerNeg"] ?? "nao") === "sim"),
			"descontoFaltas"            => $descFaltasNaoJustificadas,
			"faltaNegativa"             => $configFalta["negativa"],
			"faltaDescontaSaldo"        => $configFalta["descontaSaldo"],
			"perdoarFaltas"             => !$configFalta["ativa"],
			"limiteBancoHoras"          => ($motorista["para_tx_horasLimite"] ?? ""),
		]);

		$totalResumo["he50APagar"]    = $previa["pago50"];
		$totalResumo["he100APagar"]   = $previa["pago100"];
		$totalResumo["pago_banco"]    = $previa["pagoBanco"];
		$totalResumo["saldoAnterior"] = $previa["saldoAnterior"];
		$totalResumo["saldoBruto"]    = $previa["saldoBruto"];

		/* O link "inserir todo o saldo possivel" preenche o campo com
		   banco positivo + saldo do periodo que sobra depois da HE 100%.
		   A HE 100% nao entra no campo: ela e paga sempre pela ordem
		   automatica. Ex.: banco 143:14, periodo 26:15 e HE 100% 21:07 ->
		   143:14 + (26:15 - 21:07) = 148:22. */
		$restantePeriodo = endossoMinutos($previa["saldoPeriodo"])
			- endossoMinutos($previa["pago100"]);
		$periodoHE50Disponivel = min(
			endossoMinutos($totalResumo["he50"]),
			max(0, $restantePeriodo)
		);
		$bancoDisponivel = max(
			0,
			endossoMinutos($previa["saldoAnterior"]) + min(0, $restantePeriodo)
		);
		$maximoPagavel = $somentePeriodo
			? $periodoHE50Disponivel
			: $periodoHE50Disponivel + $bancoDisponivel;
		$_POST["extraPago"] = endossoHoras($maximoPagavel);
		$avisoFaltas = "";
		if($descFaltasNaoJustificadas != "00:00"){
			$avisoFaltas = !$configFalta["ativa"]
				? " Faltas não justificadas: {$descFaltasNaoJustificadas} apuradas e perdoadas (regra geral desligada)."
				: " Faltas não justificadas: {$descFaltasNaoJustificadas} serão abatidas das horas 50% a receber.";
		}
		if($somentePeriodo){
			set_status(
				"Somente o período: H.E. 50% disponível = {$_POST["extraPago"]}."
				." A H.E. 100% de {$previa["pago100"]} é paga à parte; o banco não será usado."
				.$avisoFaltas
			);
		}else{
			set_status(
				"Pela ordem automática, a H.E. 100% é sempre paga: {$previa["pago100"]}"
				." (H.E. 50% automática: {$previa["pago50"]})."
				." O máximo de H.E. 50% + banco que pode ser pago é: {$_POST["extraPago"]}"
				.$avisoFaltas
			);
		}

		/* Mostra o resultado exato do valor que o link acabou de escrever,
		   inclusive a parcela que sai do banco de horas. */
		$previaPedido = endossoOrdemPagamento([
			"saldoAnterior"             => $saldoAnterior,
			"saldoPeriodo"              => $totalResumo["diffSaldo"],
			"he50"                      => $totalResumo["he50"],
			"he100"                     => $totalResumo["he100"],
			"regimeBancoHoras"          => (($motorista["para_tx_banco"] ?? "") === "sim"),
			"pagarHEComPeriodoNegativo" => (($motorista["para_tx_pagarHEExComPerNeg"] ?? "nao") === "sim"),
			"pagamentoSolicitado"       => $_POST["extraPago"],
			"descontoFaltas"            => $descFaltasNaoJustificadas,
			"faltaNegativa"             => $configFalta["negativa"],
			"faltaDescontaSaldo"        => $configFalta["descontaSaldo"],
			"perdoarFaltas"             => !$configFalta["ativa"],
			"limiteBancoHoras"          => ($motorista["para_tx_horasLimite"] ?? ""),
		]);
		if(endossoMinutos($previaPedido["pagoBanco"]) > 0){
			set_status(
				"Do pedido de {$_POST["extraPago"]}, " . $previaPedido["pagoBanco"] . " sai do SALDO ACUMULADO (banco de horas): "
				. $previaPedido["pago50"] . " saem do período e "
				. $previaPedido["pago100"] . " de H.E. 100% são pagas à parte."
			);
		}
	if(!empty($previa["excedeuLimiteBanco"])){
			set_status(
				"Atenção: o saldo final de {$previa["saldoFinal"]} passa do limite de"
				." {$previa["limiteBanco"]} declarado no parâmetro do banco de horas."
				." O sistema não corta nada por conta própria — a decisão de compensar,"
				." pagar ou perdoar é de quem fecha."
			);
		}

		index();
		exit;
	}

function cadastrar(){

		global $CONTEX;
		
		$err = conferirErros();
		if(!empty($err)){
			set_status($err);
			index();
			exit;
		}


		if(empty($_POST["endosso_confirmado"])){
			//Criar formulário de confirmação{
				$formConfirmacao = 
					"var formConfirmacao = document.createElement('form');"
					."formConfirmacao.name = 'formConfirmacao';"
					."formConfirmacao.method = 'post';"
					."formConfirmacao.style.display = 'none';"
					."formConfirmacao.action = '".$_SERVER["REQUEST_URI"]."';";
				foreach($_POST as $key => $value){
					if($key == 'acao'){
						continue;
					}

					$formConfirmacao .= 
						"input = document.createElement('input');"
						."input.name = '".$key."';"
						."input.setAttribute('value', '".$value."');"
						."formConfirmacao.appendChild(input);"
					;
				}
				echo
    				"<!DOCTYPE html><html lang='en'><head><meta charset='UTF-8'><meta name='viewport' content='width=device-width, initial-scale=1.0'><title>Document</title></head><body></body></html>"
    				."<script>"
    					."var confirmado = confirm('O endosso, uma vez realizado, é irreversível. Deseja continuar?');"
    					.$formConfirmacao
						."input = document.createElement('input');"
    					."input.name = 'endosso_confirmado';"
    					."input.setAttribute('value', confirmado);"
    					."formConfirmacao.appendChild(input);"
						
						."input = document.createElement('input');"
    					."input.name = 'acao';"
    					."input.setAttribute('value', 'cadastrar()');"
    					."formConfirmacao.appendChild(input);"
    					
						."document.body.appendChild(formConfirmacao);"
						."formConfirmacao.submit();"
    				."</script>"
    			;
    			exit;
			//}
		}elseif($_POST["endosso_confirmado"] == "false"){
		    index();
		    exit;
		}
		unset($_POST["endosso_confirmado"], $_POST["acao"]);

		$motoristas = mysqli_fetch_all(query(
			"SELECT * FROM entidade
				LEFT JOIN empresa ON entidade.enti_nb_empresa = empresa.empr_nb_id
				LEFT JOIN cidade  ON empresa.empr_nb_cidade = cidade.cida_nb_id
				LEFT JOIN parametro ON enti_nb_parametro = para_nb_id
				WHERE enti_tx_status = 'ativo'
					AND enti_nb_empresa = {$_POST["empresa"]}
					".((!empty($_POST["busca_motorista"]))? " AND enti_nb_id = {$_POST["busca_motorista"]}": "")."
					AND EXISTS (
						SELECT 1
						FROM user u
						JOIN usuario_perfil up ON u.user_nb_id = up.user_nb_id AND up.ativo = 1
						JOIN perfil_menu_item p ON up.perfil_nb_id = p.perfil_nb_id AND p.perm_ver = 1
						JOIN menu_item m ON p.menu_nb_id = m.menu_nb_id AND m.menu_tx_ativo = 1 AND m.menu_tx_path = '/batida_ponto.php'
						WHERE u.user_nb_entidade = entidade.enti_nb_id AND u.user_tx_status = 'ativo'
					)
				ORDER BY enti_tx_nome ASC;"
		), MYSQLI_ASSOC);

		$novosEndossos = [];

		foreach($motoristas as $motorista){
			$motErrMsg = conferirErros(1, $motorista["enti_nb_id"]);
			if(!empty($motErrMsg)){
				$novoEndosso = [
					"endo_nb_entidade" 	=> $motorista["enti_nb_id"],
					"endo_tx_matricula" => $motorista["enti_tx_matricula"],
					"error" 			=> True,
					"errorMsg" 			=> "[".$motorista["enti_tx_matricula"]."] ".$motorista["enti_tx_nome"].": ".substr($motErrMsg, 0, strlen($motErrMsg)-2)
				];
				$novosEndossos[] = $novoEndosso;
				continue;
			}

			$configFalta = parametroFaltaConfig($motorista);
			$descFaltasNaoJustificadas = "00:00";
			//Pegar dados dos dias{
				$rows = [];
				$dateDiff = date_diff(DateTime::createFromFormat("Y-m-d", $_POST["data_ate"]), DateTime::createFromFormat("Y-m-d", $_POST["data_de"]));
				for ($i = 0; $i <= $dateDiff->d; $i++) {
					$dataVez = strtotime($_POST["data_de"]);
					$dataVez = date("Y-m-d", $dataVez+($i*60*60*24));
					$aDetalhado = diaDetalhePonto($motorista, $dataVez);

					
					$row = array_merge([verificaTolerancia($aDetalhado["diffSaldo"], $dataVez, $motorista["enti_nb_id"])], $aDetalhado);

					// Remove colunas de escala que não têm cabeçalho na tabela de endosso
					if(isset($row["inicioEscala"])) unset($row["inicioEscala"]);
					if(isset($row["fimEscala"])) unset($row["fimEscala"]);

					if(diaDetalheEhFaltaNaoJustificada($row)){
						$descFaltasNaoJustificadas = operarHorarios([$descFaltasNaoJustificadas, diaDetalheHorasFaltaNaoJustificada($row)], "+");
						/* O dia de falta nao entra no saldo do periodo: com a regra
						   geral ligada o desconto e aplicado pelo nucleo; desligada,
						   a falta e perdoada (nao desconta de nada). */
						$row["diffSaldo"] = "00:00";
					}
					if(is_int(strpos($row[0], "Ajuste de Ponto"))){
						$row[0] = str_replace("Ajuste de Ponto", "Ajuste de Ponto(endossado)", $row[0]);
						$row[0] = str_replace("glyphicon glyphicon-pencil'>", "glyphicon glyphicon-pencil'>(E)", $row[0]);
					}

					foreach($row as $key => &$value){
						if ($value == "00:00" && $key != "diffSaldo"){
							$value = "";
						}
					}
					$rows[] = $row;
				}
				$totalResumo = setTotalResumo(array_slice(array_keys($rows[0]), 7));
				somarTotais($totalResumo, $rows);
			//}
			

			$ultimoEndosso = mysqli_fetch_assoc(query(
				"SELECT * FROM endosso
					WHERE endo_tx_status = 'ativo'
						AND endo_nb_entidade = '{$motorista["enti_nb_id"]}'
						AND endo_tx_ate < '{$_POST["data_de"]}'
					ORDER BY endo_tx_ate DESC
					LIMIT 1;"
			));

			if(empty($ultimoEndosso)){
				if(!empty($motorista["enti_tx_banco"])){
					$ultimoEndosso["endo_tx_saldo"] = $motorista["enti_tx_banco"];
				}else{
					$ultimoEndosso["endo_tx_saldo"] = "00:00";
				}
			}
			$saldoAnterior = $ultimoEndosso["endo_tx_saldo"];
			if(!empty($ultimoEndosso["endo_tx_filename"]) && file_exists($_SERVER["DOCUMENT_ROOT"].$_ENV["APP_PATH"].$_ENV["CONTEX_PATH"]."/arquivos/endosso/".$ultimoEndosso["endo_tx_filename"].".csv")){
				$ultimoEndossoCSV = lerEndossoCSV($ultimoEndosso["endo_tx_filename"]);
				$saldoAnterior = $ultimoEndossoCSV["totalResumo"]["saldoFinal"];
			}
				
			//Calculando datas de início e fim do ciclo{
				$aEndosso = mysqli_fetch_array(query(
					"SELECT endo_tx_dataCadastro, endo_tx_ate, endo_tx_max50APagar FROM endosso 
						WHERE endo_nb_entidade = '".$motorista["enti_nb_id"]."'"
				), MYSQLI_BOTH);
				
				if(!empty($motorista["para_nb_qDias"]) && !empty($aEndosso)){
					$dataCicloProx = strtotime($motorista["para_tx_inicioAcordo"]);
					while($dataCicloProx < strtotime($aEndosso["endo_tx_ate"])){
						$dataCicloProx += intval($motorista["para_nb_qDias"])*60*60*24;
					}
					$dataCicloAnt = $dataCicloProx - intval($motorista["para_nb_qDias"])*60*60*24;
	
					$dataCicloProx = date("Y-m-d", $dataCicloProx);
					$dataCicloAnt  = date("Y-m-d", $dataCicloAnt);
				}else{
					$dataCicloProx = "--/--/----";
					$dataCicloAnt  = "--/--/----";
				}
			//}

			/* ── Ordem de pagamento das horas extras ──────────────────────
			   Toda a decisao de quanto pagar esta em
			   contex20/calculo_endosso.php, que e puro e compartilhado pelos
			   dois clientes. Esta tela apenas coleta o que o usuario pediu e
			   o que o parametro manda, e grava o resultado.

			   Nao acrescente regra de pagamento aqui. Se a regra mudar, ela
			   muda no nucleo, com teste, e vale para os dois clientes de uma
			   vez. Foi a ausencia dessa fronteira que produziu as regras
			   automaticas invisiveis que existiam nesta funcao. */
			$pagarExtras = (!empty($_POST["pagar_horas"]) && $_POST["pagar_horas"] == "sim");
			$descontarAtrasos = (!empty($_POST["descontar_horas"]) && $_POST["descontar_horas"] == "sim");

			$pagamento = endossoOrdemPagamento([
				"saldoAnterior"             => $saldoAnterior,
				"saldoPeriodo"              => $totalResumo["diffSaldo"],
				"he50"                      => $totalResumo["he50"],
				"he100"                     => $totalResumo["he100"],
				"regimeBancoHoras"          => (($motorista["para_tx_banco"] ?? "") === "sim"),
				"pagarHEComPeriodoNegativo" => (($motorista["para_tx_pagarHEExComPerNeg"] ?? "nao") === "sim"),
				"pagamentoSolicitado"       => $pagarExtras ? ($_POST["extraPago"] ?? "") : "",
				"descontoSolicitado"        => $descontarAtrasos ? ($_POST["horas_a_descontar"] ?? "") : "",
				"zerarSaldoNegativo"        => (($_POST["zerarSaldoNegativo"] ?? "nao") === "sim"),
				"descontoFaltas"            => $descFaltasNaoJustificadas,
				"faltaNegativa"             => $configFalta["negativa"],
				"faltaDescontaSaldo"        => $configFalta["descontaSaldo"],
				"perdoarFaltas"             => !$configFalta["ativa"],
				"limiteBancoHoras"          => ($motorista["para_tx_horasLimite"] ?? ""),
			]);

			$totalResumo["desconto_manual"] = $pagamento["descontoManual"];
			$totalResumo["desconto_faltas_nao_justificadas"] = $pagamento["descontoFaltas"];
			$totalResumo["faltas_apuradas"] = $pagamento["faltasApuradas"];
			$totalResumo["faltas_abatidas_he50"] = $pagamento["faltasAbatidasHe50"];
			$totalResumo["faltas_abatidas_saldo"] = $pagamento["faltasAbatidasSaldo"];
			$totalResumo["faltas_saldo_negativo"] = $pagamento["faltasSaldoNegativo"];
			$totalResumo["faltas_absorvidas"] = $pagamento["faltasAbsorvidas"];
			$totalResumo["faltas_perdoadas"] = $pagamento["faltasPerdoadas"];
			$totalResumo["saldoAnterior"]   = $pagamento["saldoAnterior"];
			/* O periodo gravado e o periodo real do funcionario. Antes aqui se
			   gravava o que sobrava depois do pagamento, e o campo chamado
			   "saldo do periodo" nao continha o saldo do periodo: era por isso
			   que conferir um endosso dava numero que nunca existiu. */
			$totalResumo["diffSaldo"]       = $pagamento["saldoPeriodo"];
			$totalResumo["saldoBruto"]      = $pagamento["saldoBruto"];
			$totalResumo["saldoFinal"]      = $pagamento["saldoFinal"];
			$totalResumo["he50APagar"]      = $pagamento["pago50"];
			$totalResumo["he100APagar"]     = $pagamento["pago100"];
			$totalResumo["pago_banco"]      = $pagamento["pagoBanco"];
			$totalResumo["HESemanalAPagar"] = $pagamento["pago50"];
			$totalResumo["HEExAPagar"]      = $pagamento["pago100"];
			/* Campos novos: sem eles o fechamento nao e auditavel depois.
			   saldo_perdoado e quanto o "Zerar saldos negativos" absorveu, que
			   antes nao ficava registrado em lugar nenhum. regra_pagamento
			   congela qual versao da regra gerou este endosso, para que uma
			   correcao futura nao reinterprete o passado. */
			$totalResumo["saldo_perdoado"]  = $pagamento["perdoado"];
			$totalResumo["regra_pagamento"] = $pagamento["regra"];
		/* O teto do banco de horas nao corta nada: fica gravado para a conferencia
		   e aparece em aviso na tela. */
		$totalResumo["limite_banco"]        = $pagamento["limiteBanco"];
		$totalResumo["excedeu_limite_banco"] = $pagamento["excedeuLimiteBanco"]? "sim": "nao";

			$limitToApply = $pagamento["tetoAplicado"];

			$novoEndosso = [
				"endo_nb_entidade" 		  => $motorista["enti_nb_id"],
				"endo_nb_empresa" 		  => $motorista["enti_nb_empresa"],
				"endo_tx_nome" 			  => $motorista["enti_tx_nome"],
				"endo_tx_matricula" 	  => $motorista["enti_tx_matricula"],
				"endo_tx_mes" 			  => substr($_POST["data_de"], 0, 8)."01",
				"endo_tx_de" 			  => $_POST["data_de"],
				"endo_tx_ate" 			  => $_POST["data_ate"],
				"endo_tx_dataCadastro" 	  => date("Y-m-d H:i:s"),
				"endo_nb_userCadastro" 	  => $_SESSION["user_nb_id"],
				"endo_tx_status" 		  => "ativo",
				"endo_tx_max50APagar" 	  => $limitToApply,
				"endo_tx_pontos"		  => $rows,
				"totalResumo"			  => $totalResumo
			];

			$novoEndosso["endo_tx_pontos"] = json_encode($novoEndosso["endo_tx_pontos"]);
			$novoEndosso["endo_tx_pontos"] = str_replace("<\/", "</", $novoEndosso["endo_tx_pontos"]);

			$novosEndossos[] = $novoEndosso;
		}

		$baseErrMsg = "<br><br>ERRO(S):<br>";
		$errorMsg = $baseErrMsg;

		$baseSucMsg = ["Registros inseridos com sucesso.<br><br><br>
		<div class='table-responsive' style='justify-items: center'>
			<table class='table w-auto text-xsmall bold table-bordered table-striped table-condensed flip-content table-hover compact' style='width: fit-content;'>
				<thead>
					<tr>
						<th>Matrícula</th>
						<th>Nome</th>
						<th>Anterior</th>
						<th>Período</th>
						<th>Bruto</th>
						<th>Pago 50%</th>
						<th>Pago 100%</th>
						<th>Pago Banco</th>
						<th>Total Pago</th>
						<th>Descontado</th>
						<th>Final</th>
					</tr>
				</thead>
				<tbody>", 
				"", 
				"</tbody></table></div>"
		];
		$successMsg = $baseSucMsg;

		foreach($novosEndossos as $novoEndosso){
			if(isset($novoEndosso["error"])){
				$errorMsg .= $novoEndosso["errorMsg"]."<br>";
				continue;
			}
			$successMsg[1] .= 
				"<tr>
					<td>{$novoEndosso["endo_tx_matricula"]}</td>
					<td>{$novoEndosso["endo_tx_nome"]}</td>
					<td>{$novoEndosso["totalResumo"]["saldoAnterior"]}</td>
					<td>{$novoEndosso["totalResumo"]["diffSaldo"]}</td>
					<td>{$novoEndosso["totalResumo"]["saldoBruto"]}</td>
					<td>{$novoEndosso["totalResumo"]["he50APagar"]}</td>
					<td>{$novoEndosso["totalResumo"]["he100APagar"]}</td>
					<td>{$novoEndosso["totalResumo"]["pago_banco"]}</td>
					<td>".operarHorarios([$novoEndosso["totalResumo"]["he50APagar"], $novoEndosso["totalResumo"]["he100APagar"], $novoEndosso["totalResumo"]["pago_banco"]], "+")."</td>
					<td>".operarHorarios([$novoEndosso["totalResumo"]["desconto_manual"], $novoEndosso["totalResumo"]["desconto_faltas_nao_justificadas"]], "+")."</td>
					<td>{$novoEndosso["totalResumo"]["saldoFinal"]}</td>
				</tr>"
			;

			//* Salvando arquivo e cadastrando no banco de dados

				$filename = md5($novoEndosso["endo_nb_entidade"].$novoEndosso["endo_tx_mes"]);
				$novoEndosso["totalResumo"] = json_encode($novoEndosso["totalResumo"]);
				$novoEndosso["totalResumo"] = str_replace("<\/", "</", $novoEndosso["totalResumo"]);
				$path = $_SERVER["DOCUMENT_ROOT"].$CONTEX["path"]."/arquivos/endosso";
				if(!is_dir($path)){
					if (!mkdir($path, 0777, true)) {
						$errorMsg .= "Erro ao criar diretório: $path<br>";
						continue; // Pula para o próximo se não conseguir criar a pasta
					}
				}

				if(file_exists($path."/".$filename.".csv")){
					$version = 2;
					while(file_exists($path."/".$filename."_".strval($version).".csv")){
						$version++;
					}
					$filename = $filename."_".strval($version);
				}

				$novoEndosso["endo_tx_filename"] = $filename;
				$file = fopen($path."/".$filename.".csv", "w");

				if($file){
					fputcsv($file, array_keys($novoEndosso));
					fputcsv($file, array_values($novoEndosso));
					fclose($file);

					// Só insere no banco se o arquivo foi criado com sucesso
					unset($novoEndosso["endo_tx_pontos"]);
					unset($novoEndosso["totalResumo"]);
					unset($novoEndosso["endo_tx_nome"]);
					
					inserir("endosso", array_keys($novoEndosso), array_values($novoEndosso));
				}else{
					$errorMsg .= "Erro ao abrir o arquivo para escrita: $filename<br>";
				};
				
		}

		$statusMsg = ($successMsg != $baseSucMsg? implode("", $successMsg): "").($errorMsg != $baseErrMsg? $errorMsg: "");
		set_status($statusMsg);

		index();
		exit;
}

function excluirEndosso(){
    global $conn;
    $id = intval($_POST["id"] ?? 0);
    $just = trim(strval($_POST["justificativaExclusao"] ?? ""));
    if($id <= 0){
        set_status("ERRO: Endosso inválido.");
        index();
        exit;
    }
    if($just === ""){
        set_status("ERRO: Justificativa de exclusão é obrigatória.");
        index();
        exit;
    }
    /* Bases antigas podem ainda não ter as colunas; a migração de conecta.php
       já roda a cada acesso, mas garantir aqui evita exclusão silenciosa. */
    if(isset($conn) && $conn instanceof mysqli){
        bancoGarantirColuna($conn, "endosso", "endo_tx_dataExclusao", "DATETIME NULL");
        bancoGarantirColuna($conn, "endosso", "endo_tx_justificativaExclusao", "TEXT NULL");
        bancoGarantirColuna($conn, "endosso", "endo_nb_userExclusao", "INT NULL");
    }

    $userExclusao = intval($_SESSION["user_nb_id"] ?? 0);
    $dataExclusao = date("Y-m-d H:i:s");
    try{
        $stmt = mysqli_prepare(
            $conn,
            "UPDATE endosso
                SET endo_tx_status = 'inativo',
                    endo_tx_dataExclusao = ?,
                    endo_tx_justificativaExclusao = ?,
                    endo_nb_userExclusao = ?
              WHERE endo_nb_id = ?
                AND endo_tx_status = 'ativo'
              LIMIT 1"
        );
        mysqli_stmt_bind_param($stmt, "ssii", $dataExclusao, $just, $userExclusao, $id);
        mysqli_stmt_execute($stmt);
        $afetadas = mysqli_stmt_affected_rows($stmt);
        mysqli_stmt_close($stmt);
        if($afetadas > 0){
            set_status("Endosso excluído com sucesso.");
            index();
            exit;
        }
        set_status("ERRO: Endosso não encontrado ou já excluído.");
    }catch(Throwable $e){
        error_log("[endosso][exclusao] id={$id} erro=".$e->getMessage());
        set_status("ERRO: Não foi possível excluir o endosso.");
    }
    index();
    exit;
}

function modificarEndosso(){
    global $a_mod;
    $a_mod = carregar("endosso", $_POST["id"]);
    visualizarEndosso();
    exit;
}

function visualizarEndosso(){
    global $a_mod;
    cabecalho("Visualizar Endosso");
    $ent = mysqli_fetch_assoc(query(
        "SELECT enti_tx_matricula, enti_tx_nome FROM entidade WHERE enti_nb_id = ".$a_mod["endo_nb_entidade"]." LIMIT 1;"
    ));
    $c = [
        texto("Matrícula", $ent["enti_tx_matricula"]?? "", 2),
        texto("Funcionário", $ent["enti_tx_nome"]?? "", 4),
        texto("Período", vsprintf("%02d/%02d/%04d", array_reverse(explode("-", $a_mod["endo_tx_de"])))." a ".vsprintf("%02d/%02d/%04d", array_reverse(explode("-", $a_mod["endo_tx_ate"]))), 3),
        texto("Data de Endosso", date("d/m/Y H:i", strtotime($a_mod["endo_tx_dataCadastro"])), 3),
        texto("Status", ucfirst($a_mod["endo_tx_status"]), 2)
    ];
    $botao = [
        criarBotaoVoltar("cadastro_endosso.php")
    ];
    echo abre_form("Detalhes do Endosso");
    echo linha_form($c);
    echo fecha_form($botao);
    rodape();
}

/**
 * Legenda da tela: o que cada campo e cada flag do endosso faz.
 *
 * Fica recolhida por padrao para nao atrapalhar quem ja conhece a tela, e o
 * texto descreve o comportamento real do codigo, inclusive as duas regras
 * automaticas que nao aparecem em lugar nenhum da interface:
 * a ordem automatica de pagamento, que fica em contex20/calculo_endosso.php,
 * e os parametros que mandam nela: o regime de banco de horas e o
 * pagarHEExComPerNeg, que sao do cadastro de parametros e nao desta tela.
 */
function legendaEndosso(): string{
	$itens = [
		["Empresa", "Empresa dos funcionarios que entram no fechamento. Aparece como campo para quem tem nivel <b>Administrador</b> (de qualquer tipo) <u>ou</u> permissao no menu <i>Cadastro de Empresa</i>; para os demais vem fixa e oculta, do usuario logado. Atencao: quem e Administrador <u>sem</u> essa permissao de menu ve o campo, mas a lista de funcionarios continua restrita a propria empresa, entao escolher outra nao traz ninguem."],
		["Setor / Subsetor / Cargo", "Restringem a lista de funcionarios. O Subsetor so habilita depois que um Setor e escolhido, e <u>nao aparece</u> quando a empresa nao tem nenhum subsetor cadastrado."],
		["Funcionario", "Deixe <b>vazio</b> para endossar todos os que passaram pelos filtros acima. Preencha para endossar um so. Os dois links de \"inserir saldo\" exigem um funcionario escolhido."],
		["De / Ate", "Periodo que esta sendo fechado. Obrigatorio e no maximo <b>um mes</b>. Nao pode <u>incluir o dia de hoje nem data futura</u>: a tela recusa o fechamento, porque o dia corrente ainda pode receber batida."],
		["Status", "Filtra a <b>lista de endossos ja gravados</b> (a tabela abaixo) entre ativos e excluidos. Nao tem efeito nenhum sobre o endosso novo."],
		["Pagar Horas Extras", "<b>Nao</b> (padrao) deixa valer a <b>ordem automatica</b>: periodo negativo nao paga nada; periodo positivo paga a HE 100% ate o limite do saldo do periodo, e a HE 50% so quando o parametro <u>nao</u> usa regime de banco de horas. <b>Sim</b> libera o campo ao lado para definir <u>quanto</u> pagar de <b>HE 50% + banco</b>. A <b>HE 100% nao entra nesse valor</b>: ela e paga sempre pela ordem automatica, antes e por fora do pedido. Com pedido, a HE 50% do periodo e consumida primeiro e a diferenca sai do banco, limitada ao saldo positivo. Isso vale <u>so</u> com pedido na tela: na ordem automatica, com banco de horas, a HE 50% continua indo para o banco."],
		["Máx. de HE Semanal a pagar", "Quanto pagar de <b>HE 50% + banco</b> (hh:mm). A <b>H.E. 100% fica fora deste campo</b>: ela e paga automaticamente, mesmo que o campo fique em 00:00. O periodo disponivel para a HE 50% e o saldo do periodo menos a HE 100%; as faltas nao justificadas sao abatidas das horas 50% a receber conforme a regra configurada no parametro; o banco completa a diferenca, limitado ao saldo positivo. <b>Em branco</b> o sistema usa a ordem automatica; <b>00:00 digitado nao e o mesmo que em branco</b>: e um pedido de zero de HE 50% + banco (a HE 100% continua sendo paga). Há dois atalhos: <b>Inserir somente o saldo do período</b> preenche apenas a HE 50% disponível no período, sem banco; <b>Inserir todo o saldo possível</b> preenche banco + período - HE 100%. Ex.: periodo 26:15 com HE 100% 21:07 e banco 143:14 -> todo o saldo = 148:22; somente o período = 05:08. Pedindo 60:00, paga 05:08 do periodo e 54:52 do banco, e a HE 100% de 21:07 e paga a parte (total 81:07, final 88:22). Com o parametro <i>Pagar H.E. Ex. mesmo com Periodo Neg.</i> = Sim, a HE 100% continua pagavel mesmo sem saldo positivo, e as horas pagas entram no banco como negativo. A tela avisa quanto saiu do banco."],
		["Descontar atrasos?", "<b>Sim</b> libera \"Horas a descontar\". E <b>cobranca do funcionario</b>: entra no resumo como desconto e reduz o saldo final."],
		["Horas a descontar", "Quanto descontar (hh:mm). O sinal e ignorado, o valor sempre subtrai. O link soma o periodo dia a dia e, se fechar negativo, preenche com esse valor."],
		["Zerar saldos negativos?", "<b>Sim</b>: quem terminar com o <b>saldo final</b> (acumulado) negativo sai com 00:00 e comeca o proximo periodo do zero. A empresa absorve, <u>nao</u> e desconto e nao vai para a folha. Zera so o saldo final, nao o saldo do periodo. O valor absorvido fica gravado no endosso em <code>saldo_perdoado</code>, para conferencia depois. Vale para todos os funcionarios da gravacao e volta para <b>Nao</b> a cada vez que a tela abre."],
		["Limite do banco de horas", "Vem do <b>parâmetro</b>, no campo <i>Quantidade de Horas Limite</i> que abre junto com o regime de banco de horas. Quando o saldo final passa desse limite, para qualquer um dos lados, a tela avisa e o endosso guarda o registro em <code>excedeu_limite_banco</code>. O sistema <u>não corta</u> hora nenhuma por conta própria: compensar, pagar ou perdoar é decisão de quem fecha."],
		["Regime de banco de horas", "Nao e desta tela, e do <b>parametro</b> do funcionario. <b>Com</b> regime: sem pedido, a HE 50% vai para o banco em vez de ser paga; com pedido, a HE 50% do periodo e paga e a diferenca sai do banco. O saldo atravessa o fechamento, podendo ficar negativo. <b>Sem</b> regime: a HE 50% e paga com o que sobrar do saldo e o saldo final fecha em 00:00 - nada passa para o periodo seguinte."],
		["Cadastrar Endosso", "Grava o fechamento. O <b>saldo final</b> gravado aqui e o <b>saldo anterior</b> do proximo endosso do funcionario: e por isso que o que acontece nesta tela atravessa os meses seguintes."],
	];

	$linhas = "";
	foreach($itens as $item){
		$linhas .=
			"<tr>"
				."<td style='width:210px; vertical-align:top; font-weight:bold; padding:6px 10px 6px 0; border-top:1px solid #e5e5e5;'>".$item[0]."</td>"
				."<td style='vertical-align:top; padding:6px 0; border-top:1px solid #e5e5e5;'>".$item[1]."</td>"
			."</tr>"
		;
	}

	return
		"<div class='col-md-12' style='margin-bottom:10px;'>
			<div class='alert alert-info' style='margin-bottom:0; padding:8px 12px;'>
				<a role='button' data-toggle='collapse' href='#legendaEndosso' aria-expanded='false' style='cursor:pointer; font-weight:bold; text-decoration:none;'>
					<i class='fa fa-question-circle'></i> Como funciona esta tela &mdash; o que cada campo e cada flag faz
					<small style='font-weight:normal;'>(clique para abrir)</small>
				</a>
				<div class='collapse' id='legendaEndosso' style='margin-top:10px;'>
					<table style='width:100%; font-size:12px; line-height:1.5;'>".$linhas."</table>
				</div>
			</div>
		</div>"
	;
}

function index(){
		
		
		global $CONTEX;

		cabecalho("Cadastro de Endosso");

		echo legendaEndosso();

		$condicoes_motorista = "AND enti_tx_status = 'ativo' AND enti_tx_ocupacao IN ('Motorista', 'Ajudante', 'Funcionário')
			AND EXISTS (
				SELECT 1
				FROM user u
				JOIN usuario_perfil up ON u.user_nb_id = up.user_nb_id AND up.ativo = 1
				JOIN perfil_menu_item p ON up.perfil_nb_id = p.perfil_nb_id AND p.perm_ver = 1
				JOIN menu_item m ON p.menu_nb_id = m.menu_nb_id AND m.menu_tx_ativo = 1 AND m.menu_tx_path = '/batida_ponto.php'
				WHERE u.user_nb_entidade = entidade.enti_nb_id AND u.user_tx_status = 'ativo'
			)";
		if($_SESSION["user_tx_nivel"] != "Super Administrador" && !temPermissaoMenu('/cadastro_empresa.php')){
			$condicoes_motorista .= " AND enti_nb_empresa = ".$_SESSION["user_nb_empresa"];
		}

		$_POST["empresa"] = $_POST["empresa"]?? $_SESSION["user_nb_empresa"];
		if(!empty($_POST["empresa"])){
			$condicoes_motorista .= " AND enti_nb_empresa = ".$_POST["empresa"];
		}

		$condSubSetor = " ORDER BY sbgr_tx_nome ASC";
		if (!empty($_POST["busca_setor"])) {
			$condSubSetor = " AND sbgr_nb_idgrup = ".intval($_POST["busca_setor"])." ORDER BY sbgr_tx_nome ASC";
		}
		$subsetorExtra = empty($_POST["busca_setor"]) ? "disabled" : "";

		$hasSubsetor = 0;
		if (!empty($_POST["busca_setor"])) {
			$row = mysqli_fetch_assoc(query(
				"SELECT COUNT(*) AS c FROM sbgrupos_documentos WHERE sbgr_tx_status = 'ativo' AND sbgr_nb_idgrup = ".intval($_POST["busca_setor"])." LIMIT 1;"
			));
			$hasSubsetor = (int)($row["c"]??0);
		}

		if (!empty($_POST["busca_setor"])) {
			$condicoes_motorista .= " AND enti_setor_id = ".intval($_POST["busca_setor"]);
		}
		if (!empty($_POST["busca_subsetor"])) {
			$condicoes_motorista .= " AND enti_subSetor_id = ".intval($_POST["busca_subsetor"]);
		}
		if (!empty($_POST["busca_operacao"])) {
			$condicoes_motorista .= " AND enti_tx_tipoOperacao = ".intval($_POST["busca_operacao"]);
		}

		$camposHE = 
			"<div class='col-sm-3 margin-bottom-5' style='min-width:200px; width:100%;'>
				<label>"."Pagar Horas Extras"."</label><br>
				<label class='radio-inline'>
					<input type='radio' id='extraSim' name='pagar_horas' value='sim' ".(!empty($_POST["pagar_horas"]) && $_POST["pagar_horas"] == "sim"? "checked": "")."> Sim
				</label>
				<label class='radio-inline'>
          			<input type='radio' id='extraNao' name='pagar_horas' value='nao'".((empty($_POST["pagar_horas"]) || $_POST["pagar_horas"] == "nao")? "checked": "")."> Não
				</label>
				<small class='text-muted' style='display:block; margin-top:4px; line-height:1.4; white-space:normal;'>
					<b>Sim</b>: libera o campo ao lado para pagar <b>HE 50% + banco</b>. A <b>HE 100% é paga sempre
					à parte</b> e não entra no valor digitado. A HE 50% do período é consumida primeiro e a
					diferença sai do banco, limitada ao saldo positivo.<br>
					<b>Não</b>: não paga por escolha sua, <u>mas</u> a ordem automática continua valendo: período positivo
					paga a HE 100% até o limite do saldo do período e, se o parâmetro <u>não</u> usa banco de horas,
					paga também a HE 50% com o que sobrar.
				</small>
			</div>
		
			<div id='max50APagar' class='col-sm-3 margin-bottom-20' style='display: ".(!empty($_POST["pagar_horas"]) && $_POST["pagar_horas"] == "sim"? "block": "none").";'>
				<div>
					<label>Máx. de HE Semanal a pagar</label>
					<input class='form-control input-sm campo-fit-content' name='extraPago' autocomplete='off' value = '".(!empty($_POST["extraPago"])? $_POST["extraPago"]:"")."'>
				</div>
				<div style='margin-left: 5px;width: max-content; font-size: 12px;'>
					<a onclick='pegarSaldoPeriodo()'>Inserir somente o saldo do período.</a><br>
					<a onclick='pegarSaldoTotal()'>Inserir todo o saldo possível (período + banco).</a>
				</div>
				<small class='text-muted' style='display:block; margin-top:4px; line-height:1.4; white-space:normal;'>
					Valor de <b>HE 50% + banco</b>, no formato <b>hh:mm</b>. A <b>HE 100% não entra aqui</b>: ela é paga
					automaticamente. <b>Em branco</b>, o sistema usa a ordem automática; <b>00:00</b> zera só a HE 50% + banco,
					mas a HE 100% continua sendo paga.<br>
					<b>Inserir somente o saldo do período</b> preenche apenas a HE 50% disponível no período, sem usar o banco.
					<b>Inserir todo o saldo possível</b> preenche banco + período − HE 100% (limitado ao saldo positivo do banco).
					Os dois precisam de <b>funcionário e datas</b> preenchidos.
				</small>
			</div>"
		;

		$_POST["horas_a_descontar"] = (!empty($_POST["horas_a_descontar"])? ($_POST["horas_a_descontar"][0] == "-"? substr($_POST["horas_a_descontar"], 1): $_POST["horas_a_descontar"]):"");
		$camposDesconto = 
			"<div class='col-sm-3 margin-bottom-5' style='min-width:200px;width:100%;display: flex;'>
				<div>
					<label>"."Descontar atrasos?"."</label><br>
					<label class='radio-inline'>
						<input type='radio' id='descSim' name='descontar_horas' value='sim' ".(!empty($_POST["descontar_horas"]) && $_POST["descontar_horas"] == "sim"? "checked": "")."> Sim
					</label>
					<label class='radio-inline'>
						<input type='radio' id='descNao' name='descontar_horas' value='nao'".((empty($_POST["descontar_horas"]) || $_POST["descontar_horas"] == "nao")? "checked": "")."> Não
					</label>
					<small class='text-muted' style='display:block; margin-top:4px; line-height:1.4; white-space:normal;'>
						<b>Sim</b>: libera o campo &quot;Horas a descontar&quot; ao lado. É <b>cobrança do funcionário</b>: entra no resumo como
						desconto e reduz o saldo final.
					</small>
				</div>
				<div>
					<label>"."Zerar saldos negativos?"."</label><br>
					<label class='radio-inline'>
						<input type='radio' name='zerarSaldoNegativo' value='sim' ".(!empty($_POST["zerarSaldoNegativo"]) && $_POST["zerarSaldoNegativo"] == "sim"? "checked": "")."> Sim
					</label>
					<label class='radio-inline'>
						<input type='radio' name='zerarSaldoNegativo' value='nao'".((empty($_POST["zerarSaldoNegativo"]) || $_POST["zerarSaldoNegativo"] == "nao")? "checked": "")."> Não
					</label>
					<small class='text-muted' style='display:block; margin-top:4px; line-height:1.4; white-space:normal;'>
						<b>Sim</b>: quem terminar com o <b>saldo final</b> (acumulado) negativo sai com 00:00 e começa o próximo período do
						zero. A empresa absorve: <u>não</u> é desconto, não vai para a folha.<br>
						Zera só o saldo final, não o saldo do período. Se o acumulado já estiver positivo, não faz nada.<br>
						Vale para <b>todos</b> os funcionários desta gravação, e volta para &quot;Não&quot; a cada vez que a tela abre.
					</small>
				</div>
			</div>
			<div id='descEmFolha' class='col-sm-3 margin-bottom-20' style='display: ".(!empty($_POST["descontar_horas"]) && $_POST["descontar_horas"] == "sim"? "block": "none").";'>
				<div>
					<label>Horas a descontar</label>
					<input class='form-control input-sm campo-fit-content' name='horas_a_descontar' autocomplete='off' value = '{$_POST["horas_a_descontar"]}'>
				</div>
				<div style='margin-left: 5px;width: max-content; font-size: 12px;'><a onclick='pegarSaldoPeriodoNegativo()'>Inserir todo o saldo negativo do período.</a></div>
				<small class='text-muted' style='display:block; margin-top:4px; line-height:1.4; white-space:normal;'>
					Quanto descontar, no formato <b>hh:mm</b>. O sinal é ignorado: o valor sempre subtrai.<br>
					O link soma o período dia a dia e, se fechar negativo, preenche com esse valor. Ele precisa de
					<b>funcionário e datas</b> preenchidos, e avisa se já houver desconto por faltas não justificadas.
				</small>
			</div>"
		;

		$fields = [];
		$fields[] = combo_bd("!Setor", "busca_setor", (!empty($_POST["busca_setor"]) ? $_POST["busca_setor"] : ""), 2, "grupos_documentos", "onchange='this.form.submit()'");
		if ($hasSubsetor > 0) {
			$fields[] = combo_bd("!Subsetor", "busca_subsetor", (!empty($_POST["busca_subsetor"]) ? $_POST["busca_subsetor"] : ""), 2, "sbgrupos_documentos", $subsetorExtra." onchange='this.form.submit()'", (!empty($_POST["busca_setor"]) ? " AND sbgr_nb_idgrup = ".intval($_POST["busca_setor"])." ORDER BY sbgr_tx_nome ASC" : " AND 1 = 0 ORDER BY sbgr_tx_nome ASC"));
		}
		$fields[] = combo_bd("!Cargo", "busca_operacao", (!empty($_POST["busca_operacao"]) ? $_POST["busca_operacao"] : ""), 2, "operacao", "onchange='this.form.submit()'");
		$fields[] = combo_net("Funcionário", "busca_motorista", $_POST["busca_motorista"]?? "", 4, "entidade", "", $condicoes_motorista, "enti_tx_matricula");
		$fields[] = campo_data("De*", "data_de", ($_POST["data_de"]?? ""), 2);
		$fields[] = campo_data("Ate*", "data_ate", ($_POST["data_ate"]?? ""), 2);
		 $fields[] = combo("Status", "busca_status", ($_POST["busca_status"] ?? "ativo"), 2, ["" => "Todos", "ativo" => "Ativo", "inativo" => "Inativo"], "onchange='this.form.submit()'");
        $fields[] = $camposHE;
        $fields[] = $camposDesconto;
       
		if(is_int(strpos($_SESSION["user_tx_nivel"], "Administrador")) || temPermissaoMenu('/cadastro_empresa.php')){
			array_unshift($fields, combo_net("Empresa*","empresa", !empty($_POST["empresa"])? $_POST["empresa"]: $_SESSION["user_nb_empresa"],4,"empresa", "onchange='selecionaMotorista(this.value)'"));
		}else{
			array_unshift($fields, campo_hidden("empresa", $_SESSION["user_nb_empresa"]));
		}
		$buttons = [
			botao("Cadastrar Endosso", "cadastrar", "", "", "", "", "btn btn-success")
		];

		echo abre_form();
		echo linha_form($fields);
		echo fecha_form($buttons);

        $gridFields = [
            "CÓDIGO" => "endosso.endo_nb_id AS id",
            "MATRÍCULA" => "entidade.enti_tx_matricula AS matricula",
            "NOME" => "entidade.enti_tx_nome AS nome",
            "PERÍODO" => "CONCAT(DATE_FORMAT(endo_tx_de, '%d/%m/%Y'), ' a ', DATE_FORMAT(endo_tx_ate, '%d/%m/%Y')) AS periodo",
            "DATA DE ENDOSSO" => "DATE_FORMAT(endo_tx_dataCadastro, '%d/%m/%Y %H:%i') AS data_endosso",
            "STATUS" => "endo_tx_status AS status"
        ];
        if (!empty($_POST["busca_status"]) && $_POST["busca_status"] === "inativo") {
            $gridFields["JUSTIFICATIVA EXCLUSÃO"] = "endosso.endo_tx_justificativaExclusao AS justificativa_exclusao";
            $gridFields["EXCLUÍDO POR"] = "COALESCE((SELECT user_tx_nome FROM user WHERE user_nb_id = endosso.endo_nb_userExclusao LIMIT 1), '') AS user_exclusao";
            $gridFields["DATA EXCLUSÃO"] = "IF(endo_tx_dataExclusao IS NULL,'', DATE_FORMAT(endo_tx_dataExclusao, '%d/%m/%Y %H:%i')) AS data_exclusao";
        }
		$camposBusca = [
			"empresa" => "entidade.enti_nb_empresa",
			"busca_motorista" => "entidade.enti_nb_id",
			"busca_setor" => "entidade.enti_setor_id",
			"busca_subsetor" => "entidade.enti_subSetor_id",
			"busca_operacao" => "entidade.enti_tx_tipoOperacao",
			"busca_status" => "endosso.endo_tx_status"
		];
        $queryBase = (
            "SELECT ".implode(", ", array_values($gridFields)).
            " FROM endosso JOIN entidade ON endosso.endo_nb_entidade = entidade.enti_nb_id"
        );

        $actions = criarIconesGrid(
            ["glyphicon glyphicon-search search-button", "glyphicon glyphicon-remove search-remove"],
            ["cadastro_endosso.php", "cadastro_endosso.php"],
            ["modificarEndosso()", "excluirEndosso()"]
        );
        // Substitui o handler de exclusão por SweetAlert com justificativa obrigatória
        $actions["functions"][1] =
            "$(document).off('click.endossoExclusao', '.search-remove');\n"
            . "$(document).on('click.endossoExclusao', '.search-remove', async function(event){\n"
            . "  event.preventDefault();\n"
            . "  const row = $(this).closest('tr');\n"
            . "  const id = (row.attr('data-row-id') || row.children().first().text() || '').trim();\n"
            . "  if(!id){ return; }\n"
            . "  const { value: justificativa } = await Swal.fire({\n"
            . "    icon: 'warning',\n"
            . "    title: 'Excluir endosso',\n"
            . "    html: '<p>Ao excluir o endosso, a recuperação do arquivo torna-se irreversível.<br>Será obrigatório realizar um novo cadastro do endosso.</p>' +\n"
            . "          '<label style=\"display:block;text-align:left;margin-top:10px;\">Justificativa</label>' +\n"
            . "          '<textarea id=\"swal-justificativa\" class=\"swal2-textarea\" placeholder=\"Descreva o motivo\"></textarea>',\n"
            . "    showCancelButton: true,\n"
            . "    confirmButtonText: 'Excluir',\n"
            . "    cancelButtonText: 'Cancelar',\n"
            . "    focusConfirm: false,\n"
            . "    preConfirm: () => {\n"
            . "      const campo = document.getElementById('swal-justificativa');\n"
            . "      const v = campo ? campo.value.trim() : '';\n"
            . "      if(!v){ Swal.showValidationMessage('Informe a justificativa'); return false; }\n"
            . "      return v;\n"
            . "    }\n"
            . "  });\n"
            . "  if(!justificativa){ return; }\n"
            . "  const form = document.createElement('form');\n"
            . "  form.setAttribute('method', 'post');\n"
            . "  form.setAttribute('action', window.location.pathname);\n"
            . "  const add = (name, value) => {\n"
            . "    const input = document.createElement('input');\n"
            . "    input.type = 'hidden'; input.name = name; input.value = value;\n"
            . "    form.appendChild(input);\n"
            . "  };\n"
            . "  add('id', id);\n"
            . "  add('acao', 'excluirEndosso()');\n"
            . "  add('justificativaExclusao', justificativa);\n"
            . "  const baseForm = document.querySelector('form[name=\"contex_form\"]');\n"
            . "  if(baseForm){\n"
            . "    const fd = new FormData(baseForm);\n"
            . "    fd.forEach((value, key) => {\n"
            . "      if(key === 'acao' || key === 'id' || key === 'justificativaExclusao'){ return; }\n"
            . "      if(typeof value !== 'string' || value === ''){ return; }\n"
            . "      add(key, value);\n"
            . "    });\n"
            . "  }\n"
            . "  document.body.appendChild(form);\n"
            . "  form.submit();\n"
            . "});\n"
            . "esconderInativar('glyphicon glyphicon-remove search-remove', 5);";
        $gridFields["actions"] = $actions["tags"];
        $jsFunctions = "const funcoesInternas = function(){".implode(" ", $actions["functions"])."}";
        echo gridDinamico("tabelaEndossos", $gridFields, $camposBusca, $queryBase, $jsFunctions);

		// Toggle Subsetor: só manipula se o campo existir
		echo "<script>
			$(document).ready(function(){
				function toggleSubsetor(){
					var elSub = $('#busca_subsetor');
					if(elSub.length === 0){ return; }
					var setor = $('select[name=\"busca_setor\"]').val();
					var elWrap = elSub.closest('.campo-fit-content');
					if(setor){
						elWrap.show();
						elSub.prop('disabled', false);
					}else{
						elWrap.hide();
						elSub.prop('disabled', true).val('');
					}
				}
				toggleSubsetor();
				$('select[name=\"busca_setor\"]').on('change', toggleSubsetor);
			});
		</script>";
		
        rodape();

		echo 
			"<script>"
				."appPath = '".($_ENV["APP_PATH"]?? "")."';"
				."contexPath = '".($CONTEX["path"]?? "")."';\n"
		;
		include "js/cadastro_endosso.js";
		echo "</script>";
	}
