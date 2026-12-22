<?php
/**
 * API de Cadastro de Funcionário — TechPS Jornada
 *
 * Recebe funcionários de outro sistema e cadastra aqui. Feita para alimentar
 * uma automação: aceita um funcionário ou um lote, responde item a item e
 * nunca derruba o lote inteiro por causa de um registro ruim.
 *
 * Autenticação: header  X-Api-Key: <chave>   (FUNCIONARIOS_API_KEY no .env)
 *
 * Endpoints:
 *   GET  ?recurso=status     → confere se a chave está valendo, sem gravar nada
 *   GET  ?recurso=campos     → devolve os campos aceitos e quais são obrigatórios
 *   POST                     → cadastra (ou completa) um ou mais funcionários
 *
 * CAMPOS OBRIGATÓRIOS (6):
 *   matricula, nome, cpf, empresa, ocupacao, admissao
 * Todo o resto é opcional. O parâmetro de jornada, se não vier, é herdado da
 * empresa.
 *
 * O QUE ELA GRAVA
 *   1. entidade  — o funcionário
 *   2. user      — o login, senha = md5(CPF), igual ao que a tela faz
 *   As duas dentro de uma transação: erro em qualquer ponto desfaz o item.
 *   NÃO cria perfil de acesso: isso continua sendo feito em Permissões de
 *   Usuário. O funcionário entra enxergando só o que o nível dele permite.
 *
 * SE A MATRÍCULA JÁ EXISTE
 *   Não duplica e não sobrescreve: completa apenas os campos que estão
 *   vazios no registro atual, igual à importação por CSV. Assim a automação
 *   pode rodar de novo sem desfazer correção feita à mão no sistema.
 *
 * SOBRE A SENHA
 *   A senha inicial é md5(CPF), o mesmo que a tela faz — é o que mantém o
 *   funcionário importado igual a todos os outros, inclusive para quem avisa
 *   a pessoa de que a senha é o CPF. Como o CPF não é segredo, quem quiser
 *   fechar isso pode mandar o campo "senha" no payload.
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

function jsonError(int $httpCode, string $mensagem): void {
    header('Content-Type: application/json; charset=utf-8');
    http_response_code($httpCode);
    echo json_encode(
        ['ok' => false, 'erro' => $mensagem],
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

// ── Método e CORS ─────────────────────────────────────────────────────────────

$corsOrigem = trim(strval($_ENV['FUNCIONARIOS_CORS_ORIGIN'] ?? ''));
if ($corsOrigem !== '') {
    header('Access-Control-Allow-Origin: ' . $corsOrigem);
    header('Vary: Origin');
}
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: X-Api-Key, Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}
if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'POST'], true)) {
    jsonError(405, 'Método não permitido. Use POST para cadastrar.');
}

// ── .env ──────────────────────────────────────────────────────────────────────

$loadEnvPath = __DIR__ . '/../load_env.php';
if (!file_exists($loadEnvPath)) {
    jsonError(500, 'Configuração do servidor incompleta.');
}
require_once $loadEnvPath;

// ── Autenticação, antes de tocar no banco ─────────────────────────────────────
/* Na ordem inversa, uma requisição sem chave abriria conexão e, com o banco
   fora do ar, receberia de volta o erro de conexão — host e usuário do banco
   entregues a quem não provou nada. */
$apiKey = trim(strval($_SERVER['HTTP_X_API_KEY'] ?? $_SERVER['HTTP_X_APIKEY'] ?? ''));
$apiKeyEsperada = trim(strval($_ENV['FUNCIONARIOS_API_KEY'] ?? ''));

if ($apiKeyEsperada === '') {
    error_log('[api/funcionarios] FUNCIONARIOS_API_KEY não definida no .env');
    jsonError(500, 'Configuração do servidor incompleta.');
}
if ($apiKey === '' || !hash_equals($apiKeyEsperada, $apiKey)) {
    jsonError(401, 'Não autorizado. Informe a chave no header X-Api-Key.');
}

// ── Banco ─────────────────────────────────────────────────────────────────────

$conn = @mysqli_connect(
    $_ENV['DB_HOST'] ?? '', $_ENV['DB_USER'] ?? '',
    $_ENV['DB_PASSWORD'] ?? '', $_ENV['DB_NAME'] ?? ''
);
if (!$conn) {
    error_log('[api/funcionarios] falha de conexão: ' . mysqli_connect_error());
    jsonError(503, 'Banco de dados indisponível.');
}
$conn->set_charset('utf8mb4');

// ── GET: conferir a chave e listar os campos ──────────────────────────────────

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $recurso = strtolower(trim(strval($_GET['recurso'] ?? 'status')));

    if ($recurso === 'status') {
        jsonOk(['recurso' => 'status', 'autenticado' => true,
                'mensagem' => 'Chave válida. Use POST para cadastrar.']);
    }
    if ($recurso === 'campos') {
        $lista = [];
        foreach (camposAceitos() as $chave => $def) {
            $lista[$chave] = ['coluna' => $def[0], 'obrigatorio' => in_array($chave, OBRIGATORIOS, true)];
        }
        /* empresa e parametro não estão em camposAceitos porque entram por
           resolvedor próprio, mas o integrador precisa vê-los na lista. */
        $lista['empresa']   = ['coluna' => 'enti_nb_empresa',  'obrigatorio' => true];
        $lista['parametro'] = ['coluna' => 'enti_nb_parametro', 'obrigatorio' => false];
        $lista['login']     = ['coluna' => 'user_tx_login',     'obrigatorio' => false];
        $lista['senha']     = ['coluna' => 'user_tx_senha',     'obrigatorio' => false];
        jsonOk(['recurso' => 'campos', 'obrigatorios' => OBRIGATORIOS,
                'ocupacoes' => OCUPACOES, 'campos' => $lista]);
    }
    jsonError(400, 'Recurso desconhecido. Use recurso=status ou recurso=campos.');
}

// ── POST: cadastrar ───────────────────────────────────────────────────────────

$corpo = file_get_contents('php://input');
$payload = json_decode($corpo, true);
if (!is_array($payload)) {
    jsonError(400, 'Corpo da requisição não é um JSON válido.');
}

/* Aceita os dois formatos: um funcionário solto ou um lote. Quem integra não
   deveria ter que montar um envelope para mandar uma pessoa só. */
$itens = (isset($payload['funcionarios']) && is_array($payload['funcionarios']))
    ? $payload['funcionarios']
    : [$payload];

if (count($itens) === 0) {
    jsonError(400, 'Nenhum funcionário informado.');
}
if (count($itens) > 500) {
    jsonError(413, 'Lote grande demais. Envie no máximo 500 funcionários por chamada.');
}

/* Usuário de serviço que assina os cadastros. Sem ele, enti_nb_userCadastro
   ficaria nulo e não haveria como saber que o registro veio da API. */
$userServico = (int)($_ENV['FUNCIONARIOS_API_USER_ID'] ?? 0);

$agora   = date('Y-m-d H:i:s');
$hoje    = date('Y-m-d');
$campos  = camposAceitos();
$result  = [];
$criados = $atualizados = $recusados = 0;

foreach ($itens as $pos => $item) {
    $ref = ['posicao' => $pos];
    if (!is_array($item)) {
        $result[] = $ref + ['resultado' => 'recusado', 'erros' => ['Item não é um objeto JSON.']];
        $recusados++;
        continue;
    }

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
        $result[] = $ref + ['resultado' => 'recusado', 'erros' => $erros];
        $recusados++;
        continue;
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
        $result[] = $ref + ['resultado' => 'recusado', 'erros' => $erros];
        $recusados++;
        continue;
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
        $result[] = $ref + ['resultado' => 'recusado', 'erros' => $erros];
        $recusados++;
        continue;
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
        $result[] = $ref + ['resultado' => 'atualizado', 'enti_nb_id' => $entiId,
                            'campos_preenchidos' => array_keys($preencher)];
        $atualizados++;
        continue;
    }

    // Novo: confere o login antes de gravar
    $login = $v('login') !== '' ? $v('login') : $matricula;
    $jaUsado = umaLinha($conn,
        "SELECT user_nb_id FROM user WHERE user_tx_status = 'ativo' AND user_tx_login = ? LIMIT 1",
        's', [$login]);
    if ($jaUsado) {
        mysqli_rollback($conn);
        $result[] = $ref + ['resultado' => 'recusado',
                            'erros' => ["Login já existe entre os usuários ativos: {$login}."]];
        $recusados++;
        continue;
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
    $result[] = $ref + ['resultado' => 'criado', 'enti_nb_id' => $entiId,
                        'user_nb_id' => $userId, 'login' => $login];
    $criados++;
}

jsonOk([
    'recebidos'   => count($itens),
    'criados'     => $criados,
    'atualizados' => $atualizados,
    'recusados'   => $recusados,
    'itens'       => $result,
]);
