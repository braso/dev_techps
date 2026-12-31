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

if (!function_exists("periodoRelatorioNaoConformidade")) {
    /**
     * Intervalo efetivo do relatorio de Nao Conformidade Juridica para a
     * competencia. Respeita como o mes foi fechado (civil ou personalizado)
     * e limita o fim a ontem para nao apurar dia em aberto.
     *
     * @return array{inicio:DateTime,fim:DateTime,ativo:bool}
     */
    function periodoRelatorioNaoConformidade(int $empresaId, string $mesRef): array
    {
        $fechamento = periodoFechamentoEmpresaCompetencia($empresaId, $mesRef);
        if (!empty($fechamento["inicio"]) && !empty($fechamento["fim"])) {
            $inicio = new DateTime($fechamento["inicio"]);
            $fim = new DateTime($fechamento["fim"]);
            $ativo = ($fechamento["origem"] === "personalizado");
        } else {
            $periodo = periodoEndossoPeriodoRelatorio($empresaId, $mesRef);
            $inicio = new DateTime($periodo["inicio"]);
            $fim = new DateTime($periodo["fim"]);
            $ativo = !empty($periodo["ativo"]);
        }
        $ontem = (new DateTime())->modify("-1 day");
        if ($fim > $ontem) {
            $fim = clone $ontem;
        }
        if ($fim < $inicio) {
            $fim = clone $inicio;
        }
        return [
            "inicio" => $inicio,
            "fim" => $fim,
            "ativo" => $ativo,
        ];
    }
}

if (!function_exists("contarDiasPeriodoRelatorio")) {
    /**
     * Quantidade de dias corridos entre duas datas d/m/Y (inclusive).
     * Sem datas validas, cai para os dias do mes de referencia.
     */
    function contarDiasPeriodoRelatorio(?string $inicioBr, ?string $fimBr, string $mesFallback = ""): int
    {
        $inicioStr = trim((string)$inicioBr);
        $fimStr = trim((string)$fimBr);
        $ini = $inicioStr !== "" ? DateTime::createFromFormat("d/m/Y", $inicioStr) : false;
        $fim = $fimStr !== "" ? DateTime::createFromFormat("d/m/Y", $fimStr) : false;
        if ($ini && $fim && $fim >= $ini) {
            return intval($ini->diff($fim)->days) + 1;
        }
        if (preg_match('/^\d{4}-\d{2}/', $mesFallback)) {
            return intval(date("t", strtotime(substr($mesFallback, 0, 7) . "-01")));
        }
        return 0;
    }
}

if (!function_exists("periodoLegendaSaldoComConfig")) {
    /**
     * Resolve o periodo exibido na legenda do painel de saldo a partir da
     * configuracao de periodo da empresa:
     *   - periodo personalizado ativo e vigente na competencia: usa as datas dele;
     *   - caso contrario (desativado ou competencia anterior a vigencia): mes civil
     *     padrao, com o fim limitado a hoje quando a competencia e o mes atual.
     *
     * @return array{inicio:string,fim:string,personalizado:bool}
     */
    function periodoLegendaSaldoComConfig(array $config, string $mesRef, ?string $hoje = null): array
    {
        $mesRef = substr(trim($mesRef), 0, 7);
        $intervalo = periodoEndossoIntervaloRelatorio($config, $mesRef);
        if (!empty($intervalo["ativo"]) && !empty($intervalo["inicio"]) && !empty($intervalo["fim"])) {
            return [
                "inicio" => $intervalo["inicio"],
                "fim" => $intervalo["fim"],
                "personalizado" => true,
            ];
        }
        $dataMes = DateTime::createFromFormat("Y-m-d", $mesRef . "-01");
        if (!$dataMes) {
            return ["inicio" => "", "fim" => "", "personalizado" => false];
        }
        $hoje = ($hoje !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $hoje)) ? $hoje : date("Y-m-d");
        $fim = ($hoje < $dataMes->format("Y-m-t")) ? $hoje : $dataMes->format("Y-m-t");
        if ($fim < $dataMes->format("Y-m-01")) {
            $fim = $dataMes->format("Y-m-t");
        }
        return [
            "inicio" => $dataMes->format("Y-m-01"),
            "fim" => $fim,
            "personalizado" => false,
        ];
    }
}

if (!function_exists("periodoLegendaSaldoEmpresa")) {
    /**
     * Legenda do painel de saldo para a empresa/competencia: segue o periodo
     * configurado na empresa, independentemente de a competencia ja ter endosso.
     *
     * @return array{inicio:string,fim:string,personalizado:bool}
     */
    function periodoLegendaSaldoEmpresa(int $empresaId, string $mesRef): array
    {
        $config = $empresaId > 0
            ? periodoEndossoConfigEmpresa($empresaId)
            : periodoEndossoConfigNormalizar([]);
        return periodoLegendaSaldoComConfig($config, $mesRef);
    }
}

/* Modo debug{
		ini_set("display_errors", 1);
		error_reporting(E_ALL);
	//}*/
function campo_dataHora($nome, $variavel, $modificador, $tamanho, $extra = "") {
	$classe = "form-control input-sm campo-fit-content";

	if (!empty($_POST["errorFields"]) && in_array($variavel, $_POST["errorFields"])) {
		$classe .= " error-field";
	}

	if (empty($modificador)) {
		$dataHora = DateTime::createFromFormat("Y-m-d H:i", date("Y-m-d H:i"));
	} else {
		// converte de d/m/Y H:i para Y-m-d H:i
		$tempData = DateTime::createFromFormat("d/m/Y H:i", $modificador);
		$dataHora = DateTime::createFromFormat("Y-m-d H:i", $tempData->format("Y-m-d H:i"));
	}
	// $dataHora = DateTime::createFromFormat("Y-m-d H:i", date("Y-m-d H:i"));

	$dataScript =
		"<script type='text/javascript' src='".$_ENV["APP_PATH"].$_ENV["CONTEX_PATH"]."/js/moment.min.js'></script>
		<script type='text/javascript' src='".$_ENV["APP_PATH"].$_ENV["CONTEX_PATH"]."/js/daterangepicker.min.js'></script>
		<link rel='stylesheet' type='text/css' href='".$_ENV["APP_PATH"].$_ENV["CONTEX_PATH"]."/js/daterangepicker.css' />

		<script>
			$(function() {
				$('input[name=\"$variavel\"]').daterangepicker({
					singleDatePicker: true, // Seleciona apenas uma data
					timePicker: true, // Habilita a seleção de hora
					timePicker24Hour: true, // Usa o formato de 24 horas
					//timePickerIncrement: 30, // Incremento de 30 minutos
					opens: 'left',
					startDate: '".$dataHora->format("d/m/Y H:i")."',
					locale: {
						format: 'DD/MM/YYYY HH:mm', // Formato de exibição
						separator: ' - ',
						applyLabel: 'Aplicar',
						cancelLabel: 'Cancelar',
						customRangeLabel: 'Custom',
						daysOfWeek: ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'],
						monthNames: ['Janeiro', 'Fevereiro', 'Março', 'Abril', 'Maio', 'Junho', 'Julho', 'Agosto', 'Setembro', 'Outubro', 'Novembro', 'Dezembro'],
						firstDay: 1
					},
					minDate: moment().startOf('minute'),
				}, function(start, end, label) {
					// Atualiza o campo oculto com a data e hora selecionadas
					$('input[name=\"".$variavel."\"]').val(start.format('DD/MM/YYYY HH:mm'));
				});

				$('input[name=\"$variavel\"]').isOverwriteMode = true;

				// Máscara de entrada para data e hora
				$('input[name=\"$variavel\"]').inputmask({mask: ['99/99/9999 99:99'], placeholder: '01/01/2023 00:00'});
				$('input[name=\"$variavel\"]').css('min-width', 'max-content');
			});
		</script>";

	$campo =
		"<div class='col-sm-".$tamanho." margin-bottom-5 campo-fit-content'>
			<label>".$nome."</label>
			<input name='".$variavel."' id='".$variavel."' autocomplete='off' type='text' class='".$classe."' ".$extra.">
			<input name='".$variavel."' value='".$dataHora->format("Y-m-d H:i")."' autocomplete='off' type='hidden' class='".$classe."' ".$extra.">
		</div>";

	return $campo.$dataScript;
}
//Funções comuns aos paineis{
function calcPercs(array $values): array {
	$total = 0;
	foreach ($values as $value) {
		$total += $value;
	}

	if ($total == 0) {
		return array_pad([], sizeof($values), 0);
	}

	$percentuais = array_pad([], sizeof($values), 0);
	for ($f = 0; $f < sizeof($values); $f++) {
		$percentuais[$f] = $values[$f] / $total;
	}

	return $percentuais;
}

function salvarArquivo(string $path, string $fileName, string $data) {
	if (!is_dir($path)) {
		mkdir($path, 0755, true);
	}
	$data = json_encode($data, JSON_UNESCAPED_UNICODE);
	file_put_contents($path."/".$fileName, $data);
}
//}

//Funções de criação de cada painel{
function criar_relatorio_saldo() {
	//Conferir se os campos POST estão preenchidos{
	$camposObrig = ["busca_dataMes" => "Mês"];
	$errorMsg = conferirCamposObrig($camposObrig, $_POST);
	if (!empty($errorMsg)) {
		set_status("ERRO: ".$errorMsg);
		unset($_POST["acao"]);
		index();
		exit;
	}

	//}

	$dataMes = DateTime::createFromFormat("Y-m-d H:i:s", $_POST["busca_dataMes"]."-01 00:00:00");
	$dataFim = DateTime::createFromFormat("Y-m-d H:i:s", (date("Y-m-d") < $dataMes->format("Y-m-t") ? date("Y-m-d") : $dataMes->format("Y-m-t"))." 00:00:00");
	$periodoGeralSaldo = null;
	$periodoGeralSaldoMisto = false;

	$empresaIdsFiltro = [];
	if (!empty($_POST["empresa"])) {
		$empresaIdsFiltro = array_values(array_unique(array_filter(array_map('intval', explode(',', (string)$_POST["empresa"])))));
	}
	$filtroEmpresas = !empty($empresaIdsFiltro)
		? " AND empr_nb_id IN (".implode(',', $empresaIdsFiltro).")"
		: "";

	$empresas = mysqli_fetch_all(query(
		"SELECT empr_nb_id, empr_tx_nome FROM empresa"
			. " WHERE empr_tx_status = 'ativo'"
			. $filtroEmpresas
			. " ORDER BY empr_tx_nome ASC;"
	), MYSQLI_ASSOC);

	$totaisEmpresas = [
		"jornadaPrevista" 	=> "00:00",
		"jornadaEfetiva" 	=> "00:00",
		"HESemanal" 		=> "00:00",
		"HESabado" 			=> "00:00",
		"adicionalNoturno" 	=> "00:00",
		"esperaIndenizada" 	=> "00:00",
		"saldoAnterior" 	=> "00:00",
		"saldoPeriodo" 		=> "00:00",
		"saldoFinal" 		=> "00:00",
		"qtdMotoristas" 	=> 0
	];

	foreach ($empresas as $empresa) {
		$periodoLegendaSaldo = periodoLegendaSaldoEmpresa(intval($empresa["empr_nb_id"]), $dataMes->format("Y-m"));
		$dataInicioSaldoEmpresa = $periodoLegendaSaldo["inicio"];
		$dataFimSaldoEmpresa = $periodoLegendaSaldo["fim"];
		if ($periodoGeralSaldo === null) {
			$periodoGeralSaldo = [$dataInicioSaldoEmpresa, $dataFimSaldoEmpresa];
		} elseif ($periodoGeralSaldo !== [$dataInicioSaldoEmpresa, $dataFimSaldoEmpresa]) {
			$periodoGeralSaldoMisto = true;
		}

		$path = "./arquivos/saldos"."/".$dataMes->format("Y-m")."/".$empresa["empr_nb_id"];
		if (!is_dir($path)) {
			mkdir($path, 0755, true);
		}

		if (is_dir($path)) {
			$pasta = dir($path);
			while (($arquivo = $pasta->read()) !== false) {
				// Ignora os diretórios especiais '.' e '..'
				if ($arquivo != "." && $arquivo != "..") {
					$arquivoPath = $path."/".$arquivo;  // Caminho completo do 
					unlink($arquivoPath);  // Apaga o arquivo
				}
			}
			$pasta->close();
		}

		if (file_exists($path."/empresa_".$empresa["empr_nb_id"].".json")) {
			if (date("Y-m-d", filemtime($path."/empresa_".$empresa["empr_nb_id"].".json")) == date("Y-m-d")) {
				// continue;
			}
		}
		
		$motoristas = mysqli_fetch_all(query(
			"SELECT * FROM entidade
						LEFT JOIN empresa ON entidade.enti_nb_empresa = empresa.empr_nb_id
						LEFT JOIN parametro ON enti_nb_parametro = para_nb_id
						LEFT JOIN operacao ON  oper_nb_id = enti_tx_tipoOperacao
						LEFT JOIN grupos_documentos ON  grup_nb_id = enti_setor_id
						LEFT JOIN sbgrupos_documentos ON  sbgr_nb_id = enti_subSetor_id
						JOIN user ON user.user_nb_entidade = entidade.enti_nb_id
						WHERE enti_tx_status = 'ativo'
							AND enti_nb_empresa = '{$empresa["empr_nb_id"]}'
							AND user.user_tx_status = 'ativo'
							AND (
								(
									user.user_tx_nivel IN ('Funcionário', 'Motorista', 'Ajudante')
									AND EXISTS (
										SELECT 1 FROM usuario_perfil up
										JOIN perfil_acesso pa ON pa.perfil_nb_id = up.perfil_nb_id
										JOIN perfil_menu_item pmi ON pmi.perfil_nb_id = up.perfil_nb_id
										JOIN menu_item mi ON mi.menu_nb_id = pmi.menu_nb_id
										WHERE up.user_nb_id = user.user_nb_id
										AND up.ativo = 1
										AND pa.perfil_tx_status = 'ativo'
										AND pmi.perm_ver = 1
										AND mi.menu_tx_ativo = 1
										AND mi.menu_tx_path = '/batida_ponto.php'
									)
								)
								OR user.user_tx_nivel IN ('Terceirizado', 'Tercerizado')
							)
							".(!empty($_POST["motorista"]) ? "AND enti_nb_id = '{$_POST["motorista"]}'" : "")."
						ORDER BY enti_tx_nome ASC;"
		), MYSQLI_ASSOC);

		$rows = [];
		$statusEndossos = [
			"E" 	=> 0,
			"EP" 	=> 0,
			"N" 	=> 0
		];

		foreach ($motoristas as $motorista) {
			$cfgPeriodoSaldo = periodoEndossoConfigEmpresa(intval($empresa["empr_nb_id"]));
			{
				$mesRefSaldo = $dataMes->format("Y-m");
				$periodoSaldo = periodoEndossoCalcular($cfgPeriodoSaldo, $mesRefSaldo);
				$linhasPeriodoSaldo = empty($periodoSaldo["erro"]) ? periodoEndossoLinhasAtivas($motorista, $periodoSaldo["ref"]) : [];
				$montadoSaldo = !empty($linhasPeriodoSaldo) ? periodoEndossoMontar($motorista, $mesRefSaldo) : [];
				// Sem totalResumo (ex.: CSV do endosso indisponivel) cai no calculo
				// em aberto abaixo, em vez de gravar um EP zerado no painel.
				if(!empty($linhasPeriodoSaldo) && !empty($montadoSaldo) && !empty($montadoSaldo["totalResumo"])){
					$statusEndosso = strval($montadoSaldo["_status"] ?? "EP");
					$statusEndossos[$statusEndosso]++;
					$zerosSaldo = [
						"jornadaPrevista" => "00:00", "jornadaEfetiva" => "00:00",
						"HESemanal" => "00:00", "HESabado" => "00:00",
						"adicionalNoturno" => "00:00", "esperaIndenizada" => "00:00",
						"saldoPeriodo" => "00:00"
					];
					$saldoAnterior = !empty($periodoSaldo["inicio"])
						? periodoEndossoSaldoAnteriorOficial($motorista, $periodoSaldo["inicio"]) : "00:00";
					$saldoFinal = $saldoAnterior;
					$totaisSaldo = $zerosSaldo;
					// E (endosso final) e EP (previa dos parciais) trazem o totalResumo
					// do periodo fechado: no parcial sao os totais do trecho ja endossado.
					if(!empty($montadoSaldo["totalResumo"])){
						$trS = $montadoSaldo["totalResumo"];
						// Previa de parcial sem as colunas de horas no totalResumo (CSV
						// antigo/incompleto): soma os pontos gravados no proprio endosso
						// para o painel nao exibir o parcial zerado.
						if(!isset($trS["jornadaPrevista"]) && !isset($trS["diffJornadaEfetiva"])
							&& !empty($montadoSaldo["endo_tx_pontos"]) && is_array($montadoSaldo["endo_tx_pontos"])){
							$pontosPrevia = array_values(array_filter($montadoSaldo["endo_tx_pontos"], 'is_array'));
							if(!empty($pontosPrevia) && count($pontosPrevia[0]) > 7){
								$resumoPontos = setTotalResumo(array_slice(array_keys($pontosPrevia[0]), 7));
								somarTotais($resumoPontos, $pontosPrevia);
								$trS["jornadaPrevista"] = $resumoPontos["jornadaPrevista"] ?? "00:00";
								$trS["diffJornadaEfetiva"] = $resumoPontos["diffJornadaEfetiva"] ?? "00:00";
								$trS["he50"] = $resumoPontos["he50"] ?? "00:00";
								$trS["he100"] = $resumoPontos["he100"] ?? "00:00";
								$trS["adicionalNoturno"] = $resumoPontos["adicionalNoturno"] ?? "00:00";
								$trS["esperaIndenizada"] = $resumoPontos["esperaIndenizada"] ?? "00:00";
								$trS["diffSaldo"] = strip_tags(strval($resumoPontos["diffSaldo"] ?? "00:00"));
								$saldoAnteriorBase = !empty($trS["saldoAnterior"]) ? strval($trS["saldoAnterior"]) : $saldoAnterior;
								$trS["saldoAnterior"] = $saldoAnteriorBase;
								$trS["saldoFinal"] = operarHorarios([$saldoAnteriorBase, $trS["diffSaldo"]], "+");
							}
						}
						$saldoAnterior = strval($trS["saldoAnterior"] ?? $saldoAnterior);
						$totaisSaldo = [
							"jornadaPrevista" => strval($trS["jornadaPrevista"] ?? "00:00"),
							"jornadaEfetiva" => strval($trS["diffJornadaEfetiva"] ?? "00:00"),
							"HESemanal" => strval($trS["he50"] ?? "00:00"),
							"HESabado" => strval($trS["he100"] ?? "00:00"),
							"adicionalNoturno" => strval($trS["adicionalNoturno"] ?? "00:00"),
							"esperaIndenizada" => strval($trS["esperaIndenizada"] ?? "00:00"),
							"saldoPeriodo" => strval($trS["diffSaldo"] ?? "00:00"),
						];
						$saldoFinal = strval($trS["saldoFinal"] ?? $saldoAnterior);
					}
					$row = [
						"idMotorista" => $motorista["enti_nb_id"],
						"matricula" => $motorista["enti_tx_matricula"],
						"ocupacao" => $motorista["enti_tx_ocupacao"],
						"tipoOperacao" => $motorista["enti_tx_tipoOperacao"],
						"tipoOperacaoNome" => (!empty($motorista["oper_tx_nome"]) ? $motorista["oper_tx_nome"] : "Sem Cargo"),
						"nome" => $motorista["enti_tx_nome"],
						"statusEndosso" => $statusEndosso,
						"jornadaPrevista" => $totaisSaldo["jornadaPrevista"],
						"jornadaEfetiva" => $totaisSaldo["jornadaEfetiva"],
						"HESemanal" => $totaisSaldo["HESemanal"],
						"HESabado" => $totaisSaldo["HESabado"],
						"adicionalNoturno" => $totaisSaldo["adicionalNoturno"],
						"esperaIndenizada" => $totaisSaldo["esperaIndenizada"],
						"saldoAnterior" => $saldoAnterior,
						"saldoPeriodo" => $totaisSaldo["saldoPeriodo"],
						"saldoFinal" => $saldoFinal,
						"setor" => $motorista["enti_setor_id"],
						"setorNome" => $motorista["grup_tx_nome"],
						"subsetor" => $motorista["enti_subSetor_id"],
						"subsetorNome" => $motorista["sbgr_tx_nome"]
					];
					file_put_contents($path."/".$motorista["enti_nb_id"].".json", json_encode($row, JSON_UNESCAPED_UNICODE));
					$rows[] = $row;
					continue;
				}
			}

			//Status Endosso{
			$endossos = mysqli_fetch_all(query(
				"SELECT * FROM endosso"
					. " WHERE endo_tx_status = 'ativo'"
					. " AND endo_nb_entidade = '".$motorista["enti_nb_id"]."'"
					. " AND ("
					. "   (endo_tx_de  >= '".$dataMes->format("Y-m-d")."' AND endo_tx_de  <= '".$dataFim->format("Y-m-d")."')"
					. "OR (endo_tx_ate >= '".$dataMes->format("Y-m-d")."' AND endo_tx_ate <= '".$dataFim->format("Y-m-d")."')"
					. "OR (endo_tx_de  <= '".$dataMes->format("Y-m-d")."' AND endo_tx_ate >= '".$dataFim->format("Y-m-d")."')"
					. ");"
			), MYSQLI_ASSOC);

            // Ordenar endossos por data 'ate' para garantir ordem cronológica
            usort($endossos, function($a, $b) {
                return strtotime($a['endo_tx_ate']) - strtotime($b['endo_tx_ate']);
            });

			$statusEndosso = "N";
			if (count($endossos) >= 1) {
				$statusEndosso = "E";
				if (strtotime($dataMes->format("Y-m-d")) < strtotime($endossos[0]["endo_tx_de"]) || strtotime($dataFim->format("Y-m-d")) > strtotime($endossos[count($endossos) - 1]["endo_tx_ate"])) {
					$statusEndosso .= "P";
				}
			}
			$statusEndossos[$statusEndosso]++;
			//}

			//saldoAnterior{
			// $endossoCompleto = montarEndossoMes($dataMes, $motorista);

			// $saldoAnterior = $endossoCompleto["totalResumo"]["saldoAnterior"];
			$ultimoEndosso = mysqli_fetch_assoc(query(
				"SELECT endo_tx_filename FROM endosso"
					." WHERE endo_tx_status = 'ativo'"
						." AND (endo_tx_tipo IS NULL OR endo_tx_tipo = 'final')"
						." AND (endo_nb_consolidadoEm IS NULL OR endo_nb_consolidadoEm = 0)"
						." AND endo_nb_entidade = '".$motorista["enti_nb_id"]."'"
						." AND endo_tx_ate < '".$dataMes->format("Y-m-d")."'"
					." ORDER BY endo_tx_ate DESC"
					." LIMIT 1;"
			));
			
			$saldoAnterior = "";
			if(!empty($ultimoEndosso) && file_exists($_SERVER["DOCUMENT_ROOT"].$_ENV["APP_PATH"].$_ENV["CONTEX_PATH"]."/arquivos/endosso/".$ultimoEndosso["endo_tx_filename"].".csv")){
				$ultimoEndosso = lerEndossoCSV($ultimoEndosso["endo_tx_filename"]);
				$saldoAnterior = $ultimoEndosso["totalResumo"]["saldoFinal"];
			}elseif(!empty($motorista["enti_tx_banco"])){
				$saldoAnterior = !empty($motorista["enti_tx_banco"]) ? $motorista["enti_tx_banco"] : "00:00";
				$saldoAnterior = $saldoAnterior[0] == "0" && strlen($saldoAnterior) > 5? substr($saldoAnterior, 1): $saldoAnterior;
			}
			//}

			$totaisMot = [
				"jornadaPrevista" 	=> "00:00",
				"jornadaEfetiva" 	=> "00:00",
				"HESemanal" 		=> "00:00",
				"HESabado" 			=> "00:00",
				"adicionalNoturno" 	=> "00:00",
				"esperaIndenizada" 	=> "00:00",
				"saldoPeriodo" 		=> "00:00",
				"saldoFinal" 		=> "00:00"
			];

			// Inicializar saldoFinal
			$totaisMot["saldoFinal"] = $saldoAnterior;

			for ($dia = new DateTime($dataMes->format("Y-m-d")); $dia <= $dataFim; $dia->modify("+1 day")) {
				$diaPonto = diaDetalhePonto($motorista, $dia->format("Y-m-d"));
				$diaPonto = aplicarToleranciaSaldoDiario($motorista, $diaPonto);
				
				//Formatando informações{
				foreach (array_keys($diaPonto) as $f) {
					if (in_array($f, ["data", "diaSemana"])) {
						continue;
					}
					if (strlen($diaPonto[$f]) > 5) {
						$diaPonto[$f] = preg_replace("/.*&nbsp;/", "", $diaPonto[$f]);
						if (is_int(preg_match_all("/(-?\d{2,4}:\d{2})/", $diaPonto[$f], $matches))) {
							$diaPonto[$f] = array_pop($matches[1]);
						} else {
							$diaPonto[$f] = "";
						}
					}
				}
				//}


				$diaPonto["he50"]              = !empty($diaPonto["he50"]) ? $diaPonto["he50"] : "00:00";
				$diaPonto["he100"]             = !empty($diaPonto["he100"]) ? $diaPonto["he100"] : "00:00";

				$totaisMot["jornadaPrevista"]  = somarHorarios([$totaisMot["jornadaPrevista"],  $diaPonto["jornadaPrevista"]]);
				$totaisMot["jornadaEfetiva"]   = somarHorarios([$totaisMot["jornadaEfetiva"],   $diaPonto["diffJornadaEfetiva"]]);
				$totaisMot["HESemanal"]        = somarHorarios([$totaisMot["HESemanal"],        $diaPonto["he50"]]);
				$totaisMot["HESabado"]         = somarHorarios([$totaisMot["HESabado"],         $diaPonto["he100"]]);
				$totaisMot["adicionalNoturno"] = somarHorarios([$totaisMot["adicionalNoturno"], $diaPonto["adicionalNoturno"]]);
				$totaisMot["esperaIndenizada"] = somarHorarios([$totaisMot["esperaIndenizada"], $diaPonto["esperaIndenizada"]]);
                
				$totaisMot["saldoPeriodo"]     = somarHorarios([$totaisMot["saldoPeriodo"],     $diaPonto["diffSaldo"]]);
                
                $totaisMot["saldoFinal"] = somarHorarios([$totaisMot["saldoFinal"], $diaPonto["diffSaldo"]]);
			}

			$row = [
				"idMotorista" 		=> $motorista["enti_nb_id"],
				"matricula" 		=> $motorista["enti_tx_matricula"],
				"ocupacao" 			=> $motorista["enti_tx_ocupacao"],
				"tipoOperacao" 		=> $motorista["enti_tx_tipoOperacao"],
                "tipoOperacaoNome" 	=> (!empty($motorista["oper_tx_nome"]) ? $motorista["oper_tx_nome"] : "Sem Cargo"),
				"nome" 				=> $motorista["enti_tx_nome"],
				"statusEndosso" 	=> $statusEndosso,
				"jornadaPrevista" 	=> $totaisMot["jornadaPrevista"],
				"jornadaEfetiva" 	=> $totaisMot["jornadaEfetiva"],
				"HESemanal" 		=> $totaisMot["HESemanal"],
				"HESabado" 			=> $totaisMot["HESabado"],
				"adicionalNoturno" 	=> $totaisMot["adicionalNoturno"],
				"esperaIndenizada" 	=> $totaisMot["esperaIndenizada"],

				"saldoAnterior" 	=> $saldoAnterior,
				"saldoPeriodo" 		=> $totaisMot["saldoPeriodo"],
				"saldoFinal" 		=> $totaisMot["saldoFinal"],

				"setor" 			=> $motorista["enti_setor_id"],
				"setorNome" 		=> $motorista["grup_tx_nome"],
				"subsetor" 			=> $motorista["enti_subSetor_id"],
				"subsetorNome" 		=> $motorista["sbgr_tx_nome"]
			];
			$nomeArquivo = $motorista["enti_nb_id"].".json";
			file_put_contents($path."/".$nomeArquivo, json_encode($row, JSON_UNESCAPED_UNICODE));

			$rows[] = $row;
		}


		$totaisEmpr = [
			"jornadaPrevista" => "00:00",
			"jornadaEfetiva" => "00:00",
			"HESemanal" => "00:00",
			"HESabado" => "00:00",
			"adicionalNoturno" => "00:00",
			"esperaIndenizada" => "00:00",
			"saldoAnterior" => "00:00",
			"saldoPeriodo" => "00:00",
			"saldoFinal" => "00:00"
		];

		foreach ($rows as $row) {
			$totaisEmpr["jornadaPrevista"]  = operarHorarios([$totaisEmpr["jornadaPrevista"], $row["jornadaPrevista"]], "+");
			$totaisEmpr["jornadaEfetiva"]   = operarHorarios([$totaisEmpr["jornadaEfetiva"], $row["jornadaEfetiva"]], "+");
			$totaisEmpr["HESemanal"]        = operarHorarios([$totaisEmpr["HESemanal"], $row["HESemanal"]], "+");
			$totaisEmpr["HESabado"]         = operarHorarios([$totaisEmpr["HESabado"], $row["HESabado"]], "+");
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
		$empresa["dataInicio"] = $dataInicioSaldoEmpresa;
		$empresa["dataFim"] = $dataFimSaldoEmpresa;
		if (array_sum(array_values($statusEndossos)) != 0) {
			$empresa["percEndossado"] = ($statusEndossos["E"]) / array_sum(array_values($statusEndossos));
		} else {
			$empresa["percEndossado"] = 0;
		}

		file_put_contents($path."/empresa_".$empresa["empr_nb_id"].".json", json_encode($empresa));
	}

	$dataInicioSaldoGeral = ($periodoGeralSaldo !== null && !$periodoGeralSaldoMisto)
		? $periodoGeralSaldo[0]
		: $dataMes->format("Y-m-d");
	$dataFimSaldoGeral = ($periodoGeralSaldo !== null && !$periodoGeralSaldoMisto)
		? $periodoGeralSaldo[1]
		: $dataFim->format("Y-m-d");
	$pathGeral = "./arquivos/saldos"."/".$dataMes->format("Y-m");
	if (empty($_POST["empresa"])) {
		$totaisEmpresas["dataInicio"] = $dataInicioSaldoGeral;
		$totaisEmpresas["dataFim"] = $dataFimSaldoGeral;
		file_put_contents($pathGeral."/empresas.json", json_encode($totaisEmpresas));
	} else {
		if (!file_exists($pathGeral."/empresas.json")) {
			$totaisEmpresas = [
				"dataInicio" => $dataInicioSaldoGeral,
				"dataFim" => $dataFimSaldoGeral,
				"jornadaPrevista" => "00:00",
				"jornadaEfetiva" => "00:00",
				"HESemanal" => "00:00",
				"HESabado" => "00:00",
				"adicionalNoturno" => "00:00",
				"esperaIndenizada" => "00:00",
				"saldoAnterior" => "00:00",
				"saldoPeriodo" => "00:00",
				"saldoFinal" => "00:00",
				"qtdMotoristas" => 0
			];
			file_put_contents($pathGeral."/empresas.json", json_encode($totaisEmpresas));
		} else {
			$content = file_get_contents($pathGeral."/empresas.json");
			file_put_contents($pathGeral."/empresas.json", $content);
		}
	}
	return;
}

function criar_relatorio_endosso() {
	$mes = new DateTime($_POST["busca_data"]."-01");
	$fimMes = new DateTime($mes->format("Y-m-t"));

	$empresaIdsFiltro = [];
	if(!empty($_POST["empresa"])){
		$empresaIdsFiltro = array_values(array_unique(array_filter(array_map('intval', explode(',', (string)$_POST["empresa"])), function($v){ return $v > 0; })));
	}

	$empresas = mysqli_fetch_all(query(
		"SELECT empr_nb_id, empr_tx_nome FROM empresa"
			. " WHERE empr_tx_status = 'ativo'"
			. (!empty($empresaIdsFiltro) ? " AND empr_nb_id IN (".implode(',', $empresaIdsFiltro).")" : "")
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

	$periodoGeralRel = null;
	$periodoGeralRelMisto = false;

	foreach ($empresas as $empresa) {
		$fechamentoRelEmpresa = periodoFechamentoEmpresaCompetencia(intval($empresa["empr_nb_id"]), $mes->format("Y-m"));
		if (!empty($fechamentoRelEmpresa["inicio"]) && !empty($fechamentoRelEmpresa["fim"])) {
			$dataInicioRelEmpresa = $fechamentoRelEmpresa["inicio"];
			$dataFimRelEmpresa = $fechamentoRelEmpresa["fim"];
		} else {
			$periodoRelEmpresa = periodoEndossoPeriodoRelatorio(intval($empresa["empr_nb_id"]), $mes->format("Y-m"));
			$dataInicioRelEmpresa = $periodoRelEmpresa["inicio"];
			$dataFimRelEmpresa = $periodoRelEmpresa["fim"];
		}
		if ($periodoGeralRel === null) {
			$periodoGeralRel = [$dataInicioRelEmpresa, $dataFimRelEmpresa];
		} elseif ($periodoGeralRel !== [$dataInicioRelEmpresa, $dataFimRelEmpresa]) {
			$periodoGeralRelMisto = true;
		}
		$path = "./arquivos/endossos"."/".$mes->format("Y-m")."/".$empresa["empr_nb_id"];
		if (!is_dir($path)) {
			mkdir($path, 0755, true);
		}

		if (is_dir($path)) {
			$pasta = dir($path);
			while (($arquivo = $pasta->read()) !== false) {
				// Ignora os diretórios especiais "." e ".."
				if ($arquivo != "." && $arquivo != "..") {
					$arquivoPath = $path."/".$arquivo;  // Caminho completo do 
					unlink($arquivoPath);  // Apaga o arquivo
				}
			}
			$pasta->close();
		}

		$filtroOcupacao = " AND enti_tx_ocupacao IN ('Motorista', 'Ajudante', 'Funcionário')";

		$motoristas = mysqli_fetch_all(query(
			"SELECT entidade.*, parametro.*,
			operacao.oper_tx_nome, sbgrupos_documentos.sbgr_tx_nome , grupos_documentos.grup_tx_nome FROM entidade"
				. " LEFT JOIN parametro ON enti_nb_parametro = para_nb_id"
				. " LEFT JOIN operacao ON oper_nb_id = enti_tx_tipoOperacao"
				. " LEFT JOIN grupos_documentos ON  grup_nb_id = enti_setor_id"
				. " LEFT JOIN sbgrupos_documentos ON  sbgr_nb_id = enti_subSetor_id"
				. " JOIN user ON user.user_nb_entidade = entidade.enti_nb_id"
				. " WHERE enti_tx_status = 'ativo'"
				. " AND DATE_FORMAT(enti_tx_dataCadastro, '%Y-%m') <= '{$mes->format("Y-m")}'"
				. " AND enti_nb_empresa = ".$empresa["empr_nb_id"]
				. " ".$filtroOcupacao
				. " AND user.user_tx_status = 'ativo'"
				. " AND ("
					. " user.user_tx_nivel IN ('Funcionário', 'Motorista', 'Ajudante')"
					. " AND EXISTS ("
						. " SELECT 1 FROM usuario_perfil up"
						. " JOIN perfil_acesso pa ON pa.perfil_nb_id = up.perfil_nb_id"
						. " JOIN perfil_menu_item pmi ON pmi.perfil_nb_id = up.perfil_nb_id"
						. " JOIN menu_item mi ON mi.menu_nb_id = pmi.menu_nb_id"
						. " WHERE up.user_nb_id = user.user_nb_id"
						. " AND up.ativo = 1"
						. " AND pa.perfil_tx_status = 'ativo'"
						. " AND pmi.perm_ver = 1"
						. " AND mi.menu_tx_ativo = 1"
						. " AND mi.menu_tx_path = '/batida_ponto.php'"
					. " )"
				. " )"
				. " ORDER BY enti_tx_nome ASC;"
		), MYSQLI_ASSOC);

		$rows = [];
		$statusEndossos = [
			"E" => 0,
			"EP" => 0,
			"N" => 0
		];
		foreach ($motoristas as $motorista) {
			if (substr($motorista["enti_tx_admissao"], 0, 7) <= $mes->format("Y-m")) {
				$cfgPeriodoEndosso = periodoEndossoConfigEmpresa(intval($empresa["empr_nb_id"]));
				{
					$mesRefEndosso = $mes->format("Y-m");
					$periodoEndosso = periodoEndossoCalcular($cfgPeriodoEndosso, $mesRefEndosso);
					$linhasPeriodoEndosso = empty($periodoEndosso["erro"]) ? periodoEndossoLinhasAtivas($motorista, $periodoEndosso["ref"]) : [];
					if(!empty($linhasPeriodoEndosso)){
						$montadoEndosso = periodoEndossoMontar($motorista, $mesRefEndosso);
						$statusEndosso = strval($montadoEndosso["_status"] ?? "EP");
						$statusEndossos[$statusEndosso]++;
						$zerosEndosso = [
							"jornadaPrevista" => "00:00", "jornadaEfetiva" => "00:00",
							"he50APagar" => "00:00", "he100APagar" => "00:00",
							"adicionalNoturno" => "00:00", "esperaIndenizada" => "00:00",
							"saldoPeriodo" => "00:00", "saldoFinal" => "00:00"
						];
						$saldoAnterior = !empty($periodoEndosso["inicio"])
							? periodoEndossoSaldoAnteriorOficial($motorista, $periodoEndosso["inicio"]) : "00:00";
						$totaisMot = $zerosEndosso;
						$totaisMot["saldoFinal"] = $saldoAnterior;
						if($statusEndosso === "E" && !empty($montadoEndosso["totalResumo"])){
							$trE = $montadoEndosso["totalResumo"];
							$saldoAnterior = strval($trE["saldoAnterior"] ?? $saldoAnterior);
							$totaisMot = [
								"jornadaPrevista" => strval($trE["jornadaPrevista"] ?? "00:00"),
								"jornadaEfetiva" => strval($trE["diffJornadaEfetiva"] ?? "00:00"),
								"he50APagar" => strval($trE["he50APagar"] ?? "00:00"),
								"he100APagar" => strval($trE["he100APagar"] ?? "00:00"),
								"adicionalNoturno" => strval($trE["adicionalNoturno"] ?? "00:00"),
								"esperaIndenizada" => strval($trE["esperaIndenizada"] ?? "00:00"),
								"saldoPeriodo" => strval($trE["diffSaldo"] ?? "00:00"),
								"saldoFinal" => strval($trE["saldoFinal"] ?? "00:00"),
							];
						}
						$row = [
							"idMotorista" => $motorista["enti_nb_id"],
							"matricula" => $motorista["enti_tx_matricula"],
							"nome" => $motorista["enti_tx_nome"],
							"ocupacao" => $motorista["enti_tx_ocupacao"],
							"tipoOperacao" => $motorista["enti_tx_tipoOperacao"],
							"tipoOperacaoNome" => (!empty($motorista["oper_tx_nome"]) ? $motorista["oper_tx_nome"] : "Sem Cargo"),
							"statusEndosso" => $statusEndosso,
							"jornadaPrevista" => $totaisMot["jornadaPrevista"],
							"jornadaEfetiva" => $totaisMot["jornadaEfetiva"],
							"he50APagar" => $totaisMot["he50APagar"],
							"he100APagar" => $totaisMot["he100APagar"],
							"adicionalNoturno" => $totaisMot["adicionalNoturno"],
							"esperaIndenizada" => $totaisMot["esperaIndenizada"],
							"saldoAnterior" => $saldoAnterior,
							"saldoPeriodo" => $totaisMot["saldoPeriodo"],
							"saldoFinal" => $totaisMot["saldoFinal"],
							"setor" => $motorista["enti_setor_id"],
							"setorNome" => $motorista["grup_tx_nome"],
							"subsetor" => $motorista["enti_subSetor_id"],
							"subsetorNome" => $motorista["sbgr_tx_nome"],
							"inicioEscala" => "",
							"fimEscala" => ""
						];
						file_put_contents($path."/".$motorista["enti_nb_id"].".json", json_encode($row, JSON_UNESCAPED_UNICODE));
						$rows[] = $row;
						continue;
					}
				}
				$endossos = mysqli_fetch_all(query(
					"SELECT * FROM endosso"
						." WHERE endo_tx_status = 'ativo'"
						." AND endo_nb_entidade = '{$motorista["enti_nb_id"]}'"
						." AND ("
						."   (endo_tx_de  >= '".$mes->format("Y-m-01")."' AND endo_tx_de  <= '".$mes->format("Y-m-t")."')"
						."OR (endo_tx_ate >= '".$mes->format("Y-m-01")."' AND endo_tx_ate <= '".$mes->format("Y-m-t")."')"
						."OR (endo_tx_de  <= '".$mes->format("Y-m-01")."' AND endo_tx_ate >= '".$mes->format("Y-m-t")."')"
						.")"
						." ORDER BY endo_tx_ate;"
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
					$endossoCompleto = montarEndossoMes($mes, $motorista);
					$saldoAnterior = $endossoCompleto["totalResumo"]["saldoAnterior"] ?? "00:00";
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

						$totaisMot["jornadaPrevista"]     = $endossoCompleto["totalResumo"]["jornadaPrevista"]     ?? "00:00";
						$totaisMot["jornadaEfetiva"]      = $endossoCompleto["totalResumo"]["diffJornadaEfetiva"]   ?? "00:00";
						$totaisMot["he50APagar"]          = $endossoCompleto["totalResumo"]["he50APagar"]           ?? "00:00";
						$totaisMot["he100APagar"]         = $endossoCompleto["totalResumo"]["he100APagar"]          ?? "00:00";
						$totaisMot["adicionalNoturno"]    = $endossoCompleto["totalResumo"]["adicionalNoturno"]     ?? "00:00";
						$totaisMot["esperaIndenizada"]    = $endossoCompleto["totalResumo"]["esperaIndenizada"]     ?? "00:00";
						$totaisMot["saldoPeriodo"]        = $endossoCompleto["totalResumo"]["diffSaldo"]            ?? "00:00";
						$totaisMot["saldoFinal"]          = $endossoCompleto["totalResumo"]["saldoFinal"]           ?? "00:00";
						if(empty($endossoCompleto["endo_tx_max50APagar"])){
							$endossoCompleto["endo_tx_max50APagar"] = "00:00";
						}

						// $aPagar2 = calcularHorasAPagar(strip_tags($endossoCompleto["totalResumo"]["diffSaldo"]), $endossoCompleto["totalResumo"]["saldoBruto"] ?? "00:00", $endossoCompleto["totalResumo"]["he50"] ?? "00:00", 
						// $endossoCompleto["totalResumo"]["he100"]?? "00:00", $endossoCompleto["endo_tx_max50APagar"]?? "00:00", 
						// ($motorista["para_tx_pagarHEExComPerNeg"]?? "nao"));
						// $aPagar2 = operarHorarios($aPagar2, "+");
						// $totaisMot["saldoFinal"]        = operarHorarios([$endossoCompleto["totalResumo"]["saldoBruto"], $aPagar2], "-");
					}

				$row = [
					"idMotorista" => $motorista["enti_nb_id"],
					"matricula" => $motorista["enti_tx_matricula"],
					"nome" => $motorista["enti_tx_nome"],
					"ocupacao" => $motorista["enti_tx_ocupacao"],
					"tipoOperacao" => $motorista["enti_tx_tipoOperacao"],
                    "tipoOperacaoNome" => (!empty($motorista["oper_tx_nome"]) ? $motorista["oper_tx_nome"] : "Sem Cargo"),
					"statusEndosso" => $statusEndosso,
					"jornadaPrevista" => $totaisMot["jornadaPrevista"],
					"jornadaEfetiva" => $totaisMot["jornadaEfetiva"],
					"he50APagar" => $totaisMot["he50APagar"],
					"he100APagar" => $totaisMot["he100APagar"],
					"adicionalNoturno" => $totaisMot["adicionalNoturno"],
					"esperaIndenizada" => $totaisMot["esperaIndenizada"],
					"saldoAnterior" => $saldoAnterior,
					"saldoPeriodo" => $totaisMot["saldoPeriodo"],
					"saldoFinal" => $totaisMot["saldoFinal"],

					"setor" 			=> $motorista["enti_setor_id"],
					"setorNome" 		=> $motorista["grup_tx_nome"],
					"subsetor" 			=> $motorista["enti_subSetor_id"],
					"subsetorNome" 		=> $motorista["sbgr_tx_nome"],
					"inicioEscala" 		=> $dia["inicioEscala"] ?? "",
					"fimEscala" 		=> $dia["fimEscala"] ?? ""
				];

				$nomeArquivo = $motorista["enti_nb_id"].".json";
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
			$empresa["dataInicio"] = date("d/m/Y", strtotime($dataInicioRelEmpresa));
			$empresa["dataFim"] = date("d/m/Y", strtotime($dataFimRelEmpresa));
			if(array_sum(array_values($statusEndossos)) == 0){
			    $empresa["percEndossado"] = 0;
			}else{
			    $empresa["percEndossado"] = ($statusEndossos["E"]) / array_sum(array_values($statusEndossos));
			}


		file_put_contents($path."/empresa_".$empresa["empr_nb_id"].".json", json_encode($empresa));
	}

	$dataInicioRelGeral = ($periodoGeralRel !== null && !$periodoGeralRelMisto)
		? date("d/m/Y", strtotime($periodoGeralRel[0]))
		: $mes->format("01/m/Y");
	$dataFimRelGeral = ($periodoGeralRel !== null && !$periodoGeralRelMisto)
		? date("d/m/Y", strtotime($periodoGeralRel[1]))
		: $mes->format("t/m/Y");
	$pathGeral = "./arquivos/endossos"."/".$mes->format("Y-m");
	if (empty($_POST["empresa"])) {
		$totaisEmpresas["dataInicio"] = $dataInicioRelGeral;
		$totaisEmpresas["dataFim"] = $dataFimRelGeral;
		file_put_contents($pathGeral."/empresas.json", json_encode($totaisEmpresas));
	} else {
		if (!file_exists($pathGeral."/empresas.json")) {
			$totaisEmpresas = [
				"dataInicio" => $dataInicioRelGeral,
				"dataFim" => $dataFimRelGeral
			];
			file_put_contents($pathGeral."/empresas.json", json_encode($totaisEmpresas));
		} else {
			$content = file_get_contents($pathGeral."/empresas.json");
			file_put_contents($pathGeral."/empresas.json", $content);
		}
	}

	return;
}

function criar_relatorio_jornada() {

	$dataAtual = new DateTime();

	$campos = ["fimJornada", "inicioRefeicao", "fimRefeicao"];

	$path = "./arquivos/jornada"."/".$_POST["empresa"];
	if (!is_dir($path)) {
		mkdir($path, 0755, true);
	}

	$filtroOcupacao = "";
	if (!empty($_POST["busca_ocupacao"])) {
		$filtroOcupacao = "AND enti_tx_ocupacao IN ('{$_POST["busca_ocupacao"]}')";
	}

	if (!empty($_POST["operacao"])) {
		$filtroOperacao = "AND oper_nb_id IN ('{$_POST["operacao"]}')";
	}

	if (!empty($_POST["busca_setor"])) {
		$filtroSetor= "AND enti_setor_id IN ('{$_POST["busca_setor"]}')";
	}
	if (!empty($_POST["busca_subsetor"])) {
		$filtroSubSetor = "AND enti_subSetor_id IN ('{$_POST["busca_subsetor"]}')";
	}

	$motoristas = mysqli_fetch_all(query(
		"SELECT entidade.*, 
				empresa.empr_nb_parametro AS param_empresa, 
				user.user_tx_nivel, 
				user.user_nb_id,
				operacao.oper_tx_nome,
				grupos_documentos.grup_tx_nome,
				sbgrupos_documentos.sbgr_tx_nome,
				COALESCE(p_entidade.para_tx_nome, p_empresa.para_tx_nome) AS parametro_nome
		FROM entidade
		LEFT JOIN operacao ON oper_nb_id = enti_tx_tipoOperacao
		LEFT JOIN grupos_documentos ON grup_nb_id = enti_setor_id
		LEFT JOIN sbgrupos_documentos ON sbgr_nb_id = enti_subSetor_id
		LEFT JOIN empresa ON entidade.enti_nb_empresa = empresa.empr_nb_id
		LEFT JOIN parametro AS p_entidade ON p_entidade.para_nb_id = entidade.enti_nb_parametro
		LEFT JOIN parametro AS p_empresa ON p_empresa.para_nb_id = empresa.empr_nb_parametro
		JOIN user ON user.user_nb_entidade = entidade.enti_nb_id
		WHERE enti_tx_status = 'ativo'
			AND user.user_tx_status = 'ativo'
			AND enti_nb_empresa = {$_POST["empresa"]}
			{$filtroOcupacao}
			{$filtroOperacao}
			{$filtroSetor}
			{$filtroSubSetor}
			AND (
				user.user_tx_nivel IN ('Funcionário', 'Motorista', 'Ajudante')
				AND EXISTS (
					SELECT 1 FROM usuario_perfil up
					JOIN perfil_acesso pa ON pa.perfil_nb_id = up.perfil_nb_id
					JOIN perfil_menu_item pmi ON pmi.perfil_nb_id = up.perfil_nb_id
					JOIN menu_item mi ON mi.menu_nb_id = pmi.menu_nb_id
					WHERE up.user_nb_id = user.user_nb_id
						AND up.ativo = 1
						AND pa.perfil_tx_status = 'ativo'
						AND pmi.perm_ver = 1
						AND mi.menu_tx_ativo = 1
						AND mi.menu_tx_path = '/batida_ponto.php'
				)
			)
		ORDER BY enti_tx_nome ASC;"
	), MYSQLI_ASSOC);

	$pasta = dir($path);
	while (($arquivo = $pasta->read()) !== false) {
		// Ignora os diretórios especiais "." e ".."
		if ($arquivo != "." && $arquivo != "..") {
			$arquivoPath = $path."/".$arquivo;  // Caminho completo do arquivo
			unlink($arquivoPath);  // Apaga o arquivo
		}
	}
	$pasta->close();

	foreach ($motoristas as $motorista) {
		if (empty($motorista['enti_nb_parametro']) && !empty($motorista['param_empresa'])) {
			$motorista['enti_nb_parametro'] = $motorista['param_empresa'];
		}
		
		$row = [];
		$arrayDias = [];
		$datasPontosAbertos = mysqli_fetch_all(query(
			" SELECT p.pont_tx_data
					FROM ponto p"
				. " WHERE p.pont_tx_matricula = '{$motorista["enti_tx_matricula"]}'"
				. " AND p.pont_tx_status = 'ativo'"
				. " AND p.pont_tx_tipo = 1"
				. " ORDER BY p.pont_tx_data DESC -- Ordena pela data em ordem decrescente
					LIMIT 1;"
		), MYSQLI_ASSOC);

		foreach ($datasPontosAbertos as $datas) {
			/* A jornada só é aberta se NÃO existe batida de fim depois do último
			   início. Antes a tela decidia isso contando horários dentro do mesmo
			   dia-calendário, então uma jornada encerrada na madrugada seguinte
			   (ou já encerrada) continuava listada como aberta para sempre. */
			$fimDepoisDoInicio = mysqli_fetch_assoc(query(
				"SELECT p.pont_tx_data
				   FROM ponto p
				  WHERE p.pont_tx_matricula = ?
				    AND p.pont_tx_status = 'ativo'
				    AND p.pont_tx_tipo = 2
				    AND p.pont_tx_data > ?
				  ORDER BY p.pont_tx_data ASC
				  LIMIT 1",
				"ss",
				[$motorista["enti_tx_matricula"], $datas["pont_tx_data"]]
			));
			if (!empty($fimDepoisDoInicio["pont_tx_data"])) {
				continue;   // jornada encerrada: não entra no relatório de jornada aberta
			}

			$endossos = mysqli_fetch_all(query(
				"SELECT endo_tx_de, endo_tx_ate"
					. " FROM `endosso`"
					. " where endo_nb_entidade = '{$motorista["enti_nb_id"]}'"
					. " AND '{$datas["pont_tx_data"]}' BETWEEN endo_tx_de AND endo_tx_ate"
			), MYSQLI_ASSOC);
			if (empty($endossos)) {
				$date = DateTime::createFromFormat("Y-m-d H:i:s", $datas["pont_tx_data"]);
				$arrayDias[] = $date->format("Y-m-d");
			}
		}

		foreach ($arrayDias as $dia) {
			$dia = diaDetalhePonto($motorista, $dia);

			$descanso = "";
			$espera = "";
			$jornada = "";
			$jornadaEfetiva = "";
			$refeicao = "";
			$repouso = "";

			$dataItem = DateTime::createFromFormat("d/m/Y", $dia["data"]);
			$diferenca = $dataAtual->diff($dataItem);
			$diaDiferenca = $diferenca->days;

			if (strpos($dia["fimJornada"], "fa fa-warning") !== false) {
				$fimJornada = true;
			} else {
				$horaInicio = preg_replace("/<strong>.*?<\/strong>/", "", $dia["inicioJornada"]);
				$horaFim = preg_replace("/<strong>.*?<\/strong>/", "", $dia["fimJornada"]);
				$horaRemoverExtraI = preg_replace("/[^0-9:]/", " ", $horaInicio);
				$horaRemoverExtraF = preg_replace("/\s*D\+\d+/", "", $horaFim);
				$horaRemoverHtmlF = str_replace(["<br>", "<br/>", "<br />"], " ", $horaRemoverExtraF);
				$inicio = explode(" ", $horaRemoverExtraI);
				$fim = explode(" ", $horaRemoverHtmlF);
				$filtraInicio = array_filter($inicio);
				$filtraFim = array_filter($fim);
				if (sizeof($filtraInicio) == sizeof($filtraFim) || sizeof($filtraInicio) < sizeof($filtraFim)) {
					$fimJornada = false;
				} else {
					$fimJornada = true;
				}
			}

			if (strpos($dia["inicioJornada"], "fa fa-warning") === false && $fimJornada) {
				// Verificação da refeição
				$inicioRefeicaoWarning = is_int(strpos($dia["inicioRefeicao"], "fa-warning"));
				$fimRefeicaoWarning = is_int(strpos($dia["fimRefeicao"], "fa-warning"));
				$diffRefeicaoInfo = is_int(strpos($dia["diffRefeicao"], "fa-info-circle")) && is_int(strpos($dia["diffRefeicao"], "color:red;"));
				$diffRefeicaoWarning = is_int(strpos($dia["diffRefeicao"], "fa-warning"));

				if ($inicioRefeicaoWarning && $fimRefeicaoWarning) {
					$refeicao = "";
				} elseif ($inicioRefeicaoWarning || $fimRefeicaoWarning || (!empty($dia["inicioRefeicao"]) && empty($dia["fimRefeicao"]))) {
					$refeicao = "*";
				} elseif ($diffRefeicaoInfo && !$diffRefeicaoWarning) {
					$refeicao = "*";
				} elseif ($dia["diffRefeicao"] != "00:00") {
					$refeicao = $dia["diffRefeicao"];
				} else {
					$refeicao = "";
				}

				// Verificação do descanso
				$descanso = (trim($dia["diffDescanso"]) == "00:00") ? "" : (
					is_int(strpos($dia["diffDescanso"], "fa-info-circle"))
					&& is_int(strpos($dia["diffDescanso"], "color:red;"))
					&& !is_int(strpos($dia["diffDescanso"], "fa fa-warning")) ? "*" : $dia["diffDescanso"]
				);

				// Verificação da espera
				$espera = ($dia["diffEspera"] == "00:00") ? "" : (
					is_int(strpos($dia["diffEspera"], "fa-info-circle"))
					&& is_int(strpos($dia["diffEspera"], "color:red;"))
					&& !is_int(strpos($dia["diffEspera"], "fa fa-warning")) ? "*" : $dia["diffEspera"]
				);

				// Verificação do repouso
				$repouso = ($dia["diffRepouso"] != "00:00") ? (
					is_int(strpos($dia["diffRepouso"], "fa-info-circle"))
					&& is_int(strpos($dia["diffRepouso"], "color:red;"))
					&& !is_int(strpos($dia["diffRepouso"], "fa fa-warning")) ? "*" : $dia["diffRepouso"]
				) : "";

				// Verificação da jornada
				if ((is_int(strpos($dia["diffJornada"], "fa-info-circle"))
						&& is_int(strpos($dia["diffJornada"], "color:red;")))
					|| $fimJornada
				) {
					if (strlen($dia["inicioJornada"]) == 5) {
						$hora = preg_replace("/<strong>.*?<\/strong>/", "", $dia["inicioJornada"]);
						$hora = preg_replace("/[^0-9:]/", "", $hora);
						$hora = trim($hora);
						$horaEspecifica = new DateTime($hora);
						$horaAtual = new DateTime();
						$jornada = $horaAtual->diff($horaEspecifica)->format("%H:%I");
					} else {
						$horaInicio = preg_replace("/<strong>.*?<\/strong>/", "", $dia["inicioJornada"]);
						$horaRemoverExtraI = preg_replace("/[^0-9:]/", " ", $horaInicio);
						$inicio = explode(" ", $horaRemoverExtraI);
						$horaInicio = array_filter($inicio);
						$horas = trim(end($horaInicio));
						$horaEspecifica = new DateTime($horas);
						$horaAtual = new DateTime();
						$jornada = $horaAtual->diff($horaEspecifica)->format("%H:%I");
					}
				} else {
					$jornada = $dia["diffJornada"];
				}

				// $jornadaEfetiva = $dia["diffJornadaEfetiva"] == "00:00" ? "----" : $dia["diffJornadaEfetiva"];
			}


			$campos = !empty(array_filter([$jornada, $descanso, $espera, $refeicao, $repouso]));
			if ($campos) {
				$parametro = mysqli_fetch_all(query(
					"SELECT para_tx_maxHESemanalDiario, para_tx_adi5322, para_tx_tolerancia"
						. " FROM `parametro`"
						. " WHERE para_nb_id = ".$motorista["enti_nb_parametro"]
				), MYSQLI_ASSOC);

				/* A jornada do dia vem do diaDetalhePonto(), que já cobre
				   horas_por_dia, escala, DSR, feriado/abono e o novo
				   esca_tx_jornadaPrevista. Antes aqui só se olhava o dia da
				   semana, errando escala/DSR e dias sem horário fixo. */
				$dataIsoDia = "";
				$dtDiaPonto = DateTime::createFromFormat("d/m/Y", strval($dia["data"] ?? ""));
				if ($dtDiaPonto) {
					$dataIsoDia = $dtDiaPonto->format("Y-m-d");
				}
				$exibicaoDia = diaSemanaExibicaoEscalaDia($motorista, $dataIsoDia, $dia);
				$jornadaDia = $exibicaoDia["jornada"] !== "" ? $exibicaoDia["jornada"] : "00:00";

				$horaLimpa = preg_replace("/<strong>.*?<\/strong>/", "",  $dia["inicioJornada"]);
				$horaLimpa = preg_replace("/[^0-9:]/", " ", $horaLimpa);
				$horaLimpa = trim($horaLimpa);

				$atraso = "00:00";
				if (!empty($dia["inicioEscala"]) && $dia["inicioEscala"] != "00:00" && $dia["inicioEscala"] != "00:00:00" && !empty($horaLimpa)) {
					$primeiraBatida = explode(" ", $horaLimpa)[0];
					if(strlen($primeiraBatida) == 5){
						$timeEscala = DateTime::createFromFormat('H:i', substr($dia["inicioEscala"], 0, 5));
						$timeJornada = DateTime::createFromFormat('H:i', $primeiraBatida);
						
						if ($timeJornada && $timeEscala && $timeJornada > $timeEscala) {
							$diff = $timeJornada->diff($timeEscala);
							$minutosAtraso = ($diff->h * 60) + $diff->i;
							$tolerancia = isset($parametro[0]["para_tx_tolerancia"]) ? intval($parametro[0]["para_tx_tolerancia"]) : 0;

							if ($minutosAtraso > $tolerancia) {
								$atraso = $diff->format("%H:%I");
							}
						}
					}
				}

				$semana = ["DOM", "SEG", "TER", "QUA", "QUI", "SEX", "SAB"];
				$diaSemana = $semana[$dataItem->format("w")];

				$row[] = [
					"data" => $dia["data"],
					"diaSemana" => $diaSemana,
					"jornadaDia" => $jornadaDia,
					"ehDsr" => !empty($exibicaoDia["eh_dsr"]),
					"inicioEscala" => $dia["inicioEscala"],
					"fimEscala" => $dia["fimEscala"],
					"atraso" => $atraso,
					"limiteExtras" => $parametro[0]["para_tx_maxHESemanalDiario"] == 0 ? "00:00" : $parametro[0]["para_tx_maxHESemanalDiario"],
					"adi5322" => $parametro[0]["para_tx_adi5322"],
					"inicioJornada" => $horaLimpa,
					"diaDiferenca" => $diaDiferenca,
					"matricula" => $motorista["enti_tx_matricula"],
					"nome" => $motorista["enti_tx_nome"],
					"ocupacao" => $motorista["enti_tx_ocupacao"],
					"parametro" => $motorista["parametro_nome"],
                    "tipoOperacaoNome"=> (!empty($motorista["oper_tx_nome"]) ? $motorista["oper_tx_nome"] : "Sem Cargo"),
					"jornada" => strip_tags($jornada),
					"jornadaEfetiva" => strip_tags($jornadaEfetiva),
					"refeicao" => strip_tags($refeicao),
					"espera" => strip_tags($espera),
					"descanso" => strip_tags($descanso),
					"repouso" => strip_tags($repouso),

					"setor" 			=> $motorista["enti_setor_id"],
					"setorNome" 		=> $motorista["grup_tx_nome"],
					"subsetor" 			=> $motorista["enti_subSetor_id"],
					"subsetorNome" 		=> $motorista["sbgr_tx_nome"],
					"inicioEscala" 		=> $dia["inicioEscala"] ?? "",
					"fimEscala" 		=> $dia["fimEscala"] ?? ""
				];
			}
		}

		if (!empty($row)) {
			$nomeArquivo = $motorista["enti_nb_id"].".json";
			$arquivosMantidos[] = $nomeArquivo;
			file_put_contents($path."/".$nomeArquivo, json_encode($row, JSON_UNESCAPED_UNICODE));
		}

		$pasta = dir($path);
		if ($arquivosMantidos != null) {
			while ($arquivo = $pasta->read()) {
				if (!in_array($arquivo, $arquivosMantidos)) {
					unlink($arquivo); // Apaga o arquivo
				}
			}
			$pasta->close();
		}
	}
	// sleep(1);
	return;
}

function relatorio_nao_conformidade_juridica(int $idEmpresa) {

	$periodoRelatorioEmpresa = periodoRelatorioNaoConformidade($idEmpresa, $_POST["busca_dataMes"]);
	$periodoInicio = clone $periodoRelatorioEmpresa["inicio"];
	$periodoInicio2 = clone $periodoRelatorioEmpresa["inicio"];
	$periodoFim = clone $periodoRelatorioEmpresa["fim"];
	$periodoFim2 = clone $periodoRelatorioEmpresa["fim"];
	$dataCompetencia = new DateTime($_POST["busca_dataMes"]."-01");

	$path = "./arquivos/nao_conformidade_juridica"."/".$dataCompetencia->format("Y-m")."/".$idEmpresa;
	if (!is_dir($path)) {
		mkdir($path, 0755, true);
	}

	if (!empty($_POST["busca_ocupacao"])) {
		$filtroOcupacao = "AND enti_tx_ocupacao IN ('{$_POST["busca_ocupacao"]}')";
	}

	$temTabelaUser = tabelaExiste('user');
	$temTabelaPerfil = tabelaExiste('usuario_perfil');
	$selectsMotoristas = ["entidade.*"];
	$joinsMotoristas = "";
	if (tabelaExiste('operacao')) {
		$joinsMotoristas .= " LEFT JOIN operacao ON oper_nb_id = entidade.enti_tx_tipoOperacao";
		$selectsMotoristas[] = "operacao.oper_tx_nome";
	} else {
		$selectsMotoristas[] = "NULL AS oper_tx_nome";
	}
	if (tabelaExiste('grupos_documentos')) {
		$joinsMotoristas .= " LEFT JOIN grupos_documentos ON grup_nb_id = entidade.enti_setor_id";
		$selectsMotoristas[] = "grupos_documentos.grup_tx_nome";
	} else {
		$selectsMotoristas[] = "NULL AS grup_tx_nome";
	}
	if (tabelaExiste('sbgrupos_documentos')) {
		$joinsMotoristas .= " LEFT JOIN sbgrupos_documentos ON sbgr_nb_id = entidade.enti_subSetor_id";
		$selectsMotoristas[] = "sbgrupos_documentos.sbgr_tx_nome";
	} else {
		$selectsMotoristas[] = "NULL AS sbgr_tx_nome";
	}
	$sqlMotoristas = "SELECT " . implode(", ", $selectsMotoristas) . " FROM entidade" . $joinsMotoristas;
	if ($temTabelaUser) {
		$sqlMotoristas .= " JOIN user ON user.user_nb_entidade = entidade.enti_nb_id";
	}
	$sqlMotoristas .= " WHERE enti_nb_empresa = {$idEmpresa}";
	if ($temTabelaUser) {
		$sqlMotoristas .= " AND user.user_tx_status = 'ativo'";
	} else {
		// Fallback para tenants sem a tabela user: considera os cargos operacionais.
		$sqlMotoristas .= " AND enti_tx_ocupacao IN ('Motorista', 'Ajudante', 'Funcionário')";
	}
	$periodoFimIso = $periodoFim->format("Y-m-d");
	$sqlMotoristas .= " AND (
					enti_tx_admissao <= '{$periodoFimIso}'
					OR (enti_tx_admissao = '' AND enti_tx_dataCadastro <= '{$periodoFimIso}')
					OR (enti_tx_admissao IS NULL AND enti_tx_dataCadastro <= '{$periodoFimIso}')
				)
				AND (
					enti_tx_status = 'ativo'
					OR enti_tx_desligamento > '{$periodoFimIso}'
				)";
	if ($temTabelaUser && $temTabelaPerfil) {
		$sqlMotoristas .= " AND (
					user.user_tx_nivel IN ('Funcionário', 'Motorista', 'Ajudante')
					AND EXISTS (
						SELECT 1 FROM usuario_perfil up
						JOIN perfil_acesso pa ON pa.perfil_nb_id = up.perfil_nb_id
						JOIN perfil_menu_item pmi ON pmi.perfil_nb_id = up.perfil_nb_id
						JOIN menu_item mi ON mi.menu_nb_id = pmi.menu_nb_id
						WHERE up.user_nb_id = user.user_nb_id
						AND up.ativo = 1
						AND pa.perfil_tx_status = 'ativo'
						AND pmi.perm_ver = 1
						AND mi.menu_tx_ativo = 1
						AND mi.menu_tx_path = '/batida_ponto.php'
					)
				)";
	}
	$sqlMotoristas .= " ORDER BY enti_tx_nome ASC;";
	$resMotoristas = query($sqlMotoristas);
	if ($resMotoristas === false) {
		error_log("relatorio_nao_conformidade_juridica: falha na query de motoristas - ".($GLOBALS["last_sql_error"] ?? ""));
		$motoristas = [];
	} else {
		$motoristas = mysqli_fetch_all($resMotoristas, MYSQLI_ASSOC);
	}

	$row = [];

	if ($_POST["busca_endossado"] == "endossado") {
		$dir = "/endossado";
	} else {
		$dir = "/nao_endossado";
	}

	if (is_dir($path.$dir)) {
		$pasta = dir($path.$dir);
		while (($arquivo = $pasta->read()) !== false) {
			// Ignora os diretórios especiais "." e ".."
			if ($arquivo != "." && $arquivo != "..") {
				$arquivoPath = $path."/".$dir."/".$arquivo;  // Caminho completo do 
				unlink($arquivoPath);  // Apaga o arquivo
			}
		}
		$pasta->close();
	}

	$totalEmpresa = 0;
	$motoristaTotais = [];
	foreach ($motoristas as $motorista) {
		$diasComProblema = [];

		$totalMotorista = [
			"matricula" 				=> $motorista["enti_tx_matricula"],
			"nome" 						=> $motorista["enti_tx_nome"],
			"ocupacao" 					=> $motorista["enti_tx_ocupacao"],
			"tipoOperacao" 				=> $motorista["enti_tx_tipoOperacao"],
            "tipoOperacaoNome" 			=> (!empty($motorista["oper_tx_nome"]) ? $motorista["oper_tx_nome"] : "Sem Cargo"),
			"dataInicio"				=> $periodoInicio2->format("d/m/Y"),
			"dataFim"					=> $periodoFim2->format("d/m/Y"),

			"setor" 			=> $motorista["enti_setor_id"],
			"setorNome" 		=> $motorista["grup_tx_nome"],
			"subsetor" 			=> $motorista["enti_subSetor_id"],
			"subsetorNome" 		=> $motorista["sbgr_tx_nome"]
		];

		foreach([
			"jornadaPrevista", "jornadaEfetiva", "refeicao", "espera", "descanso", "repouso", "jornada", "mdc", "intersticioInferior", "intersticioSuperior", 
			"refeicaoSemRegistro", "refeicao1h", "refeicao2h", "jornadaExcedido10h", "jornadaExcedido12h", "mdcDescanso30m", "mdcDescanso15m", "mdcDescanso30m5h", "faltaJustificada", "falta", "diasConformidade"
		] as $key){
			$totalMotorista[$key] = 0;
		}
		
		if ($_POST["busca_endossado"] == "endossado") {
			$endossoCompleto = montarEndossoMes($dataCompetencia, $motorista);
			if(!empty($endossoCompleto["endo_tx_pontos"]))  {
				foreach ($endossoCompleto["endo_tx_pontos"] as $ponto) {
					$houveInteracao = false;
					$inicioJornadaWarning = strpos($ponto["3"], "fa-warning") !== false && strpos($ponto["3"], "color:red;") && strpos($ponto["12"], "fa-info-circle") ===  false && strpos($ponto["12"], "color:green;") ===  false;
					$fimJornadaWarning = strpos($ponto["6"], "fa-warning") !== false  && strpos($ponto["6"], "color:red;") && strpos($ponto["12"], "fa-info-circle") ===  false && strpos($ponto["12"], "color:green;") ===  false;
					$diffJornada = $ponto["11"];
					$diffJornadaEfetiva = $ponto["13"];
	
					// Verificações jornada
					if ($inicioJornadaWarning || $fimJornadaWarning) {
						$totalMotorista["12"] += 1;
						$houveInteracao = true;
					}
	
					if (
						$inicioJornadaWarning && strpos($ponto["12"], "fa-info-circle") !== false &&
						strpos($ponto["12"], "color:green;") !== false
					) {
						$totalMotorista["faltaJustificada"] += 1;
						$houveInteracao = true;
					}
	
					if ($inicioJornadaWarning) {
						$totalMotorista["falta"] += 1;
						$houveInteracao = true;
					}
	
					if (strpos($diffJornada, "fa-info-circle") !== false && strpos($diffJornada, "color:red;") !== false) {
						$totalMotorista["jornada"] += 1;
						$houveInteracao = true;
					}
					if (strpos($diffJornadaEfetiva, "fa-warning") !== false && strpos($diffJornadaEfetiva, "color:orange;") !== false) {
						$totalMotorista["jornadaEfetiva"] += 1;
						$houveInteracao = true;
					}
					if (strpos($diffJornadaEfetiva, "Tempo excedido de 10:00") !== false) {
						$totalMotorista["jornadaExcedido10h"] += 1;
						$houveInteracao = true;
					}
					if (strpos($diffJornadaEfetiva, "Tempo excedido de 12:00") !== false) {
						$totalMotorista["jornadaExcedido12h"] += 1;
						$houveInteracao = true;
					}
	
					// Refeição
					$inicioRefeicao = strpos($ponto["4"], "fa-warning") !== false;
					$fimRefeicao = strpos($ponto["5"], "fa-warning") !== false;
					$diffRefeicao = $ponto["7"];
	
					if ($inicioRefeicao || $fimRefeicao) {
						$totalMotorista["refeicao"]++;
						$houveInteracao = true;
					} else if (strpos($diffRefeicao, "fa-warning") !== false) {
						$totalMotorista["refeicao"]++;
						$houveInteracao = true;
					}
					if (strpos($diffRefeicao, "fa-info-circle") !== false && strpos($diffRefeicao, "color:orange;") !== false) {
						$totalMotorista["refeicao"]++;
						$houveInteracao = true;
					}
					if ($inicioRefeicao || $fimRefeicao) {
						$totalMotorista["refeicaoSemRegistro"] += 1;
						$houveInteracao = true;
					}
					if ($inicioRefeicao == false && $fimRefeicao == false && strpos($diffRefeicao, "01:00h") !== false) {
						$totalMotorista["refeicao1h"] += 1;
						$houveInteracao = true;
					}
					if (strpos($diffRefeicao, "02:00h") !== false) {
						$totalMotorista["refeicao2h"] += 1;
						$houveInteracao = true;
					}
	
					// Máximo Direção Contínua
					$maximoDirecaoContinua = $ponto["14"];
					if (strpos($maximoDirecaoContinua, "fa-warning") !== false && strpos($maximoDirecaoContinua, "color:orange;") !== false) {
						$totalMotorista["mdc"]++;
						$houveInteracao = true;
					}
					if (strpos($maximoDirecaoContinua, "digiridos não respeitado") !== false) {
						$totalMotorista["mdcDescanso30m5h"] += 1;
						$houveInteracao = true;
					}
					if (strpos($maximoDirecaoContinua, "00:15 não respeitado") !== false) {
						$totalMotorista["mdcDescanso15m"] += 1;
						$houveInteracao = true;
					}
					if (strpos($maximoDirecaoContinua, "00:30 não respeitado") !== false) {
						$totalMotorista["mdcDescanso30m"] += 1;
						$houveInteracao = true;
					}
	
					// Outros campos de descanso
					foreach (["8", "9", "10"] as $campo) {
						$diffCampo = $ponto["diff".$campo];
						if (strpos($diffCampo, "fa-info-circle") !== false && strpos($diffCampo, "color:red;") !== false) {
							$totalMotorista[strtolower($campo)]++;
							$houveInteracao = true;
						}
					}
	
					// Interstício
					if (strpos($ponto["15"], "faltaram") !== false) {
						$totalMotorista["intersticioSuperior"]++;
						$houveInteracao = true;
					}
					if (strpos($ponto["15"], "ininterruptas") !== false) {
						$totalMotorista["intersticioInferior"]++;
						$houveInteracao = true;
					}
	
					if ($houveInteracao) {
						$totalMotorista["diasConformidade"]++;
					}
				}
				$motoristaTotais[] = $totalMotorista;
	
				if (!is_dir($path."/endossado/")) {
					mkdir($path."/endossado/", 0755, true);  // Cria o diretório com permissões adequadas
				}
	
				file_put_contents($path."/endossado/".$motorista["enti_nb_id"].".json", json_encode($totalMotorista, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
			}
		} else {
			$diaPonto = [];

			for ($date = clone $periodoInicio; $date <= $periodoFim; $date->modify("+1 day")) {
				$diaPonto[] = diaDetalhePonto($motorista, $date->format("Y-m-d"));
			}

			if (!is_dir($path."/nao_endossado/")) {
				mkdir($path."/nao_endossado/", 0755, true);  // Cria o diretório com permissões adequadas
			}
			foreach ($diaPonto as $dia) {
				$houveInteracao = false;
				// Jornada
				$inicioJornadaWarning = strpos($dia["inicioJornada"], "fa-warning") !== false && strpos($dia["inicioJornada"], "color:red;") !== false
					&& strpos($dia["jornadaPrevista"], "fa-info-circle") ===  false && strpos($dia["jornadaPrevista"], "color:green;") ===  false;

				$fimJornadaWarning = strpos($dia["fimJornada"], "fa-warning") == false  && strpos($dia["fimJornada"], "color:red;") !== false
					&& strpos($dia["jornadaPrevista"], "fa-info-circle") ===  false && strpos($dia["jornadaPrevista"], "color:green;") ===  false;

				$diffJornada = $dia["diffJornada"];
				$diffJornadaEfetiva = $dia["diffJornadaEfetiva"];

				// Verificações jornada
				if ($inicioJornadaWarning || $fimJornadaWarning) {
					$totalMotorista["jornadaPrevista"] += 1;
					$houveInteracao = true;
				}


				if (strpos($dia["fimJornada"], "fa-warning") !== false  && strpos($dia["fimJornada"], "color:red;") !== false) {
					$totalMotorista["jornada"] += 1;
					$houveInteracao = true;
				}

				if (
					$inicioJornadaWarning && strpos($dia["jornadaPrevista"], "fa-info-circle") !== false &&
					strpos($dia["jornadaPrevista"], "color:green;") !== false
				) {
					$totalMotorista["faltaJustificada"] += 1;
					$houveInteracao = true;
				}

				if ($inicioJornadaWarning) {
					$totalMotorista["falta"] += 1;
					$houveInteracao = true;
				}

				if (strpos($diffJornada, "fa-info-circle") !== false && strpos($diffJornada, "color:red;") !== false) {
					$totalMotorista["jornada"] += 1;
					$houveInteracao = true;
				}
				if (strpos($diffJornadaEfetiva, "fa-warning") !== false && strpos($diffJornadaEfetiva, "color:orange;") !== false) {
					$totalMotorista["jornadaEfetiva"] += 1;
					$houveInteracao = true;
				}
				if (strpos($diffJornadaEfetiva, "Tempo excedido de 10:00") !== false) {
					$totalMotorista["jornadaExcedido10h"] += 1;
					$houveInteracao = true;
				}
				if (strpos($diffJornadaEfetiva, "Tempo excedido de 12:00") !== false) {
					$totalMotorista["jornadaExcedido12h"] += 1;
					$houveInteracao = true;
				}

				// Refeição
				$inicioRefeicao = strpos($dia["inicioRefeicao"], "fa-warning") !== false;
				$fimRefeicao = strpos($dia["fimRefeicao"], "fa-warning") !== false;
				$diffRefeicao = $dia["diffRefeicao"];

				if ($inicioRefeicao || $fimRefeicao) {
					$totalMotorista["refeicao"]++;
					$houveInteracao = true;
				} else if (strpos($diffRefeicao, "fa-warning") !== false) {
					$totalMotorista["refeicao"]++;
					$houveInteracao = true;
				}
				if (strpos($diffRefeicao, "fa-info-circle") !== false && strpos($diffRefeicao, "color:orange;") !== false) {
					$totalMotorista["refeicao"]++;
					$houveInteracao = true;
				}
				// if (strpos($diffRefeicao, "fa-info-circle") !== false && strpos($diffRefeicao, "color:red;") !== false) {
				// 	$totalMotorista["refeicao"]++;
				// 	$houveInteracao = true;
				// }
				if ($inicioRefeicao || $fimRefeicao) {
					$totalMotorista["refeicaoSemRegistro"] += 1;
					$houveInteracao = true;
				}
				if ($inicioRefeicao == false && $fimRefeicao == false && strpos($diffRefeicao, "01:00h") !== false) {
					$totalMotorista["refeicao1h"] += 1;
					$houveInteracao = true;
				}
				if (strpos($diffRefeicao, "02:00h") !== false) {
					$totalMotorista["refeicao2h"] += 1;
					$houveInteracao = true;
				}

				// Máximo Direção Contínua
				$maximoDirecaoContinua = "00:00";
				if(in_array($motorista["enti_tx_ocupacao"], ["Ajudante", "Motorista"])){
					$maximoDirecaoContinua = $dia["maximoDirecaoContinua"];
					if (strpos($maximoDirecaoContinua, "fa-warning") !== false && strpos($maximoDirecaoContinua, "color:orange;") !== false) {
						$totalMotorista["mdc"]++;
						$houveInteracao = true;
					}
					if (strpos($maximoDirecaoContinua, "digiridos não respeitado") !== false) {
						$totalMotorista["mdcDescanso30m5h"] += 1;
						$houveInteracao = true;
					}
					if (strpos($maximoDirecaoContinua, "00:15 não respeitado") !== false) {
						$totalMotorista["mdcDescanso15m"] += 1;
						$houveInteracao = true;
					}
					if (strpos($maximoDirecaoContinua, "00:30 não respeitado") !== false) {
						$totalMotorista["mdcDescanso30m"] += 1;
						$houveInteracao = true;
					}
				}

				// Outros campos de descanso
				$intervalos = ["Descanso"];
				if(in_array($motorista["enti_tx_ocupacao"], ["Ajudante", "Motorista"])){
					$intervalos[] = "Repouso";
					$intervalos[] = "Espera";
				}
				foreach ($intervalos as $campo) {
					$diffCampo = $dia["diff".$campo];
					if (is_int(strpos($diffCampo, "fa-info-circle")) && is_int(strpos($diffCampo, "color:red;"))){
						$totalMotorista[strtolower($campo)]++;
						$houveInteracao = true;
					}
				}

				// Interstício
				if (strpos($dia["intersticio"], "faltaram") !== false) {
					$totalMotorista["intersticioSuperior"]++;
					$houveInteracao = true;
				}
				if (strpos($dia["intersticio"], "ininterruptas") !== false) {
					$totalMotorista["intersticioInferior"]++;
					$houveInteracao = true;
				}

				if ($houveInteracao && !empty($dia["data"])) { // certifique-se de que "data" existe
					$data = substr($dia["data"], 0, 10); // YYYY-MM-DD
					$diasComProblema[$data] = true;
				}
			}

			$totalMotorista["diasConformidade"] = count($diasComProblema);
			$totalEmpresa += count($diasComProblema);

			$motoristaTotais[] = $totalMotorista;

			file_put_contents($path."/nao_endossado/".$motorista["enti_nb_id"].".json", json_encode($totalMotorista, JSON_UNESCAPED_UNICODE));
		}
	}

	$totaisEmpr = [
		"jornadaPrevista"        => 0,
		"falta"                 => 0,
		"jornadaEfetiva"        => 0,
		"refeicao"              => 0,
		"espera"                => 0,
		"descanso"              => 0,
		"repouso"               => 0,
		"jornada"               => 0,
		"mdc"                   => 0,
		"intersticioInferior"   => 0,
		"intersticioSuperior"   => 0,
		"diasConformidade"      => 0,
		"refeicaoSemRegistro"   => 0,
		"refeicao1h"            => 0,
		"refeicao2h"            => 0,
		"jornadaExcedido10h"    => 0,
		"jornadaExcedido12h"    => 0,
		"mdcDescanso30m"        => 0,
		"mdcDescanso15m"        => 0,
		"mdcDescanso30m5h"      => 0,
		"dataInicio"            => $periodoInicio2->format("d/m/Y"),
		"dataFim"               => $periodoFim2->format("d/m/Y"),
	];

	$totaisEmpr["diasConformidade"] = $totalEmpresa;

	// 🔹 Normaliza: se não for array de arrays, transforma em array de 1 motorista
	if (isset($motoristaTotais["matricula"])) {
		$motoristaTotais = [$motoristaTotais];
	}

	foreach ($motoristaTotais as $motorista) {
		foreach ($totaisEmpr as $key => $value) {
			if (
				isset($motorista[$key])
				&& $key !== "diasConformidade"
				&& is_numeric($motorista[$key])
			) {
				$totaisEmpr[$key] += $motorista[$key];
			}
		}
	}

	// dd($totaisEmpr);

	if ($_POST["busca_endossado"] == "endossado") {
		file_put_contents($path."/endossado/empresa_".$idEmpresa.".json", json_encode($totaisEmpr, JSON_UNESCAPED_UNICODE));
	} else {
		file_put_contents($path."/nao_endossado/empresa_".$idEmpresa.".json", json_encode($totaisEmpr, JSON_UNESCAPED_UNICODE));
	}

	// sleep(1);
	return;
}

function relatorio_nao_conformidade_juridica_todas() {
	$mesPasta = substr(trim(strval($_POST["busca_dataMes"] ?? "")), 0, 7);
	$dir = ($_POST["busca_endossado"] == "endossado") ? "endossado" : "nao_endossado";
	$empresas = mysqli_fetch_all(query(
		"SELECT empr_nb_id FROM empresa WHERE empr_tx_status = 'ativo' ORDER BY empr_tx_nome ASC;"
	), MYSQLI_ASSOC);
	$periodoGeralRel = null;
	$periodoGeralMisto = false;
	foreach ($empresas as $empresa) {
		$empresaId = (int)$empresa["empr_nb_id"];
		$periodoEmp = periodoRelatorioNaoConformidade($empresaId, $_POST["busca_dataMes"]);
		$chaveEmp = $periodoEmp["inicio"]->format("Y-m-d") . "|" . $periodoEmp["fim"]->format("Y-m-d");
		if ($periodoGeralRel === null) {
			$periodoGeralRel = [
				"inicio" => $periodoEmp["inicio"]->format("Y-m-d"),
				"fim" => $periodoEmp["fim"]->format("Y-m-d"),
				"chave" => $chaveEmp,
			];
		} elseif ($periodoGeralRel["chave"] !== $chaveEmp) {
			$periodoGeralMisto = true;
		}
		relatorio_nao_conformidade_juridica($empresaId);
	}
	if ($periodoGeralRel !== null && !$periodoGeralMisto) {
		$dataInicioGeral = date("d/m/Y", strtotime($periodoGeralRel["inicio"]));
		$dataFimGeral = date("d/m/Y", strtotime($periodoGeralRel["fim"]));
	} else {
		$periodoFallback = periodoRelatorioNaoConformidade(0, $_POST["busca_dataMes"]);
		$dataInicioGeral = $periodoFallback["inicio"]->format("d/m/Y");
		$dataFimGeral = $periodoFallback["fim"]->format("d/m/Y");
	}
	$totais = [
		"falta"                 => 0,
		"jornadaEfetiva"        => 0,
		"refeicao"              => 0,
		"espera"                => 0,
		"descanso"              => 0,
		"repouso"               => 0,
		"jornada"               => 0,
		"mdc"                   => 0,
		"intersticioInferior"   => 0,
		"intersticioSuperior"   => 0,
		"diasConformidade"      => 0,
		"refeicaoSemRegistro"   => 0,
		"refeicao1h"            => 0,
		"refeicao2h"            => 0,
		"jornadaExcedido10h"    => 0,
		"jornadaExcedido12h"    => 0,
		"mdcDescanso30m"        => 0,
		"mdcDescanso15m"        => 0,
		"mdcDescanso30m5h"      => 0,
		"dataInicio"            => $dataInicioGeral,
		"dataFim"               => $dataFimGeral
	];
	foreach ($empresas as $empresa) {
		$empresaId = (int)$empresa["empr_nb_id"];
		$arquivo = "./arquivos/nao_conformidade_juridica/".$mesPasta."/".$empresaId."/".$dir."/empresa_".$empresaId.".json";
		if (!file_exists($arquivo)) {
			continue;
		}
		$json = json_decode(file_get_contents($arquivo), true);
		if (!is_array($json)) {
			continue;
		}
		foreach ($totais as $key => $val) {
			if (in_array($key, ["dataInicio", "dataFim"])) {
				continue;
			}
			if (isset($json[$key]) && is_numeric($json[$key])) {
				$totais[$key] += $json[$key];
			}
		}
	}
	$pathOut = "./arquivos/nao_conformidade_juridica/".$mesPasta."/".$dir;
	if (!is_dir($pathOut)) {
		mkdir($pathOut, 0755, true);
	}
	file_put_contents($pathOut."/empresas.json", json_encode($totais, JSON_UNESCAPED_UNICODE));
	return;
}

function criar_relatorio_ajustes() {
	$periodoInicio = new DateTime($_POST["busca_periodo"][0]);
	$periodoFim = new DateTime($_POST["busca_periodo"][1]);

	$empresas = mysqli_fetch_all(query(
		"SELECT empr_nb_id, empr_tx_nome FROM empresa"
			. " WHERE empr_tx_status = 'ativo'"
			. (!empty($_POST["empresa"]) ? " AND empr_nb_id = ".$_POST["empresa"] : "")
			. " ORDER BY empr_tx_nome ASC;"
	), MYSQLI_ASSOC);

	$dominiosAutotrac = ["/comav"];
	if (!in_array($_SERVER["REQUEST_URI"], $dominiosAutotrac)) {
		$macros = mysqli_fetch_all(
			query(
				"SELECT macr_tx_nome FROM macroponto WHERE macr_tx_fonte = 'positron'"
			),
			MYSQLI_ASSOC
		);
	} else {
		$macros = mysqli_fetch_all(
			query(
				"SELECT macr_tx_nome FROM macroponto WHERE macr_tx_fonte != 'positron'"
			),
			MYSQLI_ASSOC
		);
	}

	$macros = array_column($macros, "macr_tx_nome");
	foreach ($empresas as $empresa) {
		$path = "./arquivos/ajustes"."/".$periodoInicio->format("Y-m")."/".$empresa["empr_nb_id"];
		if (is_dir($path)) {
			$pasta = dir($path);
			while (($arquivo = $pasta->read()) !== false) {
				// Ignora os diretórios especiais "." e ".."
				if ($arquivo != "." && $arquivo != "..") {
					$arquivoPath = $path."/".$arquivo;  // Caminho completo do 
					unlink($arquivoPath);  // Apaga o arquivo
				}
			}
			$pasta->close();
		}
	}

	foreach ($empresas as $empresa) {
		$totaisEmpr = [];
		$totaisEmpresa = [];
		$rows = [];
		// $totais= [];
		$path = "./arquivos/ajustes"."/".$periodoInicio->format("Y-m")."/".$empresa["empr_nb_id"];
		if (!is_dir($path)) {
			mkdir($path, 0755, true);
		}

		$motoristas = mysqli_fetch_all(
			query(
				"SELECT 
						enti_nb_id, 
						enti_tx_nome,
						enti_tx_matricula, 
						enti_tx_ocupacao, 
						oper_tx_nome, 
						enti_tx_tipoOperacao,
						enti_setor_id,
						enti_subSetor_id,
						grup_tx_nome,
						sbgr_tx_nome
					FROM entidade
						LEFT JOIN operacao ON  oper_nb_id = enti_tx_tipoOperacao
						LEFT JOIN grupos_documentos ON  grup_nb_id = enti_setor_id
						LEFT JOIN sbgrupos_documentos ON  sbgr_nb_id = enti_subSetor_id
						JOIN user ON user.user_nb_entidade = entidade.enti_nb_id
					WHERE enti_tx_status = 'ativo'
						AND enti_nb_empresa = {$empresa["empr_nb_id"]}
						AND enti_tx_ocupacao IN ('Motorista', 'Ajudante', 'Funcionário')
						AND user.user_tx_status = 'ativo'
						AND ("
							. " user.user_tx_nivel IN ('Funcionário', 'Motorista', 'Ajudante')"
							. " AND EXISTS ("
						. " SELECT 1 FROM usuario_perfil up"
						. " JOIN perfil_acesso pa ON pa.perfil_nb_id = up.perfil_nb_id"
						. " JOIN perfil_menu_item pmi ON pmi.perfil_nb_id = up.perfil_nb_id"
						. " JOIN menu_item mi ON mi.menu_nb_id = pmi.menu_nb_id"
						. " WHERE up.user_nb_id = user.user_nb_id"
						. " AND up.ativo = 1"
						. " AND pa.perfil_tx_status = 'ativo'"
						. " AND pmi.perm_ver = 1"
						. " AND mi.menu_tx_ativo = 1"
						. " AND mi.menu_tx_path = '/batida_ponto.php'"
					. " )"
						. " )"
					. " ORDER BY enti_tx_nome ASC;"
			),
			MYSQLI_ASSOC
		);
		// dd($motoristas);

		$pasta = dir($path);
		if (is_dir($path)) {
			while (($arquivo = $pasta->read()) !== false) {
				// Ignora os diretórios especiais "." e ".."
				if ($arquivo != "." && $arquivo != "..") {
					$arquivoPath = $path."/".$arquivo;  // Caminho completo do arquivo
					unlink($arquivoPath);  // Apaga o arquivo
				}
			}
			$pasta->close();
		}

		foreach ($motoristas as $motorista) {
			$ocorrencias = [];
			$verificaValores = [];

			foreach ($macros as $macro) {
				if (!isset($ocorrencias[$macro])) {
					$ocorrencias[$macro] = [
						"ativo" => 0,
						"inativo" => 0,
					];
				}
			}

			$totalMotorista = [
				"id" 						=> $motorista["enti_nb_id"],
				"matricula" 				=> $motorista["enti_tx_matricula"],
				"nome" 						=> $motorista["enti_tx_nome"],
				"ocupacao" 					=> $motorista["enti_tx_ocupacao"],
				"tipoOperacao" 				=> $motorista["enti_tx_tipoOperacao"],
            	"tipoOperacaoNome" 			=> (!empty($motorista["oper_tx_nome"]) ? $motorista["oper_tx_nome"] : "Sem Cargo"),

				"setor" 			=> $motorista["enti_setor_id"],
				"setorNome" 		=> $motorista["grup_tx_nome"],
				"subsetor" 			=> $motorista["enti_subSetor_id"],
				"subsetorNome" 		=> $motorista["sbgr_tx_nome"]


				// "dataInicio"				=> $periodoInicio->format("d/m/Y"),
				// "dataFim"					=> $periodoFim->format("d/m/Y")
			];
			$diaInicio = $periodoInicio->format("Y-m-d");
			$diafim = $periodoFim->format("Y-m-d");

			$userID = mysqli_fetch_all(
				query(
					"SELECT user_nb_id FROM user"
						. " WHERE user_nb_entidade = '{$motorista["enti_nb_id"]}'"
				),
				MYSQLI_ASSOC
			);

			$idUser = $userID[0]["user_nb_id"];

			$pontosAtivos = mysqli_fetch_all(
				query(
					"SELECT DISTINCT ponto.pont_tx_data,  ponto.pont_tx_matricula, motivo.moti_tx_nome, macroponto.macr_tx_nome, 
							ponto.pont_tx_status"
						. " FROM ponto"
						. " LEFT JOIN motivo ON ponto.pont_nb_motivo = motivo.moti_nb_id"
						. " INNER JOIN macroponto ON ponto.pont_tx_tipo = macroponto.macr_tx_codigoInterno"
						. " AND macroponto.macr_tx_fonte = 'positron'"
						. " LEFT JOIN user ON ponto.pont_nb_userCadastro = user.user_nb_id"
						. " WHERE pont_tx_matricula = '{$motorista["enti_tx_matricula"]}'"
						. " AND pont_nb_userCadastro != '{$idUser}'"
						. " AND pont_tx_status != 'inativo'"
						. " AND pont_tx_data BETWEEN STR_TO_DATE('{$diaInicio} 00:00:00', '%Y-%m-%d %H:%i:%s')"
						. " AND STR_TO_DATE('{$diafim} 23:59:59', '%Y-%m-%d %H:%i:%s')"
						. " ORDER BY ponto.pont_tx_data ASC;"
				),
				MYSQLI_ASSOC
			);

			foreach ($pontosAtivos as $registro2) {
				$macr_tx_nome = $registro2["macr_tx_nome"];
				if (in_array($macr_tx_nome, $macros)) {
					// Inicializa como 0 se não existir
					if (!isset($ocorrencias[$macr_tx_nome]["ativo"])) {
						$ocorrencias[$macr_tx_nome]["ativo"] = 0;
					}

					// Incrementa o contador
					$ocorrencias[$macr_tx_nome]["ativo"]++;
				}
			}

			$pontosInativos = mysqli_fetch_all(
				query(
					"SELECT ponto.pont_tx_data, ponto.pont_tx_matricula, ponto.pont_tx_status, 
						ponto.pont_tx_tipo, macroponto.macr_tx_nome"
						. " FROM ponto"
						. " INNER JOIN macroponto ON ponto.pont_tx_tipo = macroponto.macr_tx_codigoInterno"
						. " WHERE pont_tx_matricula = '{$motorista["enti_tx_matricula"]}'"
						. " AND pont_tx_status != 'ativo'"
						. " AND pont_tx_data BETWEEN STR_TO_DATE('{$diaInicio} 00:00:00', '%Y-%m-%d %H:%i:%s')"
						. " AND STR_TO_DATE('{$diafim} 23:59:59', '%Y-%m-%d %H:%i:%s')"
						. " ORDER BY ponto.pont_tx_data ASC;"
				),
				MYSQLI_ASSOC
			);

			foreach ($pontosInativos as $registro) {
				$macr_tx_nome = $registro["macr_tx_nome"];
				if (in_array($macr_tx_nome, $macros)) {
					// Inicializa como 0 se não existir
					if (!isset($ocorrencias[$macr_tx_nome]["inativo"])) {
						$ocorrencias[$macr_tx_nome]["inativo"] = 0;
					}

					// Incrementa o contador
					$ocorrencias[$macr_tx_nome]["inativo"]++;
				}
			}
			$totalMotorista = array_merge($totalMotorista, $ocorrencias);
			$totalMotorista["pontos"] = array_merge($pontosAtivos, $pontosInativos);
			// Filtrar apenas os campos numéricos que precisam ser verificados
			$verificaValores = array_filter($totalMotorista, function ($key) {
				return !in_array($key, ["id", "matricula", "nome", "ocupacao", "pontos","tipoOperacaoNome","tipoOperacao", "setor","setorNome","subsetor","subsetorNome"]);
			}, ARRAY_FILTER_USE_KEY);

			$rows[] = $ocorrencias;
			if (array_sum(array_map(function ($valor) {
				return array_sum($valor); // Soma os valores de "ativo" e "inativo" dentro de cada chave
			}, $verificaValores)) > 0) {
				file_put_contents($path."/".$motorista["enti_nb_id"].".json", json_encode($totalMotorista, JSON_UNESCAPED_UNICODE));
			}
		}

		foreach ($rows as $row => $eventos) {
			foreach ($eventos as $evento => $valores) {
				if (!isset($totaisEmpr[$evento])) {
					$totaisEmpr[$evento] = 0; // Inicializa a soma para a chave do evento
				}

				foreach ($valores as $estado => $value) {
					$totaisEmpr[$evento] += $value; // Incrementa o total para a chave do evento
				}

				foreach ($valores as $estado => $value) {
					if ($estado === "ativo") {
						$totaisEmpr["totais"]["ativo"] += $value; // Soma para os ativos
					} elseif ($estado === "inativo") {
						$totaisEmpr["totais"]["inativo"] += $value; // Soma para os inativos
					}
				}
			}
		}

		$totais[] = $totaisEmpr;
		$empresa = array_merge($totaisEmpr, $empresa);

		$empresa["qtdMotoristas"] = count($motoristas);
		$empresa["dataInicio"] = $periodoInicio->format("d/m/Y");
		$empresa["dataFim"] = $periodoFim->format("d/m/Y");

		file_put_contents($path."/empresa_".$empresa["empr_nb_id"].".json", json_encode($empresa));
	}

	foreach ($totais as $empresaKey => $values) {
		foreach ($values as $categoriaKey => $value) {
			if (!is_numeric($value)) {
				continue; // Ignora valores que não são números
			}

			if (!isset($totaisEmpresa[$empresaKey][$categoriaKey])) {
				$totaisEmpresa[$empresaKey][$categoriaKey] = 0;
			}

			$totaisEmpresa[$empresaKey][$categoriaKey] += $value;
		}
	}

	$pathGeral = "./arquivos/ajustes"."/".$periodoInicio->format("Y-m");
	if (empty($_POST["empresa"])) {
		$totaisEmpresa["dataInicio"] = $periodoInicio->format("d/m/Y");
		$totaisEmpresa["dataFim"] = $periodoFim->format("d/m/Y");
		file_put_contents($pathGeral."/empresas.json", json_encode($totaisEmpresa));
	} else {
		if (!file_exists($pathGeral."/empresas.json")) {
			$totaisEmpresa = [
				"dataInicio" => $periodoInicio->format("d/m/Y"),
				"dataFim" => $periodoFim->format("d/m/Y")
			];
			file_put_contents($pathGeral."/empresas.json", json_encode($totaisEmpresa));
		} else {
			$content = file_get_contents($pathGeral."/empresas.json");
			file_put_contents($pathGeral."/empresas.json", $content);
		}
	}

	return;
}

function logisticas() {
	$path = "./arquivos/nc_logistica"."/".$_POST["empresa"];
	$motoristasLivres = [];
	$totalMotoristasLivres = 0;
	if (!is_dir($path)) {
		mkdir($path, 0755, true);
	}

	$hoje = new DateTime();
	$periodo = DateTime::createFromFormat("d/m/Y H:i", strval($_POST["busca_periodo"] ?? ""));
	if (!$periodo) {
		$periodo = clone $hoje;
	}
	$periodoInicio = $periodo->format("Y-m")."-01";

	if (empty($_POST["busca_periodo"])) {
		// $hoje->modify("-1 day");
		// Se for o mês atual, a data limite é o dia de hoje
		$periodoFim = $hoje;
	} else {
		$periodoFim = DateTime::createFromFormat("d/m/Y H:i", $_POST["busca_periodo"]);
	}

	$filtroOcupacao = "";
	$filtroOperacao = "";
	if (!empty($_POST["busca_ocupacao"])) {
		$filtroOcupacao = "AND enti_tx_ocupacao IN ('{$_POST["busca_ocupacao"]}')";
	}
	if (!empty($_POST["operacao"])) {
		$filtroOperacao = "AND oper_nb_id IN ('{$_POST["operacao"]}')";
	}
	if (!empty($_POST["busca_setor"])) {
		$filtroSetor= "AND enti_setor_id IN ('{$_POST["busca_setor"]}')";
	}
	if (!empty($_POST["busca_subsetor"])) {
		$filtroSubSetor = "AND enti_subSetor_id IN ('{$_POST["busca_subsetor"]}')";
	}

	$motoristas = mysqli_fetch_all(query(
		"SELECT * FROM entidade
				LEFT JOIN parametro ON enti_nb_parametro = para_nb_id
				LEFT JOIN operacao ON  oper_nb_id = enti_tx_tipoOperacao
				LEFT JOIN grupos_documentos ON  grup_nb_id = enti_setor_id
				LEFT JOIN sbgrupos_documentos ON  sbgr_nb_id = enti_subSetor_id
				JOIN user ON user.user_nb_entidade = entidade.enti_nb_id
				WHERE enti_tx_status = 'ativo'
					AND enti_nb_empresa = {$_POST["empresa"]}
					{$filtroOcupacao}
					{$filtroOperacao}
					{$filtroSetor}
					{$filtroSubSetor}
					AND user.user_tx_status = 'ativo'
					AND ("
						. " user.user_tx_nivel IN ('Funcionário', 'Motorista', 'Ajudante')"
						. " AND EXISTS ("
							. " SELECT 1 FROM usuario_perfil up"
							. " JOIN perfil_acesso pa ON pa.perfil_nb_id = up.perfil_nb_id"
							. " JOIN perfil_menu_item pmi ON pmi.perfil_nb_id = up.perfil_nb_id"
							. " JOIN menu_item mi ON mi.menu_nb_id = pmi.menu_nb_id"
							. " WHERE up.user_nb_id = user.user_nb_id"
							. " AND up.ativo = 1"
							. " AND pa.perfil_tx_status = 'ativo'"
							. " AND pmi.perm_ver = 1"
							. " AND mi.menu_tx_ativo = 1"
							. " AND mi.menu_tx_path = '/batida_ponto.php'"
						. " )"
					. " )"
				. " ORDER BY enti_tx_nome ASC;"
	), MYSQLI_ASSOC);

	$dataReferenciaStr = !empty($_POST["busca_periodo"]) ? $_POST["busca_periodo"] : $hoje->format("d/m/Y H:i");
	$dataReferencia = DateTime::createFromFormat("d/m/Y H:i", $dataReferenciaStr);
	if (!$dataReferencia) {
		$dataReferencia = clone $hoje;
		$dataReferenciaStr = $dataReferencia->format("d/m/Y H:i");
	}
	// Nada depois do momento consultado entra na conta: numa consulta retroativa o
	// descanso não pode ser calculado a partir de uma batida que ainda não existia.
	$momentoConsulta = $dataReferencia->format("Y-m-d H:i:59");

	$telefoneContato = static function (array $dados): string {
		foreach (["enti_tx_fone1", "enti_tx_fone2", "enti_tx_fone3"] as $campo) {
			$valor = trim(strval($dados[$campo] ?? ""));
			if ($valor !== "") {
				return $valor;
			}
		}
		return "";
	};

	$skippedDrivers = [];
	$totalMotoristasLivres = 0;
	$motoristasIgnorados = 0;
	$totalMotoristasJornada = 0;
	$motoristasSemRegistro = [];
	$motoristasFerias = [];

	// Férias cobrindo o momento consultado: quem está de férias não pode ser
	// escalado, então sai da disponibilidade e aparece no card próprio.
	$feriasPorEntidade = [];
	$rsFerias = query(
		"SELECT f.feri_nb_entidade AS id, f.feri_tx_dataInicio AS inicio, f.feri_tx_dataFim AS fim
		   FROM ferias f
		  WHERE f.feri_tx_status = 'ativo'
		    AND ? BETWEEN f.feri_tx_dataInicio AND f.feri_tx_dataFim",
		"s",
		[$dataReferencia->format("Y-m-d")]
	);
	while ($rsFerias && ($linhaFerias = mysqli_fetch_assoc($rsFerias))) {
		$idFerias = intval($linhaFerias["id"] ?? 0);
		if ($idFerias > 0 && !isset($feriasPorEntidade[$idFerias])) {
			$feriasPorEntidade[$idFerias] = [
				"inicio" => strval($linhaFerias["inicio"] ?? ""),
				"fim"    => strval($linhaFerias["fim"] ?? "")
			];
		}
	}
	foreach ($motoristas as $motorista) {
		$idEntidadeAtual = intval($motorista["enti_nb_id"] ?? 0);
		if (isset($feriasPorEntidade[$idEntidadeAtual])) {
			$periodoFerias = $feriasPorEntidade[$idEntidadeAtual];
			$fimFerias = DateTime::createFromFormat("Y-m-d", substr(strval($periodoFerias["fim"]), 0, 10));
			$motoristasFerias[] = [
				"matricula"        => $motorista["enti_tx_matricula"],
				"Nome"             => $motorista["enti_tx_nome"],
				"ocupacao"         => $motorista["enti_tx_ocupacao"],
				"telefone"         => $telefoneContato($motorista),
				"tipoOperacaoNome" => (!empty($motorista["oper_tx_nome"]) ? $motorista["oper_tx_nome"] : "Sem Cargo"),
				"ultimaJornada"    => "De férias até " . ($fimFerias ? $fimFerias->format("d/m/Y") : strval($periodoFerias["fim"])),
				"repouso"          => "----",
				"Apos8"            => "----",
				"Apos11"           => "----",
				"consulta"         => $dataReferenciaStr,
				"setor"            => $motorista["enti_setor_id"],
				"setorNome"        => $motorista["grup_tx_nome"],
				"subsetor"         => $motorista["enti_subSetor_id"],
				"subsetorNome"     => $motorista["sbgr_tx_nome"]
			];
			continue;
		}

		$parametro = mysqli_fetch_all(query(
			"SELECT para_tx_jornadaSemanal, para_tx_jornadaSabado, para_tx_maxHESemanalDiario, para_tx_adi5322"
				. " FROM `parametro`"
				. " WHERE para_nb_id = ".$motorista["enti_nb_parametro"]
		), MYSQLI_ASSOC);

		$lastFim = mysqli_fetch_assoc(query(
			"SELECT pont_tx_data FROM ponto
				WHERE pont_tx_status = 'ativo'
					AND pont_tx_matricula = '{$motorista["enti_tx_matricula"]}'
					AND pont_tx_tipo = '2'
					AND pont_tx_data <= '{$momentoConsulta}'
				ORDER BY pont_tx_data DESC
				LIMIT 1;"
		));

		// Último início de jornada até o mesmo momento: se for mais recente que o
		// último fim, a pessoa está trabalhando agora — não tem descanso a contar.
		$lastInicio = mysqli_fetch_assoc(query(
			"SELECT pont_tx_data FROM ponto
				WHERE pont_tx_status = 'ativo'
					AND pont_tx_matricula = '{$motorista["enti_tx_matricula"]}'
					AND pont_tx_tipo = '1'
					AND pont_tx_data <= '{$momentoConsulta}'
				ORDER BY pont_tx_data DESC
				LIMIT 1;"
		));

		$dataUltimoFim = strval($lastFim["pont_tx_data"] ?? "");
		$dataUltimoInicio = strval($lastInicio["pont_tx_data"] ?? "");

		if ($dataUltimoFim === "" && $dataUltimoInicio === "") {
			// Nunca bateu ponto até o momento consultado: não há descanso a calcular,
			// mas a pessoa existe e pode ser escalada — antes ela simplesmente
			// desaparecia do painel.
			$motoristasSemRegistro[] = [
				"matricula"        => $motorista["enti_tx_matricula"],
				"Nome"             => $motorista["enti_tx_nome"],
				"ocupacao"         => $motorista["enti_tx_ocupacao"],
				"telefone"         => $telefoneContato($motorista),
				"tipoOperacaoNome" => (!empty($motorista["oper_tx_nome"]) ? $motorista["oper_tx_nome"] : "Sem Cargo"),
				"ultimaJornada"    => "Sem registro de ponto",
				"repouso"          => "----",
				"Apos8"            => "----",
				"Apos11"           => "----",
				"consulta"         => $dataReferenciaStr,
				"setor"            => $motorista["enti_setor_id"],
				"setorNome"        => $motorista["grup_tx_nome"],
				"subsetor"         => $motorista["enti_subSetor_id"],
				"subsetorNome"     => $motorista["sbgr_tx_nome"]
			];
			$motoristasIgnorados++;
			continue;
		}

		// Jornada aberta: iniciou e ainda não fechou (ou o fim é de uma jornada anterior).
		// Enquanto está trabalhando não há descanso a contar: sai da disponibilidade e
		// entra no grupo "Em Jornada".
		if ($dataUltimoInicio !== "" && ($dataUltimoFim === "" || $dataUltimoInicio > $dataUltimoFim)) {
			$inicioAberto = DateTime::createFromFormat("Y-m-d H:i:s", $dataUltimoInicio);
			$inicioAbertoStr = $inicioAberto ? $inicioAberto->format("d/m/Y H:i") : $dataUltimoInicio;
			$motoristasLivres["EmJornada"][] = [
				"matricula"        => $motorista["enti_tx_matricula"],
				"Nome"             => $motorista["enti_tx_nome"],
				"ocupacao"         => $motorista["enti_tx_ocupacao"],
				"telefone"         => $telefoneContato($motorista),
				"tipoOperacaoNome" => (!empty($motorista["oper_tx_nome"]) ? $motorista["oper_tx_nome"] : "Sem Cargo"),
				"ultimaJornada"    => "Aberta desde ".$inicioAbertoStr,
				"inicioJornada"    => $inicioAbertoStr,
				"repouso"          => "----",
				"Apos8"            => "----",
				"Apos11"           => "----",
				"consulta"         => $dataReferenciaStr,
				"ADI_5322"         => (isset($parametro[0]["para_tx_adi5322"]) && $parametro[0]["para_tx_adi5322"] === "sim") ? "Sim" : "Não",
				"setor"            => $motorista["enti_setor_id"],
				"setorNome"        => $motorista["grup_tx_nome"],
				"subsetor"         => $motorista["enti_subSetor_id"],
				"subsetorNome"     => $motorista["sbgr_tx_nome"]
			];
			$totalMotoristasJornada++;
			continue;
		}

		$dataFormatada = DateTime::createFromFormat("Y-m-d H:i:s", $dataUltimoFim);
		$dataMais8Horas = clone $dataFormatada;
		$dataMais8Horas->modify("+8 hours");
		$dataMais11Horas = clone $dataFormatada;
		$dataMais11Horas->modify("+11 hours");

		$considerarADI = isset($parametro[0]["para_tx_adi5322"]) && $parametro[0]["para_tx_adi5322"] === "sim";
		$infoADI = $considerarADI ? "Sim" : "Não";

		$minimoAbsoluto = 8 * 60;
		$minimoCompleto = 11 * 60;

		$diferenca = $dataFormatada->diff($dataReferencia);
		$totalMinutos = ($diferenca->days * 24 * 60) + ($diferenca->h * 60) + $diferenca->i;

		$difRepouso = $totalMinutos - $minimoCompleto;
		$sinal = ($difRepouso < 0) ? "-" : "";
		$horas = abs($difRepouso) % (24 * 60);
		$horasFormatado = floor($horas / 60);
		$minutos = $horas % 60;
		$dias = floor(abs($difRepouso) / (24 * 60));
		if ($dias > 0) {
			$avisoRepouso = 
				$sinal .
				str_pad($horasFormatado, 2, "0", STR_PAD_LEFT) . ":" .
				str_pad($minutos, 2, "0", STR_PAD_LEFT)
				." (D+".$dias ." )";
		} else {
			$avisoRepouso = 
				$sinal .
				str_pad($horasFormatado, 2, "0", STR_PAD_LEFT) . ":" .
				str_pad($minutos, 2, "0", STR_PAD_LEFT);
		}
		$exibirApos8 = (!$considerarADI && $totalMinutos < $minimoCompleto) ? $dataMais8Horas->format("d/m/Y H:i") : "";
		$exibirApos11 = $dataMais11Horas->format("d/m/Y H:i");
		$dadosMotorista = [
			"matricula"       => $motorista["enti_tx_matricula"],
			"Nome"            => $motorista["enti_tx_nome"],
			"ocupacao"        => $motorista["enti_tx_ocupacao"],
			"telefone"        => $telefoneContato($motorista),
            "tipoOperacaoNome"=> (!empty($motorista["oper_tx_nome"]) ? $motorista["oper_tx_nome"] : "Sem Cargo"),
			"ultimaJornada"   => $dataFormatada->format("d/m/Y H:i"),
			"repouso"         => $avisoRepouso,
			"Apos8"           => $exibirApos8,
			"Apos11"          => $exibirApos11,
			"consulta"        => $dataReferenciaStr,
			"ADI_5322"        => $infoADI,
			"setor" 			=> $motorista["enti_setor_id"],
			"setorNome" 		=> $motorista["grup_tx_nome"],
			"subsetor" 			=> $motorista["enti_subSetor_id"],
			"subsetorNome" 		=> $motorista["sbgr_tx_nome"]
		];

		if ($totalMinutos < $minimoAbsoluto) {
			$motoristasLivres["naoPermitido"][] = $dadosMotorista;
		} elseif ($totalMinutos >= $minimoAbsoluto && $totalMinutos < $minimoCompleto) {
			$motoristasLivres["parcial"][] = $dadosMotorista;
		} else {
			$motoristasLivres["disponivel"][] = $dadosMotorista;
		}
		$totalMotoristasLivres += 1;
	}

	if (!empty($motoristasSemRegistro)) {
		$motoristasLivres["semRegistro"] = $motoristasSemRegistro;
	}
	if (!empty($motoristasFerias)) {
		$motoristasLivres["ferias"] = $motoristasFerias;
	}

	$motoristasLivres["total"] = [
		// Contagem direta de quem está em jornada aberta (antes era por subtração,
		// e só enxergava quem nunca tinha fechado uma jornada).
		"totalMotoristasJornada" => $totalMotoristasJornada,
		"totalMotoristasLivres" => $totalMotoristasLivres,
		"totalSemRegistro" => count($motoristasSemRegistro),
		"totalFerias" => count($motoristasFerias),
		"consulta"        => $dataReferenciaStr,
	];

	file_put_contents($path."/nc_logistica.json", json_encode($motoristasLivres, JSON_UNESCAPED_UNICODE));
}
