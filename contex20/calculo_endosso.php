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
 *    Substitui o valor da ordem automatica pela quantidade pedida, limitada
 *    ao saldo disponivel. Pode consumir o banco de horas, por isso o teto e o
 *    saldo bruto e nao o saldo do periodo. A prioridade continua sendo
 *    HE 100% primeiro.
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
 * P4. O desconto por faltas nao justificadas entra como? Hoje ele apenas
 *     reduz o teto de pagamento. A especificacao cita o parametro mas nao
 *     detalha. Mantido o comportamento atual para nao inventar mudanca.
 */

if (!defined("ENDOSSO_REGRA_VERSAO")) {
	/** Gravada em cada endosso, para que o passado nao seja reinterpretado. */
	define("ENDOSSO_REGRA_VERSAO", "2026-12-04.2");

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
	 *   pedidoPodeSacarBanco        bool - o valor veio do link "Inserir todo o
	 *                               saldo possivel". Digitado a mao, false.
	 *   descontoSolicitado          string hh:mm ou "" - tela, "Descontar atrasos"
	 *   zerarSaldoNegativo          bool   tela
	 *   descontoFaltas              string hh:mm, faltas nao justificadas
	 *   limiteBancoHoras            string para_tx_horasLimite (horas inteiras ou hh:mm)
	 *
	 * @return array Saida, toda em hh:mm salvo onde dito:
	 *   pago50, pago100, totalPago
	 *   saldoAnterior, saldoPeriodo (preservado, nunca reescrito), saldoBruto
	 *   saldoFinal
	 *   pagoBanco (saque do saldo acumulado, so com pedido na tela)
		 *   descontoManual, descontoFaltas, perdoado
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

		$temPedido = isset($e["pagamentoSolicitado"]) && trim((string)$e["pagamentoSolicitado"]) !== "";
		$pedido = $temPedido ? max(0, endossoMinutos($e["pagamentoSolicitado"])) : 0;
		$podeSacarBanco = !empty($e["pedidoPodeSacarBanco"]);

		/* O sinal digitado em "Horas a descontar" e ignorado: desconto sempre
		   subtrai. Quem digita -02:00 e quem digita 02:00 quer a mesma coisa. */
		$descontoManual = (isset($e["descontoSolicitado"]) && trim((string)$e["descontoSolicitado"]) !== "")
			? abs(endossoMinutos($e["descontoSolicitado"]))
			: 0;

		$saldoBruto = $saldoAnterior + $saldoPeriodo;
		$trilha = [];
		$trilha[] = "Saldo bruto = anterior " . endossoHoras($saldoAnterior)
			. " + periodo " . endossoHoras($saldoPeriodo) . " = " . endossoHoras($saldoBruto);

		/* ── Teto do pagamento ──────────────────────────────────────────
		   Um unico lugar decide o teto, e a origem dele fica registrada.
		   Nao existe regra que ligue pagamento por fora deste bloco. */
		if ($temPedido) {
			/* Regra 5: a quantidade pedida na tela.

			   O alcance depende de COMO o valor entrou no campo, e e a propria
			   especificacao que separa os dois: "se nao clicar em Inserir todo o
			   saldo possivel, deve limitar a pagar somente as horas que estiverem
			   disponiveis dentro do periodo".

			   Digitado a mao, o teto e o CREDITO DO PERIODO: um numero errado
			   digitado na pressa nao pode esvaziar o banco de horas de ninguem.
			   Pelo link, que e um pedido deliberado de usar tudo, o teto e o saldo
			   bruto e o banco pode ser sacado.

			   A prioridade nao muda nos dois casos: HE 100% primeiro. */
			if ($podeSacarBanco) {
				$disponivel = max(0, $saldoBruto - $descontoFaltas);
				$origemTeto = "pedido pelo link, alcanca o banco";
				$baseTeto = "bruto menos faltas";
			} else {
				$disponivel = max(0, $saldoPeriodo - $descontoFaltas);
				$origemTeto = "pedido digitado, limitado ao periodo";
				$baseTeto = "periodo menos faltas";
			}
			$teto = min($pedido, $disponivel);
			$trilha[] = "Pedido na tela " . endossoHoras($pedido)
				. ", disponivel " . endossoHoras($disponivel)
				. " (" . $baseTeto . " " . endossoHoras($descontoFaltas) . ")"
				. " -> teto " . endossoHoras($teto);
		} elseif ($saldoPeriodo < 0) {
			// Regra 1.
			$teto = $pagarPerNeg ? $he100 : 0;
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
			$teto = $pagarPerNeg ? max($saldoPeriodo, $he100) : $saldoPeriodo;
			$origemTeto = $pagarPerNeg ? "periodo positivo, parametro paga HE 100% integral" : "periodo positivo";
			$trilha[] = "Periodo positivo: teto " . endossoHoras($teto)
				. ($pagarPerNeg && $he100 > $saldoPeriodo
					? " (parametro libera a HE 100% integral acima do saldo)"
					: "");
		}

		/* ── Prioridade: HE 100% consome o teto primeiro ───────────────── */
		$pago100 = min($he100, $teto);
		$sobra = $teto - $pago100;
		$trilha[] = "HE 100%: trabalhada " . endossoHoras($he100)
			. ", paga " . endossoHoras($pago100)
			. ", sobra do teto " . endossoHoras($sobra);

		/* ── Regra 3.3 e Regra 5: a HE 50% e o saque do banco ─────────────
		   Na ordem AUTOMATICA a HE 50% so e paga quando nao ha regime de
		   banco de horas: com o regime, ela vai para o banco.

		   Com PEDIDO na tela a regra e outra, e e a propria especificacao que
		   diz: o valor digitado e um total a pagar, atendido pela HE do periodo
		   e, na diferenca, pelo saldo acumulado do banco - "deve ser pago o
		   saldo de horas 50% do periodo e a diferenca sera completada com o
		   saldo do banco, limitando-se ao saldo positivo". O exemplo do
		   documento: periodo com 4h de HE 50% e banco com 60h, pedido de 64h
		   -> 4h saem do periodo e 60h do banco. Pedido de 60h -> 4h do periodo
		   e 56h do banco. Por isso o pedido pode pagar acima de he100+he50:
		   o excedente e saque de saldo, nao hora extra classificada. O teto ja
		   garante que nada disso passa do saldo bruto menos as faltas. */
		if ($temPedido) {
			$pago50 = min($he50, max(0, $sobra));
			$pagoBanco = $podeSacarBanco ? max(0, $sobra - $pago50) : 0;
			$trilha[] = "HE 50%: pedido na tela, trabalhada " . endossoHoras($he50)
				. ", paga " . endossoHoras($pago50)
				. ($comBanco ? " (o pedido alcanca a HE 50% mesmo com banco de horas)" : "");
			if ($pagoBanco > 0) {
				$trilha[] = "Saque do banco: " . endossoHoras($pagoBanco)
					. " completam o pedido a partir do saldo acumulado";
			}
		} elseif ($comBanco) {
			$pago50 = 0;
			$pagoBanco = 0;
			$trilha[] = "HE 50%: regime de banco de horas ativo, vai para o banco (nao paga)";
		} else {
			$pago50 = min($he50, max(0, $sobra));
			$pagoBanco = 0;
			$trilha[] = "HE 50%: sem regime de banco de horas, trabalhada "
				. endossoHoras($he50) . ", paga " . endossoHoras($pago50);
		}

		$totalPago = $pago100 + $pago50 + $pagoBanco;

		/* ── Regra 4: descontos e saldo final ─────────────────────────────
		   Os descontos saem do saldo antes do fechamento. O desconto por faltas
		   nao justificadas so era exibido: o espelho diz "Serao descontadas X",
		   o endosso imprime o valor na coluna de descontos e a tela de cadastro
		   avisa que "ja sera descontado" - mas nenhum calculo o retirava do
		   saldo. Agora retira, junto com o desconto manual de atrasos. */
		$saldoFinal = $saldoBruto - $totalPago;
		$trilha[] = "Saldo final = bruto " . endossoHoras($saldoBruto)
			. " - pago " . endossoHoras($totalPago) . " = " . endossoHoras($saldoFinal);

		if ($descontoManual > 0) {
			$saldoFinal -= $descontoManual;
			$trilha[] = "Desconto de atrasos " . endossoHoras($descontoManual)
				. " -> " . endossoHoras($saldoFinal);
		}
		if ($descontoFaltas > 0) {
			$saldoFinal -= $descontoFaltas;
			$trilha[] = "Desconto por faltas nao justificadas " . endossoHoras($descontoFaltas)
				. " -> " . endossoHoras($saldoFinal);
		}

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
			"descontoFaltas" => endossoHoras($descontoFaltas),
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
