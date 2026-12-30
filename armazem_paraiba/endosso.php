<?php
	/* Modo debug
		ini_set("display_errors", 1);
		error_reporting(E_ALL);
	//*/

	require_once __DIR__."/funcoes_ponto.php"; // conecta.php importado dentro de funcoes_ponto
	
	function endosso_mes_sql(string $buscaData): string{
		$ym = preg_replace('/[^0-9\\-]/', '', $buscaData);
		if(!preg_match('/^\\d{4}-\\d{2}$/', $ym)){
			$ym = date("Y-m");
		}
		return $ym."-01";
	}
	
	function endosso_has_empresa_col(): bool{
		$r = query("SHOW COLUMNS FROM endosso LIKE 'endo_nb_empresa';");
		return (!is_string($r) && $r && mysqli_num_rows($r) > 0);
	}
	
	function ensureEndossoEmpresaColumn(): void{
		$r = query("SHOW COLUMNS FROM endosso LIKE 'endo_nb_empresa';");
		if(!is_string($r) && $r && mysqli_num_rows($r) == 0){
			@query("ALTER TABLE endosso ADD COLUMN endo_nb_empresa INT NULL AFTER endo_nb_entidade;");
		}
	}
	ensureEndossoEmpresaColumn();
	
	function endosso_empresa_cond(int $empresaId, string $alias = "endosso"): string{
		$empresaId = intval($empresaId);
		if(!endosso_has_empresa_col()){
			return "";
		}
		return " AND ({$alias}.endo_nb_empresa = {$empresaId} OR {$alias}.endo_nb_empresa IS NULL)";
	}
	
	function endosso_ids_mes(int $empresaId, string $buscaData): array{
		$empresaId = intval($empresaId);
		$mesSql = endosso_mes_sql($buscaData);
		$condEmpresa = endosso_empresa_cond($empresaId, "endosso");
		
		$ids = [];
		$res = query(
			"SELECT DISTINCT endo_nb_entidade FROM endosso
				WHERE endo_tx_status = 'ativo'
					AND (endo_nb_consolidadoEm IS NULL OR endo_nb_consolidadoEm = 0)
					AND endo_tx_mes = '{$mesSql}'"
				.$condEmpresa
		);
		if(!is_string($res) && $res){
			$rows = mysqli_fetch_all($res, MYSQLI_ASSOC);
			foreach($rows as $r){
				$ids[] = intval($r["endo_nb_entidade"] ?? 0);
			}
		}
		
		global $CONTEX;
		$dir = $_SERVER["DOCUMENT_ROOT"].($CONTEX["path"] ?? "")."/arquivos/endosso";
		if(is_dir($dir)){
			$files = glob($dir."/*.csv") ?: [];
			foreach($files as $file){
				$fh = @fopen($file, "r");
				if(!$fh){
					continue;
				}
				$header = fgetcsv($fh);
				$row = fgetcsv($fh);
				fclose($fh);
				if(empty($header) || empty($row)){
					continue;
				}
				$data = @array_combine($header, $row);
				if(!is_array($data)){
					continue;
				}
				if(strval($data["endo_tx_mes"] ?? "") !== $mesSql){
					continue;
				}
				$emp = ($data["endo_nb_empresa"] ?? null);
				$emp = ($emp === null || $emp === "") ? null : intval($emp);
				if($emp !== null && $emp !== 0 && $emp !== $empresaId){
					continue;
				}
				$ids[] = intval($data["endo_nb_entidade"] ?? 0);
			}
		}
		
		return array_values(array_unique(array_filter($ids, function($v){ return $v > 0; })));
	}

	function endosso_fim_competencia(int $empresaId, string $buscaData): string{
		$mesRef = substr(endosso_mes_sql($buscaData), 0, 7);
		$fechamento = periodoFechamentoEmpresaCompetencia($empresaId, $mesRef);
		$fim = substr(strval($fechamento["fim"] ?? ""), 0, 10);
		if(!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fim)){
			$periodo = periodoEndossoPeriodoRelatorio($empresaId, $mesRef);
			$fim = substr(strval($periodo["fim"] ?? ""), 0, 10);
		}
		if(!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fim)){
			$fim = date("Y-m-t", strtotime($mesRef."-01"));
		}
		return $fim;
	}

	function endosso_cond_admissao(int $empresaId, string $buscaData, string $alias = "entidade"): string{
		$alias = preg_replace('/[^A-Za-z0-9_]/', '', $alias);
		$fim = endosso_fim_competencia($empresaId, $buscaData);
		// Só lista o funcionário a partir da admissão: quem foi admitido depois
		// do fim da competência consultada não aparece nas listas.
		return " AND ({$alias}.enti_tx_admissao IS NULL OR {$alias}.enti_tx_admissao <= '{$fim}')";
	}

	function imprimir_relatorio(){
		if (empty($_POST["busca_data"]) || empty($_POST["busca_empresa"])){
			$_POST["errorFields"][] = "busca_data";
			$_POST["errorFields"][] = "busca_empresa";
			set_status("ERRO: Insira data e empresa para gerar relatório.");
			index();
			exit;
		}

		//Montando variáveis que serão utilizadas em relatorio_espelho.php{
			global $CONTEX;

			$aEmpresa = mysqli_fetch_array(query(
				"SELECT empresa.*, cidade.cida_tx_nome, cidade.cida_tx_uf FROM empresa JOIN cidade ON empresa.empr_nb_cidade = cidade.cida_nb_id
					WHERE empr_nb_id = {$_POST["busca_empresa"]};"
			), MYSQLI_BOTH);
			$enderecoEmpresa = implode(", ", array_filter([
				$aEmpresa["empr_tx_endereco"], 
				$aEmpresa["empr_tx_numero"], 
				$aEmpresa["empr_tx_bairro"], 
				$aEmpresa["empr_tx_complemento"], 
				$aEmpresa["empr_tx_referencia"]
			]));
		//}


		$condCargoSetor = "";
		if (!empty($_POST["busca_operacao"])) {
			$condCargoSetor .= " AND enti_tx_tipoOperacao = ".intval($_POST["busca_operacao"]);
		}
		if (!empty($_POST["busca_setor"])) {
			$condCargoSetor .= " AND enti_setor_id = ".intval($_POST["busca_setor"]);
		}
		if (!empty($_POST["busca_subsetor"])) {
			$condCargoSetor .= " AND enti_subSetor_id = ".intval($_POST["busca_subsetor"]);
		}

		$empresaId = intval($_POST["busca_empresa"]);
		$mesSql = endosso_mes_sql(strval($_POST["busca_data"]));
		$condEmpresa = endosso_empresa_cond($empresaId, "endosso");
		$condMotorista = (!empty($_POST["busca_motorista"])) ? " AND entidade.enti_nb_id = ".intval($_POST["busca_motorista"]) : "";
		$condAdmissao = endosso_cond_admissao($empresaId, strval($_POST["busca_data"]), "entidade");
		
		$motoristas = mysqli_fetch_all(query(
			"SELECT DISTINCT entidade.enti_nb_id, entidade.*, parametro.*
			 FROM entidade
			 JOIN endosso ON entidade.enti_nb_id = endosso.endo_nb_entidade
			 LEFT JOIN parametro ON entidade.enti_nb_parametro = parametro.para_nb_id
			 WHERE entidade.enti_tx_status = 'ativo'
			   AND endosso.endo_tx_status = 'ativo'
			   AND endosso.endo_tx_mes = '{$mesSql}'"
			   .$condEmpresa
			   .$condAdmissao
			   .$condMotorista
			   ." AND entidade.enti_tx_ocupacao IN ('Motorista', 'Ajudante','Funcionário')
			   {$condCargoSetor}
			 ORDER BY entidade.enti_tx_nome;"
		), MYSQLI_ASSOC);

		$date = new DateTime($_POST["busca_data"]);

		for($f = 0; $f < count($motoristas); $f++){
			$qtdDiasEndossados = 0;
			$rows = [];

			//Pegando e formatando registros dos dias{
				$endossoCompleto = montarEndossoMes($date, $motoristas[$f]);
				$ehPrevia = !empty($endossoCompleto["_eh_previa"]) || (($endossoCompleto["endo_tx_tipo"] ?? "") === "parcial");
				$totalResumo = $endossoCompleto["totalResumo"];

				if(empty($totalResumo["HESemanalAPagar"])){
					$totalResumo["HESemanalAPagar"] = $totalResumo["he50APagar"];
				}
				if(empty($totalResumo["HEExAPagar"])){
					$totalResumo["HEExAPagar"] = $totalResumo["he100APagar"];
				}

				for ($f2 = 0; $f2 < count($endossoCompleto["endo_tx_pontos"]); $f2++) {
					$qtdDiasEndossados++;
					$aDetalhado = $endossoCompleto["endo_tx_pontos"][$f2];

					// Tolerância do SALDO DIÁRIO(**) (mesma regra do espelho)
					$aDetalhado = aplicarToleranciaSaldoDiario($motoristas[$f], $aDetalhado);

					array_shift($aDetalhado);
					array_splice($aDetalhado, 10, 1); //Retira a coluna de "Jornada" que está entre "Repouso" e "Jornada Prevista"
					// Remove colunas de escala que não têm cabeçalho na tabela de endosso
					unset($aDetalhado["inicioEscala"]);
					unset($aDetalhado["fimEscala"]);
					$rows[] = $aDetalhado;
				}
			//}

			//Inserir coluna de motivos{
				$legendas = [
					"" => "",
					"I" => "(I - Incluída Manualmente)",
					"P" => "(P - Pré-Assinalada)",
					"T" => "(T - Outras fontes de marcação)",
					"DSR" => "(DSR - Descanso Semanal Remunerado e Abono)"
				];
				for($f2 = 0; $f2 < count($rows); $f2++){
					$data = implode("-", array_reverse(explode("/", $rows[$f2]["data"])));

					
					$bdMotivos = mysqli_fetch_all(
						query(
							"SELECT moti_tx_legenda, moti_tx_nome FROM ponto
								JOIN entidade ON pont_tx_matricula = enti_tx_matricula
								JOIN motivo ON pont_nb_motivo = moti_nb_id
								WHERE pont_tx_status = 'ativo'
									AND enti_nb_id = '{$endossoCompleto["endo_nb_entidade"]}' 
									AND pont_tx_data LIKE '{$data}%'
									AND pont_tx_tipo IN (1,2,3,4);"
						), 
						MYSQLI_ASSOC
					);

					$bdAbonos = mysqli_fetch_all(query(
						"SELECT motivo.moti_tx_nome FROM abono
							JOIN entidade ON abon_tx_matricula = enti_tx_matricula
							JOIN motivo ON abon_nb_motivo = moti_nb_id
							WHERE abon_tx_status = 'ativo' 
								AND enti_nb_id = '{$endossoCompleto["endo_nb_entidade"]}' 
								AND abon_tx_data LIKE '{$data}%' 
							LIMIT 1;"
						),MYSQLI_ASSOC
					);

					$motivos = "";
					if(!empty($bdAbonos[0]["moti_tx_nome"])){
						$motivos .= $bdAbonos[0]["moti_tx_nome"]."<br>";
					}

					for($f3 = 0; $f3 < count($bdMotivos); $f3++){
						$motivo = isset($legendas[$bdMotivos[$f3]["moti_tx_legenda"]])? $bdMotivos[$f3]["moti_tx_nome"]: "";
						if(!empty($motivo) && is_bool(strpos($motivos, $motivo))){
							$motivos .= $motivo."<br>";
						}
					}

					array_splice($rows[$f2], 18, 0, $motivos); // inserir a coluna de motivo, no momento da implementação, estava na coluna 19
				}
			//}
			
			$botoes = ["<button id='btnCsv' onclick='downloadCSV(\"".$motoristas[$f]["enti_nb_id"]."\", \"".$motoristas[$f]["enti_tx_nome"]."\")'><img width='20' height='20' src='https://img.icons8.com/glyph-neue/64/FFFFFF/csv.png' alt='csv'/> Baixar CSV</button>"];
			if($f == count($motoristas)-1){
				$botoes[] = "<br><br><br><button id='btnImprimir' class='btn default' type='button' onclick='imprimir()'><img width='20' height='20' src='https://img.icons8.com/android/24/FFFFFF/print.png' alt='print'/> Imprimir</button>";
			}

			$motorista = $motoristas[$f];

			$colspanTitulos = [2,4,2,2,4,2]; //Utilizado em relatorio_espelho.php
			$cabecalho = [
				"data" => "DATA",
				"diaSemana" => "DIA",
				"inicioJornada" => "INÍCIO",
				"inicioRefeicao" => "INÍCIO REF.",
				"fimRefeicao" => "FIM REF.",
				"fimJornada" => "FIM",
				"diffRefeicao" => "REFEIÇÃO",
				//"diffEspera" =>  "ESPERA",
				"diffDescanso" => "DESCANSO",
				//"diffRepouso" =>  "REPOUSO",
				"jornadaPrevista" => "PREVISTA",
				"diffJornadaEfetiva" => "EFETIVA",
				//"maximoDirecaoContinua" =>  "MDC",
				"intersticio" => "INTERSTÍCIO",
				"he50" => "HE {$motorista["enti_tx_percHESemanal"]}%",
				"he100" => "HE&nbsp;{$motorista["enti_tx_percHEEx"]}%",
				"adicionalNoturno" => "ADICIONAL NOT.",
				//"esperaIndenizada" =>  "ESPERA IND.",
				"0" => "MOTIVO",
				"diffSaldo" => "SALDO",
			];

			if(in_array($motorista["enti_tx_ocupacao"], ["Ajudante", "Motorista"])){
				$colspanTitulos = [2,4,4,3,5,2]; //Utilizado em relatorio_espelho.php
				$cabecalho = array_merge(
					array_slice($cabecalho, 0, 7),
					["diffEspera" => "ESPERA"],
					array_slice($cabecalho, 7, 1),
					["diffRepouso" => "REPOUSO"],
					array_slice($cabecalho, 8, 2),
					["maximoDirecaoContinua" => "MDC"],
					array_slice($cabecalho, 10, 4),
					["esperaIndenizada" => "ESPERA INDENIZADA"],
					array_slice($cabecalho, 14, count($cabecalho))
				);
			}


			include "./relatorio_espelho.php";
			include "./csv_relatorio_espelho.php";
			if(count($motoristas) > 1){
				echo "<hr>";
			}
		}
		
		exit;
	}

	function buscarEndosso(){
		$counts = [
			"total" => 0,								//$countEndosso
			"naoConformidade" => 0,						//$countNaoConformidade
			"verificados" => 0,							//countVerificados
			"endossados" => ["sim" => 0, "nao" => 0],	//countEndossados e $countNaoEndossados
		];
	
		$endossoHTML = "";
		$extra = "";

		foreach(["busca_empresa", "busca_data", "busca_motorista", "busca_endossado"] as $campo){
			if(!empty($_GET[$campo])){
				$_POST[$campo] = $_GET[$campo];
			}
		}

		//Conferir se os campos do $_POST estão preenchidos{
			if(empty($_POST["busca_data"])){
				$_POST["busca_data"] = date("Y-m");
			}
			$camposObrig = [
				"busca_empresa" => "Empresa",
				// "busca_motorista" => "Funcionário",
				"busca_data" => "Data"
			];
			if(empty($_POST["busca_empresa"]) && !empty($_POST["busca_motorista"])){
				$_POST["busca_empresa"] = mysqli_fetch_assoc(query("SELECT enti_nb_empresa FROM entidade WHERE enti_nb_id = ".$_POST["busca_motorista"].";"));
				$_POST["busca_empresa"] = (int)$_POST["busca_empresa"]["enti_nb_empresa"];
			}

			if(!empty($_POST["busca_motorista"])){
				$extra = " AND enti_nb_id = ".$_POST["busca_motorista"];
			}
			
			$errorMsg = conferirCamposObrig($camposObrig, $_POST);
			if(!empty($errorMsg)){
				set_status("ERRO: ".$errorMsg);
				unset($_POST["acao"]);
				index();
				exit;
			}
		//}

		$date = DateTime::createFromFormat("Y-m-d H:i:s", $_POST["busca_data"]."-01 00:00:00");
		if($date > new DateTime()){
			$_POST["errorFields"][] = "busca_data";
			set_status("ERRO: Não é possível pesquisar uma data futura.");
			unset($_POST["acao"]);
			index();
			exit;
		}
		
		$empresaId = intval($_POST["busca_empresa"]);
		$idsEndossados = endosso_ids_mes($empresaId, strval($_POST["busca_data"]));
		$condAdmissao = endosso_cond_admissao($empresaId, strval($_POST["busca_data"]));
		$_POST["extraMotorista"] = "";

		$motNaoEndossados = "FUNCIONÁRIO(S) NÃO ENDOSSADO(S): <br><br>";
		
		$condCargoSetor = "";
		if (!empty($_POST["busca_operacao"])) {
			$condCargoSetor .= " AND enti_tx_tipoOperacao = ".intval($_POST["busca_operacao"]);
		}
		if (!empty($_POST["busca_setor"])) {
			$condCargoSetor .= " AND enti_setor_id = ".intval($_POST["busca_setor"]);
		}
		if (!empty($_POST["busca_subsetor"])) {
			$condCargoSetor .= " AND enti_subSetor_id = ".intval($_POST["busca_subsetor"]);
		}

		$sqlMotorista = "SELECT entidade.*, parametro.* FROM entidade"
				." LEFT JOIN parametro ON enti_nb_parametro = para_nb_id"
				." WHERE enti_tx_status = 'ativo'"
					." AND enti_tx_ocupacao IN ('Motorista', 'Ajudante', 'Funcionário')"
					.$condCargoSetor
					.$condAdmissao;
		
		if(!empty($_POST["busca_motorista"])){
			$sqlMotorista .= " AND enti_nb_id = ".intval($_POST["busca_motorista"]);
		}else{
			if(!empty($_POST["busca_endossado"]) && $_POST["busca_endossado"] == "endossado"){
				if(empty($idsEndossados)){
					$sqlMotorista .= " AND 1 = 0";
				}else{
					$sqlMotorista .= " AND enti_nb_id IN (".implode(",", array_map("intval", $idsEndossados)).")";
				}
			}elseif(!empty($_POST["busca_endossado"]) && $_POST["busca_endossado"] == "naoEndossado"){
				$sqlMotorista .= " AND enti_nb_empresa = {$empresaId}";
				if(!empty($idsEndossados)){
					$sqlMotorista .= " AND enti_nb_id NOT IN (".implode(",", array_map("intval", $idsEndossados)).")";
				}
			}else{
				$sqlMotorista .= " AND (enti_nb_empresa = {$empresaId}".(!empty($idsEndossados) ? " OR enti_nb_id IN (".implode(",", array_map("intval", $idsEndossados)).")" : "").")";
			}
		}
		
		$sqlMotorista .= " ORDER BY enti_tx_nome;";

		$motoristas = mysqli_fetch_all(query($sqlMotorista), MYSQLI_ASSOC);

		foreach($motoristas as $motorista){
			$counts["total"]++;
			if(empty($motorista["enti_tx_nome"]) || empty($motorista["enti_tx_matricula"])){
				continue;
			}

			$rows = [];
			//Pegando e formatando registros dos dias{
				
				$date = new DateTime($_POST["busca_data"]);

				$endossoCompleto = montarEndossoMes($date, $motorista);

				if(count($endossoCompleto) == 0){
					$counts["endossados"]["nao"]++;
					$motNaoEndossados .= "- [".$motorista["enti_tx_matricula"]."] ".$motorista["enti_tx_nome"]."<br>";
					continue;
				}
				$ehPrevia = !empty($endossoCompleto["_eh_previa"]) || (($endossoCompleto["endo_tx_tipo"] ?? "") === "parcial");
				
				$counts["naoConformidade"] += substr_count(json_encode($endossoCompleto["endo_tx_pontos"]), "fa-warning");
				$totalResumo = $endossoCompleto["totalResumo"];

				for ($i = 0; $i < count($endossoCompleto["endo_tx_pontos"]); $i++) {
					$aDetalhado = $endossoCompleto["endo_tx_pontos"][$i];

					// Tolerância do SALDO DIÁRIO(**) (mesma regra do espelho)
					$aDetalhado = aplicarToleranciaSaldoDiario($motorista, $aDetalhado);

					unset($aDetalhado["inicioEscala"]);
					unset($aDetalhado["fimEscala"]);
					$rows[] = $aDetalhado;
				}
				$totalResumoGrid = $totalResumo;

				$unsetKeys = [
					"saldoBruto",
					"saldoAnterior",
					"he50APagar",
					"he100APagar",
					"saldoFinal",
					"desconto_manual",
					"desconto_faltas_nao_justificadas",
					"inicioEscala",
					"fimEscala",
					"HESemanalAPagar",
					"HEExAPagar"
					
				];
				foreach($unsetKeys as $unsetKey){
					unset($totalResumoGrid[$unsetKey]);
				}

				if(count($rows) > 0){
					// Monta a linha TOTAL usando as mesmas chaves associativas das linhas de dia,
					// para garantir alinhamento correto de colunas na tabela.
					$linhaTotalKeys = array_keys($rows[0]);
					$linhaTotalValues = [];
					$colunasPreenchidas = 0;
					foreach($linhaTotalKeys as $key){
						if($colunasPreenchidas < 6){
							$linhaTotalValues[$key] = "";
						} elseif($colunasPreenchidas == 6){
							$linhaTotalValues[$key] = "<b>TOTAL</b>";
						} else {
							$linhaTotalValues[$key] = $totalResumoGrid[$key] ?? "";
						}
						$colunasPreenchidas++;
					}
					$rows[] = $linhaTotalValues;
				}
				unset($totalResumoGrid);
			//}

			if (count($rows) > 0) {
				$counts["endossados"]["sim"]++;

				$dataCicloProx = strtotime($motorista["para_tx_inicioAcordo"]." 00:00:00");
				$endoTimestamp = strtotime($endossoCompleto["endo_tx_ate"]." 00:00:00");
				while($dataCicloProx < $endoTimestamp && !empty($motorista["para_nb_qDias"])){
					$dataCicloProx += $motorista["para_nb_qDias"]*24*60*60;
				}
				$dataCicloProx = date("Y-m-d", $dataCicloProx);
				$dataCicloProx = explode("-", $dataCicloProx);
				$dataCicloProx = sprintf("%02d/%02d/%04d", $dataCicloProx[2], $dataCicloProx[1], $dataCicloProx[0]);

				$userCadastro = carregar("user", $endossoCompleto["endo_nb_userCadastro"]);
				$infoEndosso = " - Endossado por ".$userCadastro["user_tx_login"]." em ".data($endossoCompleto["endo_tx_dataCadastro"], 1);
				if(!empty($ehPrevia)){
					$infoEndosso .= " - <b style='color:#a94442;'>PARCIAL (prévia sem pagamentos/descontos)</b>";
				}

				$aEmpresa = carregar("empresa", intval($_POST["busca_empresa"]));

				$aPagar = "--:--";

				if(empty($endossoCompleto["endo_tx_max50APagar"])){
					$endossoCompleto["endo_tx_max50APagar"] = "00:00";
				}

				/* ── O que a consulta mostra e o que foi GRAVADO ──────────────
				   Antes aqui se recalculava o pagamento com o parametro atual
				   do funcionario. Trocar o parametro depois do fechamento
				   mudava retroativamente a tela, sem o CSV ter mudado, e o
				   mesmo endosso exibia numero diferente na previa, na consulta
				   e na impressao.

				   Agora le o gravado. O nucleo so entra para endosso antigo,
				   gravado antes de existir o campo de horas pagas. */
				$pago50 = strip_tags($totalResumo["he50APagar"] ?? "");
				$pago100 = strip_tags($totalResumo["he100APagar"] ?? "");

				if($pago50 === "" || $pago100 === ""){
					$reconstruido = endossoOrdemPagamento([
						"saldoAnterior"             => $totalResumo["saldoAnterior"] ?? "00:00",
						"saldoPeriodo"              => $totalResumo["diffSaldo"] ?? "00:00",
						"he50"                      => $totalResumo["he50"] ?? "00:00",
						"he100"                     => $totalResumo["he100"] ?? "00:00",
						"regimeBancoHoras"          => (($motorista["para_tx_banco"] ?? "") === "sim"),
						"pagarHEComPeriodoNegativo" => (($motorista["para_tx_pagarHEExComPerNeg"] ?? "nao") === "sim"),
						"limiteBancoHoras"          => ($motorista["para_tx_horasLimite"] ?? ""),
						"pagamentoSolicitado"       => $endossoCompleto["endo_tx_max50APagar"],
					]);
					$pago50 = $reconstruido["pago50"];
					$pago100 = $reconstruido["pago100"];
				}

				$aPagar = operarHorarios([$pago50, $pago100], "+");
				$saldoFinal = (!empty($totalResumo["saldoFinal"])? $totalResumo["saldoFinal"]: operarHorarios([$totalResumo["saldoBruto"], $aPagar], "-"));
				if(!empty($ehPrevia)){
					$aPagar = "PRÉVIA";
					$saldoFinal = $totalResumo["saldoBruto"] ?? $saldoFinal;
				}

				if(!empty($totalResumo["desconto_manual"]) && !empty($totalResumo["desconto_faltas_nao_justificadas"]) && ($totalResumo["desconto_manual"] != "00:00" || $totalResumo["desconto_faltas_nao_justificadas"] != "00:00")){
					$descontado = "{$totalResumo["desconto_manual"]} + {$totalResumo["desconto_faltas_nao_justificadas"]}";
				}else{
					$descontado = "";
				}

				$saldosMotorista = "SALDOS: <br>
					<div class='table-responsive'>
						<table class='table w-auto text-xsmall bold table-bordered table-striped table-condensed flip-content table-hover compact' id='saldo'>
							<thead>
								<tr>
									<th>Anterior</th>
									<th>Período</th>
									<th>Bruto</th>
									<th>Pago</th>"
									.(!empty($descontado)? "<th>Descontado</th>": "")
									."<th>Final</th>
								</tr>
							</thead>
							<tbody>
								<tr>
									<td>{$totalResumo["saldoAnterior"]}</td>
									<td>{$totalResumo["diffSaldo"]}</td>
									<td>{$totalResumo["saldoBruto"]}</td>
									<td>{$aPagar}</td>"
									.(!empty($descontado)? "<td>{$totalResumo["desconto_manual"]} + {$totalResumo["desconto_faltas_nao_justificadas"]}</td>": "")
									."<td>{$saldoFinal}</td>
								</tr>
							</tbody>
						</table>
					</div>"
				;
				
				$aEmpresa = carregar("empresa", intval($_POST["busca_empresa"]));
				$buttonImprimir = "";
				if (empty($_POST["busca_motorista"])){
					$buttonImprimir = 
						"<button"
							." name='acao'"
							." id='botaoContexCadastrar ImprimirRelatorio_".$motorista["enti_tx_matricula"]."'"
							." value='impressao_relatorio'"
							." type='button'"
							." class='btn btn-default'"
							." style=''"
							// ." disabled"
						.">"
							."Imprimir Relatório"
						."</button>"
					; 
				}

				$cabecalhoForm = 
					"<div style='display: flex; align-items: center; justify-content: space-between; margin-bottom: 20px;'>
						<div>
							{$aEmpresa["empr_tx_nome"]}<br>
							[{$motorista["enti_tx_matricula"]}] {$motorista["enti_tx_nome"]}
						</div>
						<div>
							{$buttonImprimir}
						</div>
					</div>
					{$saldosMotorista}"
				;

				$endossoHTML .=  abre_form($cabecalhoForm);
				
				$cabecalho = [
					"", "DATA", "<div style='margin:11px'>DIA</div>", "INÍCIO JORNADA", "INÍCIO REFEIÇÃO", "FIM REFEIÇÃO", "FIM JORNADA",
					"REFEIÇÃO"/*, ESPERA*/, "DESCANSO"/*, "REPOUSO"*/, "JORNADA", 
					"JORNADA PREVISTA", "JORNADA EFETIVA"/*, "MDC"*/, "INTERSTÍCIO", "H.E. {$motorista["enti_tx_percHESemanal"]}%", "H.E. {$motorista["enti_tx_percHEEx"]}%",
					"ADICIONAL NOT."/*, "ESPERA INDENIZADA"*/, "SALDO DIÁRIO(**)"
				];

				if(in_array($motorista["enti_tx_ocupacao"], ["Ajudante", "Motorista"])){
					$cabecalho = array_merge(
						array_slice($cabecalho, 0, 8), 
						["ESPERA"], 
						array_slice($cabecalho, 8, 1), 
						["REPOUSO"], 
						array_slice($cabecalho, 9, 3), 
						["MDC"], 
						array_slice($cabecalho, 12, 4), 
						["ESPERA INDENIZADA"], 
						array_slice($cabecalho, 16, count($cabecalho))
					);
				}

				$endossoHTML .=  montarTabelaPonto($cabecalho, $rows);
				$endossoHTML .=  fecha_form();

				$endossoHTML .=  
					"<form name='form_imprimir_relatorio_".$motorista["enti_tx_matricula"]."' method='post' target='_blank'>
						<input type='hidden' name='acao' value=''>
						<input type='hidden' name='busca_data' value='{$_POST["busca_data"]}'>
						<input type='hidden' name='busca_empresa' value='{$_POST["busca_empresa"]}'>
						<input type='hidden' name='busca_motorista' value=''>
						<input type='hidden' name='matriculaMotoristaEndossado' value=''>
					</form>
					<script>
						document.addEventListener('DOMContentLoaded', function() {
							const acao = 'imprimir_relatorio';
							const idMotorista = '".$motorista['enti_nb_id']."';
							const matricula = '".$motorista["enti_tx_matricula"]."';

							const form = document.forms['form_imprimir_relatorio_".$motorista["enti_tx_matricula"]."'];

							if (form) {
								// Atualiza os valores dos campos ocultos
								form.elements['acao'].value = acao;
								form.elements['busca_motorista'].value = idMotorista;
								form.elements['matriculaMotoristaEndossado'].value = matricula;

								// Adiciona o evento de clique ao botão para submeter o formulário
								document.getElementById('botaoContexCadastrar ImprimirRelatorio_".$motorista["enti_tx_matricula"]."').onclick = function() {
									form.submit();
								}
							} else {
								console.error('Formulário não encontrado.');
							}
						});
					</script>"
				;
			}else{
				$counts["endossados"]["nao"]++;
				$motNaoEndossados .= "- [".$motorista["enti_tx_matricula"]."] ".$motorista["enti_tx_nome"]."<br>";
			}
		}

		//Função legado, deve ser mantida para conseguir mostrar a mensagem de "dia endossado" em endossos anteriores.
		$endossoHTML .=  "<script>function ajusta_ponto(idMotorista, data, endossado = false){alert('Dia já endossado.');}</script>";

		if($counts["endossados"]["nao"] > 0){
			$endossoHTML .=  abre_form($motNaoEndossados);
			$endossoHTML .=  fecha_form();
		}
		if(!empty($_POST["busca_motorista"]) && $counts["endossados"]["sim"] == 0){
			$endossoHTML .=  
				"<script>
					button = document.getElementById('botaoContexCadastrar ImprimirRelatorio');
					button.setAttribute('disabled', true);
					button.setAttribute('title', 'Pesquise um funcionário endossado para efetuar a impressão do endosso.');

					btnsImprimir = document.getElementsByName('');
				</script>"
			;
		}

		index($counts, $endossoHTML);
		exit;
	}

	function index($counts = null, $endossoHTML = ""){
		
		//ARQUIVO QUE VALIDA A PERMISSAO VIA PERFIL DE USUARIO VINCULADO
        include "check_permission.php";
        // APATH QUE O USER ESTA TENTANDO ACESSAR PARA VERIFICAR NO PERFIL SE TEM ACESSO2
        verificaPermissao('/endosso.php');
		$temPermissao = temPermissaoMenu('/endosso.php');
		$nivel = strtolower($_SESSION["user_tx_nivel"] ?? "");
		$isAdmin = (strpos($nivel, 'administrador') !== false || strpos($nivel, 'super admin') !== false);
		
		cabecalho("Buscar Endosso");

		if(empty($_POST["busca_data"])){
			$_POST["busca_data"] = date("Y-m");
		}

		//CAMPOS DE CONSULTA{
			$extraEmpresa = "";
			$extraEmpresaMotorista = "";
			if(!empty($_SESSION["user_nb_empresa"]) && !$temPermissao && !$isAdmin) {
				$extraEmpresa = " AND empr_nb_id = '{$_SESSION['user_nb_empresa']}'";
				$extraEmpresaMotorista = " AND enti_nb_empresa = '{$_SESSION['user_nb_empresa']}'";
			}

			$fields = [];
			$_POST["busca_empresa"] = $_POST["busca_empresa"]?? $_SESSION["user_nb_empresa"];
			if($temPermissao || $isAdmin){
				$fields[] = combo_net(
					"Empresa*", 
					"busca_empresa", 
					$_POST["busca_empresa"], 
					3, 
					"empresa", 
					"onchange=selecionaMotorista(this.value)", 
					"AND empr_tx_status = 'ativo' ".($extraEmpresa?? "")
				);
			}

			// Filtros adicionais: Cargo, Setor e Subsetor (Subsetor condicionado ao Setor)
			$condCargoSetor = "";
			if (!empty($_POST["busca_operacao"])) {
				$condCargoSetor .= " AND enti_tx_tipoOperacao = ".intval($_POST["busca_operacao"]);
			}
			if (!empty($_POST["busca_setor"])) {
				$condCargoSetor .= " AND enti_setor_id = ".intval($_POST["busca_setor"]);
			}
			if (!empty($_POST["busca_subsetor"])) {
				$condCargoSetor .= " AND enti_subSetor_id = ".intval($_POST["busca_subsetor"]);
			}

			$fields[] = combo_bd("!Cargo", "busca_operacao", (!empty($_POST["busca_operacao"]) ? $_POST["busca_operacao"] : ""), 2, "operacao", "onchange='this.form.submit()'");
			$fields[] = combo_bd("!Setor", "busca_setor", (!empty($_POST["busca_setor"]) ? $_POST["busca_setor"] : ""), 2, "grupos_documentos", "onchange='this.form.submit()'");

			$hasSubsetor = 0;
			if (!empty($_POST["busca_setor"])) {
				$row = mysqli_fetch_assoc(query(
					"SELECT COUNT(*) AS c FROM sbgrupos_documentos WHERE sbgr_tx_status = 'ativo' AND sbgr_nb_idgrup = ".intval($_POST["busca_setor"])." LIMIT 1;"
				));
				$hasSubsetor = (int)($row["c"]??0);
			}
			if ($hasSubsetor > 0) {
				$fields[] = combo_bd("!Subsetor", "busca_subsetor", (!empty($_POST["busca_subsetor"]) ? $_POST["busca_subsetor"] : ""), 2, "sbgrupos_documentos", "onchange='this.form.submit()'", (!empty($_POST["busca_setor"]) ? " AND sbgr_nb_idgrup = ".intval($_POST["busca_setor"])." ORDER BY sbgr_tx_nome ASC" : " AND 1 = 0 ORDER BY sbgr_tx_nome ASC"));
			}

			$condAdmissaoCombo = endosso_cond_admissao(intval($_POST["busca_empresa"] ?? 0), strval($_POST["busca_data"] ?? date("Y-m")));
			$fields[] = combo_net(
				"Funcionário", 
				"busca_motorista", 
				(!empty($_POST["busca_motorista"])? $_POST["busca_motorista"]: ""), 
				3, 
				"entidade", 
				"", 
				(!empty($_POST["busca_empresa"]) ? " AND (enti_nb_empresa = ".intval($_POST["busca_empresa"])." OR enti_nb_id IN (SELECT endo_nb_entidade FROM endosso WHERE endo_tx_status = 'ativo' AND endo_tx_mes = '".endosso_mes_sql(strval($_POST["busca_data"] ?? date('Y-m')))."'".endosso_empresa_cond(intval($_POST["busca_empresa"]))."))" : "")
				." AND enti_tx_status = 'ativo' AND enti_tx_ocupacao IN ('Motorista', 'Ajudante', 'Funcionário')"
				.$condCargoSetor
				.$condAdmissaoCombo
				.($_POST["extraMotorista"]?? "").($extraEmpresaMotorista?? ""), 
				"enti_tx_matricula"
			);
			$fields[] = campo_mes("Data*", "busca_data", (!empty($_POST["busca_data"]) ? $_POST["busca_data"] : ""), 2);
			$fields[] = combo("Endossado", "busca_endossado", (!empty($_POST["busca_endossado"]) ? $_POST["busca_endossado"] : ""), 2, ["endossado" => "Sim", "naoEndossado" => "Não"]);
		//}

		//BOTOES{
			$buttons = [
				botao("Buscar", "buscarEndosso", "", "", "", 1,"btn btn-info"),
				"<button name='acao' id='botaoContexCadastrar ImprimirRelatorio' value='impressao_relatorio' type='button' onload='disablePrintButton()' class='btn btn-default'>Imprimir Relatório</button>",
			];
		//}

		echo "<style>.row div {min-width: auto;}</style>";

		echo abre_form();
		echo linha_form($fields);
		echo fecha_form($buttons, "<span id='dadosResumo' style='height:'><b>".((!empty($_POST["busca_data"]) && !empty($_POST["busca_empresa"]))? "Carregando...": "")."</b></span>");

		if(!empty($_POST["acao"]) && $_POST["acao"] == "buscarEndosso()"){
			echo $endossoHTML;
		}
		echo "<div class='printable'></div>";

		rodape();


		if(!empty($counts)){
			$counts["message"] = "<b>Funcionários: {$counts["total"]} | Verificados: {$counts["verificados"]} | Não Conformidades: {$counts["naoConformidade"]} | Endossados: {$counts["endossados"]["sim"]} | Não Endossados: {$counts["endossados"]["nao"]}</b>";
		}else{
			$counts["message"] = "";
		}

		$select2URL = 
			$_ENV["URL_BASE"].$_ENV["APP_PATH"]."/contex20/select2.php"
			."?path=".$_ENV["APP_PATH"].$_ENV["CONTEX_PATH"]
			."&tabela=entidade"
			."&colunas=enti_tx_matricula"
			."&limite=15"
		; // Utilizado dentro de endosso_html.php

		// Configuracao de periodo das empresas para o filtro de admissao no combo
		// de funcionarios (o combo e recriado via JS ao trocar a empresa).
		$empresasPeriodo = [];
		$resEmpresasPeriodo = query("SELECT empr_nb_id FROM empresa WHERE empr_tx_status = 'ativo'".($extraEmpresa ?? ""));
		if(!is_string($resEmpresasPeriodo) && $resEmpresasPeriodo){
			foreach(mysqli_fetch_all($resEmpresasPeriodo, MYSQLI_ASSOC) as $empresaPeriodo){
				$idEmpresaPeriodo = intval($empresaPeriodo["empr_nb_id"] ?? 0);
				if($idEmpresaPeriodo <= 0){
					continue;
				}
				$cfgPeriodo = periodoEndossoConfigEmpresa($idEmpresaPeriodo);
				$empresasPeriodo[$idEmpresaPeriodo] = [
					"ativo" => !empty($cfgPeriodo["ativo"]),
					"dia_inicio" => intval($cfgPeriodo["dia_inicio"] ?? 0),
					"dia_fim" => intval($cfgPeriodo["dia_fim"] ?? 0),
					"inicio_vigencia" => strval($cfgPeriodo["inicio_vigencia"] ?? ""),
				];
			}
		}
		echo "<script>window.endossoPeriodoEmpresas = ".json_encode((object)$empresasPeriodo).";</script>";

		include_once "html/endosso_html.php";
		echo 
			"<script>
				window.onload = function() {
					document.getElementById('dadosResumo').innerHTML = '".$counts["message"]."';
			
					document.getElementById('botaoContexCadastrar ImprimirRelatorio').onclick = function() {
						document.form_imprimir_relatorio.submit();
					}
				};
			</script>"
		;
	}
