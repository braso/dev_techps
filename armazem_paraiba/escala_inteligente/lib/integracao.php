<?php
/**
 * Integração da Escala Inteligente com o cadastro de funcionários.
 *
 * A integração é somente de leitura: usa entidade, operacao, parametro,
 * escala/escala_dia, ferias e abono. Nenhuma tabela operacional é alterada.
 */

if (!function_exists('esci_norm_texto')) {
    /**
     * Normaliza nomes para comparar ocupação/cargo sem acento, caixa ou
     * pontuação. Ex.: "Trocador de óleo" -> "trocador de oleo".
     */
    function esci_norm_texto($valor): string
    {
        $texto = trim(strval($valor));
        $mapa = [
            "á" => "a", "à" => "a", "â" => "a", "ã" => "a", "ä" => "a",
            "Á" => "A", "À" => "A", "Â" => "A", "Ã" => "A", "Ä" => "A",
            "é" => "e", "è" => "e", "ê" => "e", "ë" => "e",
            "É" => "E", "È" => "E", "Ê" => "E", "Ë" => "E",
            "í" => "i", "ì" => "i", "î" => "i", "ï" => "i",
            "Í" => "I", "Ì" => "I", "Î" => "I", "Ï" => "I",
            "ó" => "o", "ò" => "o", "ô" => "o", "õ" => "o", "ö" => "o",
            "Ó" => "O", "Ò" => "O", "Ô" => "O", "Õ" => "O", "Ö" => "O",
            "ú" => "u", "ù" => "u", "û" => "u", "ü" => "u",
            "Ú" => "U", "Ù" => "U", "Û" => "U", "Ü" => "U",
            "ç" => "c", "Ç" => "C",
            "ñ" => "n", "Ñ" => "N",
        ];
        $texto = strtr($texto, $mapa);
        if (function_exists("mb_strtolower")) {
            $texto = mb_strtolower($texto, "UTF-8");
        } else {
            $texto = strtolower($texto);
        }
        $texto = preg_replace('/[^a-z0-9]+/u', ' ', $texto) ?? "";
        $texto = preg_replace('/\s+/', ' ', strval($texto)) ?? "";
        return trim($texto);
    }
}

if (!function_exists('esci_ocupacoes_genericas')) {
    function esci_ocupacoes_genericas(): array
    {
        return ["motorista", "ajudante", "funcionario", "terceirizado", "tercerizado"];
    }
}

if (!function_exists('esci_cargo_funcionario')) {
    function esci_cargo_funcionario(array $funcionario): string
    {
        return trim(strval($funcionario["oper_tx_nome"] ?? $funcionario["cargo"] ?? ""));
    }
}

if (!function_exists('esci_sexo_feminino')) {
    function esci_sexo_feminino($sexo): bool
    {
        $normal = esci_norm_texto($sexo);
        return $normal === "feminino" || $normal === "f" || $normal === "fem";
    }
}

if (!function_exists('esci_funcionario_motorista')) {
    /**
     * Identifica se o funcionário é motorista (ocupação Motorista ou cargo que
     * começa com "Motorista"). Usado apenas para estatística/resumo: os
     * motoristas participam do mesmo fluxo de escala dos demais funcionários.
     */
    function esci_funcionario_motorista(array $funcionario): bool
    {
        $ocupacao = esci_norm_texto($funcionario["enti_tx_ocupacao"] ?? "");
        $cargo = esci_norm_texto(esci_cargo_funcionario($funcionario));
        if ($ocupacao === "motorista") {
            return true;
        }
        return preg_match('/^motorista\b/', $cargo) === 1;
    }
}

if (!function_exists('esci_funcionario_compativel')) {
    /**
     * Um funcionário só entra na função quando a ocupação/cargo conferem.
     *
     * A função da Escala Inteligente pode ser cadastrada pela ocupação
     * (Motorista, Funcionário...) ou pelo cargo (Frentista, Supervisor...).
     * Quando os dois existem, o cargo também precisa ser compatível. Isso evita
     * usar, por exemplo, "Trocador de óleo" numa escala de "Frentista".
     */
    function esci_funcionario_compativel(array $funcao, array $funcionario): bool
    {
        $nome = esci_norm_texto($funcao["esci_tx_nome"] ?? "");
        $cargoFuncao = esci_norm_texto($funcao["esci_tx_cargo"] ?? "");
        $ocupacao = esci_norm_texto($funcionario["enti_tx_ocupacao"] ?? "");
        $cargo = esci_norm_texto(esci_cargo_funcionario($funcionario));

        if ($nome === "" || $ocupacao === "") {
            return false;
        }

        $generica = in_array($nome, esci_ocupacoes_genericas(), true);
        $cargoLegado = in_array($cargoFuncao, ["frentista", "caixa", "loja", "gerente", "lavagem", "outro"], true);
        $combina = false;

        if ($generica) {
            $combina = ($ocupacao === $nome || $cargo === $nome);
            if (!$combina) {
                $padrao = '/(^| )' . preg_quote($nome, '/') . '( |$)/';
                $combina = preg_match($padrao, $ocupacao) || preg_match($padrao, $cargo);
            }
        } else {
            if ($cargoFuncao !== "" && $cargo === $cargoFuncao) {
                $combina = true;
            } elseif ($ocupacao === $nome || $cargo === $nome) {
                $combina = true;
            } else {
                // Funções antigas/genéricas podem ter nomes compostos, como
                // "Caixa / Atendente" ou "Gerente / Supervisor". Nesses casos,
                // aceita o cargo/ocupação que coincide com uma palavra forte do
                // nome (caixa, atendente, supervisor...). "Frentista" continua
                // sem aceitar "Trocador de óleo".
                $tokens = preg_split('/\s+/', $nome);
                foreach ($tokens as $token) {
                    if (strlen($token) < 3 || in_array($token, esci_ocupacoes_genericas(), true)) {
                        continue;
                    }
                    $padrao = '/(^| )' . preg_quote($token, '/') . '( |$)/';
                    if (preg_match($padrao, $ocupacao) || preg_match($padrao, $cargo)) {
                        $combina = true;
                        break;
                    }
                }

                // Último recurso: mesma classe funcional do módulo
                // (frentista, caixa, loja, lavagem, gerência). Isso aproxima
                // nomes como "Lavagem / Troca de óleo" e "Trocador de óleo",
                // mas mantém "Frentista" separado de "Trocador de óleo".
                if (!$combina) {
                    $classeFuncao = esci_classe_funcao($nome, $cargoFuncao);
                    $classeFuncionario = esci_classe_funcao($ocupacao, $cargo);
                    if ($classeFuncao !== "outro" && $classeFuncao === $classeFuncionario) {
                        $combina = true;
                    }
                }
            }
        }

        if (!$combina) {
            return false;
        }

        // Cargo explícito na função é uma segunda trava. Se o gestor informou
        // "Frentista", o funcionário com cargo "Trocador de óleo" não entra.
        // Valores antigos de classe (ex.: "frentista") são validados pela
        // classe funcional, não por igualdade literal.
        if ($cargoFuncao !== "" && !$cargoLegado && $cargo !== $cargoFuncao) {
            return false;
        }

        return true;
    }
}

if (!function_exists('esci_horario_cadastro')) {
    /**
     * Extrai o horário mais frequente do ciclo de escala do funcionário.
     * Retorna null quando o parâmetro é por horas/dia ou não tem horário.
     */
    function esci_horario_cadastro(array $diasEscala): ?array
    {
        if (empty($diasEscala)) {
            return null;
        }

        $pares = [];
        foreach ($diasEscala as $dia) {
            $inicio = trim(strval($dia["esca_tx_horaInicio"] ?? ""));
            $fim = trim(strval($dia["esca_tx_horaFim"] ?? ""));
            if ($inicio === "" || $fim === "") {
                continue;
            }
            $inicio = substr($inicio, 0, 5);
            $fim = substr($fim, 0, 5);
            // No cadastro, 00:00-00:00 representa dia sem trabalho.
            if ($inicio === "00:00" && $fim === "00:00") {
                continue;
            }
            $intervalo = trim(strval($dia["esca_tx_intervaloInterno"] ?? ""));
            $intervalo = $intervalo !== "" ? substr($intervalo, 0, 5) : "00:00";
            $chave = $inicio . "|" . $fim . "|" . $intervalo;
            if (!isset($pares[$chave])) {
                $pares[$chave] = [
                    "inicio" => $inicio,
                    "fim" => $fim,
                    "intervalo" => $intervalo,
                    "quantidade" => 0,
                ];
            }
            $pares[$chave]["quantidade"]++;
        }

        if (empty($pares)) {
            return null;
        }

        usort($pares, function ($a, $b) {
            return intval($b["quantidade"]) <=> intval($a["quantidade"]);
        });
        $melhor = $pares[0];
        $melhor["origem"] = "cadastro";
        return $melhor;
    }
}

if (!function_exists('esci_funcionarios_cadastro')) {
    /**
     * Funcionários ativos da empresa do cenário, com cargo, sexo, parâmetro e
     * horário de escala já cadastrado.
     */
    function esci_funcionarios_cadastro(int $cenarioId, ?array $cenario = null): array
    {
        if ($cenario === null) {
            $cenario = esci_cenario($cenarioId);
        }
        if (!$cenario) {
            return [];
        }

        $empresaId = intval($cenario["esci_nb_empresa"] ?? 0);
        $inicio = strval($cenario["esci_dt_inicio"] ?? "1900-01-01");
        $fim = strval($cenario["esci_dt_fim"] ?? "2999-12-31");

        $sql = "SELECT e.*,
                       o.oper_tx_nome AS cargo,
                       g.grup_tx_nome AS setor_nome,
                       s.sbgr_tx_nome AS subsetor_nome,
                       emp.empr_tx_nome,
                       emp.empr_nb_parametro,
                       p.para_nb_id AS cad_param_id,
                       p.para_tx_nome AS cad_param_nome,
                       p.para_tx_tipo AS cad_param_tipo,
                       p.para_tx_turno AS cad_param_turno
                  FROM entidade e
                  LEFT JOIN empresa emp ON emp.empr_nb_id = e.enti_nb_empresa
                  LEFT JOIN operacao o ON o.oper_nb_id = e.enti_tx_tipoOperacao
                  LEFT JOIN grupos_documentos g ON g.grup_nb_id = e.enti_setor_id
                  LEFT JOIN sbgrupos_documentos s ON s.sbgr_nb_id = e.enti_subSetor_id
                  LEFT JOIN parametro p
                         ON p.para_nb_id = COALESCE(NULLIF(e.enti_nb_parametro, 0), emp.empr_nb_parametro)
                 WHERE e.enti_tx_status = 'ativo'
                   AND e.enti_nb_empresa = ?
                   AND (e.enti_tx_admissao IS NULL OR e.enti_tx_admissao = '0000-00-00' OR e.enti_tx_admissao <= ?)
                   AND (e.enti_tx_desligamento IS NULL OR e.enti_tx_desligamento = '0000-00-00' OR e.enti_tx_desligamento >= ?)
                   AND EXISTS (
                        SELECT 1 FROM user u
                         WHERE u.user_nb_entidade = e.enti_nb_id
                           AND u.user_tx_status = 'ativo'
                   )
                 ORDER BY e.enti_tx_nome";

        $funcionarios = [];
        $idsParametro = [];
        $rs = query($sql, "iss", [$empresaId, $fim, $inicio]);
        while ($rs && ($r = mysqli_fetch_assoc($rs))) {
            $r["_parametro_id"] = intval($r["cad_param_id"] ?? 0);
            $r["_horario"] = null;
            $r["_funcoes"] = [];
            $funcionarios[] = $r;
            if ($r["_parametro_id"] > 0) {
                $idsParametro[$r["_parametro_id"]] = true;
            }
        }

        if (empty($funcionarios) || empty($idsParametro)) {
            return $funcionarios;
        }

        $ids = array_map("intval", array_keys($idsParametro));
        $in = implode(",", $ids);

        $escalasPorParametro = [];
        $rsEsc = query("SELECT * FROM escala WHERE esca_nb_parametro IN ($in) ORDER BY esca_nb_id");
        while ($rsEsc && ($e = mysqli_fetch_assoc($rsEsc))) {
            $escalasPorParametro[intval($e["esca_nb_parametro"])] = $e;
        }

        $diasPorEscala = [];
        $idsEscala = [];
        foreach ($escalasPorParametro as $e) {
            $idsEscala[intval($e["esca_nb_id"])] = true;
        }
        if (!empty($idsEscala)) {
            $inEsc = implode(",", array_map("intval", array_keys($idsEscala)));
            $rsDias = query(
                "SELECT * FROM escala_dia
                  WHERE esca_nb_escala IN ($inEsc)
                  ORDER BY esca_nb_escala, esca_nb_numeroDia"
            );
            while ($rsDias && ($d = mysqli_fetch_assoc($rsDias))) {
                $diasPorEscala[intval($d["esca_nb_escala"])][] = $d;
            }
        }

        foreach ($funcionarios as &$funcionario) {
            $paramId = intval($funcionario["_parametro_id"]);
            $escala = $escalasPorParametro[$paramId] ?? null;
            if ($escala) {
                $funcionario["_escala"] = $escala;
                $dias = $diasPorEscala[intval($escala["esca_nb_id"])] ?? [];
                $funcionario["_escala_dias"] = $dias;
                $funcionario["_horario"] = esci_horario_cadastro($dias);
            }
        }
        unset($funcionario);

        return $funcionarios;
    }
}

if (!function_exists('esci_integracao_resumo')) {
    /**
     * Cruza funções do cenário com funcionários cadastrados.
     * Retorna também os funcionários já carregados para reaproveitar na tela.
     */
    function esci_integracao_resumo(int $cenarioId, ?array $funcoes = null, ?array $funcionarios = null): array
    {
        if ($funcoes === null) {
            $funcoes = esci_funcoes($cenarioId);
        }
        if ($funcionarios === null) {
            $funcionarios = esci_funcionarios_cadastro($cenarioId);
        }

        $porFuncao = [];
        foreach ($funcoes as $funcao) {
            $fid = intval($funcao["esci_nb_id"]);
            $porFuncao[$fid] = [
                "funcao" => $funcao,
                "funcionarios" => [],
                "total" => 0,
            ];
        }

        $compativeis = [];
        foreach ($funcionarios as $indice => $funcionario) {
            foreach ($funcoes as $funcao) {
                $fid = intval($funcao["esci_nb_id"]);
                if (!esci_funcionario_compativel($funcao, $funcionario)) {
                    continue;
                }
                $porFuncao[$fid]["funcionarios"][] = $funcionario;
                $porFuncao[$fid]["total"]++;
                $funcionarios[$indice]["_funcoes"][$fid] = true;
                $compativeis[intval($funcionario["enti_nb_id"])] = true;
            }
        }

        /* Motoristas seguem o mesmo fluxo dos demais: ficam elegíveis ao modo
           de cadastro e entram na integração quando o cargo/ocupação combina.
           A contagem de motoristas permanece apenas informativa. */
        $funcionariosElegiveis = $funcionarios;
        $totalMotoristas = 0;
        foreach ($funcionarios as $funcionario) {
            if (esci_funcionario_motorista($funcionario)) {
                $totalMotoristas++;
            }
        }

        $motivo = "";
        if (empty($funcoes)) {
            $motivo = "Cadastre as funções do cenário para cruzar com o cadastro.";
        } elseif (empty($funcionarios)) {
            $motivo = "Não há funcionário ativo na empresa deste cenário com usuário ativo.";
        } elseif (empty($compativeis)) {
            $motivo = "Há " . count($funcionarios) . " funcionário(s) ativo(s), mas nenhum tem Ocupação/Cargo compatível com as funções do cenário.";
        }

        return [
            "funcionarios" => $funcionarios,
            "por_funcao" => $porFuncao,
            "total_cadastro" => count($funcionarios),
            "compativeis" => count($compativeis),
            "disponivel" => count($compativeis) > 0,
            "motoristas" => $totalMotoristas,
            "elegiveis_5x2" => count($funcionariosElegiveis),
            "funcionarios_elegiveis" => $funcionariosElegiveis,
            "motivo" => $motivo,
        ];
    }
}

if (!function_exists('esci_distancia_horario')) {
    function esci_distancia_horario($a, $b): int
    {
        $a = max(0, min(1439, intval($a)));
        $b = max(0, min(1439, intval($b)));
        $dif = abs($a - $b);
        return min($dif, 1440 - $dif);
    }
}

if (!function_exists('esci_proposta_slots')) {
    /**
     * Expande os turnos agregados da proposta em vagas físicas.
     * 12x36 gera duas equipes (A/B) por vaga.
     */
    function esci_proposta_slots(array $turnos, array $funcoes): array
    {
        $funcoesPorId = [];
        foreach ($funcoes as $funcao) {
            $funcoesPorId[intval($funcao["esci_nb_id"])] = $funcao;
        }

        $slots = [];
        foreach ($turnos as $turno) {
            $fid = intval($turno["esci_nb_funcao"]);
            $funcao = $funcoesPorId[$fid] ?? [
                "esci_nb_id" => $fid,
                "esci_tx_nome" => strval($turno["esci_tx_funcao"] ?? "Função"),
                "esci_tx_cargo" => "",
            ];
            $detalhe = esci_decode_json($turno["esci_tx_detalhe"] ?? "{}", []);
            $dias = array_values(array_filter(
                array_map("intval", explode(",", strval($turno["esci_tx_dias"] ?? ""))),
                function ($dia) {
                    return $dia >= 0 && $dia <= 6;
                }
            ));
            $regime = strval($turno["esci_tx_regime"] ?? "");

            $baseSlot = [
                "funcao_id" => $fid,
                "funcao" => $funcao,
                "turno" => $turno,
                "regime" => $regime,
                "codigo" => strval($turno["esci_tx_codigoPadrao"] ?? ""),
                "inicio" => intval($turno["esci_nb_inicioMin"]),
                "fim" => intval($turno["esci_nb_fimMin"]),
                "intervalo" => max(0, min(240, intval($detalhe["intervalo"] ?? 0))),
                "dias" => $dias,
                "equipe" => "",
                "equipe_offset" => -1,
                "funcionario" => null,
            ];

            $vagas = max(1, intval($turno["esci_nb_vagas"] ?? 1));
            if ($regime === "12x36") {
                for ($v = 0; $v < $vagas; $v++) {
                    foreach (["A" => 0, "B" => 1] as $equipe => $offset) {
                        $slot = $baseSlot;
                        $slot["equipe"] = $equipe;
                        $slot["equipe_offset"] = $offset;
                        $slots[] = $slot;
                    }
                }
                continue;
            }

            $headcount = intval($turno["esci_nb_headcount"] ?? 0);
            $quantidade = $headcount > 0 ? $headcount : $vagas;
            for ($i = 0; $i < $quantidade; $i++) {
                $slots[] = $baseSlot;
            }
        }

        return $slots;
    }
}

if (!function_exists('esci_atribuir_funcionarios')) {
    /**
     * Reserva funcionários reais para as vagas da proposta. Cada funcionário
     * aparece uma única vez. Quando há mais funcionários do que vagas, escolhe
     * primeiro os de horário mais próximo do turno sugerido.
     */
    function esci_atribuir_funcionarios(array $slots, array $resumo, array $funcoes, bool $usarCadastro): array
    {
        if (!$usarCadastro || empty($slots) || empty($resumo["funcionarios"])) {
            return $slots;
        }

        $slotsPorFuncao = [];
        foreach ($slots as $indice => $slot) {
            $slotsPorFuncao[intval($slot["funcao_id"])][] = $indice;
        }

        $usados = [];
        foreach ($funcoes as $funcao) {
            $fid = intval($funcao["esci_nb_id"]);
            if (empty($slotsPorFuncao[$fid])) {
                continue;
            }

            $candidatos = [];
            foreach ($resumo["funcionarios"] as $indiceFunc => $funcionario) {
                if (isset($usados[intval($funcionario["enti_nb_id"])])) {
                    continue;
                }
                if (!esci_funcionario_compativel($funcao, $funcionario)) {
                    continue;
                }
                $candidatos[$indiceFunc] = $funcionario;
            }

            if (empty($candidatos)) {
                continue;
            }

            $indicesSlots = $slotsPorFuncao[$fid];
            while (!empty($indicesSlots) && !empty($candidatos)) {
                $melhorSlot = null;
                $melhorFunc = null;
                $melhorScore = null;

                foreach ($indicesSlots as $indiceSlot) {
                    $slot = $slots[$indiceSlot];
                    foreach ($candidatos as $indiceFunc => $funcionario) {
                        $score = 5000.0;
                        $horario = $funcionario["_horario"] ?? null;
                        if (is_array($horario)) {
                            $inicioCad = esci_time_to_min($horario["inicio"] ?? "", 0);
                            $fimCad = esci_time_to_min($horario["fim"] ?? "", 0);
                            $score = (esci_distancia_horario($slot["inicio"], $inicioCad) * 2.0)
                                + esci_distancia_horario($slot["fim"], $fimCad);
                        }
                        if ($melhorScore === null || $score < $melhorScore) {
                            $melhorScore = $score;
                            $melhorSlot = $indiceSlot;
                            $melhorFunc = $indiceFunc;
                        }
                    }
                }

                if ($melhorSlot === null || $melhorFunc === null) {
                    break;
                }

                $slots[$melhorSlot]["funcionario"] = $candidatos[$melhorFunc];
                $usados[intval($candidatos[$melhorFunc]["enti_nb_id"])] = true;
                unset($candidatos[$melhorFunc]);

                $indicesSlots = array_values(array_filter($indicesSlots, function ($indice) use ($melhorSlot) {
                    return $indice !== $melhorSlot;
                }));
            }
        }

        return $slots;
    }
}

if (!function_exists('esci_duracao_presenca_min')) {
    function esci_duracao_presenca_min($inicio, $fim): int
    {
        $inicio = max(0, min(1440, intval($inicio)));
        $fim = max(0, min(1440, intval($fim)));
        if ($inicio === $fim) {
            return 0;
        }
        $duracao = $fim - $inicio;
        if ($duracao < 0) {
            $duracao += 1440;
        }
        return $duracao;
    }
}

if (!function_exists('esci_min_para_hhmm')) {
    function esci_min_para_hhmm($minutos): string
    {
        $minutos = max(0, intval(round(floatval($minutos))));
        return sprintf("%02d:%02d", intdiv($minutos, 60), $minutos % 60);
    }
}

if (!function_exists('esci_trabalha_no_dia')) {
    function esci_trabalha_no_dia(array $slot, string $data, string $inicioCenario): bool
    {
        // Não monta escala antes do início do cenário.
        if ($data < $inicioCenario) {
            return false;
        }
        if (strval($slot["regime"] ?? "") === "12x36") {
            $inicio = new DateTime($inicioCenario);
            $dia = new DateTime($data);
            $diff = intval($inicio->diff($dia)->format("%r%a"));
            $paridade = (($diff % 2) + 2) % 2;
            return $paridade === intval($slot["equipe_offset"] ?? 0);
        }

        $diaSemana = intval(date("w", strtotime($data)));
        return in_array($diaSemana, $slot["dias"] ?? [], true);
    }
}

if (!function_exists('esci_ajustar_domingos_feminino')) {
    /**
     * Aplica a folga quinzenal de domingo (CLT art. 386). A cada dois
     * domingos, no mínimo um é de descanso. O ajuste considera o domingo
     * anterior ao mês para manter o rodízio entre meses.
     *
     * @param array $trabalha  date => bool (trabalho real, já sem férias/abono)
     * @param array $datas     todas as datas do mês no formato Y-m-d
     * @return array{trabalha: array, ajustes: array}
     */
    function esci_ajustar_domingos_feminino(array $trabalha, array $datas, string $inicioCenario, array $slot): array
    {
        $ajustes = [];
        if (empty($datas)) {
            return ["trabalha" => $trabalha, "ajustes" => $ajustes];
        }

        $domingos = [];
        foreach ($datas as $data) {
            if (intval(date("w", strtotime($data))) === 0) {
                $domingos[] = $data;
            }
        }
        if (empty($domingos)) {
            return ["trabalha" => $trabalha, "ajustes" => $ajustes];
        }

        $primeiro = new DateTime($datas[0]);
        $diaSemanaPrimeiro = intval($primeiro->format("w"));
        $diasAtras = $diaSemanaPrimeiro === 0 ? 7 : $diaSemanaPrimeiro;
        $domingoAnterior = (clone $primeiro)->modify("-" . $diasAtras . " days")->format("Y-m-d");
        $trabalhouAnterior = esci_trabalha_no_dia($slot, $domingoAnterior, $inicioCenario);

        foreach ($domingos as $domingo) {
            $trabalhaDomingo = !empty($trabalha[$domingo]);
            if ($trabalhaDomingo && $trabalhouAnterior) {
                $trabalha[$domingo] = false;
                $ajustes[$domingo] = true;
                $trabalhouAnterior = false;
            } else {
                $trabalhouAnterior = $trabalhaDomingo;
            }
        }

        return ["trabalha" => $trabalha, "ajustes" => $ajustes];
    }
}

if (!function_exists('esci_escala_cadastro_trabalha_no_dia')) {
    /**
     * Lê o ciclo de escala já cadastrado (escala/escala_dia) para saber se o
     * funcionário trabalha em uma data. Serve apenas para descobrir as folgas
     * atuais antes de converter para 5x2.
     */
    function esci_escala_cadastro_trabalha_no_dia(array $funcionario, string $data): bool
    {
        $escala = $funcionario["_escala"] ?? null;
        $dias = $funcionario["_escala_dias"] ?? [];
        if (!$escala || empty($dias)) {
            return false;
        }
        $periodicidade = intval($escala["esca_nb_periodicidade"] ?? 0);
        $dataInicio = trim(strval($escala["esca_tx_dataInicio"] ?? ""));
        if ($periodicidade <= 0 || $dataInicio === "" || strtotime($dataInicio) === false) {
            return false;
        }
        $inicio = new DateTime($dataInicio);
        $dia = new DateTime($data);
        $diff = intval($inicio->diff($dia)->format("%r%a"));
        $mod = (($diff % $periodicidade) + $periodicidade) % $periodicidade;
        $diaCiclo = $mod + 1;

        foreach ($dias as $linha) {
            if (intval($linha["esca_nb_numeroDia"] ?? 0) !== $diaCiclo) {
                continue;
            }
            // Jornada definida sem horário fixo (esca_tx_jornadaPrevista):
            // o dia é trabalhado quando a jornada prevista é maior que zero.
            $jornadaPrevista = trim(strval($linha["esca_tx_jornadaPrevista"] ?? ""));
            if ($jornadaPrevista !== "") {
                return substr($jornadaPrevista, 0, 5) !== "00:00" && substr($jornadaPrevista, 0, 4) !== "0:00";
            }
            $horaInicio = trim(strval($linha["esca_tx_horaInicio"] ?? ""));
            $horaFim = trim(strval($linha["esca_tx_horaFim"] ?? ""));
            return $horaInicio !== ""
                && $horaFim !== ""
                && !($horaInicio === "00:00" && $horaFim === "00:00");
        }

        return false;
    }
}

if (!function_exists('esci_ajustar_horario_janela')) {
    /**
     * Mantém o horário se ele cabe no funcionamento; se não cabe (ex.: turno
     * noturno 23–08 numa operação 05–22), desloca o turno para dentro da
     * janela preservando a presença e o intervalo.
     */
    function esci_ajustar_horario_janela(int $inicio, int $fim, int $intervalo, array $dias, array $janelas): array
    {
        $inicio = (($inicio % 1440) + 1440) % 1440;
        $fim = (($fim % 1440) + 1440) % 1440;
        $presencaMin = esci_duracao_presenca_min($inicio, $fim);
        if ($presencaMin <= 0) {
            return ["inicio" => $inicio, "fim" => $fim, "intervalo" => $intervalo, "ajustado" => false];
        }
        $presencaHoras = $presencaMin / 60.0;
        if (empty($janelas) || empty($dias) || esci_turno_cabe_janela($dias, $inicio, $presencaHoras, $janelas)) {
            return ["inicio" => $inicio, "fim" => $fim, "intervalo" => $intervalo, "ajustado" => false];
        }

        $starts = esci_horarios_inicio_candidatos($janelas, $presencaHoras, []);
        $viaveis = [];
        foreach ($starts as $inicioCandidato) {
            if (esci_turno_cabe_janela($dias, $inicioCandidato, $presencaHoras, $janelas)) {
                $viaveis[] = intval($inicioCandidato);
            }
        }
        $melhor = null;
        if (!empty($viaveis)) {
            $minimo = min($viaveis);
            $maximo = max($viaveis);
            // Prefere "empurrar" o turno para o limite mais próximo da janela
            // (ex.: 23–08 vira 13–22 numa operação 05–22).
            $alvo = max($minimo, min($maximo, $inicio));
            if (esci_turno_cabe_janela($dias, $alvo, $presencaHoras, $janelas)) {
                $melhor = $alvo;
            } else {
                $melhorDist = PHP_INT_MAX;
                foreach ($viaveis as $viavel) {
                    $dist = esci_distancia_horario($viavel, $inicio);
                    if ($dist < $melhorDist || ($dist === $melhorDist && $viavel > $melhor)) {
                        $melhorDist = $dist;
                        $melhor = $viavel;
                    }
                }
            }
        }
        if ($melhor === null) {
            return ["inicio" => $inicio, "fim" => $fim, "intervalo" => $intervalo, "ajustado" => false, "sem_encaixe" => true];
        }

        return [
            "inicio" => $melhor,
            "fim" => ($melhor + $presencaMin) % 1440,
            "intervalo" => $intervalo,
            "ajustado" => true,
        ];
    }
}

if (!function_exists('esci_horario_base_5x2')) {
    /**
     * Horário bruto do funcionário antes de encaixar no funcionamento:
     * cadastro (ou turno padrão) já com o ajuste opcional de 8h24.
     */
    function esci_horario_base_5x2(array $funcionario, ?array $cenario = null): array
    {
        // Base 42h + acordo para 8h24: o 5x2 do cadastro também passa a usar
        // 8h24/dia a partir de 16/12/2026, mesmo que o cadastro tenha 8h/dia.
        $forcar8h24 = false;
        if ($cenario) {
            $dataInicio = strval($cenario["esci_dt_inicio"] ?? date("Y-m-d"));
            $baseEfetiva = esci_base_jornada_efetiva(
                $cenario["esci_tx_baseJornada"] ?? "auto",
                $cenario["esci_nb_jornada"] ?? 42,
                $dataInicio
            );
            $base8h24 = strval($cenario["esci_tx_base8h24"] ?? "nenhuma");
            $forcar8h24 = $baseEfetiva === "42"
                && $base8h24 !== "nenhuma"
                && $dataInicio >= "2026-12-16";
        }

        if (!empty($funcionario["_horario"])) {
            $horario = $funcionario["_horario"];
            $inicio = esci_time_to_min($horario["inicio"] ?? "", 480);
            $fimHorario = esci_time_to_min($horario["fim"] ?? "", 1020);
            $intervalo = max(0, min(240, esci_time_to_min($horario["intervalo"] ?? "00:00", 0)));
            if ($forcar8h24) {
                $presenca = 504 + $intervalo;
                $fim = ($inicio + $presenca) % 1440;
                $origem = "ajustado_8h24";
            } else {
                $fim = $fimHorario;
                $origem = "cadastro";
            }
        } else {
            $jornada = esci_time_to_min($funcionario["enti_tx_jornadaSemanal"] ?? "", 0);
            if ($jornada <= 0) {
                foreach (($funcionario["_escala_dias"] ?? []) as $diaEscala) {
                    $jornadaDiaEscala = trim(strval($diaEscala["esca_tx_jornadaPrevista"] ?? ""));
                    if ($jornadaDiaEscala !== "" && $jornadaDiaEscala !== "00:00") {
                        $jornada = esci_time_to_min($jornadaDiaEscala, 0);
                        if ($jornada > 0) {
                            break;
                        }
                    }
                }
            }
            if ($jornada <= 0) {
                $jornada = 480;
            }
            $ajustou8h24 = $forcar8h24;
            if ($ajustou8h24) {
                $jornada = 504;
            }
            $turno = strtolower(trim(strval($funcionario["cad_param_turno"] ?? "")));
            $inicios = ["m" => 360, "t" => 780, "n" => 1320, "d" => 480];
            $inicio = $inicios[$turno] ?? 480;
            $intervalo = $jornada >= 360 ? 60 : 15;
            $presenca = $jornada + $intervalo;
            $fim = ($inicio + $presenca) % 1440;
            $origem = $ajustou8h24 ? "ajustado_8h24" : "padrao";
        }

        return [
            "inicio" => $inicio,
            "fim" => $fim,
            "intervalo" => $intervalo,
            "origem" => $origem,
        ];
    }
}

if (!function_exists('esci_horario_padrao_5x2')) {
    /**
     * Horário de trabalho para o modo cadastro. Usa o horário já cadastrado;
     * se não existir, monta um turno padrão a partir da jornada diária.
     * Com base 42h + acordo para 8h24, ajusta a jornada efetiva para 8h24/dia.
     * O turno sempre é encaixado no funcionamento (operação + janela da função).
     */
    function esci_horario_padrao_5x2(
        array $funcionario,
        ?array $cenario = null,
        ?array $operacao = null,
        ?array $funcao = null,
        array $diasTrabalho = []
    ): array {
        $base = esci_horario_base_5x2($funcionario, $cenario);
        $inicio = intval($base["inicio"]);
        $fim = intval($base["fim"]);
        $intervalo = intval($base["intervalo"]);
        $origem = strval($base["origem"]);

        if ($operacao !== null) {
            $janelas = esci_janela_operacao_funcao($operacao, $funcao);
            $diasAvaliados = $diasTrabalho;
            if (empty($diasAvaliados)) {
                foreach ($janelas as $dia => $janela) {
                    if ($janela) {
                        $diasAvaliados[] = intval($dia);
                    }
                }
            }
            if (!empty($diasAvaliados) && !empty($janelas)) {
                $ajuste = esci_ajustar_horario_janela($inicio, $fim, $intervalo, $diasAvaliados, $janelas);
                if (!empty($ajuste["ajustado"])) {
                    $inicio = intval($ajuste["inicio"]);
                    $fim = intval($ajuste["fim"]);
                    if ($origem === "cadastro" || $origem === "padrao") {
                        $origem = "ajustado_operacao";
                    }
                }
            }
        }

        return [
            "inicio" => $inicio,
            "fim" => $fim,
            "intervalo" => $intervalo,
            "origem" => $origem,
        ];
    }
}

if (!function_exists('esci_off_dias_preferidos')) {
    /**
     * Descobre as folgas atuais do funcionário na semana de referência.
     * Retorna 0, 1 ou 2 dias; [] quando o ciclo não permite inferir (12x36).
     */
    function esci_off_dias_preferidos(array $funcionario, string $dataReferencia): array
    {
        $escala = $funcionario["_escala"] ?? null;
        $horario = $funcionario["_horario"] ?? null;
        if (!$escala || empty($funcionario["_escala_dias"] ?? [])) {
            // Jornada administrativa/por dia: 5x2 clássico, sábado e domingo.
            return [0, 6];
        }

        $ref = new DateTime($dataReferencia);
        $diaSemana = intval($ref->format("w"));
        $segunda = (clone $ref)->modify("-" . (($diaSemana + 6) % 7) . " days");
        $off = [];
        for ($i = 0; $i < 7; $i++) {
            $dia = (clone $segunda)->modify("+" . $i . " days");
            if (!esci_escala_cadastro_trabalha_no_dia($funcionario, $dia->format("Y-m-d"))) {
                $off[intval($dia->format("w"))] = true;
            }
        }
        $off = array_keys($off);
        sort($off);

        // 5x2 atual (2 folgas) e 6x1/5x1 (1 folga) preservam a preferência.
        if (count($off) === 1 || count($off) === 2) {
            return $off;
        }

        // 12x36 ou ciclos com 3+ folgas: deixa o balanceamento do grupo
        // escolher as duas folgas semanais.
        return [];
    }
}

if (!function_exists('esci_melhor_dia_folga')) {
    /**
     * Escolhe o dia com menos folgas já atribuídas no grupo. Em empate,
     * prioriza sábado/domingo para formar pares de descanso.
     */
    function esci_melhor_dia_folga(array $contagem, array $excluir = []): int
    {
        $prioridade = [6, 0, 5, 1, 4, 2, 3];
        $melhor = null;
        $melhorQtd = null;
        $melhorOrdem = null;
        foreach ($prioridade as $ordem => $dia) {
            if (in_array($dia, $excluir, true)) {
                continue;
            }
            $qtd = intval($contagem[$dia] ?? 0);
            if ($melhor === null || $qtd < $melhorQtd || ($qtd === $melhorQtd && $ordem < $melhorOrdem)) {
                $melhor = $dia;
                $melhorQtd = $qtd;
                $melhorOrdem = $ordem;
            }
        }
        return $melhor === null ? 0 : $melhor;
    }
}

if (!function_exists('esci_mes_label')) {
    function esci_mes_label(string $mes): string
    {
        $meses = [
            1 => "Janeiro", 2 => "Fevereiro", 3 => "Março", 4 => "Abril",
            5 => "Maio", 6 => "Junho", 7 => "Julho", 8 => "Agosto",
            9 => "Setembro", 10 => "Outubro", 11 => "Novembro", 12 => "Dezembro",
        ];
        $dt = DateTime::createFromFormat("Y-m-d", $mes . "-01");
        if (!$dt) {
            return $mes;
        }
        return $meses[intval($dt->format("n"))] . "/" . $dt->format("Y");
    }
}

if (!function_exists('esci_montar_escala_mensal')) {
    /**
     * Monta a escala mensal completa. Primeiro usa funcionários reais
     * compatíveis; se faltarem pessoas para o headcount sugerido, completa
     * com nomes fictícios.
     */
    function esci_montar_escala_mensal(
        array $cenario,
        array $funcoes,
        array $turnos,
        string $mes,
        bool $usarCadastro,
        ?array $funcionarios = null,
        ?array $slotsProntos = null,
        ?array $operacao = null
    ): array {
        if ($operacao === null) {
            $operacao = esci_operacao(intval($cenario["esci_nb_id"] ?? 0));
        }
        $funcoesPorId = [];
        foreach ($funcoes as $funcaoItem) {
            $funcoesPorId[intval($funcaoItem["esci_nb_id"])] = $funcaoItem;
        }
        $inicioMes = DateTime::createFromFormat("Y-m-d", $mes . "-01");
        if (!$inicioMes) {
            $inicioMes = new DateTime(date("Y-m-01"));
            $mes = $inicioMes->format("Y-m");
        }
        $fimMes = (clone $inicioMes)->modify("last day of this month");

        $datas = [];
        $diasInfo = [];
        $semanaLabel = ["DOM", "SEG", "TER", "QUA", "QUI", "SEX", "SÁB"];
        for ($dt = clone $inicioMes; $dt <= $fimMes; $dt->modify("+1 day")) {
            $data = $dt->format("Y-m-d");
            $datas[] = $data;
            $diasInfo[] = [
                "data" => $data,
                "dia" => intval($dt->format("d")),
                "semana" => intval($dt->format("w")),
                "semana_label" => $semanaLabel[intval($dt->format("w"))],
                "domingo" => intval($dt->format("w")) === 0,
                "feriado" => false,
                "feriado_nome" => "",
            ];
        }

        $feriados = [];
        $rsFer = query(
            "SELECT feri_tx_data, feri_tx_nome FROM feriado
              WHERE feri_tx_status = 'ativo'
                AND feri_tx_data BETWEEN ? AND ?",
            "ss",
            [$inicioMes->format("Y-m-d"), $fimMes->format("Y-m-d")]
        );
        while ($rsFer && ($fer = mysqli_fetch_assoc($rsFer))) {
            $feriados[strval($fer["feri_tx_data"])] = strval($fer["feri_tx_nome"]);
        }
        foreach ($diasInfo as &$diaInfo) {
            if (isset($feriados[$diaInfo["data"]])) {
                $diaInfo["feriado"] = true;
                $diaInfo["feriado_nome"] = $feriados[$diaInfo["data"]];
            }
        }
        unset($diaInfo);

        if ($slotsProntos !== null) {
            $slots = $slotsProntos;
        } else {
            $slots = esci_proposta_slots($turnos, $funcoes);
            $resumoIntegracao = esci_integracao_resumo(
                intval($cenario["esci_nb_id"] ?? 0),
                $funcoes,
                $funcionarios
            );
            $slots = esci_atribuir_funcionarios($slots, $resumoIntegracao, $funcoes, $usarCadastro);
        }

        // Férias e abonos só existem para funcionários reais.
        $idsEntidades = [];
        $matriculas = [];
        foreach ($slots as $slot) {
            $funcionario = $slot["funcionario"] ?? null;
            if (!$funcionario) {
                continue;
            }
            $idsEntidades[intval($funcionario["enti_nb_id"])] = true;
            $matricula = trim(strval($funcionario["enti_tx_matricula"] ?? ""));
            if ($matricula !== "") {
                $matriculas[$matricula] = true;
            }
        }

        $feriasPorEntidade = [];
        if (!empty($idsEntidades)) {
            $inIds = implode(",", array_map("intval", array_keys($idsEntidades)));
            $rsFerias = query(
                "SELECT feri_nb_entidade, feri_tx_dataInicio, feri_tx_dataFim
                   FROM ferias
                  WHERE feri_tx_status = 'ativo'
                    AND feri_nb_entidade IN ($inIds)
                    AND feri_tx_dataInicio <= ?
                    AND feri_tx_dataFim >= ?",
                "ss",
                [$fimMes->format("Y-m-d"), $inicioMes->format("Y-m-d")]
            );
            while ($rsFerias && ($fer = mysqli_fetch_assoc($rsFerias))) {
                $feriasPorEntidade[intval($fer["feri_nb_entidade"])][] = $fer;
            }
        }

        $abonosPorMatricula = [];
        if (!empty($matriculas)) {
            $listaMatriculas = [];
            foreach (array_keys($matriculas) as $matricula) {
                $listaMatriculas[] = "'" . mysqli_real_escape_string($GLOBALS["conn"], $matricula) . "'";
            }
            $rsAbonos = query(
                "SELECT abono.abon_tx_matricula, abono.abon_tx_data, abono.abon_tx_abono,
                        motivo.moti_tx_nome
                   FROM abono
                   LEFT JOIN motivo ON motivo.moti_nb_id = abono.abon_nb_motivo
                  WHERE abono.abon_tx_status = 'ativo'
                    AND abono.abon_tx_matricula IN (" . implode(",", $listaMatriculas) . ")
                    AND abono.abon_tx_data BETWEEN ? AND ?
                  ORDER BY abono.abon_nb_id DESC",
                "ss",
                [$inicioMes->format("Y-m-d"), $fimMes->format("Y-m-d")]
            );
            while ($rsAbonos && ($abono = mysqli_fetch_assoc($rsAbonos))) {
                $abonosPorMatricula[strval($abono["abon_tx_matricula"])][strval($abono["abon_tx_data"])] = $abono;
            }
        }

        $inicioCenario = strval($cenario["esci_dt_inicio"] ?? $inicioMes->format("Y-m-d"));
        $porFuncao = [];
        $totalPessoas = 0;
        $totalReais = 0;
        $totalFicticios = 0;
        $totalHorasMin = 0;
        $totalDomingosTrabalhados = 0;
        $totalAjustesQuinzenais = 0;
        $sequenciaFicticia = [];

        foreach ($funcoes as $funcao) {
            $fid = intval($funcao["esci_nb_id"]);
            $slotsFuncao = [];
            foreach ($slots as $slot) {
                if (intval($slot["funcao_id"]) === $fid) {
                    $slotsFuncao[] = $slot;
                }
            }
            if (empty($slotsFuncao)) {
                continue;
            }

            $pessoas = [];
            foreach ($slotsFuncao as $slot) {
                $funcionario = $slot["funcionario"] ?? null;
                $inicio = intval($slot["inicio"]);
                $fim = intval($slot["fim"]);
                $intervalo = intval($slot["intervalo"]);
                $origemHorario = strval($slot["origem_horario"] ?? "sugerido");

                if ($funcionario && !empty($funcionario["_horario"])) {
                    $horario = $funcionario["_horario"];
                    $inicioCad = esci_time_to_min($horario["inicio"] ?? "", $inicio);
                    $fimCad = esci_time_to_min($horario["fim"] ?? "", $fim);
                    $intervaloCad = esci_time_to_min($horario["intervalo"] ?? "", -1);
                    $intervaloNovo = $intervaloCad >= 0 ? min(240, $intervaloCad) : $intervalo;
                    $funcaoJanela = $funcoesPorId[$fid] ?? ($slot["funcao"] ?? null);
                    $janelas = esci_janela_operacao_funcao($operacao, $funcaoJanela);
                    $diasSlot = $slot["dias"] ?? [];
                    if (strval($slot["regime"] ?? "") === "12x36") {
                        $diasSlot = [0, 1, 2, 3, 4, 5, 6];
                    }
                    $ajusteHorario = esci_ajustar_horario_janela($inicioCad, $fimCad, $intervaloNovo, $diasSlot, $janelas);
                    if (!empty($ajusteHorario["ajustado"])) {
                        $inicio = intval($ajusteHorario["inicio"]);
                        $fim = intval($ajusteHorario["fim"]);
                        $intervalo = $intervaloNovo;
                        if ($origemHorario !== "ajustado_8h24") {
                            $origemHorario = "ajustado_operacao";
                        }
                    } else {
                        $inicio = $inicioCad;
                        $fim = $fimCad;
                        $intervalo = $intervaloNovo;
                        if (!in_array($origemHorario, ["cadastro", "ajustado_8h24", "ajustado_operacao", "padrao"], true)) {
                            $origemHorario = "cadastro";
                        }
                    }
                }

                if ($funcionario) {
                    $nome = strval($funcionario["enti_tx_nome"] ?? "Funcionário");
                    $tipoPessoa = "cadastro";
                    $matricula = strval($funcionario["enti_tx_matricula"] ?? "");
                    $sexo = strval($funcionario["enti_tx_sexo"] ?? "");
                    $entidadeId = intval($funcionario["enti_nb_id"] ?? 0);
                    $totalReais++;
                } else {
                    if (!isset($sequenciaFicticia[$fid])) {
                        $sequenciaFicticia[$fid] = 0;
                    }
                    $sequenciaFicticia[$fid]++;
                    $nome = "Fictício " . str_pad(strval($sequenciaFicticia[$fid]), 2, "0", STR_PAD_LEFT);
                    $tipoPessoa = "ficticio";
                    $matricula = "";
                    $sexo = "";
                    $entidadeId = 0;
                    $totalFicticios++;
                }

                $trabalha = [];
                foreach ($datas as $data) {
                    $trabalha[$data] = esci_trabalha_no_dia($slot, $data, $inicioCenario);
                }

                $tipos = [];
                foreach ($datas as $data) {
                    $tipos[$data] = !empty($trabalha[$data]) ? "trabalho" : "folga";
                }

                if ($funcionario) {
                    $ferias = $feriasPorEntidade[$entidadeId] ?? [];
                    foreach ($ferias as $periodo) {
                        foreach ($datas as $data) {
                            if ($data >= strval($periodo["feri_tx_dataInicio"]) && $data <= strval($periodo["feri_tx_dataFim"])) {
                                $tipos[$data] = "ferias";
                                $trabalha[$data] = false;
                            }
                        }
                    }

                    $matriculaAtual = strval($funcionario["enti_tx_matricula"] ?? "");
                    foreach ($datas as $data) {
                        if ($tipos[$data] === "ferias") {
                            continue;
                        }
                        if (isset($abonosPorMatricula[$matriculaAtual][$data])) {
                            $tipos[$data] = "abono";
                            $trabalha[$data] = false;
                        }
                    }

                    if (esci_sexo_feminino($sexo)) {
                        $ajuste = esci_ajustar_domingos_feminino($trabalha, $datas, $inicioCenario, $slot);
                        $trabalha = $ajuste["trabalha"];
                        foreach ($ajuste["ajustes"] as $data => $ajustado) {
                            if ($ajustado) {
                                $tipos[$data] = "folga_quinzenal";
                                $totalAjustesQuinzenais++;
                            }
                        }
                    }
                }

                $celulas = [];
                $horasMin = 0;
                $domingosTrabalhados = 0;
                $domingosFolga = 0;
                $presenca = esci_duracao_presenca_min($inicio, $fim);
                $efetiva = max(0, $presenca - $intervalo);
                $horarioTexto = esci_min_to_time($inicio) . "–" . esci_min_to_time($fim);

                foreach ($diasInfo as $diaInfo) {
                    $data = $diaInfo["data"];
                    $tipo = $tipos[$data] ?? "folga";
                    $observacao = "";
                    if ($tipo === "trabalho") {
                        $horasMin += $efetiva;
                        if ($diaInfo["domingo"]) {
                            $domingosTrabalhados++;
                        }
                    } elseif ($tipo === "folga_quinzenal") {
                        $observacao = "Folga quinzenal de domingo (CLT art. 386)";
                    } elseif ($tipo === "ferias") {
                        $observacao = "Férias";
                    } elseif ($tipo === "abono") {
                        $abono = $abonosPorMatricula[$matricula][$data] ?? null;
                        $detalhes = [];
                        if ($abono && !empty($abono["abon_tx_abono"])) {
                            $detalhes[] = "Abono: " . substr(strval($abono["abon_tx_abono"]), 0, 5);
                        }
                        if ($abono && !empty($abono["moti_tx_nome"])) {
                            $detalhes[] = "Motivo: " . strval($abono["moti_tx_nome"]);
                        }
                        $observacao = implode(" | ", $detalhes);
                    }
                    if ($diaInfo["feriado"]) {
                        $observacao = trim($observacao . " | Feriado: " . $diaInfo["feriado_nome"], " |");
                    }
                    if ($diaInfo["domingo"] && $tipo !== "trabalho" && $tipo !== "folga_quinzenal") {
                        $domingosFolga++;
                    }

                    $celulas[$data] = [
                        "tipo" => $tipo,
                        "inicio" => $inicio,
                        "fim" => $fim,
                        "horario" => $horarioTexto,
                        "observacao" => $observacao,
                    ];
                }

                $pessoas[] = [
                    "nome" => $nome,
                    "matricula" => $matricula,
                    "tipo" => $tipoPessoa,
                    "sexo" => $sexo,
                    "entidade_id" => $entidadeId,
                    "regime" => strval($slot["regime"]),
                    "equipe" => strval($slot["equipe"]),
                    "inicio" => $inicio,
                    "fim" => $fim,
                    "intervalo" => $intervalo,
                    "horario" => $horarioTexto,
                    "origem_horario" => $origemHorario,
                    "horas_min" => $horasMin,
                    "domingos_trabalhados" => $domingosTrabalhados,
                    "domingos_folga" => $domingosFolga,
                    "celulas" => $celulas,
                ];

                $totalPessoas++;
                $totalHorasMin += $horasMin;
                $totalDomingosTrabalhados += $domingosTrabalhados;
            }

            $porFuncao[$fid] = [
                "funcao" => $funcao,
                "titulo" => strval($funcao["_titulo"] ?? ""),
                "pessoas" => $pessoas,
            ];
        }

        return [
            "modo" => $slotsProntos === null ? "proposta" : "cadastro",
            "mes" => $mes,
            "mes_label" => esci_mes_label($mes),
            "inicio" => $inicioMes->format("Y-m-d"),
            "fim" => $fimMes->format("Y-m-d"),
            "datas" => $datas,
            "dias" => $diasInfo,
            "feriados" => $feriados,
            "funcoes" => $porFuncao,
            "resumo" => [
                "pessoas" => $totalPessoas,
                "reais" => $totalReais,
                "ficticios" => $totalFicticios,
                "horas_min" => $totalHorasMin,
                "domingos_trabalhados" => $totalDomingosTrabalhados,
                "ajustes_quinzenais" => $totalAjustesQuinzenais,
                "usar_cadastro" => $usarCadastro,
            ],
        ];
    }
}

if (!function_exists('esci_montar_escala_cadastro_mensal')) {
    /**
     * Modo "todo o cadastro": usa todos os funcionários ativos da empresa,
     * inclusive motoristas, e converte cada um para 5x2. Não cria fictícios e
     * não altera a quantidade de pessoas: usa exatamente quem está cadastrado.
     */
    function esci_montar_escala_cadastro_mensal(
        array $cenario,
        array $funcionarios,
        string $mes,
        ?array $resumoIntegracao = null,
        ?array $operacao = null
    ): array {
        if ($operacao === null) {
            $operacao = esci_operacao(intval($cenario["esci_nb_id"] ?? 0));
        }
        $janelasOperacao = esci_janela_operacao_funcao($operacao, null);
        $diasAbertos = [];
        $diasFechados = [];
        foreach (range(0, 6) as $diaOperacao) {
            if (!empty($janelasOperacao[$diaOperacao])) {
                $diasAbertos[] = $diaOperacao;
            } else {
                $diasFechados[] = $diaOperacao;
            }
        }
        $todos = $resumoIntegracao["funcionarios"] ?? $funcionarios;
        $motoristas = 0;
        $elegiveis = $todos;
        foreach ($todos as $funcionario) {
            if (esci_funcionario_motorista($funcionario)) {
                $motoristas++;
            }
        }

        $grupos = [];
        foreach ($elegiveis as $funcionario) {
            $setor = trim(strval($funcionario["setor_nome"] ?? ""));
            $subsetor = trim(strval($funcionario["subsetor_nome"] ?? ""));
            if ($setor === "") {
                $setor = "Sem setor";
            }
            if ($subsetor !== "") {
                $setor .= " / " . $subsetor;
            }

            $cargo = trim(esci_cargo_funcionario($funcionario));
            if ($cargo === "") {
                $cargo = trim(strval($funcionario["enti_tx_ocupacao"] ?? ""));
            }
            if ($cargo === "") {
                $cargo = "Sem cargo";
            }

            $chave = esci_norm_texto($setor) . "|" . esci_norm_texto($cargo);
            if (!isset($grupos[$chave])) {
                $grupos[$chave] = [
                    "setor" => $setor,
                    "cargo" => $cargo,
                    "funcionarios" => [],
                ];
            }
            $grupos[$chave]["funcionarios"][] = $funcionario;
        }

        usort($grupos, function ($a, $b) {
            $cmp = strcasecmp($a["setor"], $b["setor"]);
            return $cmp !== 0 ? $cmp : strcasecmp($a["cargo"], $b["cargo"]);
        });

        $funcoes = [];
        $slots = [];
        $fid = 900000;
        $dataReferencia = strval($cenario["esci_dt_inicio"] ?? date("Y-m-d"));

        foreach ($grupos as $grupo) {
            $fid++;
            $titulo = $grupo["setor"] === $grupo["cargo"]
                ? $grupo["cargo"]
                : $grupo["setor"] . " — " . $grupo["cargo"];
            $funcao = [
                "esci_nb_id" => $fid,
                "esci_tx_nome" => $grupo["cargo"],
                "esci_tx_cargo" => $grupo["setor"],
                "esci_tx_tipo" => esci_classe_funcao($grupo["cargo"], $grupo["setor"]),
                "_titulo" => $titulo,
            ];
            $funcoes[] = $funcao;

            // Dias fechados na operação são folga obrigatória. Um dia aberto
            // com janela menor que a presença do turno também não pode receber
            // esse turno (ex.: domingo 05–14 com jornada de 8h24). As duas
            // folgas do 5x2 completam com a preferência e balanceiam o grupo.
            $fechados = $diasFechados;
            $bloqueadosPorIndice = [];
            foreach ($grupo["funcionarios"] as $indice => $funcionario) {
                $bloqueados = $fechados;
                $horarioBase = esci_horario_base_5x2($funcionario, $cenario);
                $presencaBaseMin = esci_duracao_presenca_min($horarioBase["inicio"], $horarioBase["fim"]);
                foreach ($janelasOperacao as $diaJanela => $janelaOperacao) {
                    if (!$janelaOperacao) {
                        continue;
                    }
                    if (($janelaOperacao["fecha"] - $janelaOperacao["abre"]) < $presencaBaseMin) {
                        $diaJanela = intval($diaJanela);
                        if (!in_array($diaJanela, $bloqueados, true)) {
                            $bloqueados[] = $diaJanela;
                        }
                    }
                }
                sort($bloqueados);
                $bloqueadosPorIndice[$indice] = $bloqueados;
            }

            $preferidos = [];
            $contagem = array_fill(0, 7, 0);
            foreach ($grupo["funcionarios"] as $indice => $funcionario) {
                $bloqueados = $bloqueadosPorIndice[$indice] ?? $fechados;
                $opcionaisFolga = max(0, 2 - count($bloqueados));
                $preferido = esci_off_dias_preferidos($funcionario, $dataReferencia);
                $preferido = array_values(array_unique(array_map("intval", $preferido)));
                sort($preferido);
                $preferido = array_values(array_filter($preferido, function ($dia) use ($bloqueados) {
                    return !in_array($dia, $bloqueados, true);
                }));
                if (count($preferido) > $opcionaisFolga) {
                    $preferido = array_slice($preferido, 0, $opcionaisFolga);
                }
                $preferidos[$indice] = $preferido;
                foreach ($preferido as $dia) {
                    $contagem[$dia]++;
                }
            }

            // Depois completa quem tem apenas 1 folga e distribui quem não tem.
            foreach ($grupo["funcionarios"] as $indice => $funcionario) {
                $bloqueados = $bloqueadosPorIndice[$indice] ?? $fechados;
                $opcionaisFolga = max(0, 2 - count($bloqueados));
                $off = $bloqueados;
                foreach (($preferidos[$indice] ?? []) as $dia) {
                    if (!in_array($dia, $off, true)) {
                        $off[] = $dia;
                    }
                }
                $limiteFolgas = count($bloqueados) + $opcionaisFolga;
                while (count($off) < $limiteFolgas) {
                    $extra = esci_melhor_dia_folga($contagem, $off);
                    if (in_array($extra, $off, true)) {
                        break;
                    }
                    $off[] = $extra;
                    $contagem[$extra]++;
                }

                $off = array_values(array_unique($off));
                sort($off);
                $diasTrabalho = [];
                for ($dia = 0; $dia < 7; $dia++) {
                    if (in_array($dia, $diasAbertos, true) && !in_array($dia, $off, true)) {
                        $diasTrabalho[] = $dia;
                    }
                }

                $horario = esci_horario_padrao_5x2($funcionario, $cenario, $operacao, $funcao, $diasTrabalho);
                if (strval($horario["origem"]) !== "cadastro") {
                    $funcionario["_horario"] = [
                        "inicio" => esci_min_to_time($horario["inicio"]),
                        "fim" => esci_min_to_time($horario["fim"]),
                        "intervalo" => esci_min_to_time($horario["intervalo"]),
                    ];
                }
                $slots[] = [
                    "funcao_id" => $fid,
                    "funcao" => $funcao,
                    "turno" => [],
                    "regime" => "5x2",
                    "codigo" => "5X2_CADASTRO",
                    "inicio" => $horario["inicio"],
                    "fim" => $horario["fim"],
                    "intervalo" => $horario["intervalo"],
                    "dias" => $diasTrabalho,
                    "equipe" => "",
                    "equipe_offset" => -1,
                    "funcionario" => $funcionario,
                    "origem_horario" => $horario["origem"],
                ];
            }
        }

        $mensal = esci_montar_escala_mensal($cenario, $funcoes, [], $mes, false, $todos, $slots, $operacao);
        $mensal["modo"] = "cadastro";
        $mensal["resumo"]["motoristas_incluidos"] = $motoristas;
        $mensal["resumo"]["elegiveis"] = count($elegiveis);
        return $mensal;
    }
}
