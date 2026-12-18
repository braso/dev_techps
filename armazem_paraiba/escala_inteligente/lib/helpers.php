<?php
/**
 * Funções de apoio do módulo Escala Inteligente.
 * Nada aqui grava em tabelas de ponto/escala existentes.
 */

if (!function_exists('esci_e')) {
    function esci_e($valor): string
    {
        return htmlspecialchars(strval($valor ?? ''), ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('esci_asset')) {
    function esci_asset(string $arquivo): string
    {
        global $CONTEX;
        $arquivo = ltrim($arquivo, "/");
        $url = $CONTEX["path"] . "/escala_inteligente/assets/" . $arquivo;
        $local = __DIR__ . "/../assets/" . $arquivo;
        if (is_file($local)) {
            $url .= "?v=" . filemtime($local);
        }
        return $url;
    }
}

if (!function_exists('esci_flash')) {
    function esci_flash(string $mensagem, string $tipo = 'success'): void
    {
        if (!isset($_SESSION)) {
            @session_start();
        }
        $_SESSION["esci_flash"] = ["mensagem" => $mensagem, "tipo" => $tipo];
    }
}

if (!function_exists('esci_take_flash')) {
    function esci_take_flash(): ?array
    {
        if (!isset($_SESSION["esci_flash"])) {
            return null;
        }
        $flash = $_SESSION["esci_flash"];
        unset($_SESSION["esci_flash"]);
        return is_array($flash) ? $flash : null;
    }
}

if (!function_exists('esci_redirect')) {
    function esci_redirect(string $url): void
    {
        header("Location: " . $url);
        exit;
    }
}

if (!function_exists('esci_min_to_time')) {
    function esci_min_to_time($min, bool $permitir24 = true): string
    {
        $min = intval($min);
        if ($permitir24 && $min >= 1440) {
            return "24:00";
        }
        $min = max(0, min(1439, $min));
        return sprintf("%02d:%02d", intdiv($min, 60), $min % 60);
    }
}

if (!function_exists('esci_time_to_min')) {
    function esci_time_to_min($valor, int $padrao = 0): int
    {
        $valor = trim(strval($valor ?? ''));
        if ($valor === '') {
            return $padrao;
        }
        if ($valor === '24:00' || $valor === '24:00:00') {
            return 1440;
        }
        if (preg_match('/^(\d{1,2}):(\d{2})/', $valor, $m)) {
            $h = intval($m[1]);
            $i = intval($m[2]);
            if ($h === 24 && $i === 0) {
                return 1440;
            }
            return max(0, min(1439, $h * 60 + $i));
        }
        if (preg_match('/^(\d{1,2})(\d{2})$/', $valor, $m)) {
            return max(0, min(1439, intval($m[1]) * 60 + intval($m[2])));
        }
        return $padrao;
    }
}

if (!function_exists('esci_dias_semana')) {
    function esci_dias_semana(): array
    {
        return [0 => "Dom", 1 => "Seg", 2 => "Ter", 3 => "Qua", 4 => "Qui", 5 => "Sex", 6 => "Sáb"];
    }
}

if (!function_exists('esci_dias_semana_full')) {
    function esci_dias_semana_full(): array
    {
        return [0 => "Domingo", 1 => "Segunda", 2 => "Terça", 3 => "Quarta", 4 => "Quinta", 5 => "Sexta", 6 => "Sábado"];
    }
}

if (!function_exists('esci_data_br')) {
    function esci_data_br($data): string
    {
        $data = trim(strval($data ?? ''));
        if ($data === '') {
            return '—';
        }
        $ts = strtotime($data);
        return $ts ? date('d/m/Y', $ts) : $data;
    }
}

if (!function_exists('esci_limite_semanal')) {
    /**
     * Limite constitucional de jornada para a data informada.
     * 44h até 15/12/2026; 42h de 16/12/2026 a 15/12/2027; 40h depois.
     */
    function esci_limite_semanal($data, string $base = "auto"): float
    {
        $iso = date('Y-m-d', strtotime(strval($data ?: 'today')));
        if ($iso >= '2027-12-16') {
            $legal = 40.0;
        } elseif ($iso >= '2026-12-16') {
            $legal = 42.0;
        } else {
            $legal = 44.0;
        }

        if ($base === "40") {
            return 40.0;
        }
        if ($base === "42") {
            // A base de 42h é válida na transição, mas nunca pode superar
            // o teto legal da data.
            return min(42.0, $legal);
        }
        if ($base === "44") {
            // A base de 44h é legada e só pode ser usada até 15/12/2026.
            return min(44.0, $legal);
        }
        return $legal;
    }
}

if (!function_exists('esci_limite_label')) {
    function esci_limite_label($data, string $base = "auto"): string
    {
        $limite = esci_limite_semanal($data, $base);
        $texto = rtrim(rtrim(number_format($limite, 1, ',', ''), '0'), ',');
        return $texto . "h/semana";
    }
}

if (!function_exists('esci_base_jornada_label')) {
    function esci_base_jornada_label(string $base): string
    {
        if ($base === "42") {
            return "42h — 8h24/dia com acordo";
        }
        if ($base === "40") {
            return "40h — 8h/dia";
        }
        if ($base === "44") {
            return "44h — legado até 15/12/2026";
        }
        return "Automática pela lei";
    }
}

if (!function_exists('esci_base_jornada_efetiva')) {
    /**
     * Normaliza a base legada "auto" para a base explícita equivalente.
     * Bases explícitas são mantidas para que a validação possa apontar
     * inconsistências (ex.: 44h após 15/12/2026).
     */
    function esci_base_jornada_efetiva($base, $jornada, $data): string
    {
        $base = strval($base);
        if (in_array($base, ["40", "42", "44"], true)) {
            return $base;
        }
        $legal = intval(esci_limite_semanal($data, "auto"));
        $contrato = intval(round(floatval($jornada)));
        if (in_array($contrato, [40, 42, 44], true)) {
            return strval(min($contrato, $legal));
        }
        return strval($legal);
    }
}

if (!function_exists('esci_base_jornada_resumo')) {
    /**
     * Texto curto e único sobre a base semanal para cabeçalhos, cards e PDF.
     */
    function esci_base_jornada_resumo(string $base, string $base8h24 = "nenhuma"): string
    {
        if ($base === "40") {
            return "40h/semana · 8h/dia";
        }
        if ($base === "42") {
            return $base8h24 !== "nenhuma"
                ? "42h/semana · 5x2 em 8h24/dia"
                : "42h/semana · 5x2 em 8h/dia (sem acordo 8h24)";
        }
        if ($base === "44") {
            return "44h/semana · legado até 15/12/2026";
        }
        return "Base automática pela lei";
    }
}

if (!function_exists('esci_decode_json')) {
    function esci_decode_json($json, array $padrao = []): array
    {
        if (is_array($json)) {
            return $json;
        }
        $dados = json_decode(strval($json ?? ''), true);
        return is_array($dados) ? $dados : $padrao;
    }
}

if (!function_exists('esci_empresas')) {
    function esci_empresas(): array
    {
        $empresas = [];
        $rs = query("SELECT empr_nb_id, empr_tx_nome FROM empresa WHERE empr_tx_status = 'ativo' ORDER BY empr_tx_nome");
        while ($rs && ($r = mysqli_fetch_assoc($rs))) {
            $empresas[] = $r;
        }
        return $empresas;
    }
}

if (!function_exists('esci_cenario')) {
    function esci_cenario(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $rs = query(
            "SELECT c.*, e.empr_tx_nome
               FROM esci_cenario c
               LEFT JOIN empresa e ON e.empr_nb_id = c.esci_nb_empresa
              WHERE c.esci_nb_id = ? LIMIT 1",
            "i",
            [$id]
        );
        $row = $rs ? mysqli_fetch_assoc($rs) : null;
        return $row ?: null;
    }
}

if (!function_exists('esci_operacao')) {
    function esci_operacao(int $cenarioId): array
    {
        $dias = [];
        for ($d = 0; $d < 7; $d++) {
            $dias[$d] = [
                "aberto" => 1,
                "abre" => 0,
                "fecha" => 1440,
                "24h" => 1,
            ];
        }
        $rs = query(
            "SELECT * FROM esci_operacao_dia WHERE esci_nb_cenario = ? ORDER BY esci_nb_dia",
            "i",
            [$cenarioId]
        );
        while ($rs && ($r = mysqli_fetch_assoc($rs))) {
            $d = intval($r["esci_nb_dia"]);
            $dias[$d] = [
                "aberto" => intval($r["esci_tx_aberto"]),
                "abre" => intval($r["esci_nb_abreMin"]),
                "fecha" => intval($r["esci_nb_fechaMin"]),
                "24h" => intval($r["esci_tx_24h"]),
            ];
        }
        return $dias;
    }
}

if (!function_exists('esci_janela_operacao_funcao')) {
    /**
     * Janela efetiva de funcionamento por dia da semana para uma função:
     * interseção do horário da operação com o horário próprio da função.
     * Retorna [dia => ['abre' => min, 'fecha' => min] | null].
     */
    function esci_janela_operacao_funcao(array $operacao, ?array $funcao = null): array
    {
        $temProprio = $funcao
            && intval($funcao["esci_tx_horarioProprio"] ?? 0) === 1;
        $propAbre = $temProprio ? max(0, min(1440, intval($funcao["esci_nb_abreMin"] ?? 0))) : 0;
        $propFecha = $temProprio ? max(0, min(1440, intval($funcao["esci_nb_fechaMin"] ?? 1440))) : 1440;
        if ($temProprio && $propFecha <= $propAbre) {
            // Janela própria inválida: mantém o mesmo critério da demanda e
            // ignora a janela própria, seguindo o horário da operação.
            $temProprio = false;
            $propAbre = 0;
            $propFecha = 1440;
        }
        $diasProprios = null;
        if ($temProprio) {
            $diasProprios = [];
            foreach (explode(",", strval($funcao["esci_tx_diasProprios"] ?? "0,1,2,3,4,5,6")) as $diaFuncao) {
                $diaFuncao = intval($diaFuncao);
                if ($diaFuncao >= 0 && $diaFuncao <= 6) {
                    $diasProprios[$diaFuncao] = true;
                }
            }
            if (empty($diasProprios)) {
                $diasProprios = array_fill_keys(range(0, 6), true);
            }
        }

        $janelas = [];
        for ($d = 0; $d < 7; $d++) {
            $op = $operacao[$d] ?? null;
            if (!$op || empty($op["aberto"])) {
                $janelas[$d] = null;
                continue;
            }
            if ($diasProprios !== null && !isset($diasProprios[$d])) {
                $janelas[$d] = null;
                continue;
            }
            $is24 = !empty($op["24h"]);
            $ini = $is24 ? 0 : max(0, min(1440, intval($op["abre"] ?? 0)));
            $fim = $is24 ? 1440 : max(0, min(1440, intval($op["fecha"] ?? 1440)));
            if ($temProprio) {
                $ini = max($ini, $propAbre);
                $fim = min($fim, $propFecha);
            }
            $janelas[$d] = $fim > $ini ? ["abre" => $ini, "fecha" => $fim] : null;
        }
        return $janelas;
    }
}

if (!function_exists('esci_turno_cabe_janela')) {
    /**
     * Verifica se a presença de um turno fica inteira dentro do funcionamento
     * efetivo em todos os dias em que ele trabalha. Turnos que cruzam a
     * meia-noite só são aceitos se o dia atual e o seguinte estiverem abertos
     * no trecho invadido (ex.: operação 24h).
     */
    function esci_turno_cabe_janela(array $dias, int $inicioMin, float $presencaHoras, array $janelas): bool
    {
        $presencaMin = intval(round($presencaHoras * 60));
        if (empty($dias) || $presencaMin <= 0) {
            return false;
        }
        $inicioMin = (($inicioMin % 1440) + 1440) % 1440;
        $fimAbs = $inicioMin + $presencaMin;

        foreach ($dias as $dia) {
            $dia = intval($dia);
            if ($dia < 0 || $dia > 6) {
                return false;
            }
            $janela = $janelas[$dia] ?? null;
            if (!$janela) {
                return false;
            }
            $abre = intval($janela["abre"] ?? 0);
            $fecha = intval($janela["fecha"] ?? 0);
            if ($fimAbs <= 1440) {
                if ($inicioMin < $abre || $fimAbs > $fecha) {
                    return false;
                }
            } else {
                // O trecho antes da meia-noite precisa caber no dia que abre e
                // o trecho após a meia-noite no dia seguinte.
                if ($fecha < 1440 || $inicioMin < $abre) {
                    return false;
                }
                $resto = $fimAbs - 1440;
                $janelaSeguinte = $janelas[($dia + 1) % 7] ?? null;
                if (!$janelaSeguinte) {
                    return false;
                }
                if (intval($janelaSeguinte["abre"] ?? 0) > 0 || $resto > intval($janelaSeguinte["fecha"] ?? 0)) {
                    return false;
                }
            }
        }
        return true;
    }
}

if (!function_exists('esci_horarios_inicio_candidatos')) {
    /**
     * Horários de início que fazem sentido para a operação: âncoras da
     * abertura/fechamento, grade de hora em hora e transições da demanda
     * (início e fim de faixa). Depois cada regime filtra os que cabem na
     * janela efetiva.
     */
    function esci_horarios_inicio_candidatos(array $janelas, float $presencaHoras, array $req = []): array
    {
        $presencaMin = intval(round($presencaHoras * 60));
        $starts = [];
        $add = function ($minuto) use (&$starts) {
            $minuto = intval($minuto);
            if ($minuto >= 0 && $minuto < 1440) {
                $starts[$minuto] = true;
            }
        };

        foreach ($janelas as $janela) {
            if (!$janela) {
                continue;
            }
            $add(intval($janela["abre"] ?? 0));
            if (intval($janela["fecha"] ?? 0) >= $presencaMin) {
                $add(intval($janela["fecha"]) - $presencaMin);
            }
        }

        // Grade de referência para dar flexibilidade mesmo com demanda plana.
        // As transições da demanda abaixo entram nos minutos exatos.
        for ($minuto = 0; $minuto < 1440; $minuto += 120) {
            $add($minuto);
        }

        // Transições da demanda: começa quando a demanda sobe ou termina
        // quando ela cai (buckets de 30 minutos).
        if (!empty($req) && count($req) >= 336) {
            $bucket = 30;
            for ($d = 0; $d < 7; $d++) {
                for ($b = 1; $b < 48; $b++) {
                    $idx = $d * 48 + $b;
                    $anterior = floatval($req[$idx - 1] ?? 0);
                    $atual = floatval($req[$idx] ?? 0);
                    if (abs($atual - $anterior) > 0.001) {
                        $minuto = $b * $bucket;
                        $add($minuto);
                        if ($minuto - $presencaMin >= 0) {
                            $add($minuto - $presencaMin);
                        }
                    }
                }
            }
        }

        ksort($starts);
        return array_keys($starts);
    }
}

if (!function_exists('esci_funcoes')) {
    function esci_funcoes(int $cenarioId): array
    {
        $funcoes = [];
        $rs = query(
            "SELECT * FROM esci_funcao
              WHERE esci_nb_cenario = ? AND esci_tx_ativo = 1
              ORDER BY esci_nb_ordem, esci_nb_id",
            "i",
            [$cenarioId]
        );
        while ($rs && ($r = mysqli_fetch_assoc($rs))) {
            $funcoes[] = $r;
        }
        return $funcoes;
    }
}

if (!function_exists('esci_faixas')) {
    /**
     * Faixas de demanda agrupadas por função.
     * Cada faixa tem valores_json = {"0":x,...,"6":y}.
     */
    function esci_faixas(int $cenarioId): array
    {
        $faixas = [];
        $rs = query(
            "SELECT * FROM esci_demanda_faixa
              WHERE esci_nb_cenario = ?
              ORDER BY esci_nb_funcao, esci_nb_ordem, esci_nb_inicioMin",
            "i",
            [$cenarioId]
        );
        while ($rs && ($r = mysqli_fetch_assoc($rs))) {
            $fid = intval($r["esci_nb_funcao"]);
            $r["valores"] = esci_decode_json($r["esci_tx_valores"], []);
            $faixas[$fid][] = $r;
        }
        return $faixas;
    }
}

if (!function_exists('esci_latest_proposta')) {
    function esci_latest_proposta(int $cenarioId): ?array
    {
        $rs = query(
            "SELECT * FROM esci_proposta WHERE esci_nb_cenario = ? ORDER BY esci_nb_versao DESC, esci_nb_id DESC LIMIT 1",
            "i",
            [$cenarioId]
        );
        $row = $rs ? mysqli_fetch_assoc($rs) : null;
        return $row ?: null;
    }
}

if (!function_exists('esci_proposta_turnos')) {
    function esci_proposta_turnos(int $propostaId): array
    {
        $turnos = [];
        $rs = query(
            "SELECT * FROM esci_proposta_turno WHERE esci_nb_proposta = ? ORDER BY esci_nb_funcao, esci_nb_inicioMin",
            "i",
            [$propostaId]
        );
        while ($rs && ($r = mysqli_fetch_assoc($rs))) {
            $turnos[] = $r;
        }
        return $turnos;
    }
}

if (!function_exists('esci_proposta_validacoes')) {
    function esci_proposta_validacoes(int $propostaId): array
    {
        $itens = [];
        $rs = query(
            "SELECT * FROM esci_validacao
              WHERE esci_nb_proposta = ?
                AND esci_tx_codigo <> 'SOBRA'
              ORDER BY
                CASE esci_tx_severidade WHEN 'erro' THEN 0 WHEN 'alerta' THEN 1 ELSE 2 END,
                esci_nb_id",
            "i",
            [$propostaId]
        );
        while ($rs && ($r = mysqli_fetch_assoc($rs))) {
            $itens[] = $r;
        }
        return $itens;
    }
}

if (!function_exists('esci_ocupacoes')) {
    function esci_ocupacoes(): array
    {
        $opcoes = ["Motorista", "Ajudante", "Funcionário", "Terceirizado"];
        $rs = query(
            "SELECT DISTINCT enti_tx_ocupacao AS ocupacao
               FROM entidade
              WHERE enti_tx_ocupacao IS NOT NULL AND enti_tx_ocupacao <> ''
              ORDER BY enti_tx_ocupacao"
        );
        while ($rs && ($r = mysqli_fetch_assoc($rs))) {
            $valor = trim(strval($r["ocupacao"] ?? ""));
            if ($valor !== "") {
                $opcoes[] = $valor;
            }
        }
        return array_values(array_unique($opcoes));
    }
}

if (!function_exists('esci_cargos')) {
    function esci_cargos(): array
    {
        $cargos = [];
        $rs = query(
            "SELECT oper_tx_nome
               FROM operacao
              WHERE oper_tx_status = 'ativo'
              ORDER BY oper_tx_nome"
        );
        while ($rs && ($r = mysqli_fetch_assoc($rs))) {
            $nome = trim(strval($r["oper_tx_nome"] ?? ""));
            if ($nome !== "") {
                $cargos[] = $nome;
            }
        }
        if (empty($cargos)) {
            $cargos = ["Atendente", "Operador", "Apoio", "Vendas", "Gestor", "Outro"];
        }
        return array_values(array_unique($cargos));
    }
}

if (!function_exists('esci_classe_funcao')) {
    function esci_classe_funcao(string $nome, string $cargo): string
    {
        $texto = trim($nome . " " . $cargo);
        $texto = function_exists("mb_strtolower") ? mb_strtolower($texto, "UTF-8") : strtolower($texto);

        $regras = [
            "gerente" => ["gerente", "supervisor", "gestor", "diretor", "coordenador"],
            "caixa" => ["caixa", "atendente"],
            "loja" => ["loja", "conveni"],
            "frentista" => ["frentista", "posto", "combust"],
            "lavagem" => ["lavagem", "lavador", "oleo", "óleo"],
        ];
        foreach ($regras as $classe => $palavras) {
            foreach ($palavras as $palavra) {
                if (strpos($texto, $palavra) !== false) {
                    return $classe;
                }
            }
        }
        return "outro";
    }
}

if (!function_exists('esci_funcao_eh_gerencia')) {
    function esci_funcao_eh_gerencia(array $funcao): bool
    {
        $texto = trim(
            strval($funcao["esci_tx_nome"] ?? "") . " " .
            strval($funcao["esci_tx_cargo"] ?? "") . " " .
            strval($funcao["esci_tx_tipo"] ?? "")
        );
        $texto = function_exists("mb_strtolower") ? mb_strtolower($texto, "UTF-8") : strtolower($texto);
        foreach (["gerente", "supervisor", "gestor", "diretor", "coordenador"] as $palavra) {
            if (strpos($texto, $palavra) !== false) {
                return true;
            }
        }
        return false;
    }
}

if (!function_exists('esci_funcao_label')) {
    function esci_funcao_label(array $funcao): string
    {
        $nome = trim(strval($funcao["esci_tx_nome"] ?? ""));
        $cargo = trim(strval($funcao["esci_tx_cargo"] ?? ""));
        if ($cargo === "") {
            $cargo = trim(strval($funcao["esci_tx_tipo"] ?? ""));
        }
        if ($cargo === "" || strcasecmp($cargo, $nome) === 0) {
            return $nome;
        }
        $legacy = ["frentista", "caixa", "loja", "gerente", "lavagem", "outro"];
        if (in_array(strtolower($cargo), $legacy, true)) {
            return $nome;
        }
        return $nome . " — " . $cargo;
    }
}

if (!function_exists('esci_faixas_tem_demanda')) {
    function esci_faixas_tem_demanda(array $faixas): bool
    {
        foreach ($faixas as $faixa) {
            foreach (($faixa["valores"] ?? []) as $valor) {
                if (floatval($valor) > 0.001) {
                    return true;
                }
            }
        }
        return false;
    }
}

if (!function_exists('esci_base_funcao')) {
    /**
     * Base de cobertura da função.
     * Pessoas > Postos > mínimo automático.
     * Se existirem faixas de demanda e não houver base explícita, a base é 0
     * e as próprias faixas definem a necessidade.
     */
    function esci_base_funcao(array $funcao, bool $temFaixas = false): array
    {
        $postos = max(0, intval($funcao["esci_nb_postos"] ?? 0));
        $pessoas = max(0, floatval($funcao["esci_nb_pessoas"] ?? 0));
        $ehGerencia = esci_funcao_eh_gerencia($funcao);

        if ($pessoas > 0) {
            return [
                "base" => $pessoas,
                "origem" => "pessoas",
                "janela" => "todas",
                "postos" => $postos,
                "pessoas" => $pessoas,
            ];
        }
        if ($postos > 0) {
            return [
                "base" => floatval($postos),
                "origem" => "postos",
                "janela" => "todas",
                "postos" => $postos,
                "pessoas" => $pessoas,
            ];
        }
        // Gerência: com faixas, são elas que definem a janela. Sem faixas,
        // aplica o mínimo administrativo padrão.
        if ($ehGerencia) {
            if ($temFaixas) {
                return [
                    "base" => 0.0,
                    "origem" => "demanda",
                    "janela" => "todas",
                    "postos" => $postos,
                    "pessoas" => $pessoas,
                ];
            }
            return [
                "base" => 1.0,
                "origem" => "auto",
                "janela" => "administrativo",
                "dias" => [1, 2, 3, 4, 5],
                "postos" => $postos,
                "pessoas" => $pessoas,
            ];
        }

        // Funções operacionais: sempre pelo menos 1 pessoa no horário aberto.
        // As faixas podem elevar, mas não reduzem abaixo de 1.
        return [
            "base" => 1.0,
            "origem" => "auto",
            "janela" => "todas",
            "postos" => $postos,
            "pessoas" => $pessoas,
        ];
    }
}

if (!function_exists('esci_default_funcoes')) {
    /**
     * Funções e faixas iniciais para uma operação 24h.
     * O gestor pode editar tudo depois.
     */
    function esci_default_funcoes(bool $exemplo = true): array
    {
        $funcoes = [
            [
                "nome" => "Operador",
                "tipo" => "outro",
                "minimo" => 1,
                "intervalo" => 60,
                "tempo" => 4,
                "ocupacao" => 75,
                "custo" => 0.00,
                "encargos" => 0,
                "noturno" => 0,
                "domferiado" => 0,
                "p5x2" => 1,
                "p12x36" => 1,
                "p6x1" => 0,
                "faixas" => [
                    ["inicio" => 0, "fim" => 360, "modo" => "pessoas", "valores" => [1, 1, 1, 1, 1, 1, 1]],
                    ["inicio" => 360, "fim" => 600, "modo" => "pessoas", "valores" => [2, 3, 3, 3, 3, 3, 4]],
                    ["inicio" => 600, "fim" => 840, "modo" => "pessoas", "valores" => [2, 2, 2, 2, 2, 2, 3]],
                    ["inicio" => 840, "fim" => 1080, "modo" => "pessoas", "valores" => [2, 2, 2, 2, 2, 2, 3]],
                    ["inicio" => 1080, "fim" => 1320, "modo" => "pessoas", "valores" => [2, 3, 3, 3, 3, 3, 4]],
                    ["inicio" => 1320, "fim" => 1440, "modo" => "pessoas", "valores" => [1, 1, 1, 1, 1, 1, 2]],
                ],
            ],
            [
                "nome" => "Atendente",
                "tipo" => "caixa",
                "minimo" => 1,
                "intervalo" => 60,
                "tempo" => 3,
                "ocupacao" => 80,
                "custo" => 0.00,
                "encargos" => 0,
                "noturno" => 0,
                "domferiado" => 0,
                "p5x2" => 1,
                "p12x36" => 1,
                "p6x1" => 0,
                "faixas" => [
                    ["inicio" => 0, "fim" => 360, "modo" => "pessoas", "valores" => [1, 1, 1, 1, 1, 1, 1]],
                    ["inicio" => 360, "fim" => 600, "modo" => "pessoas", "valores" => [1, 2, 2, 2, 2, 2, 2]],
                    ["inicio" => 600, "fim" => 840, "modo" => "pessoas", "valores" => [1, 1, 1, 1, 1, 1, 2]],
                    ["inicio" => 840, "fim" => 1080, "modo" => "pessoas", "valores" => [1, 1, 1, 1, 1, 1, 2]],
                    ["inicio" => 1080, "fim" => 1320, "modo" => "pessoas", "valores" => [1, 2, 2, 2, 2, 2, 2]],
                    ["inicio" => 1320, "fim" => 1440, "modo" => "pessoas", "valores" => [1, 1, 1, 1, 1, 1, 1]],
                ],
            ],
            [
                "nome" => "Apoio",
                "tipo" => "loja",
                "minimo" => 1,
                "intervalo" => 60,
                "tempo" => 5,
                "ocupacao" => 70,
                "custo" => 0.00,
                "encargos" => 0,
                "noturno" => 0,
                "domferiado" => 0,
                "p5x2" => 1,
                "p12x36" => 0,
                "p6x1" => 0,
                "faixas" => [
                    ["inicio" => 0, "fim" => 360, "modo" => "pessoas", "valores" => [1, 1, 1, 1, 1, 1, 1]],
                    ["inicio" => 360, "fim" => 600, "modo" => "pessoas", "valores" => [1, 1, 1, 1, 1, 1, 2]],
                    ["inicio" => 600, "fim" => 840, "modo" => "pessoas", "valores" => [1, 1, 1, 1, 1, 1, 2]],
                    ["inicio" => 840, "fim" => 1080, "modo" => "pessoas", "valores" => [1, 1, 1, 1, 1, 1, 2]],
                    ["inicio" => 1080, "fim" => 1320, "modo" => "pessoas", "valores" => [1, 2, 2, 2, 2, 2, 2]],
                    ["inicio" => 1320, "fim" => 1440, "modo" => "pessoas", "valores" => [1, 1, 1, 1, 1, 1, 1]],
                ],
            ],
            [
                "nome" => "Gestor",
                "tipo" => "gerente",
                "minimo" => 0,
                "intervalo" => 120,
                "tempo" => 10,
                "ocupacao" => 80,
                "custo" => 0.00,
                "encargos" => 0,
                "noturno" => 0,
                "domferiado" => 0,
                "p5x2" => 1,
                "p12x36" => 0,
                "p6x1" => 0,
                "faixas" => [
                    ["inicio" => 0, "fim" => 480, "modo" => "pessoas", "valores" => [0, 0, 0, 0, 0, 0, 0]],
                    ["inicio" => 480, "fim" => 1080, "modo" => "pessoas", "valores" => [0, 1, 1, 1, 1, 1, 1]],
                    ["inicio" => 1080, "fim" => 1440, "modo" => "pessoas", "valores" => [0, 0, 0, 0, 0, 0, 0]],
                ],
            ],
        ];

        // Cenário novo comum nasce sem demanda detalhada; o gestor pode
        // preencher depois. O cenário exemplo mantém faixas para demonstração.
        if (!$exemplo) {
            foreach ($funcoes as &$funcao) {
                $funcao["faixas"] = [];
            }
            unset($funcao);
        }

        return $funcoes;
    }
}

if (!function_exists('esci_criar_cenario')) {
    function esci_criar_cenario(array $dados, bool $exemplo = true): int
    {
        $agora = date("Y-m-d H:i:s");
        $baseJornada = strval($dados["base_jornada"] ?? "42");
        if (!in_array($baseJornada, ["40", "42", "44"], true)) {
            $baseJornada = "42";
        }
        $jornada = floatval($baseJornada);
        query(
            "INSERT INTO esci_cenario
                (esci_nb_empresa, esci_tx_nome, esci_dt_inicio, esci_dt_fim, esci_tx_status,
                 esci_nb_jornada, esci_tx_baseJornada, esci_nb_absenteismo, esci_tx_possuiCct, esci_tx_cctResumo,
                 esci_tx_base8h24, esci_tx_observacoes, esci_nb_userCadastro, esci_tx_dataCadastro,
                 esci_tx_dataAtualiza, esci_tx_escalaMinima)
             VALUES (?,?,?,?, 'rascunho', ?,?,?,?,?,?,?,?,?,?,?)",
            "isssdsdisssissi",
            [
                intval($dados["empresa_id"]),
                strval($dados["nome"]),
                strval($dados["data_inicio"]),
                strval($dados["data_fim"]),
                $jornada,
                $baseJornada,
                floatval($dados["absenteismo"] ?? 10),
                intval($dados["possui_cct"] ?? 0),
                strval($dados["cct_resumo"] ?? ""),
                strval($dados["base8h24"] ?? "nenhuma"),
                strval($dados["observacoes"] ?? ""),
                intval($_SESSION["user_nb_id"] ?? 0),
                $agora,
                $agora,
                $exemplo ? 0 : 1,
            ]
        );
        $cenarioId = intval(mysqli_insert_id($GLOBALS["conn"]));
        if ($cenarioId <= 0) {
            return 0;
        }

        for ($d = 0; $d < 7; $d++) {
            query(
                "INSERT INTO esci_operacao_dia
                    (esci_nb_cenario, esci_nb_dia, esci_tx_aberto, esci_nb_abreMin, esci_nb_fechaMin, esci_tx_24h)
                 VALUES (?,?,1,0,1440,1)",
                "ii",
                [$cenarioId, $d]
            );
        }

        $funcoes = esci_default_funcoes($exemplo);
        foreach ($funcoes as $ordem => $f) {
            query(
                "INSERT INTO esci_funcao
                    (esci_nb_cenario, esci_tx_nome, esci_tx_tipo, esci_nb_minimo, esci_nb_intervaloMin,
                     esci_nb_tempoMedio, esci_nb_ocupacao, esci_nb_custoHora, esci_nb_encargos,
                     esci_nb_adicNoturno, esci_nb_adicDomFeriado, esci_tx_permite5x2,
                     esci_tx_permite12x36, esci_tx_permite6x1, esci_nb_ordem, esci_tx_ativo)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,1)",
                "iss" . str_repeat("d", 8) . str_repeat("i", 4),
                [
                    $cenarioId, $f["nome"], $f["tipo"], $f["minimo"], $f["intervalo"], $f["tempo"],
                    $f["ocupacao"], $f["custo"], $f["encargos"], $f["noturno"], $f["domferiado"],
                    $f["p5x2"], $f["p12x36"], $f["p6x1"], $ordem,
                ]
            );
            $funcaoId = intval(mysqli_insert_id($GLOBALS["conn"]));
            if ($funcaoId <= 0) {
                continue;
            }
            foreach ($f["faixas"] as $i => $faixa) {
                $valores = [];
                for ($d = 0; $d < 7; $d++) {
                    $valores[(string)$d] = floatval($faixa["valores"][$d] ?? 0);
                }
                query(
                    "INSERT INTO esci_demanda_faixa
                        (esci_nb_cenario, esci_nb_funcao, esci_nb_ordem, esci_nb_inicioMin, esci_nb_fimMin, esci_tx_modo, esci_tx_valores)
                     VALUES (?,?,?,?,?,?,?)",
                    "iiiiiss",
                    [
                        $cenarioId, $funcaoId, $i, intval($faixa["inicio"]), intval($faixa["fim"]),
                        strval($faixa["modo"]), json_encode($valores, JSON_UNESCAPED_UNICODE),
                    ]
                );
            }
        }

        return $cenarioId;
    }
}

if (!function_exists('esci_excluir_cenario')) {
    function esci_excluir_cenario(int $id): void
    {
        if ($id <= 0) {
            return;
        }
        $rs = query("SELECT esci_nb_id FROM esci_proposta WHERE esci_nb_cenario = ?", "i", [$id]);
        while ($rs && ($r = mysqli_fetch_assoc($rs))) {
            $pid = intval($r["esci_nb_id"]);
            query("DELETE FROM esci_validacao WHERE esci_nb_proposta = ?", "i", [$pid]);
            query("DELETE FROM esci_proposta_turno WHERE esci_nb_proposta = ?", "i", [$pid]);
        }
        query("DELETE FROM esci_proposta WHERE esci_nb_cenario = ?", "i", [$id]);
        query("DELETE FROM esci_demanda_faixa WHERE esci_nb_cenario = ?", "i", [$id]);
        query("DELETE FROM esci_funcao WHERE esci_nb_cenario = ?", "i", [$id]);
        query("DELETE FROM esci_operacao_dia WHERE esci_nb_cenario = ?", "i", [$id]);
        query("DELETE FROM esci_cenario WHERE esci_nb_id = ?", "i", [$id]);
    }
}
