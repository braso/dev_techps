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

/* As validações, normalizações e o upsert por matrícula moram em
   _funcionarios_lib.php, porque a rota de admissão (admissao.php) precisa do
   mesmo cadastro. Duas cópias divergiriam na primeira correção feita só de um
   lado. Aqui fica o que é desta rota: HTTP, autenticação e o lote. */
require_once __DIR__ . '/_funcionarios_lib.php';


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
    if (!is_array($item)) {
        $result[] = ['posicao' => $pos, 'resultado' => 'recusado',
                     'erros' => ['Item não é um objeto JSON.']];
        $recusados++;
        continue;
    }

    $r = funcionarioProcessarItem($conn, $item, $pos, $userServico);
    $result[] = funcionarioResultadoPublico($r);

    if     ($r['resultado'] === 'criado')     { $criados++; }
    elseif ($r['resultado'] === 'atualizado') { $atualizados++; }
    else                                      { $recusados++; }
}


jsonOk([
    'recebidos'   => count($itens),
    'criados'     => $criados,
    'atualizados' => $atualizados,
    'recusados'   => $recusados,
    'itens'       => $result,
]);
