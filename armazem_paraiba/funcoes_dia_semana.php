<?php
/**
 * Descanso semanal e percentual de hora extra do dia.
 *
 * ── O problema que isto resolve
 *
 * A decisão entre a faixa comum (he50) e a extraordinária (he100) saía de uma
 * regra única, em diaDetalhePonto(): dia sem jornada prevista pagava tudo na
 * extraordinária. Por isso um sábado de folga trabalhado pagava 100%, sem ter
 * como dizer que naquele parâmetro ele vale 50% — o que várias convenções
 * coletivas exigem.
 *
 * ── Onde a marca de DSR mora
 *
 * Na própria linha de escala_dia, junto do início, do fim e do intervalo
 * daquele dia do ciclo. É o quadrado "Dia N" que a pessoa já enxerga ao montar
 * a escala, e por ser o dia do ciclo funciona com periodicidade 5 ou 12, onde
 * dia do ciclo não tem relação nenhuma com dia da semana — com periodicidade
 * diferente de 7 a tela nem mostra o "(Seg)".
 *
 * ── Só no regime de escala
 *
 * O regime de horas por dia não tem DSR: o cadastro dele é "Dias Úteis" e
 * "Sábado", e não há quadrado de dia onde marcar. Houve uma versão com uma
 * tabela parametro_dia_semana para atender esse regime; ela saiu por não ser
 * necessária. A tabela pode ter sido criada em alguma base — ninguém a lê mais.
 *
 * ── Por que só dois percentuais
 *
 * O sistema tem exatamente duas faixas de hora extra no espelho, no endosso e
 * nas exportações, e os campos para_tx_percHESemanal e para_tx_percHEEx são os
 * rótulos delas. Um terceiro percentual não teria onde ser pago, então a tela
 * oferece as duas que existem em vez de um campo livre que a folha não entrega.
 *
 * Compartilhado entre o cadastro de parâmetro (que grava e desenha) e o
 * funcoes_ponto.php (que calcula), para a regra não existir em duas versões.
 */

if (!function_exists("diaSemanaDiaDoCiclo")) {
	/**
	 * Em que dia do ciclo da escala a data cai, de 1 até a periodicidade.
	 *
	 * A fórmula estava escrita duas vezes dentro do funcoes_ponto.php, nos dois
	 * lugares que resolvem o dia da escala. Veio para cá porque o DSR também
	 * precisa dela, e três cópias de uma conta de calendário é pedir para elas
	 * divergirem.
	 *
	 * @return int|null null quando o parâmetro não tem escala carregada
	 */
	function diaSemanaDiaDoCiclo(array $motorista, string $data): ?int {
		$periodicidade = intval($motorista["esca_nb_periodicidade"] ?? 0);
		$dataInicio = trim(strval($motorista["esca_tx_dataInicio"] ?? ""));

		if ($periodicidade <= 0 || $dataInicio === "") {
			return null;
		}

		$diferenca = (new DateTime($dataInicio))->diff(new DateTime($data));
		$diferenca = $diferenca->days * ($diferenca->invert ? -1 : 1);

		return intval(round(
			$periodicidade * (($diferenca) / ($periodicidade) - floor($diferenca / $periodicidade)) + 1
		));
	}
}

if (!function_exists("diaSemanaColunasEscalaExistem")) {
	/**
	 * Se as colunas de DSR já existem em escala_dia.
	 *
	 * Enquanto não existirem vale a regra antiga, em vez de erro: a base de um
	 * cliente só ganha as colunas na primeira abertura do cadastro de
	 * parâmetro, e o cálculo pode rodar antes disso.
	 */
	function diaSemanaColunasEscalaExistem(bool $recarregar = false): bool {
		static $existe = null;
		if ($recarregar) {
			$existe = null;
		}
		if ($existe === null) {
			$r = query("SHOW COLUMNS FROM escala_dia LIKE 'esca_tx_ehDsr'");
			$existe = ($r && mysqli_num_rows($r) > 0);
		}
		return $existe;
	}
}

if (!function_exists("diaSemanaGarantirColunasEscala")) {
	/**
	 * Acrescenta as duas colunas de DSR em escala_dia.
	 *
	 * Confere coluna por coluna com SHOW COLUMNS em vez de usar
	 * "ADD COLUMN IF NOT EXISTS": esse IF NOT EXISTS é do MariaDB, e os
	 * servidores de homologação e de produção são MySQL, onde ele é erro de
	 * sintaxe — a página inteira voltaria 500.
	 */
	function diaSemanaGarantirColunasEscala(): void {
		$colunas = [
			"esca_tx_ehDsr"          => "ENUM('sim','nao') NOT NULL DEFAULT 'nao'",
			"esca_nb_percTrabalhado" => "TINYINT UNSIGNED NULL DEFAULT NULL",
			/* Jornada prevista própria do dia (HH:MM). Preenchida, vale no
			   lugar de (fim − início − intervalo) e permite jornada sem
			   horário fixo (ex.: motorista com jornada variável). NULL
			   mantém o cálculo antigo pela grade de horários. */
			"esca_tx_jornadaPrevista" => "VARCHAR(5) NULL DEFAULT NULL",
		];

		foreach ($colunas as $coluna => $tipo) {
			/* Nome e tipo são literais daqui, não vem nada da tela. */
			$r = query("SHOW COLUMNS FROM escala_dia LIKE '{$coluna}'");
			if ($r && mysqli_num_rows($r) > 0) {
				continue;
			}
			query("ALTER TABLE escala_dia ADD COLUMN {$coluna} {$tipo}");
		}

		diaSemanaColunasEscalaExistem(true);
	}
}

if (!function_exists("carregarEscalaParametro")) {
	/**
	 * A escala de um parâmetro: data de início, periodicidade e os dias.
	 *
	 * Existe porque só o funcoes_ponto.php carrega a escala junto do
	 * funcionário. O espelho monta o $motorista com um SELECT sem join na
	 * escala, e o endosso, o cadastro_endosso, a não conformidade e os painéis
	 * fazem igual — sem isto o DSR da escala não apareceria em nenhuma dessas
	 * telas, só no cálculo.
	 *
	 * Fica em cache por parâmetro: o espelho pergunta uma vez por dia do mês.
	 */
	function carregarEscalaParametro($idParametro, bool $recarregar = false): array {
		static $cache = [];

		$idParametro = intval($idParametro);
		if ($idParametro <= 0) {
			return [];
		}
		if ($recarregar) {
			unset($cache[$idParametro]);
		}
		if (array_key_exists($idParametro, $cache)) {
			return $cache[$idParametro];
		}

		$cache[$idParametro] = [];

		$escala = mysqli_fetch_assoc(query(
			"SELECT esca_nb_id, esca_tx_dataInicio, esca_nb_periodicidade
				FROM escala WHERE esca_nb_parametro = {$idParametro} LIMIT 1;"
		));
		if (empty($escala)) {
			return $cache[$idParametro];
		}

		$dias = mysqli_fetch_all(query(
			"SELECT * FROM escala_dia
				WHERE esca_nb_escala = " . intval($escala["esca_nb_id"]) . "
				ORDER BY esca_nb_numeroDia ASC;"
		), MYSQLI_ASSOC);

		$cache[$idParametro] = [
			"esca_tx_dataInicio"    => $escala["esca_tx_dataInicio"],
			"esca_nb_periodicidade" => $escala["esca_nb_periodicidade"],
			"diasEscala"            => $dias ?: [],
		];

		return $cache[$idParametro];
	}
}

if (!function_exists("diaSemanaEscalaDoDia")) {
	/**
	 * DSR e percentual da linha de escala_dia em que a data cai.
	 *
	 * @return array{ehDsr: bool, perc: int|null}|null null quando não há escala
	 *         carregada, a data não resolve num dia do ciclo, ou as colunas
	 *         ainda não existem naquela base
	 */
	function diaSemanaEscalaDoDia(array $motorista, string $data): ?array {
		/* Quem já tem a escala em mãos usa a dele, sem consulta: é o caso do
		   cálculo, que a carrega junto do funcionário. Quem não tem — o
		   espelho e as outras telas — cai no carregarEscalaParametro(), que
		   tem cache. */
		$temEscala = (!empty($motorista["diasEscala"]) && is_array($motorista["diasEscala"]))
			&& trim(strval($motorista["esca_tx_dataInicio"] ?? "")) !== "";

		if (!$temEscala) {
			$daBase = carregarEscalaParametro($motorista["enti_nb_parametro"] ?? 0);
			if (empty($daBase["diasEscala"])) {
				return null;
			}
			$motorista = array_merge($motorista, $daBase);
		}

		$diaDoCiclo = diaSemanaDiaDoCiclo($motorista, $data);
		if ($diaDoCiclo === null) {
			return null;
		}

		foreach ($motorista["diasEscala"] as $d) {
			if (!is_array($d) || intval($d["esca_nb_numeroDia"] ?? 0) !== $diaDoCiclo) {
				continue;
			}

			/* Chave ausente é base sem a migração: cai no padrão de antes. */
			$perc = $d["esca_nb_percTrabalhado"] ?? null;

			return [
				"ehDsr" => (strval($d["esca_tx_ehDsr"] ?? "nao") === "sim"),
				"perc"  => (trim(strval($perc)) !== "") ? intval($perc) : null,
			];
		}

		return null;
	}
}

if (!function_exists("parametroDiaSemana")) {
	/**
	 * DSR e percentual do dia, para o funcionário.
	 *
	 * Só o regime de escala tem DSR; qualquer outro devolve vazio, que é a
	 * regra de antes desta funcionalidade. O chamador não precisa saber de
	 * regime: por isso a decisão acontece aqui, e não no cálculo nem no espelho.
	 *
	 * @return array{diaSemana: int, ehDsr: bool, perc: int|null}
	 */
	function parametroDiaSemana(array $motorista, string $data): array {
		$diaSemana = intval(date("w", strtotime($data)));
		$vazio = ["diaSemana" => $diaSemana, "ehDsr" => false, "perc" => null];

		if (strval($motorista["para_tx_tipo"] ?? "") !== "escala") {
			return $vazio;
		}

		$cfgEscala = diaSemanaEscalaDoDia($motorista, $data);
		if ($cfgEscala === null) {
			return $vazio;
		}

		return [
			"diaSemana" => $diaSemana,
			"ehDsr"     => $cfgEscala["ehDsr"],
			"perc"      => $cfgEscala["perc"],
		];
	}
}

if (!function_exists("diaSemanaFaixaComum")) {
	/**
	 * Diz se o percentual configurado para o dia é a faixa comum (he50) em vez
	 * da extraordinária (he100).
	 *
	 * A comparação é com o percentual do próprio parâmetro, não com o número
	 * 100: há empresa com extraordinária em 110%.
	 */
	function diaSemanaFaixaComum(array $motorista, ?int $perc): bool {
		if ($perc === null) {
			return false;
		}
		$percExtraordinaria = trim(strval($motorista["para_tx_percHEEx"] ?? "")) !== ""
			? intval($motorista["para_tx_percHEEx"])
			: 100;

		return $perc < $percExtraordinaria;
	}
}

if (!function_exists("diaSemanaOpcoesPercentual")) {
	/**
	 * As opções do seletor de percentual.
	 *
	 * São as duas faixas que o sistema realmente paga, lidas do próprio
	 * parâmetro: o espelho, o endosso e as exportações têm he50 e he100 e nada
	 * mais, e para_tx_percHESemanal / para_tx_percHEEx são os rótulos delas. Um
	 * campo livre aceitaria 70% e a folha não teria onde pagar.
	 */
	function diaSemanaOpcoesPercentual(?array $a_mod, ?int $percAtual): string {
		$a_mod = is_array($a_mod) ? $a_mod : [];

		$percSemanal = trim(strval($a_mod["para_tx_percHESemanal"] ?? "")) !== "" ? intval($a_mod["para_tx_percHESemanal"]) : 50;
		$percExtra   = trim(strval($a_mod["para_tx_percHEEx"] ?? "")) !== "" ? intval($a_mod["para_tx_percHEEx"]) : 100;

		/* Rótulo curto: os quadrados ficam lado a lado num flex que quebra
		   linha, e "100% — H.E. extraordinária" esticaria cada quadrado a ponto
		   de caber bem menos dias por linha. O que cada faixa significa está
		   nos campos de H.E. do próprio parâmetro, na mesma tela. */
		$opcoes = "<option value=''>padrão</option>";

		foreach ([$percSemanal, $percExtra] as $valor) {
			$opcoes .= "<option value='" . intval($valor) . "'"
				. ($percAtual !== null && $percAtual === intval($valor) ? " selected" : "")
				. ">" . intval($valor) . "%</option>";
		}

		return $opcoes;
	}
}

if (!function_exists("camposDsrEscalaDia")) {
	/**
	 * Os dois controles de DSR que entram em cada quadrado de dia da escala.
	 *
	 * Sai com __N__ no lugar do número do dia: os quadrados são montados em
	 * JavaScript, porque a quantidade deles muda quando a periodicidade muda, e
	 * o JS troca o __N__ pelo número da linha. A marcação do dia fica aqui, e
	 * não numa tabela à parte, porque o quadrado é onde a escala é montada.
	 *
	 * O percentual acompanha o checkbox porque sozinha a marca não decide nada:
	 * é o percentual que escolhe entre a faixa comum e a extraordinária.
	 */
	function camposDsrEscalaDia(?array $a_mod = null): string {
		$opcoes = diaSemanaOpcoesPercentual($a_mod, null);

		/* As duas colunas são col-sm-1, como as de hora: o cadastro tem a regra
		   ".linhaDiaEscala > .col-sm-1 { padding: 0 }", e um col-sm-2 ficaria
		   fora dela, com os 15px do Bootstrap de cada lado — era isso que
		   deixava o quadrado desalinhado dos campos ao lado. O padding-left
		   inline vence a regra e dá o respiro entre as colunas.
		   A caixa mora numa linha de 30px, a altura do .input-sm dos campos de
		   hora, e é o que a põe na mesma pauta deles em vez de subir. O label
		   inteiro é o alvo de clique, não os 17px do quadradinho. */
		return "<div class='col-sm-1 margin-bottom-5 campo-fit-content' style='padding-left:10px; text-align:center;'>"
				. "<label style='display:block; margin-bottom:5px;'>DSR</label>"
				. "<label for='dsrDia___N__' style='display:block; height:30px; line-height:30px; margin:0; cursor:pointer; font-weight:normal;'>"
					. "<input type='checkbox' id='dsrDia___N__' name='dsrDia___N__' value='1'"
					. " style='width:17px; height:17px; margin:0; vertical-align:middle; cursor:pointer;'>"
				. "</label>"
			. "</div>"
			. "<div class='col-sm-1 margin-bottom-5 campo-fit-content' style='padding-left:10px;'>"
				. "<label style='display:block; margin-bottom:5px; white-space:nowrap;'>% se trab.</label>"
				. "<select name='percDia___N__' id='percDia___N__' class='form-control input-sm'"
				. " title='Percentual pago se a pessoa trabalhar neste dia'"
				. " style='min-width:76px; text-align:center;'>"
				. $opcoes
				. "</select>"
			. "</div>";
	}
}

if (!function_exists("diaSemanaNormalizarHora")) {
	/**
	 * Normaliza um horário para "HH:MM".
	 *
	 * Aceita H:MM, HH:MM e HH:MM:SS. Devolve "" quando vazio ou inválido,
	 * para o chamador decidir entre cair no cálculo por horários ou ignorar.
	 */
	function diaSemanaNormalizarHora($valor): string {
		$valor = trim(strval($valor ?? ""));
		if ($valor === "") {
			return "";
		}
		if (!preg_match('/^(\d{1,3}):(\d{2})(?::\d{2})?$/', $valor, $partes)) {
			return "";
		}
		$horas = intval($partes[1]);
		$minutos = intval($partes[2]);
		if ($minutos > 59 || $horas > 24 || ($horas === 24 && $minutos !== 0)) {
			return "";
		}
		return sprintf("%02d:%02d", $horas, $minutos);
	}
}

if (!function_exists("diaSemanaHoraEmMinutos")) {
	/**
	 * Converte "HH:MM" em minutos. Devolve null para valor vazio ou inválido.
	 */
	function diaSemanaHoraEmMinutos($valor): ?int {
		$hora = diaSemanaNormalizarHora($valor);
		if ($hora === "") {
			return null;
		}
		[$horas, $minutos] = array_map("intval", explode(":", $hora));
		return ($horas * 60) + $minutos;
	}
}

if (!function_exists("diaSemanaMinutosEmHora")) {
	/**
	 * Converte minutos em "HH:MM", com sinal quando negativo.
	 */
	function diaSemanaMinutosEmHora(int $minutos): string {
		$sinal = ($minutos < 0) ? "-" : "";
		$minutos = abs($minutos);
		return sprintf("%s%02d:%02d", $sinal, intdiv($minutos, 60), $minutos % 60);
	}
}

if (!function_exists("escalaDiaJornadaPrevista")) {
	/**
	 * Jornada prevista de uma linha de escala_dia.
	 *
	 * Se esca_tx_jornadaPrevista estiver preenchida (HH:MM), ela manda e os
	 * horários de início/fim não são necessários — é o caminho para jornada
	 * sem horário fixo. Vazia, mantém o cálculo histórico:
	 * (fim − início), somando 24h se negativo, menos o intervalo interno.
	 *
	 * Aceita tanto a linha do banco (chaves esca_*) quanto o array posicional
	 * [inicio, fim, intervalo, dsr, perc, jornadaPrevista] usado pela tela.
	 */
	function escalaDiaJornadaPrevista(array $dia): string {
		$normalizado = escalaDiaNormalizado($dia);
		$jornadaInformada = diaSemanaNormalizarHora($normalizado["esca_tx_jornadaPrevista"]);
		if ($jornadaInformada !== "") {
			return $jornadaInformada;
		}

		$inicio = diaSemanaHoraEmMinutos($normalizado["esca_tx_horaInicio"]) ?? 0;
		$fim = diaSemanaHoraEmMinutos($normalizado["esca_tx_horaFim"]) ?? 0;
		$intervalo = diaSemanaHoraEmMinutos($normalizado["esca_tx_intervaloInterno"]) ?? 0;

		$total = $fim - $inicio;
		if ($total < 0) {
			$total += 24 * 60;
		}
		$total -= $intervalo;
		return diaSemanaMinutosEmHora($total);
	}
}

if (!function_exists("escalaDiaNormalizado")) {
	/**
	 * Devolve uma linha de escala_dia com chaves nomeadas.
	 *
	 * A tela do parâmetro monta os dias em array posicional (para o JS
	 * numerar as linhas), enquanto o banco devolve as colunas esca_*. Os
	 * helpers de resumo aceitam os dois formatos por aqui.
	 */
	function escalaDiaNormalizado($dia, int $numeroPadrao = 0): array {
		$dia = is_array($dia) ? $dia : [];
		$temChaves = array_key_exists("esca_tx_horaInicio", $dia)
			|| array_key_exists("esca_tx_ehDsr", $dia)
			|| array_key_exists("esca_tx_jornadaPrevista", $dia)
			|| array_key_exists("esca_nb_numeroDia", $dia);

		if ($temChaves) {
			$numero = intval($dia["esca_nb_numeroDia"] ?? $numeroPadrao);
			$inicio = $dia["esca_tx_horaInicio"] ?? "";
			$fim = $dia["esca_tx_horaFim"] ?? "";
			$intervalo = $dia["esca_tx_intervaloInterno"] ?? "";
			$dsr = $dia["esca_tx_ehDsr"] ?? "nao";
			$perc = $dia["esca_nb_percTrabalhado"] ?? null;
			$jornada = $dia["esca_tx_jornadaPrevista"] ?? "";
		} else {
			$numero = $numeroPadrao;
			$inicio = $dia[0] ?? "";
			$fim = $dia[1] ?? "";
			$intervalo = $dia[2] ?? "";
			$dsr = $dia[3] ?? "nao";
			$perc = $dia[4] ?? null;
			$jornada = $dia[5] ?? "";
		}

		$ehDsr = ($dsr === true || $dsr === 1 || in_array(strtolower(trim(strval($dsr ?? ""))), ["sim", "1", "true"], true));
		$percNormalizado = ($perc === null || trim(strval($perc)) === "") ? null : intval($perc);

		return [
			"esca_nb_numeroDia"       => $numero,
			"esca_tx_horaInicio"      => trim(strval($inicio ?? "")),
			"esca_tx_horaFim"         => trim(strval($fim ?? "")),
			"esca_tx_intervaloInterno" => trim(strval($intervalo ?? "")),
			"esca_tx_ehDsr"           => $ehDsr ? "sim" : "nao",
			"esca_nb_percTrabalhado"  => $percNormalizado,
			"esca_tx_jornadaPrevista" => trim(strval($jornada ?? "")),
		];
	}
}

if (!function_exists("diaSemanaLimiteJornadaSemanalMinutos")) {
	/**
	 * Limite constitucional de jornada semanal vigente na data (minutos).
	 *
	 * EC 141/2026: 44h até 15/12/2026; 42h de 16/12/2026 a 15/12/2027; 40h
	 * a partir de 16/12/2027. A data é parâmetro para os testes e para o
	 * resumo conseguir mostrar o limite certo ao mudar de fase.
	 */
	function diaSemanaLimiteJornadaSemanalMinutos(?string $data = null): int {
		$dataRef = ($data !== null && trim($data) !== "") ? substr(trim($data), 0, 10) : date("Y-m-d");
		if ($dataRef >= "2027-12-16") {
			return 40 * 60;
		}
		if ($dataRef >= "2026-12-16") {
			return 42 * 60;
		}
		return 44 * 60;
	}
}

if (!function_exists("parametroFacultativoConflitosPercentual")) {
	/**
	 * Dias da escala com "% se trab." de faixa comum (ex.: 50%) quando o campo
	 * DSR/Feriado (facultativo) está preenchido. Nesses dias o excedente é pago
	 * sempre a 100%; a tela usa a lista para avisar o gestor.
	 *
	 * @return array<int, array{dia:int, perc:int}>
	 */
	function parametroFacultativoConflitosPercentual(array $parametro, array $diasEscala): array {
		$facultativo = diaSemanaNormalizarHora($parametro["para_tx_jornadaDomingoFacultativo"] ?? "");
		if ($facultativo === "" || $facultativo === "00:00") {
			return [];
		}
		if (($parametro["para_tx_tipo"] ?? "") !== "escala") {
			return [];
		}
		$percExtraordinaria = trim(strval($parametro["para_tx_percHEEx"] ?? "")) !== ""
			? intval($parametro["para_tx_percHEEx"])
			: 100;

		$conflitos = [];
		$sequencia = 0;
		foreach ($diasEscala as $dia) {
			$sequencia++;
			$normalizado = escalaDiaNormalizado($dia, $sequencia);
			$numero = intval($normalizado["esca_nb_numeroDia"]) > 0 ? intval($normalizado["esca_nb_numeroDia"]) : $sequencia;
			$perc = $normalizado["esca_nb_percTrabalhado"];
			if ($perc !== null && intval($perc) < $percExtraordinaria) {
				$conflitos[] = ["dia" => $numero, "perc" => intval($perc)];
			}
		}
		return $conflitos;
	}
}

if (!function_exists("parametroResumoJornada")) {
	/**
	 * Resumo e avisos (não bloqueantes) da jornada do parâmetro.
	 *
	 * Para escala: dias de trabalho, DSR, carga semanal média (ciclo × 7 /
	 * periodicidade) e inconsistências (DSR com jornada, dia sem jornada,
	 * ciclo incompleto). Para horas_por_dia: 5 × jornadaSemanal + sábado e o
	 * aviso de que o regime não tem DSR/rodízio.
	 *
	 * Os avisos respeitam os limites da EC 141/2026 (42h/40h) e a regra geral
	 * de 2 DSR por semana; CCT pode prever regime compensatório. Não bloqueiam
	 * gravação — a tela só exibe.
	 */
	function parametroResumoJornada(array $parametro, array $diasEscala = [], ?int $periodicidade = null): array {
		$tipo = trim(strval($parametro["para_tx_tipo"] ?? ""));
		$limiteMin = diaSemanaLimiteJornadaSemanalMinutos();

		$resumo = [
			"tipo"              => $tipo,
			"periodicidade"     => 0,
			"dias"              => [],
			"dias_trabalho"     => 0,
			"dsr"               => 0,
			"carga_semanal_min" => 0,
			"carga_semanal"     => "00:00",
			"limite_min"        => $limiteMin,
			"limite"            => diaSemanaMinutosEmHora($limiteMin),
			"facultativo"       => diaSemanaNormalizarHora($parametro["para_tx_jornadaDomingoFacultativo"] ?? ""),
			"resumo"            => "",
			"observacao"        => "",
			"avisos"            => [],
		];

		if ($tipo === "escala") {
			$periodicidade = intval($periodicidade ?? ($parametro["esca_nb_periodicidade"] ?? 0));
			if ($periodicidade <= 0) {
				$periodicidade = max(1, count($diasEscala));
			}
			$resumo["periodicidade"] = $periodicidade;

			$cargaCiclo = 0;
			$numeroSequencial = 0;
			foreach ($diasEscala as $dia) {
				$numeroSequencial++;
				$normalizado = escalaDiaNormalizado($dia, $numeroSequencial);
				$numero = intval($normalizado["esca_nb_numeroDia"]) > 0 ? intval($normalizado["esca_nb_numeroDia"]) : $numeroSequencial;
				$jornada = escalaDiaJornadaPrevista($normalizado);
				$jornadaMin = diaSemanaHoraEmMinutos($jornada) ?? 0;
				$ehDsr = ($normalizado["esca_tx_ehDsr"] === "sim");
				$temJornadaInformada = diaSemanaNormalizarHora($normalizado["esca_tx_jornadaPrevista"]) !== "";
				$temHorario = diaSemanaNormalizarHora($normalizado["esca_tx_horaInicio"]) !== ""
					|| diaSemanaNormalizarHora($normalizado["esca_tx_horaFim"]) !== "";

				$resumo["dias"][] = [
					"numero"             => $numero,
					"jornada"            => $jornada,
					"jornada_min"        => $jornadaMin,
					"ehDsr"              => $ehDsr,
					"perc"               => $normalizado["esca_nb_percTrabalhado"],
					"inicio"             => diaSemanaNormalizarHora($normalizado["esca_tx_horaInicio"]),
					"fim"                => diaSemanaNormalizarHora($normalizado["esca_tx_horaFim"]),
					"intervalo"          => diaSemanaNormalizarHora($normalizado["esca_tx_intervaloInterno"]),
					"jornada_informada"  => $temJornadaInformada,
					"horario_informado"  => $temHorario,
					"sem_horario_fixo"   => ($temJornadaInformada && !$temHorario),
				];

				if ($jornadaMin > 0) {
					$cargaCiclo += $jornadaMin;
					$resumo["dias_trabalho"]++;
				}
				if ($ehDsr) {
					$resumo["dsr"]++;
				}
			}

			usort($resumo["dias"], function (array $a, array $b): int {
				return $a["numero"] <=> $b["numero"];
			});

			$resumo["carga_semanal_min"] = intval(round($cargaCiclo * 7 / max(1, $periodicidade)));
			$resumo["carga_semanal"] = diaSemanaMinutosEmHora($resumo["carga_semanal_min"]);

			if (empty($resumo["dias"])) {
				$resumo["resumo"] = "Escala sem dias configurados.";
				return $resumo;
			}

			$resumo["resumo"] = "Escala de {$periodicidade} dia(s): {$resumo["dias_trabalho"]} dia(s) de trabalho, "
				. "{$resumo["dsr"]} DSR — carga média de {$resumo["carga_semanal"]} por semana.";

			$preenchidos = count($resumo["dias"]);
			if ($preenchidos < $periodicidade) {
				$resumo["avisos"][] = "O ciclo tem {$periodicidade} dia(s), mas apenas {$preenchidos} dia(s) estão preenchidos.";
			}

			$diasAcima8 = [];
			$diasAcima824 = [];
			foreach ($resumo["dias"] as $dia) {
				$numero = $dia["numero"];
				if ($dia["ehDsr"] && $dia["jornada_min"] > 0) {
					$resumo["avisos"][] = "Dia {$numero}: marcado como DSR mas tem jornada prevista de {$dia["jornada"]}.";
				} elseif (!$dia["ehDsr"] && $dia["jornada_min"] <= 0) {
					$resumo["avisos"][] = "Dia {$numero}: sem jornada prevista e sem marca de DSR.";
				}
				if ($dia["jornada_min"] > 504) {
					$diasAcima824[] = "Dia {$numero} ({$dia["jornada"]})";
				} elseif ($dia["jornada_min"] > 480) {
					$diasAcima8[] = "Dia {$numero} ({$dia["jornada"]})";
				}
			}
			if (!empty($diasAcima824)) {
				$resumo["avisos"][] = implode(", ", $diasAcima824) . ": jornada acima de 08:24/dia "
					. "(limite de 8h/dia; a distribuição de 8h24 exige CCT/acordo que distribua a jornada semanal).";
			} elseif (!empty($diasAcima8)) {
				$resumo["avisos"][] = implode(", ", $diasAcima8) . ": jornada acima de 08:00/dia "
					. "(8h24/dia exige CCT/acordo que distribua a jornada semanal).";
			}

			if ($resumo["carga_semanal_min"] > $limiteMin) {
				$resumo["avisos"][] = "Carga semanal média de {$resumo["carga_semanal"]} acima do limite vigente de "
					. "{$resumo["limite"]} por semana (EC 141/2026: 42h de 16/12/2026 a 15/12/2027 e 40h a partir de 16/12/2027).";
			}

			if (($resumo["dsr"] * 7) < (2 * $periodicidade)) {
				$mediaDsr = number_format(($resumo["dsr"] * 7) / max(1, $periodicidade), 2, ",", ".");
				$resumo["avisos"][] = "A escala tem {$resumo["dsr"]} DSR em {$periodicidade} dia(s) (média de {$mediaDsr} por semana). "
					. "A regra geral exige 2 dias de repouso semanal; a CCT pode prever regime compensatório com média de 2 dias no mês.";
			}

			if ($resumo["facultativo"] !== "" && $resumo["facultativo"] !== "00:00") {
				$conflitosFacultativo = parametroFacultativoConflitosPercentual($parametro, $diasEscala);
				if (!empty($conflitosFacultativo)) {
					$listaConflitos = implode(", ", array_map(function (array $c): string {
						return "Dia {$c["dia"]} ({$c["perc"]}%)";
					}, $conflitosFacultativo));
					$resumo["avisos"][] = "DSR/Feriado (facultativo) preenchido ({$resumo["facultativo"]}): o excedente nos dias de DSR/feriado "
						. "será pago sempre a 100%, mesmo com % se trab. configurado ({$listaConflitos}).";
				}
			}

			return $resumo;
		}

		if ($tipo === "horas_por_dia") {
			$semanal = diaSemanaNormalizarHora($parametro["para_tx_jornadaSemanal"] ?? ($parametro["enti_tx_jornadaSemanal"] ?? ""));
			$sabado = diaSemanaNormalizarHora($parametro["para_tx_jornadaSabado"] ?? ($parametro["enti_tx_jornadaSabado"] ?? ""));
			$semanalMin = diaSemanaHoraEmMinutos($semanal) ?? 0;
			$sabadoMin = diaSemanaHoraEmMinutos($sabado) ?? 0;

			$resumo["dias_trabalho"] = 5 + ($sabadoMin > 0 ? 1 : 0);
			$resumo["dsr"] = 1 + ($sabadoMin <= 0 ? 1 : 0);
			$resumo["carga_semanal_min"] = (5 * $semanalMin) + $sabadoMin;
			$resumo["carga_semanal"] = diaSemanaMinutosEmHora($resumo["carga_semanal_min"]);
			$resumo["resumo"] = "Horas/Dia: 5 dia(s) de " . ($semanal !== "" ? $semanal : "00:00")
				. " + sábado de " . ($sabado !== "" ? $sabado : "00:00")
				. " — carga semanal de {$resumo["carga_semanal"]}.";
			$resumo["observacao"] = "O regime Horas/Dia não define dias de DSR nem rodízio; para 5x2 (fixo ou rotativo) use o tipo Escala.";

			if ($semanalMin > 504 || $sabadoMin > 504) {
				$resumo["avisos"][] = "Jornada diária acima de 08:24 (limite de 8h/dia; a distribuição de 8h24 exige CCT/acordo).";
			} elseif ($semanalMin > 480 || $sabadoMin > 480) {
				$resumo["avisos"][] = "Jornada diária acima de 08:00 (8h24/dia exige CCT/acordo que distribua a jornada semanal).";
			}
			if ($resumo["carga_semanal_min"] > $limiteMin) {
				$resumo["avisos"][] = "Carga semanal de {$resumo["carga_semanal"]} acima do limite vigente de "
					. "{$resumo["limite"]} por semana (EC 141/2026: 42h de 16/12/2026 a 15/12/2027 e 40h a partir de 16/12/2027).";
			}
			return $resumo;
		}

		return $resumo;
	}
}

if (!function_exists("parametroResumoJornadaHtml")) {
	/**
	 * Bloco visual com o resumo e os avisos do parâmetro.
	 */
	function parametroResumoJornadaHtml(array $resumo): string {
		$html = "<div class='parametro-resumo-jornada' style='margin-top:8px; padding:8px 10px; background:#f5f8fa; border:1px solid #d9e2ec; border-radius:4px; font-size:12px; line-height:1.5;'>";
		if (!empty($resumo["resumo"])) {
			$html .= "<div><strong>Resumo:</strong> " . htmlspecialchars(strval($resumo["resumo"]), ENT_QUOTES, "UTF-8") . "</div>";
		}
		if (!empty($resumo["facultativo"])) {
			$html .= "<div><strong>DSR/Feriado (facultativo):</strong> " . htmlspecialchars(strval($resumo["facultativo"]), ENT_QUOTES, "UTF-8") . "</div>";
		}
		if (!empty($resumo["observacao"])) {
			$html .= "<div style='color:#555; margin-top:2px;'>" . htmlspecialchars(strval($resumo["observacao"]), ENT_QUOTES, "UTF-8") . "</div>";
		}
		if (!empty($resumo["avisos"]) && is_array($resumo["avisos"])) {
			$html .= "<ul style='margin:6px 0 0 18px; padding:0; color:#8a6d3b;'>";
			foreach ($resumo["avisos"] as $aviso) {
				$html .= "<li>" . htmlspecialchars(strval($aviso), ENT_QUOTES, "UTF-8") . "</li>";
			}
			$html .= "</ul>";
		}
		$html .= "</div>";
		return $html;
	}
}

if (!function_exists("diaSemanaJornadaPrevistaDiaMinutos")) {
	/**
	 * Jornada prevista (minutos) extraída do campo de TELA "jornadaPrevista"
	 * devolvido por diaDetalhePonto(), que pode vir com ícones HTML e avisos.
	 */
	function diaSemanaJornadaPrevistaDiaMinutos(array $diaPonto): int {
		$texto = strip_tags(strval($diaPonto["jornadaPrevista"] ?? ""));
		$texto = html_entity_decode($texto, ENT_QUOTES | ENT_HTML5, "UTF-8");
		if (preg_match('/(\d{1,3}):(\d{2})/', $texto, $partes)) {
			return (intval($partes[1]) * 60) + intval($partes[2]);
		}
		return 0;
	}
}

if (!function_exists("diaSemanaExibicaoEscalaDia")) {
	/**
	 * Como o dia da escala deve aparecer na grade/relatório.
	 *
	 * - horário fixo preenchido: "08:00 - 17:00" (como antes);
	 * - sem horário fixo e jornada prevista > 0: "08:00" (jornada variável);
	 * - DSR sem jornada: "DSR";
	 * - senão: "----".
	 *
	 * Resolve o parâmetro efetivo (do funcionário ou herdado da empresa) para
	 * descobrir DSR/% quando o chamador ainda não trouxe os campos do parâmetro.
	 *
	 * @return array{valor:string, inicio:string, fim:string, jornada:string, jornada_min:int, eh_dsr:bool, perc:?int, tooltip:string}
	 */
	function diaSemanaExibicaoEscalaDia(array $motorista, string $data, array $diaPonto): array {
		$motoristaCfg = $motorista;
		$idParam = intval($motoristaCfg["enti_nb_parametro"] ?? 0);
		if ($idParam <= 0) {
			$idParam = intval($motoristaCfg["para_nb_id"] ?? 0);
		}
		if ($idParam <= 0) {
			$idParam = intval($motoristaCfg["empr_nb_parametro"] ?? ($motoristaCfg["param_empresa"] ?? 0));
		}
		if ($idParam > 0 && empty($motoristaCfg["para_tx_tipo"]) && function_exists("query") && function_exists("mysqli_fetch_assoc")) {
			$parametroEfetivo = mysqli_fetch_assoc(query("SELECT * FROM parametro WHERE para_nb_id = {$idParam} LIMIT 1"));
			if (!empty($parametroEfetivo)) {
				$motoristaCfg = array_merge($motoristaCfg, $parametroEfetivo);
			}
		}
		if ($idParam > 0 && empty($motoristaCfg["enti_nb_parametro"])) {
			$motoristaCfg["enti_nb_parametro"] = $idParam;
		}

		$cfgDia = parametroDiaSemana($motoristaCfg, $data);
		$ehDsr = !empty($cfgDia["ehDsr"]);
		$perc = ($cfgDia["perc"] ?? null);

		$inicioRaw = trim(strval($diaPonto["inicioEscala"] ?? ""));
		$fimRaw = trim(strval($diaPonto["fimEscala"] ?? ""));
		$inicio = diaSemanaNormalizarHora($inicioRaw);
		$fim = diaSemanaNormalizarHora($fimRaw);
		if ($inicio === "00:00") {
			$inicio = "";
		}
		if ($fim === "00:00") {
			$fim = "";
		}
		/* Se só um lado veio preenchido, o outro é meia-noite do horário fixo
		   (ex.: 22:00–00:00 ou 00:00–08:20). Em jornada variável os dois vêm
		   00:00 e continuam vazios. */
		if ($fim !== "" && $inicio === "") {
			$inicio = "00:00";
		} elseif ($inicio !== "" && $fim === "") {
			$fim = "00:00";
		}

		$jornadaMin = diaSemanaJornadaPrevistaDiaMinutos($diaPonto);
		$jornada = ($jornadaMin > 0) ? diaSemanaMinutosEmHora($jornadaMin) : "00:00";

		$resultado = [
			"valor"       => "----",
			"inicio"      => $inicio,
			"fim"         => $fim,
			"jornada"     => $jornada,
			"jornada_min" => $jornadaMin,
			"eh_dsr"      => $ehDsr,
			"perc"        => $perc,
			"tooltip"     => "",
		];

		if ($inicio !== "" && $fim !== "") {
			$resultado["valor"] = $inicio . " - " . $fim;
			return $resultado;
		}

		if ($jornadaMin > 0) {
			$resultado["valor"] = $jornada;
			$resultado["tooltip"] = "Jornada prevista — sem horário fixo";
			return $resultado;
		}

		if ($ehDsr) {
			$resultado["valor"] = "DSR";
			$resultado["tooltip"] = "DSR — descanso semanal remunerado";
			if ($perc !== null) {
				$resultado["tooltip"] .= " — se trabalhado paga {$perc}%";
			} else {
				$resultado["tooltip"] .= " — se trabalhado paga a faixa extraordinária";
			}
			return $resultado;
		}

		return $resultado;
	}
}

if (!function_exists("parametroCabecalhoJornada")) {
	/**
	 * Texto curto de jornada para cabeçalhos de relatório/espelho/ficha.
	 *
	 * Para horas_por_dia mantém o formato antigo ("D.SEM/H: … FDS/H: …").
	 * Para escala devolve o resumo do ciclo (dias de trabalho, DSR e carga
	 * semanal média), que é o que de fato define a jornada do motorista.
	 */
	function parametroCabecalhoJornada(array $motorista): string {
		$tipo = trim(strval($motorista["para_tx_tipo"] ?? ""));
		$idParametro = intval($motorista["para_nb_id"] ?? ($motorista["enti_nb_parametro"] ?? 0));

		if($tipo === "escala" && $idParametro > 0){
			$escala = mysqli_fetch_assoc(query(
				"SELECT * FROM escala WHERE esca_nb_parametro = {$idParametro} LIMIT 1"
			));
			if(!empty($escala)){
				$dias = mysqli_fetch_all(query(
					"SELECT * FROM escala_dia WHERE esca_nb_escala = ".intval($escala["esca_nb_id"])." ORDER BY esca_nb_numeroDia ASC"
				), MYSQLI_ASSOC);
				$resumo = parametroResumoJornada($motorista, $dias, intval($escala["esca_nb_periodicidade"] ?? 0));
				if(!empty($resumo["resumo"])){
					return strval($resumo["resumo"]);
				}
			}
		}

		$semanal = trim(strval($motorista["enti_tx_jornadaSemanal"] ?? ($motorista["para_tx_jornadaSemanal"] ?? "")));
		$sabado = trim(strval($motorista["enti_tx_jornadaSabado"] ?? ($motorista["para_tx_jornadaSabado"] ?? "")));
		return "D.SEM/H: {$semanal} FDS/H: {$sabado}";
	}
}

if (!function_exists("parametroResumoEscalaHtml")) {
	/**
	 * Resumo da escala para a tela do funcionário / espelho: carga, DSR,
	 * avisos e os dias do ciclo.
	 */
	function parametroResumoEscalaHtml(array $parametro, array $diasEscala, ?int $periodicidade = null): string {
		$resumo = parametroResumoJornada($parametro, $diasEscala, $periodicidade);
		$html = parametroResumoJornadaHtml($resumo);
		$detalhe = escalaResumoDiasTexto($diasEscala, $periodicidade ?? 0);
		if ($detalhe !== "") {
			$html .= "<div class='escala-resumo-dias' style='margin-top:6px; font-size:12px; line-height:1.5;'>"
				. "<strong>Dias do ciclo:</strong> " . htmlspecialchars($detalhe, ENT_QUOTES, "UTF-8")
				. "</div>";
		}
		return $html;
	}
}

if (!function_exists("escalaResumoDiasTexto")) {
	/**
	 * Texto curto dos dias do ciclo para a tela do funcionário e relatórios.
	 * Ex.: "Dia 1: 08:00; Dia 2: 08:00; Dia 3: DSR; ..."
	 */
	function escalaResumoDiasTexto(array $diasEscala, int $periodicidade = 0): string {
		$partes = [];
		foreach ($diasEscala as $indice => $dia) {
			$normalizado = escalaDiaNormalizado($dia, $indice + 1);
			$numero = intval($normalizado["esca_nb_numeroDia"]) > 0 ? intval($normalizado["esca_nb_numeroDia"]) : ($indice + 1);
			$ehDsr = ($normalizado["esca_tx_ehDsr"] === "sim");
			$jornada = escalaDiaJornadaPrevista($normalizado);
			$inicio = diaSemanaNormalizarHora($normalizado["esca_tx_horaInicio"]);
			$fim = diaSemanaNormalizarHora($normalizado["esca_tx_horaFim"]);
			$avisoDsr = ($ehDsr && diaSemanaHoraEmMinutos($jornada) > 0) ? " (" . $jornada . ")" : "";

			if ($ehDsr) {
				$partes[] = "Dia {$numero}: DSR{$avisoDsr}";
			} elseif ($inicio !== "" && $fim !== "") {
				$periodo = substr($inicio, 0, 5) . "–" . substr($fim, 0, 5);
				$jornadaTexto = (diaSemanaHoraEmMinutos($jornada) > 0) ? " ({$jornada})" : "";
				$partes[] = "Dia {$numero}: {$periodo}{$jornadaTexto}";
			} else {
				$jornadaTexto = (diaSemanaHoraEmMinutos($jornada) > 0) ? $jornada : "00:00";
				$partes[] = "Dia {$numero}: {$jornadaTexto}" . ($ehDsr ? "" : " (sem horário fixo)");
			}
		}
		return implode("; ", $partes);
	}
}
