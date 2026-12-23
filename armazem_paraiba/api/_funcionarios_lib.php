<?php
/**
 * Biblioteca do cadastro de funcionário por API.
 *
 * Nasceu de api/funcionarios.php, quando a rota de admissão passou a precisar
 * do mesmo cadastro. Em vez de uma segunda cópia das validações, das
 * normalizações e do upsert por matrícula — que divergiriam na primeira
 * correção feita só de um lado — as duas rotas chamam daqui.
 *
 * Não decide nada de HTTP: quem responde é a rota. Só jsonError()/erroSql()
 * encerram a requisição, e de propósito, porque erro de banco não deve virar
 * item recusado.
 *
 * Função principal:
 *   funcionarioProcessarItem($conn, $item, $pos, $userServico): array
 *
 * Devolve o resultado do item. As chaves com "_" na frente são de uso interno
 * (empresa, e-mail, CPF, RG e telefone já normalizados, que a rota de admissão
 * usa para montar a assinatura) e NÃO vão para a resposta da API: quem publica
 * é a rota, que as remove.
 */


// ── Resposta ──────────────────────────────────────────────────────────────────

function jsonOk(array $data): void {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(
        array_merge(['ok' => true], $data),
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT
    );
    exit;
}

/**
 * Diz se o array e uma LISTA (chaves 0,1,2...) e nao um objeto JSON.
 *
 * Nao usa a funcao nativa equivalente, que so existe no PHP 8.1: as pastas de
 * cliente no cPanel nao rodam todas na mesma versao - ja houve diferenca entre a
 * pasta do contex20 e a do cliente. Em pasta com PHP mais velho, chamar aquela
 * funcao derruba a rota inteira com "Call to undefined function".
 */
function ehListaJson(array $a): bool {
    if ($a === []) { return true; }
    return array_keys($a) === range(0, count($a) - 1);
}

/**
 * @param array $extra detalhe opcional do erro (lista de campos recusados,
 *                     o que já foi gravado antes de falhar). Mensagem de banco
 *                     não entra aqui: vai para o log.
 */
function jsonError(int $httpCode, string $mensagem, array $extra = []): void {
    header('Content-Type: application/json; charset=utf-8');
    http_response_code($httpCode);
    echo json_encode(
        ['ok' => false, 'erro' => $mensagem] + $extra,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT
    );
    exit;
}

/* Erro de banco vai para o log do servidor, não para a resposta: nome de
   tabela e de coluna é mapa da casa para quem ataca. */
function erroSql(mysqli $conn, string $contexto): void {
    error_log('[api/funcionarios] ' . $contexto . ': ' . mysqli_error($conn));
    jsonError(500, 'Erro ao gravar os dados.');
}

// ── Os campos aceitos ─────────────────────────────────────────────────────────
/* chave do JSON => [coluna no banco, tipo do bind, como normalizar]
   tipos: s texto | i inteiro | d decimal
   normalizações: digitos | data | decimal | maiuscula | (vazio = como veio) */
function camposAceitos(): array {
    return [
        // Obrigatórios
        'matricula'              => ['enti_tx_matricula', 's', 'matricula'],
        'nome'                   => ['enti_tx_nome', 's', ''],
        'cpf'                    => ['enti_tx_cpf', 's', 'digitos'],
        'ocupacao'               => ['enti_tx_ocupacao', 's', ''],
        'admissao'               => ['enti_tx_admissao', 's', 'data'],
        // Resolvidos (empresa e parametro entram por caminho próprio)
        'cidade'                 => ['enti_nb_cidade', 'i', ''],
        'setor'                  => ['enti_setor_id', 'i', ''],
        'subsetor'               => ['enti_subSetor_id', 'i', ''],
        'cargo'                  => ['enti_tx_tipoOperacao', 's', ''],
        // Identificação
        'rg'                     => ['enti_tx_rg', 's', 'digitos'],
        'nascimento'             => ['enti_tx_nascimento', 's', 'data'],
        'status'                 => ['enti_tx_status', 's', ''],
        'desligamento'           => ['enti_tx_desligamento', 's', 'data'],
        // Endereço
        'cep'                    => ['enti_tx_cep', 's', ''],
        'endereco'               => ['enti_tx_endereco', 's', ''],
        'numero'                 => ['enti_tx_numero', 's', ''],
        'complemento'            => ['enti_tx_complemento', 's', ''],
        'bairro'                 => ['enti_tx_bairro', 's', ''],
        'referencia'             => ['enti_tx_referencia', 's', ''],
        // Contato
        'fone1'                  => ['enti_tx_fone1', 's', ''],
        'fone2'                  => ['enti_tx_fone2', 's', ''],
        'email'                  => ['enti_tx_email', 's', ''],
        // Jornada e pagamento
        'salario'                => ['enti_nb_salario', 'd', 'decimal'],
        'jornada_semanal'        => ['enti_tx_jornadaSemanal', 's', ''],
        'jornada_sabado'         => ['enti_tx_jornadaSabado', 's', ''],
        'he_semanal'             => ['enti_tx_percHESemanal', 's', ''],
        'he_extraordinaria'      => ['enti_tx_percHEEx', 's', ''],
        'banco_horas'            => ['enti_tx_banco', 's', ''],
        // Pessoais
        'civil'                  => ['enti_tx_civil', 's', ''],
        'sexo'                   => ['enti_tx_sexo', 's', ''],
        'raca_cor'               => ['enti_tx_racaCor', 's', ''],
        'tipo_sanguineo'         => ['enti_tx_tipoSanguineo', 's', ''],
        'pai'                    => ['enti_tx_pai', 's', ''],
        'mae'                    => ['enti_tx_mae', 's', ''],
        'conjuge'                => ['enti_tx_conjugue', 's', ''],
        // Documentos
        'rg_orgao'               => ['enti_tx_rgOrgao', 's', ''],
        'rg_data_emissao'        => ['enti_tx_rgDataEmissao', 's', 'data'],
        'rg_uf'                  => ['enti_tx_rgUf', 's', 'maiuscula'],
        'pis'                    => ['enti_tx_pis', 's', 'digitos'],
        'ctps_numero'            => ['enti_tx_ctpsNumero', 's', 'digitos'],
        'ctps_serie'             => ['enti_tx_ctpsSerie', 's', 'digitos'],
        'ctps_uf'                => ['enti_tx_ctpsUf', 's', 'maiuscula'],
        'titulo_numero'          => ['enti_tx_tituloNumero', 's', 'digitos'],
        'titulo_zona'            => ['enti_tx_tituloZona', 's', 'digitos'],
        'titulo_secao'           => ['enti_tx_tituloSecao', 's', 'digitos'],
        'reservista'             => ['enti_tx_reservista', 's', 'digitos'],
        'registro_funcional'     => ['enti_tx_registroFuncional', 's', 'digitos'],
        'orgao_regime_funcional' => ['enti_tx_OrgaoRegimeFuncional', 's', ''],
        'vencimento_registro'    => ['enti_tx_vencimentoRegistro', 's', 'data'],
        // CNH
        'cnh_registro'           => ['enti_tx_cnhRegistro', 's', ''],
        'cnh_categoria'          => ['enti_tx_cnhCategoria', 's', 'maiuscula'],
        'cnh_cidade'             => ['enti_nb_cnhCidade', 'i', ''],
        'cnh_emissao'            => ['enti_tx_cnhEmissao', 's', 'data'],
        'cnh_validade'           => ['enti_tx_cnhValidade', 's', 'data'],
        'cnh_primeira_habilitacao' => ['enti_tx_cnhPrimeiraHabilitacao', 's', 'data'],
        'cnh_permissao'          => ['enti_tx_cnhPermissao', 's', ''],
        'cnh_pontuacao'          => ['enti_tx_cnhPontuacao', 's', ''],
        'cnh_atividade_remunerada' => ['enti_tx_cnhAtividadeRemunerada', 's', ''],
        'cnh_obs'                => ['enti_tx_cnhObs', 's', ''],
        // Outros
        'subcontratado'          => ['enti_tx_subcontratado', 's', ''],
        'observacao'             => ['enti_tx_obs', 's', ''],
    ];
}

const OBRIGATORIOS = ['matricula', 'nome', 'cpf', 'empresa', 'ocupacao', 'admissao'];
const OCUPACOES    = ['Motorista', 'Ajudante', 'Funcionário', 'Terceirizado'];

// ── Normalizações ─────────────────────────────────────────────────────────────

function soDigitos(string $v): string {
    return preg_replace('/\D/', '', $v);
}

/* A tela remove os zeros à esquerda da matrícula. A API faz igual, senão a
   matrícula 00123 vira um funcionário diferente do 123 que já está lá. */
function normalizaMatricula(string $v): string {
    $v = trim($v);
    while (strlen($v) > 1 && $v[0] === '0') {
        $v = substr($v, 1);
    }
    return $v;
}

/* Data mal formatada é RECUSADA, não vira null calado. Na importação por CSV
   uma data americana virava nulo sem avisar; aqui o item volta com erro. */
function paraData(string $v): string|false|null {
    $v = trim($v);
    if ($v === '' || in_array($v, ['0000-00-00', '0001-01-01'], true)) {
        return null;
    }
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m)
        && checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
        return $v;
    }
    if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})$/', $v, $m)
        && checkdate((int)$m[2], (int)$m[1], (int)$m[3])) {
        return sprintf('%04d-%02d-%02d', (int)$m[3], (int)$m[2], (int)$m[1]);
    }
    return false; // false = veio preenchido e está errado
}

function paraDecimal(string $v): string|false|null {
    $v = trim(str_replace(['R$', ' '], '', $v));
    if ($v === '') { return null; }
    $v = str_replace(',', '.', str_replace('.', '', $v));
    return is_numeric($v) ? (string)$v : false;
}

/* O validarCPF() do sistema aceita 000.000.000-00 e as outras sequências
   repetidas: elas passam no cálculo dos dígitos verificadores. Numa carga
   automática isso entra como CPF de verdade, e vira a senha da pessoa. */
function cpfValido(string $cpf): bool {
    $cpf = soDigitos($cpf);
    if (strlen($cpf) !== 11) { return false; }
    if (preg_match('/^(\d)\1{10}$/', $cpf)) { return false; }
    for ($f = 0; $f < 2; $f++) {
        $soma = 0;
        for ($i = 0; $i < $f + 9; $i++) {
            $soma += ((int)$cpf[$i]) * ($f - $i + 10);
        }
        if (((int)$cpf[$f + 9]) !== ((($soma * 10) % 11) % 10)) { return false; }
    }
    return true;
}

// ── Consultas auxiliares ──────────────────────────────────────────────────────

function umaLinha(mysqli $conn, string $sql, string $tipos = '', array $vals = []): ?array {
    $st = mysqli_prepare($conn, $sql);
    if (!$st) { return null; }
    if ($tipos !== '') { mysqli_stmt_bind_param($st, $tipos, ...$vals); }
    mysqli_stmt_execute($st);
    $r = mysqli_fetch_assoc(mysqli_stmt_get_result($st));
    mysqli_stmt_close($st);
    return $r ?: null;
}

/* Id ou nome, resolvido para id. É a mesma lógica da importação por CSV. */
function resolvePorIdOuNome(mysqli $conn, string $raw, string $tab, string $idCol,
                            array $nomeCols, string $filtroStatus = ''): ?int {
    $raw = trim($raw);
    if ($raw === '') { return null; }
    if (ctype_digit($raw)) {
        $r = umaLinha($conn, "SELECT {$idCol} AS id FROM {$tab} WHERE {$idCol} = ?{$filtroStatus} LIMIT 1", 'i', [(int)$raw]);
        if ($r) { return (int)$r['id']; }
    }
    $ors = implode(' OR ', array_map(fn($c) => "{$c} = ?", $nomeCols));
    $r = umaLinha($conn, "SELECT {$idCol} AS id FROM {$tab} WHERE ({$ors}){$filtroStatus} LIMIT 1",
                  str_repeat('s', count($nomeCols)), array_fill(0, count($nomeCols), $raw));
    return $r ? (int)$r['id'] : null;
}

/* Algumas bases não têm AUTO_INCREMENT nessas tabelas — conferido: o banco de
   desenvolvimento não tem, e um INSERT sem o id morre com
   "Field 'enti_nb_id' doesn't have a default value". Em vez de depender disso,
   a API descobre uma vez por requisição e, quando falta, gera o id ela mesma
   dentro da transação. */
function temAutoIncrement(mysqli $conn, string $tabela, string $coluna): bool {
    static $cache = [];
    $k = $tabela . '.' . $coluna;
    if (!array_key_exists($k, $cache)) {
        $r = umaLinha($conn,
            "SELECT EXTRA FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1",
            'ss', [$tabela, $coluna]);
        $cache[$k] = $r && stripos(strval($r['EXTRA']), 'auto_increment') !== false;
    }
    return $cache[$k];
}

function proximoId(mysqli $conn, string $tabela, string $coluna): int {
    $r = umaLinha($conn, "SELECT COALESCE(MAX({$coluna}), 0) + 1 AS prox FROM {$tabela} FOR UPDATE");
    return $r ? (int)$r['prox'] : 1;
}

function inserirLinha(mysqli $conn, string $tabela, string $idCol, array $dados): ?int {
    if (!temAutoIncrement($conn, $tabela, $idCol)) {
        $dados = array_merge([$idCol => [proximoId($conn, $tabela, $idCol), 'i']], $dados);
    }
    $cols  = array_keys($dados);
    $tipos = implode('', array_map(fn($d) => $d[1], $dados));
    /* array_values e obrigatorio: array_map preserva as chaves de texto, e no
       PHP 8 chave de texto no spread vira PARAMETRO NOMEADO — o bind_param
       morria com "does not accept unknown named parameters". */
    $vals  = array_values(array_map(fn($d) => $d[0], $dados));

    $sql = "INSERT INTO `{$tabela}` (`" . implode('`, `', $cols) . "`) VALUES ("
         . implode(', ', array_fill(0, count($cols), '?')) . ")";
    $st = mysqli_prepare($conn, $sql);
    if (!$st) { return null; }
    mysqli_stmt_bind_param($st, $tipos, ...$vals);
    $ok = mysqli_stmt_execute($st);
    mysqli_stmt_close($st);
    if (!$ok) { return null; }

    $novo = (int)mysqli_insert_id($conn);
    return $novo > 0 ? $novo : (int)($dados[$idCol][0] ?? 0);
}

// ── O cadastro de um funcionário ──────────────────────────────────────────────

/**
 * Valida, resolve e grava um funcionário. Cada item na sua própria transação.
 *
 * @param array $item        o objeto recebido, já garantido como array
 * @param int   $pos         posição no lote, só para ecoar na resposta
 * @param int   $userServico id do usuário que assina o cadastro (0 = nenhum)
 * @return array resultado do item, com 'resultado' em criado|atualizado|recusado
 */
function funcionarioProcessarItem(mysqli $conn, array $item, int $pos, int $userServico): array {
    $campos = camposAceitos();
    $agora  = date('Y-m-d H:i:s');
    $hoje   = date('Y-m-d');
    $ref    = ['posicao' => $pos];

    $v = function (string $k) use ($item): string {
        return trim(strval($item[$k] ?? ''));
    };
    $ref['matricula'] = normalizaMatricula($v('matricula'));
    $erros = [];

    // Obrigatórios
    foreach (OBRIGATORIOS as $ob) {
        if ($v($ob) === '') { $erros[] = "Campo obrigatório ausente: {$ob}."; }
    }
    if ($erros) {
        return $ref + ['resultado' => 'recusado', 'erros' => $erros];
    }

    $matricula = normalizaMatricula($v('matricula'));
    if (strlen($matricula) > 11) { $erros[] = 'Matrícula com mais de 11 caracteres.'; }
    if (!cpfValido($v('cpf')))   { $erros[] = 'CPF inválido.'; }
    if (!in_array($v('ocupacao'), OCUPACOES, true)) {
        $erros[] = 'Ocupação inválida. Use: ' . implode(', ', OCUPACOES) . '.';
    }
    $status = $v('status') !== '' ? strtolower($v('status')) : 'ativo';
    if (!in_array($status, ['ativo', 'inativo'], true)) {
        $erros[] = 'Status inválido. Use ativo ou inativo.';
    }
    if ($v('rg') !== '' && strlen(soDigitos($v('rg'))) < 3) {
        $erros[] = 'RG com menos de 3 dígitos.';
    }

    // Empresa: exigida de verdade, sem cair para "a primeira ativa que achar"
    $empresaId = resolvePorIdOuNome($conn, $v('empresa'), 'empresa', 'empr_nb_id',
                                    ['empr_tx_nome', 'empr_tx_fantasia'], " AND empr_tx_status = 'ativo'");
    if (!$empresaId) { $erros[] = 'Empresa não encontrada entre as ativas.'; }

    // Parâmetro: se não vier, herda o da empresa
    $parametroId = null;
    if ($v('parametro') !== '') {
        $parametroId = resolvePorIdOuNome($conn, $v('parametro'), 'parametro', 'para_nb_id',
                                          ['para_tx_nome'], " AND para_tx_status = 'ativo'");
        if (!$parametroId) { $erros[] = 'Parâmetro de jornada não encontrado entre os ativos.'; }
    } elseif ($empresaId) {
        $e = umaLinha($conn, 'SELECT empr_nb_parametro FROM empresa WHERE empr_nb_id = ? LIMIT 1', 'i', [$empresaId]);
        $parametroId = (int)($e['empr_nb_parametro'] ?? 0) ?: null;
        if (!$parametroId) {
            $erros[] = 'Parâmetro de jornada não informado e a empresa não tem parâmetro padrão.';
        }
    }

    // Desligamento coerente com o status, igual à tela
    $deslig = paraData($v('desligamento'));
    if ($deslig === false) {
        $erros[] = 'Data de desligamento em formato inválido. Use AAAA-MM-DD ou DD/MM/AAAA.';
    } elseif ($status === 'inativo' && $deslig === null) {
        $erros[] = 'Status inativo exige a data de desligamento.';
    } elseif ($status === 'ativo' && $deslig !== null && $deslig < $hoje) {
        $erros[] = 'Desligamento anterior a hoje não combina com status ativo.';
    }

    if ($erros) {
        return $ref + ['resultado' => 'recusado', 'erros' => $erros];
    }

    // Monta os valores já normalizados
    $dados = [];
    foreach ($campos as $chave => [$coluna, $tipo, $norma]) {
        if (!array_key_exists($chave, $item)) { continue; }
        $bruto = trim(strval($item[$chave]));
        if ($bruto === '') { continue; }

        if ($norma === 'digitos')        { $val = soDigitos($bruto); }
        elseif ($norma === 'matricula')  { $val = normalizaMatricula($bruto); }
        elseif ($norma === 'maiuscula')  { $val = mb_strtoupper($bruto, 'UTF-8'); }
        elseif ($norma === 'data')       { $val = paraData($bruto); }
        elseif ($norma === 'decimal')    { $val = paraDecimal($bruto); }
        else                             { $val = $bruto; }

        if ($val === false) {
            $erros[] = "Campo {$chave} em formato inválido.";
            continue;
        }
        if ($val === null || $val === '') { continue; }
        $dados[$coluna] = [$val, $tipo];
    }

    // Resolve setor, subsetor, cargo e cidades por nome, se vierem por nome
    foreach ([
        ['cidade', 'enti_nb_cidade', 'cidade', 'cida_nb_id', ['cida_tx_nome'], 'i'],
        ['cnh_cidade', 'enti_nb_cnhCidade', 'cidade', 'cida_nb_id', ['cida_tx_nome'], 'i'],
        ['setor', 'enti_setor_id', 'grupos_documentos', 'grup_nb_id', ['grup_tx_nome'], 'i'],
        ['subsetor', 'enti_subSetor_id', 'sbgrupos_documentos', 'sbgr_nb_id', ['sbgr_tx_nome'], 'i'],
        ['cargo', 'enti_tx_tipoOperacao', 'operacao', 'oper_nb_id', ['oper_tx_nome'], 's'],
    ] as [$chave, $coluna, $tab, $idCol, $nomeCols, $tipo]) {
        if ($v($chave) === '') { continue; }
        $id = resolvePorIdOuNome($conn, $v($chave), $tab, $idCol, $nomeCols);
        if (!$id) {
            $erros[] = ucfirst(str_replace('_', ' ', $chave)) . ' não encontrado(a): ' . $v($chave);
            continue;
        }
        $dados[$coluna] = [(string)$id, $tipo];
    }

    if ($erros) {
        return $ref + ['resultado' => 'recusado', 'erros' => $erros];
    }

    $dados['enti_tx_matricula'] = [$matricula, 's'];
    $dados['enti_tx_status']    = [$status, 's'];
    $dados['enti_nb_empresa']   = [(string)$empresaId, 'i'];
    $dados['enti_nb_parametro'] = [(string)$parametroId, 'i'];

    /* Jornada e percentuais herdados do parâmetro quando não vieram — é o que
       a importação por CSV faz, e o sistema de origem não tem como saber
       percentual de hora extra daqui. */
    $par = umaLinha($conn,
        'SELECT para_tx_jornadaSemanal j, para_tx_jornadaSabado s,
                para_tx_percHESemanal p1, para_tx_percHEEx p2
           FROM parametro WHERE para_nb_id = ? LIMIT 1', 'i', [$parametroId]);
    foreach ([['enti_tx_jornadaSemanal', 'j'], ['enti_tx_jornadaSabado', 's'],
              ['enti_tx_percHESemanal', 'p1'], ['enti_tx_percHEEx', 'p2']] as [$col, $k]) {
        if (!isset($dados[$col]) && trim(strval($par[$k] ?? '')) !== '') {
            $dados[$col] = [strval($par[$k]), 's'];
        }
    }

    // ── Grava ────────────────────────────────────────────────────────────────
    mysqli_begin_transaction($conn);

    $existente = umaLinha($conn,
        'SELECT enti_nb_id FROM entidade WHERE enti_tx_matricula = ? LIMIT 1', 's', [$matricula]);

    if ($existente) {
        /* Já existe: completa só o que está vazio. Rodar de novo não desfaz
           correção feita à mão aqui dentro. */
        $entiId = (int)$existente['enti_nb_id'];
        $atual  = umaLinha($conn, 'SELECT * FROM entidade WHERE enti_nb_id = ? LIMIT 1', 'i', [$entiId]) ?? [];

        $preencher = [];
        foreach ($dados as $col => [$val, $tipo]) {
            if ($col === 'enti_tx_matricula') { continue; }
            $jaTem = trim(strval($atual[$col] ?? ''));
            if ($jaTem === '' || $jaTem === '0' || $jaTem === '0000-00-00') {
                $preencher[$col] = [$val, $tipo];
            }
        }

        if ($preencher) {
            $sets  = implode(', ', array_map(fn($c) => "`{$c}` = ?", array_keys($preencher)));
            $tipos = implode('', array_map(fn($d) => $d[1], $preencher)) . 'si';
            $vals  = array_merge(array_values(array_map(fn($d) => $d[0], $preencher)), [$agora, $entiId]);
            $st = mysqli_prepare($conn, "UPDATE entidade SET {$sets}, enti_tx_dataAtualiza = ? WHERE enti_nb_id = ?");
            if (!$st) { mysqli_rollback($conn); erroSql($conn, 'prepare update entidade'); }
            mysqli_stmt_bind_param($st, $tipos, ...$vals);
            if (!mysqli_stmt_execute($st)) { mysqli_stmt_close($st); mysqli_rollback($conn); erroSql($conn, 'update entidade'); }
            mysqli_stmt_close($st);
        }

        mysqli_commit($conn);
        return $ref + ['resultado' => 'atualizado', 'enti_nb_id' => $entiId,
                       'campos_preenchidos' => array_keys($preencher),
                       '_empresa_id' => $empresaId, '_email' => $v('email'),
                       '_nome' => $v('nome'), '_cpf' => soDigitos($v('cpf')),
                       '_rg' => $v('rg'), '_fone' => $v('fone1')];
    }

    // Novo: confere o login antes de gravar
    $login = $v('login') !== '' ? $v('login') : $matricula;
    $jaUsado = umaLinha($conn,
        "SELECT user_nb_id FROM user WHERE user_tx_status = 'ativo' AND user_tx_login = ? LIMIT 1",
        's', [$login]);
    if ($jaUsado) {
        mysqli_rollback($conn);
        return $ref + ['resultado' => 'recusado',
                       'erros' => ["Login já existe entre os usuários ativos: {$login}."]];
    }

    $dados['enti_tx_dataCadastro'] = [$hoje, 's'];
    if ($userServico > 0) { $dados['enti_nb_userCadastro'] = [(string)$userServico, 'i']; }

    $entiId = inserirLinha($conn, 'entidade', 'enti_nb_id', $dados);
    if (!$entiId) { mysqli_rollback($conn); erroSql($conn, 'insert entidade'); }

    /* Senha: md5(CPF), o mesmo que a tela faz, para o funcionário importado
       ficar igual aos demais. Quem mandar "senha" no payload troca isso. */
    $senhaClara = $v('senha') !== '' ? $v('senha') : soDigitos($v('cpf'));

    $dadosUser = [
        'user_tx_nome'         => [$v('nome'), 's'],
        'user_tx_nivel'        => [$v('ocupacao'), 's'],
        'user_tx_login'        => [$login, 's'],
        'user_tx_senha'        => [md5($senhaClara), 's'],
        'user_tx_status'       => [$status, 's'],
        'user_nb_entidade'     => [(string)$entiId, 'i'],
        'user_tx_cpf'          => [soDigitos($v('cpf')), 's'],
        'user_tx_dataCadastro' => [$agora, 's'],
    ];
    foreach ([['user_tx_nascimento', 'enti_tx_nascimento', 's'], ['user_tx_rg', 'enti_tx_rg', 's'],
              ['user_nb_cidade', 'enti_nb_cidade', 'i'], ['user_tx_email', 'enti_tx_email', 's'],
              ['user_tx_fone', 'enti_tx_fone1', 's']] as [$destino, $origem, $tipo]) {
        if (isset($dados[$origem])) { $dadosUser[$destino] = [$dados[$origem][0], $tipo]; }
    }
    $dadosUser['user_nb_empresa'] = [(string)$empresaId, 'i'];
    if ($userServico > 0) { $dadosUser['user_nb_userCadastro'] = [(string)$userServico, 'i']; }

    $userId = inserirLinha($conn, 'user', 'user_nb_id', $dadosUser);
    if (!$userId) { mysqli_rollback($conn); erroSql($conn, 'insert user'); }

    mysqli_commit($conn);
    return $ref + ['resultado' => 'criado', 'enti_nb_id' => $entiId,
                   'user_nb_id' => $userId, 'login' => $login,
                   '_empresa_id' => $empresaId, '_email' => $v('email'),
                   '_nome' => $v('nome'), '_cpf' => soDigitos($v('cpf')),
                   '_rg' => $v('rg'), '_fone' => $v('fone1')];
}

/** Tira as chaves internas antes de a rota publicar o item na resposta. */
function funcionarioResultadoPublico(array $item): array {
    foreach (array_keys($item) as $k) {
        if (is_string($k) && str_starts_with($k, '_')) { unset($item[$k]); }
    }
    return $item;
}
