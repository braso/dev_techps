<?php
/**
 * API de Admissão com Assinatura — TechPS Jornada
 *
 * Uma chamada só faz o que antes eram três telas:
 *
 *   1. cadastra o colaborador (mesmo cadastro de api/funcionarios.php)
 *   2. recebe o documento e cria a solicitação de assinatura
 *   3. manda o link para o colaborador assinar
 *
 * Daí em diante o sistema segue sozinho, sem nada de novo: quando o
 * colaborador assina, assinar.php chama enviarEmailProximo() e a governança
 * recebe o link. Quando o último assina, o mesmo assinar.php finaliza com
 * ICP-Brasil e grava o PDF na pasta de cada assinante marcado e na pasta da
 * empresa.
 *
 * Autenticação: header  X-Api-Key: <chave>   (FUNCIONARIOS_API_KEY no .env)
 *
 * Corpo, de duas formas:
 *
 *   multipart/form-data   arquivo=<PDF>  dados=<JSON>
 *   application/json      { ..., "documento": { "arquivo_base64": "..." } }
 *
 * Reenvio: mande "referencia_externa". A segunda chamada com a mesma
 * referência NÃO cria outra solicitação nem manda outro link — devolve a que
 * já existe. Sem ela, reenviar manda um segundo e-mail para a mesma pessoa.
 *
 * Por que RG e telefone entram como obrigatórios aqui e não em
 * /api/funcionarios: a tela de assinatura confere a identidade de quem assina,
 * e sem e-mail não há para onde mandar o link. Cadastrar sem eles cria um
 * colaborador que não consegue assinar nada — melhor recusar na entrada.
 */

require_once __DIR__ . '/_funcionarios_lib.php';

/* Além dos seis de /api/funcionarios. Sem e-mail não há para onde mandar o
   link; RG e telefone a tela de assinatura usa para conferir quem assina. */
const ADMISSAO_EXIGIDOS = ['email', 'rg', 'fone1'];

/* Rede de segurança: no PHP 8 o mysqli lança exceção, e qualquer uma que
   escape daqui sairia como página de erro com o texto do banco dentro - nome de
   tabela, de coluna e de chave entregues a quem chamou. Aqui vira JSON, com o
   detalhe só no log do servidor. */
set_exception_handler(function (Throwable $e): void {
    error_log('[api/admissao] exceção não tratada: ' . $e->getMessage()
        . ' em ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) {
        jsonError(500, 'Erro interno ao processar a admissão. '
            . 'Nada foi enviado para assinatura. Tente novamente.');
    }
});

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
    jsonError(405, 'Método não permitido. Use POST para admitir.');
}

// ── .env ──────────────────────────────────────────────────────────────────────

$loadEnvPath = __DIR__ . '/../load_env.php';
if (!file_exists($loadEnvPath)) {
    error_log('[api/admissao] load_env.php não encontrado');
    jsonError(500, 'Configuração indisponível.');
}
require_once $loadEnvPath;

// ── Autenticação, antes de tocar no banco ─────────────────────────────────────

$apiKeyEsperada = trim(strval($_ENV['FUNCIONARIOS_API_KEY'] ?? ''));
$apiKey = trim(strval($_SERVER['HTTP_X_API_KEY'] ?? ($_SERVER['HTTP_X_APIKEY'] ?? '')));

if ($apiKeyEsperada === '') {
    error_log('[api/admissao] FUNCIONARIOS_API_KEY não configurada');
    jsonError(500, 'Serviço não configurado.');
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
    error_log('[api/admissao] falha de conexão: ' . mysqli_connect_error());
    jsonError(503, 'Banco de dados indisponível.');
}
$conn->set_charset('utf8mb4');

require_once __DIR__ . '/../assinatura/integracao/assinatura_integracao.php';

// ── GET: conferir a chave ─────────────────────────────────────────────────────

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    jsonOk([
        'recurso'     => 'status',
        'autenticado' => true,
        'mensagem'    => 'Chave válida. Use POST para admitir com assinatura.',
        'obrigatorios' => [
            'funcionario' => array_values(array_unique(array_merge(OBRIGATORIOS, ADMISSAO_EXIGIDOS))),
            'governanca'  => ['nome', 'email', 'cpf', 'rg'],
            'documento'   => ['arquivo (multipart) ou documento.arquivo_base64'],
        ],
    ]);
}

// ── Leitura do corpo: multipart ou JSON ───────────────────────────────────────

/**
 * Devolve [payload, conteudoDoPdf, nomeDoArquivo].
 * O PDF chega como bytes em memória, venha de upload ou de base64.
 */
function admissaoLerEntrada(): array {
    $tipo = strtolower(trim(strval($_SERVER['CONTENT_TYPE'] ?? '')));

    if (strpos($tipo, 'multipart/form-data') === 0) {
        $bruto = trim(strval($_POST['dados'] ?? ''));
        if ($bruto === '') {
            jsonError(400, 'Em multipart, mande os campos no parâmetro "dados", como JSON.');
        }
        $payload = json_decode($bruto, true);
        if (!is_array($payload)) {
            jsonError(400, 'O parâmetro "dados" não é um JSON válido.');
        }

        if (!isset($_FILES['arquivo']) || !is_array($_FILES['arquivo'])) {
            jsonError(400, 'Arquivo ausente. Mande o PDF no campo "arquivo".');
        }
        $f = $_FILES['arquivo'];
        if ((int)($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            jsonError(400, 'Falha no upload do arquivo (código ' . (int)($f['error'] ?? -1) . ').');
        }
        $conteudo = @file_get_contents(strval($f['tmp_name'] ?? ''));
        if ($conteudo === false || $conteudo === '') {
            jsonError(400, 'Arquivo enviado está vazio.');
        }
        return [$payload, $conteudo, strval($f['name'] ?? 'documento.pdf')];
    }

    $corpo = file_get_contents('php://input');
    $payload = json_decode($corpo, true);
    if (!is_array($payload)) {
        jsonError(400, 'Corpo da requisição não é um JSON válido.');
    }
    $doc = is_array($payload['documento'] ?? null) ? $payload['documento'] : [];
    $b64 = trim(strval($doc['arquivo_base64'] ?? ''));
    if ($b64 === '') {
        jsonError(400, 'Documento ausente. Em JSON, mande documento.arquivo_base64.');
    }
    /* Alguns clientes mandam o data URI inteiro. Aceitar é mais barato que
       explicar por que "data:application/pdf;base64," derruba a chamada. */
    if (strpos($b64, 'base64,') !== false) {
        $b64 = substr($b64, strpos($b64, 'base64,') + 7);
    }
    $conteudo = base64_decode(preg_replace('/\s+/', '', $b64), true);
    if ($conteudo === false || $conteudo === '') {
        jsonError(400, 'documento.arquivo_base64 não é base64 válido.');
    }
    return [$payload, $conteudo, trim(strval($doc['nome'] ?? 'documento.pdf'))];
}

// ── POST ──────────────────────────────────────────────────────────────────────

[$payload, $pdfBytes, $nomeArquivo] = admissaoLerEntrada();

/* Confere que é PDF de verdade, pelos bytes. A camada de assinatura só olha a
   extensão, e extensão é o que o cliente disser que é. */
if (substr($pdfBytes, 0, 5) !== '%PDF-') {
    jsonError(400, 'O arquivo enviado não é um PDF.');
}
$limiteMb = (int)($_ENV['ADMISSAO_TAMANHO_MAXIMO_MB'] ?? 20);
if (strlen($pdfBytes) > $limiteMb * 1024 * 1024) {
    jsonError(413, "Documento maior que {$limiteMb} MB.");
}

$funcionario = is_array($payload['funcionario'] ?? null) ? $payload['funcionario'] : [];
$governanca  = is_array($payload['governanca'] ?? null) ? $payload['governanca'] : [];
$documento   = is_array($payload['documento'] ?? null) ? $payload['documento'] : [];
$referencia  = trim(strval($payload['referencia_externa'] ?? ''));

if (!$funcionario) {
    jsonError(400, 'Objeto "funcionario" ausente.');
}
/* Quem conhece /api/funcionarios, que recebe lote, tenta mandar lista aqui.
   Sem esta checagem, os campos ficam um nivel mais fundo e a resposta acusa
   "email ausente" com o e-mail logo ali - mensagem que manda o integrador
   procurar no lugar errado. */
if (ehListaJson($funcionario)) {
    jsonError(400, 'O campo "funcionario" deve ser um objeto, não uma lista. '
        . 'Esta rota admite um colaborador por chamada, porque cada admissão tem '
        . 'o seu documento e a sua fila de assinatura. Para cadastrar vários de '
        . 'uma vez, sem assinatura, use /api/funcionarios.');
}
if (!ehListaJson($governanca)) {
    jsonError(400, 'O campo "governanca" deve ser uma lista de objetos, '
        . 'mesmo quando houver um único assinante.');
}
/* Documento que so o colaborador assina - recibo de entrega, codigo de
   conduta - e caso legitimo: manda "governanca": []. Mas a LISTA VAZIA tem de
   ser explicita. Aceitar a chave ausente faria um erro de digitacao no nome do
   campo ("governansa") virar, calado, um documento sem a contra-assinatura da
   empresa - e ninguem perceberia antes de precisar dele. */
if (!array_key_exists('governanca', $payload)) {
    jsonError(400, 'Campo "governanca" ausente. Informe a lista de quem assina '
        . 'pela empresa depois do colaborador. Se este documento deve ser '
        . 'assinado só pelo colaborador, mande "governanca": [] — a lista vazia '
        . 'precisa ser explícita.');
}

// ── Validação própria desta rota ──────────────────────────────────────────────

$erros = [];

foreach (ADMISSAO_EXIGIDOS as $campo) {
    if (trim(strval($funcionario[$campo] ?? '')) === '') {
        $erros[] = "Campo obrigatório ausente em funcionario: {$campo}.";
    }
}
$emailFunc = trim(strval($funcionario['email'] ?? ''));
if ($emailFunc !== '' && !filter_var($emailFunc, FILTER_VALIDATE_EMAIL)) {
    $erros[] = 'E-mail do colaborador inválido.';
}
if (trim(strval($funcionario['rg'] ?? '')) !== '' && strlen(soDigitos(strval($funcionario['rg']))) < 3) {
    $erros[] = 'RG do colaborador com menos de 3 dígitos.';
}

$govNorm = [];
foreach ($governanca as $i => $g) {
    if (!is_array($g)) {
        $erros[] = "Item " . $i . " de governanca não é um objeto.";
        continue;
    }
    $nome  = trim(strval($g['nome'] ?? ''));
    $email = trim(strval($g['email'] ?? ''));
    $cpf   = soDigitos(strval($g['cpf'] ?? ''));
    $rg    = trim(strval($g['rg'] ?? ''));
    if ($nome === '')  { $erros[] = "Governança " . ($i + 1) . ": nome ausente."; }
    if ($email === '') { $erros[] = "Governança " . ($i + 1) . ": e-mail ausente."; }
    elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $erros[] = "Governança " . ($i + 1) . ": e-mail inválido.";
    }
    /* CPF e RG não são enfeite: a tela de assinatura confere os dois contra o
       cadastro antes de aceitar a assinatura. Governança sem eles recebe o
       link e trava na hora de assinar, que é o pior lugar para descobrir. */
    if (!cpfValido($cpf))              { $erros[] = "Governança " . ($i + 1) . ": CPF inválido."; }
    if (strlen(soDigitos($rg)) < 3)    { $erros[] = "Governança " . ($i + 1) . ": RG ausente ou curto demais."; }
    $govNorm[] = [
        'nome'   => $nome,
        'email'  => $email,
        'cpf'    => $cpf,
        'rg'     => $rg,
        'funcao' => trim(strval($g['funcao'] ?? '')) !== '' ? trim(strval($g['funcao'])) : 'Governança',
        'ordem'  => (int)($g['ordem'] ?? 0),
        /* Carregado junto porque a lista é reordenada depois: ler de
           $governanca[$i] lá na frente pegaria o item errado. */
        'salvar' => strtolower(trim(strval($g['salvar_documento_funcionario'] ?? 'nao'))) === 'sim' ? 'sim' : 'nao',
    ];
}

if ($erros) {
    jsonError(422, 'Dados insuficientes.', ['erros' => $erros]);
}

/* signatarios_externos tem UNIQUE em CPF, RG e e-mail. Conferir ANTES de
   cadastrar o colaborador: se o conflito só aparecesse na hora de gravar a
   governança, o colaborador já estaria criado e a chamada voltaria 500 com o
   erro do banco - trabalho pela metade e mensagem que não ajuda ninguém. */
foreach ($govNorm as $i => $g) {
    $porEmail = umaLinha($conn,
        'SELECT sign_nb_id FROM signatarios_externos
          WHERE LOWER(TRIM(sign_tx_email)) = ? LIMIT 1', 's', [mb_strtolower($g['email'])]);
    if ($porEmail) {
        continue; // E a mesma pessoa: o cadastro dela sera reaproveitado.
    }
    $conflito = umaLinha($conn,
        "SELECT sign_tx_email,
                CASE WHEN REPLACE(REPLACE(REPLACE(sign_tx_cpf,'.',''),'-',''),' ','') = ?
                     THEN 'CPF' ELSE 'RG' END AS campo
           FROM signatarios_externos
          WHERE REPLACE(REPLACE(REPLACE(sign_tx_cpf,'.',''),'-',''),' ','') = ?
             OR REPLACE(REPLACE(REPLACE(sign_tx_rg,'.',''),'-',''),' ','')
                = REPLACE(REPLACE(REPLACE(?,'.',''),'-',''),' ','')
          LIMIT 1",
        'sss', [$g['cpf'], $g['cpf'], $g['rg']]);
    if ($conflito) {
        $campo = strval($conflito['campo']);
        jsonError(422, 'Dados da governança em conflito com um cadastro existente.', [
            'erros' => ["Governança " . ($i + 1) . ": o {$campo} informado já pertence a "
                      . "outro assinante, cadastrado com e-mail diferente. Use o mesmo "
                      . "e-mail do cadastro dessa pessoa, ou corrija o {$campo}."],
        ]);
    }
}

// ── Reenvio: a mesma referência não cria outra solicitação ────────────────────

$grupoEnvio = $referencia !== '' ? ('adm:' . substr($referencia, 0, 56)) : '';

if ($grupoEnvio !== '') {
    assinatura_integracao_ensureTables($conn);
    $ja = umaLinha($conn,
        'SELECT id, id_documento, caminho_arquivo, status
           FROM solicitacoes_assinatura WHERE grupo_envio = ? ORDER BY id DESC LIMIT 1',
        's', [$grupoEnvio]);
    if ($ja) {
        jsonOk([
            'resultado'  => 'ja_processado',
            'mensagem'   => 'Esta referência já foi admitida. Nenhum e-mail novo foi enviado.',
            'referencia_externa' => $referencia,
            'assinatura' => [
                'id_solicitacao' => (int)$ja['id'],
                'id_documento'   => strval($ja['id_documento']),
                'status'         => strval($ja['status']),
            ],
        ]);
    }
}

// ── 1. Cadastra o colaborador ─────────────────────────────────────────────────

$userServico = (int)($_ENV['FUNCIONARIOS_API_USER_ID'] ?? 0);
$res = funcionarioProcessarItem($conn, $funcionario, 0, $userServico);

if ($res['resultado'] === 'recusado') {
    /* Nada de documento nem de e-mail: sem colaborador não há a quem mandar. */
    jsonError(422, 'Colaborador não pôde ser cadastrado.', [
        'funcionario' => funcionarioResultadoPublico($res),
    ]);
}

$entiId    = (int)($res['enti_nb_id'] ?? 0);
$empresaId = (int)($res['_empresa_id'] ?? 0);
$nomeFunc  = strval($res['_nome'] ?? '');
$emailFunc = $emailFunc !== '' ? $emailFunc : strval($res['_email'] ?? '');
$cpfFunc   = strval($res['_cpf'] ?? '');

if ($entiId <= 0) {
    error_log('[api/admissao] cadastro sem enti_nb_id');
    jsonError(500, 'Falha ao cadastrar o colaborador.');
}

// ── 2. Grava o PDF ────────────────────────────────────────────────────────────

$dirTmp = dirname(__DIR__) . '/assinatura/uploads/tmp';
if (!is_dir($dirTmp) && !@mkdir($dirTmp, 0775, true) && !is_dir($dirTmp)) {
    error_log('[api/admissao] não consegui criar ' . $dirTmp);
    jsonError(500, 'Falha ao preparar o documento.');
}

$nomeSeguro = preg_replace('/[^A-Za-z0-9._-]+/', '_', $nomeArquivo);
if ($nomeSeguro === '' || strtolower(pathinfo($nomeSeguro, PATHINFO_EXTENSION)) !== 'pdf') {
    $nomeSeguro = 'documento.pdf';
}
$caminhoTmp = $dirTmp . '/adm_' . date('YmdHis') . '_' . bin2hex(random_bytes(6)) . '.pdf';
if (@file_put_contents($caminhoTmp, $pdfBytes) === false) {
    error_log('[api/admissao] falha ao gravar ' . $caminhoTmp);
    jsonError(500, 'Falha ao gravar o documento.');
}

// ── 3. Monta a fila: colaborador primeiro, governança depois ─────────────────

/* Ordem 1 é sempre o colaborador. Não é preferência: o caminho de finalização
   com ICP (processar_finalizacao.php) resolve a entidade do documento pelo
   PRIMEIRO assinante da fila. Com a governança em primeiro, o PDF assinado
   iria para a pasta dela, não para a do recém-admitido. */
$signatarios = [[
    'enti_nb_id' => $entiId,
    'nome'       => $nomeFunc,
    'email'      => $emailFunc,
    'cpf'        => $cpfFunc,
    'funcao'     => trim(strval($documento['funcao_colaborador'] ?? '')) !== ''
                        ? trim(strval($documento['funcao_colaborador'])) : 'Colaborador',
    'ordem'      => 1,
    'salvar_documento_funcionario' => 'sim',
]];

usort($govNorm, fn($a, $b) => ($a['ordem'] ?: 99) <=> ($b['ordem'] ?: 99));

/* A governança precisa existir em signatarios_externos: é de lá que a tela de
   assinatura tira o CPF e o RG para conferir com o que a pessoa digita. Sem
   esse cadastro ela recebe o link e não consegue assinar. Por e-mail, e só
   completando o que falta — ninguém tem dado sobrescrito por uma integração. */
foreach ($govNorm as $g) {
    $ja = umaLinha($conn,
        'SELECT sign_nb_id, sign_tx_cpf, sign_tx_rg FROM signatarios_externos
          WHERE LOWER(TRIM(sign_tx_email)) = ? LIMIT 1', 's', [mb_strtolower($g['email'])]);
    if ($ja) {
        $faltando = [];
        if (soDigitos(strval($ja['sign_tx_cpf'] ?? '')) === '') { $faltando['sign_tx_cpf'] = $g['cpf']; }
        if (trim(strval($ja['sign_tx_rg'] ?? '')) === '')       { $faltando['sign_tx_rg']  = $g['rg']; }
        if ($faltando) {
            $sets = implode(', ', array_map(fn($c) => "`{$c}` = ?", array_keys($faltando)));
            $st = mysqli_prepare($conn, "UPDATE signatarios_externos SET {$sets} WHERE sign_nb_id = ?");
            if ($st) {
                $vals = array_values($faltando);
                $vals[] = (int)$ja['sign_nb_id'];
                mysqli_stmt_bind_param($st, str_repeat('s', count($faltando)) . 'i', ...$vals);
                @mysqli_stmt_execute($st);
                mysqli_stmt_close($st);
            }
        }
        /* Inativo não serve: a consulta da assinatura filtra por status ativo. */
        $st = mysqli_prepare($conn, "UPDATE signatarios_externos SET sign_tx_status = 'ativo' WHERE sign_nb_id = ? LIMIT 1");
        if ($st) {
            $id = (int)$ja['sign_nb_id'];
            mysqli_stmt_bind_param($st, 'i', $id);
            @mysqli_stmt_execute($st);
            mysqli_stmt_close($st);
        }
        continue;
    }

    $st = mysqli_prepare($conn,
        "INSERT INTO signatarios_externos
            (sign_tx_nome, sign_tx_cpf, sign_tx_rg, sign_tx_email, sign_nb_empresa, sign_tx_status, sign_tx_dataCadastro)
         VALUES (?, ?, ?, ?, NULLIF(?,0), 'ativo', ?)");
    if ($st) {
        $agoraSig = date('Y-m-d H:i:s');
        mysqli_stmt_bind_param($st, 'ssssis', $g['nome'], $g['cpf'], $g['rg'], $g['email'], $empresaId, $agoraSig);
        /* O conflito ja foi conferido la em cima, mas entre aquela consulta e
           este INSERT cabe outra chamada gravando a mesma pessoa. Sem o try, a
           corrida vira 500 com o erro do banco na cara do cliente. */
        try {
            mysqli_stmt_execute($st);
        } catch (Throwable $e) {
            error_log('[api/admissao] falha ao cadastrar signatário externo: ' . $e->getMessage());
            mysqli_stmt_close($st);
            jsonError(409, 'Não foi possível cadastrar a governança: os dados conflitam '
                . 'com um cadastro existente. Confira CPF, RG e e-mail e reenvie.');
        }
        mysqli_stmt_close($st);
    }
}

foreach ($govNorm as $i => $g) {
    $signatarios[] = [
        'enti_nb_id' => 0,
        'nome'       => $g['nome'],
        'email'      => $g['email'],
        'cpf'        => $g['cpf'],
        'funcao'     => $g['funcao'],
        'ordem'      => $i + 2,
        /* A governança costuma ser quem assina pela empresa, não um
           colaborador com pasta. Quem quiser a cópia na pasta dela manda
           salvar_documento_funcionario: "sim" no item. */
        'salvar_documento_funcionario' => $g['salvar'],
    ];
}

// ── 4. Cria a solicitação e manda o primeiro link ────────────────────────────

$validarIcp = strtolower(trim(strval($documento['validar_icp'] ?? 'sim'))) === 'nao' ? 'nao' : 'sim';
$salvarEmpresa = strtolower(trim(strval($documento['salvar_documentos_empresa'] ?? 'sim'))) === 'nao' ? 'nao' : 'sim';

$opts = [
    'nome_arquivo_original'     => $nomeSeguro,
    'tipo_documento_id'         => (int)($documento['tipo_documento_id'] ?? 0),
    'validar_icp'               => $validarIcp,
    'modo_envio'                => 'governanca',
    'grupo_envio'               => $grupoEnvio,
    'empresa_id'                => $empresaId,
    'salvar_documentos_empresa' => $salvarEmpresa,
    'preservar_assinaturas'     => strtolower(trim(strval($documento['preservar_assinaturas'] ?? 'nao'))) === 'sim' ? 'sim' : 'nao',
    'apagar_origem'             => true,
];
if ((int)($documento['prazo_dias'] ?? 0) > 0) {
    $opts['prazo_expiracao_dias'] = (int)$documento['prazo_dias'];
}

$envio = assinatura_integracao_enviarDocumentoParaMultiplosAssinantes(
    $conn, $caminhoTmp, $signatarios, $opts
);

if (empty($envio['ok'])) {
    @unlink($caminhoTmp);
    /* O colaborador FICA cadastrado. É de propósito: o cadastro é idempotente
       pela matrícula, então reenviar a mesma chamada conserta sozinho, sem
       duplicar ninguém. Desfazer seria pior — apagaria um cadastro que pode
       já ter sido usado. */
    error_log('[api/admissao] falha na assinatura: ' . strval($envio['error'] ?? ''));
    jsonError(502, 'Colaborador cadastrado, mas a solicitação de assinatura falhou: '
        . strval($envio['error'] ?? 'erro desconhecido') . ' Reenvie a mesma chamada.', [
        'funcionario' => funcionarioResultadoPublico($res),
    ]);
}

// ── Resposta ──────────────────────────────────────────────────────────────────

/* Os links são a credencial de quem assina. Vão na resposta porque quem tem a
   chave da API é a própria empresa, e sem eles não há como reenviar a um
   colaborador cujo e-mail voltou — nem como testar fora de um servidor com
   SMTP. Para esconder: ADMISSAO_OCULTAR_LINKS=1 no .env. */
$ocultar = trim(strval($_ENV['ADMISSAO_OCULTAR_LINKS'] ?? '')) === '1';
$baseUrl = function_exists('assinatura_getBaseUrl') ? assinatura_getBaseUrl() : '';

/* Lido do banco, não do retorno da função: lá os tokens vêm como lista solta
   de strings, sem dizer de quem é cada um. A tabela já tem nome, e-mail,
   função e ordem amarrados ao token certo. */
$lista = [];
$idSolic = (int)($envio['id_solicitacao'] ?? 0);
$st = mysqli_prepare($conn,
    'SELECT ordem, nome, email, funcao, token, status
       FROM assinantes WHERE id_solicitacao = ? ORDER BY ordem ASC, id ASC');
if ($st) {
    mysqli_stmt_bind_param($st, 'i', $idSolic);
    mysqli_stmt_execute($st);
    $rs = mysqli_stmt_get_result($st);
    while ($rs && $a = mysqli_fetch_assoc($rs)) {
        $item = [
            'ordem'  => (int)$a['ordem'],
            'nome'   => strval($a['nome']),
            'email'  => strval($a['email']),
            'funcao' => strval($a['funcao']),
            'status' => strval($a['status']),
        ];
        if (!$ocultar && $baseUrl !== '' && trim(strval($a['token'])) !== '') {
            $item['link'] = $baseUrl . '/assinar_via_link.php?token=' . urlencode(strval($a['token']));
        }
        $lista[] = $item;
    }
    mysqli_stmt_close($st);
}

jsonOk([
    'resultado'          => 'admitido',
    'referencia_externa' => $referencia !== '' ? $referencia : null,
    'funcionario'        => funcionarioResultadoPublico($res),
    'assinatura'         => [
        'id_solicitacao'  => (int)($envio['id_solicitacao'] ?? 0),
        'id_documento'    => strval($envio['id_documento'] ?? ''),
        'validar_icp'     => $validarIcp,
        'salvar_empresa'  => $salvarEmpresa,
        'empresa_id'      => $empresaId,
        'qtd_assinantes'  => (int)($envio['qtd_assinantes'] ?? 0),
        'assinantes'      => $lista,
    ],
]);
