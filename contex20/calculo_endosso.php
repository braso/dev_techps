<?php
/**
 * Ordem de pagamento automatica das horas extras no endosso.
 *
 * Este arquivo e o unico lugar do sistema que decide quanto de hora extra e
 * pago num fechamento. Ele e puro: nao consulta banco, nao monta HTML, nao le
 * $_POST e nao recebe string com tag dentro. Entra uma estrutura de numeros,
 * sai uma estrutura de numeros mais a trilha que explica cada passo.
 *
 * Fica em contex20/ porque e compartilhado: os dois clientes chamam o mesmo
 * codigo, e a regra nao pode divergir entre eles.
 *
 * ---------------------------------------------------------------------------
 * A REGRA, conforme a especificacao de 2026-12-03
 * ---------------------------------------------------------------------------
 *
 * 1. Saldo do periodo NEGATIVO
 *    Nao paga nada, mesmo havendo HE 50% e HE 100% informadas no espelho.
 *    Excecao: parametro "Pagar H.E. Ex. mesmo com Periodo Neg." = Sim, que
 *    paga a HE 100% trabalhada por inteiro. As horas pagas sem saldo entram
 *    como negativo (com regime de banco de horas) ou se perdem (sem regime).
 *
 * 2. Saldo do periodo ZERADO
 *    Nao paga nada: a compensacao dia a dia ja consumiu tudo.
 *
 * 3. Saldo do periodo POSITIVO - ordem de prioridade
 *    3.1 HE 100% primeiro, pela totalidade, limitada ao credito positivo
 *        disponivel no saldo do periodo.
 *    3.2 O excedente de saldo, se houver, fica disponivel para HE 50%.
 *    3.3 A HE 50% so e paga automaticamente quando NAO ha regime de banco de
 *        horas. Havendo regime, ela vai para o banco.
 *
 * 4. Saldo final
 *    Com regime de banco de horas: saldo bruto menos o total pago, podendo
 *    ficar negativo.
 *    Sem regime de banco de horas: 00:00 - nada atravessa o fechamento.
 *
 * 5. "Pagar Horas Extras = Sim" na tela
 *    O valor digitado e a quantidade de HE 50% + banco a pagar. A HE 100%
 *    fica FORA do campo: ela e paga antes, pela ordem automatica, e nao pode
 *    ser limitada nem anulada pelo pedido. O periodo disponivel para a
 *    HE 50% e o saldo do periodo menos a HE 100%; o banco cobre o restante,
 *    limitado ao saldo positivo. Ex.: periodo 26:15 com HE 100% 21:07 e banco
 *    143:14 -> disponivel do pedido 148:22; pedido de 60:00 paga 05:08 do
 *    periodo e 54:52 do banco.
 *
 * 6. Desconto por faltas nao justificadas
 *    A falta nunca altera a HE 100%. O fechamento e calculado primeiro sem a
 *    falta (o dia de falta nao entra no saldo do periodo) e so depois a falta
 *    e aplicada. No parametro, a regra geral desligada equivale a perdao: a
 *    falta nao e descontada de nada. Com a regra geral ligada:
 *      6.1 Abate das horas 50% a receber (pago50 + pagoBanco), reduzindo o
 *          pagamento; o que foi abatido nao permanece como credito.
 *      6.2 A sobra, se houver, abate do saldo positivo quando faltaDescontaSaldo
 *          estiver ligada.
 *      6.3 O que ainda restar vira saldo negativo quando faltaNegativa estiver
 *          ligada; senao e absorvido pela empresa.
 *      6.4 Com perdoarFaltas (regra geral desligada no parametro), a falta e
 *          ignorada por completo: nao abate pagamento, nao abate saldo e nao
 *          gera negativo.
 *    Sem regime de banco de horas nada atravessa o fechamento, como hoje.
 *
 * ---------------------------------------------------------------------------
 * PENDENCIAS - pontos em que a especificacao nao fecha
 * ---------------------------------------------------------------------------
 *
 * P1. A ordem automatica roda mesmo com "Pagar Horas Extras = Nao"?
 *     A secao "Da Ordem de Pagamentos Automatica" diz que sim: periodo
 *     positivo paga. A secao "Cadastro de Endosso" diz que "Nao" nao faz
 *     nada e as horas vao para o banco. Implementado como SIM, porque e o que
 *     os cinco exemplos numericos mostram - nenhum deles menciona a escolha da
 *     tela. Chave: ENDOSSO_ORDEM_AUTOMATICA_SEMPRE.
 *
 * P2. O 2o cenario "Com Banco de Horas" nao fecha.
 *     SA=02:00, SP=02:00, HE100=10:00 -> o documento diz pago 02:00 e saldo
 *     final -02:00. Pela regra, pago 02:00 e saldo final 02:00 (saldo bruto
 *     04:00 menos 02:00 pagas). Para dar -02:00 seria preciso consumir 06:00,
 *     que nao sai de nenhum numero do cenario. Implementada a regra; o teste
 *     correspondente registra a divergencia.
 *
 * P3. Sem regime de banco de horas, o saldo final e sempre 00:00, inclusive
 *     quando nao houve pagamento nenhum? Os dois exemplos "Sem Banco de
 *     Horas" terminam em 00:00, mas os dois tem periodo positivo e pagamento.
 *     Implementado como SIM - e o significado literal de nao ter banco de
 *     horas. Chave: ENDOSSO_SEM_BANCO_ZERA_SEMPRE. Esta e a pendencia de maior
 *     efeito em dinheiro: ligada, perdoa debito de quem nao tem banco.
 *
 * P4. (Resolvido) O desconto por faltas nao justificadas tem regra propria
 *     (item 6 acima): a regra geral desligada no parametro equivale a perdao;
 *     ligada, usa as flags faltaDescontaSaldo e faltaNegativa. A falta nao
 *     entra no saldo do periodo e nunca toca a HE 100%.
 */

if (!defined("ENDOSSO_REGRA_VERSAO")) {
	/** Gravada em cada endosso, para que o passado nao seja reinterpretado. */
	define("ENDOSSO_REGRA_VERSAO", "2026-12-21.1");

	/** Ver PENDENCIA P1. */
	define("ENDOSSO_ORDEM_AUTOMATICA_SEMPRE", true);

	/** Ver PENDENCIA P3. */
	define("ENDOSSO_SEM_BANCO_ZERA_SEMPRE", true);
}

/* A guarda nomeia a PRIMEIRA funcao do bloco. Nomear outra deixaria o
   endossoMinutosOuNulo sem ser declarado caso algum outro arquivo venha a
   definir endossoMinutos sozinho. */
if (!function_exists("endossoMinutosOuNulo")) {
	/**
	 * "hh:mm" (ou "-hh:mm") para minutos.
	 *
	 * Tolera tag HTML, espaco e espaco duro porque o espelho hoje devolve
	 * numero enfeitado. O nucleo aceita a sujeira na entrada e nunca a produz
	 * na saida.
	 */
	/**
	 * Como endossoMinutos, mas devolve null em vez de lancar quando o valor
	 * nao e uma hora. Serve para ler campo de parametro, que pode estar vazio
	 * ou sujo: ali o certo e tratar como "recurso desligado", e nao derrubar
	 * a tela inteira do espelho.
	 */
	function endossoMinutosOuNulo($valor): ?int {
		try {
			return endossoMinutos($valor);
		} catch (InvalidArgumentException $e) {
			return null;
		}
	}

	function endossoMinutos($valor): int {
		$s = trim(preg_replace('/\x{00A0}/u', " ", strip_tags((string)$valor)));
		if ($s === "") {
			return 0;
		}
		if (!preg_match('/^(-?)(\d{1,10}):(\d{2})$/', $s, $m)) {
			throw new InvalidArgumentException("Horario invalido: |{$s}|");
		}
		$min = intval($m[2]) * 60 + intval($m[3]);
		return ($m[1] === "-") ? -$min : $min;
	}

	/** Minutos para "hh:mm", com sinal e sem limite de 24 horas. */
	/**
	 * Le o campo "Quantidade de Horas Limite" (para_tx_horasLimite).
	 *
	 * A tela o oferece como <input type="number">, portanto horas inteiras.
	 * Aceita hh:mm tambem, porque o campo e varchar e nada impede que alguem
	 * digite assim. Vazio, zero ou invalido devolvem null: teto nao declarado.
	 */
	function endossoLimiteBancoMinutos($valor): ?int {
		$s = trim(strip_tags((string)$valor));
		if ($s === "") {
			return null;
		}
		if (strpos($s, ":") !== false) {
			return endossoMinutosOuNulo($s);
		}
		if (!preg_match('/^\d{1,6}$/', $s)) {
			return null;
		}
		return intval($s) * 60;
	}

	function endossoHoras(int $minutos): string {
		$sinal = ($minutos < 0) ? "-" : "";
		$abs = abs($minutos);
		return sprintf("%s%02d:%02d", $sinal, intdiv($abs, 60), $abs % 60);
	}
}

if (!function_exists("endossoOrdemPagamento")) {
	/**
	 * Decide o pagamento e o saldo final de um fechamento.
	 *
	 * @param array $e Entrada:
	 *   saldoAnterior   string hh:mm, pode ser negativo
	 *   saldoPeriodo    string hh:mm, pode ser negativo
	 *   he50            string hh:mm, horas trabalhadas na faixa comum
	 *   he100           string hh:mm, horas trabalhadas na faixa extraordinaria
	 *   regimeBancoHoras            bool   para_tx_banco
	 *   pagarHEComPeriodoNegativo   bool   para_tx_pagarHEExComPerNeg
	 *   pagamentoSolicitado         string hh:mm ou "" - tela, "Pagar HE = Sim"
	 *   descontoSolicitado          string hh:mm ou "" - tela, "Descontar atrasos"
	 *   zerarSaldoNegativo          bool   tela
	 *   descontoFaltas              string hh:mm, faltas nao justificadas apuradas
	 *   faltaDescontaSaldo          bool   default true  - sobra abate saldo positivo
	 *   faltaNegativa               bool   default true  - sobra restante vira negativo
	 *   perdoarFaltas               bool   default false - true ignora a falta por completo
	 *                                              (usado quando a regra geral do parametro
	 *                                              esta desligada)
	 *   limiteBancoHoras            string para_tx_horasLimite (horas inteiras ou hh:mm)
	 *
	 * @return array Saida, toda em hh:mm salvo onde dito:
	 *   pago50, pago100, totalPago
	 *   saldoAnterior, saldoPeriodo (preservado, nunca reescrito), saldoBruto
	 *   saldoFinal
	 *   pagoBanco (saque do saldo acumulado, so com pedido na tela)
	 *   descontoManual, descontoFaltas (efetivo), perdoado
	 *   faltasApuradas, faltasAbatidasHe50, faltasAbatidasSaldo,
	 *   faltasSaldoNegativo, faltasAbsorvidas, faltasPerdoadas
	 *   tetoAplicado, origemTeto (string), regra (string), trilha (array)
	 */
	function endossoOrdemPagamento(array $e): array {
		$saldoAnterior = endossoMinutos($e["saldoAnterior"] ?? "00:00");
		$saldoPeriodo  = endossoMinutos($e["saldoPeriodo"] ?? "00:00");
		$he50          = max(0, endossoMinutos($e["he50"] ?? "00:00"));
		$he100         = max(0, endossoMinutos($e["he100"] ?? "00:00"));
		$comBanco      = !empty($e["regimeBancoHoras"]);
		$pagarPerNeg   = !empty($e["pagarHEComPeriodoNegativo"]);
		$zerarNegativo = !empty($e["zerarSaldoNegativo"]);
		$limiteBanco   = endossoLimiteBancoMinutos($e["limiteBancoHoras"] ?? "");
		$descontoFaltas = max(0, endossoMinutos($e["descontoFaltas"] ?? "00:00"));
		/* Flags da regra de faltas. Ausentes valem o padrao (saldo sim,
		   negativa sim, perdao nao), para chamadas antigas do nucleo. */
		$faltaDescontaSaldo = array_key_exists("faltaDescontaSaldo", $e) ? !empty($e["faltaDescontaSaldo"]) : true;
		$faltaNegativa = array_key_exists("faltaNegativa", $e) ? !empty($e["faltaNegativa"]) : true;
		$perdoarFaltas = !empty($e["perdoarFaltas"]);

		$temPedido = isset($e["pagamentoSolicitado"]) && trim((string)$e["pagamentoSolicitado"]) !== "";
		$pedido = $temPedido ? max(0, endossoMinutos($e["pagamentoSolicitado"])) : 0;

		/* O sinal digitado em "Horas a descontar" e ignorado: desconto sempre
		   subtrai. Quem digita -02:00 e quem digita 02:00 quer a mesma coisa. */
		$descontoManual = (isset($e["descontoSolicitado"]) && trim((string)$e["descontoSolicitado"]) !== "")
			? abs(endossoMinutos($e["descontoSolicitado"]))
			: 0;

		$saldoBruto = $saldoAnterior + $saldoPeriodo;
		$trilha = [];
		$trilha[] = "Saldo bruto = anterior " . endossoHoras($saldoAnterior)
			. " + periodo " . endossoHoras($saldoPeriodo) . " = " . endossoHoras($saldoBruto);

		/* A HE 100% e paga pela ordem automatica e fica FORA do campo
		   "Max. de HE Semanal a pagar": ela nao entra no pedido manual. */
		$tetoAutomatico = 0;
		if ($saldoPeriodo < 0) {
			$tetoAutomatico = $pagarPerNeg ? $he100 : 0;
		} elseif ($saldoPeriodo > 0) {
			$tetoAutomatico = $pagarPerNeg ? max($saldoPeriodo, $he100) : $saldoPeriodo;
		}
		$pago100 = min($he100, $tetoAutomatico);
		$pago50Automatico = $comBanco
			? 0
			: min($he50, max(0, $tetoAutomatico - $pago100));

		/* ── Teto do pagamento ──────────────────────────────────────────
		   Um unico lugar decide o teto, e a origem dele fica registrada.
		   Nao existe regra que ligue pagamento por fora deste bloco. */
		if ($temPedido) {
			/* Regra 5: o pedido da tela e a quantidade de HE 50% + banco a
			   pagar. A HE 100% nao entra nesta conta: ela ja foi paga acima,
			   pela ordem automatica.

			   O periodo disponivel para a HE 50% e o que sobra do saldo do
			   periodo depois da HE 100%. O banco entra apenas na
			   parte positiva e absorve eventual resto negativo do periodo.
			   Ex.: periodo 26:15, HE 100% 21:07 -> sobram 05:08 para HE 50%;
			   banco 143:14 -> disponivel para o pedido = 148:22. Pedido de
			   60:00 paga 05:08 do periodo e 54:52 do banco. */
			$restantePeriodo = $saldoPeriodo - $pago100;
			$periodoHE50Disponivel = min($he50, max(0, $restantePeriodo));
			$bancoDisponivel = max(0, $saldoAnterior + min(0, $restantePeriodo));
			$disponivel = $periodoHE50Disponivel + $bancoDisponivel;
			$teto = min($pedido, $disponivel);
			$pago50 = min($he50, $periodoHE50Disponivel, $teto);
			$pagoBanco = max(0, $teto - $pago50);
			$origemTeto = "pedido na tela (HE 50% + banco)";

			$trilha[] = "HE 100%: trabalhada " . endossoHoras($he100)
				. ", paga " . endossoHoras($pago100) . " (fora do pedido)";
			$trilha[] = "Pedido na tela " . endossoHoras($pedido)
				. " (HE 50% + banco), periodo disponivel " . endossoHoras($periodoHE50Disponivel)
				. ", banco disponivel " . endossoHoras($bancoDisponivel)
				. " -> teto " . endossoHoras($teto);
			$trilha[] = "HE 50%: trabalhada " . endossoHoras($he50)
				. ", paga " . endossoHoras($pago50)
				. ($comBanco ? " (o pedido alcanca a HE 50% mesmo com banco de horas)" : "");
			if ($pagoBanco > 0) {
				$trilha[] = "Saque do banco: " . endossoHoras($pagoBanco)
					. " completam o pedido a partir do saldo acumulado";
			}
		} elseif ($saldoPeriodo < 0) {
			// Regra 1.
			$teto = $tetoAutomatico;
			$origemTeto = $pagarPerNeg ? "periodo negativo, parametro paga HE 100%" : "periodo negativo";
			$trilha[] = "Periodo negativo: " . ($pagarPerNeg
				? "parametro manda pagar a HE 100% integral -> teto " . endossoHoras($teto)
				: "nada a pagar");
		} elseif ($saldoPeriodo === 0) {
			// Regra 2.
			$teto = 0;
			$origemTeto = "periodo zerado";
			$trilha[] = "Periodo zerado: a compensacao diaria consumiu tudo, nada a pagar";
		} else {
			// Regra 3.1: o credito positivo do periodo e o teto.
			$teto = $tetoAutomatico;
			$origemTeto = $pagarPerNeg ? "periodo positivo, parametro paga HE 100% integral" : "periodo positivo";
			$trilha[] = "Periodo positivo: teto " . endossoHoras($teto)
				. ($pagarPerNeg && $he100 > $saldoPeriodo
					? " (parametro libera a HE 100% integral acima do saldo)"
					: "");
		}

		if (!$temPedido) {
			$pago50 = $pago50Automatico;
			$pagoBanco = 0;
			$trilha[] = "HE 100%: trabalhada " . endossoHoras($he100)
				. ", paga " . endossoHoras($pago100);
			if ($comBanco) {
				$trilha[] = "HE 50%: regime de banco de horas ativo, vai para o banco (nao paga)";
			} else {
				$trilha[] = "HE 50%: sem regime de banco de horas, trabalhada "
					. endossoHoras($he50) . ", paga " . endossoHoras($pago50);
			}
		}

		$totalPagoBase = $pago100 + $pago50 + $pagoBanco;

		/* ── Regra 4: descontos e saldo final ─────────────────────────────
		   O fechamento base acima nao conhece a falta (o dia de falta nao
		   entra no saldo do periodo). O desconto manual de atrasos continua
		   saindo do saldo como sempre. A falta e aplicada depois, uma unica
		   vez, pelas regras do item 6: nunca toca a HE 100%. */
		$saldoFinal = $saldoBruto - $totalPagoBase;
		$trilha[] = "Saldo final = bruto " . endossoHoras($saldoBruto)
			. " - pago " . endossoHoras($totalPagoBase) . " = " . endossoHoras($saldoFinal);

		if ($descontoManual > 0) {
			$saldoFinal -= $descontoManual;
			$trilha[] = "Desconto de atrasos " . endossoHoras($descontoManual)
				. " -> " . endossoHoras($saldoFinal);
		}

		$faltasApuradas = $descontoFaltas;
		$faltasAbatidasHe50 = 0;
		$faltasAbatidasSaldo = 0;
		$faltasSaldoNegativo = 0;
		$faltasAbsorvidas = 0;
		$faltasPerdoadas = 0;
		$descontoFaltasEfetivo = 0;

		if ($faltasApuradas > 0) {
			if ($perdoarFaltas) {
				$faltasPerdoadas = $faltasApuradas;
				$trilha[] = "Faltas N.J. perdoadas por parametro: " . endossoHoras($faltasApuradas)
					. " (nao abatem pagamento nem saldo)";
			} else {
				$disponivel50 = $pago50 + $pagoBanco;
				$faltasAbatidasHe50 = min($faltasApuradas, $disponivel50);
				if ($faltasAbatidasHe50 > 0) {
					$reduzir = $faltasAbatidasHe50;
					$reduzido50 = min($pago50, $reduzir);
					$pago50 -= $reduzido50;
					$reduzir -= $reduzido50;
					$pagoBanco = max(0, $pagoBanco - $reduzir);
					$trilha[] = "Faltas N.J. abatidas das horas 50% a receber: "
						. endossoHoras($faltasAbatidasHe50)
						. " (pago 50% " . endossoHoras($pago50)
						. ", pago banco " . endossoHoras($pagoBanco) . ")";
				}

				$sobraFalta = $faltasApuradas - $faltasAbatidasHe50;
				if ($sobraFalta > 0) {
					if (!$faltaDescontaSaldo) {
						$faltasAbsorvidas = $sobraFalta;
						$trilha[] = "Faltas N.J.: sobra " . endossoHoras($sobraFalta)
							. " absorvida (parametro nao desconta do saldo de horas)";
					} else {
						$saldoPositivo = max(0, $saldoFinal);
						$faltasAbatidasSaldo = min($sobraFalta, $saldoPositivo);
						$restanteFalta = $sobraFalta - $faltasAbatidasSaldo;
						if ($faltaNegativa) {
							$faltasSaldoNegativo = $restanteFalta;
							$saldoFinal -= $sobraFalta;
							$trilha[] = "Faltas N.J.: sobra " . endossoHoras($sobraFalta)
								. " abate saldo positivo " . endossoHoras($faltasAbatidasSaldo)
								. " e vira saldo negativo " . endossoHoras($faltasSaldoNegativo)
								. " -> " . endossoHoras($saldoFinal);
						} else {
							$faltasAbsorvidas = $restanteFalta;
							$saldoFinal -= $faltasAbatidasSaldo;
							$trilha[] = "Faltas N.J.: sobra " . endossoHoras($sobraFalta)
								. " abate saldo positivo " . endossoHoras($faltasAbatidasSaldo)
								. "; restante " . endossoHoras($faltasAbsorvidas)
								. " absorvido -> " . endossoHoras($saldoFinal);
						}
					}
				}

				$descontoFaltasEfetivo = $faltasAbatidasHe50 + $faltasAbatidasSaldo + $faltasSaldoNegativo;
				$trilha[] = "Desconto efetivo por faltas N.J. " . endossoHoras($descontoFaltasEfetivo)
					. " (apuradas " . endossoHoras($faltasApuradas) . ")";
			}
		}

		$totalPago = $pago100 + $pago50 + $pagoBanco;

		/* Sem regime de banco de horas nada atravessa o fechamento: o que nao
		   foi pago nao vira credito, e o que foi descontado se resolve na folha
		   e nao no banco de horas. */
		if (!$comBanco && ENDOSSO_SEM_BANCO_ZERA_SEMPRE) {
			$saldoFinal = 0;
			$trilha[] = "Sem regime de banco de horas: nada atravessa o fechamento -> 00:00";
		}

		/* ── Zerar saldo negativo ──────────────────────────────────────
		   Nao e desconto: a empresa absorve. O valor absorvido fica gravado
		   em "perdoado", para que o fechamento seja auditavel depois. */
		$perdoado = 0;

		/* ── Teto do banco de horas ──────────────────────────────────────
		   "Quantidade de Horas Limite" e obrigatorio na tela de parametros,
		   dentro do bloco do banco de horas, e nenhum calculo o lia. Era o unico
		   lugar onde um saldo de centenas de horas - para qualquer um dos lados -
		   poderia ter sido percebido antes de o funcionario reclamar.

		   Aqui o teto AVISA e nao corta. Cortar apagaria hora de alguem em
		   silencio, que e pior do que nao ter teto: a decisao de compensar, pagar
		   ou perdoar e de quem fecha, e tem de ser tomada vendo o numero. */
		$excedeuLimiteBanco = false;
		if ($limiteBanco !== null && $limiteBanco > 0 && abs($saldoFinal) > $limiteBanco) {
			$excedeuLimiteBanco = true;
			$trilha[] = "ATENCAO: saldo final " . endossoHoras($saldoFinal)
				. " passa do limite do banco de horas (" . endossoHoras($limiteBanco) . ")"
				. ($saldoFinal < 0 ? " a favor da empresa." : " a favor do funcionario.");
		}

		if ($zerarNegativo && $saldoFinal < 0) {
			$perdoado = -$saldoFinal;
			$saldoFinal = 0;
			$trilha[] = "Zerar saldo negativo: empresa absorveu " . endossoHoras($perdoado) . " -> 00:00";
		}

		return [
			"pago50"         => endossoHoras($pago50),
			"pago100"        => endossoHoras($pago100),
			"pagoBanco"      => endossoHoras($pagoBanco),
			"totalPago"      => endossoHoras($totalPago),
			"saldoAnterior"  => endossoHoras($saldoAnterior),
			"saldoPeriodo"   => endossoHoras($saldoPeriodo),
			"saldoBruto"     => endossoHoras($saldoBruto),
			"saldoFinal"     => endossoHoras($saldoFinal),
			"descontoManual" => endossoHoras($descontoManual),
			"descontoFaltas" => endossoHoras($descontoFaltasEfetivo),
			"faltasApuradas" => endossoHoras($faltasApuradas),
			"faltasAbatidasHe50" => endossoHoras($faltasAbatidasHe50),
			"faltasAbatidasSaldo" => endossoHoras($faltasAbatidasSaldo),
			"faltasSaldoNegativo" => endossoHoras($faltasSaldoNegativo),
			"faltasAbsorvidas" => endossoHoras($faltasAbsorvidas),
			"faltasPerdoadas" => endossoHoras($faltasPerdoadas),
			"perdoado"       => endossoHoras($perdoado),
			"limiteBanco"        => ($limiteBanco === null ? "" : endossoHoras($limiteBanco)),
			"excedeuLimiteBanco" => $excedeuLimiteBanco,
			"tetoAplicado"   => endossoHoras($teto),
			"origemTeto"     => $origemTeto,
			"regra"          => ENDOSSO_REGRA_VERSAO,
			"trilha"         => $trilha,
		];
	}
}
