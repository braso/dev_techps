<?php


/*
		ini_set("display_errors", 1);
		error_reporting(E_ALL);
*/
		header("Cache-Control: no-cache, no-store, must-revalidate"); // HTTP 1.1.
		header("Pragma: no-cache"); // HTTP 1.0.
		header("Expires: 0");


	require_once __DIR__."/funcoes_ponto.php"; //Conecta incluso dentro de funcoes_ponto
	include_once "check_permission.php";

	function getRotulosEspelho(): array{
		static $rotulos = null;
		if($rotulos !== null){
			return $rotulos;
		}

		// Mantem a mesma precedencia usada na batida: nivel do usuario, ocupacao da entidade e fallback de sessao.
		$ocupacaoUsuario = trim((string)($_SESSION["user_tx_nivel"] ?? ""));
		if(empty($ocupacaoUsuario) && !empty($_SESSION["user_nb_entidade"])){
			$ocupacaoEntidade = mysqli_fetch_assoc(query(
				"SELECT enti_tx_ocupacao FROM entidade WHERE enti_nb_id = '".$_SESSION["user_nb_entidade"]."' LIMIT 1;"
			));
			$ocupacaoUsuario = trim((string)($ocupacaoEntidade["enti_tx_ocupacao"] ?? ""));
		}
		if(empty($ocupacaoUsuario) && !empty($_SESSION["enti_tx_ocupacao"])){
			$ocupacaoUsuario = trim((string)$_SESSION["enti_tx_ocupacao"]);
		}

		$ocupacaoNormalizada = strtolower($ocupacaoUsuario);
		$ehTerceirizado = in_array($ocupacaoNormalizada, ["terceirizado",], true);

		$rotulos = [
			"ehTerceirizado" => $ehTerceirizado,
			"modulo" => $ehTerceirizado ? "Produção" : "Ponto",
			"funcionario" => $ehTerceirizado ? "Nome" : "Funcionário",
			"funcionarioPlural" => $ehTerceirizado ? "Nome" : "Funcionários"
		];

		return $rotulos;
	}

	// 🔧 Gera rótulos dinâmicos baseado na ocupação de um motorista específico
	function getRotulosPorMotorista(array $motorista): array {
		$ocupacao = trim((string)($motorista["enti_tx_ocupacao"] ?? ""));
		$ocupacaoNormalizada = strtolower($ocupacao);
		$ehTerceirizado = in_array($ocupacaoNormalizada, ["terceirizado"], true);

			// Quando for terceirizado, tentar recuperar o nome do cargo cadastrado
			$cargoNome = "Médico";
			if($ehTerceirizado){
				$tipoOperacao = $motorista["enti_tx_tipoOperacao"] ?? null;
				if(!empty($tipoOperacao)){
					$op = mysqli_fetch_assoc(query("SELECT oper_tx_nome FROM operacao WHERE oper_nb_id = '".intval($tipoOperacao)."' LIMIT 1;"));
					if($op && !empty($op['oper_tx_nome'])){
						$cargoNome = $op['oper_tx_nome'];
					}
				}
			}

			return [
				"ehTerceirizado" => $ehTerceirizado,
				"modulo" => $ehTerceirizado ? "Produção" : "Ponto",
				"funcionario" => $ehTerceirizado ? $cargoNome : "Funcionário",
				"funcionarioPlural" => $ehTerceirizado ? $cargoNome : "Funcionários"
			];
	}

	// ===== Visualização do próprio espelho (somente leitura) =====
	// Quem está na batida de ponto (Registrar Ponto), mas não tem a permissão explícita
	// de /espelho_ponto.php, enxerga apenas o próprio espelho e não altera nada.
	function espelhoProprioPermitido(): bool{
		if(temPermissaoMenu('/espelho_ponto.php')){
			return false;
		}
		$nivel = trim((string)($_SESSION["user_tx_nivel"] ?? ""));
		// Administrador continua com o acesso completo de sempre (verificaPermissao libera).
		if(preg_match('/administrador|super\s+admin/i', $nivel)){
			return false;
		}
		if(temPermissaoMenu('/batida_ponto.php')){
			return true;
		}
		// Níveis operacionais sem perfil configurado continuam vendo o próprio espelho.
		return perfilAtivoDoUsuario() <= 0 && (bool)preg_match('/(funcionário|motorista|ajudante|terceirizado|tercerizado)/i', $nivel);
	}

	// A flag "Mês competência" do perfil libera o mês corrente inteiro no próprio espelho.
	function espelhoMesCompletoPerfil(): bool{
		$perfilId = perfilAtivoDoUsuario();
		if($perfilId <= 0){
			return false;
		}
		$rs = query("SELECT perfil_tx_espelhoMes FROM perfil_acesso WHERE perfil_nb_id = ? LIMIT 1;", "i", [$perfilId]);
		$row = $rs ? mysqli_fetch_assoc($rs) : null;
		return !empty($row) && (($row["perfil_tx_espelhoMes"] ?? "nao") === "sim");
	}

	// Sem a flag de mês competência, a janela é de 48 horas (ontem e hoje).
	function espelhoPeriodoProprio(array $motorista): array{
		if(espelhoMesCompletoPerfil()){
			$periodo = espelhoPeriodoSaldoProprio($motorista);
			return [$periodo["inicio"], $periodo["fim"]];
		}
		$inicio = date("Y-m-d", strtotime("-1 day"));
		$limiteInicio = !empty($motorista["enti_tx_admissao"])
			? substr((string)$motorista["enti_tx_admissao"], 0, 10)
			: date("Y-m-01");
		if($inicio < $limiteInicio){
			$inicio = $limiteInicio;
		}
		return [$inicio, date("Y-m-d")];
	}

	function espelhoForcarConsultaPropria(): void{
		$idEntidade = intval($_SESSION["user_nb_entidade"] ?? 0);
		$motoristaProprio = [];
		if($idEntidade > 0){
			$motoristaProprio = mysqli_fetch_assoc(query(
				"SELECT enti_nb_id, enti_tx_admissao, enti_nb_empresa FROM entidade WHERE enti_nb_id = {$idEntidade} LIMIT 1;"
			)) ?: [];
		}

		$_POST["busca_motorista"] = (string)$idEntidade;
		$empresaPropria = intval($motoristaProprio["enti_nb_empresa"] ?? 0);
		$_POST["busca_empresa"] = (string)($empresaPropria > 0 ? $empresaPropria : intval($_SESSION["user_nb_empresa"] ?? 0));

		[$inicio, $fim] = espelhoPeriodoProprio($motoristaProprio);
		$_POST["busca_periodo"] = [$inicio, $fim];
	}

	function normalizarFiltroArray($valor): array{
		if (is_array($valor)) {
			return array_values(array_filter(array_map('trim', $valor), function($v) { return $v !== ''; }));
		}
		if (is_string($valor) && $valor !== '') {
			$partes = array_map('trim', explode(',', $valor));
			return array_values(array_filter($partes, function($v) { return $v !== ''; }));
		}
		return [];
	}

	/**
	 * Resolve o periodo (inicio/fim ISO) da competencia para o espelho.
	 * Usa como a empresa fechou a competencia (civil ou personalizado);
	 * sem endosso, cai para a configuracao de periodo da empresa.
	 * Se houver um unico funcionario selecionado, usa a empresa dele.
	 */
	function espelhoPeriodoCompetencia(array $empresasIds, array $motoristasSelecionados, string $competencia): ?array{
		$competencia = trim($competencia);
		if(!preg_match('/^\d{4}-\d{2}$/', $competencia)){
			return null;
		}
		$empresasIds = array_values(array_filter(array_map('intval', $empresasIds), function($v){ return $v > 0; }));
		if(count($motoristasSelecionados) === 1 && function_exists("query")){
			$idMotorista = intval($motoristasSelecionados[0]);
			if($idMotorista > 0){
				$rsMotorista = query("SELECT enti_nb_empresa FROM entidade WHERE enti_nb_id = ? LIMIT 1", "i", [$idMotorista]);
				if($rsMotorista instanceof mysqli_result){
					$rowMotorista = mysqli_fetch_assoc($rsMotorista);
					$empresaMotorista = intval($rowMotorista["enti_nb_empresa"] ?? 0);
					if($empresaMotorista > 0){
						$empresasIds = [$empresaMotorista];
					}
				}
			}
		}
		$periodos = [];
		foreach(array_unique($empresasIds) as $empresaId){
			$fechamento = periodoFechamentoEmpresaCompetencia($empresaId, $competencia);
			if(empty($fechamento["inicio"]) || empty($fechamento["fim"])){
				$periodo = periodoEndossoPeriodoRelatorio($empresaId, $competencia);
				$fechamento = [
					"inicio" => $periodo["inicio"],
					"fim" => $periodo["fim"],
					"origem" => !empty($periodo["ativo"]) ? "personalizado" : "civil"
				];
			}
			if($fechamento["fim"] > date("Y-m-d")){
				$fechamento["fim"] = date("Y-m-d");
			}
			if($fechamento["fim"] < $fechamento["inicio"]){
				$fechamento["fim"] = $fechamento["inicio"];
			}
			$periodos[$empresaId] = $fechamento;
		}
		if(empty($periodos)){
			return null;
		}
		$unicos = [];
		foreach($periodos as $periodo){
			$unicos[$periodo["inicio"]."|".$periodo["fim"]] = $periodo;
		}
		if(count($unicos) === 1){
			return reset($unicos);
		}
		return reset($periodos);
	}

	/**
	 * Periodo efetivo do saldo do proprio funcionario.
	 *
	 * Usa o periodo que contem o dia de hoje (personalizado quando a empresa
	 * usa esse fechamento e ja esta na vigencia; civil caso contrario) e limita
	 * o fim a hoje e o inicio a admissao. E independente da janela de 48 horas
	 * usada apenas para exibir os dias no espelho.
	 */
	function espelhoPeriodoSaldoProprio(array $motorista): array{
		$hoje = date("Y-m-d");
		$competencia = date("Y-m");
		$forcarCivil = false;
		$cfgPeriodo = periodoEndossoConfigMotorista($motorista);
		if(!empty($cfgPeriodo["ativo"])){
			$periodoAtual = periodoEndossoPorData($cfgPeriodo, $hoje);
			$refAtual = substr(strval($periodoAtual["ref"] ?? ""), 0, 7);
			if(preg_match('/^\d{4}-\d{2}$/', $refAtual)){
				$competencia = $refAtual;
			}else{
				// Hoje ainda esta antes da vigencia do periodo personalizado.
				$forcarCivil = true;
			}
		}

		$inicio = date("Y-m-01");
		$fim = $hoje;
		if(!$forcarCivil){
			$empresaId = intval($motorista["enti_nb_empresa"] ?? 0);
			$motoristaId = intval($motorista["enti_nb_id"] ?? 0);
			$periodo = espelhoPeriodoCompetencia(
				$empresaId > 0 ? [$empresaId] : [],
				$motoristaId > 0 ? [$motoristaId] : [],
				$competencia
			);
			$inicio = strval($periodo["inicio"] ?? $inicio);
			$fim = strval($periodo["fim"] ?? $fim);
			if($inicio > $hoje){
				// Competencia futura/clipada pela vigencia: ainda e mes civil.
				$inicio = date("Y-m-01");
				$fim = $hoje;
			}
		}
		if($fim > $hoje){
			$fim = $hoje;
		}
		$admissao = trim(strval($motorista["enti_tx_admissao"] ?? ""));
		if($admissao !== "" && preg_match('/^\d{4}-\d{2}-\d{2}$/', $admissao) && $inicio < $admissao){
			$inicio = $admissao;
		}
		if($fim < $inicio){
			$fim = $inicio;
		}
		return ["inicio" => $inicio, "fim" => $fim];
	}

	/**
	 * Monta as linhas do espelho e o total de um intervalo de datas para um
	 * funcionario. Usado tanto para o intervalo exibido quanto para o periodo
	 * completo do saldo no modo somente leitura.
	 */
	function espelhoCalcularLinhasMotorista(array $motorista, array $rotulosMotorista, DateTime $inicio, DateTime $fim, bool $modoProprio): array{
		$startDate = clone $inicio;
		$endDate = clone $fim;
		$rows = [];

		//Conferir se há dias do mês já endossados{
		$cfgPeriodoEspelho = periodoEndossoConfigMotorista($motorista);
		$usarPeriodoPersonalizado = !empty($cfgPeriodoEspelho["ativo"]) || periodoEndossoExisteLinhaPersonalizada($motorista);
		$pontosArmazenadosCustom = [];
		if($usarPeriodoPersonalizado){
			$pontosArmazenadosCustom = periodoEndossoPontosArmazenados($motorista, $startDate->format("Y-m-d"), $endDate->format("Y-m-d"));
			$rows = array_values($pontosArmazenadosCustom["por_data"] ?? []);
			usort($rows, function($a, $b){
				$da = DateTime::createFromFormat("d/m/Y", strval($a["data"] ?? ""));
				$db = DateTime::createFromFormat("d/m/Y", strval($b["data"] ?? ""));
				if(!$da || !$db){ return 0; }
				return $da <=> $db;
			});
		}else{
			$endossoMes = montarEndossoMes($startDate, $motorista);
			if(!empty($endossoMes)){
				$diasEndossados = 0;
				foreach($endossoMes["endo_tx_pontos"] as $row){
					$day = DateTime::createFromFormat("d/m/Y", $row["data"]);
					if($day >= $startDate && $day <= $endDate){
						// Não aplicar tolerância aqui - os dados do endosso já foram processados
						$diasEndossados++;
						// Remove colunas de escala que não têm cabeçalho no espelho de ponto
						if(isset($row["inicioEscala"])) unset($row["inicioEscala"]);
						if(isset($row["fimEscala"])) unset($row["fimEscala"]);
						$rows[] = $row;
					}
				}
				if($diasEndossados > 0){
					$startDate->modify("+{$diasEndossados} day");
				}
			}
		}
		//}

		// Loop for para percorrer as datas
		$configFalta = parametroFaltaConfig($motorista);
		$descFaltasNaoJustificadas = "00:00";
		$qtdDiasNaoJustificados = 0;
		for ($date = $startDate; $date <= $endDate; $date->modify("+1 day")){
			if($usarPeriodoPersonalizado && isset($pontosArmazenadosCustom["por_data"][$date->format("d/m/Y")])){
				continue;
			}
			$aDetalhado = diaDetalhePonto($motorista, $date->format("Y-m-d"));
			$ehFaltaDia = diaDetalheEhFaltaNaoJustificada($aDetalhado);

			/* Falta nao justificada: o espelho e o retrato dia a dia do
			   funcionario. O dia entra com o saldo negativo da jornada
			   prevista e e somado normalmente ao periodo, de modo que os
			   dias positivos seguintes abatem esse negativo. O desconto
			   efetivo continua sendo aplicado uma unica vez no endosso;
			   periodos ja endossados vem das linhas gravadas no endosso. */
			if($ehFaltaDia){
				$horasFalta = diaDetalheHorasFaltaNaoJustificada($aDetalhado);
				$descFaltasNaoJustificadas = operarHorarios([$descFaltasNaoJustificadas, $horasFalta], "+");
				$qtdDiasNaoJustificados++;
				if($horasFalta != "00:00"){
					$aDetalhado["diffSaldo"] = "-".$horasFalta;
				}
			}

			// Tolerância: zera o SALDO DIÁRIO(**) do dia dentro do limite.
			$aDetalhado = aplicarToleranciaSaldoDiario($motorista, $aDetalhado);

			/* Marca o DSR na coluna do dia da semana. Vai aqui, e não em
			   $aDetalhado, porque chave nova naquele array viraria coluna
			   nova na tabela e no total — todo consumidor transforma esse
			   array em linha e remove inicioEscala/fimEscala à mão. */
			if(function_exists("parametroDiaSemana")){
				/* O motorista do espelho pode herdar o parâmetro da
				   empresa (enti_nb_parametro vazio): para o DSR e o
				   percentual, usa o parâmetro efetivo. */
				$motoristaCfgDiaSemana = $motorista;
				if(empty($motoristaCfgDiaSemana["para_tx_tipo"]) && !empty($motoristaCfgDiaSemana["empr_nb_parametro"])){
					$parametroEmpresaDsr = mysqli_fetch_assoc(query(
						"SELECT * FROM parametro WHERE para_nb_id = ".intval($motoristaCfgDiaSemana["empr_nb_parametro"])." LIMIT 1"
					));
					if(!empty($parametroEmpresaDsr)){
						$motoristaCfgDiaSemana = array_merge($motoristaCfgDiaSemana, $parametroEmpresaDsr);
					}
				}
				$cfgDiaSemana = parametroDiaSemana($motoristaCfgDiaSemana, $date->format("Y-m-d"));
				if(!empty($cfgDiaSemana["ehDsr"])){
					$tituloDsr = "Descanso semanal remunerado";
					if($cfgDiaSemana["perc"] !== null){
						$tituloDsr .= " — se trabalhado, paga ".$cfgDiaSemana["perc"]."%";
					}
					$aDetalhado["diaSemana"] .= " <a><i style='color:#2563eb;' title='"
						.htmlspecialchars($tituloDsr, ENT_QUOTES)
						."' class='fa fa-bed'></i></a>";
				}
			}

			if(isset($aDetalhado['inicioEscala'])) unset($aDetalhado['inicioEscala']);
			if(isset($aDetalhado['fimEscala'])) unset($aDetalhado['fimEscala']);

			$colunasAManterZeros = ["inicioJornada", "inicioRefeicao", "fimRefeicao", "fimJornada", "jornadaPrevista", "diffSaldo"];
			foreach($aDetalhado as $key => &$value){
				if(in_array($key, $colunasAManterZeros)){//Se for das colunas de início de jornada, refeição ou "Jornada Prevista", mantém os valores zerados.
					continue;
				}
				if($value == "00:00"){
					$value = "";
				}
			}
			unset($value);

			// No modo somente leitura não há link de ajuste na primeira coluna.
			$colunaAjuste = $modoProprio? "": verificaTolerancia($aDetalhado["diffSaldo"], $date->format("Y-m-d"), $motorista["enti_nb_id"]);
			$row = array_merge([$colunaAjuste], $aDetalhado);

			// Substituir "00:00" por vazio em todos os campos da linha final, exceto colunas protegidas se necessário
			foreach($row as $key => &$val){
				if(is_string($val) && trim($val) === "00:00"){
					$val = "";
				}
			}
			unset($val);

			// Se for terceirizado, reduzir a linha para as colunas solicitadas
			if(!empty($rotulosMotorista["ehTerceirizado"]) && $rotulosMotorista["ehTerceirizado"]){
				$primeiro = array_values($row)[0] ?? ""; // marcador de tolerância (posição 0)
				$filtered = [];
				$filtered[] = $primeiro; // coluna vazia/marcador
				$filtered['data'] = $row['data'] ?? '';
				$filtered['diaSemana'] = $row['diaSemana'] ?? '';
				$filtered['inicioJornada'] = $row['inicioJornada'] ?? '';
				$filtered['fimJornada'] = $row['fimJornada'] ?? '';
				$filtered['jornadaPrevista'] = $row['jornadaPrevista'] ?? '';
				// 'diffJornadaEfetiva' corresponde a "JORNADA EFETIVA"
				$filtered['diffJornadaEfetiva'] = $row['diffJornadaEfetiva'] ?? $row['diffJornada'] ?? '';
				$filtered['diffSaldo'] = $row['diffSaldo'] ?? '';
				$row = $filtered;
			}
			$rows[] = $row;
		}

		$totalResumo = [];
		if(!empty($rows)){
			$totalResumo = setTotalResumo(array_slice(array_keys($rows[0]), 7));
			somarTotais($totalResumo, $rows);
		}

		return [
			"rows" => $rows,
			"totalResumo" => $totalResumo,
			"descFaltasNaoJustificadas" => $descFaltasNaoJustificadas,
			"qtdDiasNaoJustificados" => $qtdDiasNaoJustificados,
			"configFalta" => $configFalta,
			"usarPeriodoPersonalizado" => $usarPeriodoPersonalizado,
			"pontosArmazenadosCustom" => $pontosArmazenadosCustom,
		];
	}

	function renderFiltroCheckboxGroup($titulo, $name, $opcoes, $selecionados, $width=3, $infoHtml="") {
		$selecionados = normalizarFiltroArray($selecionados);
		$selecionadosQtd = count($selecionados);
		$tituloRender = $titulo;
		if($selecionadosQtd === 1){
			$valorSelecionado = (string)$selecionados[0];
			$labelSelecionado = "";
			foreach($opcoes as $valor => $rotulo){
				if((string)$valor === $valorSelecionado){
					$labelSelecionado = (string)$rotulo;
					break;
				}
			}
			if($labelSelecionado !== ""){
				$tituloRender = $labelSelecionado;
			}
		}elseif($selecionadosQtd > 1){
			$tituloRender = $titulo." ({$selecionadosQtd})";
		}
		$nameAttr = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
		$habilitarBusca = in_array($name, ["busca_motorista", "busca_empresa"], true);
		$placeholderBusca = "Digite para filtrar";
		if($name === "busca_motorista"){
			$placeholderBusca = "Digite o nome do funcionário";
		}elseif($name === "busca_empresa"){
			$placeholderBusca = "Digite o nome da empresa";
		}
		$groupId = preg_replace('/[^a-zA-Z0-9_]/', '_', $name);
		$hiddenValue = htmlspecialchars(implode(',', $selecionados), ENT_QUOTES, 'UTF-8');
		$tituloAttr = htmlspecialchars($titulo, ENT_QUOTES, 'UTF-8');
		$tituloRenderAttr = htmlspecialchars($tituloRender, ENT_QUOTES, 'UTF-8');

		$html = "<div class='col-sm-{$width} margin-bottom-5 campo-fit-content'>"
			."<div class='filtro-dropdown' data-filter-group='".$groupId."' style='position:relative; overflow:visible;'>"
			."<button type='button' class='btn btn-default btn-block filtro-dropdown-toggle js-filtro-toggle' data-target='".$nameAttr."' data-base-label='".$tituloAttr."' aria-expanded='false' style='display:flex; justify-content:space-between; align-items:center; gap:10px;'>"
			."<span class='js-filtro-label' style='text-align:left;'>".$tituloRenderAttr."</span>"
			."<span class='caret'></span>"
			."</button>"
			."<div class='filtro-dropdown-menu' style='display:none; position:absolute; left:0; right:0; top:calc(100% + 4px); z-index:1050; background:#fff; border:1px solid #d9d9d9; border-radius:8px; box-shadow:0 12px 30px rgba(0,0,0,.12); padding:10px; max-height:260px; overflow:auto;'>"
			."<input type='hidden' class='js-filtro-hidden' data-filter-name='".$nameAttr."' name='".$nameAttr."' value='".$hiddenValue."'>"
			."<div style='display:flex; gap:6px; flex-wrap:wrap; margin-bottom:10px;'>"
			."<button type='button' class='btn btn-xs btn-default js-filtro-todos' data-target='".$nameAttr."' data-action='all'>Marcar todos</button>"
			."<button type='button' class='btn btn-xs btn-default js-filtro-todos' data-target='".$nameAttr."' data-action='none'>Desmarcar todos</button>"
			."</div>";

		if($habilitarBusca){
			$html .= "<input type='text' class='form-control input-sm js-filtro-search' data-target='".$nameAttr."'"
				." placeholder='".htmlspecialchars($placeholderBusca, ENT_QUOTES, 'UTF-8')."'"
				." style='margin-bottom:10px;' autocomplete='off'>";
		}

		if(empty($opcoes)){
			$html .= "<div style='color:#777;'>Sem opções</div>";
		}else{
			foreach($opcoes as $valor => $rotulo){
				$valorStr = (string)$valor;
				$checked = in_array($valorStr, $selecionados, true) ? "checked" : "";
				$html .= "<label class='js-filtro-item' style='display:block; margin-bottom:6px; font-weight:normal; cursor:pointer;'>"
					."<input type='checkbox' class='js-filtro-checkbox' data-target='".$nameAttr."' value='".htmlspecialchars($valorStr, ENT_QUOTES, 'UTF-8')."' ".$checked." style='margin-right:6px;'>"
					.htmlspecialchars($rotulo)
					."</label>";
			}
		}

		$html .= "</div></div>".$infoHtml."</div>";
		return $html;
	}

	function montarMensagemParametro(array &$motorista): string{
		$mensagemParametro = $motorista["para_tx_nome"];
		if($motorista["para_tx_tipo"] == "horas_por_dia"){
			$mensagemParametro .= " Semanal (".$motorista["enti_tx_jornadaSemanal"]."), Sábado (".$motorista["enti_tx_jornadaSabado"].")";
		}elseif(($motorista["para_tx_tipo"] == "escala")){
			$escala = mysqli_fetch_assoc(query("SELECT * FROM escala WHERE esca_nb_parametro = ".intval($motorista["enti_nb_parametro"])));
			if(!empty($escala)){
				$mensagemParametro .= "<br>Dia 1: ".(new DateTime($escala["esca_tx_dataInicio"]))->format("d/m/Y");
				$diasEscalaMensagem = mysqli_fetch_all(query(
					"SELECT * FROM escala_dia WHERE esca_nb_escala = ".intval($escala["esca_nb_id"])." ORDER BY esca_nb_numeroDia ASC"
				), MYSQLI_ASSOC);
				$resumoEscalaMensagem = parametroResumoJornada(
					array_merge($motorista, ["para_tx_tipo" => "escala"]),
					$diasEscalaMensagem,
					intval($escala["esca_nb_periodicidade"] ?? 0)
				);
				if(!empty($resumoEscalaMensagem["resumo"])){
					$mensagemParametro .= "<br>".htmlspecialchars(strval($resumoEscalaMensagem["resumo"]), ENT_QUOTES, "UTF-8");
				}
				$detalheDiasMensagem = escalaResumoDiasTexto($diasEscalaMensagem, intval($escala["esca_nb_periodicidade"] ?? 0));
				if($detalheDiasMensagem !== ""){
					$mensagemParametro .= "<br><small>".htmlspecialchars($detalheDiasMensagem, ENT_QUOTES, "UTF-8")."</small>";
				}
			}
		}

		if(!empty($motorista["empr_nb_parametro"])){
			$parametroEmpresa = mysqli_fetch_assoc(query(
				"SELECT para_tx_jornadaSemanal, para_tx_jornadaSabado, para_tx_percHESemanal, para_tx_percHEEx, para_nb_id, para_tx_nome, para_tx_tipo FROM parametro"
					." WHERE para_tx_status = 'ativo'"
						." AND para_nb_id = ".$motorista["empr_nb_parametro"]
					." LIMIT 1;"
			));
			
			if(!empty($parametroEmpresa)){
				if($parametroEmpresa["para_tx_tipo"] == "horas_por_dia"){
					$padronizado = (
						[$motorista["para_nb_id"], $motorista["para_tx_jornadaSemanal"], $motorista["para_tx_jornadaSabado"], $motorista["para_tx_percHESemanal"], $motorista["para_tx_percHEEx"]]
						==
						[$parametroEmpresa["para_nb_id"], $parametroEmpresa["para_tx_jornadaSemanal"], $parametroEmpresa["para_tx_jornadaSabado"], $parametroEmpresa["para_tx_percHESemanal"], $parametroEmpresa["para_tx_percHEEx"]]
					);
				}else{
					$padronizado = (
						[$motorista["para_nb_id"], $motorista["para_tx_percHESemanal"], $motorista["para_tx_percHEEx"]]
						==
						[$parametroEmpresa["para_nb_id"], $parametroEmpresa["para_tx_percHESemanal"], $parametroEmpresa["para_tx_percHEEx"]]
					);
				}

				$mensagemParametro = (!$padronizado? "Não ": "")."Padronizado.<br>";
				$mensagemParametro .= "{$motorista["para_tx_nome"]}";
				if(!empty($motorista["para_tx_jornadaSemanal"]) && !empty($motorista["para_tx_jornadaSabado"])){
					$mensagemParametro .= "<br>Semanal ({$motorista["para_tx_jornadaSemanal"]}), Sábado ({$motorista["para_tx_jornadaSabado"]})";
				}
			}
		}
		return $mensagemParametro;
	}


	function redirParaAbono(){
		unset($_POST["acao"]);
		if(empty($_POST['busca_motorista'])){
			header("Location: {$_ENV["APP_PATH"]}{$_ENV["CONTEX_PATH"]}/cadastro_abono.php");
			exit;
		}

		$_POST["acao"] = "index";
		echo criarHiddenForm(
			"form_abono",
			array_keys($_POST),
			array_values($_POST),
			"cadastro_abono.php"
		);
		echo "<script>document.form_abono.submit();</script>";
		exit;
	}

	function redirParaAjustePonto(){
		$rotulos = getRotulosEspelho();
		unset($_POST["acao"]);
		if(empty($_POST['busca_motorista'])){
			if(in_array($_SESSION["user_tx_nivel"], ["Motorista", "Ajudante", "Funcionário", "Terceirizado",])){
				$_POST['busca_motorista'] = $_SESSION["user_nb_entidade"];
			}else{
				set_status("ERRO: Selecione um {$rotulos["funcionario"]} para ajustar a {$rotulos["modulo"]}.");
				index();
				exit;
			}
		}

		$_POST["acao"] = "index";
		$_POST["idMotorista"] = $_POST["busca_motorista"];
		$_POST["data"] = $_POST["busca_periodo"][0] ?? date("Y-m-d");

		echo criarHiddenForm(
			"form_ajuste",
			array_keys($_POST),
			array_values($_POST),
			"ajuste_pontofuncionario.php"
		);
		echo "<script>document.form_ajuste.submit();</script>";
		exit;
	}
	/*// funcao paa chamar a pagina de ajuste de ponto do funcionario
	function redirParaAjustePonto(){
		unset($_POST["acao"]);
		if(empty($_POST['busca_motorista'])){
			header("Location: {$_ENV["APP_PATH"]}{$_ENV["CONTEX_PATH"]}/ajuste_pontofuncionario.php");
			exit;
		}

		$_POST["acao"] = "index";
		echo criarHiddenForm(
			"form_ajuste_ponto",
			array_keys($_POST),
			array_values($_POST),
			"ajuste_pontofuncionario.php"
		);
		echo "<script>document.form_ajuste_ponto.submit();</script>";
		exit;
	}*/


	function buscarEspelho(){
		$rotulos = getRotulosEspelho();
		include_once "check_permission.php";
		$temPermissao = temPermissaoMenu('/espelho_ponto.php');
		$modoProprio = !$temPermissao && espelhoProprioPermitido();
		if(!$temPermissao && !$modoProprio){
			verificaPermissao('/espelho_ponto.php');
		}
		if($modoProprio){
			espelhoForcarConsultaPropria();
		}elseif(in_array($_SESSION["user_tx_nivel"], ["Motorista", "Ajudante", "Funcionário", "Terceirizado", "Tercerizado"]) && !$temPermissao){
            [$_POST["busca_motorista"], $_POST["busca_empresa"]] = [$_SESSION["user_nb_entidade"], (string)$_SESSION["user_nb_empresa"]];
		}
		
		//Confere se há algum erro na pesquisa{
			try{

				if(empty($_POST["busca_periodo"]) && !empty($_POST["periodo_abono"])){
					$_POST["busca_periodo"] = $_POST["periodo_abono"];
					unset($_POST["periodo_abono"]);
				}
				if(empty($_POST["busca_empresa"]) && !empty($_SESSION["user_nb_empresa"])){
					$_POST["busca_empresa"] = (string)$_SESSION["user_nb_empresa"];
				}
				$empresasSelecionadas = normalizarFiltroArray($_POST["busca_empresa"] ?? "");
				$empresasIds = array_map('intval', $empresasSelecionadas);
				$empresasIds = array_values(array_filter($empresasIds, function($v){ return $v > 0; }));
				$condEmpresaBusca = "";
				if(!empty($empresasIds)){
					$condEmpresaBusca = " AND enti_nb_empresa IN (".implode(',', $empresasIds).")";
				}
				$motoristasSelecionados = normalizarFiltroArray($_POST["busca_motorista"] ?? "");
				if(empty($motoristasSelecionados) && !empty($_POST["busca_motorista"])){
					$motoristasSelecionados = [$_POST["busca_motorista"]];
				}
				if(count($motoristasSelecionados) > 1 && empty($empresasIds)){
					throw new Exception("Selecione ao menos uma Empresa para consultar múltiplos {$rotulos["funcionarioPlural"]}.");
				}

				$competencia = trim((string)($_POST["busca_competencia"] ?? ""));
				$competenciaAuto = !empty($_POST["competencia_auto"]);
				$periodoManual = !empty($_POST["periodo_manual"]);
				if(!$modoProprio && $competencia !== "" && !$periodoManual){
					if(!preg_match('/^\d{4}-\d{2}$/', $competencia)){
						$_POST["errorFields"][] = "busca_competencia";
						throw new Exception("Competência inválida. Informe mês e ano.");
					}
					if($competencia > date("Y-m")){
						$_POST["errorFields"][] = "busca_competencia";
						throw new Exception("Competência não pode ser posterior ao mês atual (".date("m/Y").").");
					}
					$periodoCompetencia = espelhoPeriodoCompetencia($empresasIds, $motoristasSelecionados, $competencia);
					if(!empty($periodoCompetencia)){
						$periodoAuto = [$periodoCompetencia["inicio"], $periodoCompetencia["fim"]];
						$periodoSubmetido = $_POST["busca_periodo"] ?? [];
						if(is_string($periodoSubmetido) && $periodoSubmetido !== ""){
							$periodoSubmetido = array_map('trim', explode(" - ", $periodoSubmetido));
						}
						$usarCompetencia = $competenciaAuto || empty($periodoSubmetido) || ($periodoSubmetido === $periodoAuto);
						if($usarCompetencia){
							$_POST["busca_periodo"] = $periodoAuto;
						}else{
							// Periodo alterado manualmente depois da competencia: prevalece o periodo informado.
							$_POST["busca_competencia"] = "";
						}
					}
					$_POST["periodo_manual"] = "";
				}elseif(!$modoProprio && $periodoManual){
					$_POST["busca_competencia"] = "";
					$_POST["periodo_manual"] = "";
				}
				$_POST["competencia_auto"] = "";
	
				//Conferir campos obrigatórios{
					$camposObrig = [
						"busca_empresa" => "Empresa",
						"busca_motorista" => $rotulos["funcionario"],
						"busca_periodo" => "Período"
					];
					$errorMsg = conferirCamposObrig($camposObrig, $_POST);
					
					if(!empty($errorMsg)){
						throw new Exception($errorMsg);
					}
				//}

				if(is_string($_POST["busca_periodo"])){
					$_POST["busca_periodo"] = explode(" - ", $_POST["busca_periodo"]);
				}

				if($_POST["busca_periodo"][0] > date("Y-m-t") || $_POST["busca_periodo"][1] > date("Y-m-t")){
					$_POST["errorFields"][] = "busca_periodo";
					throw new Exception("Data de pesquisa não pode ser após o mês atual (".date("m/Y").").");
				}else{
					if(count($motoristasSelecionados) === 1){
						$motorista = mysqli_fetch_assoc(query(
							"SELECT enti_tx_admissao FROM entidade"
								." WHERE enti_tx_status = 'ativo'"
									.$condEmpresaBusca
									." AND enti_nb_id = ".intval($motoristasSelecionados[0])
								." LIMIT 1;"
							));
	
						if(empty($motorista)){
							$_POST["errorFields"][] = "busca_motorista";
							throw new Exception("Este {$rotulos["funcionario"]} não pertence a esta empresa.");
						}

						//Conferir se a data de início da pesquisa está antes do cadastro do motorista{
							$dataInicio = new DateTime($_POST["busca_periodo"][0]);
							$dataFim = new DateTime($_POST["busca_periodo"][1]);
							$data_cadastro = new DateTime($motorista["enti_tx_admissao"]);
							if($dataFim->format("Y-m") < $data_cadastro->format("Y-m")){
								$_POST["errorFields"][] = "busca_periodo";
								throw new Exception("O mês inicial deve ser posterior ou igual ao mês de admissão do {$rotulos["funcionario"]} (".$data_cadastro->format("m/Y").").");
							}
							if($dataInicio->format("Y-m") < $data_cadastro->format("Y-m")){
								$_POST["busca_periodo"][0] = $data_cadastro->format("Y-m-d");
							}
						//}
					}
				}
			}catch(Exception $error){
				set_status("ERRO: ".$error->getMessage());
				unset($_POST["acao"]);
			}
		//}

		index();
		exit;
	}

	function index(){
		$rotulos = getRotulosEspelho();
		
		//ARQUIVO QUE VALIDA A PERMISSAO VIA PERFIL DE USUARIO VINCULADO
        // APATH QUE O USER ESTA TENTANDO ACESSAR PARA VERIFICAR NO PERFIL SE TEM ACESSO2
		include_once "check_permission.php";
        $temPermissao = temPermissaoMenu('/espelho_ponto.php');
		$modoProprio = !$temPermissao && espelhoProprioPermitido();
		if(!$temPermissao && !$modoProprio){
			verificaPermissao('/espelho_ponto.php');
		}
		if($modoProprio){
			espelhoForcarConsultaPropria();
		}
		if(!$modoProprio && !array_key_exists("busca_competencia", $_POST)){
			$_POST["busca_competencia"] = date("Y-m");
		}
		
		cabecalho(empty($_POST["title"])? "Buscar Espelho de {$rotulos["modulo"]}": $_POST["title"]);
		
		// Definir ajustarPonto globalmente logo no início, antes de qualquer tabela.
		// No modo somente leitura do próprio espelho o ajuste não é oferecido.
		if(!$modoProprio){
			echo "<script>
				function ajustarPonto(idMotorista, data){
					var form = document.querySelector('form[name=\"form_ajuste_ponto\"]');
					if(!form){ alert('Formulário de ajuste não encontrado.'); return; }
					var fieldId = form.querySelector('[name=\"idMotorista\"]');
					var fieldData = form.querySelector('[name=\"data\"]');
					if(fieldId) fieldId.value = idMotorista;
					if(fieldData) fieldData.value = data;
					form.submit();
				}
			</script>";
		}

		echo "<style>";
		include "css/espelho_ponto.css";
		echo "
			.js-filtro-toggle { max-width: 100%; white-space: nowrap; }
			.js-filtro-toggle .js-filtro-label {
				overflow: hidden;
				text-overflow: ellipsis;
				white-space: nowrap;
				flex: 1 1 auto;
				min-width: 0;
				display: block;
			}
			.js-filtro-toggle .caret { flex-shrink: 0; margin-left: 6px; }
			.js-filtro-item { max-width: 100%; overflow-wrap: break-word; }
		";
		echo "</style>";

		//CAMPOS DE CONSULTA{
			$funcionariosPlacas = [];
			$condBuscaMotorista = "AND enti_tx_status = 'ativo'";
			$condBuscaEmpresa = "AND empr_tx_status = 'ativo'";

			if($modoProprio){
                $condBuscaMotorista .= " AND enti_nb_id = '".intval($_SESSION["user_nb_entidade"])."'";
				
				$motoristaLogado = mysqli_fetch_assoc(query("SELECT enti_tx_nome FROM entidade WHERE enti_nb_id = ".intval($_SESSION["user_nb_entidade"])." LIMIT 1"));
				
				$searchFields = [
					campo($rotulos["funcionario"], "nome_motorista_view", ($motoristaLogado["enti_tx_nome"] ?? ""), 4, "", "readonly")
				];

			}elseif(in_array($_SESSION["user_tx_nivel"], ["Motorista", "Ajudante", "Funcionário", "Terceirizado", "Tercerizado"]) && !$temPermissao){
                [$_POST["busca_motorista"], $_POST["busca_empresa"]] = [$_SESSION["user_nb_entidade"], (string)$_SESSION["user_nb_empresa"]];
                $condBuscaMotorista .= " AND enti_nb_id = '".$_SESSION["user_nb_entidade"]."'";
				
				$motoristaLogado = mysqli_fetch_assoc(query("SELECT enti_tx_nome FROM entidade WHERE enti_nb_id = ".$_SESSION["user_nb_entidade"]." LIMIT 1"));
				
				$searchFields = [
					campo($rotulos["funcionario"], "nome_motorista_view", $motoristaLogado["enti_tx_nome"], 4, "", "readonly")
				];

			}else{
				if(empty($_POST["busca_empresa"]) && !empty($_SESSION["user_nb_empresa"])){
					$_POST["busca_empresa"] = (string)$_SESSION["user_nb_empresa"];
				}
				$empresasSelecionadas = normalizarFiltroArray($_POST["busca_empresa"] ?? "");

				$empresasOpcoes = [];
				$empresasResult = query("SELECT empr_nb_id, empr_tx_nome FROM empresa WHERE empr_tx_status = 'ativo' ORDER BY empr_tx_nome ASC");
				while($rowEmpresa = mysqli_fetch_assoc($empresasResult)){
					$empresasOpcoes[$rowEmpresa['empr_nb_id']] = $rowEmpresa['empr_tx_nome'];
				}
                
                // Filtros adicionais: Cargo e Setor
				// Ambos influenciam a lista de colaboradores/funcionarios.

				// Condicoes para filtrar colaboradores/funcionarios por Cargo/Setor/Subsetor.
                $condCargoSetor = "";
				
				// Se tiver Cargo selecionado, adiciona ao filtro
				if (!empty($_POST["busca_operacao"])) {
					$condCargoSetor .= " AND enti_tx_tipoOperacao = ".intval($_POST["busca_operacao"]);
				}
				
				// Se tiver Setor selecionado, adiciona ao filtro
                if (!empty($_POST["busca_setor"])) {
                    $condCargoSetor .= " AND enti_setor_id = ".intval($_POST["busca_setor"]);
                }
                /* Vários subsetores de uma vez. Antes era um por um: quem
                   precisava de dois tinha de rodar o espelho duas vezes e
                   juntar na mão. Mesmo tratamento que empresa e funcionário já
                   recebem — o filtro chega como lista separada por vírgula. */
                $subsetoresSelecionados = array_values(array_filter(
                    array_map('intval', normalizarFiltroArray($_POST["busca_subsetor"] ?? "")),
                    function($v){ return $v > 0; }
                ));
                if (!empty($subsetoresSelecionados)) {
                    $condCargoSetor .= " AND enti_subSetor_id IN (".implode(',', $subsetoresSelecionados).")";
                }
				$funcionariosOpcoes = [];
				if (!empty($empresasSelecionadas)) {
					$idsEmpresa = array_map('intval', $empresasSelecionadas);
					$idsEmpresa = array_values(array_filter($idsEmpresa, function($v){ return $v > 0; }));
					if(!empty($idsEmpresa)){
						$condCargoSetor .= " AND enti_nb_empresa IN (".implode(',', $idsEmpresa).")";

						$funcionariosResult = query(
							"SELECT DISTINCT enti_nb_id, enti_tx_nome, enti_tx_matricula
							 FROM entidade
							 WHERE enti_tx_status = 'ativo'"
							.$condBuscaMotorista.
							" AND enti_nb_empresa IN (".implode(',', $idsEmpresa).")"
							.$condCargoSetor.
							" AND EXISTS (
								SELECT 1 FROM user
								JOIN usuario_perfil up ON up.user_nb_id = user.user_nb_id
								JOIN perfil_menu_item pmi ON pmi.perfil_nb_id = up.perfil_nb_id
								JOIN menu_item mi ON mi.menu_nb_id = pmi.menu_nb_id
								WHERE user.user_nb_entidade = entidade.enti_nb_id
								  AND user.user_tx_status = 'ativo'
								  AND up.ativo = 1
								  AND pmi.perm_ver = 1
								  AND mi.menu_tx_ativo = 1
								  AND mi.menu_tx_path = '/batida_ponto.php'
							)
							 ORDER BY enti_tx_nome ASC"
						);
						while($rowFuncionario = mysqli_fetch_assoc($funcionariosResult)){
							$funcionariosOpcoes[$rowFuncionario['enti_nb_id']] = "[".$rowFuncionario['enti_tx_matricula']."] ".$rowFuncionario['enti_tx_nome'];
						}
					}
					if(!empty($funcionariosOpcoes)){
						$idsFuncionariosPlacas = array_map('intval', array_keys($funcionariosOpcoes));
						$idsFuncionariosPlacas = array_values(array_filter($idsFuncionariosPlacas, function($v){ return $v > 0; }));
						if(!empty($idsFuncionariosPlacas)){
							$placasFuncionariosResult = query(
								"SELECT plac_nb_entidade, plac_tx_placa
								 FROM placa
								 WHERE plac_nb_entidade IN (".implode(',', $idsFuncionariosPlacas).")
								   AND plac_tx_placa IS NOT NULL
								   AND plac_tx_placa <> ''
								 ORDER BY plac_nb_id DESC"
							);
							while($placasFuncionariosResult && ($rowPlacaFuncionario = mysqli_fetch_assoc($placasFuncionariosResult))){
								$idFuncionarioPlaca = intval($rowPlacaFuncionario['plac_nb_entidade']);
								if(!isset($funcionariosPlacas[$idFuncionarioPlaca])){
									$funcionariosPlacas[$idFuncionarioPlaca] = strval($rowPlacaFuncionario['plac_tx_placa']);
								}
							}
						}
					}
				}

                /* Subsetores do setor escolhido. Aqui só se contava quantos
                   havia, para decidir se o filtro aparecia, e a lista era
                   buscada de novo lá embaixo pelo combo_bd. Agora uma consulta
                   só resolve as duas coisas: decidir e montar as opções. */
                $subsetoresOpcoes = [];
                if (!empty($_POST["busca_setor"])) {
                    $subsetoresResult = query(
                        "SELECT sbgr_nb_id, sbgr_tx_nome
                           FROM sbgrupos_documentos
                          WHERE sbgr_tx_status = 'ativo'
                            AND sbgr_nb_idgrup = ".intval($_POST["busca_setor"])."
                          ORDER BY sbgr_tx_nome ASC"
                    );
                    while($subsetoresResult && ($rowSubsetor = mysqli_fetch_assoc($subsetoresResult))){
                        $subsetoresOpcoes[$rowSubsetor["sbgr_nb_id"]] = $rowSubsetor["sbgr_tx_nome"];
                    }
                }
                $hasSubsetor = count($subsetoresOpcoes);

                $infoPlacaFuncionario = "<div class='js-filtro-placa' style='display:none; margin-top:6px; font-size:12px; color:#2c3e50;'>"
                    ."<i class='fa fa-truck'></i> Placa: <strong class='js-filtro-placa-valor'></strong>"
                    ."</div>";

                $searchFields = [
					renderFiltroCheckboxGroup("Empresa*", "busca_empresa", $empresasOpcoes, (string)($_POST["busca_empresa"] ?? ""), 3),
					renderFiltroCheckboxGroup("{$rotulos["funcionario"]}*", "busca_motorista", $funcionariosOpcoes, $_POST["busca_motorista"] ?? "", 4, $infoPlacaFuncionario),
                    combo_bd("!Cargo", "busca_operacao", (!empty($_POST["busca_operacao"]) ? $_POST["busca_operacao"] : ""), 2, "operacao", "onchange='this.form.submit()'"),
                    combo_bd("!Setor", "busca_setor", (!empty($_POST["busca_setor"]) ? $_POST["busca_setor"] : ""), 2, "grupos_documentos", "onchange='this.form.submit()'"),
                ];
                if ($hasSubsetor > 0) {
                    /* Caixas de marcar no lugar do combo de escolha única, que
                       era o que obrigava a rodar um subsetor por vez. Mesmo
                       componente de Empresa e Funcionário logo acima, com
                       "Marcar todos"/"Desmarcar todos" e o contador no rótulo.
                       Não envia o formulário ao marcar, de propósito: marcar
                       três e recarregar três vezes seria trocar um incômodo
                       por outro. Marca os que quiser e clica em buscar. */
                    $searchFields[] = renderFiltroCheckboxGroup(
                        "Subsetor",
                        "busca_subsetor",
                        $subsetoresOpcoes,
                        $_POST["busca_subsetor"] ?? "",
                        2
                    );
                }

            }

			if($modoProprio){
				$inicioPeriodo = $_POST["busca_periodo"][0] ?? date("Y-m-d");
				$fimPeriodo = $_POST["busca_periodo"][1] ?? date("Y-m-d");
				$searchFields[] = texto(
					"Período",
					date("d/m/Y", strtotime($inicioPeriodo))." até ".date("d/m/Y", strtotime($fimPeriodo))
						."<br><small>".(espelhoMesCompletoPerfil()? "Mês competência (somente leitura)" : "Últimas 48 horas (somente leitura)")."</small>",
					4
				);
			}else{
				if(!empty($_POST["busca_competencia"]) && empty($_POST["periodo_manual"])){
					$competenciaIndex = trim((string)$_POST["busca_competencia"]);
					if(preg_match('/^\d{4}-\d{2}$/', $competenciaIndex) && $competenciaIndex <= date("Y-m")){
						$empresasIdsIndex = array_values(array_filter(
							array_map('intval', normalizarFiltroArray($_POST["busca_empresa"] ?? "")),
							function($v){ return $v > 0; }
						));
						$motoristasIndex = normalizarFiltroArray($_POST["busca_motorista"] ?? "");
						$periodoCompIndex = espelhoPeriodoCompetencia($empresasIdsIndex, $motoristasIndex, $competenciaIndex);
						if(!empty($periodoCompIndex)){
							$_POST["busca_periodo"] = [$periodoCompIndex["inicio"], $periodoCompIndex["fim"]];
						}
					}
				}
				$searchFields[] = campo_mes(
					"Competência",
					"busca_competencia",
					($_POST["busca_competencia"] ?? ""),
					2,
					"onchange=\"aplicarCompetenciaAuto(this.form);\""
				);
				$searchFields[] = campo(
					"Período", "busca_periodo",
					(!empty($_POST["busca_periodo"])? $_POST["busca_periodo"]: [date("Y-m-01"), date("Y-m-d")]),
					2,
					"MASCARA_PERIODO_MES_ATUAL"
				);
			}
		//}

		//BOTOES{
			$b = [
				botao("Buscar", "buscarEspelho()", "", "", "", "", "btn btn-success"),
			];
			
			// No modo somente leitura do próprio espelho as ações de alteração não aparecem.
			if(!$modoProprio){
				$b[] = botao("Cadastrar Abono", "redirParaAbono", "acaoPrevia", $_POST["acao"]??"", "btn btn-secondary");
				$b[] = botao("Solicitar Ajuste", "redirParaAjustePonto()", "acaoPrevia", $_POST["acao"]??"", "btn btn-secondary");
			}

			
			if(!empty($_POST["acao"]) && $_POST["acao"] == "buscarEspelho()"){
				$b[] = "<button class='btn default' type='button' onclick='imprimir(this)'>Imprimir</button>";
			}
		//}
		
		echo abre_form();
		echo campo_hidden("isAutoReload", "");
		echo campo_hidden("competencia_auto", "");
		echo campo_hidden("periodo_manual", "");
		echo linha_form($searchFields);
		echo fecha_form($b);
		echo "<script>
			function aplicarCompetenciaAuto(form){
				var auto = document.getElementById('competencia_auto');
				var manual = document.getElementById('periodo_manual');
				if(auto){ auto.value = '1'; }
				if(manual){ manual.value = ''; }
				if(!form){ return; }
				var mot = document.querySelector('input.js-filtro-hidden[data-filter-name=\"busca_motorista\"]');
				var emp = document.querySelector('input.js-filtro-hidden[data-filter-name=\"busca_empresa\"]');
				var podeBuscar = (!mot || mot.value.trim() !== '') && (!emp || emp.value.trim() !== '');
				if(podeBuscar){
					var h = document.getElementById('acao_competencia_auto');
					if(!h){
						h = document.createElement('input');
						h.type = 'hidden';
						h.id = 'acao_competencia_auto';
						h.name = 'acao';
						form.appendChild(h);
					}
					h.value = 'buscarEspelho()';
				}
				form.submit();
			}
			$(function(){
				$(document).on('apply.daterangepicker', 'input[name=\"busca_periodo\"]', function(){
					var comp = document.getElementById('busca_competencia');
					if(comp){ comp.value = ''; }
					var manual = document.getElementById('periodo_manual');
					if(manual){ manual.value = '1'; }
					var auto = document.getElementById('competencia_auto');
					if(auto){ auto.value = ''; }
				});
			});
		</script>";
		echo "<script>window.espelhoPlacasFuncionarios = ".json_encode((object)$funcionariosPlacas, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT).";</script>";
		echo <<<'JS'
		<script>(function(){
			var empresasPendentesAplicacao = false;
			var submetendoFiltroEmpresas = false;
			function normalizarFiltroTexto(txt){
				txt = (txt || '').toString().toLowerCase().trim();
				if(typeof txt.normalize === 'function'){
					txt = txt.normalize('NFD').replace(/[\u0300-\u036f]/g, '');
				}
				return txt;
			}

			function aplicarBuscaDropdown(target){
				if(!target){
					return;
				}
				var input = $('.js-filtro-search[data-target="' + target + '"]');
				if(!input.length){
					return;
				}
				var termo = normalizarFiltroTexto(input.val());
				var itens = $('input.js-filtro-checkbox[data-target="' + target + '"]').closest('label.js-filtro-item');
				itens.each(function(){
					var texto = normalizarFiltroTexto($(this).text());
					$(this).toggle(termo === '' || texto.indexOf(termo) !== -1);
				});
			}

			function fecharDropdowns(excecao, permitirAutoSubmit){
				var fechouEmpresa = false;
				$('.filtro-dropdown').each(function(){
					if(excecao && $(this).is(excecao)){
						return;
					}
					if($(this).hasClass('open') && $(this).find('input.js-filtro-hidden[data-filter-name="busca_empresa"]').length){
						fechouEmpresa = true;
					}
					$(this).removeClass('open');
					$(this).find('.filtro-dropdown-menu').hide();
					$(this).find('.js-filtro-toggle').attr('aria-expanded', 'false');
				});
				if(fechouEmpresa && permitirAutoSubmit !== false){
					submeterFiltroEmpresas();
				}
			}

			function alternarDropdown(botao){
				var wrapper = $(botao).closest('.filtro-dropdown');
				var menu = wrapper.find('.filtro-dropdown-menu').first();
				var isOpen = wrapper.hasClass('open');
				if(isOpen){
					wrapper.removeClass('open');
					menu.hide();
					$(botao).attr('aria-expanded', 'false');
					if(wrapper.find('input.js-filtro-hidden[data-filter-name="busca_empresa"]').length){
						submeterFiltroEmpresas();
					}
					return;
				}
				fecharDropdowns(wrapper);
				if(submetendoFiltroEmpresas){
					return;
				}
				wrapper.addClass('open');
				menu.show();
				$(botao).attr('aria-expanded', 'true');
				var campoBusca = wrapper.find('.js-filtro-search').first();
				if(campoBusca.length){
					campoBusca.focus();
					aplicarBuscaDropdown(campoBusca.data('target'));
				}
			}

			function atualizarTituloFiltro(nome){
				var wrapper = $('.filtro-dropdown').has('input.js-filtro-hidden[data-filter-name="' + nome + '"]');
				if(!wrapper.length){
					return;
				}
				var botao = wrapper.find('.js-filtro-toggle').first();
				var labelBase = botao.data('base-label') || nome;
				var selecionados = wrapper.find('input.js-filtro-checkbox[data-target="' + nome + '"]:checked');
				var qtd = selecionados.length;
				var texto = labelBase;
				if(qtd === 1){
					texto = selecionados.first().closest('label').text().trim();
				}else if(qtd > 1){
					texto = labelBase + ' (' + qtd + ')';
				}
				botao.find('.js-filtro-label').text(texto);
			}

			function atualizarHidden(nome){
				var checked = $('input.js-filtro-checkbox[data-target="' + nome + '"]:checked');
				var valores = [];
				checked.each(function(){
					valores.push($(this).val());
				});
				var hiddenInput = $('input.js-filtro-hidden[data-filter-name="' + nome + '"]');
				hiddenInput.val(valores.join(','));
				atualizarTituloFiltro(nome);
			}

			function submeterFiltroEmpresas(){
				if(!empresasPendentesAplicacao || submetendoFiltroEmpresas){
					return;
				}
				var form = document.contex_form;
				if(!form){
					return;
				}
				submetendoFiltroEmpresas = true;
				empresasPendentesAplicacao = false;
				if(form.isAutoReload){
					form.isAutoReload.value = '1';
				}
				$('input.js-filtro-checkbox[data-target="busca_motorista"]').prop('checked', false);
				atualizarHidden('busca_motorista');
				atualizarPlacaFuncionario();
				form.submit();
			}

			function atualizarPlacaFuncionario(){
				var container = $('.js-filtro-placa');
				if(!container.length){
					return;
				}
				var selecionados = $('input.js-filtro-checkbox[data-target="busca_motorista"]:checked');
				var placa = '';
				if(selecionados.length === 1){
					var id = String(selecionados.first().val());
					var mapa = window.espelhoPlacasFuncionarios || {};
					placa = mapa[id] || '';
				}
				var valor = container.find('.js-filtro-placa-valor');
				if(placa){
					valor.text(placa);
					container.show();
				}else{
					valor.text('');
					container.hide();
				}
			}

			function sincronizarFiltros(){
				$('input.js-filtro-hidden').each(function(){
					atualizarHidden($(this).data('filter-name'));
				});
			}

			$(document).on('change', 'input.js-filtro-checkbox', function(){
				var target = $(this).data('target');
				atualizarHidden(target);
				if(target === 'busca_motorista'){
					atualizarPlacaFuncionario();
				}else if(target === 'busca_empresa'){
					empresasPendentesAplicacao = true;
				}
			});

			$(document).on('click', '.js-filtro-toggle', function(e){
				e.preventDefault();
				e.stopPropagation();
				alternarDropdown(this);
			});

			$(document).on('click', '.js-filtro-todos', function(){
				var target = $(this).data('target');
				var action = $(this).data('action');
				var marcar = action === 'all';
				var checkboxes = $('input.js-filtro-checkbox[data-target="' + target + '"]');
				checkboxes.each(function(){
					var checked = $(this).prop('checked');
					if(checked !== marcar){
						$(this).click();
					}
				});
				atualizarHidden(target);
			});

			$(document).on('input keyup', '.js-filtro-search', function(){
				aplicarBuscaDropdown($(this).data('target'));
			});

			$(document).on('click', function(e){
				var alvo = $(e.target);
				if(alvo.closest('.js-filtro-toggle, .filtro-dropdown-menu').length){
					return;
				}
				var controleDeEnvio = alvo.closest('button, input[type="submit"], input[type="button"], a').length > 0;
				fecharDropdowns(null, !controleDeEnvio);
			});

			$(document).on('keydown', function(e){
				if(e.key === 'Escape'){
					fecharDropdowns();
				}
			});

			$(document).on('click', '.filtro-dropdown-menu', function(e){
				e.stopPropagation();
			});

			$('form[name="contex_form"]').on('submit', function(){
				var autoReload = this.isAutoReload && this.isAutoReload.value === '1';
				if(!autoReload && this.isAutoReload){
					this.isAutoReload.value = '';
				}
			});

			sincronizarFiltros();
			atualizarPlacaFuncionario();
		})();</script>
JS;
		// if(!in_array($_SESSION["user_tx_nivel"], ["Motorista", "Ajudante", "Funcionário"])){
		// 	echo botao("Cadastrar Abono", "redirParaAbono", "", "", "btn btn-secondary");
		// }
		// if(!empty($_POST["acao"]) && $_POST["acao"] == "buscarEspelho()"){
		// 	echo "<button class='btn default' type='button' onclick='imprimir()'>Imprimir</button>";
		// }


		$opt = "";
		//Buscar Espelho{
			if(!empty($_POST["acao"]) && $_POST["acao"] == "buscarEspelho()"){
				echo   
					"<div style='display:none' id='tituloRelatorio'>
						<h1>Espelho de {$rotulos["modulo"]}</h1>
						<img id='logo' style='width: 150px' src='".$_ENV["APP_PATH"].$_ENV["CONTEX_PATH"]."/imagens/logo_topo_cliente.png' alt='Logo Empresa Direita'>
					</div>"
				;

				// Converte as datas para objetos DateTime
				$motoristasSelecionados = normalizarFiltroArray($_POST["busca_motorista"] ?? "");
				if(empty($motoristasSelecionados) && !empty($_POST["busca_motorista"])){
					$motoristasSelecionados = [$_POST["busca_motorista"]];
				}
				if(empty($motoristasSelecionados)){
					throw new Exception("Selecione ao menos um {$rotulos["funcionario"]}.");
				}

				[$startDateBase, $endDateBase] = [new DateTime($_POST["busca_periodo"][0]), new DateTime($_POST["busca_periodo"][1]." 23:59:59")];
				$totalMotoristasSelecionados = count($motoristasSelecionados);

				foreach($motoristasSelecionados as $indiceMotorista => $idMotorista){
					$startDate = clone $startDateBase;
					$endDate = clone $endDateBase;
					$rows = [];
					$_POST["busca_motorista"] = $idMotorista;
					
					$motorista = mysqli_fetch_assoc(query(
						"SELECT * FROM entidade
						 LEFT JOIN empresa ON entidade.enti_nb_empresa = empresa.empr_nb_id
						 LEFT JOIN cidade  ON empresa.empr_nb_cidade = cidade.cida_nb_id
						 LEFT JOIN parametro ON enti_nb_parametro = para_nb_id
						 WHERE enti_tx_status = 'ativo'
							 AND enti_nb_id = '".intval($idMotorista)."'
						 LIMIT 1;"
					));

				// 🔧 Gera rótulos dinâmicos baseado na ocupação DESTE motorista
				$rotulosMotorista = getRotulosPorMotorista($motorista);

				// No modo somente leitura o saldo é sempre do período efetivo
				// (mês civil ou período personalizado da empresa), mesmo quando
				// a janela visível é limitada às últimas 48 horas.
				$periodoSaldoInicio = clone $startDate;
				$periodoSaldoFim = clone $endDate;
				$calculoSaldoProprio = null;
				if($modoProprio){
					$periodoSaldoProprio = espelhoPeriodoSaldoProprio($motorista);
					$periodoSaldoInicio = new DateTime($periodoSaldoProprio["inicio"]." 00:00:00");
					$periodoSaldoFim = new DateTime($periodoSaldoProprio["fim"]." 23:59:59");
					$mesmoPeriodoSaldo = ($periodoSaldoProprio["inicio"] === $startDate->format("Y-m-d")
						&& $periodoSaldoProprio["fim"] === $endDate->format("Y-m-d"));
					if(!$mesmoPeriodoSaldo){
						$calculoSaldoProprio = espelhoCalcularLinhasMotorista($motorista, $rotulosMotorista, $periodoSaldoInicio, $periodoSaldoFim, $modoProprio);
					}
				}

				$calculoExibicao = espelhoCalcularLinhasMotorista($motorista, $rotulosMotorista, $startDate, $endDate, $modoProprio);
				$rows = $calculoExibicao["rows"];
				$totalResumo = $calculoExibicao["totalResumo"];
				$configFalta = $calculoExibicao["configFalta"];
				$descFaltasNaoJustificadas = $calculoExibicao["descFaltasNaoJustificadas"];
				$qtdDiasNaoJustificados = $calculoExibicao["qtdDiasNaoJustificados"];
				$usarPeriodoPersonalizado = $calculoExibicao["usarPeriodoPersonalizado"];
				$pontosArmazenadosCustom = $calculoExibicao["pontosArmazenadosCustom"];

				$totalResumoSaldo = $totalResumo;
				$descFaltasSaldo = $descFaltasNaoJustificadas;
				$qtdDiasSaldo = $qtdDiasNaoJustificados;
				$configFaltaSaldo = $configFalta;
				$usarPeriodoPersonalizadoSaldo = $usarPeriodoPersonalizado;
				$pontosArmazenadosSaldo = $pontosArmazenadosCustom;
				if(!empty($calculoSaldoProprio)){
					$totalResumoSaldo = $calculoSaldoProprio["totalResumo"];
					$descFaltasSaldo = $calculoSaldoProprio["descFaltasNaoJustificadas"];
					$qtdDiasSaldo = $calculoSaldoProprio["qtdDiasNaoJustificados"];
					$configFaltaSaldo = $calculoSaldoProprio["configFalta"];
					$usarPeriodoPersonalizadoSaldo = $calculoSaldoProprio["usarPeriodoPersonalizado"];
					$pontosArmazenadosSaldo = $calculoSaldoProprio["pontosArmazenadosCustom"];
				}


				$mensagemParametro = montarMensagemParametro($motorista);


				$ultimoEndosso = mysqli_fetch_assoc(query(
					"SELECT endo_tx_filename FROM endosso"
						." WHERE endo_tx_status = 'ativo'"
							." AND endo_nb_entidade = '".$motorista["enti_nb_id"]."'"
							." AND endo_tx_ate < '".$periodoSaldoInicio->format("Y-m-d")."'"
							." AND (endo_tx_tipo IS NULL OR endo_tx_tipo = 'final')"
							." AND (endo_nb_consolidadoEm IS NULL OR endo_nb_consolidadoEm = 0)"
						." ORDER BY endo_tx_ate DESC"
						." LIMIT 1;"
				));
				
				
				$saldoAnterior = "00:00";
				if(!empty($ultimoEndosso) && file_exists("{$_SERVER["DOCUMENT_ROOT"]}{$_ENV["APP_PATH"]}{$_ENV["CONTEX_PATH"]}/arquivos/endosso/{$ultimoEndosso["endo_tx_filename"]}.csv")){
					$ultimoEndosso = lerEndossoCSV($ultimoEndosso["endo_tx_filename"]);
					$saldoAnterior = $ultimoEndosso["totalResumo"]["saldoFinal"]?? "--:--";
				}elseif(!empty($motorista["enti_tx_banco"])){
					$saldoAnterior = $motorista["enti_tx_banco"];
					$saldoAnterior = ($saldoAnterior == "00:00" && strlen($saldoAnterior) > 5)? substr($saldoAnterior, 1): $saldoAnterior;
				}

				$diffSaldoSaldo = $totalResumoSaldo["diffSaldo"] ?? "00:00";
				$saldoBruto = operarHorarios([$saldoAnterior, $diffSaldoSaldo], "+");

				$avisoPreviaEspelho = (!empty($usarPeriodoPersonalizadoSaldo) && !empty($pontosArmazenadosSaldo["tem_previa"]))
					? "<div class='alert alert-warning' style='margin:8px 0; padding:6px 10px;'>Este período possui endosso(s) parcial(is) em prévia. Pagamentos e descontos efetivos só serão aplicados no fechamento final do período.</div>"
					: "";
				$saldosMotorista = $avisoPreviaEspelho."SALDOS: <br>
					<div class='table-responsive' style='display: flex; justify-content: space-between; align-items: center;'>
						<table class='table w-auto text-xsmall bold table-bordered table-striped table-condensed flip-content table-hover compact' id='saldo'>
							<thead>
								<tr>
									<th>Anterior:</th>
									<th>Período:</th>
									<th>Bruto:</th>
								</tr>
							</thead>
							<tbody>
								<tr>
									<td>".($saldoAnterior?? "--:--")."</td>
									<td>".($diffSaldoSaldo !== ""? $diffSaldoSaldo: "--:--")."</td>
									<td>".($saldoBruto?? "--:--")."</td>
								</tr>
							</tbody>
						</table>
						<div style='font-weight: 600;'>
							".(($descFaltasSaldo != "00:00")
								? (!$configFaltaSaldo["ativa"]
									? "Faltas não justificadas: {$descFaltasSaldo} horas por {$qtdDiasSaldo} faltas — consideradas no saldo diário do período; serão perdoadas (regra geral desligada) no endosso."
									: "Faltas não justificadas: {$descFaltasSaldo} horas por {$qtdDiasSaldo} faltas — consideradas no saldo diário do período; o desconto efetivo será aplicado no endosso (horas 50% a receber e saldo de horas).")
								: "")."
						</div>
					</div>"
				;
						
				$periodoPesquisa = "De ".date("d/m/Y", strtotime($_POST["busca_periodo"][0]))." até ".date("d/m/Y", strtotime($_POST["busca_periodo"][1]));
				if(!empty($calculoSaldoProprio)){
					$periodoPesquisa .= "<br><small>Saldos do período de ".$periodoSaldoInicio->format("d/m/Y")." até ".$periodoSaldoFim->format("d/m/Y")."</small>";
				}
			
				$cabecalho = [
					"", "DATA", "<div style='margin:11px'>DIA</div>", "INÍCIO JORNADA", "INÍCIO REFEIÇÃO", "FIM REFEIÇÃO", "FIM JORNADA",
					"REFEIÇÃO"/*, ESPERA*/, "DESCANSO"/*, "REPOUSO"*/, "JORNADA", 
					"JORNADA PREVISTA", "JORNADA EFETIVA"/*, "MDC"*/, "INTERSTÍCIO", "H.E. {$motorista["enti_tx_percHESemanal"]}%", "H.E. {$motorista["enti_tx_percHEEx"]}%",
					"ADICIONAL NOT."/*, "ESPERA INDENIZADA"*/, "SALDO DIÁRIO(**)"
				];

				// Se o motorista for terceirizado, exibe apenas as colunas solicitadas.
				if(!empty(
					$rotulosMotorista["ehTerceirizado"]
				) && $rotulosMotorista["ehTerceirizado"]) {
					$cabecalho = [
						"", "DATA", "<div style='margin:11px'>DIA</div>", "INÍCIO JORNADA", "FIM JORNADA", "JORNADA PREVISTA", "JORNADA EFETIVA", "SALDO DIÁRIO(**)"
					];
				}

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

				unset(
					$totalResumo["saldoAnterior"],
					$totalResumo["saldoBruto"],
					$totalResumo["he50APagar"],
					$totalResumo["he100APagar"],
					$totalResumo["saldoFinal"],
					$totalResumo["horas_descontadas"],
					$totalResumo["desconto_manual"],
					$totalResumo["desconto_faltas_nao_justificadas"]
				);
				$rowTotal = array_values(array_merge(["", "", "", "", "", "", "<b>TOTAL</b>"], $totalResumo));
				foreach($rowTotal as &$valTotal){
					if(is_string($valTotal) && trim($valTotal) === "00:00"){
						$valTotal = "";
					}
				}
				$rows[] = $rowTotal;

				echo abre_form(
					"<table class='table w-auto text-xsmall bold table-bordered table-striped table-condensed flip-content table-hover compact espelho-cabecalho-info'>
						<thead>
							<tr>
								<th>Empresa</th>
								<th>{$rotulosMotorista["funcionario"]}</th>
								<th>Parâmetro</th>
							</tr>
						<tbody>
							<tr>
								<td>{$motorista["empr_tx_nome"]}</td>
								<td>[{$motorista["enti_tx_matricula"]}] {$motorista["enti_tx_nome"]}</td>
								<td>{$mensagemParametro}</td>
						</tbody>
					</table>
					{$periodoPesquisa}<br>
					{$saldosMotorista}"
				);
				foreach($rows as &$r){
					foreach($r as $k => &$v){
						if(is_string($v) && trim($v) === "00:00"){
							$v = "";
						}
					}
				}
				unset($r, $v);

				echo montarTabelaPonto($cabecalho, $rows);
				echo fecha_form();

				unset($_POST["errorFields"]);

				
				if(!$modoProprio){
					$params = array_merge($_POST, [
						"acao" => "index",
						"acaoPrevia" => $_POST["acao"],
						"idMotorista" => "",
						"data" => "",
						"HTTP_REFERER" => (!empty($_POST["HTTP_REFERER"])? $_POST["HTTP_REFERER"]: $_SERVER["REQUEST_URI"])
					]);

					
					if(in_array($_SESSION["user_tx_nivel"],["Administrador", "Super Administrador"]) || temPermissaoMenu('/espelho_ponto.php')){
						$paginaDestino = "ajuste_ponto.php";
					}else{
						$paginaDestino = "ajuste_pontofuncionario.php";
					}
					echo criarHiddenForm(
						"form_ajuste_ponto",
						array_keys($params),
						array_values($params),
						$paginaDestino
					);
					unset($params);
				}
					if($indiceMotorista < ($totalMotoristasSelecionados - 1)){
						echo "<div style='page-break-after:always;'></div>";
					}
				}
			}
		//}
		
		echo carregarJS($opt);
		rodape();
	}

	function carregarJS($opt): string{
		$rotulos = getRotulosEspelho();

		
		$select2URL = 
			"{$_ENV["URL_BASE"]}{$_ENV["APP_PATH"]}/contex20/select2.php"
			."?path={$_ENV["APP_PATH"]}{$_ENV["CONTEX_PATH"]}"
			."&tabela=entidade"
			."&colunas=enti_tx_matricula"
			."&limite=15"
		;

		$empresaLogoId = $_POST["busca_empresa"] ?? "";
		$empresaLogoLista = normalizarFiltroArray($empresaLogoId);
		if(!empty($empresaLogoLista)){
			$empresaLogoId = intval($empresaLogoLista[0]);
		}

		$logoEmpresa = mysqli_fetch_assoc(query(
            "SELECT empr_tx_logo FROM empresa
                WHERE empr_tx_status = 'ativo'
					AND empr_nb_id = '".intval($empresaLogoId)."'
				LIMIT 1;"
			))["empr_tx_logo"] ?? "";
		$logoEmpresa = addslashes($logoEmpresa);
		$logoEmpresa = str_replace('`', '\`', $logoEmpresa);

		return <<<JS
		<script>
				function obterFiltroCheckbox(nome){
					var valor = \$('input.js-filtro-hidden[data-filter-name="' + nome + '"]').val() || '';
					if(!valor){
						return [];
					}
					return valor.split(',').map(function(item){
						return item.trim();
					}).filter(function(item){
						return item !== '';
					});
				}

				function montarCondicaoLista(coluna, valores, numerico){
					if(!valores || !valores.length){
						return '';
					}
					if(numerico){
						valores = valores.map(function(v){
							return parseInt(v, 10);
						}).filter(function(v){
							return !isNaN(v) && v > 0;
						});
						if(!valores.length){
							return '';
						}
						return ' AND ' + coluna + ' IN (' + valores.join(',') + ')';
					}
					valores = valores.map(function(v){
						return '"' + String(v).replace(/"/g, '\\"') + '"';
					});
					return ' AND ' + coluna + ' IN (' + valores.join(',') + ')';
				}

				function selecionaMotorista(){
					var condicoes = '&condicoes=' + encodeURI('enti_tx_ocupacao IN ("Motorista", "Ajudante", "Funcionário", "Terceirizado", "Tercerizado")');
					var empresas = obterFiltroCheckbox('busca_empresa');
					var ocupacoes = obterFiltroCheckbox('busca_ocupacao');
					condicoes += encodeURI(montarCondicaoLista('enti_nb_empresa', empresas, true));
					condicoes += encodeURI(montarCondicaoLista('enti_tx_ocupacao', ocupacoes, false));

					if(\$('.busca_motorista').data('select2')){
						\$('.busca_motorista').select2('destroy');
					}
					\$.fn.select2.defaults.set('theme', 'bootstrap');
					\$('.busca_motorista').select2({
						language: {
							noResults: function(){
								return 'Nenhum {$rotulos["funcionario"]} encontrado para a combinação do filtro';
							}
						},
						placeholder: 'Selecione um item',
						allowClear: true,
						ajax: {
							url: '{$select2URL}'+condicoes,
							dataType: 'json',
							delay: 250,
							processResults: function(data){
								return {
									results: data
								};
							},
							cache: true
						}
					});
				}

				\$(function(){
					selecionaMotorista();
				});

				function imprimir(){
					// Procurar tabelas de espelho e extrair o bloco .portlet correspondente
					var tabelas = document.querySelectorAll('.espelho-cabecalho-info');
					if(!tabelas || tabelas.length === 0){
						alert('Nenhum espelho encontrado para impressão.');
						return;
					}

					var blocos = [];
					for(var i=0;i<tabelas.length;i++){
						var t = tabelas[i];
						var portlet = t.closest('.portlet');
						if(portlet){
							var clone = portlet.cloneNode(true);
							// remover botões de impressão se existirem
							var btns = clone.querySelectorAll('[data-acao-imprimir]');
							for(var j=0;j<btns.length;j++){ if(btns[j] && btns[j].parentNode) btns[j].parentNode.removeChild(btns[j]); }
							blocos.push(clone.outerHTML);
						}
					}

					if(blocos.length === 0){ alert('Nenhum espelho válido encontrado para impressão.'); return; }

					var dataAtual = new Date().toLocaleString();
					var cabecalhoHTML = '<header class="print-header">'
						+ '<img src="./imagens/logo_topo_cliente.png" alt="Logo Esquerda">'
						+ '<h1>Registros</h1>'
						+ '</header>';
					var rodapeHTML = "<footer class='print-footer'><div><strong>TECHPS®</strong></div><div><em>Gerado em: " + dataAtual + "</em></div></footer>";
					var paginasHTML = blocos.map(function(bloco){
						return '<section class="print-page">'
							+ cabecalhoHTML
							+ '<main class="conteudo-impressao">' + bloco + '</main>'
							+ rodapeHTML
							+ '</section>';
					}).join('');

					var estilosAtuais = '';
					var nosEstilo = document.querySelectorAll('link[rel="stylesheet"], style');
					for(var k=0; k<nosEstilo.length; k++){
						estilosAtuais += nosEstilo[k].outerHTML;
					}
					var ajusteCorImpressao = '<style>@media print{*{-webkit-print-color-adjust: exact !important; print-color-adjust: exact !important; color-adjust: exact !important;}}</style>';

					var janela = window.open('','_blank');
					if(!janela){ alert('Popup bloqueado. Permita popups para este site e tente novamente.'); return; }
					janela.document.write('<html><head><title>Impressão - Registros</title><meta charset="utf-8">' + estilosAtuais + '<link rel="stylesheet" href="./css/impressao_espelho.css">' + ajusteCorImpressao + '</head><body>' + paginasHTML + '<script>window.onload=function(){window.print();}; window.addEventListener("afterprint", function(){ window.close(); });<\/script></body></html>');
					janela.document.close();
				}

				// Adiciona botão de imprimir individual em cada portlet que contenha um espelho
				(function(){
					try{
						var tabelas = document.querySelectorAll('.espelho-cabecalho-info');
						for(var i=0;i<tabelas.length;i++){
							var portlet = tabelas[i].closest('.portlet');
							if(!portlet) continue;
							// Não duplicar botão
							if(portlet.querySelector('[data-acao-imprimir]')) continue;
							var btn = document.createElement('button');
							btn.type = 'button';
							btn.className = 'btn btn-sm btn-primary imprimir-individual';
							btn.setAttribute('data-acao-imprimir','individual');
							btn.title = 'Imprimir este espelho';
							btn.innerHTML = '<i class="glyphicon glyphicon-print"></i> Imprimir';
							btn.style.marginLeft = '8px';
							btn.style.marginTop = '4px';
							btn.style.display = 'inline-flex';
							btn.style.alignItems = 'center';
							btn.style.gap = '6px';
							btn.onclick = function(e){ e.stopPropagation(); imprimirIndividual(this); };
							// Tenta inserir na área de título, se existir
							var title = portlet.querySelector('.portlet-title');
							if(title){
								var tools = title.querySelector('.tools');
								if(tools){ tools.appendChild(btn); }
								else { title.appendChild(btn); }
							}else{
								portlet.insertBefore(btn, portlet.firstChild);
							}
						}
					}catch(e){ console && console.error && console.error(e); }
				})();

				function imprimirIndividual(btn){
					if(!btn) return;
					var portlet = btn.closest('.portlet');
					if(!portlet) return;
					var clone = portlet.cloneNode(true);
					// remover botões de impressão se existirem
					var btns = clone.querySelectorAll('[data-acao-imprimir]');
					for(var j=0;j<btns.length;j++){ if(btns[j] && btns[j].parentNode) btns[j].parentNode.removeChild(btns[j]); }
					var bloco = clone.outerHTML;
					var dataAtual = new Date().toLocaleString();
					var cabecalhoHTML = '<header class="print-header">'
						+ '<img src="./imagens/logo_topo_cliente.png" alt="Logo Esquerda">'
						+ '<h1>Registros</h1>'
						+ '</header>';
					var rodapeHTML = "<footer class='print-footer'><div><strong>TECHPS®</strong></div><div><em>Gerado em: " + dataAtual + "</em></div></footer>";
					var estilosAtuais = '';
					var nosEstilo = document.querySelectorAll('link[rel="stylesheet"], style');
					for(var k=0; k<nosEstilo.length; k++){
						estilosAtuais += nosEstilo[k].outerHTML;
					}
					var ajusteCorImpressao = '<style>@media print{*{-webkit-print-color-adjust: exact !important; print-color-adjust: exact !important; color-adjust: exact !important;}}</style>';
					var pagina = '<section class="print-page">' + cabecalhoHTML + '<main class="conteudo-impressao">' + bloco + '</main>' + rodapeHTML + '</section>';
					var janela = window.open('','_blank');
					if(!janela){ alert('Popup bloqueado. Permita popups para este site e tente novamente.'); return; }
					janela.document.write('<html><head><title>Impressão - Registros</title><meta charset="utf-8">' + estilosAtuais + '<link rel="stylesheet" href="./css/impressao_espelho.css">' + ajusteCorImpressao + '</head><body>' + pagina + '<script>window.onload=function(){window.print();}; window.addEventListener("afterprint", function(){ window.close(); });<\/script></body></html>');
					janela.document.close();
				}
			</script>
		JS;
	}
