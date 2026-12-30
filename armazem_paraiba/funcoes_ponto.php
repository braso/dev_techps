<?php

if (!function_exists('tabelaExiste')) {
    /**
     * Verifica se uma tabela existe no banco atual, com cache por request.
     */
    function tabelaExiste(string $tabela): bool
    {
        static $cache = [];
        $tabela = trim($tabela);
        if ($tabela === '') {
            return false;
        }
        if (array_key_exists($tabela, $cache)) {
            return $cache[$tabela];
        }
        $rs = query(
            "SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1",
            "s",
            [$tabela]
        );
        $cache[$tabela] = ($rs instanceof mysqli_result) && mysqli_num_rows($rs) > 0;
        return $cache[$tabela];
    }
}
	/* Modo debug
		ini_set("display_errors", 1);
		error_reporting(E_ALL);
		
		header("Cache-Control: no-cache, no-store, must-revalidate"); // HTTP 1.1.
        header("Pragma: no-cache"); // HTTP 1.0.
        header("Expires: 0");
	//*/
	// Os helpers precisam ser incluidos antes do conecta.php: o contex20/funcoes.php executa a
	// acao do POST durante o include e algumas acoes (ex.: buscarEspelho) chamam diaDetalhePonto.
	// O calculo de pagamento e a conferencia de "Ignorar campos" sao compartilhados.
	require_once __DIR__."/../contex20/calculo_endosso.php";

	if(file_exists(__DIR__."/trocadeturno/helpers_troca_turno.php")){
		include_once __DIR__."/trocadeturno/helpers_troca_turno.php";
	}
	// Mesmo motivo: o diaDetalhePonto chama parametroDiaSemana(), e se este
	// require ficasse depois do conecta a funcao nao existiria na hora em que a
	// acao do espelho roda.
	require_once __DIR__."/funcoes_dia_semana.php";

	/* Helpers da regra de faltas: precisam existir ANTES do conecta.php, que
	   executa a acao do POST durante o include e pode chamar cadastrar()/
	   pegarSaldo*(), que usam estas funcoes. */
	if (!function_exists("parametroFaltaConfig")) {
		/**
		 * Le as flags da regra de faltas nao justificadas do parametro.
		 * Ausente = padrao: regra desligada (= perdao), saldo sim, negativa sim.
		 */
		function parametroFaltaConfig(array $motorista): array {
			/* Funcionario sem parametro proprio herda o da empresa (mesma regra
			   do diaDetalhePonto): sem isso a regra de faltas leria os defaults. */
			if(empty($motorista["enti_nb_parametro"]) && !empty($motorista["empr_nb_parametro"])
				&& !array_key_exists("para_tx_descFaltas", $motorista)
				&& function_exists("query")
			){
				$rsParametro = query(
					"SELECT para_tx_descFaltas, para_tx_faltaNegativa, para_tx_faltaDescontaSaldo
					   FROM parametro WHERE para_nb_id = ? LIMIT 1;",
					"i",
					[intval($motorista["empr_nb_parametro"])]
				);
				if($rsParametro instanceof mysqli_result){
					$parametroEmpresa = mysqli_fetch_assoc($rsParametro);
					if(!empty($parametroEmpresa)){
						$motorista = array_merge($motorista, $parametroEmpresa);
					}
				}
			}
			return [
				"ativa" => (($motorista["para_tx_descFaltas"] ?? "") === "sim"),
				"negativa" => (($motorista["para_tx_faltaNegativa"] ?? "sim") !== "nao"),
				"descontaSaldo" => (($motorista["para_tx_faltaDescontaSaldo"] ?? "sim") !== "nao"),
			];
		}
	}

	if (!function_exists("diaDetalheEhFaltaNaoJustificada")) {
		/** Dia de jornada prevista sem batida de inicio (e sem abono/facultativo). */
		function diaDetalheEhFaltaNaoJustificada(array $dia): bool {
			return strpos((string)($dia["inicioJornada"] ?? ""), "Batida início de jornada não registrada!") !== false;
		}
	}

	if (!function_exists("diaDetalheHorasFaltaNaoJustificada")) {
		/**
		 * Jornada prevista limpa (hh:mm) do dia de falta. O espelho devolve o
		 * campo com HTML quando ha abono/ferias grudado na frente; aqui fica so
		 * o horario final, sem depender de operarHorarios() sobre texto sujo.
		 */
		function diaDetalheHorasFaltaNaoJustificada(array $dia): string {
			if (!diaDetalheEhFaltaNaoJustificada($dia)) {
				return "00:00";
			}
			$texto = html_entity_decode(strip_tags((string)($dia["jornadaPrevista"] ?? "")), ENT_QUOTES | ENT_HTML5, "UTF-8");
			$texto = trim(preg_replace('/\x{00A0}/u', ' ', $texto));
			if ($texto === "") {
				return "00:00";
			}
			if (preg_match('/^\d{1,10}:\d{2}$/', $texto)) {
				return $texto;
			}
			if (preg_match('/(\d{1,10}:\d{2})\s*$/', $texto, $m)) {
				return $m[1];
			}
			return "00:00";
		}
	}

	if (!function_exists("contarDiasFaltasNaoJustificadas")) {
		/**
		 * Quantidade de dias de falta nao justificada apurados nos pontos de um
		 * endosso (cada dia entra uma vez, desde que tenha horas de falta).
		 */
		function contarDiasFaltasNaoJustificadas(array $pontos): int {
			$qtd = 0;
			foreach ($pontos as $dia) {
				if (!is_array($dia)) {
					continue;
				}
				if (diaDetalheEhFaltaNaoJustificada($dia)
					&& diaDetalheHorasFaltaNaoJustificada($dia) !== "00:00") {
					$qtd++;
				}
			}
			return $qtd;
		}
	}

	if (!function_exists("aplicarToleranciaSaldoDiario")) {
		/**
		 * Aplica a tolerancia do parametro ao saldo diario da linha, igual ao
		 * SALDO DIARIO(**) do espelho: qualquer saldo (positivo ou negativo)
		 * com modulo <= tolerancia vira 00:00.
		 *
		 * Nao altera he50/he100 nem o restante da linha. Dia de falta nao
		 * justificada fica de fora, porque o saldo dele e a jornada prevista
		 * em aberto. Tolerancia ausente/zero nao corta nada.
		 */
		function aplicarToleranciaSaldoDiario(array $motorista, array $row, ?int $toleranciaMinutos = null): array {
			if (diaDetalheEhFaltaNaoJustificada($row)) {
				return $row;
			}
			if ($toleranciaMinutos === null) {
				$toleranciaMinutos = !empty($motorista["para_tx_tolerancia"])
					? intval($motorista["para_tx_tolerancia"])
					: 0;
			}
			if ($toleranciaMinutos <= 0 || !isset($row["diffSaldo"])) {
				return $row;
			}
			$minutos = endossoMinutosOuNulo($row["diffSaldo"]);
			if ($minutos !== null && abs($minutos) <= $toleranciaMinutos) {
				$row["diffSaldo"] = "00:00";
			}
			return $row;
		}
	}

	if(!defined('NO_CONNECTION')){
		include_once __DIR__."/conecta.php";
	}

	function calcularJornadaPrevista(string $jornadaPrevistaOriginal, bool $ehFeriado, $abono = null): string{

		if($ehFeriado){ 										//FERIADOS
			$jornadaPrevista = "00:00";
		}else{													//DIAS DE SEMANA
			$jornadaPrevista = $jornadaPrevistaOriginal;
		}

		// $feriasExistente = mysqli_fetch_assoc(query(
		// 	"SELECT * FROM ferias 
		// 		WHERE feri_tx_status = 'ativo'
		// 			"
		// ));

		if(!empty($abono)){
		    $abono = explode(":", $abono);
			$abono = "{$abono[0]}:{$abono[1]}";
		    if($abono > $jornadaPrevista){
		        $jornadaPrevista = "00:00";
		    }else{
			    $jornadaPrevista = operarHorarios([$jornadaPrevista, $abono], "-");
		    }
		}

		return $jornadaPrevista;
	}

	function calcularAbono($saldo, $tempoAbono){
		
		if($saldo[0] == "-"){
			return ((substr($saldo, 1) >= $tempoAbono)? $tempoAbono: substr($saldo, 1));
		}else{
			return "00:00";
		}
	}

	function calcularAdicNot(array $registros): string{

		$chavesInvalidas = array_filter(array_keys($registros), function($key){
			return !(preg_match("/^inicio|fim/", $key));
		});
		foreach($chavesInvalidas as $key){
			unset($registros[$key]);
		}
		if(!isset($registros["inicioJornada"]) || empty($registros["inicioJornada"])){
			return "00:00";
		}


		//Ordenando os horários{
			$horarios = [];
			$valsEstaTrabalhando = [];
			foreach($registros as $tipo => $values){
				if($values != [] && $tipo != "jornadaCompleto"){
					$horarios = array_merge($horarios, $values);
					$estaTrabalhando = ($tipo == "inicioJornada" || (is_int(strpos($tipo, "fim")) && $tipo != "fimJornada"));
					$valsEstaTrabalhando = array_pad($valsEstaTrabalhando, count($valsEstaTrabalhando)+count($values), $estaTrabalhando);
				}
			}
			array_multisort($horarios, SORT_ASC, $valsEstaTrabalhando);
		//}
		$adicNot = "00:00";
		$pares_horarios["paresAdicionalNot"] = [];

		$primReg = new DateTime($horarios[0]);

		$periodosAdicNot = [
			"inicios" => [
				new DateTime($primReg->format("Y-m-d 00:00")),
				new DateTime($primReg->format("Y-m-d 22:00")),
			],
			"fins" => [
				new DateTime($primReg->format("Y-m-d 05:00")),
				date_add(
					new DateTime($primReg->format("Y-m-d 05:00")),
					DateInterval::createFromDateString("+1 day"))
				]
		];

		$hInicio = null;
		
		$avancarDias = (function(DateTime &$dataInicio, DateTime $dataPara, array &$periodosAdicNot): int{
			$qtdDias = date_diff($dataInicio, $dataPara)->days;
			foreach([$dataInicio, $periodosAdicNot["inicios"][0], $periodosAdicNot["inicios"][1], $periodosAdicNot["fins"][0], $periodosAdicNot["fins"][1]] as &$data){
				$data->add(DateInterval::createFromDateString(($qtdDias)." days"));
			}

			if($dataInicio->format("Y-m-d H:i") > $dataPara->format("Y-m-d H:i")){
				$dataInicio = $dataInicio->sub(DateInterval::createFromDateString(($qtdDias)." days"));
			}
			return $qtdDias;
		});
		

		for($f = 0; $f < count($horarios); $f++){
			$horario = new DateTime($horarios[$f]);
			if($valsEstaTrabalhando[$f]){
				$hInicio = $horario;
				if($hInicio->format("Y-m-d") != $periodosAdicNot["inicios"][0]->format("Y-m-d")){
					$avancarDias($hInicio, $periodosAdicNot["inicios"][0], $periodosAdicNot);
				}
			}elseif(!$valsEstaTrabalhando[$f] && !empty($hInicio)){
				$hFim = $horario;
				$valAtual = new DateInterval("P0D");

				if($hInicio >= $periodosAdicNot["inicios"][0] && $hInicio < $periodosAdicNot["fins"][0]){
					if($hFim <= $periodosAdicNot["fins"][0]){
						//$hFim - $hInicio
						$valAtual = date_diff($hFim, $hInicio);
					}elseif($hFim < $periodosAdicNot["inicios"][1]){
						//$periodosAdicNot["fins"][0]  - $hInicio
						$valAtual = date_diff($periodosAdicNot["fins"][0], $hInicio);
					}elseif($hFim <= $periodosAdicNot["fins"][1]){
						//($hFim - $periodosAdicNot["inicios"][1]) + ($periodosAdicNot["fins"][0] - $hInicio)
						$a = date_diff($hFim, $periodosAdicNot["inicios"][1]);
						$b = date_diff($periodosAdicNot["fins"][0], $hInicio);
						$valAtual->d = ($a->d)+($b->d);
						$valAtual->h = ($a->h)+($b->h);
						$valAtual->i = ($a->i)+($b->i);
					}else{												//$hFim > $periodosAdicNot["fins"][1]
						//($hFim - $hInicio >= "24:00", logo, considerar a quantidade de períodos noturnos entre início e fim)
						$qtdDias = $avancarDias($hInicio, $hFim, $periodosAdicNot);
						$f--;
						continue;
					}
				}elseif($hInicio >= $periodosAdicNot["fins"][0] && $hInicio < $periodosAdicNot["inicios"][1]){
					if($hFim < $periodosAdicNot["inicios"][1]){
						//"00:00"
						$valAtual = new DateInterval("P0D");
					}elseif($hFim <= $periodosAdicNot["fins"][1]){
						//$hFim - $periodosAdicNot["inicio"][1]
						$valAtual = date_diff($hFim, $periodosAdicNot["inicios"][1]);
					}else{
						//($hFim - $hInicio >= "24:00", logo, considerar a quantidade de períodos noturnos entre início e fim)
						if(date_diff($hInicio, $hFim)->d > 0){
							$qtdDias = $avancarDias($hInicio, $hFim, $periodosAdicNot);
							$f--;
							continue;
						}else{
							$valAtual = new DateInterval("PT7H");
						}
					}
				}elseif($hInicio >= $periodosAdicNot["inicios"][1] && $hInicio < $periodosAdicNot["fins"][1]){
					if($hFim <= $periodosAdicNot["fins"][1]){
						//$hFim - $hInicio
						$valAtual = date_diff($hFim, $hInicio);
					}else{
						if(date_diff($hInicio, $hFim)->d > 0){
							//($hFim - $hInicio >= "24:00", logo, considerar a quantidade de períodos noturnos entre início e fim)
							$qtdDias = $avancarDias($hInicio, $hFim, $periodosAdicNot);
							$f--;
							continue;
						}else{
							$valAtual = date_diff($periodosAdicNot["fins"][1], $hInicio);
						}
					}
				}else{
					if($hInicio->format("Y-m-d") == $periodosAdicNot["inicios"][0]->format("Y-m-d")){
						$hInicio->sub(DateInterval::createFromDateString(((date_diff($periodosAdicNot["inicios"][0], $hInicio))->d-1)." day"));
						$qtdDias = $avancarDias($hInicio, $hFim, $periodosAdicNot);
						$f--;
						continue;
					}
				}

				
				$valAtual = formatToTime(($valAtual->d+($qtdDias?? 0))*7+$valAtual->h, $valAtual->i, ceil($valAtual->s/60)*60);
				$adicNot = operarHorarios([$adicNot, $valAtual], "+");
				$paresAdicionalNot[] = ["inicio" => $hInicio, "fim" => $hFim, "intervalo" => $valAtual];
				
				unset($hInicio);
				unset($hFim);
				unset($qtdDias);
			}	
		}


		return $adicNot;
	}


	function criar_relatorio($anoMes){

        [$ano, $mes] = explode("-", $anoMes);

        // Cria a data de início do mês especificado
        $periodoInicio = date($anoMes."-01 00:00:00");
        $periodoFim = date("Y-m-t", mktime(0, 0, 0, $mes, 1, $ano));
        $mes = new DateTime($periodoInicio);
        $fimMes = new DateTime($periodoFim);
		
		$empresas = mysqli_fetch_all(query(
			"SELECT empr_nb_id, empr_tx_nome FROM empresa"
				. " WHERE empr_tx_status = 'ativo'"
				. (!empty($_POST["empresa"]) ? " AND empr_nb_id = ".$_POST["empresa"] : "")
				. " ORDER BY empr_tx_nome ASC;"
		), MYSQLI_ASSOC);

		$totaisEmpresas = [
			"jornadaPrevista" => "00:00",
			"jornadaEfetiva" => "00:00",
			"he50APagar" => "00:00",
			"he100APagar" => "00:00",
			"adicionalNoturno" => "00:00",
			"esperaIndenizada" => "00:00",
			"saldoAnterior" => "00:00",
			"saldoPeriodo" => "00:00",
			"saldoFinal" => "00:00",
			"qtdMotoristas" => 0
		];

		foreach ($empresas as $empresa) {
			$path = "./arquivos/endossos"."/".$mes->format("Y-m")."/".$empresa["empr_nb_id"];
			if (!is_dir($path)) {
				mkdir($path, 0755, true);
			}
			// if(file_exists($path."/empresa_".$empresa["empr_nb_id"].".json")){
			// 	if(date("Y-m-d", filemtime($path."/empresa_".$empresa["empr_nb_id"].".json")) == date("Y-m-d")){
			// 		echo 
			// 			"<script>"
			// 			."confirm('O relatório de ".$empresa["empr_tx_nome"]." já foi gerado hoje, deseja gerar novamente?');"
			// 			."</script>"
			// 		;
			// 		continue;
			// 	}
			// }

			$motoristas = mysqli_fetch_all(query(
			"SELECT enti_nb_id, enti_tx_nome, enti_tx_matricula, enti_tx_banco, enti_tx_ocupacao, enti_tx_admissao FROM entidade"
					. " WHERE enti_tx_status = 'ativo'"
					. " AND enti_nb_empresa = ".$empresa["empr_nb_id"]
					. " AND enti_tx_ocupacao IN ('Motorista', 'Ajudante', 'Funcionário', 'Terceirizado', 'Tercerizado')"
					. " ORDER BY enti_tx_nome ASC;"
			), MYSQLI_ASSOC);

			$rows = [];
			$statusEndossos = [
				"E" => 0,
				"EP" => 0,
				"N" => 0
			];

			if(empty($motoristas)){
				echo 
					"<script>
						alert('Não foram encontrados funcionários para atualizar o ponto.')
					</script>"
				;
				$_POST["returnValues"] = json_encode([
					"HTTP_REFERER" => $_ENV["APP_PATH"].$_ENV["CONTEX_PATH"]."/carregar_ponto.php"
				]);
				voltar();
			}

			foreach ($motoristas as $motorista) {
				if (substr($motorista["enti_tx_admissao"],0,7) <= $mes->format("Y-m")) {
					$cfgPeriodoEmpresaRel = periodoEndossoConfigEmpresa(intval($empresa["empr_nb_id"]));
					{
						$periodoRel = periodoEndossoCalcular($cfgPeriodoEmpresaRel, $mes->format("Y-m"));
						$linhasPeriodoRel = empty($periodoRel["erro"]) ? periodoEndossoLinhasAtivas($motorista, $periodoRel["ref"]) : [];
						if(!empty($linhasPeriodoRel)){
							$montadoRel = periodoEndossoMontar($motorista, $mes->format("Y-m"));
							$statusEndossoRel = "N";
							if(!empty($montadoRel)){
								$statusEndossoRel = strval($montadoRel["_status"] ?? "EP");
							}
							$statusEndossos[$statusEndossoRel]++;
							$zerosRel = [
								"jornadaPrevista" => "00:00", "jornadaEfetiva" => "00:00",
								"he50APagar" => "00:00", "he100APagar" => "00:00",
								"adicionalNoturno" => "00:00", "esperaIndenizada" => "00:00",
								"saldoPeriodo" => "00:00", "saldoFinal" => "00:00"
							];
							$saldoAnteriorRel = "00:00";
							if(!empty($periodoRel["inicio"])){
								$saldoAnteriorRel = periodoEndossoSaldoAnteriorOficial($motorista, $periodoRel["inicio"]);
							}
							$totaisRel = $zerosRel;
							$totaisRel["saldoFinal"] = $saldoAnteriorRel;
							if($statusEndossoRel === "E" && !empty($montadoRel["totalResumo"])){
								$trRel = $montadoRel["totalResumo"];
								$saldoAnteriorRel = strval($trRel["saldoAnterior"] ?? $saldoAnteriorRel);
								$totaisRel = [
									"jornadaPrevista" => strval($trRel["jornadaPrevista"] ?? "00:00"),
									"jornadaEfetiva" => strval($trRel["diffJornadaEfetiva"] ?? "00:00"),
									"he50APagar" => strval($trRel["he50APagar"] ?? "00:00"),
									"he100APagar" => strval($trRel["he100APagar"] ?? "00:00"),
									"adicionalNoturno" => strval($trRel["adicionalNoturno"] ?? "00:00"),
									"esperaIndenizada" => strval($trRel["esperaIndenizada"] ?? "00:00"),
									"saldoPeriodo" => strval($trRel["diffSaldo"] ?? "00:00"),
									"saldoFinal" => strval($trRel["saldoFinal"] ?? "00:00"),
								];
							}
							$row = [
								"idMotorista" => $motorista["enti_nb_id"],
								"matricula" => $motorista["enti_tx_matricula"],
								"nome" => $motorista["enti_tx_nome"],
								"ocupacao" => $motorista["enti_tx_ocupacao"],
								"statusEndosso" => $statusEndossoRel,
								"jornadaPrevista" => $totaisRel["jornadaPrevista"],
								"jornadaEfetiva" => $totaisRel["jornadaEfetiva"],
								"he50APagar" => $totaisRel["he50APagar"],
								"he100APagar" => $totaisRel["he100APagar"],
								"adicionalNoturno" => $totaisRel["adicionalNoturno"],
								"esperaIndenizada" => $totaisRel["esperaIndenizada"],
								"saldoAnterior" => $saldoAnteriorRel,
								"saldoPeriodo" => $totaisRel["saldoPeriodo"],
								"saldoFinal" => $totaisRel["saldoFinal"]
							];
							file_put_contents($path."/".$motorista["enti_tx_matricula"].".json", json_encode($row, JSON_UNESCAPED_UNICODE));
							$rows[] = $row;
							continue;
						}
					}
					$endossos = mysqli_fetch_all(query(
						"SELECT * FROM endosso"
							. " WHERE endo_tx_status = 'ativo'"
							. " AND endo_nb_entidade = '".$motorista["enti_nb_id"]."'"
							. " AND ("
							. "   (endo_tx_de  >= '".$mes->format("Y-m-01")."' AND endo_tx_de  <= '".$mes->format("Y-m-t")."')"
							. "OR (endo_tx_ate >= '".$mes->format("Y-m-01")."' AND endo_tx_ate <= '".$mes->format("Y-m-t")."')"
							. "OR (endo_tx_de  <= '".$mes->format("Y-m-01")."' AND endo_tx_ate >= '".$mes->format("Y-m-t")."')"
							. ")"
							. " ORDER BY endo_tx_ate;"
					), MYSQLI_ASSOC);
	
					$statusEndosso = "N";
					if (count($endossos) >= 1) {
						$statusEndosso = "E";
						if (strtotime($mes->format("Y-m-01")) != strtotime($endossos[0]["endo_tx_de"]) || strtotime($mes->format("Y-m-t")) > strtotime($endossos[count($endossos) - 1]["endo_tx_ate"])) {
							$statusEndosso .= "P";
						}
					}
					$statusEndossos[$statusEndosso]++;
					//}
	
					//saldoAnterior{
					$ultimoEndosso = mysqli_fetch_assoc(query(
						"SELECT endo_tx_filename FROM endosso"
							. " WHERE endo_tx_status = 'ativo'"
							. " AND (endo_tx_tipo IS NULL OR endo_tx_tipo = 'final')"
							. " AND (endo_nb_consolidadoEm IS NULL OR endo_nb_consolidadoEm = 0)"
							. " AND endo_tx_ate < '".$mes->format("Y-m-01")."'"
							. " AND endo_nb_entidade = '".$motorista["enti_nb_id"]."'"
							. " ORDER BY endo_tx_ate DESC"
							. " LIMIT 1;"
					));
	
					if (!empty($ultimoEndosso)) {
						$ultimoEndosso = lerEndossoCSV($ultimoEndosso["endo_tx_filename"]);
						
						if (!empty($ultimoEndosso["totalResumo"])) {
							$saldoAnterior = $ultimoEndosso["totalResumo"]["saldoFinal"]?? $ultimoEndosso["totalResumo"]["saldoBruto"];
						} elseif (!empty($motorista["enti_tx_banco"])) {
							$saldoAnterior = $motorista["enti_tx_banco"];
						}
						if (strlen($motorista["enti_tx_banco"]) > 5 && $motorista["enti_tx_banco"][0] == "0") {
							$saldoAnterior = substr($saldoAnterior, 1);
						}
					} else {
						$saldoAnterior = "00:00";
					}
					//}
	
					$totaisMot = [
						"jornadaPrevista" => "",
						"jornadaEfetiva" => "",
						"he50APagar" => "",
						"he100APagar" => "",
						"adicionalNoturno" => "",
						"esperaIndenizada" => "",
						"saldoAnterior" => $saldoAnterior,
						"saldoPeriodo" => "",
						"saldoFinal" => ""
					];
					if ($statusEndosso != "N") {
						$totaisMot = [
							"jornadaPrevista" => "00:00",
							"jornadaEfetiva" => "00:00",
							"he50APagar" => "00:00",
							"he100APagar" => "00:00",
							"adicionalNoturno" => "00:00",
							"esperaIndenizada" => "00:00",
							"saldoPeriodo" => "00:00",
							"saldoFinal" => "00:00"
						];
	
						foreach ($endossos as $endosso) {
							if(!file_exists($_SERVER["DOCUMENT_ROOT"].$_ENV["APP_PATH"].$_ENV["CONTEX_PATH"]."/arquivos/endosso/".$endosso["endo_tx_filename"].".csv")){
								continue;
							}
							$endosso = lerEndossoCSV($endosso["endo_tx_filename"]);
							if (empty($endosso["totalResumo"]["he50APagar"])) {
								// Endosso antigo, sem o valor pago gravado: mesmo nucleo do fechamento.
								$pago = endossoOrdemPagamento([
									"saldoAnterior"       => $endosso["totalResumo"]["saldoAnterior"] ?? "00:00",
									"saldoPeriodo"        => $endosso["totalResumo"]["diffSaldo"] ?? "00:00",
									"he50"                => $endosso["totalResumo"]["he50"] ?? "00:00",
									"he100"               => $endosso["totalResumo"]["he100"] ?? "00:00",
									"regimeBancoHoras"    => true,
									"pagamentoSolicitado" => $endosso["endo_tx_horasApagar"] ?? "",
								]);
								$endosso["totalResumo"]["he50APagar"]  = $pago["pago50"];
								$endosso["totalResumo"]["he100APagar"] = $pago["pago100"];
							}
							$totaisMot["jornadaPrevista"] 	= operarHorarios([$totaisMot["jornadaPrevista"], $endosso["totalResumo"]["jornadaPrevista"]], "+");
							$totaisMot["jornadaEfetiva"] 	= operarHorarios([$totaisMot["jornadaEfetiva"], $endosso["totalResumo"]["diffJornadaEfetiva"]], "+");
							$totaisMot["he50APagar"] 		= operarHorarios([$totaisMot["he50APagar"], $endosso["totalResumo"]["he50APagar"]], "+");
							$totaisMot["he100APagar"] 		= operarHorarios([$totaisMot["he100APagar"], $endosso["totalResumo"]["he100APagar"]], "+");
							$totaisMot["adicionalNoturno"] 	= operarHorarios([$totaisMot["adicionalNoturno"], $endosso["totalResumo"]["adicionalNoturno"]], "+");
							$totaisMot["esperaIndenizada"] 	= operarHorarios([$totaisMot["esperaIndenizada"], $endosso["totalResumo"]["esperaIndenizada"]], "+");
							if (empty($totaisMot["saldoAnterior"])) {
								$totaisMot["saldoAnterior"] = $endosso["totalResumo"]["saldoAnterior"];
							}
							$totaisMot["saldoPeriodo"] 		= operarHorarios([$totaisMot["saldoPeriodo"], $endosso["totalResumo"]["diffSaldo"]], "+");
							if (empty($endosso["totalResumo"]["saldoBruto"]) && !empty($endosso["totalResumo"]["saldoAtual"])) {
								$totaisMot["saldoFinal"] = operarHorarios([$endosso["totalResumo"]["saldoAtual"], $endosso["totalResumo"]["he100"]], "+");
							} else {
								$totaisMot["saldoFinal"] = operarHorarios([$endosso["totalResumo"]["saldoAnterior"], $totaisMot["saldoPeriodo"]], "+");
								$totaisMot["saldoFinal"] = operarHorarios([$totaisMot["saldoFinal"], $endosso["totalResumo"]["he50APagar"], $endosso["totalResumo"]["he100APagar"]], "-");
							}
						}
					}
	
					$row = [
						"idMotorista" => $motorista["enti_nb_id"],
						"matricula" => $motorista["enti_tx_matricula"],
						"nome" => $motorista["enti_tx_nome"],
						"ocupacao" => $motorista["enti_tx_ocupacao"],
						"statusEndosso" => $statusEndosso,
						"jornadaPrevista" => $totaisMot["jornadaPrevista"],
						"jornadaEfetiva" => $totaisMot["jornadaEfetiva"],
						"he50APagar" => $totaisMot["he50APagar"],
						"he100APagar" => $totaisMot["he100APagar"],
						"adicionalNoturno" => $totaisMot["adicionalNoturno"],
						"esperaIndenizada" => $totaisMot["esperaIndenizada"],
						"saldoAnterior" => $saldoAnterior,
						"saldoPeriodo" => $totaisMot["saldoPeriodo"],
						"saldoFinal" => $totaisMot["saldoFinal"]
					];
					$nomeArquivo = $motorista["enti_tx_matricula"].".json";
					file_put_contents($path."/".$nomeArquivo, json_encode($row, JSON_UNESCAPED_UNICODE));
	
					$rows[] = $row;
				}
			}


			$totaisEmpr = [
				"jornadaPrevista" => "00:00",
				"jornadaEfetiva" => "00:00",
				"he50APagar" => "00:00",
				"he100APagar" => "00:00",
				"adicionalNoturno" => "00:00",
				"esperaIndenizada" => "00:00",
				"saldoAnterior" => "00:00",
				"saldoPeriodo" => "00:00",
				"saldoFinal" => "00:00"
			];

			foreach ($rows as $row) {
				$totaisEmpr["jornadaPrevista"]  = operarHorarios([$totaisEmpr["jornadaPrevista"], $row["jornadaPrevista"]], "+");
				$totaisEmpr["jornadaEfetiva"]   = operarHorarios([$totaisEmpr["jornadaEfetiva"], $row["jornadaEfetiva"]], "+");
				$totaisEmpr["he50APagar"]       = operarHorarios([$totaisEmpr["he50APagar"], $row["he50APagar"]], "+");
				$totaisEmpr["he100APagar"]      = operarHorarios([$totaisEmpr["he100APagar"], $row["he100APagar"]], "+");
				$totaisEmpr["adicionalNoturno"] = operarHorarios([$totaisEmpr["adicionalNoturno"], $row["adicionalNoturno"]], "+");
				$totaisEmpr["esperaIndenizada"] = operarHorarios([$totaisEmpr["esperaIndenizada"], $row["esperaIndenizada"]], "+");
				$totaisEmpr["saldoAnterior"]    = operarHorarios([$totaisEmpr["saldoAnterior"], $row["saldoAnterior"]], "+");
				$totaisEmpr["saldoPeriodo"]     = operarHorarios([$totaisEmpr["saldoPeriodo"], $row["saldoPeriodo"]], "+");
				$totaisEmpr["saldoFinal"]       = operarHorarios([$totaisEmpr["saldoFinal"], $row["saldoFinal"]], "+");
			}

			//Adicionar valores da empresa à soma total das empresas{
			if (empty($_POST["empresa"])) {
				foreach ($totaisEmpr as $key => $value) {
					$totaisEmpresas[$key] = operarHorarios([$totaisEmpresas[$key], $value], "+");
				}
				$totaisEmpresas["qtdMotoristas"] += count($motoristas);
			}
			//}

			$empresa["totais"] = $totaisEmpr;
			$empresa["qtdMotoristas"] = count($motoristas);
			$empresa["dataInicio"] = $mes->format("Y-m-01");
			$empresa["dataFim"] = $mes->format("Y-m-t");
			$empresa["percEndossado"] = ($statusEndossos["E"]) / array_sum(array_values($statusEndossos));


			file_put_contents($path."/empresa_".$empresa["empr_nb_id"].".json", json_encode($empresa));
		}

		if (empty($_POST["empresa"])) {
			$path = "./arquivos/endossos"."/".$mes->format("Y-m");
			$totaisEmpresas["dataInicio"] = $mes->format("Y-m-01");
			$totaisEmpresas["dataFim"] = $mes->format("Y-m-t");
			file_put_contents($path."/empresas.json", json_encode($totaisEmpresas));
		}

		return;
    }

	function conferirErroPonto(string $matricula, DateTime $dataPonto, int $idMacro, int $motivo = 0, string $justificativa = "", bool $bloquearJornadaAnterior = false): array{
		//Conferir se tem as informações necessárias{
			if(empty($matricula)){
				$_POST["errorFields"][] = "motorista";
				throw new Exception("Funcionário não encontrado.");
			}

			$macro = mysqli_fetch_assoc(query(
				"SELECT macr_tx_codigoInterno, macr_tx_codigoExterno, macr_tx_nome FROM macroponto
					WHERE macr_tx_status = 'ativo'
						AND macr_nb_id = {$idMacro}
					LIMIT 1;"
			));
			if(empty($macro)){
				$_POST["errorFields"][] = "idMacro";
				throw new Exception("Macro não encontrada.");
			}
		//}

		$newPonto = [
			"pont_nb_motivo" 		=> !empty($motivo)? $motivo: null,
			"pont_nb_userCadastro"	=> $_SESSION["user_nb_id"],

			"pont_tx_data" 			=> $dataPonto->format("Y-m-d H:i:s"),
			"pont_tx_dataCadastro" 	=> date("Y-m-d H:i:s"),
			"pont_tx_justificativa" => !empty($justificativa)? $justificativa: null,
			"pont_tx_matricula" 	=> $matricula,
			"pont_tx_status" 		=> "ativo",
			"pont_tx_tipo" 			=> $macro["macr_tx_codigoInterno"],
			"pont_tx_tipoOriginal" 	=> $macro["macr_tx_codigoExterno"]
		];

		$codigosJornada = ["inicio" => 1, "fim" => 2];

		$ultimoPonto = mysqli_fetch_assoc(query(
			"SELECT p.*, m.macr_tx_codigoInterno as tipo_interno
				FROM ponto p
				LEFT JOIN macroponto m ON (
					p.pont_tx_tipo = m.macr_tx_codigoInterno
					OR p.pont_tx_tipo = m.macr_nb_id
					OR p.pont_tx_tipo = m.macr_tx_codigoExterno
					OR p.pont_tx_tipoOriginal = m.macr_tx_codigoExterno
				)
				WHERE p.pont_tx_status = 'ativo'
					AND p.pont_tx_matricula = '{$matricula}'
					AND p.pont_tx_data <= STR_TO_DATE('{$dataPonto->format("Y-m-d H:i:59")}', '%Y-%m-%d %H:%i:%s')
				ORDER BY p.pont_tx_data DESC, p.pont_nb_id DESC
				LIMIT 1;"
		));

		//Confere se já tem um ponto no mesmo minuto, e adiciona aos segundos como índice de ordenação{
			if(
				!empty($ultimoPonto["pont_tx_data"]) && 
				substr($ultimoPonto["pont_tx_data"], 0, -2) == substr(strval($newPonto["pont_tx_data"]), 0, -2)
			){
				$indiceSeg = intval(substr($ultimoPonto["pont_tx_data"], -2))+1;
				$newPonto["pont_tx_data"] = substr($newPonto["pont_tx_data"], 0, -2).sprintf("%02d", $indiceSeg);
			}
		//}

		$novoTipo = intval($newPonto["pont_tx_tipo"]);
		$ultimoTipo = !empty($ultimoPonto) ? intval($ultimoPonto["tipo_interno"] ?? $ultimoPonto["pont_tx_tipo"]) : null;

		$ultPontoJornada = null;
		if($ultimoTipo !== null){
			if(in_array($ultimoTipo, $codigosJornada)){
				$ultPontoJornada = ["pont_tx_tipo" => $ultimoTipo, "pont_tx_data" => $ultimoPonto["pont_tx_data"]];
			}else{
				$ultPontoJornadaRow = mysqli_fetch_assoc(query(
					"SELECT p.pont_tx_tipo, p.pont_tx_data, m.macr_tx_codigoInterno as tipo_interno
						FROM ponto p
						LEFT JOIN macroponto m ON (
							p.pont_tx_tipo = m.macr_tx_codigoInterno
							OR p.pont_tx_tipo = m.macr_nb_id
							OR p.pont_tx_tipo = m.macr_tx_codigoExterno
							OR p.pont_tx_tipoOriginal = m.macr_tx_codigoExterno
						)
						WHERE p.pont_tx_status = 'ativo'
							AND p.pont_tx_matricula = '{$matricula}'
							AND p.pont_tx_data <= STR_TO_DATE('{$dataPonto->format("Y-m-d H:i:59")}', '%Y-%m-%d %H:%i:%s')
							AND m.macr_tx_codigoInterno IN ('{$codigosJornada["inicio"]}', '{$codigosJornada["fim"]}')
						ORDER BY p.pont_tx_data DESC, p.pont_nb_id DESC
						LIMIT 1;"
				));
				if(!empty($ultPontoJornadaRow)){
					$ultPontoJornada = [
						"pont_tx_tipo" => intval($ultPontoJornadaRow["tipo_interno"] ?? $ultPontoJornadaRow["pont_tx_tipo"]),
						"pont_tx_data" => $ultPontoJornadaRow["pont_tx_data"]
					];
				}
			}
		}

		// Regra da jornada aberta: no MESMO DIA nunca permite abrir outra jornada; a partir
		// do dia seguinte, depende do parâmetro da jornada (quando bloqueado, exige fechar a
		// anterior; quando liberado, a anterior fica aberta para ajuste do gestor).
		$jornadaAberta = !empty($ultPontoJornada) && intval($ultPontoJornada["pont_tx_tipo"]) == $codigosJornada["inicio"];
		$jornadaAbertaMesmoDia = $jornadaAberta
			&& substr(strval($ultPontoJornada["pont_tx_data"]), 0, 10) === $dataPonto->format("Y-m-d");

		if($novoTipo == $codigosJornada["inicio"] && $jornadaAberta && ($jornadaAbertaMesmoDia || $bloquearJornadaAnterior)){
			throw new Exception("Jornada aberta já existente.");
		}

		if(empty($ultPontoJornada) || ($ultimoTipo !== null && $ultimoTipo == $codigosJornada["fim"])){
			if($novoTipo != $codigosJornada["inicio"]){
				throw new Exception("Jornada aberta não encontrada.");
			}
		}else{
			if($ultimoTipo == $codigosJornada["inicio"]){
				if($novoTipo%2 == 0 && ($novoTipo != $codigosJornada["fim"])){
					throw new Exception("Intervalo aberto não encontrado.");
				}
			}elseif($ultimoTipo%2 == 1){
				if($novoTipo == $codigosJornada["fim"]){
					throw new Exception("Não é possível fechar com um intervalo aberto.");
				}
				if($novoTipo%2 == 1){
					throw new Exception("Não é possível abrir com outro intervalo aberto.");
				}
				if($novoTipo != intval($ultimoTipo)+1){
					throw new Exception("Não é possível fechar com outro intervalo aberto.");
				}
			}elseif($novoTipo%2 == 0 && $novoTipo != $codigosJornada["fim"]){
				throw new Exception("Intervalo aberto não encontrado.");
			}
		}

		return $newPonto;
	}

	function jornadaAbertaDesdePontos(array $pontos): ?string{
		for($f = count($pontos)-1; $f >= 0; $f--){
			$tipo = intval($pontos[$f]["pont_tx_tipo"]);
			if($tipo === 1 || $tipo === 2){
				return ($tipo === 1)? strval($pontos[$f]["pont_tx_data"]): null;
			}
		}
		return null;
	}

	/**
	 * Decide automaticamente o próximo tipo de registro do totem facial.
	 * Devolve ["macro" => int|null, "motivo" => string]; macro null = não registrar.
	 * Regra por QUANTIDADE de pontos da jornada aberta (a hora não decide):
	 * 1ª batida = Entrada (1); 2ª = Início Almoço (3); 3ª = Fim Almoço (4);
	 * 4ª = Fim Jornada (2). Com "Almoço pré assinalado" ligado, o funcionário faz só
	 * Entrada e Fim Jornada (o almoço é inserido no Fim Jornada). Jornada de dia anterior:
	 * abre nova (salvo quando o parâmetro exigir fechar antes). Intervalo aberto que não é
	 * almoço não é mexido (gestor ajusta).
	 */
	function proximoMacroTotem(string $matricula, DateTime $dataPonto, bool $bloquearJornadaAnterior = false, bool $almocoPreAssinalado = false): array{
		$dataSql = $dataPonto->format("Y-m-d H:i:s");

		$ultimoPonto = mysqli_fetch_assoc(query(
			"SELECT p.pont_tx_tipo, p.pont_tx_data, m.macr_tx_codigoInterno as tipo_interno
				FROM ponto p
				LEFT JOIN macroponto m ON (
					p.pont_tx_tipo = m.macr_tx_codigoInterno
					OR p.pont_tx_tipo = m.macr_nb_id
					OR p.pont_tx_tipo = m.macr_tx_codigoExterno
					OR p.pont_tx_tipoOriginal = m.macr_tx_codigoExterno
				)
				WHERE p.pont_tx_status = 'ativo'
					AND p.pont_tx_matricula = '{$matricula}'
					AND p.pont_tx_data <= STR_TO_DATE('{$dataSql}', '%Y-%m-%d %H:%i:%s')
				ORDER BY p.pont_tx_data DESC, p.pont_nb_id DESC
				LIMIT 1;"
		));
		$ultimoTipo = !empty($ultimoPonto)? intval($ultimoPonto["tipo_interno"] ?? $ultimoPonto["pont_tx_tipo"]): null;

		$ultJornada = mysqli_fetch_assoc(query(
			"SELECT p.pont_tx_tipo, p.pont_tx_data, m.macr_tx_codigoInterno as tipo_interno
				FROM ponto p
				LEFT JOIN macroponto m ON (
					p.pont_tx_tipo = m.macr_tx_codigoInterno
					OR p.pont_tx_tipo = m.macr_nb_id
					OR p.pont_tx_tipo = m.macr_tx_codigoExterno
					OR p.pont_tx_tipoOriginal = m.macr_tx_codigoExterno
				)
				WHERE p.pont_tx_status = 'ativo'
					AND p.pont_tx_matricula = '{$matricula}'
					AND p.pont_tx_data <= STR_TO_DATE('{$dataSql}', '%Y-%m-%d %H:%i:%s')
					AND m.macr_tx_codigoInterno IN ('1', '2')
				ORDER BY p.pont_tx_data DESC, p.pont_nb_id DESC
				LIMIT 1;"
		));
		$jornadaAberta = !empty($ultJornada) && intval($ultJornada["tipo_interno"] ?? $ultJornada["pont_tx_tipo"]) == 1;

		if(!$jornadaAberta){
			return ["macro" => 1, "motivo" => "sem_jornada"];
		}

		// Intervalo aberto que não é almoço (espera/descanso/repouso): não mexe.
		if($ultimoTipo !== null && $ultimoTipo > 3 && $ultimoTipo%2 == 1){
			return ["macro" => null, "motivo" => "intervalo_aberto"];
		}

		$jornadaMesmoDia = substr(strval($ultJornada["pont_tx_data"]), 0, 10) === $dataPonto->format("Y-m-d");
		if(!$jornadaMesmoDia){
			if($bloquearJornadaAnterior){
				return ["macro" => null, "motivo" => "jornada_anterior_bloqueada"];
			}
			return ["macro" => 1, "motivo" => "nova_jornada_dia_seguinte"];
		}

		// Regra por quantidade: conta os pontos da jornada aberta (inclui a entrada).
		$qtdPontos = intval(mysqli_fetch_assoc(query(
			"SELECT COUNT(*) as q FROM ponto
				WHERE pont_tx_status = 'ativo'
					AND pont_tx_matricula = '{$matricula}'
					AND pont_tx_data >= '{$ultJornada["pont_tx_data"]}'
					AND pont_tx_data <= STR_TO_DATE('{$dataSql}', '%Y-%m-%d %H:%i:%s')"
		))["q"] ?? 0);

		if($almocoPreAssinalado && $qtdPontos <= 1){
			return ["macro" => 2, "motivo" => "fim_jornada_almoco_pre"];
		}
		if($qtdPontos <= 1){
			return ["macro" => 3, "motivo" => "inicio_almoco"];
		}
		if($qtdPontos == 2){
			return ["macro" => 4, "motivo" => "fim_almoco"];
		}
		if($qtdPontos == 3){
			return ["macro" => 2, "motivo" => "fim_jornada"];
		}
		return ["macro" => null, "motivo" => "registros_alem_do_esperado"];
	}

	/**
	 * Jornada aberta de um dia anterior com exatamente 2 pontos: considera o 2º ponto como
	 * Fim de Jornada (a jornada não teve 3º ponto) para que a nova jornada abra normalmente.
	 * Devolve true quando converteu.
	 */
	function fecharJornadaDoisPontos(string $matricula, DateTime $dataPonto): bool{
		$dataSql = $dataPonto->format("Y-m-d H:i:s");

		$ultJornada = mysqli_fetch_assoc(query(
			"SELECT p.pont_tx_tipo, p.pont_tx_data, m.macr_tx_codigoInterno as tipo_interno
				FROM ponto p
				LEFT JOIN macroponto m ON (
					p.pont_tx_tipo = m.macr_tx_codigoInterno
					OR p.pont_tx_tipo = m.macr_nb_id
					OR p.pont_tx_tipo = m.macr_tx_codigoExterno
					OR p.pont_tx_tipoOriginal = m.macr_tx_codigoExterno
				)
				WHERE p.pont_tx_status = 'ativo'
					AND p.pont_tx_matricula = '{$matricula}'
					AND p.pont_tx_data <= STR_TO_DATE('{$dataSql}', '%Y-%m-%d %H:%i:%s')
					AND m.macr_tx_codigoInterno IN ('1', '2')
				ORDER BY p.pont_tx_data DESC, p.pont_nb_id DESC
				LIMIT 1;"
		));
		$jornadaAberta = !empty($ultJornada) && intval($ultJornada["tipo_interno"] ?? $ultJornada["pont_tx_tipo"]) == 1;
		if(!$jornadaAberta){ return false; }

		$inicioJornada = $ultJornada["pont_tx_data"];
		if(substr(strval($inicioJornada), 0, 10) === $dataPonto->format("Y-m-d")){ return false; }

		$pontos = mysqli_fetch_all(query(
			"SELECT pont_nb_id, pont_tx_tipo FROM ponto
				WHERE pont_tx_status = 'ativo'
					AND pont_tx_matricula = '{$matricula}'
					AND pont_tx_data >= '{$inicioJornada}'
					AND pont_tx_data <= STR_TO_DATE('{$dataSql}', '%Y-%m-%d %H:%i:%s')
				ORDER BY pont_tx_data ASC, pont_nb_id ASC;"
		), MYSQLI_ASSOC);
		if(count($pontos) != 2){ return false; }

		$macroFim = mysqli_fetch_assoc(query(
			"SELECT macr_tx_codigoInterno, macr_tx_codigoExterno FROM macroponto
				WHERE macr_tx_status = 'ativo'
					AND macr_tx_codigoInterno = 2
				LIMIT 1;"
		));
		if(empty($macroFim)){ return false; }

		$segundoPonto = $pontos[1];
		query(
			"UPDATE ponto
				SET pont_tx_tipo = '{$macroFim["macr_tx_codigoInterno"]}',
					pont_tx_tipoOriginal = '{$macroFim["macr_tx_codigoExterno"]}',
					pont_tx_justificativa = 'Fechamento automático: jornada com 2 pontos (sem 3º ponto).'
				WHERE pont_nb_id = ".intval($segundoPonto["pont_nb_id"])
		);
		return true;
	}

	function dateTimeToSecs(DateTime $dateTime): int{
		$baseDate = DateTime::createFromFormat("Y-m-d H:i:s", "1970-01-01 00:00:00");
    	$res = date_diff($dateTime, $baseDate);
        $res = 
        	($res->invert? 1:-1)*
			(
				$res->days*24*60*60+
				$res->h*60*60+
				$res->i*60+
				$res->s
			);
        return $res;
    }

	function diaDetalhePonto(array $motorista, string $data, array $pontosDia = [], $jornadaPrevista = "", $stringFeriado = ""): array{

		//Variáveis necessárias
		query(
			"SET @dataInicioBusca = (
				SELECT pont_tx_data FROM ponto
					WHERE pont_tx_status = 'ativo'
						AND pont_tx_matricula = '{$motorista["enti_tx_matricula"]}'
						AND pont_tx_data BETWEEN '{$data} 00:00:00' AND '{$data} 23:59:59'
						AND pont_tx_tipo = '1'
					ORDER BY pont_tx_data ASC
					LIMIT 1
			);"
		);

		if(empty($pontosDia)){
			$pontosDia = mysqli_fetch_all(query(
				"SELECT * FROM ponto
					WHERE pont_tx_status = 'ativo'
						AND pont_tx_matricula = '{$motorista["enti_tx_matricula"]}'
						AND pont_tx_data < '{$data} 23:59:59' 
						AND IF(@dataInicioBusca IS NOT NULL, pont_tx_data >= @dataInicioBusca, 0)
					ORDER BY pont_tx_data ASC, pont_nb_id ASC;"

			), MYSQLI_ASSOC);
		}
		setlocale(LC_ALL, "pt_BR.utf8");

		$aRetorno = [
			"data" 					=> data($data),
			"diaSemana" 			=> strtoupper(substr(str_replace("á", "a", pegarDiaSemana($data)), 0, 3)),
			"inicioJornada" 		=> [],
			"inicioRefeicao" 		=> [],
			"fimRefeicao" 			=> [],
			"fimJornada" 			=> [],
			"diffRefeicao" 			=> "00:00",
			"diffDescanso" 			=> "00:00",
			"diffJornada" 			=> "00:00",
			"jornadaPrevista" 		=> "00:00",
			"diffJornadaEfetiva" 	=> "00:00",
			"intersticio" 			=> "00:00",
			"he50" 					=> "00:00",
			"he100" 				=> "00:00",
			"adicionalNoturno" 		=> "00:00",
			"diffSaldo" 			=> "00:00",
			"inicioEscala" 			=> "00:00",
			"fimEscala" 			=> "00:00"
		];

		if(!empty($motorista["enti_tx_ocupacao"]) && in_array($motorista["enti_tx_ocupacao"], ["Ajudante", "Motorista"])){
			$aRetorno = array_merge($aRetorno, [
				"diffEspera" 			=> "00:00",
				"diffRepouso" 			=> "00:00",
				"maximoDirecaoContinua" => "00:00",
				"esperaIndenizada" 		=> "00:00"
			]);

			$aRetorno = reordenarArrayPorChaves($aRetorno, [
				"data",
				"diaSemana",
				"inicioJornada",
				"inicioRefeicao",
				"fimRefeicao",
				"fimJornada",
				"diffRefeicao",
				"diffEspera",
				"diffDescanso",
				"diffRepouso",
				"diffJornada",
				"jornadaPrevista",
				"diffJornadaEfetiva",
				"maximoDirecaoContinua",
				"intersticio",
				"he50",
				"he100",
				"adicionalNoturno",
				"esperaIndenizada",
				"diffSaldo",
				"inicioEscala",
				"fimEscala"
			]);
		}
		if(empty($motorista["enti_nb_parametro"]) && !empty($motorista["empr_nb_parametro"])){
			$motorista["enti_nb_parametro"] = $motorista["empr_nb_parametro"];
			$parametroEmpresa = mysqli_fetch_assoc(query(
				"SELECT * FROM parametro
					LEFT JOIN escala ON para_nb_id = esca_nb_parametro
					WHERE para_nb_id = {$motorista["empr_nb_parametro"]}
					LIMIT 1;"
			));
			if(!empty($parametroEmpresa)){
				$motorista = array_merge($motorista, $parametroEmpresa);
				$motorista["enti_tx_jornadaSabado"] = $motorista["para_tx_jornadaSabado"];
				$motorista["enti_tx_jornadaSemanal"] = $motorista["para_tx_jornadaSemanal"];
				$motorista["enti_tx_percHESemanal"] = $motorista["para_tx_percHESemanal"];
				$motorista["enti_tx_percHEEx"] = $motorista["para_tx_percHEEx"];
			}
		}

		$parametro = null;
		if(!empty($motorista["enti_nb_parametro"])){
			$parametro = mysqli_fetch_assoc(query(
				"SELECT * FROM parametro
					LEFT JOIN escala ON para_nb_id = esca_nb_parametro
					WHERE para_nb_id = {$motorista["enti_nb_parametro"]}
					LIMIT 1;"
			));
			if(!empty($parametro) && $parametro["para_tx_tipo"] == "escala"){
				$parametro["diasEscala"] = mysqli_fetch_all(query(
					"SELECT * FROM escala_dia 
						WHERE esca_nb_escala = '{$parametro["esca_nb_id"]}'
						ORDER BY esca_nb_numeroDia ASC;"
				), MYSQLI_ASSOC);
			}
		}
		if(!empty($parametro)){
			$motorista = array_merge($motorista, $parametro);
		}
		
		//Organizar array com tipos de ponto{
			$registros = [
				null,
				"inicioJornada" 	=> [],
				"fimJornada" 		=> [],
				"inicioRefeicao" 	=> [],
				"fimRefeicao" 		=> [],
				"inicioEspera" 		=> [],
				"fimEspera" 		=> [],
				"inicioDescanso" 	=> [],
				"fimDescanso" 		=> [],
				"inicioRepouso" 	=> [],
				"fimRepouso" 		=> [],
				"inicioRepousoEmb" 	=> [],
				"fimRepousoEmb" 	=> []
			];
			$tipos = array_keys($registros);
		//}

		//JORNADA PREVISTA{
			//Consultar feriados do dia{
				$stringFeriado = getFeriados($motorista, $data);
				if(!empty($stringFeriado)){
					$iconeFeriado = " <a><i style='color:green;' title='{$stringFeriado}' class='color_green fa fa-info-circle'></i></a>";
					$aRetorno["diaSemana"] .= $iconeFeriado;
				}

				/* Horas/Dia: domingo ou feriado são facultativos quando o campo está
				   preenchido. Na Escala o mesmo campo vale para os dias do ciclo
				   marcados como DSR (qualquer dia da semana) e para feriados
				   aplicáveis; a condição final da Escala é montada abaixo, depois
				   de resolver a escala do dia e o tratamento de feriado. */
				$ehDomingoFeriadoFacultativo = (
					($motorista["para_tx_tipo"] ?? "") === "horas_por_dia"
					&& !empty($motorista["para_tx_jornadaDomingoFacultativo"])
					&& (date("w", strtotime($data)) == "0" || !empty($stringFeriado))
				);
			//}

			$temTabelaUserAbono = tabelaExiste('user');
			$sqlAbonos = "SELECT abono.*, motivo.*";
			if ($temTabelaUserAbono) {
				$sqlAbonos .= ", user.user_tx_login";
			} else {
				$sqlAbonos .= ", '—' AS user_tx_login";
			}
			$sqlAbonos .= " FROM abono, motivo";
			if ($temTabelaUserAbono) {
				$sqlAbonos .= ", user";
			}
			$sqlAbonos .= " WHERE abon_tx_status = 'ativo'";
			if ($temTabelaUserAbono) {
				$sqlAbonos .= " AND abon_nb_userCadastro = user_nb_id";
			}
			$sqlAbonos .= " AND abon_tx_matricula = '{$motorista["enti_tx_matricula"]}'
						AND abon_tx_data = '{$data}'
						AND abon_nb_motivo = moti_nb_id
					ORDER BY abon_nb_id DESC
					LIMIT 1;";
			$abonos = mysqli_fetch_assoc(query($sqlAbonos));

			$ferias = mysqli_fetch_assoc(query(
				"SELECT feri_tx_dataInicio, feri_tx_dataFim FROM ferias
					WHERE feri_tx_status = 'ativo'
						AND feri_nb_entidade = '{$motorista["enti_nb_id"]}'
						AND '{$data}' BETWEEN feri_tx_dataInicio AND feri_tx_dataFim
					LIMIT 1;"
			));
			$infoFerias = "";

			//TROCA DE TURNO APROVADA{
				// A troca aprovada substitui a previsao do dia: quem trabalha assume a escala do colega
				// e quem foi substituido fica com previsao 00:00 (sem gerar falta/saldo negativo).
				$trocaTurnoDia = null;
				if(empty($ferias) && !empty($motorista["enti_nb_id"]) && function_exists("tt_jornadaTrocaDia")){
					$trocaTurnoDia = tt_jornadaTrocaDia(intval($motorista["enti_nb_id"]), $data);
				}
				if(!empty($trocaTurnoDia)){
					$nomeOrigemTroca = ($trocaTurnoDia["origem_nome"] !== "")? $trocaTurnoDia["origem_nome"]: "colega";
					if($trocaTurnoDia["modo"] == "folga"){
						$tituloTroca = "Turno coberto por {$nomeOrigemTroca} (troca de turno #{$trocaTurnoDia["solicitacao"]})";
					}else{
						$tituloTroca = "Trabalhando a escala de {$nomeOrigemTroca} (troca de turno #{$trocaTurnoDia["solicitacao"]})";
					}
					$aRetorno["diaSemana"] .= " <a><i style='color:#3c8dbc;' title='".htmlspecialchars($tituloTroca, ENT_QUOTES, "UTF-8")."' class='fa fa-exchange'></i></a>";
				}
			//}

			if(!empty($ferias)){
				$jornadaPrevistaOriginal = "00:00";
			}elseif(!empty($trocaTurnoDia) && $trocaTurnoDia["modo"] == "folga"){
				$jornadaPrevistaOriginal = "00:00";
				$aRetorno["inicioEscala"] = "00:00";
				$aRetorno["fimEscala"] = "00:00";
			}elseif(!empty($trocaTurnoDia) && $trocaTurnoDia["modo"] == "trabalha"){
				$aRetorno["inicioEscala"] = $trocaTurnoDia["inicio"];
				$aRetorno["fimEscala"] = $trocaTurnoDia["fim"];
				$jornadaPrevistaOriginal = $trocaTurnoDia["jornada"];
			}elseif($motorista["para_tx_tipo"] == "horas_por_dia"){
				if(date("w", strtotime($data)) == "6"){
					$jornadaPrevistaOriginal = $motorista["enti_tx_jornadaSabado"];
				}elseif(date("w", strtotime($data)) == "0"){
					/* Domingo em "horas por dia" nao tem jornada prevista. O facultativo e
					   aplicado depois, no trecho do $ehDomingoFeriadoFacultativo, por isso
					   aqui fica 00:00 mesmo. */
					$jornadaPrevistaOriginal = "00:00";
				}else{
					$jornadaPrevistaOriginal = $motorista["enti_tx_jornadaSemanal"];
				}
			}elseif($motorista["para_tx_tipo"] == "escala"){
			$diaDoCiclo = diaSemanaDiaDoCiclo($motorista, $data);
			
			$diaEscala = null;
			foreach ($motorista["diasEscala"] as $d) {
				if ($d["esca_nb_numeroDia"] == $diaDoCiclo) {
					$diaEscala = $d;
					break;
				}
			}

			$horaInicio = ($diaEscala && !empty($diaEscala["esca_tx_horaInicio"])) ? $diaEscala["esca_tx_horaInicio"] : "00:00";
			$horaFim = ($diaEscala && !empty($diaEscala["esca_tx_horaFim"])) ? $diaEscala["esca_tx_horaFim"] : "00:00";
			$intervalo = ($diaEscala && !empty($diaEscala["esca_tx_intervaloInterno"])) ? $diaEscala["esca_tx_intervaloInterno"] : "00:00";

			$aRetorno["inicioEscala"] = $horaInicio;
			$aRetorno["fimEscala"] = $horaFim;

			/* escalaDiaJornadaPrevista() usa esca_tx_jornadaPrevista quando
			   preenchida (jornada sem horário fixo) e, quando vazia, mantém
			   fim − início − intervalo. */
			$jornadaPrevistaOriginal = escalaDiaJornadaPrevista($diaEscala ?? []);
			}

			//MODIFICACAO: Escala em dia de feriado deve considerar jornada normal
			// Se o parâmetro "abonarFeriadoEscala" estiver ativo, feriado zera a jornada mesmo na escala
			$abonarFeriadoEscala = (!empty($motorista["para_tx_abonarFeriadoEscala"]) && $motorista["para_tx_abonarFeriadoEscala"] === "sim");
			$ignorarFeriadoEscala = ($motorista["para_tx_tipo"] == "escala" && $jornadaPrevistaOriginal != "00:00" && !$abonarFeriadoEscala);

			/* Escala: o DSR/Feriado (facultativo) vale quando o dia do ciclo
			   está marcado como DSR sem jornada própria, ou quando é feriado
			   que não foi ignorado (feriado em folga/DSR ou feriado em dia
			   escalado com abonarFeriadoEscala = sim). Feriado em dia escalado
			   com a CCT tratando a escala como regime próprio continua sendo
			   dia normal. Sunday escalado como dia de trabalho também é normal. */
			if (($motorista["para_tx_tipo"] ?? "") === "escala") {
				$ehDsrEscalaDia = !empty($diaEscala) && (($diaEscala["esca_tx_ehDsr"] ?? "nao") === "sim");
				$ehDomingoFeriadoFacultativo = (
					empty($ferias)
					&& empty($trocaTurnoDia)
					&& !empty($motorista["para_tx_jornadaDomingoFacultativo"])
					&& (
						($ehDsrEscalaDia && $jornadaPrevistaOriginal == "00:00")
						|| (!empty($stringFeriado) && !$ignorarFeriadoEscala)
					)
				);
			}

			$jornadaPrevista = calcularJornadaPrevista($jornadaPrevistaOriginal, (!empty($stringFeriado) && !$ignorarFeriadoEscala), ($abonos["abon_tx_abono"]?? null));
			$aRetorno["jornadaPrevista"] = $jornadaPrevista;

			/* O valor limpo, sem HTML, para quem precisa COMPARAR ou CONTAR.
			   O $aRetorno["jornadaPrevista"] e de tela: logo abaixo ele ganha o
			   icone de ferias ou o de abono grudado na frente, e vira algo como
			   "<a><i ...></i></a>&nbsp; 00:00". Quem comparava esse campo com
			   "00:00" dava falso justamente no dia abonado - o dia de feriado ou
			   folga em que a pessoa trabalhou - e as horas iam para a faixa de
			   50% em vez da extraordinaria. */
			$jornadaPrevistaNum = $jornadaPrevista;

			if(!empty($ferias)){
				$aRetorno["jornadaPrevista"] = "00:00".$infoFerias;
				$jornadaPrevistaNum = "00:00";
			}
			if(!empty($abonos)){
				$warning = 
					"<a><i style='color:green;' title="
							."'Jornada Original: {$jornadaPrevistaOriginal}\n"
							."{$abonos["moti_tx_tipo"]}: {$abonos["abon_tx_abono"]}\n"
							."Motivo: {$abonos["moti_tx_nome"]}\n"
							."Justificativa: {$abonos["abon_tx_descricao"]}\n\n"
							."Registro efetuado por {$abonos["user_tx_login"]} em ".data($abonos["abon_tx_dataCadastro"], 1)."'"
						." class='fa fa-info-circle'></i>"
					."</a>&nbsp;"
				;
				$aRetorno["jornadaPrevista"] = $warning." ".$aRetorno["jornadaPrevista"];
			}

		//}


		//CASO NÃO HAJA PONTOS{
			if(empty($pontosDia)){
				$aRetorno["diffSaldo"] = getSaldoDiario($jornadaPrevista, "00:00");

				if($ehDomingoFeriadoFacultativo){
					/* Dia facultativo SEM batida: nada e previsto, e por isso o saldo do
					   dia fica zerado em vez de acusar falta. Com batida o previsto passa
					   a ser a jornada facultativa - a coluna muda porque o caso e outro,
					   e o titulo passa a dizer isso em vez de deixar a duvida. */
					$aRetorno["jornadaPrevista"] = "00:00 <a><i style='color:green;' title='Facultativo: sem jornada registrada, nada e previsto. Havendo jornada, a prevista passa a ser {$motorista["para_tx_jornadaDomingoFacultativo"]}.' class='color_green fa fa-info-circle'></i></a>";
				}

				if(
					strip_tags($aRetorno["jornadaPrevista"]) != "00:00"
					&& empty($abonos)
					&& !$ehDomingoFeriadoFacultativo
				){
					$aRetorno["inicioJornada"][] = "<a><i style='color:red;' title='Batida início de jornada não registrada!' class='color_red fa fa-warning'></i></a>";
				}

				//Converter array em string{
					foreach($aRetorno as $key => &$value){
						if(is_array($value)){
							$value = implode(" ", $value);
						}
					}
				//}

				return $aRetorno;
			}
		//}

		if($ehDomingoFeriadoFacultativo){
			$aRetorno["jornadaPrevista"] = "{$motorista["para_tx_jornadaDomingoFacultativo"]} <a><i style='color:green;' title='Facultativo: houve jornada registrada, entao a prevista do dia e {$motorista["para_tx_jornadaDomingoFacultativo"]}. Sem jornada registrada seria 00:00.' class='color_green fa fa-info-circle'></i></a>";
			$jornadaPrevistaNum = strval($motorista["para_tx_jornadaDomingoFacultativo"]);
		}


		if(count($pontosDia) > 0 && $pontosDia[count($pontosDia)-1]["pont_tx_tipo"] != "2"){//Se o último registro do dia != fim de jornada, significa que há uma jornada aberta que seguiu para os dias seguintes
			query(
				"SET @dataProxFim = (
					SELECT pont_tx_data FROM ponto
						JOIN macroponto ON ponto.pont_tx_tipo = macroponto.macr_nb_id
						WHERE pont_tx_status = 'ativo'
							AND pont_tx_matricula = '{$motorista["enti_tx_matricula"]}'
							AND pont_tx_data > '{$data} 23:59:59'
							AND pont_tx_tipo IN ('1', '2')
						ORDER BY pont_tx_data ASC
						LIMIT 1
				);"
			);
			$pontosDiaSeguinte = mysqli_fetch_all(query(
				"SELECT macroponto.macr_tx_nome, ponto.* FROM ponto
					JOIN macroponto ON ponto.pont_tx_tipo = macroponto.macr_nb_id
					WHERE pont_tx_status = 'ativo'
						AND pont_tx_matricula = '{$motorista["enti_tx_matricula"]}'
						AND pont_tx_data > '{$data} 23:59:59'
						AND IF(@dataProxFim IS NOT NULL, pont_tx_data <= @dataProxFim, 0)
					ORDER BY pont_tx_data ASC;"
			), MYSQLI_ASSOC);
			foreach($pontosDiaSeguinte as $pontoDiaSeguinte){
				//Não pega os pontos do dia seguinte caso tenha um início de jornada sem ter fechado o anterior. Isso impede dos mesmos pontos ficarem repetidos em dois dias distintos.
				if($pontoDiaSeguinte["pont_tx_tipo"] == "1"){
					$pontosDiaSeguinte = [];
					break;
				}
			}
			$pontosDia = array_merge($pontosDia, $pontosDiaSeguinte);
		}
		foreach($pontosDia as $ponto){
			$registros[$tipos[$ponto["pont_tx_tipo"]]][] = $ponto["pont_tx_data"];
		}

		
		$registros["jornadaCompleto"] = organizarIntervalos($data, $registros["inicioJornada"], $registros["fimJornada"]);
		
		$diffJornada = "00:00";
		if(!empty($registros["inicioJornada"][0])){
			$diffJornada = date_diff(
				new DateTime(substr($registros["inicioJornada"][0], 0, strpos($registros["inicioJornada"][0], " "))." 00:00:00"), 
				$registros["jornadaCompleto"]["totalIntervalo"]
			);
			$diffJornada = formatToTime($diffJornada->days*24+$diffJornada->h, $diffJornada->i);
		}
		$aRetorno["diffJornada"] = $registros["jornadaCompleto"]["icone"]." ".$diffJornada;

		//IGNORAR INTERVALOS E CAMPOS{
			$intervalosIgnoradosPorFuncionario = ["espera", "repouso"];
			foreach(["refeicao", "espera", "descanso", "repouso"] as $campo){
				if($motorista["enti_tx_ocupacao"] == "Funcionário" && in_array($campo, $intervalosIgnoradosPorFuncionario)){
					$registros[$campo."Completo"] = organizarIntervalos($data, [], []);
					continue;
				}
				
				if(!parametroIgnoraCampo($motorista, $campo)){
					$registros[$campo."Completo"] = organizarIntervalos($data, $registros["inicio".ucfirst($campo)], $registros["fim".ucfirst($campo)]);
				}else{
					$registros[$campo."Completo"] = organizarIntervalos($data, [], []);
				}
			}
		//}
		
		//REPOUSO POR ESPERA{
			/* Com o parâmetro "Não converter espera acima de 2h em repouso" marcado e o
			   ADI 5322 habilitado, a espera continua como espera no espelho — inclusive
			   a que passar de 2h, mesmo com o Acordo Sindical ativo. Desmarcado (padrão),
			   vale a regra normal. */
			$manterEsperaComoEspera = (($motorista["para_tx_adi5322"] ?? "nao") === "sim"
				&& ($motorista["para_tx_naoConverterEsperaEmRepouso"] ?? "nao") === "sim");

			if(in_array($motorista["enti_tx_ocupacao"], ["Ajudante", "Motorista"]) && !$manterEsperaComoEspera){
				$repousosPorEspera = [
					"pares" => [],
					"totalIntervalo" => new DateTime("{$data} 00:00:00"),
					"icone" => ""
				];

				//Passar esperas > 02:00 para repouso{
					foreach($registros["esperaCompleto"]["pares"] as $key => $parEspera){
						if(!empty($parEspera["intervalo"]) && operarHorarios([$parEspera["intervalo"], "02:01"], "-")[0] != "-"){//Se $intervalo - 02:01 der um valor positivo, significa que $intervalo > 02:00
							$repousosPorEspera["pares"][] = $parEspera;
							unset($registros["esperaCompleto"]["pares"][$key]);
							$modifyParam = explode(":", $parEspera["intervalo"]);
							$registros["esperaCompleto"]["totalIntervalo"]->modify("-{$modifyParam[0]} hours -{$modifyParam[1]} minutes");
							$registros["repousoCompleto"]["totalIntervalo"]->modify("+{$modifyParam[0]} hours +{$modifyParam[1]} minutes");
						}
					}
				//}
				
				if(!empty($repousosPorEspera["pares"])){
					$totalIntervalo = "00:00";
					foreach($repousosPorEspera["pares"] as $par){
						$totalIntervalo = operarHorarios([$totalIntervalo, $par["intervalo"]], "+");
					}
					$modifyParam = explode(":", $totalIntervalo);
					$repousosPorEspera["totalIntervalo"] = $repousosPorEspera["totalIntervalo"]->modify("{$modifyParam[0]} hours {$modifyParam[1]} minutes");
					$repousosPorEspera["icone"] = montarIconeIntervalo($repousosPorEspera["pares"], "color_greenLight fa fa-info-circle", "#00ff00");
					$registros["repousoPorEspera"] = $repousosPorEspera;
					
					//Adicionar os pares em $registros["repousoCompleto"]["pares"]
					$registros["repousoCompleto"]["pares"] = array_merge($registros["repousoCompleto"]["pares"], $repousosPorEspera["pares"]);
					
					$inicios = [];
					foreach($registros["repousoCompleto"]["pares"] as $par){
						$inicios[] = $par["inicio"];
					}
					//Ordenar os pares
					array_multisort($inicios, SORT_ASC, $registros["repousoCompleto"]["pares"]);

					//Adicionar ícone de repouso por espera no início de $registros["repousoCompleto"]["icone"]
					$registros["repousoCompleto"]["icone"] = $repousosPorEspera["icone"]." ".$registros["repousoCompleto"]["icone"];
					
				}else{
					$registros["repousoPorEspera"] = organizarIntervalos($data, [], []);
				}
			}else{
				$registros["repousoPorEspera"] = organizarIntervalos($data, [], []);
			}
		//}
		
		//Converter os totalIntervalo de DateTime para string{
			$totaisKeys = ["refeicaoCompleto", "descansoCompleto", "repousoCompleto", "esperaCompleto", "repousoPorEspera"];
			foreach($totaisKeys as $campo){
				$temp = date_diff(new DateTime("{$data} 00:00:00"), $registros[$campo]["totalIntervalo"]);
				$temp = formatToTime($temp->days*24+$temp->h, $temp->i);
				$registros[$campo]["totalIntervalo"] = $temp;
			}
		//}

		$aRetorno["diffRefeicao"] = $registros["refeicaoCompleto"]["icone"]." ".$registros["refeicaoCompleto"]["totalIntervalo"];
		$aRetorno["diffDescanso"] = $registros["descansoCompleto"]["icone"]." ".$registros["descansoCompleto"]["totalIntervalo"];
		
		if(in_array($motorista["enti_tx_ocupacao"], ["Ajudante", "Motorista"])){
			$aRetorno["diffEspera"]   = $registros["esperaCompleto"]["icone"]." ".$registros["esperaCompleto"]["totalIntervalo"];
			$aRetorno["diffRepouso"]  = $registros["repousoCompleto"]["icone"]." ".$registros["repousoCompleto"]["totalIntervalo"];
		}

		//JORNADA EFETIVA{
			if(is_string($registros["jornadaCompleto"]["totalIntervalo"])){
				$jornadaIntervalo = new DateTime($data." 00:00");
			}else{
				$jornadaIntervalo = $registros["jornadaCompleto"]["totalIntervalo"];
			}

			$totalNaoJornada = [
				$registros["refeicaoCompleto"]["totalIntervalo"]
			];

			/* ── O que sai da jornada para dar a jornada efetiva ───────────────
			   Isto eram dois caminhos: um para quem tinha "Ignorar campos"
			   preenchido e outro para quem nao tinha. So o segundo consultava a
			   ADI 5322, entao marcar qualquer caixa ali - inclusive so o MDC -
			   desligava a ADI, mudava a jornada efetiva e portanto o saldo diario,
			   que e o numero que o endosso paga depois. Agora e um caminho so e
			   cada campo responde ao seu proprio motivo. */
			foreach(["espera", "descanso", "repouso"/*, "repousoEmbarcado"*/] as $campo){
				if(parametroIgnoraCampo($motorista, $campo)){
					continue;
				}
				/* ADI 5322: com a tese aplicada a espera conta como jornada, logo
				   nao e descontada dela. */
				if($campo === "espera" && ($motorista["para_tx_adi5322"] ?? "nao") !== "nao"){
					continue;
				}
				$totalNaoJornada[] = $registros[$campo."Completo"]["totalIntervalo"];
			}

			
			
			if(!empty($registros["inicioJornada"][0])){
				$value = new DateTime("{$data} 00:00:00");
				for($f = 0; $f < count($totalNaoJornada); $f++){
					$modifyParam = explode(":", $totalNaoJornada[$f]);
					$value = $value->modify("{$modifyParam[0]} hours {$modifyParam[1]} minutes");
				}
				$totalNaoJornada = $value;
			}else{
				$totalNaoJornada = new DateTime("{$data} 00:00:00");
			}

			$jornadaEfetiva = $totalNaoJornada->diff($jornadaIntervalo);
			$jornadaEfetiva = formatToTime($jornadaEfetiva->days*24+$jornadaEfetiva->h, $jornadaEfetiva->i);

			/* Com Acordo Sindical vigente o limite da jornada efetiva e 12:00; sem
			   acordo, ou com acordo vencido, e 10:00. O vencimento nao era
			   conferido: "Fim do Acordo" e obrigatorio na tela e nenhum calculo o
			   lia, entao acordo vencido valia para sempre. Isto muda marcacao de
			   nao conformidade, nao muda hora paga. */
			$limiteJorEfetiva = parametroAcordoVigente($motorista, $data)? "12:00": "10:00";
			$aRetorno["diffJornadaEfetiva"] = verificaLimiteTempo($jornadaEfetiva, $limiteJorEfetiva);

			//LEMBRETE DE JORNADA (apenas sinal visual; não é não conformidade){
				/* Quando a flag está ligada, mostra um sino no espelho ao atingir o tempo
				   escolhido, desde que ainda não tenha estourado o limite máximo. As opções
				   válidas dependem do Acordo Sindical e são validadas aqui também, para o
				   caso de o parâmetro ter sido alterado fora da tela. */
				$lembreteJornadaAtivo = (($motorista["para_tx_lembreteJornada"] ?? "nao") === "sim");
				$lembreteJornadaTempo = strval($motorista["para_tx_lembreteJornadaTempo"] ?? "");
				$opcoesLembreteJornada = (parametroAcordoVigente($motorista, $data)
					? ["10:00", "10:30", "11:00", "11:30"]
					: ["09:00", "09:30"]);

				if($lembreteJornadaAtivo && in_array($lembreteJornadaTempo, $opcoesLembreteJornada, true)){
					$atingiuLembrete = (operarHorarios([$jornadaEfetiva, $lembreteJornadaTempo], "-")[0] != "-");
					$excedeuLimite = (strpos($aRetorno["diffJornadaEfetiva"], "fa-warning") !== false);
					if($atingiuLembrete && !$excedeuLimite){
						$aRetorno["diffJornadaEfetiva"] =
							"<a><i style='color:#2563eb;' title='Lembrete: jornada efetiva de {$jornadaEfetiva} atingiu {$lembreteJornadaTempo}, próxima do limite de {$limiteJorEfetiva}.' class='fa fa-bell-o'></i></a>&nbsp;"
							.$aRetorno["diffJornadaEfetiva"];
					}
				}
			//}
		//}

		//CÁLCULO DE INTERSTÍCIO{
			if(!empty($registros["inicioJornada"])){

				$ultimoFimJornada = mysqli_fetch_array(query(
					"SELECT pont_tx_data FROM ponto
						WHERE pont_tx_status = 'ativo'
							AND pont_tx_tipo = 2
							AND pont_tx_matricula = '{$motorista["enti_tx_matricula"]}'
							AND pont_tx_data < '{$registros["inicioJornada"][0]}'
						ORDER BY pont_tx_data DESC
						LIMIT 1;"
				), MYSQLI_BOTH);
				if(!empty($ultimoFimJornada)){
					$ultimoFimJornada = DateTime::createFromFormat("Y-m-d H:i:s", $ultimoFimJornada[0]);
					
					$intersticioDiario = (new DateTime($registros["inicioJornada"][0]))->diff($ultimoFimJornada);
					
					// Obter a diferença total em minutos
					$intersticioDiario = (
						$intersticioDiario->days*60*24+
						$intersticioDiario->h*60+
						$intersticioDiario->i
					);
					
					// Calcular as horas e minutos
					
					$intersticioDiario = sprintf("%02d:%02d", floor($intersticioDiario / 60), $intersticioDiario % 60); // Formatar a string no formato H:I
					$totalIntersticio = operarHorarios([$intersticioDiario, $totalNaoJornada->format("H:i")], "+");

					$icone = "";
					$interMinimo = "08:00";   // mínimo ininterrupto
					$interTotal  = "11:00";   // mínimo total (com intervalos do dia)
					if($motorista["para_tx_adi5322"] == "sim" && operarHorarios([$intersticioDiario, "11:00"], "-")[0] == "-"){
						$interMinimo = "11:00";
					}

					// Viola se o descanso ininterrupto for menor que o mínimo exigido
					$violaIninterrupto = operarHorarios([$intersticioDiario, $interMinimo], "-")[0] == "-";
					// Viola se o interstício total (ininterrupto + intervalos do dia) não atingir 11h
					$violaTotal = operarHorarios([$totalIntersticio, $interTotal], "-")[0] == "-";

					if($violaIninterrupto || $violaTotal){
						$mensagens = [];

						if($violaIninterrupto){
							$restante = operarHorarios([$interMinimo, $intersticioDiario], "-");
							$msg = "Interstício Mínimo de {$interMinimo} ininterruptos não respeitado, faltaram {$restante}.";
							if(operarHorarios([$totalIntersticio, $interMinimo], "-")[0] != "-"){
								$msg .= "\nInterstício remanescente compensado com intervalos do dia (".$totalNaoJornada->format("H:i").").";
							}
							$mensagens[] = $msg;
						}

						if($violaTotal){
							$restanteTotal = operarHorarios([$interTotal, $totalIntersticio], "-");
							$mensagens[] = "Interstício total de {$interTotal} não respeitado, faltaram {$restanteTotal}.";
						}

						$title = implode("\n", $mensagens);
						$icone .= "<a><i style='color:red;' title='{$title}' class='color_red fa fa-warning'></i></a>";
					}
					unset($restante, $restanteTotal);

					$aRetorno["intersticio"] = $icone." ".$totalIntersticio;
				}else{
					$aRetorno["intersticio"] = "00:00";
				}
			}
		//}

		//CALCULO SALDO DIÁRIO{
			$aRetorno["diffSaldo"] = getSaldoDiario($jornadaPrevista, $jornadaEfetiva);

			if($ehDomingoFeriadoFacultativo){
				if($aRetorno["diffSaldo"][0] == "-"){
					$aRetorno["diffSaldo"] = "00:00";
				}
			}
		//}

		//CALCULO ESPERA INDENIZADA{
			if(in_array($motorista["enti_tx_ocupacao"], ["Ajudante", "Motorista"])){
				if($motorista["para_tx_adi5322"] == "sim"){
					$aRetorno["esperaIndenizada"] = "00:00";
				}else{
					$intervaloEsp = somarHorarios([$registros["esperaCompleto"]["totalIntervalo"], $registros["repousoPorEspera"]["totalIntervalo"]]);
					$indenizarEspera = operarHorarios([$intervaloEsp, "02:00"], "-")[0] != '-';
					//Compensar com o intervalo de espera caso o saldo diário esteja negativo{
						if($aRetorno["diffSaldo"][0] == "-"){
							/* Transfere o menor entre a espera disponivel e o deficit do dia.
							   Era comparado como texto: "9:00" > "10:00" da verdadeiro em texto
							   e falso em tempo. */
							$deficitDia = substr($aRetorno["diffSaldo"], 1);
							$transferir = (endossoMinutos($intervaloEsp) > endossoMinutos($deficitDia))
								? $deficitDia
								: $intervaloEsp;
							$intervaloEsp = operarHorarios([$intervaloEsp, $transferir], "-");
							$aRetorno["diffSaldo"] = operarHorarios([$aRetorno["diffSaldo"], $transferir], "+");
						}
					//}
	
					if($indenizarEspera){
						$aRetorno["esperaIndenizada"] = $intervaloEsp;
					}
				}
			}
		//}

		//INICIO ADICIONAL NOTURNO{
			// if($ehDomingoFeriadoFacultativo){
			// 	$aRetorno["adicionalNoturno"] = "00:00";
			// }else{
			// }
			$aRetorno["adicionalNoturno"] = calcularAdicNot($registros);

			// Failsafe: se a chave não existir, buscar diretamente no banco para garantir
			if(!isset($motorista['para_tx_pagarAdicNoturno']) && !empty($motorista['enti_nb_parametro'])){
				$paramCheck = mysqli_fetch_assoc(query("SELECT para_tx_pagarAdicNoturno FROM parametro WHERE para_nb_id = {$motorista['enti_nb_parametro']} LIMIT 1"));
				if($paramCheck){
					$motorista['para_tx_pagarAdicNoturno'] = $paramCheck['para_tx_pagarAdicNoturno'];
				}
			}

			// Se o parâmetro definir que não deve pagar adicional noturno (ex: regra de CCT para troca de turno), zera o valor.
			if(isset($motorista['para_tx_pagarAdicNoturno']) && trim($motorista['para_tx_pagarAdicNoturno']) == 'nao'){
				$aRetorno["adicionalNoturno"] = "00:00";
			}
		//}
		
		//TOLERÂNCIA{
			$tolerancia = !empty($motorista["para_tx_tolerancia"])? intval($motorista["para_tx_tolerancia"]): 0;

			$saldo = explode(":", $aRetorno["diffSaldo"]);
			$saldo = intval($saldo[0])*60 + ($saldo[0][0] == "-"? -1: 1)*intval($saldo[1]);
			
			if($saldo >= -($tolerancia) && $saldo <= 0){
				$aRetorno["diffSaldo"] = "00:00";
				$saldo = 0;
			}
		//}

		//HORAS EXTRAS{
			if($aRetorno["diffSaldo"][0] != "-"){ 	//Se o saldo for positivo
				if(($jornadaPrevistaNum == "00:00" || $ehDomingoFeriadoFacultativo)){
					$aRetorno["he100"] = $aRetorno["diffSaldo"];
					$aRetorno["he50"] = "00:00";

					/* A faixa vem do dia em que a jornada COMEÇOU.

					   Jornada iniciada em DSR ou feriado conta toda hora excedente a
					   100% até o fim da jornada — inclusive a parte que caiu depois da
					   meia-noite. O dia seguinte ser dia de trabalho não muda nada: a
					   hora é da jornada que começou no descanso.

					   Aqui existia o contrário: um ajuste media a jornada depois da
					   meia-noite e passava essa parte para he50 sempre que o dia
					   seguinte fosse escalado. Era isso que rebaixava a faixa. O total
					   não muda com a saída dele — he100 + he50 continua igual ao saldo
					   —, só a faixa.

					   A exceção que fica é a logo abaixo, e ela é configurada, não
					   automática: o dia da semana que o parâmetro manda pagar na faixa
					   comum (diaSemanaFaixaComum), caso do sábado de folga que a CCT
					   manda pagar a 50%. */
					if($ehDomingoFeriadoFacultativo){
						$aRetorno["diffSaldo"] = "00:00";
						$he100 = operarHorarios([$aRetorno["he100"], $jornadaPrevistaNum], "-");
						if($he100[0] == "-" || $he100 == "00:00"){
							$aRetorno["he100"] = "00:00";
						}else{
							$aRetorno["he100"] = operarHorarios([$aRetorno["he100"], $jornadaPrevistaNum], "-");
							$aRetorno["diffSaldo"] = $aRetorno["he100"];
						}
					}

					/* ── Percentual configurado para este dia da semana ──────
					   Tudo acima caiu na faixa extraordinária porque o dia não
					   tem jornada prevista. Se o parâmetro disser que este dia
					   da semana paga a faixa comum — o caso do sábado de folga
					   que a CCT manda pagar a 50% —, as horas mudam de faixa
					   aqui.

					   Aqui he50 é sempre 00:00, porque o dia não tem jornada
					   prevista. A soma é para não depender disso. */
					$cfgDiaSemana = parametroDiaSemana($motorista, $data);
					/* Em dia facultativo o excedente é sempre 100% (extraordinária),
					   mesmo que o DSR tenha "% se trab." de faixa comum (ex.: 50%);
					   o cadastro do parâmetro mostra aviso ao gestor para esse caso. */
					if($aRetorno["he100"] != "00:00" && !$ehDomingoFeriadoFacultativo && diaSemanaFaixaComum($motorista, $cfgDiaSemana["perc"])){
						$aRetorno["he50"] = operarHorarios([$aRetorno["he50"], $aRetorno["he100"]], "+");
						$aRetorno["he100"] = "00:00";
					}
				}else{
					/* Limite diario de "H.E. Semanal": o que passar dele vira H.E. 100%.
					   00:00, vazio ou valor invalido desligam o recurso - e isso e o
					   comportamento desejado, nao um descuido. A hora e comparada em
					   minutos: como texto, "10:00" era menor que "9:00".  */
					$limiteDiarioHE = endossoMinutosOuNulo($motorista["para_tx_maxHESemanalDiario"] ?? "");
					if($limiteDiarioHE !== null && $limiteDiarioHE > 0
						&& (endossoMinutosOuNulo($aRetorno["diffSaldo"]) ?? PHP_INT_MIN) >= $limiteDiarioHE
					){
						$aRetorno["he100"] = operarHorarios([$aRetorno["diffSaldo"], $motorista["para_tx_maxHESemanalDiario"]], "-");
					}else{
						$aRetorno["he100"] = "00:00";
					}
					$aRetorno["he50"] = operarHorarios([$aRetorno["diffSaldo"], $aRetorno["he100"]], "-");
				}
			}
		//}

		

		//MÁXIMA DIREÇÃO CONTÍNUA{
			if(!parametroIgnoraCampo($motorista, "mdc") && in_array($motorista["enti_tx_ocupacao"], ["Ajudante", "Motorista"])){
				$intervalos = [];
				$interAtivo = null;
				$jornadaFechada = false;
				foreach($pontosDia as $ponto){
					if(empty($interAtivo)){
						$interAtivo = new DateTime($ponto["pont_tx_data"]);
						$jornadaFechada = ($tipos[$ponto["pont_tx_tipo"]] == "fimJornada");
						continue;
					}
					
					$iniciandoTrabalho = ($tipos[$ponto["pont_tx_tipo"]] == "inicioJornada" || (is_int(strpos($tipos[$ponto["pont_tx_tipo"]], "fim")) && $tipos[$ponto["pont_tx_tipo"]] != "fimJornada"));
					if($jornadaFechada && !$iniciandoTrabalho){//Após o fim da jornada, o período até a próxima jornada não é direção
						$iniciandoTrabalho = true;
					}
					$intervalos[] = [
						!($iniciandoTrabalho), 
						date_diff($interAtivo, new DateTime($ponto["pont_tx_data"]))
					];
					$interAtivo = new DateTime($ponto["pont_tx_data"]);
					if($tipos[$ponto["pont_tx_tipo"]] == "fimJornada"){
						$jornadaFechada = true;
					}elseif($tipos[$ponto["pont_tx_tipo"]] == "inicioJornada"){
						$jornadaFechada = false;
					}
				}
				$aRetorno["maximoDirecaoContinua"] = verificarAlertaMDC($intervalos);
			}
		//}

		//JORNADA MÍNIMA
			$modifyParam = explode(":", $jornadaEfetiva);
			$dtJornada = (new DateTime("{$data} 00:00:00"))->modify("{$modifyParam[0]} hours {$modifyParam[1]} minutes");
			$dtJornadaMinima = new DateTime($data." 06:00");

			$fezJorMinima = ($dtJornada >= $dtJornadaMinima);
		//FIM JORNADA MÍNIMA

		//ALERTAS{
			if(empty($registros["inicioJornada"][0]) && $jornadaPrevistaNum != "00:00"){
				$aRetorno["inicioJornada"][] 	= "<a><i style='color:red;' title='Batida início de jornada não registrada!' class='color_red fa fa-warning'></i></a>";
			}
			if($fezJorMinima || count($registros["inicioJornada"]) > 0){
				if(!isset($registros["fimJornada"][0]) || $registros["fimJornada"][0] == ""){
					$aRetorno["fimJornada"][] 	  = "<a><i style='color:red;' title='Batida fim de jornada não registrada!' class='color_red fa fa-warning'></i></a>";
				}

				//01:00 DE REFEICAO{
					$maiorRefeicao = "00:00";
					if(count($registros["refeicaoCompleto"]["pares"]) > 0){
						for ($i = 0; $i < count($registros["refeicaoCompleto"]["pares"]); $i++){
							if(!empty($registros["refeicaoCompleto"]["pares"][$i]["intervalo"]) && $maiorRefeicao < $registros["refeicaoCompleto"]["pares"][$i]["intervalo"]){
								$maiorRefeicao = $registros["refeicaoCompleto"]["pares"][$i]["intervalo"];
							}
						}
					}

					$avisoRefeicao = "";
					// Flag "Registrar horário do almoço sem gerar alerta": quando ligada, apenas
					// registra o almoço, sem alerta de não conformidade, independente do tempo.
					$almocoSemAlerta = (($motorista["para_tx_almocoSemAlerta"] ?? "nao") === "sim");
					if(!$almocoSemAlerta){
						if($maiorRefeicao > "02:00"){
							$avisoRefeicao = "<a><i style='color:orange;' title='Refeição com tempo máximo de 02:00h não respeitado.' class='color_orange fa fa-info-circle'></i></a>";
						}elseif($dtJornada > $dtJornadaMinima && $maiorRefeicao < '01:00'){
							$avisoRefeicao = "<a><i style='color:red;' title='Refeição ininterrupta maior do que 01:00h não respeitado.' class='color_red fa fa-warning'></i></a>";
						}
					}
				//}

				// if((!isset($registros["inicioRefeicao"][0]) || empty($aRetorno["inicioRefeicao"][0])) && $jornadaEfetiva > "06:00"){
				// 	$aRetorno["inicioRefeicao"][] = "<a><i style='color:red;' title='Batida início de refeição não registrada!' class='color_red fa fa-warning'></i></a>";
				// }else{
				// 	$aRetorno["inicioRefeicao"][] = $avisoRefeicao;
				// }

				// if((!isset($registros["fimRefeicao"][0]) || empty($aRetorno["fimRefeicao"][0])) && ($jornadaEfetiva > "06:00")){
				// 	$aRetorno["fimRefeicao"][] 	  = "<a><i style='color:red;' title='Batida fim de refeição não registrada!' class='color_red fa fa-warning'></i></a>";
				// }else{
				// 	$aRetorno["fimRefeicao"][] = $avisoRefeicao;
				// }
				if(!empty($avisoRefeicao)){
					$aRetorno["diffRefeicao"] = $avisoRefeicao." ".$aRetorno["diffRefeicao"];
				}
			}
		//}

		foreach(["inicioJornada", "fimJornada", "inicioRefeicao", "fimRefeicao"] as $campo){
			if(count($registros[$campo]) > 0 && !empty($registros[$campo][0])){
				$aRetorno[$campo] = $registros[$campo];
			}
		}

		if(count($registros["inicioDescanso"]) > 0 && count($registros["fimDescanso"]) > 0){
			$aRetorno["diffDescanso"] = $registros["descansoCompleto"]["icone"]." ".$registros["descansoCompleto"]["totalIntervalo"];
		}
		if(in_array($motorista["enti_tx_ocupacao"], ["Ajudante", "Motorista"])){
			if(count($registros["inicioEspera"]) > 0 && count($registros["fimEspera"]) > 0){
				$aRetorno["diffEspera"]   = $registros["esperaCompleto"]["icone"]." ".$registros["esperaCompleto"]["totalIntervalo"];
			}
			if(count($registros["inicioRepouso"]) > 0 && count($registros["fimRepouso"]) > 0){
				$aRetorno["diffRepouso"]  = $registros["repousoCompleto"]["icone"]." ".$registros["repousoCompleto"]["totalIntervalo"];
			}
		}

		//LEGENDAS{
			$legendas = mysqli_fetch_all(query(
				"SELECT DISTINCT moti_tx_legenda FROM motivo 
					WHERE moti_tx_status = 'ativo'
						AND moti_tx_legenda IS NOT NULL;"
				), 
				MYSQLI_ASSOC
			);

			if(!empty($registros["inicioJornada"])){
				$datas = 
					"('".implode("', '", $registros["inicioJornada"])."'"
					.(!empty($registros["inicioRefeicao"])? ", '".implode("', '", $registros["inicioRefeicao"])."'": "")
					.(!empty($registros["fimRefeicao"])? ", '".implode("', '", $registros["fimRefeicao"])."'": "")
					.(!empty($registros["fimJornada"])? ", '".implode("', '", $registros["fimJornada"])."')": ")")
				;

				$legendasDiaMotorista = mysqli_fetch_all(query(
					"SELECT moti_tx_legenda, macr_tx_nome FROM ponto
						JOIN macroponto ON ponto.pont_tx_tipo = macroponto.macr_nb_id
						LEFT JOIN motivo ON ponto.pont_nb_motivo = motivo.moti_nb_id
						WHERE ponto.pont_nb_motivo IS NOT NULL 
							AND pont_tx_status = 'ativo'
							AND pont_tx_data IN {$datas} 
							AND pont_tx_matricula = '{$motorista["enti_tx_matricula"]}'"
				), MYSQLI_ASSOC);

				$tipos = [
					"I" 	=> 0, 
					"P" 	=> 0, 
					"T" 	=> 0, 
					"DSR" 	=> 0
				];
				$contagens = [
					"inicioJornada" => $tipos,
					"fimJornada" => $tipos,
					"inicioRefeicao" => $tipos,
					"fimRefeicao" => $tipos,
				];
				
				foreach ($legendasDiaMotorista as $value){
					$legenda = $value["moti_tx_legenda"];
				
					switch ($value["macr_tx_nome"]){
						case "Inicio de Jornada":
							$acao = "inicioJornada";
							break;
						case "Fim de Jornada":
							$acao = "fimJornada";
							break;
						case "Inicio de Refeição":
							$acao = "inicioRefeicao";
							break;
						case "Fim de Refeição":
							$acao = "fimRefeicao";
							break;
						default:
							$acao = "";
					}
					if($acao != "" && !empty($legenda) && array_key_exists($legenda, $contagens[$acao])){
						$contagens[$acao][$legenda]++;
					}
				}
				
				foreach ($contagens as $acao => $tipos){
					foreach ($tipos as $tipo => $quantidade){
						if($quantidade > 0){
							$aRetorno[$acao][] = "<strong>{$tipo}</strong>";
						}
					}
				}
			}
		//}

		//Aviso de registro inativado{
			$ajuste = mysqli_fetch_all(query(
				"SELECT DISTINCT macr_tx_nome FROM ponto
					JOIN macroponto ON ponto.pont_tx_tipo = macroponto.macr_nb_id
					WHERE pont_tx_status = 'inativo'
						AND pont_tx_data LIKE '%{$data}%' 
						AND pont_tx_matricula = '{$motorista["enti_tx_matricula"]}'"
			), MYSQLI_ASSOC);
	
			//nomeNoBD => nomeNoRetorno
			$macroNomes = [
				"Inicio de Jornada" 	=> "inicioJornada",
				"Fim de Jornada" 		=> "fimJornada",
				"Inicio de Refeição" 	=> "inicioRefeicao",
				"Fim de Refeição" 		=> "fimRefeicao"
			];
			foreach ($ajuste as $macroNome){
				if(!empty($macroNomes[$macroNome["macr_tx_nome"]])){
					$aRetorno[$macroNomes[$macroNome["macr_tx_nome"]]][] = "*";
				}	
			}
		//}

		if($saldo > 0){
			$aRetorno["diffSaldo"] = "<b>{$aRetorno["diffSaldo"]}</b>";
		}

		//Calcular D+x{
			foreach(["inicioJornada", "fimJornada", "inicioRefeicao", "fimRefeicao"] as $tipo){
				$pontos = [];
				if(count($aRetorno[$tipo]) > 0){
					foreach($aRetorno[$tipo] as $ponto){
						if(preg_match("/\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}/", $ponto)){
							$pontos[] = [
								"key" => count($pontos),
								"value" => $ponto
							];
						}
					}
				}

				if(!empty($pontos)){
					$dataDia = DateTime::createFromFormat("d/m/Y H:i:s", $aRetorno["data"]." 00:00:00");
					foreach($pontos as $ponto){
						$dataFim = DateTime::createFromFormat("Y-m-d H:i:s", $ponto["value"]);
						$qttDias = date_diff($dataDia, $dataFim);
						if(!is_bool($qttDias)){
							$qttDias = intval($qttDias->format("%d"));
							if($qttDias > 0){
								array_splice($aRetorno[$tipo], array_search($ponto["value"], $aRetorno[$tipo])+1, 0, "D+".$qttDias);
							}
						}
					}
				}
			}
		//}


		//Converter array em string{
			$legendas = array_map(function($legenda){return $legenda["moti_tx_legenda"];}, $legendas);
			
			$legendas = array_merge($legendas, [
				"D+",
				"*",
				"<strong>"
			]);

			$getStringPontosColuna = function (array $pontos, array $legendas){
				if(count($pontos) == 0 || (count($pontos) == 1 && $pontos[0] == "")){
					return "";
				}
				
				foreach($pontos as $key => &$value){
					//Formatar datas para H:i
					if(preg_match("/-?\d{2,10}:\d{2}:\d{2}$/", $value, $matches)){
						$value = substr($matches[0], 0, -3);
					}
				}
				$pontos = implode("<br>", $pontos);

				$search = array_map(function($legenda){return "<br>{$legenda}";}, $legendas);
				$replace = array_map(function($legenda){return " {$legenda}";}, $legendas);
				
				$result = str_replace($search, $replace, $pontos);
				return $result;
			};

			foreach(["inicioJornada", "fimJornada", "inicioRefeicao", "fimRefeicao"] as $tipo){
				$aRetorno[$tipo] = $getStringPontosColuna($aRetorno[$tipo], $legendas);
			}
		//}

		return $aRetorno;
	}

	function getFeriados(array &$motorista, string $data): string{
		$sqlFeriado = "SELECT feri_tx_nome FROM feriado WHERE 1";
		$condicoes = " AND feri_tx_status = 'ativo' 
			AND feri_tx_data LIKE '{$data}%'"
			.(!empty($motorista["cida_tx_uf"])? 
				" AND ((feri_nb_cidade IS NULL AND feri_tx_uf IS NULL) OR (feri_tx_uf = '{$motorista["cida_tx_uf"]}' AND feri_nb_cidade IS NULL)"
				.(!empty($motorista["cida_nb_id"])? 
					" OR feri_nb_cidade = '{$motorista["cida_nb_id"]}'"
					: ""
				)
				.")"
				: ""
			)
		;

		$result = [];
		
		$feriados = mysqli_fetch_all(query($sqlFeriado.$condicoes), MYSQLI_ASSOC);
		if(!empty($feriados)){
			foreach($feriados as $feriado){
				$result[] = $feriado["feri_tx_nome"];
			}
			$result = [implode(", ", $result)];
		}

		// Feriados específicos do funcionário (cadastrados por cargo)
		$resFeriadosFuncionario = query(
			"SELECT fefi_tx_nome FROM feriado_funcionario
				WHERE fefi_tx_status = 'ativo'
					AND fefi_nb_entidade = '{$motorista["enti_nb_id"]}'
					AND fefi_tx_data LIKE '{$data}%'
				ORDER BY fefi_tx_nome ASC;"
		);
		if ($resFeriadosFuncionario && $resFeriadosFuncionario !== true) {
			$feriadosFuncionario = mysqli_fetch_all($resFeriadosFuncionario, MYSQLI_ASSOC);
			if(!empty($feriadosFuncionario)){
				foreach($feriadosFuncionario as $f){
					$result[] = $f["fefi_tx_nome"];
				}
			}
		}

		// Feriados do parâmetro CCT (cadastrados no parâmetro do funcionário)
		if(!empty($motorista["enti_nb_parametro"])){
			$resFeriadosParametro = query(
				"SELECT feit_tx_titulo FROM feriado_parametro
					WHERE feit_tx_status = 'ativo'
						AND feit_nb_parametro = '{$motorista["enti_nb_parametro"]}'
						AND feit_tx_data = '{$data}'
					ORDER BY feit_tx_titulo ASC;"
			);
			if ($resFeriadosParametro && $resFeriadosParametro !== true) {
				$feriadosParametro = mysqli_fetch_all($resFeriadosParametro, MYSQLI_ASSOC);
				if(!empty($feriadosParametro)){
					foreach($feriadosParametro as $f){
						$result[] = $f["feit_tx_titulo"];
					}
				}
			}
		}

		$ferias = mysqli_fetch_assoc(query(
			"SELECT * FROM ferias
				WHERE feri_tx_status = 'ativo'
					AND feri_nb_entidade = '{$motorista["enti_nb_id"]}'
					AND '{$data}' BETWEEN feri_tx_dataInicio AND feri_tx_dataFim
				LIMIT 1;"
		));

		if(!empty($ferias)){
			$ferias["feri_tx_dataInicio"] = DateTime::createFromFormat("Y-m-d", $ferias["feri_tx_dataInicio"])->format("d/m/Y");
			$ferias["feri_tx_dataFim"] = DateTime::createFromFormat("Y-m-d", $ferias["feri_tx_dataFim"])->format("d/m/Y");
			$result[] = "Férias de ({$ferias["feri_tx_dataInicio"]} a {$ferias["feri_tx_dataFim"]})";
		}

		return implode("<br>", $result);
	}
	
	function getSaldoDiario(string $jornadaPrevista, string $jornadaEfetiva): string{
		$saldoDiario = operarHorarios(["-".$jornadaPrevista, $jornadaEfetiva], "+");
		return $saldoDiario;
	}

	function montarEndossoMes(DateTime $dateMes, array $aMotorista): array{
		$endossoPersonalizado = periodoEndossoMontar($aMotorista, $dateMes->format("Y-m"));
		if(!empty($endossoPersonalizado)){
			return $endossoPersonalizado;
		}
		$month = intval($dateMes->format("m"));
		$year = intval($dateMes->format("Y"));
		
		$daysInMonth = date('t', mktime(0, 0, 0, $month, 1, $year));
		$endossos = mysqli_fetch_all(query(
			"SELECT endo_tx_filename FROM endosso 
				WHERE endo_tx_status = 'ativo'
					AND endo_nb_entidade = '{$aMotorista["enti_nb_id"]}'
					AND endo_tx_de >= '".sprintf("%04d-%02d-%02d", $year, $month, "01")."'
					AND endo_tx_ate <= '".sprintf("%04d-%02d-%02d", $year, $month, $daysInMonth)."'
				ORDER BY endo_tx_de ASC"
		),MYSQLI_ASSOC);

		foreach($endossos as &$endosso){
			if(!file_exists("{$_SERVER["DOCUMENT_ROOT"]}{$_ENV["APP_PATH"]}{$_ENV["CONTEX_PATH"]}/arquivos/endosso/{$endosso["endo_tx_filename"]}.csv")){
				$endosso = null;
				continue;
			}
			$endosso = lerEndossoCSV($endosso["endo_tx_filename"]);
		}
		$endossos = array_filter($endossos, function($var){
			return $var != null;
		});
		$endossoCompleto = [];

		if(count($endossos) > 0){
			$endossoCompleto = $endossos[0];
			if(empty($endossoCompleto["endo_tx_max50APagar"]) && !empty($endossoCompleto["endo_tx_horasApagar"])){
				$endossoCompleto["endo_tx_max50APagar"] = $endossoCompleto["endo_tx_horasApagar"];
			}

			for($f = 1; $f < count($endossos); $f++){
				// Corrigir caso em que as chaves da linha de pontos está vindo como número, não como texto com o nome da coluna.
				// if($endossos[$f]["endo_tx_pontos"][1]){
				// }
				if(empty($endossos[$f]["endo_tx_max50APagar"])){
					if(!empty($endossos[$f]["endo_tx_horasApagar"])){
						$endossos[$f]["endo_tx_max50APagar"] = $endossos[$f]["endo_tx_horasApagar"];
					}else{
						$endossoCompleto["endo_tx_max50APagar"] = "00:00";
					}
				}
				$endossoCompleto["endo_tx_ate"] = $endossos[$f]["endo_tx_ate"];
				$endossoCompleto["endo_tx_pontos"] = array_merge($endossoCompleto["endo_tx_pontos"], $endossos[$f]["endo_tx_pontos"]);
				if($endossoCompleto["endo_tx_max50APagar"] != "00:00"){
					$endossoCompleto["endo_tx_max50APagar"] = operarHorarios([$endossoCompleto["endo_tx_max50APagar"], $endossos[$f]["endo_tx_max50APagar"]], "+");
					if(is_int(strpos($endossoCompleto["endo_tx_max50APagar"], "-"))){
						$endossoCompleto["endo_tx_max50APagar"] = "00:00";
					}
				}
				foreach($endossos[$f]["totalResumo"] as $key => $value){
					if(in_array($key, ["saldoAnterior", "saldoBruto", "saldoFinal", "descFaltas"])){
						continue;
					}
					$endossoCompleto["totalResumo"][$key] = operarHorarios([($endossoCompleto["totalResumo"][$key]?? "00:00"), $value], "+");
				}
			}
			if(count($endossos) > 1){
				$endossoCompleto["totalResumo"]["saldoBruto"] = operarHorarios([$endossoCompleto["totalResumo"]["saldoAnterior"], $endossoCompleto["totalResumo"]["diffSaldo"]], "+");
			    $endossoCompleto["totalResumo"]["saldoFinal"] = $endossos[count($endossos)-1]["totalResumo"]["saldoFinal"];
			}
		}

		return $endossoCompleto;
	}

	function montarIconeIntervalo(array $pares, string $classe = "color_green fa fa-info-circle", string $cor = "green"): string{
		$icone = "";
		$tooltip = "";
		for($f = 0; $f < count($pares); $f++){
			$temp = [
				(!empty($pares[$f]["inicio"])? DateTime::createFromFormat("Y-m-d H:i:s", $pares[$f]["inicio"])->format("d/m H:i"): ""),
				(!empty($pares[$f]["fim"])? DateTime::createFromFormat("Y-m-d H:i:s", $pares[$f]["fim"])->format("d/m H:i"): "")
			];
			$tooltip .= 
				"Início: {$temp[0]}\n"
				."Fim:    {$temp[1]}\n\n";
		}
		unset($temp);
		if(is_int(strpos($tooltip, "Início: \n")) || is_int(strpos($tooltip, "Fim:    \n"))){
			$cor = "red";
		}

		$icone = "<a><i title='{$tooltip}' class='{$classe}' style='color:{$cor};'></i></a>";

		return $icone;
	}

	function operarHorarios(array $horarios, string $operacao): string{
		if(empty($horarios) || !in_array($operacao, ["+", "-", "*", "/"])){
			echo "<script>console.log('Operação não encontrada (operarHorarios): |{$operacao}|')</script>";
			return "00:00";
		}

		$limpos = [];
		foreach($horarios as $h){
			if($h === null){
				continue;
			}
			$s = strip_tags((string)$h);
			$s = preg_replace('/\x{00A0}/u', ' ', $s);
			$s = trim((string)$s);
			if($s === ""){
				continue;
			}
			$limpos[] = $s;
		}
		if(empty($limpos)){
			return "00:00";
		}
		foreach($limpos as $h){
			if(!preg_match('/^-?\d{2,10}:\d{2}(?::\d{2})?$/', $h)){
				echo "<script>console.log('Format error (operarHorarios): |".implode(", ", $horarios)."|')</script>";
				return "00:00";
			}
		}
		$horarios = $limpos;
		if(count($horarios) == 1){
			return (string)$horarios[0];
		}

		$horarios = preg_replace("/([^\-^0-:])+/", "", $horarios);
		preg_match_all("/-?\d{2,10}:\d{2}(?=:\d{2})?/", implode(",", $horarios), $horarios);
		$horarios = $horarios[0];
		
		$result = array_shift($horarios);
		$result = explode(":", $result);
		$result = intval($result[0]*60)+(($result[0][0] == "-")?-1:1)*intval($result[1]);
		
		foreach($horarios as $horario){
			if(empty($horario)){
				continue;
			}
			$horario = explode(":", $horario);
			$horario = intval($horario[0]*60)+(($horario[0][0] == "-")?-1:1)*intval($horario[1]);

			eval("\$result {$operacao}= {$horario};");
		}

		$result = sprintf("%s%02d:%02d", (($result < 0)?"-":""), abs(intval($result/60)), abs(intval($result%60)));

		return $result;
	}
	
	function ordenarHorariosTipo(array $inicios, array $fins, string $tipo = "", int $order = SORT_ASC): array{
		if(empty($inicios) && empty($fins)){
			return [];
		}
		// Inicializa o array resultante e o array de indicação
		$horarios = [];
		$tipos = [];

		$horarios = array_merge($inicios, $fins);
		$tipos = array_pad([], count($inicios), "inicio".ucfirst($tipo));
		$tipos = array_pad($tipos, count($tipos)+count($fins), "fim".ucfirst($tipo));

		// Ordena o array de horários
		array_multisort($horarios, $order, $tipos);

		for($f = 0; $f < count($horarios); $f++){
			$horarios[$f] = [
				"data" => $horarios[$f], 
				"tipo" => $tipos[$f]
			];
		}

		return $horarios;
	}

	function calcularTempoAposMeiaNoite(array $pares, string $dataProximoDia): string{
		$meiaNoite = strtotime($dataProximoDia . " 00:00:00");
		$totalSegundos = 0;

		if(empty($pares)){
			return "00:00";
		}

		foreach($pares as $par){
			if(empty($par["inicio"]) || empty($par["fim"])){
				continue;
			}

			$inicioTs = strtotime($par["inicio"]);
			$fimTs = strtotime($par["fim"]);

			if($fimTs > $meiaNoite){
				$inicioEfetivo = max($inicioTs, $meiaNoite);
				$diffSegundos = $fimTs - $inicioEfetivo;

				if($diffSegundos > 0){
					$totalSegundos += $diffSegundos;
				}
			}
		}

		$horas = floor($totalSegundos / 3600);
		$minutos = floor(($totalSegundos % 3600) / 60);
		return sprintf("%02d:%02d", $horas, $minutos);
	}

	function organizarIntervalos(string $data, array $inicios, array $fins): array{

		$totalIntervalo = new DateTime("{$data} 00:00:00");
		
		//Resposta padrão{
			$paresResult = [
				"pares" => [],
				"totalIntervalo" => $totalIntervalo,
				"icone" => ""
			];

			if(empty($inicios) && empty($fins)){
				return $paresResult;
			}
		//}

		$horariosOrdenados = ordenarHorariosTipo($inicios, $fins);
		unset($inicios);
		unset($fins);

		$pares = [];
		$parAtual = null;

		//Arredonda os minutos, caso haja segundos
		$getInterval = function (string $inicio, string $fim) {
			$interval = (new DateTime($inicio))->diff(new DateTime($fim));
			if($interval->s > 30){
				$interval->s = 0;
				$interval->i++;
			}
			return $interval;
		};


		foreach ($horariosOrdenados as $ponto){
			if($ponto["tipo"] == "inicio"){
				if(!empty($parAtual["inicio"])){
					//Significa que tem dois inícios consecutivos
					$pares[] = $parAtual;
				}
				$parAtual = ["inicio" => $ponto["data"], "fim" => null];
			}elseif($ponto["tipo"] == "fim"){
				if(empty($parAtual["inicio"])){
					//Significa que tem dois fins consecutivos
					$pares[] = $parAtual;
				}else{

					$parAtual["fim"] = $ponto["data"];
					$interval = $getInterval($parAtual["inicio"], $parAtual["fim"]);

					$totalIntervalo->add($interval);
					$parAtual["intervalo"] = formatToTime($interval->h, $interval->i, $interval->s);
					$pares[] = $parAtual;

					$parAtual = null;
				}
			}
		}
		if($ponto["tipo"] == "inicio"){
			$pares[] = ["inicio" => $ponto["data"], "fim" => "", "intervalo" => "00:00"];
		}

		$paresResult = [
			"pares" => $pares,
			"totalIntervalo" => $totalIntervalo
		];

		$paresResult["icone"] = montarIconeIntervalo($pares);
		if(count($horariosOrdenados) > 2){
			$totalInterjornada = new DateTime("{$data} 00:00:00");
			for ($i = 1; $i < count($horariosOrdenados); $i++){
				if($horariosOrdenados[$i]["tipo"] == "inicio" && $horariosOrdenados[$i-1]["tipo"] == "fim"){
					$intervalInterjornada = $getInterval($horariosOrdenados[$i]["data"], $horariosOrdenados[$i-1]["data"]);
					$totalInterjornada->add($intervalInterjornada);
				}
			}
			$paresResult["interjornada"] = formatToTime(intval($totalInterjornada->format("H")), intval($totalInterjornada->format("i")), intval($totalInterjornada->format("s")));
		}

		// Retorna o array de horários com suas respectivas origens
		return $paresResult;
	}

	function pegarDiaSemana($date){
		$week = [
			"Sunday" => "Domingo",
			"Monday" => "Segunda-Feira",
			"Tuesday" => "Terca-Feira",
			"Wednesday" => "Quarta-Feira",
			"Thursday" => "Quinta-Feira",
			"Friday" => "Sexta-Feira",
			"Saturday" => "Sábado"
		];
		$response = $week[date("l", strtotime($date))];

		return $response;
	}

	function pegarSqlDia(string $matricula, DateTime $data, array $cols): string{

		$condicoesPontoBasicas = "ponto.pont_tx_status = 'ativo' AND ponto.pont_tx_matricula = '{$matricula}'";

		$sqlDataInicio = $data->format("Y-m-d 00:00:00");
		$sqlDataFim = $data->format("Y-m-d 23:59:59");

		$ultJornadaOntem = mysqli_fetch_assoc(query(
			"SELECT pont_tx_data, (pont_tx_tipo = 1) as jornadaAbertaAntes FROM ponto "
				." WHERE {$condicoesPontoBasicas}"
					." AND pont_tx_tipo IN (1,2)"
					." AND pont_tx_data < STR_TO_DATE('{$sqlDataInicio}', '%Y-%m-%d %H:%i:%s')"
				." ORDER BY pont_tx_data DESC"
				." LIMIT 1;"
		));

		$primJornadaAmanha = mysqli_fetch_assoc(query(
			"SELECT pont_tx_data, (pont_tx_tipo = 2) as jornadaFechadaApos FROM ponto "
				." WHERE {$condicoesPontoBasicas}"
					." AND pont_tx_tipo IN (1,2)"
					." AND pont_tx_data > STR_TO_DATE('{$sqlDataFim}', '%Y-%m-%d %H:%i:%s')"
				." ORDER BY pont_tx_data ASC"
				." LIMIT 1;"
		));


		if(!empty($ultJornadaOntem) && intval($ultJornadaOntem["jornadaAbertaAntes"])){
			$sqlDataInicio = $ultJornadaOntem["pont_tx_data"];
		}

		if(!empty($primJornadaAmanha) && intval($primJornadaAmanha["jornadaFechadaApos"])){
			$sqlDataFim = $primJornadaAmanha["pont_tx_data"];
		}

		$temTabelaUser = tabelaExiste('user');
		$condicoesPontoBasicas = 
			"ponto.pont_tx_status = '{$_POST["status"]}'"
			." AND ponto.pont_tx_matricula = '{$matricula}'"
			." AND entidade.enti_tx_status = 'ativo'"
			.($temTabelaUser ? " AND user.user_tx_status = 'ativo'" : "")
			." AND macroponto.macr_tx_status = 'ativo'"
		;
		$sql = 
			"SELECT DISTINCT pont_nb_id, ".implode(",", $cols)." FROM ponto"
				." JOIN macroponto ON ponto.pont_tx_tipo = macroponto.macr_tx_codigoInterno"
				." JOIN entidade ON ponto.pont_tx_matricula = entidade.enti_tx_matricula"
				.($temTabelaUser ? " JOIN user ON entidade.enti_nb_id = user.user_nb_entidade" : "")
				." LEFT JOIN motivo ON ponto.pont_nb_motivo = motivo.moti_nb_id"
				." LEFT JOIN endosso ON entidade.enti_nb_id = endosso.endo_nb_entidade AND endo_tx_status = 'ativo' AND '{$data->format("Y-m-d")}' BETWEEN endo_tx_de AND endo_tx_ate"
				." WHERE {$condicoesPontoBasicas}"
					." AND macr_tx_fonte = 'positron'"
					." AND ponto.pont_tx_data >= STR_TO_DATE('{$sqlDataInicio}', '%Y-%m-%d %H:%i:%s')"
					." AND ponto.pont_tx_data <= STR_TO_DATE('{$sqlDataFim}', '%Y-%m-%d %H:%i:%s')"
		;


		return $sql;
	}

	function somarHorarios(array $horarios): string{
		return operarHorarios($horarios, "+");
	}

	function verificaLimiteTempo(string $tempoEfetuado, string $limite): string{
		// Verifica se os parâmetros são strings e possuem o formato correto
		if(!preg_match("/^\d{2}:\d{2}$/", $tempoEfetuado) || !preg_match("/^\d{2}:\d{2}$/", $limite)){
			return "";
		}
		if(intval(explode(":", $tempoEfetuado)[0]) > 23){
			$vals = explode(":", $tempoEfetuado);
			$dateInterval = new DateInterval("P".floor($vals[0]/24)."DT".($vals[0]%24)."H".$vals[1]."M");
			$datetime1 = new DateTime("2000-01-01 00:00");
			$datetime1->add($dateInterval);
		}else{
			$datetime1 = new DateTime("2000-01-01 ".$tempoEfetuado);
		}
		$datetime2 = new DateTime("2000-01-01 ".$limite);

		if($datetime1 > $datetime2){
			return "<a style='white-space: nowrap;'><i style='color:orange;' title='Tempo excedido de ".$limite."' class='color_orange fa fa-warning'></i></a>&nbsp;".$tempoEfetuado;
		}else{
			return $tempoEfetuado;
		}
	}

	function verificarAlertaMDC(array $intervalos = []): string{
		$baseErrMsg = "Descanso de 00:15 a cada 05:30 digiridos não respeitado.";
		$mdc = "00:00";
		
		if(empty($intervalos)){
			return $mdc;
		}

		for($f = 0; $f < count($intervalos); $f++){
			$date = date_add(new DateTime("1970-01-01 00:00:00"), $intervalos[$f][1]);
			$intervalos[$f][1] = sprintf("%02d:%02d", abs(intval((dateTimeToSecs($date)/60)/60)), abs(intval((dateTimeToSecs($date)/60)%60)));
			if($intervalos[$f][0] == true && $intervalos[$f][1] > $mdc){ //Se o intervalo é de um horário ativo de trabalho E for maior que o MDC atual.
				$mdc = $intervalos[$f][1];
			}
		}

		if($mdc > "05:30"){
			$mdc = "<a style='white-space: nowrap;'>".
						"<i style='color:orange;' title='{$baseErrMsg}' class='color_orange fa fa-warning'></i>".
					"</a>".
					"&nbsp;".$mdc
			;
			return $mdc;
		}

		
		for($f = 0; $f < count($intervalos); $f++){
			$considerarPosJornada = true;
			$somaTempoAtivo = "00:00";
			$somaTempoDescanso = "00:00";
			$somaTempoTotal = "00:00";

			$tempoTrabalho = "05:30";
			$tempoDescanso = "00:15";

			for($f2 = 0; $f2 < count($intervalos); $f2++){
				if($intervalos[$f2][0]){
					$somaTempoAtivo = operarHorarios([$somaTempoAtivo, $intervalos[$f2][1]], "+");
				}else{
					$somaTempoDescanso = operarHorarios([$somaTempoDescanso, $intervalos[$f2][1]], "+");
				}
				$somaTempoTotal = operarHorarios([$somaTempoAtivo, $somaTempoDescanso], "+");

				if($somaTempoTotal >= operarHorarios([$tempoTrabalho, $tempoDescanso], "+")){
					$considerarPosJornada = false;
					$excedente = operarHorarios([$somaTempoTotal, operarHorarios([$tempoTrabalho, $tempoDescanso], "+")], "-");
					if($intervalos[$f2][0]){
						// $somaTempoAtivo = operarHorarios([$somaTempoAtivo, $excedente], "-");
					}else{
						$somaTempoDescanso = operarHorarios([$somaTempoDescanso, $excedente], "-");
					}
					$f2 = count($intervalos);
				}
			}
			$somaTempoTotal = operarHorarios([$somaTempoAtivo, $somaTempoDescanso], "+");

			if($considerarPosJornada){
				$excedente = operarHorarios([$somaTempoTotal, operarHorarios([$tempoTrabalho, $tempoDescanso], "+")], "-"); //Dará um número negativo
				$somaTempoDescanso = operarHorarios([$somaTempoDescanso, $excedente], "-"); //Será somado, pois o excedente é negativo
			}
	
			if($somaTempoAtivo > $tempoTrabalho && $somaTempoDescanso < $tempoDescanso){
				$mdc = "<a style='white-space: nowrap;'>".
							"<i style='color:orange;' title='{$baseErrMsg}\n\nDirigido: ".$somaTempoAtivo."\nDescansado: ".$somaTempoDescanso."' class='color_orange fa fa-warning'></i>".
						"</a>".
						"&nbsp;".$mdc
				;
				$f = count($intervalos);
			}
		}

		/**
		 * Percorrer intervalos e separar em intervalos de 6 em 6 horas
		 * Se houver algum intervalo de 6 horas com menos de 30 minutos de descanso, enviar o alerta.
		 */
		
		return $mdc;
	}

	function verificaTolerancia(string $saldoDiario, string $data, $idMotorista){
		if(empty($saldoDiario)){
			$saldoDiario = "00:00";
		}
		$saldoDiario = str_replace(["<b>", "</b>"], ["", ""], $saldoDiario);
		date_default_timezone_set("America/Recife");
		
		$tolerancia = mysqli_fetch_assoc(query(
			"SELECT par.para_tx_tolerancia
				FROM entidade en
				INNER JOIN parametro par ON en.enti_nb_parametro = par.para_nb_id
				WHERE en.enti_nb_id = '{$idMotorista}'"
		));

		$tolerancia = (empty($tolerancia["para_tx_tolerancia"]))? 0: $tolerancia["para_tx_tolerancia"];
		$tolerancia = intval($tolerancia);

		$saldoDiario = explode(":", $saldoDiario);
		$saldoEmMinutos = intval($saldoDiario[0])*60+($saldoDiario[0][0] == "-"? -1: 1)*intval($saldoDiario[1]);

		if($saldoEmMinutos < -($tolerancia)){
			$cor = "red";
			$classe = "color_red";
		}elseif($saldoEmMinutos > $tolerancia){
			$cor = "green";
			$classe = "color_green";
		}else{
			$cor = "blue";
			$classe = "color_blue";
		}

		$endossado = mysqli_fetch_all(
			query(
				"SELECT * FROM endosso 
					JOIN entidade ON endo_nb_entidade = enti_nb_id
					WHERE '{$data}' BETWEEN endo_tx_de AND endo_tx_ate
						AND enti_nb_id = {$idMotorista}
						AND endo_tx_status = 'ativo';"
			),
			MYSQLI_ASSOC
		);

		$title = "Ajuste de Ponto";
		$func = "ajustarPonto({$idMotorista},\"{$data}\"";
		$content = "<i style='color:{$cor};' class='{$classe} glyphicon glyphicon-pencil'>";
		if(count($endossado) > 0){
			$title .= " (endossado)";
			$func .= ", true";
			$content .= "(E)";
		}
		$func .= ")";

		$afastado = !empty(mysqli_fetch_assoc(query(
			"SELECT abon_nb_id FROM abono
				JOIN entidade ON abon_tx_matricula = enti_tx_matricula
				JOIN motivo ON abon_nb_motivo = moti_nb_id
				WHERE abon_tx_status = 'ativo'
					AND enti_nb_id = {$idMotorista}
					AND abon_tx_data = '{$data}'
					AND moti_tx_tipo = 'Afastamento'
			LIMIT 1;"
		)));

		$deFerias = !empty(mysqli_fetch_assoc(query(
			"SELECT * FROM ferias
				WHERE feri_tx_status = 'ativo'
					AND feri_nb_entidade = '{$idMotorista}'
					AND '{$data}' BETWEEN feri_tx_dataInicio AND feri_tx_dataFim
				LIMIT 1;"
		)));

		if($afastado){
			$title .= " (afastado)";
			$func = "";
		}elseif($deFerias){
			$title .= " (de férias)";
			$func = "";
			
		}

		$content .= "</i>";
		
		$retorno = "<a title='".$title."' onclick='{$func}'>{$content}</a>";
		return $retorno;
	}

	function setTotalResumo(array $keys): array{
		$totalResumo = [];
		foreach($keys as $key){
			$totalResumo[$key] = "00:00";
		}
		return $totalResumo;
	}

	function somarTotais(array &$totalResumo, array &$rows){
		$colunasASomar = array_keys(array_slice($rows[0], 7));
		foreach($rows as $row){
			foreach($colunasASomar as $col){
				if(!empty($row[$col])){
					$val = strip_tags($row[$col]);
					// Remove &nbsp; e outros espaços não-quebráveis antes de somar
					$val = html_entity_decode($val, ENT_HTML5, 'UTF-8');
					$val = trim(preg_replace('/\s+/', ' ', $val));
					// Extrai apenas o horário no formato HH:MM ou -HH:MM
					if(preg_match('/-?\d{1,10}:\d{2}/', $val, $m)){
						$val = $m[0];
					}
					$totalResumo[$col] = operarHorarios([$totalResumo[$col], $val], "+");
				}
			}
		}

		if($totalResumo["diffSaldo"][0] != "-" && $totalResumo["diffSaldo"] != "00:00"){
			$totalResumo["diffSaldo"] = "<b>{$totalResumo["diffSaldo"]}</b>";
		}
	}
