<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Execute este arquivo via CLI.\n");
    exit(1);
}

$argumentos = getopt('', ['integration', 'endosso-runtime', 'json', 'help']);
if (isset($argumentos['help'])) {
    $ajuda = <<<TXT
Uso:
  php armazem_paraiba/testes_regressao/run.php [--integration] [--endosso-runtime] [--json]

Flags:
  --integration       Executa os testes que dependem de banco e dados reais.
  --endosso-runtime   Inclui endosso.php e valida helpers de runtime.
  --json              Exibe o resumo final em JSON.
TXT;
    fwrite(STDOUT, $ajuda . "\n");
    exit(0);
}

$moduleDir = __DIR__;
$appDir = dirname($moduleDir);
$rootDir = dirname($appDir);

$_SERVER['REQUEST_SCHEME'] = $_SERVER['REQUEST_SCHEME'] ?? 'http';
$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'localhost';
$_SERVER['DOCUMENT_ROOT'] = !empty($_SERVER['DOCUMENT_ROOT']) ? $_SERVER['DOCUMENT_ROOT'] : dirname($rootDir);
$_SERVER['REQUEST_URI'] = $_SERVER['REQUEST_URI'] ?? '/';

require_once $appDir . '/load_env.php';

function runnerFail(string $message, int $code = 1): void
{
    fwrite(STDERR, $message . "\n");
    exit($code);
}

function runnerAssertTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function runnerAssertSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        $exportExpected = var_export($expected, true);
        $exportActual = var_export($actual, true);
        throw new RuntimeException($message . "\nEsperado: {$exportExpected}\nRecebido: {$exportActual}");
    }
}

function runnerAssertContains(string $needle, string $haystack, string $message): void
{
    if (strpos($haystack, $needle) === false) {
        throw new RuntimeException($message . "\nTrecho esperado nao encontrado: {$needle}");
    }
}

function runnerAssertMatches(string $pattern, string $value, string $message): void
{
    if (!preg_match($pattern, $value)) {
        throw new RuntimeException($message . "\nValor recebido: {$value}");
    }
}

function runnerSkip(string $message): void
{
    throw new class($message) extends RuntimeException {
    };
}

function runnerReadFile(string $filePath): string
{
    if (!is_file($filePath)) {
        throw new RuntimeException("Arquivo nao encontrado: {$filePath}");
    }
    $content = file_get_contents($filePath);
    if ($content === false) {
        throw new RuntimeException("Nao foi possivel ler o arquivo: {$filePath}");
    }
    return $content;
}

function runnerFetchOne(string $sql): ?array
{
    $result = query($sql);
    if (is_string($result) || !$result) {
        return null;
    }
    $row = mysqli_fetch_assoc($result);
    return is_array($row) ? $row : null;
}

function runnerFetchAll(string $sql): array
{
    $result = query($sql);
    if (is_string($result) || !$result) {
        return [];
    }
    return mysqli_fetch_all($result, MYSQLI_ASSOC) ?: [];
}

function runnerPrintLine(string $text): void
{
    fwrite(STDOUT, $text . "\n");
}

function runnerRunCase(string $suite, string $name, callable $callback, array &$summary): void
{
    try {
        $callback();
        $summary['passed']++;
        $summary['tests'][] = [
            'suite' => $suite,
            'name' => $name,
            'status' => 'pass',
        ];
        runnerPrintLine("[PASS] {$suite} :: {$name}");
    } catch (RuntimeException $exception) {
        if ($exception->getMessage() !== '' && str_starts_with($exception->getMessage(), 'SKIP: ')) {
            $summary['skipped']++;
            $summary['tests'][] = [
                'suite' => $suite,
                'name' => $name,
                'status' => 'skip',
                'message' => substr($exception->getMessage(), 6),
            ];
            runnerPrintLine("[SKIP] {$suite} :: {$name} :: " . substr($exception->getMessage(), 6));
            return;
        }
        $summary['failed']++;
        $summary['tests'][] = [
            'suite' => $suite,
            'name' => $name,
            'status' => 'fail',
            'message' => $exception->getMessage(),
        ];
        runnerPrintLine("[FAIL] {$suite} :: {$name}");
        runnerPrintLine($exception->getMessage());
    } catch (Throwable $exception) {
        $summary['failed']++;
        $summary['tests'][] = [
            'suite' => $suite,
            'name' => $name,
            'status' => 'error',
            'message' => $exception->getMessage(),
        ];
        runnerPrintLine("[ERROR] {$suite} :: {$name}");
        runnerPrintLine($exception->getMessage());
    }
}

function runnerRequireDatabase(array $requiredKeys): void
{
    if (!function_exists('mysqli_connect')) {
        runnerFail('A extensao mysqli nao esta disponivel neste ambiente.');
    }

    $missingKeys = [];
    foreach ($requiredKeys as $keyName) {
        $value = $_ENV[$keyName] ?? getenv($keyName);
        if ($value === false || $value === null || $value === '') {
            $missingKeys[] = $keyName;
        }
    }

    if (!empty($missingKeys)) {
        runnerFail('Variaveis de ambiente ausentes: ' . implode(', ', $missingKeys));
    }

    $connection = @mysqli_connect(
        (string)($_ENV['DB_HOST'] ?? getenv('DB_HOST')),
        (string)($_ENV['DB_USER'] ?? getenv('DB_USER')),
        (string)($_ENV['DB_PASSWORD'] ?? getenv('DB_PASSWORD')),
        (string)($_ENV['DB_NAME'] ?? getenv('DB_NAME'))
    );

    if (!$connection) {
        runnerFail('Falha ao conectar no banco para executar os testes: ' . mysqli_connect_error());
    }

    mysqli_close($connection);
}

function runnerLoadAppCore(): void
{
    global $appDir;
    $interno = true;
    $_POST['interno'] = 1;
    ob_start();
    require_once $appDir . '/funcoes_ponto.php';
    ob_end_clean();
}

function runnerLoadEndossoRuntime(): void
{
    global $appDir;
    $interno = true;
    $_POST['interno'] = 1;
    ob_start();
    require_once $appDir . '/endosso.php';
    ob_end_clean();
}

function runnerSourceContracts(): void
{
    global $appDir;

    $contracts = [
        'check_permission.php' => [
            '/batida_ponto.php',
            '/espelho_ponto.php',
            '/ajuste_pontofuncionario.php',
        ],
        // Secoes e paginas do menu ficam em menu_estrutura.php (fonte unica). menu.php e o
        // cabecalho da assinatura so desenham, e o cadastro de perfil sincroniza menu_item
        // lendo esse arquivo — os tres precisam continuar apontando para ele.
        'menu_estrutura.php' => [
            '/cadastro_endosso.php',
            '/endosso.php',
            '/espelho_ponto.php',
            '/paineis/endosso.php',
            '/ajuste_pontofuncionario.php',
        ],
        'menu.php' => [
            'menu_estrutura_do_nivel(',
        ],
        'assinatura/componentes/layout_header.php' => [
            'menu_estrutura_do_nivel(',
        ],
        'cadastro_perfil_acesso.php' => [
            '/menu_estrutura.php',
        ],
        'batida_ponto.php' => [
            'verificaPermissao(\'/batida_ponto.php\')',
            '/ajuste_pontofuncionario.php',
        ],
        'espelho_ponto.php' => [
            'require_once __DIR__."/funcoes_ponto.php"',
            'verificaPermissao(\'/espelho_ponto.php\')',
            'buscarEspelho()',
            'ajuste_ponto.php',
            'ajuste_pontofuncionario.php',
            'montarEndossoMes(',
            'diaDetalhePonto(',
            'setTotalResumo(',
            'somarTotais(',
            'montarTabelaPonto(',
            'MASCARA_PERIODO_MES_ATUAL',
        ],
        'relatorio_pontos.php' => [
            'buscarEspelho()',
            'MASCARA_PERIODO_MES_ATUAL',
        ],
        'endosso.php' => [
            'require_once __DIR__."/funcoes_ponto.php"',
            'verificaPermissao(\'/endosso.php\')',
            'buscarEndosso()',
            'endossoOrdemPagamento(',
            'montarEndossoMes(',
            'imprimir_relatorio()',
        ],
        'paineis/endosso.php' => [
            'require __DIR__."/../funcoes_ponto.php"',
            'verificaPermissao(\'/paineis/endosso.php\')',
            'carregarJS(',
            'json_decode(',
            'arquivos/endossos',
        ],
        'funcoes_ponto.php' => [
            'function calcularJornadaPrevista',
            'function calcularAbono',
            'function calcularAdicNot',
            'function diaDetalhePonto',
            'function montarEndossoMes',
            'function setTotalResumo',
            'function somarTotais',
            'trocadeturno/helpers_troca_turno.php',
            'tt_jornadaTrocaDia(',
        ],
        'trocadeturno/helpers_troca_turno.php' => [
            'function tt_jornadaEntidadeDia',
            'function tt_buscarTrocasAprovadasDia',
            'function tt_jornadaTrocaDia',
            'function tt_validarConflitosTroca',
        ],
        'trocadeturno/gestao_troca_turno.php' => [
            'tt_validarConflitosTroca(',
            'tt_trocaPodeSerExcluida(',
            'function excluirTrocaAprovada()',
        ],
        'trocadeturno/solicitar_troca_turno.php' => [
            'tt_ensureSchema()',
            'tt_redirecionarComErro(',
            'function excluirSolicitacao()',
        ],
    ];

    foreach ($contracts as $relativePath => $needles) {
        $filePath = $appDir . DIRECTORY_SEPARATOR . $relativePath;
        $content = runnerReadFile($filePath);
        foreach ($needles as $needle) {
            runnerAssertContains($needle, $content, "Contrato quebrado em {$relativePath}");
        }
    }

    // O dispatcher do contex20/funcoes.php executa a acao do POST durante o include do
    // conecta.php; por isso o helper de troca precisa ser carregado antes do conecta.
    $funcoesPonto = runnerReadFile($appDir . '/funcoes_ponto.php');
    $posHelperTroca = strpos($funcoesPonto, '__DIR__."/trocadeturno/helpers_troca_turno.php"');
    $posConecta = strpos($funcoesPonto, '__DIR__."/conecta.php"');
    runnerAssertTrue(
        $posHelperTroca !== false && $posConecta !== false && $posHelperTroca < $posConecta,
        'O helper de troca de turno deve ser incluido antes do conecta.php em funcoes_ponto.php.'
    );
    runnerAssertContains(
        'function_exists("tt_jornadaTrocaDia")',
        $funcoesPonto,
        'diaDetalhePonto deve tolerar a ausencia do helper de troca de turno.'
    );

    // Consulta de ponto/relatorio limitada ao mes atual (pode ver o mes inteiro, nao so ate hoje).
    foreach (['espelho_ponto.php', 'relatorio_pontos.php'] as $arquivoPeriodo) {
        $conteudoPeriodo = runnerReadFile($appDir . '/' . $arquivoPeriodo);
        runnerAssertContains(
            'MASCARA_PERIODO_MES_ATUAL',
            $conteudoPeriodo,
            "{$arquivoPeriodo} deve permitir consultar o mes atual inteiro."
        );
        runnerAssertTrue(
            strpos($conteudoPeriodo, '$_POST["busca_periodo"][1] > date("Y-m-d")') === false,
            "{$arquivoPeriodo} ainda limita a consulta ao dia de hoje."
        );
    }
}

function runnerCoreFunctionTests(array &$summary): void
{
    runnerRunCase('core', 'operarHorarios soma corretamente', function (): void {
        runnerAssertSame('01:30', operarHorarios(['01:00', '00:30'], '+'), 'Soma de horarios incorreta.');
        runnerAssertSame('00:00', operarHorarios(['00:00', '00:00'], '+'), 'Soma zero incorreta.');
    }, $summary);

    runnerRunCase('core', 'calcularJornadaPrevista aplica feriado e abono', function (): void {
        runnerAssertSame('00:00', calcularJornadaPrevista('08:00', true), 'Feriado deve zerar a jornada.');
        runnerAssertSame('07:00', calcularJornadaPrevista('08:00', false, '01:00'), 'Abono deve subtrair da jornada.');
        runnerAssertSame('00:00', calcularJornadaPrevista('08:00', false, '09:00'), 'Abono maior que jornada deve zerar.');
    }, $summary);

    runnerRunCase('core', 'calcularAbono respeita saldo negativo', function (): void {
        runnerAssertSame('02:00', calcularAbono('-03:00', '02:00'), 'Abono deve respeitar teto do saldo negativo.');
        runnerAssertSame('01:00', calcularAbono('-01:00', '02:00'), 'Abono deve limitar ao saldo restante.');
        runnerAssertSame('00:00', calcularAbono('03:00', '02:00'), 'Saldo positivo nao gera abono.');
    }, $summary);

    runnerRunCase('core', 'getSaldoDiario calcula saldo liquido', function (): void {
        runnerAssertSame('02:00', getSaldoDiario('08:00', '10:00'), 'Saldo positivo calculado incorretamente.');
        runnerAssertSame('-02:00', getSaldoDiario('08:00', '06:00'), 'Saldo negativo calculado incorretamente.');
    }, $summary);

    /* Os testes de calcularHorasAPagar sairam junto com a funcao: ela foi
       substituida por endossoOrdemPagamento, em contex20/calculo_endosso.php.
       Os cenarios equivalentes estao na suite ordem-pagamento, agora baseados
       nos exemplos da especificacao e nao na implementacao anterior. */
}

function runnerToleranciaSaldoTests(array &$summary): void
{
    global $appDir;

    runnerRunCase('tolerancia-saldo', 'zera o saldo diario dentro do limite sem tocar nas horas extras', function (): void {
        $motorista = ['para_tx_tolerancia' => '5'];

        foreach (['00:05', '-00:05', '<b>00:04</b>', '-00:05'] as $valor) {
            $r = aplicarToleranciaSaldoDiario($motorista, [
                'diffSaldo' => $valor,
                'he50' => '00:04',
                'he100' => '00:00',
            ]);
            runnerAssertSame('00:00', $r['diffSaldo'], "Saldo {$valor} dentro da tolerancia deve virar 00:00.");
            runnerAssertSame('00:04', $r['he50'], 'A tolerancia nao pode zerar a HE 50% trabalhada.');
        }

        foreach (['00:06', '-00:06'] as $valor) {
            $r = aplicarToleranciaSaldoDiario($motorista, ['diffSaldo' => $valor]);
            runnerAssertSame($valor, $r['diffSaldo'], "Saldo {$valor} acima da tolerancia deve ser preservado.");
        }

        $falta = aplicarToleranciaSaldoDiario($motorista, [
            'inicioJornada' => 'Batida início de jornada não registrada!',
            'diffSaldo' => '-00:04',
        ]);
        runnerAssertSame('-00:04', $falta['diffSaldo'], 'A tolerancia nao pode zerar o saldo da falta.');

        $semTolerancia = aplicarToleranciaSaldoDiario(
            ['para_tx_tolerancia' => ''],
            ['diffSaldo' => '00:02']
        );
        runnerAssertSame('00:02', $semTolerancia['diffSaldo'], 'Sem tolerancia configurada nada deve ser zerado.');
    }, $summary);

    runnerRunCase('tolerancia-saldo', 'periodo do VITOR fecha em 00:20 e o pagamento cai para 00:20', function (): void {
        $motorista = ['para_tx_tolerancia' => '5'];
        $dias = [
            ['<b>00:02</b>', '00:02'],
            ['<b>00:02</b>', '00:02'],
            ['<b>00:03</b>', '00:03'],
            ['<b>00:04</b>', '00:04'],
            ['<b>00:02</b>', '00:02'],
            ['<b>00:07</b>', '00:07'],
            ['<b>00:01</b>', '00:01'],
            ['<b>00:03</b>', '00:03'],
            ['<b>00:03</b>', '00:03'],
            ['<b>00:35</b>', '00:35'],
            ['-00:22', '00:00'],
            ['<b>00:01</b>', '00:01'],
            ['<b>00:03</b>', '00:03'],
            ['<b>00:03</b>', '00:03'],
            ['<b>00:02</b>', '00:02'],
            ['<b>00:02</b>', '00:02'],
        ];
        $saldo = '00:00';
        $he50 = '00:00';
        foreach ($dias as [$diffSaldo, $he50Dia]) {
            $linha = aplicarToleranciaSaldoDiario($motorista, [
                'diffSaldo' => $diffSaldo,
                'he50' => $he50Dia,
            ]);
            $saldo = operarHorarios([$saldo, strip_tags($linha['diffSaldo'])], '+');
            $he50 = operarHorarios([$he50, $linha['he50']], '+');
        }
        runnerAssertSame('00:20', $saldo, 'O total do SALDO DIARIO(**) do VITOR deve ser 00:20.');
        runnerAssertSame('01:13', $he50, 'A HE 50% trabalhada do VITOR deve continuar 01:13.');

        $pagamento = endossoOrdemPagamento([
            'saldoAnterior' => '04:29',
            'saldoPeriodo' => $saldo,
            'he50' => $he50,
            'he100' => '00:00',
            'regimeBancoHoras' => false,
            'pagarHEComPeriodoNegativo' => true,
        ]);
        runnerAssertSame('00:20', $pagamento['pago50'], 'O pagamento da HE 50% deve ser limitado ao periodo de 00:20.');
        runnerAssertSame('00:20', $pagamento['totalPago'], 'O total pago deve ser 00:20.');
        runnerAssertSame('04:49', $pagamento['saldoBruto'], 'O bruto deve ser 04:29 + 00:20 = 04:49.');
        runnerAssertSame('00:00', $pagamento['saldoFinal'], 'Sem banco de horas o saldo final continua 00:00.');

        $pagamentoComBanco = endossoOrdemPagamento([
            'saldoAnterior' => '04:29',
            'saldoPeriodo' => $saldo,
            'he50' => $he50,
            'he100' => '00:00',
            'regimeBancoHoras' => true,
            'pagarHEComPeriodoNegativo' => true,
        ]);
        runnerAssertSame('00:00', $pagamentoComBanco['pago50'], 'Com banco de horas a HE 50% vai para o banco, nao e paga.');
        runnerAssertSame('04:49', $pagamentoComBanco['saldoFinal'], 'Com banco de horas o saldo de 04:49 atravessa o fechamento.');
    }, $summary);

    runnerRunCase('tolerancia-saldo', 'espelho, endosso, consulta, paineis e assinatura usam a mesma regra', function () use ($appDir): void {
        $funcoes = runnerReadFile($appDir . '/funcoes_ponto.php');
        runnerAssertContains('function aplicarToleranciaSaldoDiario(', $funcoes,
            'A funcao unica de tolerancia do saldo diario sumiu.');

        $arquivos = [
            'espelho_ponto.php',
            'endosso.php',
            'gerar_espelho_assinatura.php',
            'nao_conformidade.php',
            'cadastro_endosso.php',
            'paineis/funcoes_paineis.php',
        ];
        foreach ($arquivos as $arquivo) {
            $fonte = runnerReadFile($appDir . '/' . $arquivo);
            runnerAssertContains('aplicarToleranciaSaldoDiario(', $fonte,
                "{$arquivo} precisa usar a tolerancia unica do saldo diario.");
        }

        $cadastroEndosso = runnerReadFile($appDir . '/cadastro_endosso.php');
        runnerAssertTrue(
            substr_count($cadastroEndosso, 'aplicarToleranciaSaldoDiario(') >= 3,
            'Previa, gravacao/periodo e sugestao de atrasos do endosso precisam aplicar a tolerancia.'
        );
        runnerAssertContains('SALDO DIÁRIO(**)', runnerReadFile($appDir . '/cadastro_parametro.php'),
            'A legenda do parametro de tolerancia deve explicar que o SALDO DIARIO(**) zera dentro do limite.');
    }, $summary);
}

/**
 * Ordem de pagamento das horas extras no endosso.
 *
 * Os cinco primeiros casos sao os exemplos numericos da especificacao de
 * 2026-12-03, transcritos sem adaptacao. Os demais cobrem os caminhos que a
 * especificacao descreve em texto e os defeitos que ela resolve.
 *
 * Este bloco e a rede que faltava: antes dele nenhum teste exercitava o
 * caminho de gravacao do endosso, e a unica validacao de uma correcao era o
 * fechamento do mes seguinte.
 */
function runnerOrdemPagamentoTests(array &$summary): void
{
    global $appDir;
    require_once dirname($appDir) . '/contex20/calculo_endosso.php';

    $cenarios = [
        // ── Os cinco exemplos da especificacao ──────────────────────────
        ['Sem banco de horas: periodo insuficiente para a HE 100%',
         ['saldoAnterior' => '00:00', 'saldoPeriodo' => '02:00', 'he100' => '10:00', 'he50' => '01:00',
          'regimeBancoHoras' => false, 'pagarHEComPeriodoNegativo' => true],
         ['pago100' => '10:00', 'pago50' => '00:00', 'saldoFinal' => '00:00']],

        ['Sem banco de horas: periodo suficiente, paga as duas faixas',
         ['saldoAnterior' => '00:00', 'saldoPeriodo' => '14:00', 'he100' => '10:00', 'he50' => '04:00',
          'regimeBancoHoras' => false, 'pagarHEComPeriodoNegativo' => true],
         ['pago100' => '10:00', 'pago50' => '04:00', 'saldoFinal' => '00:00']],

        ['Com banco de horas: sem saldo anterior, periodo insuficiente',
         ['saldoAnterior' => '00:00', 'saldoPeriodo' => '02:00', 'he100' => '10:00', 'he50' => '01:00',
          'regimeBancoHoras' => true, 'pagarHEComPeriodoNegativo' => false],
         ['pago100' => '02:00', 'pago50' => '00:00', 'saldoFinal' => '00:00']],

        /* PENDENCIA P2 do calculo_endosso.php: o documento registra saldo
           final -02:00 neste cenario, mas 02:00 pagas sobre um saldo bruto de
           04:00 deixam 02:00. Para dar -02:00 seria preciso consumir 06:00,
           que nao sai de nenhum numero do cenario. O teste fixa a regra; se a
           decisao for outra, este e o caso que muda. */
        ['Com banco de horas: com saldo anterior, periodo insuficiente [pendencia P2]',
         ['saldoAnterior' => '02:00', 'saldoPeriodo' => '02:00', 'he100' => '10:00', 'he50' => '01:00',
          'regimeBancoHoras' => true, 'pagarHEComPeriodoNegativo' => false],
         ['pago100' => '02:00', 'pago50' => '00:00', 'saldoFinal' => '02:00']],

        ['Com banco de horas: periodo suficiente, a HE 50% vai para o banco',
         ['saldoAnterior' => '02:00', 'saldoPeriodo' => '16:00', 'he100' => '10:00', 'he50' => '04:00',
          'regimeBancoHoras' => true, 'pagarHEComPeriodoNegativo' => false],
         ['pago100' => '10:00', 'pago50' => '00:00', 'saldoFinal' => '08:00']],

        // ── Periodo negativo e zerado ───────────────────────────────────
        ['Periodo negativo com parametro Nao: nao paga nada',
         ['saldoAnterior' => '00:00', 'saldoPeriodo' => '-20:00', 'he100' => '05:00', 'he50' => '01:00',
          'regimeBancoHoras' => true, 'pagarHEComPeriodoNegativo' => false],
         ['pago100' => '00:00', 'pago50' => '00:00', 'saldoFinal' => '-20:00']],

        ['Periodo negativo com parametro Sim: paga a HE 100% e a divida permanece',
         ['saldoAnterior' => '00:00', 'saldoPeriodo' => '-20:00', 'he100' => '05:00', 'he50' => '01:00',
          'regimeBancoHoras' => true, 'pagarHEComPeriodoNegativo' => true],
         ['pago100' => '05:00', 'pago50' => '00:00', 'saldoFinal' => '-25:00']],

        ['Periodo zerado: nao paga nada mesmo com HE informada no espelho',
         ['saldoAnterior' => '10:00', 'saldoPeriodo' => '00:00', 'he100' => '05:00', 'he50' => '03:00',
          'regimeBancoHoras' => true, 'pagarHEComPeriodoNegativo' => true],
         ['pago100' => '00:00', 'pago50' => '00:00', 'saldoFinal' => '10:00']],

        // ── Pedido na tela: HE 50% + banco, HE 100% paga a parte ─────────
        ['Pedido nao limita a HE 100%: ela e paga a parte',
         ['saldoAnterior' => '00:00', 'saldoPeriodo' => '10:00', 'he100' => '08:00', 'he50' => '02:00',
          'regimeBancoHoras' => true, 'pagarHEComPeriodoNegativo' => true, 'pagamentoSolicitado' => '03:00'],
         ['pago100' => '08:00', 'pago50' => '02:00', 'pagoBanco' => '00:00',
          'descontoManual' => '00:00', 'saldoFinal' => '00:00']],

        // O pedido paga HE 50% + banco; a HE 100% sai do credito do periodo.
        ['Pedido paga HE 100% a parte e alcanca o saldo acumulado',
         ['saldoAnterior' => '02:00', 'saldoPeriodo' => '04:00', 'he100' => '08:00', 'he50' => '02:00',
          'regimeBancoHoras' => true, 'pagarHEComPeriodoNegativo' => false, 'pagamentoSolicitado' => '20:00'],
         ['pago100' => '04:00', 'pago50' => '00:00', 'pagoBanco' => '02:00', 'saldoFinal' => '00:00']],

        ['Pedido paga a HE 50% do periodo depois da HE 100%',
         ['saldoAnterior' => '00:00', 'saldoPeriodo' => '12:00', 'he100' => '04:00', 'he50' => '06:00',
          'regimeBancoHoras' => false, 'pagarHEComPeriodoNegativo' => false, 'pagamentoSolicitado' => '09:00'],
         ['pago100' => '04:00', 'pago50' => '06:00', 'saldoFinal' => '00:00']],

        // ── Tela: desconto de atrasos e zerar negativo ──────────────────
        ['Desconto de atrasos ignora o sinal digitado',
         ['saldoAnterior' => '10:00', 'saldoPeriodo' => '00:00', 'he100' => '00:00', 'he50' => '00:00',
          'regimeBancoHoras' => true, 'descontoSolicitado' => '-05:00'],
         ['descontoManual' => '05:00', 'saldoFinal' => '05:00']],

        ['Zerar saldo negativo grava quanto a empresa absorveu',
         ['saldoAnterior' => '-50:00', 'saldoPeriodo' => '10:00', 'he100' => '08:00', 'he50' => '02:00',
          'regimeBancoHoras' => true, 'pagarHEComPeriodoNegativo' => false, 'zerarSaldoNegativo' => true],
         ['pago100' => '08:00', 'saldoFinal' => '00:00', 'perdoado' => '48:00']],

        // ── O caso real de producao que originou a revisao ──────────────
        ['Caso de producao: banco muito negativo com periodo positivo',
         ['saldoAnterior' => '-382:05', 'saldoPeriodo' => '17:58', 'he100' => '17:03', 'he50' => '00:00',
          'regimeBancoHoras' => true, 'pagarHEComPeriodoNegativo' => false],
         ['pago100' => '17:03', 'pago50' => '00:00', 'saldoFinal' => '-381:10']],

        // ── O periodo gravado e o periodo real ──────────────────────────
        ['O saldo do periodo sai igual ao que entrou, nunca reescrito',
         ['saldoAnterior' => '-382:05', 'saldoPeriodo' => '17:58', 'he100' => '17:03', 'he50' => '00:00',
          'regimeBancoHoras' => true],
         ['saldoPeriodo' => '17:58']],

        // ── O espelho devolve numero com tag; o nucleo aceita ───────────
        ['Aceita valor enfeitado com HTML na entrada',
         ['saldoAnterior' => "<a><i class='fa fa-info-circle'></i></a> 02:00", 'saldoPeriodo' => '16:00',
          'he100' => '10:00', 'he50' => '04:00', 'regimeBancoHoras' => true],
         ['pago100' => '10:00', 'saldoFinal' => '08:00']],
    ];

    foreach ($cenarios as [$nome, $entrada, $esperado]) {
        runnerRunCase('ordem-pagamento', $nome, function () use ($entrada, $esperado): void {
            $r = endossoOrdemPagamento($entrada);
            foreach ($esperado as $campo => $valor) {
                runnerAssertSame(
                    $valor,
                    $r[$campo],
                    "Campo {$campo} divergente. Trilha: " . implode(' | ', $r['trilha'])
                );
            }
        }, $summary);
    }

    runnerRunCase('ordem-pagamento', 'a regra gravada identifica a versao do calculo', function (): void {
        $r = endossoOrdemPagamento(['saldoAnterior' => '00:00', 'saldoPeriodo' => '01:00']);
        runnerAssertSame(ENDOSSO_REGRA_VERSAO, $r['regra'], 'O endosso deve gravar qual regra o gerou.');
        runnerAssertTrue(count($r['trilha']) > 0, 'A trilha de calculo nao pode sair vazia.');
    }, $summary);

    runnerRunCase('ordem-pagamento', 'o calculo de pagamento existe num lugar so', function () use ($appDir): void {
        /* Se alguem voltar a calcular pagamento dentro da tela, este teste
           quebra. Era a existencia de cinco pontos de calculo que fazia cada
           correcao gerar divergencia nova. */
        foreach (['/cadastro_endosso.php', '/endosso.php', '/funcoes_ponto.php'] as $arquivo) {
            $src = runnerReadFile($appDir . $arquivo);
            $chamadas = preg_match_all('/\bcalcularHorasAPagar\s*\(/', $src);
            $declaracao = preg_match_all('/function\s+calcularHorasAPagar/', $src);
            runnerAssertTrue(
                $chamadas === $declaracao,
                "Em {$arquivo} ainda existe chamada a calcularHorasAPagar fora do nucleo"
                . " ({$chamadas} chamada[s], {$declaracao} declaracao[oes])."
            );
        }
        $nucleo = runnerReadFile(dirname($appDir) . '/contex20/calculo_endosso.php');
        runnerAssertContains('function endossoOrdemPagamento', $nucleo, 'O nucleo de pagamento deveria existir.');
        runnerAssertTrue(
            strpos($nucleo, 'query(') === false && strpos($nucleo, '$_POST[') === false,
            'O nucleo tem de permanecer puro: sem acesso a banco e sem $_POST.'
        );
    }, $summary);
}

/**
 * Regras do espelho que decidem o numero antes de o endosso existir.
 *
 * O endosso so distribui o que o espelho entrega. Se he100, he50 ou o saldo
 * diario chegarem errados, a ordem de pagamento vai reparti-los com perfeicao
 * e o fechamento sai errado do mesmo jeito. Estes casos guardam as regras do
 * espelho que ninguem vigiava.
 */
function runnerEspelhoRegrasTests(array &$summary): void
{
    global $appDir;
    require_once dirname($appDir) . '/contex20/calculo_endosso.php';
    require_once dirname($appDir) . '/contex20/funcoes.php';

    /* ── "Ignorar campos": item exato, nao pedaco de palavra ───────────── */

    runnerRunCase('ignorar-campos', 'lista vazia nao ignora nada', function (): void {
        foreach ([null, "", "   "] as $valor) {
            runnerAssertSame(false, parametroIgnoraCampo(["para_tx_ignorarCampos" => $valor], "espera"),
                'Parametro sem "Ignorar campos" nao pode ignorar campo nenhum.');
        }
        runnerAssertSame(false, parametroIgnoraCampo([], "espera"),
            'Funcionario sem a chave no array tambem nao ignora nada.');
    }, $summary);

    runnerRunCase('ignorar-campos', 'repousoEmbarcado nao arrasta o repouso comum', function (): void {
        /* Era o caso do strpos: strpos("repousoEmbarcado", "repouso") da 0, e
           o repouso comum era ignorado junto sem ninguem ter pedido. Isso muda
           a jornada efetiva e portanto o saldo que o endosso paga. */
        $motorista = ["para_tx_ignorarCampos" => "repousoEmbarcado"];
        runnerAssertSame(true,  parametroIgnoraCampo($motorista, "repousoEmbarcado"), 'O marcado tem de ser ignorado.');
        runnerAssertSame(false, parametroIgnoraCampo($motorista, "repouso"),          'O repouso comum NAO foi marcado.');
    }, $summary);

    runnerRunCase('ignorar-campos', 'le a lista inteira, em qualquer posicao', function (): void {
        $motorista = ["para_tx_ignorarCampos" => "espera,descanso,mdc"];
        foreach (["espera", "descanso", "mdc"] as $campo) {
            runnerAssertSame(true, parametroIgnoraCampo($motorista, $campo), "{$campo} esta na lista.");
        }
        foreach (["repouso", "repousoEmbarcado"] as $campo) {
            runnerAssertSame(false, parametroIgnoraCampo($motorista, $campo), "{$campo} nao esta na lista.");
        }
        runnerAssertSame(true, parametroIgnoraCampo(["para_tx_ignorarCampos" => " espera , mdc "], "mdc"),
            'Espaco em volta do item nao pode mudar o resultado.');
    }, $summary);

    /* ── ADI 5322 x "Ignorar campos" ───────────────────────────────────── */

    runnerRunCase('adi5322', 'a ADI 5322 vale com ou sem "Ignorar campos" preenchido', function () use ($appDir): void {
        /* Havia dois caminhos para montar o que sai da jornada, e so o caminho
           de quem NAO tinha "Ignorar campos" consultava a ADI. Marcar qualquer
           caixa ali - inclusive so o MDC - desligava a ADI, mudava a jornada
           efetiva e, por ela, o saldo diario que o endosso paga. */
        $fonte = runnerReadFile($appDir . '/funcoes_ponto.php');

        $ini = strpos($fonte, 'O que sai da jornada para dar a jornada efetiva');
        runnerAssertTrue($ini !== false, 'Sumiu o trecho que monta o que sai da jornada.');
        $fim = strpos($fonte, '$jornadaEfetiva = $totalNaoJornada->diff', $ini);
        runnerAssertTrue($fim !== false && $fim > $ini, 'Nao achei o fim do trecho.');
        $trecho = substr($fonte, $ini, $fim - $ini);

        runnerAssertContains('para_tx_adi5322', $trecho,
            'A ADI 5322 tem de ser consultada no caminho unico, nao num dos ramos.');
        runnerAssertSame(
            1,
            substr_count($trecho, 'para_tx_adi5322'),
            'A ADI 5322 voltou a ser decidida em mais de um lugar dentro do mesmo trecho.'
        );
        runnerAssertSame(
            1,
            substr_count($trecho, 'foreach(["espera", "descanso", "repouso"'),
            'O que sai da jornada tem de ser montado por um laco unico, nao por ramos.'
        );
        runnerAssertContains('parametroIgnoraCampo($motorista, $campo)', $trecho,
            'A conferencia de "Ignorar campos" tem de ser por item exato.');
    }, $summary);

    /* ── Hora comparada como tempo, nunca como texto ───────────────────── */

    runnerRunCase('hora-como-numero', 'o parser tolerante devolve null em vez de derrubar a tela', function (): void {
        runnerAssertSame(120, endossoMinutosOuNulo("02:00"), 'Hora valida tem de ser lida.');
        runnerAssertSame(-125, endossoMinutosOuNulo("-02:05"), 'Hora negativa tem de ser lida.');
        /* Campo em branco vale 00:00 por desenho: parametro nao preenchido e
           00:00, e 00:00 ja significa recurso desligado. Valor sujo e outra
           coisa: ali o certo e null, para quem chama decidir. */
        foreach (["", "   ", null] as $vazio) {
            runnerAssertSame(0, endossoMinutosOuNulo($vazio),
                'Campo em branco tem de valer 00:00.');
        }
        foreach (["abc", "2", "2:0", "02:60:00", "--02:00"] as $sujeira) {
            runnerAssertSame(null, endossoMinutosOuNulo($sujeira),
                "Valor que nao e hora tem de virar null: |{$sujeira}|");
        }
    }, $summary);

    runnerRunCase('hora-como-numero', 'nenhuma hora e comparada como texto no espelho', function () use ($appDir): void {
        /* "10:00" >= "9:00" e falso em texto e verdadeiro em tempo. Hoje os
           valores diarios tem sempre duas casas de hora, entao o erro nao
           aparece - e e exatamente esse tipo de acerto por acidente que volta
           a morder quando um valor cresce. */
        $fonte = runnerReadFile($appDir . '/funcoes_ponto.php');
        $proibidos = [
            '$aRetorno["diffSaldo"] >= $motorista["para_tx_maxHESemanalDiario"]',
            '$intervaloEsp > substr($aRetorno["diffSaldo"], 1)',
        ];
        foreach ($proibidos as $proibido) {
            runnerAssertSame(0, substr_count($fonte, $proibido),
                "Voltou a comparar hora como texto: {$proibido}");
        }
        runnerAssertContains('endossoMinutosOuNulo($motorista["para_tx_maxHESemanalDiario"]', $fonte,
            'O limite diario de H.E. tem de ser lido em minutos.');
        runnerAssertContains('endossoMinutos($intervaloEsp) > endossoMinutos($deficitDia)', $fonte,
            'A espera e o deficit do dia tem de ser comparados em minutos.');
    }, $summary);

    /* ── Desconto por faltas nao justificadas ──────────────────────────── */

    runnerRunCase('desconto-faltas', 'o desconto por faltas N.J. sai do saldo, nao so da tela', function (): void {
        /* O espelho diz "Serao descontadas X", o endosso imprime o valor na
           coluna de descontos e a tela de cadastro avisa que "ja sera
           descontado" - mas nenhum calculo o retirava do saldo. */
        $r = endossoOrdemPagamento([
            "saldoAnterior"    => "20:00",
            "saldoPeriodo"     => "00:00",
            "he50"             => "00:00",
            "he100"            => "00:00",
            "regimeBancoHoras" => true,
            "descontoFaltas"   => "04:00",
        ]);
        runnerAssertSame("04:00", $r["descontoFaltas"], 'O valor descontado tem de sair gravado.');
        runnerAssertSame("16:00", $r["saldoFinal"],
            'Saldo 20:00 com 04:00 de falta N.J. tem de fechar em 16:00. Trilha: ' . implode(' | ', $r["trilha"]));
    }, $summary);

    runnerRunCase('desconto-faltas', 'soma com o desconto manual de atrasos', function (): void {
        $r = endossoOrdemPagamento([
            "saldoAnterior"      => "20:00",
            "saldoPeriodo"       => "00:00",
            "regimeBancoHoras"   => true,
            "descontoSolicitado" => "03:00",
            "descontoFaltas"     => "04:00",
        ]);
        runnerAssertSame("13:00", $r["saldoFinal"], 'Os dois descontos saem do saldo.');
    }, $summary);

    runnerRunCase('desconto-faltas', 'sem banco de horas o fechamento ainda zera', function (): void {
        /* Sem regime de banco de horas nada atravessa o fechamento: a falta se
           resolve na folha e nao vira saldo negativo de horas. */
        $r = endossoOrdemPagamento([
            "saldoAnterior"    => "10:00",
            "saldoPeriodo"     => "00:00",
            "regimeBancoHoras" => false,
            "descontoFaltas"   => "40:00",
        ]);
        runnerAssertSame("00:00", $r["saldoFinal"], 'Sem banco de horas, o saldo final e sempre 00:00.');
    }, $summary);

    runnerRunCase('desconto-faltas', 'WALDENIA: 27h de falta entram uma unica vez e fecham em -29:33', function (): void {
        /* Caso real: anterior 01:02, periodo base -03:35 (sem os dias de falta),
           bruto -02:33, sem HE 50%/100% a receber. A falta de 27:00 nao tem
           horas 50% para abater nem saldo positivo; vira saldo negativo uma vez. */
        $r = endossoOrdemPagamento([
            "saldoAnterior"    => "01:02",
            "saldoPeriodo"     => "-03:35",
            "he50"             => "00:00",
            "he100"            => "00:00",
            "regimeBancoHoras" => true,
            "descontoFaltas"   => "27:00",
        ]);
        runnerAssertSame("00:00",  $r["pago50"], 'Sem HE 50% a receber.');
        runnerAssertSame("00:00",  $r["pago100"], 'HE 100% intocada.');
        runnerAssertSame("00:00",  $r["totalPago"], 'Nada pago.');
        runnerAssertSame("-02:33", $r["saldoBruto"], 'Bruto = 01:02 - 03:35.');
        runnerAssertSame("-29:33", $r["saldoFinal"], 'Falta de 27h descontada uma unica vez. Trilha: ' . implode(' | ', $r["trilha"]));
        runnerAssertSame("27:00",  $r["descontoFaltas"], 'Desconto efetivo sai gravado.');
        runnerAssertSame("27:00",  $r["faltasApuradas"], 'Horas apuradas saem gravadas.');
        runnerAssertSame("00:00",  $r["faltasAbatidasHe50"], 'Nao havia horas 50% a receber.');
        runnerAssertSame("00:00",  $r["faltasAbatidasSaldo"], 'Nao havia saldo positivo.');
        runnerAssertSame("27:00",  $r["faltasSaldoNegativo"], 'A sobra virou saldo negativo.');
        runnerAssertSame("00:00",  $r["faltasAbsorvidas"], 'Nada absorvido com a flag padrao.');
    }, $summary);

    runnerRunCase('desconto-faltas', 'WALDENIA com faltaNegativa=Nao: sobra absorvida e final -02:33', function (): void {
        $r = endossoOrdemPagamento([
            "saldoAnterior"    => "01:02",
            "saldoPeriodo"     => "-03:35",
            "regimeBancoHoras" => true,
            "descontoFaltas"   => "27:00",
            "faltaNegativa"    => false,
        ]);
        runnerAssertSame("-02:33", $r["saldoFinal"], 'Sem negativo, a falta nao derruba o saldo.');
        runnerAssertSame("00:00",  $r["descontoFaltas"], 'Nada efetivamente descontado.');
        runnerAssertSame("00:00",  $r["faltasSaldoNegativo"], 'Nao pode gerar negativo.');
        runnerAssertSame("27:00",  $r["faltasAbsorvidas"], 'A empresa absorve a sobra.');
    }, $summary);

    runnerRunCase('desconto-faltas', 'WALDENIA com faltaDescontaSaldo=Nao: banco intocado', function (): void {
        $r = endossoOrdemPagamento([
            "saldoAnterior"    => "01:02",
            "saldoPeriodo"     => "-03:35",
            "regimeBancoHoras" => true,
            "descontoFaltas"   => "27:00",
            "faltaDescontaSaldo" => false,
        ]);
        runnerAssertSame("-02:33", $r["saldoFinal"], 'Sem tocar no banco, o saldo fica o base.');
        runnerAssertSame("00:00",  $r["descontoFaltas"], 'Nada descontado.');
        runnerAssertSame("27:00",  $r["faltasAbsorvidas"], 'Sobra absorvida.');
    }, $summary);

    runnerRunCase('desconto-faltas', 'WALDENIA com regra geral desligada (perdao): falta ignorada por completo', function (): void {
        $r = endossoOrdemPagamento([
            "saldoAnterior"    => "01:02",
            "saldoPeriodo"     => "-03:35",
            "he50"             => "12:00",
            "regimeBancoHoras" => false,
            "descontoFaltas"   => "27:00",
            "perdoarFaltas"    => true,
        ]);
        runnerAssertSame("00:00",  $r["descontoFaltas"], 'Perdao nao desconta nada.');
        runnerAssertSame("27:00",  $r["faltasPerdoadas"], 'As horas ficam registradas como perdoadas.');
        runnerAssertSame("00:00",  $r["faltasAbsorvidas"], 'Perdao nao e absorcao.');
        runnerAssertSame("00:00",  $r["saldoFinal"], 'Sem banco o final e 00:00.');
        runnerAssertSame("00:00",  $r["pago50"], 'Periodo base negativo nao paga HE 50%.');
    }, $summary);

    runnerRunCase('desconto-faltas', 'saldo positivo cobre a sobra e nunca gera negativo', function (): void {
        $r = endossoOrdemPagamento([
            "saldoAnterior"    => "40:00",
            "saldoPeriodo"     => "-03:35",
            "regimeBancoHoras" => true,
            "descontoFaltas"   => "27:00",
        ]);
        runnerAssertSame("09:25", $r["saldoFinal"], '40:00 - 03:35 - 27:00 = 09:25.');
        runnerAssertSame("27:00", $r["faltasAbatidasSaldo"], 'A sobra sai do saldo positivo.');
        runnerAssertSame("00:00", $r["faltasSaldoNegativo"], 'Nao sobra nada para ficar negativo.');
        runnerAssertSame("27:00", $r["descontoFaltas"], 'Desconto efetivo.');
    }, $summary);

    runnerRunCase('desconto-faltas', 'falta abate primeiro das horas 50% a receber', function (): void {
        /* Sem banco, periodo +12:00 e HE 50% 12:00: o pagamento base seria 12:00.
           A falta de 08:00 abate do pagamento: paga 04:00. */
        $r = endossoOrdemPagamento([
            "saldoAnterior"    => "00:00",
            "saldoPeriodo"     => "12:00",
            "he50"             => "12:00",
            "he100"            => "00:00",
            "regimeBancoHoras" => false,
            "descontoFaltas"   => "08:00",
        ]);
        runnerAssertSame("04:00", $r["pago50"], 'Paga 12:00 - 08:00 = 04:00.');
        runnerAssertSame("04:00", $r["totalPago"], 'Total pago acompanha.');
        runnerAssertSame("08:00", $r["faltasAbatidasHe50"], 'Falta abatida das horas 50%.');
        runnerAssertSame("08:00", $r["descontoFaltas"], 'Desconto efetivo.');
        runnerAssertSame("00:00", $r["saldoFinal"], 'Sem banco fecha em 00:00.');
    }, $summary);

    runnerRunCase('desconto-faltas', 'pedido manual tambem sofre o abatimento das horas 50%', function (): void {
        /* Banco, periodo +12:00, HE 50% 12:00, pedido 10:00. Base pagaria 10:00
           do periodo. A falta de 08:00 reduz o pagamento para 02:00; o saldo
           fica o mesmo do fechamento base (02:00). */
        $r = endossoOrdemPagamento([
            "saldoAnterior"      => "00:00",
            "saldoPeriodo"       => "12:00",
            "he50"               => "12:00",
            "he100"              => "00:00",
            "regimeBancoHoras"   => true,
            "pagamentoSolicitado" => "10:00",
            "descontoFaltas"     => "08:00",
        ]);
        runnerAssertSame("02:00", $r["pago50"], 'Pedido de 10:00 menos 08:00 de falta.');
        runnerAssertSame("00:00", $r["pagoBanco"], 'Nao precisou sacar banco.');
        runnerAssertSame("02:00", $r["totalPago"], 'Total pago = 02:00.');
        runnerAssertSame("02:00", $r["saldoFinal"], 'Saldo base 12:00 - 10:00 = 02:00.');
        runnerAssertSame("08:00", $r["faltasAbatidasHe50"], 'Abatimento registrado.');
    }, $summary);

    runnerRunCase('desconto-faltas', 'abatimento nao mexe na HE 100%', function (): void {
        /* HE 100% e paga pela ordem automatica e nao entra no abatimento. */
        $r = endossoOrdemPagamento([
            "saldoAnterior"    => "00:00",
            "saldoPeriodo"     => "06:00",
            "he100"            => "08:00",
            "he50"             => "00:00",
            "regimeBancoHoras" => true,
            "descontoFaltas"   => "04:00",
        ]);
        runnerAssertSame("06:00", $r["pago100"], 'HE 100% paga o que o periodo base permite.');
        runnerAssertSame("-04:00", $r["saldoFinal"], 'Falta de 04:00 vira saldo negativo.');
        runnerAssertSame("04:00", $r["faltasSaldoNegativo"], 'Registro da sobra negativa.');
    }, $summary);

    runnerRunCase('desconto-faltas', 'faltaNegativa=Nao respeita o saldo positivo disponivel', function (): void {
        $r = endossoOrdemPagamento([
            "saldoAnterior"    => "04:00",
            "saldoPeriodo"     => "00:00",
            "regimeBancoHoras" => true,
            "descontoFaltas"   => "08:00",
            "faltaNegativa"    => false,
        ]);
        runnerAssertSame("00:00", $r["saldoFinal"], 'Abate os 04:00 e nao passa disso.');
        runnerAssertSame("04:00", $r["faltasAbatidasSaldo"], 'Abatido do saldo positivo.');
        runnerAssertSame("04:00", $r["faltasAbsorvidas"], 'O restante fica absorvido.');
        runnerAssertSame("04:00", $r["descontoFaltas"], 'Desconto efetivo = 04:00.');
    }, $summary);

    runnerRunCase('desconto-faltas', 'helper le a jornada prevista limpa e as flags com seus padroes', function () use ($appDir): void {
        $configPadrao = parametroFaltaConfig(["para_tx_descFaltas" => "sim"]);
        runnerAssertSame(true,  $configPadrao["ativa"], 'Chave-mestra ligada.');
        runnerAssertSame(true,  $configPadrao["negativa"], 'Padrao da negativa e sim.');
        runnerAssertSame(true,  $configPadrao["descontaSaldo"], 'Padrao de descontar do saldo e sim.');
        runnerAssertTrue(!array_key_exists("perdoar", $configPadrao), 'A flag separada de perdao foi removida.');
        $configDesligada = parametroFaltaConfig(["para_tx_descFaltas" => "nao"]);
        runnerAssertSame(false, $configDesligada["ativa"], 'Regra geral desligada vale como perdao.');
        $funcoesPonto = runnerReadFile($appDir . '/funcoes_ponto.php');
        runnerAssertContains('empr_nb_parametro', $funcoesPonto,
            'O helper de faltas deve herdar o parametro da empresa quando o funcionario nao tem parametro proprio.');

        $diaOk = [
            "inicioJornada" => "<a><i title='Batida início de jornada não registrada!'></i></a>",
            "jornadaPrevista" => "08:00",
        ];
        runnerAssertSame("08:00", diaDetalheHorasFaltaNaoJustificada($diaOk), 'Jornada prevista simples.');

        $diaHtml = [
            "inicioJornada" => "Batida início de jornada não registrada!",
            "jornadaPrevista" => "<a><i title='Jornada Original: 08:00\nAbono: 04:00' class='fa fa-info-circle'></i></a>&nbsp; 04:00",
        ];
        runnerAssertSame("04:00", diaDetalheHorasFaltaNaoJustificada($diaHtml),
            'O HTML do abono nao pode zerar/contaminar a hora da falta.');
        runnerAssertSame("00:00", diaDetalheHorasFaltaNaoJustificada(["inicioJornada" => "08:00", "jornadaPrevista" => "08:00"]),
            'Dia sem o aviso de falta nao gera horas de falta.');
    }, $summary);

    runnerRunCase('desconto-faltas', 'flags de faltas existem no parametro e no cadastro', function () use ($appDir): void {
        $parametro = runnerReadFile($appDir . '/cadastro_parametro.php');
        $conecta = runnerReadFile($appDir . '/conecta.php');
        $endosso = runnerReadFile($appDir . '/cadastro_endosso.php');
        $espelho = runnerReadFile($appDir . '/espelho_ponto.php');
        foreach (['faltaNegativa', 'faltaDescontaSaldo'] as $flag) {
            runnerAssertContains("name='{$flag}'", $parametro, "A flag {$flag} tem de aparecer no cadastro de parametro.");
            runnerAssertContains("para_tx_{$flag}", $parametro, "A flag {$flag} tem de ser gravada no parametro.");
        }
        runnerAssertSame(0, substr_count($parametro, 'perdoarFaltas'), 'A flag separada de perdao tem de sumir do cadastro de parametro.');
        runnerAssertSame(0, substr_count($conecta, 'para_tx_perdoarFaltas'), 'A coluna da flag de perdao nao deve mais ser criada.');
        $rotulos = [
            'Descontar horas por faltas não justificadas? (regra geral)',
            'Abater a sobra das faltas do saldo de horas (banco)?',
            'Se a sobra não couber no saldo de horas, vira saldo negativo?',
        ];
        foreach ($rotulos as $rotulo) {
            runnerAssertTrue(
                substr_count($parametro, $rotulo) >= 2,
                "O rotulo \"{$rotulo}\" tem de aparecer na tela E na legenda, escrito igual."
            );
        }
        runnerAssertContains("id='faltasDependentes'", $parametro, 'As flags dependentes precisam ficar no bloco hierarquico.');
        runnerAssertContains('function atualizarCamposFaltas', $parametro, 'A funcao que desabilita as flags dependentes sumiu.');
        runnerAssertContains("addEventListener('change', atualizarCamposFaltas)", $parametro,
            'A troca da regra geral tem de atualizar as flags dependentes.');
        runnerAssertContains('$regraGeralFaltas', $parametro, 'O salvamento precisa saber se a regra geral esta ligada.');
        runnerAssertContains('$temCamposFaltas', $parametro, 'O salvamento precisa preservar as flags quando desabilitadas.');
        runnerAssertContains('para_tx_faltaNegativa', $conecta, 'Coluna da flag de negativa ausente na migracao.');
        runnerAssertContains('para_tx_faltaDescontaSaldo', $conecta, 'Coluna da flag de saldo ausente na migracao.');
        runnerAssertContains('parametroFaltaConfig($motorista)', $endosso, 'O endosso tem de ler as flags pelo helper unico.');
        runnerAssertContains('diaDetalheHorasFaltaNaoJustificada', $endosso, 'O endosso tem de usar o helper de horas da falta.');
        runnerAssertContains('"perdoarFaltas"             => !$configFalta["ativa"]', $endosso,
            'Regra geral desligada tem de virar perdao no fechamento.');
        runnerAssertContains('perdoadas (regra geral desligada)', $espelho,
            'O espelho tem de avisar que as faltas foram perdoadas com a regra geral desligada.');
        runnerAssertContains('perdoa as faltas', $parametro,
            'A legenda do parametro tem de dizer que regra geral em Nao perdoa as faltas.');
    }, $summary);

    runnerRunCase('desconto-faltas', 'espelho aberto mostra a falta dia a dia e o endosso segue sem dupla contagem', function () use ($appDir): void {
        $espelho = runnerReadFile($appDir . '/espelho_ponto.php');
        $endosso = runnerReadFile($appDir . '/cadastro_endosso.php');

        $ini = strpos($espelho, '$ehFaltaDia = diaDetalheEhFaltaNaoJustificada($aDetalhado);');
        runnerAssertTrue($ini !== false, 'O espelho precisa identificar o dia de falta.');
        $fim = strpos($espelho, 'aplicarToleranciaSaldoDiario', $ini);
        runnerAssertTrue($fim !== false && $fim > $ini, 'Nao achei o fim do trecho da falta no espelho.');
        $trechoFalta = substr($espelho, $ini, $fim - $ini);

        runnerAssertContains('$aDetalhado["diffSaldo"] = "-".$horasFalta;', $trechoFalta,
            'No espelho aberto o dia de falta deve entrar com o saldo diario negativo.');
        runnerAssertTrue(strpos($trechoFalta, '$aDetalhado["diffSaldo"] = "00:00";') === false,
            'O espelho aberto nao pode zerar o saldo do dia de falta.');
        runnerAssertContains('$aDetalhado = aplicarToleranciaSaldoDiario($motorista, $aDetalhado);', $espelho,
            'O espelho tem de aplicar a tolerancia unica do saldo diario.');
        $funcoesPontoTolerancia = runnerReadFile($appDir . '/funcoes_ponto.php');
        runnerAssertContains('if (diaDetalheEhFaltaNaoJustificada($row)) {', $funcoesPontoTolerancia,
            'A tolerancia unica nao pode zerar o saldo da falta.');
        runnerAssertContains('consideradas no saldo diário do período', $espelho,
            'A mensagem do espelho deve dizer que a falta ja entrou no saldo diario do periodo.');
        runnerAssertContains('o desconto efetivo será aplicado no endosso', $espelho,
            'A mensagem do espelho deve deixar o desconto efetivo para o endosso.');
        runnerAssertContains('serão perdoadas (regra geral desligada) no endosso', $espelho,
            'Com a regra geral desligada a mensagem deve dizer que a falta sera perdoada no endosso.');

        runnerAssertContains('$row["diffSaldo"] = "00:00";', $endosso,
            'O endosso financeiro continua zerando o dia de falta para nao descontar duas vezes.');
    }, $summary);

    /* ── Leitura de endosso antigo ─────────────────────────────────────── */

    runnerRunCase('endosso-formato', 'a leitura de endosso antigo nao depende da lista exata de chaves', function (): void {
        /* Era um switch sobre array_keys($totalResumo), com um case por versao
           do arquivo. Campo novo no endosso = nenhum case casa = cai no
           default. Como o case da versao atual estava vazio, o erro ficava
           invisivel. */
        $fonte = runnerReadFile(dirname(__DIR__, 2) . '/contex20/funcoes.php');
        runnerAssertSame(0, substr_count($fonte, 'versoesEndosso'),
            'Voltou o switch por versao: campo novo no endosso quebra a leitura do antigo.');
        runnerAssertSame(0, substr_count($fonte, 'switch(array_keys('),
            'Voltou a casar a lista exata de chaves.');
        foreach (['saldo_perdoado', 'desconto_faltas_nao_justificadas', 'he50APagar', 'saldoFinal'] as $campo) {
            runnerAssertContains($campo, $fonte, "A leitura tem de preencher {$campo} quando falta.");
        }
    }, $summary);

    /* ── O CSV do espelho ──────────────────────────────────────────────── */

    runnerRunCase('csv-espelho', 'o CSV nao chama hora trabalhada de "a pagar"', function () use ($appDir): void {
        /* O relatorio em HTML da mesma tela sempre mostrou os valores pagos
           (HESemanalAPagar/HEExAPagar). O CSV mostrava he50/he100, que e hora
           trabalhada, debaixo do rotulo "a pagar" - e contradizia o relatorio
           que vai junto no mesmo fechamento. */
        $fonte = runnerReadFile($appDir . '/csv_relatorio_espelho.php');

        runnerAssertMatches(
            '/"Horas Extras \(50%\) - a pagar:","\$totalResumo\[he50APagar\]"/',
            $fonte,
            'O rotulo "a pagar" tem de mostrar o valor pago.'
        );
        runnerAssertMatches(
            '/"Horas Extras \(100%\) - a pagar:","\$totalResumo\[he100APagar\]"/',
            $fonte,
            'O rotulo "a pagar" tem de mostrar o valor pago.'
        );
        runnerAssertContains('- trabalhadas:', $fonte,
            'A hora trabalhada nao pode se perder: ela ganha linha propria.');
    }, $summary);

    runnerRunCase('relatorio-endosso', 'faltas apuradas mostram horas e dias de falta', function () use ($appDir): void {
        $qtdDias = contarDiasFaltasNaoJustificadas([
            ['inicioJornada' => 'Batida início de jornada não registrada!', 'jornadaPrevista' => '09:00'],
            ['inicioJornada' => '07:00', 'jornadaPrevista' => '09:00'],
            ['inicioJornada' => '<i title="Batida início de jornada não registrada!"></i>', 'jornadaPrevista' => '09:00'],
            ['inicioJornada' => 'Batida início de jornada não registrada!', 'jornadaPrevista' => '00:00'],
            ['inicioJornada' => 'Batida início de jornada não registrada!', 'jornadaPrevista' => '08:48'],
        ]);
        runnerAssertSame(3, $qtdDias, 'Cada dia de falta nao justificada com horas deve contar uma vez.');

        $relatorio = runnerReadFile($appDir . '/relatorio_espelho.php');
        runnerAssertContains('<center><?=$totalResumo["desconto_faltas_nao_justificadas"]?></center>', $relatorio,
            'O desconto por falta nao justificada deve exibir o valor sem o sufixo H.');
        runnerAssertContains('<center><?=$textoQtdDiasFaltas?></center>', $relatorio,
            'As faltas nao justificadas apuradas devem mostrar a quantidade de dias.');

        $csv = runnerReadFile($appDir . '/csv_relatorio_espelho.php');
        runnerAssertContains('["Dias de faltas N.J. apuradas:",$textoQtdDiasFaltas', $csv,
            'O CSV do espelho deve mostrar dias, nao horas, nas faltas apuradas.');
    }, $summary);

    /* ── Cache dos paineis ─────────────────────────────────────────────── */

    runnerRunCase('painel-cache', 'o limpador cobre toda raiz de cache que os paineis gravam', function () use ($appDir): void {
        /* Os paineis gravam JSON derivado e nada os invalida. Corrigir um
           calculo e nao limpar faz o painel mostrar o numero velho, com toda a
           aparencia de que a correcao nao funcionou. Se alguem criar uma raiz
           de cache nova e nao avisar o limpador, este teste quebra. */
        require_once $appDir . '/limpar_cache_paineis.php';

        $raizes = cachePaineisRaizes();
        $fontes = [
            runnerReadFile($appDir . '/funcoes_ponto.php'),
            runnerReadFile($appDir . '/paineis/funcoes_paineis.php'),
        ];
        preg_match_all('#"\./(arquivos/[a-z_]+)"#', implode("\n", $fontes), $achadas);
        $usadas = array_values(array_unique($achadas[1]));

        $faltando = array_diff($usadas, $raizes);
        runnerAssertSame([], array_values($faltando),
            'Raiz de cache que os paineis gravam e o limpador nao conhece: ' . implode(', ', $faltando));

        foreach (cachePaineisProtegidos() as $protegido) {
            runnerAssertTrue(!in_array($protegido, $raizes, true),
                "O limpador nunca pode apagar {$protegido}: nao e cache, e o documento do fechamento.");
        }
    }, $summary);
}

/**
 * Parametros que a tela exige e nenhum calculo lia.
 *
 * Um parametro salvo e nunca lido e uma regra que nao existe: a tela promete,
 * o usuario preenche, e nada acontece. A auditoria das 43 colunas de parametro
 * achou dois casos assim que mudam resultado, e os dois sao obrigatorios na
 * tela. Estes casos guardam o que passou a ser lido.
 */
function runnerParametrosTests(array &$summary): void
{
    global $appDir;
    require_once dirname($appDir) . '/contex20/calculo_endosso.php';
    require_once dirname($appDir) . '/contex20/funcoes.php';

    /* ── Vigencia do Acordo Sindical ───────────────────────────────────── */

    runnerRunCase('acordo', 'sem acordo nao ha vigencia', function (): void {
        foreach (['nao', '', null] as $valor) {
            runnerAssertSame(false, parametroAcordoVigente(['para_tx_acordo' => $valor], '2026-12-03'),
                'Sem Acordo Sindical nao existe vigencia a conferir.');
        }
    }, $summary);

    runnerRunCase('acordo', 'acordo vencido deixa de valer', function (): void {
        /* "Fim do Acordo" e campo obrigatorio na tela de parametros e nenhum
           calculo o lia: acordo encerrado seguia concedendo o limite de jornada
           efetiva de 12:00 em vez de 10:00, para sempre. */
        $m = ['para_tx_acordo' => 'sim', 'para_tx_fimAcordo' => '2026-04-30'];
        runnerAssertSame(true,  parametroAcordoVigente($m, '2026-04-29'), 'Dia anterior ao fim: vigente.');
        runnerAssertSame(true,  parametroAcordoVigente($m, '2026-04-30'), 'O proprio dia do fim ainda e vigente.');
        runnerAssertSame(false, parametroAcordoVigente($m, '2026-05-01'), 'Dia seguinte ao fim: vencido.');
    }, $summary);

    runnerRunCase('acordo', 'fim em branco e acordo sem prazo', function (): void {
        foreach (['', null, '0000-00-00'] as $valor) {
            runnerAssertSame(true, parametroAcordoVigente(
                ['para_tx_acordo' => 'sim', 'para_tx_fimAcordo' => $valor], '2030-01-01'),
                'Fim nao declarado nao pode encerrar o acordo.');
        }
    }, $summary);

    runnerRunCase('acordo', 'data invalida no parametro nao derruba o espelho', function (): void {
        runnerAssertSame(true, parametroAcordoVigente(
            ['para_tx_acordo' => 'sim', 'para_tx_fimAcordo' => 'abacaxi'], '2026-12-03'),
            'Data que nao da para ler mantem o comportamento anterior, sem excecao.');
    }, $summary);

    runnerRunCase('acordo', 'o limite da jornada efetiva passa pela vigencia', function () use ($appDir): void {
        $fonte = runnerReadFile($appDir . '/funcoes_ponto.php');
        runnerAssertSame(0, substr_count($fonte, '$motorista["para_tx_acordo"] == "sim")? "12:00"'),
            'O limite de 12:00 voltou a ser concedido sem conferir a vigencia.');
        runnerAssertContains('parametroAcordoVigente($motorista, $data)? "12:00": "10:00"', $fonte,
            'O limite da jornada efetiva tem de passar pela vigencia do acordo.');
    }, $summary);

    /* ── Teto do banco de horas ────────────────────────────────────────── */

    runnerRunCase('limite-banco', 'le o campo como horas inteiras ou como hh:mm', function (): void {
        /* A tela oferece <input type="number">, logo horas inteiras. Mas a
           coluna e varchar e nada impede hh:mm. */
        runnerAssertSame(12000,   endossoLimiteBancoMinutos('200'),    '200 horas = 12000 minutos.');
        runnerAssertSame(1200000, endossoLimiteBancoMinutos('20000'),  'O valor que esta no banco local.');
        runnerAssertSame(12000,   endossoLimiteBancoMinutos('200:00'), 'hh:mm tambem tem de ser aceito.');
        runnerAssertSame(0,       endossoLimiteBancoMinutos('0'),      'Zero e zero; quem usa exige > 0.');
        foreach (['', '   ', null, 'abc', '-50'] as $vazio) {
            runnerAssertSame(null, endossoLimiteBancoMinutos($vazio), 'Teto nao declarado tem de ser null.');
        }
    }, $summary);

    runnerRunCase('limite-banco', 'o teto avisa e nao corta', function (): void {
        /* Um teto que apaga hora de alguem em silencio e pior do que nao ter
           teto: compensar, pagar ou perdoar e decisao de quem fecha. */
        $entrada = [
            'saldoAnterior'    => '-500:00',
            'saldoPeriodo'     => '10:00',
            'he100'            => '08:00',
            'he50'             => '02:00',
            'regimeBancoHoras' => true,
        ];
        $sem = endossoOrdemPagamento($entrada);
        $com = endossoOrdemPagamento($entrada + ['limiteBancoHoras' => '200']);

        foreach (['pago50', 'pago100', 'saldoFinal', 'saldoBruto', 'saldoPeriodo'] as $campo) {
            runnerAssertSame($sem[$campo], $com[$campo],
                "O teto nao pode mudar {$campo}: ele so avisa.");
        }
        runnerAssertSame(false, $sem['excedeuLimiteBanco'], 'Sem teto declarado nao ha aviso.');
        runnerAssertSame(true,  $com['excedeuLimiteBanco'], 'Saldo de -492:00 passa de 200 horas.');
        runnerAssertSame('200:00', $com['limiteBanco'], 'O teto sai normalizado em hh:mm.');
        runnerAssertTrue(
            count(array_filter($com['trilha'], fn($l) => strpos($l, 'ATENCAO') !== false)) === 1,
            'A trilha tem de registrar o aviso uma vez.'
        );
    }, $summary);

    runnerRunCase('limite-banco', 'avisa dos dois lados e nao avisa dentro do teto', function (): void {
        $base = ['saldoPeriodo' => '00:00', 'regimeBancoHoras' => true, 'limiteBancoHoras' => '100'];

        $credor  = endossoOrdemPagamento($base + ['saldoAnterior' => '150:00']);
        $devedor = endossoOrdemPagamento($base + ['saldoAnterior' => '-150:00']);
        $dentro  = endossoOrdemPagamento($base + ['saldoAnterior' => '99:00']);
        $exato   = endossoOrdemPagamento($base + ['saldoAnterior' => '100:00']);

        runnerAssertSame(true,  $credor['excedeuLimiteBanco'],  'Saldo a favor do funcionario tambem estoura.');
        runnerAssertSame(true,  $devedor['excedeuLimiteBanco'], 'Saldo a favor da empresa estoura.');
        runnerAssertSame(false, $dentro['excedeuLimiteBanco'],  'Dentro do teto nao avisa.');
        runnerAssertSame(false, $exato['excedeuLimiteBanco'],   'No teto exato ainda nao estourou.');
    }, $summary);

    runnerRunCase('limite-banco', 'o caso real de producao estouraria qualquer teto sensato', function (): void {
        /* -381:10 no banco. Era este o numero que nenhum detector pegava: o
           campo que o apontaria existia, era obrigatorio, e ninguem lia. */
        $r = endossoOrdemPagamento([
            'saldoAnterior'     => '-382:05',
            'saldoPeriodo'      => '17:58',
            'he100'             => '17:03',
            'he50'              => '00:00',
            'regimeBancoHoras'  => true,
            'limiteBancoHoras'  => '100',
        ]);
        runnerAssertSame('-381:10', $r['saldoFinal'], 'O numero continua o mesmo que a producao gerou.');
        runnerAssertSame(true, $r['excedeuLimiteBanco'], 'E agora o fechamento avisa.');
    }, $summary);

    /* ── O calculo tem de receber o parametro inteiro ──────────────────── */

    runnerRunCase('parametro-completo', 'quem chama o calculo traz o parametro inteiro', function () use ($appDir): void {
        /* As telas traziam 3 ou 4 colunas de parametro escolhidas a mao e o
           calculo le dezenas. Coluna que falta vira valor-padrao em silencio, e
           o mesmo funcionario fecha diferente em telas diferentes. O
           gerar_espelho_assinatura.php, que produz o documento ASSINADO, vinha
           com duas colunas. Ha ate um "Failsafe" no funcoes_ponto.php que
           reconsulta uma coluna faltante no banco - sinal de que alguem ja
           bateu nisto e remendou uma coluna em vez da consulta. */
        $arquivos = [
            '/endosso.php',
            '/cadastro_endosso.php',
            '/espelho_ponto.php',
            '/gerar_espelho_assinatura.php',
            '/paineis/funcoes_paineis.php',
        ];
        foreach ($arquivos as $arquivo) {
            $fonte = runnerReadFile($appDir . $arquivo);
            runnerAssertSame(
                0,
                preg_match_all('/parametro\.para_(?:tx|nb)_(?!id\b)/', $fonte),
                "Em {$arquivo} ha SELECT trazendo coluna de parametro escolhida a mao."
                . " O calculo le dezenas de colunas: use parametro.* ou SELECT *."
            );
        }
    }, $summary);
}

/**
 * Regra 5: o pedido na tela e HE 50% + banco; a HE 100% fica fora.
 *
 * A HE 100% e paga sempre pela ordem automatica e nao entra no valor
 * digitado. O pedido paga primeiro a HE 50% disponivel no periodo (saldo do
 * periodo menos HE 100% e faltas) e completa a diferenca com o banco,
 * limitado ao saldo positivo. O caso do Edivan (periodo 26:15, HE 100% 21:07,
 * HE 50% 30:40 e banco 143:14) esta aqui com os numeros exatos.
 */
function runnerSaqueBancoTests(array &$summary): void
{
    global $appDir;
    require_once dirname($appDir) . '/contex20/calculo_endosso.php';

    $doDocumento = [
        'saldoAnterior' => '60:00',   /* banco */
        'saldoPeriodo'  => '04:00',
        'he100'         => '00:00',
        'he50'          => '04:00',   /* "Periodo 4h 50%" */
        'regimeBancoHoras' => true,
    ];

    runnerRunCase('saque-banco', 'o exemplo do documento: pede 64, paga 4 do periodo e 60 do banco', function () use ($doDocumento): void {
        $r = endossoOrdemPagamento($doDocumento + ['pagamentoSolicitado' => '64:00']);
        runnerAssertSame('00:00', $r['pago100'],   'Nao ha HE 100% trabalhada.');
        runnerAssertSame('04:00', $r['pago50'],    'A HE 50% do periodo e paga, apesar do banco de horas.');
        runnerAssertSame('60:00', $r['pagoBanco'], 'A diferenca sai do saldo acumulado.');
        runnerAssertSame('64:00', $r['totalPago'], 'O total pago e o que foi pedido.');
        runnerAssertSame('00:00', $r['saldoFinal'], 'Bruto 64:00 menos pago 64:00.');
    }, $summary);

    runnerRunCase('saque-banco', 'o exemplo do documento: pede 60, paga 4 do periodo e 56 do banco', function () use ($doDocumento): void {
        /* "Se o usuario digitar apenas 60 deve descontar as 4 do periodo e 56
           do banco se houver saldo" - a HE do periodo e consumida primeiro. */
        $r = endossoOrdemPagamento($doDocumento + ['pagamentoSolicitado' => '60:00']);
        runnerAssertSame('04:00', $r['pago50'],    'As 4h do periodo saem primeiro.');
        runnerAssertSame('56:00', $r['pagoBanco'], 'E 56h completam a partir do banco.');
        runnerAssertSame('60:00', $r['totalPago'], 'Total pedido, total pago.');
        runnerAssertSame('04:00', $r['saldoFinal'], 'Sobram as 4h que nao foram sacadas.');
    }, $summary);

    runnerRunCase('saque-banco', 'o pedido digitado alcanca o banco: o caso que reprovou em producao', function (): void {
        /* O pedido e um TOTAL A PAGAR, venha do link ou do teclado:
           "Se o usuario digitar apenas 60 deve descontar as 4 do periodo e
           56 do banco se houver saldo".

           Houve uma versao que lia o parentese do mesmo paragrafo como se
           digitar limitasse o teto ao periodo. Em producao, no endosso 485,
           um pedido de 60:00 virou teto de 26:15 e pagou 05:15 - o teto
           virou mentira, porque o pagamento ficava preso a HE classificada.
           Foi rejeitado. Este caso existe para isso nao voltar. */
        $base = [
            'saldoAnterior' => '60:00', 'saldoPeriodo' => '04:00',
            'he100' => '00:00', 'he50' => '04:00', 'regimeBancoHoras' => true,
        ];
        $r = endossoOrdemPagamento($base + ['pagamentoSolicitado' => '60:00']);
        runnerAssertSame('60:00', $r['tetoAplicado'], 'O teto e o pedido, limitado ao saldo bruto.');
        runnerAssertSame('04:00', $r['pago50'],      'As 4h de H.E. 50% do periodo saem primeiro.');
        runnerAssertSame('56:00', $r['pagoBanco'],   'As 56h que faltam saem do banco.');
        runnerAssertSame('60:00', $r['totalPago'],   'O total pago e o que foi pedido.');
        runnerAssertSame('04:00', $r['saldoFinal'],  'Do bruto de 64:00 sobram as 04:00 nao pedidas.');

        /* O numero exato do endosso 485: periodo 26:15, H.E. 50% 05:15. */
        $edivan = endossoOrdemPagamento([
            'saldoAnterior' => '100:00', 'saldoPeriodo' => '26:15',
            'he100' => '00:00', 'he50' => '05:15', 'regimeBancoHoras' => true,
            'pagarHEComPeriodoNegativo' => true, 'pagamentoSolicitado' => '60:00',
        ]);
        runnerAssertSame('60:00', $edivan['totalPago'],
            'Pedir 60:00 tem de pagar 60:00, nao as 05:15 da H.E. classificada.');
        runnerAssertSame('54:45', $edivan['pagoBanco'], 'O que falta vem do banco.');
    }, $summary);

    runnerRunCase('saque-banco', 'parametro de HE 100% em periodo negativo vale tambem com pedido na tela', function (): void {
        /* "mesmo sem saldo positivo na compensacao do saldo mensal, ao
           cadastro o endosso sera realizado o pagamento e suas horas pagas
           sera inserida a banco de horas como negativo". A HE 100% e paga
           sempre e fica fora do valor pedido. */
        $r = endossoOrdemPagamento([
            'saldoAnterior' => '00:00', 'saldoPeriodo' => '-20:00',
            'he100' => '10:00', 'he50' => '04:00', 'regimeBancoHoras' => true,
            'pagarHEComPeriodoNegativo' => true, 'pagamentoSolicitado' => '60:00',
        ]);
        runnerAssertSame('10:00', $r['pago100'], 'A HE 100% tem de ser paga inteira.');
        runnerAssertSame('00:00', $r['pago50'], 'Periodo negativo nao deixa HE 50% para pagar.');
        runnerAssertSame('10:00', $r['totalPago'], 'So a HE 100% existe para pagar.');
        runnerAssertSame('-30:00', $r['saldoFinal'],
            'As horas pagas sem saldo entram no banco como negativo.');
    }, $summary);

    runnerRunCase('saque-banco', 'parametro de HE 100% com banco positivo paga a HE 100% a parte', function (): void {
        $r = endossoOrdemPagamento([
            'saldoAnterior' => '100:00', 'saldoPeriodo' => '-20:00',
            'he100' => '10:00', 'he50' => '04:00', 'regimeBancoHoras' => true,
            'pagarHEComPeriodoNegativo' => true, 'pagamentoSolicitado' => '60:00',
        ]);
        runnerAssertSame('10:00', $r['pago100'], 'A HE 100% e paga a parte.');
        runnerAssertSame('00:00', $r['pago50'],  'Periodo negativo nao tem HE 50% disponivel.');
        runnerAssertSame('60:00', $r['pagoBanco'], 'O pedido inteiro sai do banco.');
        runnerAssertSame('70:00', $r['totalPago'], 'Total = HE 100% + pedido.');
        runnerAssertSame('10:00', $r['saldoFinal'], 'Bruto 80:00 menos 70:00 pagos.');
    }, $summary);

    runnerRunCase('saque-banco', 'Edivan: pedido 60 paga 05:08 do periodo e 54:52 do banco', function (): void {
        /* Caso real: periodo 26:15 com HE 100% 21:07 e HE 50% 30:40; banco
           143:14. A HE 100% fica fora do pedido. O periodo disponivel para a
           HE 50% e 26:15 - 21:07 = 05:08; o banco completa 60:00 - 05:08. */
        $r = endossoOrdemPagamento([
            'saldoAnterior' => '143:14', 'saldoPeriodo' => '26:15',
            'he100' => '21:07', 'he50' => '30:40', 'regimeBancoHoras' => true,
            'pagamentoSolicitado' => '60:00',
        ]);
        runnerAssertSame('21:07', $r['pago100'], 'HE 100% paga a parte.');
        runnerAssertSame('05:08', $r['pago50'],  'HE 50% limitada ao que sobra do periodo.');
        runnerAssertSame('54:52', $r['pagoBanco'], 'O banco completa o pedido de 60:00.');
        runnerAssertSame('81:07', $r['totalPago'], 'Total = 21:07 + 05:08 + 54:52.');
        runnerAssertSame('88:22', $r['saldoFinal'], 'Bruto 169:29 menos 81:07 pagos.');
        runnerAssertSame('60:00', $r['tetoAplicado'], 'O campo guarda so o pedido de HE 50% + banco.');
    }, $summary);

    runnerRunCase('saque-banco', 'pedido nao paga menos que a ordem automatica com banco negativo', function (): void {
        /* No caso real de producao o banco esta em -382:05 e o periodo tem
           17:03 de HE 100%. A ordem automatica paga 17:03 mesmo assim. Um
           pedido manual nao pode zerar isso so porque o saldo bruto fechou
           negativo; o teto do link tambem nao pode escrever 00:00. */
        $r = endossoOrdemPagamento([
            'saldoAnterior' => '-382:05', 'saldoPeriodo' => '17:58',
            'he100' => '17:03', 'he50' => '00:00', 'regimeBancoHoras' => true,
            'pagarHEComPeriodoNegativo' => false, 'pagamentoSolicitado' => '60:00',
        ]);
        runnerAssertSame('17:03', $r['pago100'], 'A HE 100% do periodo continua paga.');
        runnerAssertSame('17:03', $r['totalPago'], 'O pedido nao pode pagar menos que o automatico.');
        runnerAssertSame('-381:10', $r['saldoFinal'], 'O banco continua negativo, como no fechamento automatico.');
    }, $summary);

    runnerRunCase('saque-banco', 'HE 100% fica fora do pedido; HE 50% e banco completam', function (): void {
        $r = endossoOrdemPagamento([
            'saldoAnterior' => '60:00', 'saldoPeriodo' => '10:00',
            'he100' => '06:00', 'he50' => '04:00', 'regimeBancoHoras' => true,
            'pagamentoSolicitado' => '08:00',
        ]);
        runnerAssertSame('06:00', $r['pago100'], 'A HE 100% nao entra no pedido.');
        runnerAssertSame('04:00', $r['pago50'],  'A HE 50% do periodo e consumida primeiro.');
        runnerAssertSame('04:00', $r['pagoBanco'], 'O restante do pedido sai do banco.');
        runnerAssertSame('14:00', $r['totalPago'], 'Total = HE 100% + pedido.');
        runnerAssertSame('56:00', $r['saldoFinal'], 'Bruto 70:00 menos 14:00 pagos.');
    }, $summary);

    runnerRunCase('saque-banco', 'o saque respeita o saldo positivo e nunca o inventa', function (): void {
        /* "limitando-se ao saldo positivo". Pedir 500 com 14:00 de saldo bruto
           paga 14:00, nao 500. */
        $r = endossoOrdemPagamento([
            'saldoAnterior' => '10:00', 'saldoPeriodo' => '04:00',
            'he100' => '00:00', 'he50' => '04:00',
            'regimeBancoHoras' => true, 'pagamentoSolicitado' => '500:00',
        ]);
        runnerAssertSame('14:00', $r['tetoAplicado'], 'Pelo link, o teto e o saldo bruto menos faltas.');
        runnerAssertSame('14:00', $r['totalPago'],    'Paga-se o que existe, nao o que foi pedido.');
        runnerAssertSame('00:00', $r['saldoFinal'],   'O saldo nao pode ficar negativo por saque.');
    }, $summary);

    runnerRunCase('saque-banco', 'o saque do banco nao existe sem pedido', function (): void {
        /* A ordem automatica nao saca banco nenhum: ela paga HE classificada e
           so. Se isto quebrar, o fechamento automatico passou a esvaziar o
           banco de horas de todo mundo. */
        foreach ([true, false] as $banco) {
            $r = endossoOrdemPagamento([
                'saldoAnterior' => '60:00', 'saldoPeriodo' => '10:00',
                'he100' => '02:00', 'he50' => '08:00',
                'regimeBancoHoras' => $banco,
            ]);
            runnerAssertSame('00:00', $r['pagoBanco'],
                'Sem pedido na tela nao ha saque do banco, com ou sem regime.');
        }
    }, $summary);

    runnerRunCase('saque-banco', 'com banco de horas a ordem automatica ainda nao paga a HE 50%', function (): void {
        /* A mudanca da Regra 5 nao pode ter vazado para a ordem automatica. */
        $auto = endossoOrdemPagamento([
            'saldoAnterior' => '00:00', 'saldoPeriodo' => '10:00',
            'he100' => '02:00', 'he50' => '08:00', 'regimeBancoHoras' => true,
        ]);
        runnerAssertSame('00:00', $auto['pago50'],    'Com banco e sem pedido, a HE 50% vai ao banco.');
        runnerAssertSame('02:00', $auto['totalPago'], 'Paga-se so a HE 100%.');
    }, $summary);

    runnerRunCase('saque-banco', 'os cinco exemplos da especificacao seguem fechando', function (): void {
        $casos = [
            ['00:00', '02:00', '01:00', '10:00', false, true,  '10:00', '00:00', '00:00'],
            ['00:00', '14:00', '04:00', '10:00', false, true,  '10:00', '04:00', '00:00'],
            ['00:00', '02:00', '01:00', '10:00', true,  false, '02:00', '00:00', '00:00'],
            ['02:00', '02:00', '01:00', '10:00', true,  false, '02:00', '00:00', '02:00'],
            ['02:00', '16:00', '04:00', '10:00', true,  false, '10:00', '00:00', '08:00'],
        ];
        foreach ($casos as $i => [$sa, $sp, $h5, $h1, $banco, $pn, $e100, $e50, $esf]) {
            $r = endossoOrdemPagamento([
                'saldoAnterior' => $sa, 'saldoPeriodo' => $sp,
                'he50' => $h5, 'he100' => $h1,
                'regimeBancoHoras' => $banco, 'pagarHEComPeriodoNegativo' => $pn,
            ]);
            $n = $i + 1;
            runnerAssertSame($e100, $r['pago100'],    "Exemplo {$n}: HE 100% paga.");
            runnerAssertSame($e50,  $r['pago50'],     "Exemplo {$n}: HE 50% paga.");
            runnerAssertSame($esf,  $r['saldoFinal'], "Exemplo {$n}: saldo final.");
            runnerAssertSame('00:00', $r['pagoBanco'], "Exemplo {$n}: sem pedido, sem saque.");
        }
    }, $summary);

    runnerRunCase('saque-banco', 'o total pago continua sendo a soma das tres parcelas', function (): void {
        /* Se o total deixar de fechar com as parcelas, a folha e o endosso
           passam a contar historias diferentes. */
        foreach ([['64:00', true], ['10:00', false], ['', true], ['', false]] as [$pedido, $banco]) {
            $r = endossoOrdemPagamento([
                'saldoAnterior' => '60:00', 'saldoPeriodo' => '04:00',
                'he100' => '01:00', 'he50' => '03:00',
                'regimeBancoHoras' => $banco, 'pagamentoSolicitado' => $pedido,
            ]);
            $soma = endossoMinutos($r['pago100']) + endossoMinutos($r['pago50']) + endossoMinutos($r['pagoBanco']);
            runnerAssertSame(endossoMinutos($r['totalPago']), $soma,
                'Total pago tem de ser HE 100% + HE 50% + saque do banco.');
        }
    }, $summary);
}
/**
 * A legenda e a ajuda dos campos tem de descrever o codigo.
 *
 * Texto de tela que promete mais do que o sistema faz e pior do que texto
 * nenhum: o usuario decide pagamento confiando nele. Estes casos travam as
 * afirmacoes que foram encontradas divergindo do codigo.
 */
function runnerLegendaTests(array &$summary): void
{
    global $appDir;
    require_once dirname($appDir) . '/contex20/calculo_endosso.php';

    runnerRunCase('legenda', '00:00 zera a HE 50% + banco, mas nao a HE 100%', function (): void {
        /* A HE 100% fica fora do campo: zero digitado nao pode anular a hora
           extraordinaria que a ordem automatica paga. Em branco, o sistema
           segue a ordem automatica inteira. */
        $base = [
            'saldoAnterior' => '00:00', 'saldoPeriodo' => '10:00',
            'he100' => '08:00', 'he50' => '02:00', 'regimeBancoHoras' => false,
        ];
        $branco = endossoOrdemPagamento($base + ['pagamentoSolicitado' => '']);
        $zero   = endossoOrdemPagamento($base + ['pagamentoSolicitado' => '00:00']);

        runnerAssertSame('10:00', $branco['totalPago'], 'Em branco segue a ordem automatica.');
        runnerAssertSame('08:00', $zero['totalPago'],   'Zero pedido zera so a HE 50% + banco.');
        runnerAssertSame('08:00', $zero['pago100'],     'A HE 100% continua paga.');
        runnerAssertSame('00:00', $zero['pago50'],      'A HE 50% nao e paga com pedido zero.');
        runnerAssertSame('periodo positivo', $branco['origemTeto'], 'Em branco o teto vem da regra.');
        runnerAssertSame('pedido na tela (HE 50% + banco)', $zero['origemTeto'],
			'Zero digitado e pedido, nao ausencia.');
    }, $summary);

    runnerRunCase('legenda', 'com banco de horas o pedido ALCANCA a HE 50% e saca o banco', function (): void {
		/* Este caso ja afirmou o contrario. A especificacao de 03/12 dizia que
		   a HE 50% e paga "apenas quando nao ha regime de banco de horas", sem
		   distinguir ordem automatica de pedido na tela, e o codigo bloqueava a
		   HE 50% nos dois casos. A de 04/12 fechou a duvida com numeros: com
		   pedido, a HE 50% do periodo e paga e a diferenca sai do banco. O
		   bloqueio vale so para a ordem automatica. */
		$base = [
			'saldoAnterior' => '00:00', 'saldoPeriodo' => '10:00',
			'he100' => '02:00', 'he50' => '08:00',
			'pagamentoSolicitado' => '10:00',
		];
		$com = endossoOrdemPagamento($base + ['regimeBancoHoras' => true]);
		$sem = endossoOrdemPagamento($base + ['regimeBancoHoras' => false]);

		runnerAssertSame('08:00', $com['pago50'],
			'Com pedido, a HE 50% do periodo e paga mesmo havendo banco de horas.');
		runnerAssertSame('10:00', $com['totalPago'], 'O pedido e atendido por inteiro.');
		runnerAssertSame($sem['totalPago'], $com['totalPago'],
			'Com pedido, o regime de banco nao muda o total pago.');

		/* E a ordem automatica, sem pedido, segue distinguindo. */
		$autoCom = endossoOrdemPagamento([
			'saldoAnterior' => '00:00', 'saldoPeriodo' => '10:00',
			'he100' => '02:00', 'he50' => '08:00', 'regimeBancoHoras' => true,
		]);
		runnerAssertSame('00:00', $autoCom['pago50'],
			'Sem pedido e com banco, a HE 50% continua indo para o banco.');
	}, $summary);

    runnerRunCase('legenda', 'a tela nao repete afirmacoes que o codigo desmente', function () use ($appDir): void {
        $fonte = runnerReadFile($appDir . '/cadastro_endosso.php');
        $erradas = [
            'Em branco ou 00:00'   => 'A ajuda voltou a dizer que 00:00 equivale a em branco.',
            'So aparece para administrador' => 'A legenda voltou a dizer que so administrador ve a Empresa.',
			'nao vai para a HE 50%' => 'A legenda voltou a dizer que o pedido nao alcanca a HE 50%.',
			'pedir mais do que a HE 100% trabalhada nao aumenta' => 'A legenda voltou a negar o saque do banco.',
        ];
        foreach ($erradas as $texto => $porque) {
            runnerAssertSame(0, substr_count($fonte, $texto), $porque);
        }
    }, $summary);

    runnerRunCase('legenda', 'a tela oferece pagar somente o saldo do periodo', function () use ($appDir): void {
        /* O usuario nao consegue calcular de cabeca quanto do periodo sobra
           depois da HE 100%. O atalho precisa existir na tela e chamar o
           mesmo nucleo, com o banco desligado. */
        $fonte = runnerReadFile($appDir . '/cadastro_endosso.php');
        $js = runnerReadFile($appDir . '/js/cadastro_endosso.js');
        runnerAssertContains('function pegarSaldoPeriodo()', $fonte,
            'A acao que preenche somente o periodo deveria existir.');
        runnerAssertContains('pegarSaldoTotal(true);', $fonte,
            'Somente o periodo deve chamar o mesmo calculo, com o banco desligado.');
        runnerAssertContains('Inserir somente o saldo do período.', $fonte,
            'O atalho precisa aparecer na tela.');
        runnerAssertContains("button.value = 'pegarSaldoPeriodo';", $js,
            'O link precisa disparar a acao pegarSaldoPeriodo.');
    }, $summary);

    runnerRunCase('legenda', 'a chave da legenda e o rotulo da tela batem', function () use ($appDir): void {
        /* Legenda que nomeia o campo diferente do rotulo faz o usuario procurar
           uma linha que, para ele, nao existe. */
        $fonte = runnerReadFile($appDir . '/cadastro_endosso.php');
        foreach (['Máx. de HE Semanal a pagar', 'Horas a descontar', 'Zerar saldos negativos?'] as $rotulo) {
            runnerAssertTrue(
                substr_count($fonte, $rotulo) >= 2,
                "O rotulo \"{$rotulo}\" tem de aparecer na tela E na legenda, escrito igual."
            );
        }
    }, $summary);

    runnerRunCase('legenda', 'a legenda cobre as regras que a tela aplica calada', function () use ($appDir): void {
        $fonte = runnerReadFile($appDir . '/cadastro_endosso.php');
        /* Cada regra abaixo e aplicada pelo codigo e recusa ou altera o
           fechamento. Se nao estiver na legenda, o usuario descobre por erro. */
        $pares = [
            'data atual ou datas futuras' => 'incluir o dia de hoje nem data futura',
            'mais de um mês'              => 'no maximo <b>um mes</b>',
        ];
        foreach ($pares as $regraNoCodigo => $textoNaLegenda) {
            runnerAssertContains($regraNoCodigo, $fonte, "A regra \"{$regraNoCodigo}\" saiu do codigo?");
            runnerAssertContains($textoNaLegenda, $fonte,
                "O codigo recusa \"{$regraNoCodigo}\" e a legenda nao avisa.");
        }
    }, $summary);
}

function runnerOptionalEndossoRuntimeTests(array &$summary): void
{
    if (!isset($_SERVER['argv']) || !in_array('--endosso-runtime', $_SERVER['argv'], true)) {
        return;
    }

    runnerRunCase('endosso-runtime', 'helpers de endosso carregam', function (): void {
        runnerAssertSame('2026-05-01', endosso_mes_sql('2026-05'), 'Conversao mes/ano incorreta.');
        runnerAssertMatches('/^\d{4}-\d{2}-01$/', endosso_mes_sql('invalid'), 'Fallback de mes invalido incorreto.');
    }, $summary);

    runnerRunCase('endosso-runtime', 'condicao de empresa usa coluna quando disponivel', function (): void {
        if (!function_exists('endosso_has_empresa_col')) {
            runnerSkip('SKIP: helper endosso_has_empresa_col nao esta disponivel.');
        }

        if (endosso_has_empresa_col()) {
            $condicao = endosso_empresa_cond(7);
            runnerAssertContains('endo_nb_empresa = 7', $condicao, 'Condicao de empresa nao foi montada corretamente.');
        } else {
            runnerAssertSame('', endosso_empresa_cond(7), 'Sem coluna de empresa a condicao deve ser vazia.');
        }
    }, $summary);

    runnerRunCase('endosso-runtime', 'ids de endosso por mes retornam array unico', function (): void {
        $empresa = runnerFetchOne("SELECT empr_nb_id FROM empresa WHERE empr_tx_status = 'ativo' ORDER BY empr_nb_id ASC LIMIT 1");
        if (empty($empresa['empr_nb_id'])) {
            runnerSkip('SKIP: nao foi encontrada empresa ativa para validar ids de endosso.');
        }

        $registro = runnerFetchOne(
            "SELECT endo_nb_entidade, endo_tx_mes FROM endosso WHERE endo_tx_status = 'ativo' AND endo_nb_empresa = " . (int)$empresa['empr_nb_id'] . " ORDER BY endo_tx_mes DESC LIMIT 1"
        );
        if (empty($registro['endo_nb_entidade']) || empty($registro['endo_tx_mes'])) {
            runnerSkip('SKIP: nao existe endosso para a empresa selecionada.');
        }

        $ids = endosso_ids_mes((int)$empresa['empr_nb_id'], (string)$registro['endo_tx_mes']);
        runnerAssertTrue(is_array($ids), 'endosso_ids_mes deve retornar array.');
        runnerAssertTrue(in_array((int)$registro['endo_nb_entidade'], $ids, true), 'endosso_ids_mes deve conter a entidade do registro selecionado.');
        runnerAssertSame(array_values(array_unique($ids)), $ids, 'endosso_ids_mes deve retornar ids unicos e reindexados.');
    }, $summary);

    runnerRunCase('endosso-runtime', 'filtro de admissao usa o fim da competencia', function (): void {
        $cond = endosso_cond_admissao(0, '2026-11');
        runnerAssertContains("entidade.enti_tx_admissao IS NULL OR entidade.enti_tx_admissao <= '2026-11-30'", $cond,
            'Funcionario admitido depois do fim da competencia nao pode entrar na lista.');
        $condFev = endosso_cond_admissao(0, '2026-02');
        runnerAssertContains("entidade.enti_tx_admissao <= '2026-02-28'", $condFev,
            'O limite de admissao deve respeitar o ultimo dia do mes.');
    }, $summary);
}

function runnerIntegrationTests(array &$summary): void
{
    global $appDir;

    runnerRunCase('integration', 'diaDetalhePonto retorna estrutura completa', function (): void {
        $motorista = runnerFetchOne(
            "SELECT * FROM entidade WHERE enti_tx_status = 'ativo' AND enti_tx_ocupacao IN ('Motorista', 'Ajudante', 'Funcionário', 'Terceirizado', 'Tercerizado') ORDER BY enti_nb_id ASC LIMIT 1"
        );
        if (empty($motorista)) {
            runnerSkip('SKIP: nao foi encontrado funcionario elegivel para testar diaDetalhePonto.');
        }

        $dataTeste = !empty($motorista['enti_tx_admissao']) ? substr((string)$motorista['enti_tx_admissao'], 0, 10) : date('Y-m-d');
        $resultado = diaDetalhePonto($motorista, $dataTeste);

        $chavesObrigatorias = [
            'data',
            'diaSemana',
            'inicioJornada',
            'fimJornada',
            'jornadaPrevista',
            'diffJornadaEfetiva',
            'diffSaldo',
            'adicionalNoturno',
        ];

        foreach ($chavesObrigatorias as $chave) {
            runnerAssertTrue(array_key_exists($chave, $resultado), 'Chave ausente em diaDetalhePonto: ' . $chave);
        }

        runnerAssertTrue(is_string($resultado['diffSaldo']), 'diffSaldo deve ser string.');
        runnerAssertTrue(is_string($resultado['jornadaPrevista']), 'jornadaPrevista deve ser string.');
    }, $summary);

    runnerRunCase('integration', 'montarEndossoMes nao quebra para registro real', function (): void {
        $registro = runnerFetchOne(
            "SELECT endo_nb_entidade, endo_tx_ate FROM endosso WHERE endo_tx_status = 'ativo' ORDER BY endo_tx_ate DESC LIMIT 1"
        );
        if (empty($registro['endo_nb_entidade']) || empty($registro['endo_tx_ate'])) {
            runnerSkip('SKIP: nao foi encontrado endosso ativo para testar montarEndossoMes.');
        }

        $motorista = runnerFetchOne(
            "SELECT * FROM entidade WHERE enti_nb_id = " . (int)$registro['endo_nb_entidade'] . " LIMIT 1"
        );
        if (empty($motorista)) {
            runnerSkip('SKIP: nao foi possivel recuperar a entidade do endosso selecionado.');
        }

        $dataMes = new DateTime(substr((string)$registro['endo_tx_ate'], 0, 7) . '-01');
        $resultado = montarEndossoMes($dataMes, $motorista);

        runnerAssertTrue(is_array($resultado), 'montarEndossoMes deve retornar array.');
        if (!empty($resultado)) {
            runnerAssertTrue(array_key_exists('totalResumo', $resultado), 'Resultado de montarEndossoMes deve conter totalResumo quando ha dados.');
            runnerAssertTrue(array_key_exists('endo_tx_pontos', $resultado), 'Resultado de montarEndossoMes deve conter endo_tx_pontos quando ha dados.');
        }
    }, $summary);

    runnerRunCase('integration', 'contratos de permissao e menu continuam coerentes', function (): void {
        global $appDir;

        $checkPermission = runnerReadFile($appDir . '/check_permission.php');
        runnerAssertContains('/batida_ponto.php', $checkPermission, 'Regra especial de batida foi removida.');
        runnerAssertContains('/espelho_ponto.php', $checkPermission, 'Regra especial de espelho foi removida.');

        $menu = runnerReadFile($appDir . '/menu_estrutura.php');
        runnerAssertContains('/endosso.php', $menu, 'Menu consultando endosso foi alterado.');
        runnerAssertContains('/espelho_ponto.php', $menu, 'Menu de espelho foi alterado.');
        runnerAssertContains('/paineis/endosso.php', $menu, 'Menu do painel de endosso foi alterado.');

        // menu.php e o cabecalho da assinatura nao tem mais lista propria: leem a mesma estrutura.
        $menuRender = runnerReadFile($appDir . '/menu.php');
        runnerAssertContains('menu_estrutura_do_nivel(', $menuRender, 'menu.php deixou de usar a estrutura compartilhada do menu.');
        $layoutHeader = runnerReadFile($appDir . '/assinatura/componentes/layout_header.php');
        runnerAssertContains('menu_estrutura_do_nivel(', $layoutHeader, 'Header de assinatura deixou de usar a estrutura compartilhada do menu.');
    }, $summary);

    runnerEscalaDsrCalculoTests($summary);
    runnerPlacaProximaTests($summary);
}

/**
 * Busca da placa mais provavel de uma batida sem placa.
 *
 * Nenhum caso aqui chama a API de logistica. Suite que depende de HTTP externo
 * falha quando a rede cai e para de ser sinal; o que precisa de rede foi
 * conferido a mao pelos scripts _testar_placa_proxima.php e
 * _testar_endpoint_placa.php. Ficam aqui a conta de distancia, a ordenacao do
 * ranking, a leitura da resposta da API (com amostra real) e as recusas.
 */
function runnerPlacaProximaTests(array &$summary): void
{
    global $appDir;
    require_once $appDir . '/placa_proxima.php';

    runnerRunCase('integration', 'placa proxima: distancia em metros bate com valor conhecido', function (): void {
        /* Um grau de latitude vale ~111,2 km. A origem nao pode ser 0,0:
           ali a funcao entende "sem coordenada", de proposito. */
        $m = placaProximaDistanciaMetros(-22.0, -43.0, -21.0, -43.0);
        runnerAssertTrue(
            abs($m - 111195) < 400,
            'Um grau de latitude deveria dar ~111,2 km, deu ' . round($m) . ' m.'
        );

        /* Mesma coordenada: zero. */
        runnerAssertSame(0, intval(round(placaProximaDistanciaMetros(-22.7, -43.3, -22.7, -43.3))), 'Mesma coordenada deveria dar zero.');

        /* ~111 m por 0,001 grau de latitude. */
        $m = placaProximaDistanciaMetros(-22.700000, -43.300000, -22.701000, -43.300000);
        runnerAssertTrue(abs($m - 111) < 3, '0,001 grau deveria dar ~111 m, deu ' . round($m) . ' m.');

        /* Coordenada zerada e ausencia de coordenada, nao a ilha a 0,0: sem
           isto a placa apareceria a 5.000 km em vez de fora da lista. */
        runnerAssertTrue(placaProximaDistanciaMetros(0, 0, -22.7, -43.3) < 0, 'Coordenada zerada deveria ser recusada.');
        runnerAssertTrue(placaProximaDistanciaMetros(-22.7, -43.3, 0, 0) < 0, 'Coordenada zerada deveria ser recusada.');
    }, $summary);

    runnerRunCase('integration', 'placa proxima: distancia e defasagem saem em texto legivel', function (): void {
        runnerAssertSame('370 m', placaProximaFormatarDistancia(370.4), 'Abaixo de 1 km deveria sair em metros.');
        runnerAssertSame('1,00 km', placaProximaFormatarDistancia(1000.0), 'Em 1 km deveria virar km.');
        runnerAssertSame('9,99 km', placaProximaFormatarDistancia(9990.0), 'Abaixo de 10 km usa duas casas.');
        runnerAssertSame('12,3 km', placaProximaFormatarDistancia(12345.0), 'De 10 km para cima usa uma casa.');
        runnerAssertSame('123,5 km', placaProximaFormatarDistancia(123456.0), 'De 10 km para cima usa uma casa.');
        runnerAssertSame('-', placaProximaFormatarDistancia(-1.0), 'Sem medida deveria sair como tracinho.');

        runnerAssertSame('45s', placaProximaFormatarDefasagem(45), 'Menos de um minuto sai em segundos.');
        runnerAssertSame('11 min', placaProximaFormatarDefasagem(11 * 60 + 20), 'Minutos.');
        runnerAssertSame('2h 05min', placaProximaFormatarDefasagem(2 * 3600 + 5 * 60), 'Horas e minutos.');
        runnerAssertSame('30 min', placaProximaFormatarDefasagem(-1800), 'Defasagem negativa conta pelo modulo.');
    }, $summary);

    runnerRunCase('integration', 'placa proxima: le a resposta da API no formato real', function (): void {
        /* Amostra copiada de uma resposta de verdade do POST /data1. */
        $amostra = '[{"vehicle_plate":"SSA2D62","longitude":"-46.1824437","latitude":"-22.7813993",'
            . '"speed":"0","ignition":"false","moduleTime":"2026-10-08T00:18:32.0","hodometro":"147719",'
            . '"endereco":"Unnamed Road, Camanducaia, MG","nomeMotorista":"","cnpj":"08036202000103"},'
            . '{"vehicle_plate":"SSA2D62","longitude":"-46.1824309","latitude":"-22.7814685",'
            . '"speed":"62","moduleTime":"2026-10-08T00:48:35.0","hodometro":"147719","endereco":"R A, MG"}]';

        $trilha = placaProximaNormalizarTrilha($amostra);
        runnerAssertSame(2, count($trilha), 'As duas posicoes da amostra deveriam ser lidas.');

        /* O moduleTime e o que esta busca precisa: o cliente do modulo de
           diarias joga esse campo fora, e sem ele nao da para saber onde o
           veiculo estava na hora da batida. */
        runnerAssertSame(
            strtotime('2026-10-08 00:18:32'),
            $trilha[0]['ts'],
            'O moduleTime nao foi convertido em horario.'
        );
        runnerAssertSame('00:18:32', $trilha[0]['hora'], 'A hora da posicao saiu errada.');
        runnerAssertTrue(abs($trilha[0]['lat'] - (-22.7813993)) < 0.0000001, 'A latitude nao foi lida.');
        runnerAssertTrue(abs($trilha[0]['lon'] - (-46.1824437)) < 0.0000001, 'A longitude nao foi lida.');
        runnerAssertSame('Unnamed Road, Camanducaia, MG', $trilha[0]['endereco'], 'O endereco nao foi lido.');
        runnerAssertSame(62, $trilha[1]['velocidade'], 'A velocidade nao foi lida.');

        /* Linha sem coordenada ou sem horario nao entra. */
        $trilha = placaProximaNormalizarTrilha('[{"latitude":"0","longitude":"0","moduleTime":"2026-10-08T01:00:00.0"},'
            . '{"latitude":"-22.7","longitude":"-43.3"},'
            . '{"latitude":"-22.7","longitude":"-43.3","moduleTime":"2026-10-08T02:00:00.0"}]');
        runnerAssertSame(1, count($trilha), 'Posicao sem coordenada ou sem horario nao deveria entrar.');

        /* A API responde {ok:false} quando nao tem dado para a placa. */
        runnerAssertSame(0, count(placaProximaNormalizarTrilha('{"ok":false,"erro":"sem dados"}')), 'ok:false deveria virar trilha vazia.');
        runnerAssertSame(0, count(placaProximaNormalizarTrilha('')), 'Resposta vazia deveria virar trilha vazia.');
        runnerAssertSame(0, count(placaProximaNormalizarTrilha('nao e json')), 'Resposta invalida deveria virar trilha vazia.');
    }, $summary);

    runnerRunCase('integration', 'placa proxima: ranking ordena por distancia e respeita a janela', function (): void {
        $ts = strtotime('2026-10-08 08:56:00');

        /* Batida em -22.70, -43.29. Tres placas a distancias diferentes e uma
           com posicao so muito depois do horario. */
        $trilhas = [
            'LONGE' => [['lat' => -22.80, 'lon' => -43.29, 'ts' => $ts + 60,   'hora' => '08:57:00', 'endereco' => '', 'velocidade' => 0]],
            'PERTO' => [['lat' => -22.7005, 'lon' => -43.29, 'ts' => $ts - 120, 'hora' => '08:54:00', 'endereco' => '', 'velocidade' => 0]],
            'MEIO'  => [['lat' => -22.71, 'lon' => -43.29, 'ts' => $ts + 30,   'hora' => '08:56:30', 'endereco' => '', 'velocidade' => 0]],
            'TARDE' => [['lat' => -22.7001, 'lon' => -43.29, 'ts' => $ts + 7200, 'hora' => '10:56:00', 'endereco' => '', 'velocidade' => 0]],
            'VAZIA' => [],
        ];

        $ranking = placaProximaRanking($trilhas, -22.70, -43.29, $ts, 60);

        $ok = array_values(array_filter($ranking, function ($r) { return $r['situacao'] === 'ok'; }));
        runnerAssertSame(3, count($ok), 'Deveriam entrar tres placas: as outras estao fora da janela ou sem trilha.');
        runnerAssertSame('PERTO', $ok[0]['placa'], 'A mais perto deveria vir primeiro.');
        runnerAssertSame('MEIO', $ok[1]['placa'], 'A do meio deveria vir em segundo.');
        runnerAssertSame('LONGE', $ok[2]['placa'], 'A mais longe deveria vir por ultimo.');

        runnerAssertSame(1, $ok[0]['posicao'], 'A numeracao do ranking comeca em 1.');
        runnerAssertSame(3, $ok[2]['posicao'], 'A numeracao do ranking deveria ser sequencial.');

        /* A que so tem posicao duas horas depois fica fora e diz por que. */
        $porPlaca = [];
        foreach ($ranking as $r) { $porPlaca[$r['placa']] = $r; }
        runnerAssertSame('fora_da_janela', $porPlaca['TARDE']['situacao'], 'Posicao a 2h da batida deveria ficar fora da janela.');
        runnerAssertSame('sem_trilha', $porPlaca['VAZIA']['situacao'], 'Placa sem posicao no dia deveria ser marcada como tal.');
        runnerAssertTrue($porPlaca['TARDE']['posicao'] === null, 'Quem fica fora nao recebe posicao no ranking.');

        /* Com a janela aberta, a de duas horas passa a contar - e ela esta
           perto no espaco, entao assume a lideranca. */
        $ranking = placaProximaRanking($trilhas, -22.70, -43.29, $ts, 240);
        $ok = array_values(array_filter($ranking, function ($r) { return $r['situacao'] === 'ok'; }));
        runnerAssertSame(4, count($ok), 'Com janela de 4h a placa de 2h depois deveria entrar.');
        runnerAssertSame('TARDE', $ok[0]['placa'], 'Na janela larga a mais perto no espaco lidera.');
        runnerAssertSame('2h 00min', $ok[0]['defasagemTx'], 'A defasagem precisa aparecer: e o que avisa que a medida e de outro horario.');
    }, $summary);

    runnerRunCase('integration', 'placa proxima: empate de distancia desempata pelo horario', function (): void {
        /* Dois veiculos no mesmo patio ficam a metros um do outro. Entre eles a
           distancia nao decide nada, entao vale a medida mais perto da batida. */
        $ts = strtotime('2026-10-08 08:56:00');
        $trilhas = [
            'ANTIGA' => [['lat' => -22.70, 'lon' => -43.29, 'ts' => $ts - 1500, 'hora' => '08:31:00', 'endereco' => '', 'velocidade' => 0]],
            'RECENTE' => [['lat' => -22.70, 'lon' => -43.29, 'ts' => $ts - 10,  'hora' => '08:55:50', 'endereco' => '', 'velocidade' => 0]],
        ];

        $ranking = placaProximaRanking($trilhas, -22.70, -43.29, $ts, 60);
        runnerAssertSame('RECENTE', $ranking[0]['placa'], 'Com a mesma distancia, a medida mais perto do horario vem primeiro.');
    }, $summary);

    runnerRunCase('integration', 'placa proxima: busca recusa batida sem coordenada e inexistente', function (): void {
        /* Estes dois caminhos saem antes de qualquer chamada HTTP. */
        $r = placaProximaDoPonto(0);
        runnerAssertTrue(empty($r['ok']), 'Sem id a busca deveria recusar.');

        $r = placaProximaDoPonto(999999999);
        runnerAssertTrue(empty($r['ok']), 'Batida inexistente deveria recusar.');
        runnerAssertContains('não encontrada', $r['erro'], 'O motivo deveria dizer que a batida nao existe.');

        $semCoord = runnerFetchOne(
            "SELECT pont_nb_id FROM ponto WHERE pont_tx_latitude IS NULL OR pont_tx_latitude = 0 LIMIT 1"
        );
        if (empty($semCoord)) {
            runnerSkip('SKIP: nao ha batida sem coordenada no banco.');
            return;
        }
        $r = placaProximaDoPonto($semCoord['pont_nb_id']);
        runnerAssertTrue(empty($r['ok']), 'Batida sem coordenada deveria recusar.');
        runnerAssertContains('latitude', $r['erro'], 'O motivo deveria citar a falta de coordenada.');
    }, $summary);

    runnerRunCase('integration', 'placa proxima: gravar so aceita placa da empresa do funcionario', function (): void {
        $alvo = runnerFetchOne(
            "SELECT p.pont_nb_id, p.pont_tx_placa, e.enti_nb_empresa
                FROM ponto p
                JOIN entidade e ON e.enti_tx_matricula = p.pont_tx_matricula
                WHERE p.pont_tx_latitude IS NOT NULL AND p.pont_tx_latitude <> 0
                  AND EXISTS (SELECT 1 FROM placa WHERE plac_nb_empresa = e.enti_nb_empresa)
                ORDER BY p.pont_nb_id DESC LIMIT 1"
        );
        if (empty($alvo)) {
            runnerSkip('SKIP: nao ha batida com coordenada numa empresa com placa cadastrada.');
            return;
        }

        $idPonto = intval($alvo['pont_nb_id']);
        $placaAntes = $alvo['pont_tx_placa'];

        $placas = placaProximaPlacasDaEmpresa($alvo['enti_nb_empresa']);
        runnerAssertTrue(!empty($placas), 'A empresa deveria ter placa cadastrada.');

        try {
            /* Texto inventado nao entra: a tela manda uma string, e sem esta
               conferencia daria para gravar qualquer coisa no campo. */
            $r = placaProximaGravar($idPonto, 'XXX0000', 1);
            runnerAssertTrue(empty($r['ok']), 'Placa inventada deveria ser recusada.');
            runnerAssertContains('não está cadastrada', $r['erro'], 'O motivo deveria dizer que a placa nao e da empresa.');

            /* Placa de outra empresa tambem nao. */
            $outra = runnerFetchOne(
                "SELECT plac_tx_placa FROM placa WHERE plac_nb_empresa <> " . intval($alvo['enti_nb_empresa']) . " LIMIT 1"
            );
            if (!empty($outra)) {
                $r = placaProximaGravar($idPonto, $outra['plac_tx_placa'], 1);
                runnerAssertTrue(empty($r['ok']), 'Placa de outra empresa deveria ser recusada.');
            }

            /* A placa certa entra, com a trilha de quem mexeu. */
            $r = placaProximaGravar($idPonto, $placas[0], 1);
            runnerAssertTrue(!empty($r['ok']), 'A placa da empresa deveria ser aceita.');

            $depois = runnerFetchOne("SELECT pont_tx_placa, pont_nb_userAtualiza FROM ponto WHERE pont_nb_id = {$idPonto}");
            runnerAssertSame($placas[0], strval($depois['pont_tx_placa']), 'A placa gravada nao foi a pedida.');
            runnerAssertSame(1, intval($depois['pont_nb_userAtualiza']), 'Quem gravou deveria ficar registrado.');
        } finally {
            query(
                "UPDATE ponto SET pont_tx_placa = "
                . ($placaAntes === null ? "NULL" : "'" . str_replace("'", "", $placaAntes) . "'")
                . " WHERE pont_nb_id = {$idPonto}"
            );
        }

        $volta = runnerFetchOne("SELECT pont_tx_placa FROM ponto WHERE pont_nb_id = {$idPonto}");
        runnerAssertSame(
            strval($placaAntes),
            strval($volta['pont_tx_placa']),
            'O teste nao devolveu a placa que estava na batida.'
        );
    }, $summary);

    runnerRunCase('integration', 'placa proxima: cache das trilhas existe e a migracao repete sem erro', function (): void {
        placaProximaGarantirCache();
        placaProximaGarantirCache();

        runnerAssertTrue(
            (bool) runnerFetchOne("SHOW TABLES LIKE 'placa_posicao_cache'"),
            'A tabela de cache das trilhas nao foi criada.'
        );

        /* Trilha de dia passado nao muda, e o gestor confere varias batidas do
           mesmo dia: sem cache seriam 29 requisicoes por clique. */
        global $appDir;
        $fonte = runnerReadFile($appDir . '/placa_proxima.php');
        runnerAssertContains('curl_multi_init', $fonte, 'As consultas precisam ir em paralelo: serial a tela estoura o tempo.');
        runnerAssertContains('placa_posicao_cache', $fonte, 'O cache das trilhas saiu do codigo.');
        runnerAssertContains('date("Y-m-d")', $fonte, 'O dia de hoje nao pode ser guardado: a trilha dele ainda cresce.');
    }, $summary);

    runnerRunCase('integration', 'placa proxima: a tela e o endpoint estao ligados e protegidos', function (): void {
        global $appDir;

        /* O botao no grid do ajuste, so onde resolve algo. */
        $ajuste = runnerReadFile($appDir . '/ajuste_ponto.php');
        runnerAssertContains('placa_proxima.php', $ajuste, 'O ajuste de ponto deixou de incluir a regra.');
        runnerAssertContains('buscarPlacaProximaJS(', $ajuste, 'O botao saiu do grid do ajuste de ponto.');
        runnerAssertContains('placaProximaBlocoModal()', $ajuste, 'O popup saiu da tela.');
        runnerAssertContains("pont_tx_placa IS NULL OR pont_tx_placa = ''", $ajuste, 'O botao deveria aparecer so onde a placa esta vazia.');
        runnerAssertContains('pont_tx_latitude IS NOT NULL', $ajuste, 'O botao deveria aparecer so onde ha coordenada.');

        /* O require antes do include que arrasta o conecta, pelo mesmo motivo
           de sempre: o dispatcher do POST roda dentro daquele include. */
        $posRequire = strpos($ajuste, 'placa_proxima.php');
        $posPonto = strpos($ajuste, 'require_once __DIR__."/funcoes_ponto.php"');
        runnerAssertTrue($posPonto !== false, 'O ajuste mudou a forma de incluir o funcoes_ponto.php.');
        runnerAssertTrue(
            $posRequire < $posPonto,
            'O require do placa_proxima.php precisa vir antes do funcoes_ponto.php, que inclui o conecta.php.'
        );

        /* O endpoint: permissao conferida e acao em chave propria. */
        $endpoint = runnerReadFile($appDir . '/ajax_placa_proxima.php');
        runnerAssertContains('conecta.php', $endpoint, 'O endpoint precisa passar pelo portao de login.');
        runnerAssertContains('usuarioPodeAcessar(', $endpoint, 'O endpoint precisa conferir permissao: a resposta expoe a posicao da frota.');
        runnerAssertTrue(
            preg_match('/\$_POST\["placaAcao"\]/', $endpoint) === 1,
            'A acao do endpoint deveria ser lida de $_POST["placaAcao"].'
        );
        runnerAssertSame(
            0,
            preg_match_all('/=\s*\$_POST\["acao"\]/', $endpoint),
            'O endpoint nao pode ler $_POST["acao"]: o contex20 executa esse valor como nome de funcao.'
        );
    }, $summary);
}

/**
 * O calculo no regime de escala, com o DSR marcado no quadrado do dia.
 *
 * Os casos do runnerDiaSemanaPercentualTests cobrem o horas_por_dia, que le a
 * tabela por dia da semana. Aqui o caminho e outro: a marca sai da linha de
 * escala_dia do dia do ciclo.
 */
function runnerEscalaDsrCalculoTests(array &$summary): void
{
    diaSemanaGarantirColunasEscala();

    /* ── Primeiro o que nao depende de funcionario cadastrado ─────────── */

    runnerRunCase('integration', 'escala: colunas de DSR entram em escala_dia e a migracao repete sem erro', function (): void {
        diaSemanaGarantirColunasEscala();
        diaSemanaGarantirColunasEscala();   /* idempotente: roda a cada abertura da tela */

        runnerAssertTrue(
            diaSemanaColunasEscalaExistem(true),
            'As colunas de DSR nao foram criadas em escala_dia.'
        );

        foreach (['esca_tx_ehDsr', 'esca_nb_percTrabalhado', 'esca_tx_jornadaPrevista'] as $coluna) {
            $r = runnerFetchOne("SHOW COLUMNS FROM escala_dia LIKE '{$coluna}'");
            runnerAssertTrue(!empty($r), 'A coluna ' . $coluna . ' nao existe em escala_dia.');
        }

        /* O ALTER nao pode usar "ADD COLUMN IF NOT EXISTS": e sintaxe de
           MariaDB, e homologacao e producao sao MySQL, onde a pagina
           responderia 500. */
        global $appDir;
        $fonte = runnerReadFile($appDir . '/funcoes_dia_semana.php');
        runnerAssertSame(
            0,
            preg_match_all('/ALTER\s+TABLE[^;"]*ADD\s+COLUMN\s+IF\s+NOT\s+EXISTS/i', $fonte),
            'ADD COLUMN IF NOT EXISTS so existe no MariaDB; no MySQL do servidor e erro de sintaxe.'
        );
        runnerAssertContains('SHOW COLUMNS FROM escala_dia', $fonte, 'A migracao deixou de conferir a coluna antes do ALTER.');
    }, $summary);

    runnerRunCase('integration', 'escala: dia do ciclo bate com a formula que estava no calculo', function (): void {
        /* A formula saiu de dentro do funcoes_ponto.php, onde estava escrita
           duas vezes. Este caso prende o resultado ao da versao antiga. */
        $formulaAntiga = function (string $dataInicio, int $periodicidade, string $data) {
            $dif = (new DateTime($dataInicio))->diff(new DateTime($data));
            $dif = $dif->days * ($dif->invert ? -1 : 1);
            return round($periodicidade * (($dif) / ($periodicidade) - floor($dif / $periodicidade)) + 1);
        };

        foreach ([7, 5, 12, 1] as $periodicidade) {
            foreach (['2026-10-01', '2026-10-02', '2026-10-15', '2026-11-30', '2026-09-28'] as $data) {
                $motorista = [
                    'esca_tx_dataInicio'    => '2026-10-01',
                    'esca_nb_periodicidade' => $periodicidade,
                ];

                runnerAssertSame(
                    intval($formulaAntiga('2026-10-01', $periodicidade, $data)),
                    diaSemanaDiaDoCiclo($motorista, $data),
                    'O dia do ciclo mudou para periodicidade ' . $periodicidade . ' em ' . $data . '.'
                );
            }
        }

        /* Sem escala carregada nao da para adivinhar o dia: null, nao 1. */
        runnerAssertTrue(
            diaSemanaDiaDoCiclo(['esca_nb_periodicidade' => 0, 'esca_tx_dataInicio' => ''], '2026-10-05') === null,
            'Sem escala o dia do ciclo deveria ser null.'
        );
        runnerAssertTrue(
            diaSemanaDiaDoCiclo([], '2026-10-05') === null,
            'Sem as chaves da escala o dia do ciclo deveria ser null.'
        );
    }, $summary);

    runnerRunCase('integration', 'escala: a formula do dia do ciclo existe num lugar so', function (): void {
        global $appDir;

        /* A conferencia era por numero de chamadas dentro do funcoes_ponto.php,
           fixado em 2. O commit a3b82d9 unificou os dois pontos num so e o teste
           passou a falhar justamente porque a duplicacao que ele vigiava acabou.
           O que importa nao e quantas chamadas existem, e que ninguem volte a
           escrever a formula a mao: toda resolucao do dia do ciclo tem de passar
           pelo diaSemanaDiaDoCiclo(). */
        $arquivos = ['/funcoes_ponto.php', '/funcoes_dia_semana.php'];
        $chamadas = 0;
        foreach ($arquivos as $arquivo) {
            $fonte = runnerReadFile($appDir . $arquivo);
            runnerAssertSame(
                0,
                preg_match_all('/floor\(\$\w+\s*\/\s*\$\w+\["esca_nb_periodicidade"\]\)/', $fonte),
                "A formula do dia do ciclo voltou a ser escrita a mao dentro do {$arquivo}."
            );
            $chamadas += substr_count($fonte, 'diaSemanaDiaDoCiclo(');
        }

        runnerAssertTrue(
            $chamadas > 0,
            'Ninguem mais chama o diaSemanaDiaDoCiclo(): o dia da escala saiu da funcao compartilhada.'
        );

        /* E a funcao continua existindo num lugar so. */
        runnerAssertSame(
            1,
            substr_count(runnerReadFile($appDir . '/funcoes_dia_semana.php'), 'function diaSemanaDiaDoCiclo'),
            'A funcao do dia do ciclo foi duplicada.'
        );
    }, $summary);

    runnerRunCase('integration', 'escala: o DSR sai do quadrado do dia', function (): void {
        /* 01/10/2026 e uma quinta. Com periodicidade 7, o dia 3 do ciclo cai
           no sabado, 03/10. */
        $motoristaEscala = function (array $diasEscala) {
            return [
                'para_tx_tipo'          => 'escala',
                'para_tx_percHEEx'      => '100',
                'esca_tx_dataInicio'    => '2026-10-01',
                'esca_nb_periodicidade' => 7,
                'diasEscala'            => $diasEscala,
            ];
        };

        $dias = [];
        for ($n = 1; $n <= 7; $n++) {
            $dias[] = [
                'esca_nb_numeroDia'      => $n,
                'esca_tx_ehDsr'          => ($n === 3 ? 'sim' : 'nao'),
                'esca_nb_percTrabalhado' => ($n === 3 ? 50 : null),
            ];
        }

        $cfg = parametroDiaSemana($motoristaEscala($dias), '2026-10-03');
        runnerAssertTrue($cfg['ehDsr'], 'O dia 3 do ciclo deveria estar marcado como DSR.');
        runnerAssertSame(50, intval($cfg['perc']), 'O percentual do quadrado nao chegou ao calculo.');

        $cfg = parametroDiaSemana($motoristaEscala($dias), '2026-10-02');
        runnerAssertTrue(empty($cfg['ehDsr']), 'O dia 2 do ciclo nao deveria ser DSR.');
        runnerAssertTrue($cfg['perc'] === null, 'Dia sem escolha deveria ficar sem percentual.');

        /* O percentual escolhido decide a faixa. */
        runnerAssertTrue(
            diaSemanaFaixaComum($motoristaEscala($dias), 50),
            'Com 50% o dia da escala deveria cair na faixa comum.'
        );
        runnerAssertTrue(
            !diaSemanaFaixaComum($motoristaEscala($dias), 100),
            'Com 100% o dia da escala deveria continuar na extraordinaria.'
        );
    }, $summary);

    runnerRunCase('integration', 'escala: funciona com periodicidade que nao e 7', function (): void {
        /* Era este o motivo de a marca morar na linha da escala: com
           periodicidade 5 o quadrado nao corresponde a nenhum dia da semana,
           e a tela nem mostra o "(Seg)". */
        $motorista = [
            'para_tx_tipo'          => 'escala',
            'para_tx_percHEEx'      => '100',
            'esca_tx_dataInicio'    => '2026-10-01',
            'esca_nb_periodicidade' => 5,
            'diasEscala'            => [
                ['esca_nb_numeroDia' => 1, 'esca_tx_ehDsr' => 'nao', 'esca_nb_percTrabalhado' => null],
                ['esca_nb_numeroDia' => 2, 'esca_tx_ehDsr' => 'nao', 'esca_nb_percTrabalhado' => null],
                ['esca_nb_numeroDia' => 3, 'esca_tx_ehDsr' => 'nao', 'esca_nb_percTrabalhado' => null],
                ['esca_nb_numeroDia' => 4, 'esca_tx_ehDsr' => 'sim', 'esca_nb_percTrabalhado' => 50],
                ['esca_nb_numeroDia' => 5, 'esca_tx_ehDsr' => 'sim', 'esca_nb_percTrabalhado' => 50],
            ],
        ];

        /* O ciclo de 5 dias comeca em 01/10: o dia 4 cai em 04/10 e repete em
           09/10, que sao dias da semana diferentes (domingo e sexta). */
        foreach (['2026-10-04', '2026-10-09'] as $data) {
            $cfg = parametroDiaSemana($motorista, $data);
            runnerAssertTrue($cfg['ehDsr'], 'O dia 4 do ciclo deveria ser DSR em ' . $data . '.');
            runnerAssertSame(50, intval($cfg['perc']), 'O percentual do dia 4 nao veio em ' . $data . '.');
        }

        runnerAssertSame(
            4,
            diaSemanaDiaDoCiclo($motorista, '2026-10-04'),
            'O dia do ciclo de 04/10 deveria ser 4.'
        );
    }, $summary);

    runnerRunCase('integration', 'escala: base sem a migracao cai na regra antiga, nao em erro', function (): void {
        /* A linha vem sem as colunas quando o cliente ainda nao abriu a tela.
           Tem de valer a regra de antes, nao um aviso de chave ausente. */
        $motorista = [
            'para_tx_tipo'          => 'escala',
            'esca_tx_dataInicio'    => '2026-10-01',
            'esca_nb_periodicidade' => 7,
            'diasEscala'            => [
                ['esca_nb_numeroDia' => 1, 'esca_tx_horaInicio' => '07:00'],
                ['esca_nb_numeroDia' => 2, 'esca_tx_horaInicio' => '07:00'],
            ],
        ];

        $cfg = parametroDiaSemana($motorista, '2026-10-02');
        runnerAssertTrue(empty($cfg['ehDsr']), 'Sem as colunas o dia nao pode aparecer como DSR.');
        runnerAssertTrue($cfg['perc'] === null, 'Sem as colunas o percentual deveria ser null.');

        /* Dia do ciclo que nao esta na escala tambem nao derruba. */
        $cfg = parametroDiaSemana($motorista, '2026-10-05');
        runnerAssertTrue(empty($cfg['ehDsr']), 'Dia fora das linhas da escala nao pode ser DSR.');
    }, $summary);

    runnerRunCase('integration', 'escala: horas por dia nao tem DSR', function (): void {
        /* O regime de horas por dia e so "Dias Uteis" e "Sabado": nao tem
           quadrado de dia onde marcar, e o setor nao quer DSR nele. Houve uma
           versao com uma tabela por dia da semana para atende-lo; ela saiu. */
        $motorista = [
            'para_tx_tipo'           => 'horas_por_dia',
            'enti_tx_jornadaSemanal' => '07:20',
            'enti_tx_jornadaSabado'  => '07:20',
            'para_tx_percHEEx'       => '100',
        ];

        foreach (['2026-10-11', '2026-10-12', '2026-10-17'] as $data) {
            $cfg = parametroDiaSemana($motorista, $data);
            runnerAssertTrue(empty($cfg['ehDsr']), 'O horas_por_dia nao pode ter DSR em ' . $data . '.');
            runnerAssertTrue($cfg['perc'] === null, 'O horas_por_dia nao pode ter percentual por dia em ' . $data . '.');
        }

        /* As funcoes daquele caminho nao podem voltar sem a tela que as usava. */
        foreach (['blocoDiasSemanaParametro', 'salvarDiasSemanaParametro',
                  'carregarDiasSemanaParametro', 'diasDaSemanaParametro'] as $funcao) {
            runnerAssertTrue(
                !function_exists($funcao),
                'A funcao ' . $funcao . ' voltou: o caminho por dia da semana saiu a pedido do setor.'
            );
        }
    }, $summary);

    runnerRunCase('integration', 'escala: o quadrado do dia tem a caixa de DSR e o percentual', function (): void {
        $html = camposDsrEscalaDia([
            'para_tx_percHESemanal' => '50',
            'para_tx_percHEEx'      => '100',
        ]);

        /* Os quadrados sao montados em JavaScript, porque a quantidade muda
           com a periodicidade: o PHP manda o molde com __N__ e o JS troca
           pelo numero do dia. */
        runnerAssertContains('__N__', $html, 'O molde do quadrado perdeu o lugar do numero do dia.');
        runnerAssertContains("name='dsrDia___N__'", $html, 'A caixa de DSR do quadrado nao esta numerada.');
        runnerAssertContains("name='percDia___N__'", $html, 'O percentual do quadrado nao esta numerado.');
        runnerAssertContains("type='checkbox'", $html, 'O DSR do quadrado deveria ser caixa de selecao.');
        runnerAssertSame(0, substr_count($html, "type='radio'"), 'O DSR nao pode ser radio: cada quadrado e independente.');

        /* Alvo de clique: a caixa tem label proprio. */
        runnerAssertContains("for='dsrDia___N__'", $html, 'A caixa do quadrado nao tem label ligado a ela.');

        /* As duas colunas sao col-sm-1, como as de hora: a regra
           ".linhaDiaEscala > .col-sm-1 { padding: 0 }" do cadastro nao alcanca
           um col-sm-2, e era isso que desalinhava o quadrado. */
        runnerAssertSame(2, substr_count($html, "class='col-sm-1 margin-bottom-5 campo-fit-content'"), 'As colunas do DSR deveriam ser col-sm-1, sem outras classes.');
        runnerAssertSame(0, substr_count($html, 'col-sm-2'), 'col-sm-2 fica fora da regra de padding do cadastro e desalinha o quadrado.');

        /* A caixa na mesma altura do .input-sm dos campos de hora ao lado. */
        runnerAssertContains('height:30px; line-height:30px', $html, 'A caixa perdeu a linha de 30px que a alinha com os campos de hora.');

        /* As duas faixas que o sistema paga, lidas do parametro. */
        runnerAssertContains("value='50'", $html, 'A opcao de 50% nao aparece no quadrado.');
        runnerAssertContains("value='100'", $html, 'A opcao de 100% nao aparece no quadrado.');
        runnerAssertContains("value=''", $html, 'Faltou a opcao de manter a regra padrao.');

        /* Trocado pelo numero da linha, o molde nao deixa __N__ para tras. */
        $linha3 = str_replace('__N__', '3', $html);
        runnerAssertSame(0, substr_count($linha3, '__N__'), 'Sobrou __N__ depois da troca pelo numero do dia.');
        runnerAssertContains("name='dsrDia_3'", $linha3, 'A troca nao produziu o nome do campo do dia 3.');
        runnerAssertContains("name='percDia_3'", $linha3, 'A troca nao produziu o percentual do dia 3.');
    }, $summary);

    runnerRunCase('integration', 'escala: molde do quadrado sem dados nao derruba a pagina', function (): void {
        /* Num cadastro novo, e num GET sem POST, o $a_mod da tela ainda nao
           existe. Com o parametro tipado so como "array" isso virava TypeError
           e o cadastro de parametro renderizava so o titulo. */
        foreach (['null' => null, 'vazio' => []] as $rotulo => $arg) {
            $html = camposDsrEscalaDia($arg);
            runnerAssertContains("name='dsrDia___N__'", $html, 'camposDsrEscalaDia(' . $rotulo . ') nao rendeu a caixa.');
            runnerAssertContains("name='percDia___N__'", $html, 'camposDsrEscalaDia(' . $rotulo . ') nao rendeu o percentual.');
        }

        $html = camposDsrEscalaDia();
        runnerAssertContains('__N__', $html, 'Chamada sem argumento falhou.');
    }, $summary);

    runnerRunCase('integration', 'escala: o cadastro monta, grava e devolve o DSR do quadrado', function (): void {
        global $appDir;
        $fonte = runnerReadFile($appDir . '/cadastro_parametro.php');

        /* Montagem: o molde entra no quadrado com o numero do dia. */
        runnerAssertContains('camposDsrEscalaDia(', $fonte, 'O cadastro deixou de montar os campos de DSR no quadrado.');
        runnerAssertContains('camposDsrEscala.replace(/__N__/g, i)', $fonte, 'O JS deixou de numerar os campos do quadrado.');

        /* Gravacao: as duas colunas, nos tres lugares que escrevem escala_dia.
           Conta a forma de gravacao ("coluna" => valor); o mesmo nome aparece
           tambem nas leituras, com $diaEscala na frente. */
        runnerAssertSame(
            3,
            preg_match_all('/(?<![\w\]])"esca_tx_ehDsr"\s*=>/', $fonte),
            'Os tres caminhos que gravam escala_dia precisam gravar o DSR: inserir dia novo, atualizar e criar escala.'
        );
        runnerAssertSame(
            3,
            preg_match_all('/(?<![\w\]])"esca_nb_percTrabalhado"\s*=>/', $fonte),
            'Os tres caminhos que gravam escala_dia precisam gravar o percentual.'
        );
        runnerAssertSame(
            3,
            preg_match_all('/(?<![\w\]])"esca_tx_jornadaPrevista"\s*=>/', $fonte),
            'Os tres caminhos que gravam escala_dia precisam gravar a jornada prevista do dia.'
        );
        runnerAssertContains('dsrDia_', $fonte, 'O cadastro deixou de ler a caixa de DSR do POST.');
        runnerAssertContains('percDia_', $fonte, 'O cadastro deixou de ler o percentual do POST.');
        runnerAssertContains('jornadaDia_', $fonte, 'O cadastro deixou de ler a jornada prevista do dia do POST.');
        runnerAssertContains('diaSemanaGarantirColunasEscala(', $fonte, 'O cadastro deixou de garantir as colunas.');

        /* Devolucao: reabrir e duplicar tem de trazer a marca de volta. */
        runnerAssertSame(
            2,
            substr_count($fonte, '$diaEscala["esca_tx_ehDsr"]'),
            'Reabrir e duplicar o parametro precisam devolver a marca de DSR para a tela.'
        );
        runnerAssertSame(
            2,
            substr_count($fonte, '$diaEscala["esca_tx_jornadaPrevista"]'),
            'Reabrir e duplicar o parametro precisam devolver a jornada prevista do dia.'
        );
        runnerAssertContains('camposHora[3]', $fonte, 'A linha do dia deixou de incluir o campo de jornada prevista.');

        /* A tabela por dia da semana saiu de vez. Nao pode voltar junto com o
           salvar, senao a tela grava configuracao que ninguem le. */
        foreach (['blocoDiasSemanaParametro', 'salvarDiasSemanaParametro', 'parametro_dia_semana',
                  'div_dias_semana_parametro', 'percDiaSemana'] as $resto) {
            runnerAssertSame(
                0,
                substr_count($fonte, $resto),
                'O cadastro voltou a usar o caminho por dia da semana (' . $resto . '), que saiu.'
            );
        }
    }, $summary);

    runnerRunCase('integration', 'escala: require vem antes do include do conecta', function (): void {
        global $appDir;

        /* O contex20/funcoes.php, que o conecta inclui, executa a acao do
           $_POST["acao"] ali dentro. Funcao carregada depois do conecta nao
           existe na hora em que a acao roda: a tela do parametro ficava so com
           o titulo, e o espelho quebraria ao chamar parametroDiaSemana dentro
           do diaDetalhePonto. */
        $casos = [
            'cadastro_parametro.php' => 'include "conecta.php"',
            'funcoes_ponto.php'      => 'include_once __DIR__."/conecta.php"',
        ];

        foreach ($casos as $arquivo => $marcaConecta) {
            $fonte = runnerReadFile($appDir . '/' . $arquivo);

            $posRequire = strpos($fonte, 'funcoes_dia_semana.php');
            $posConecta = strpos($fonte, $marcaConecta);

            runnerAssertTrue($posRequire !== false, $arquivo . ' deixou de incluir o funcoes_dia_semana.php.');
            runnerAssertTrue($posConecta !== false, $arquivo . ' mudou a forma de incluir o conecta.php.');
            runnerAssertTrue(
                $posRequire < $posConecta,
                'Em ' . $arquivo . ' o require do funcoes_dia_semana.php precisa vir ANTES do include do '
                . 'conecta.php: o dispatcher do POST roda dentro desse include.'
            );
        }
    }, $summary);

    runnerRunCase('integration', 'escala: a tela e o calculo usam a mesma regra', function (): void {
        global $appDir;

        /* Os dois lados tem de incluir o compartilhado, senao a regra volta a
           existir em duas versoes que divergem com o tempo. */
        $cadastro = runnerReadFile($appDir . '/cadastro_parametro.php');
        runnerAssertContains('funcoes_dia_semana.php', $cadastro, 'O cadastro deixou de usar a regra compartilhada.');

        $ponto = runnerReadFile($appDir . '/funcoes_ponto.php');
        runnerAssertContains('funcoes_dia_semana.php', $ponto, 'O calculo deixou de usar a regra compartilhada.');
        runnerAssertContains('diaSemanaFaixaComum(', $ponto, 'O calculo deixou de consultar a faixa do dia.');

        $espelho = runnerReadFile($appDir . '/espelho_ponto.php');
        runnerAssertContains('parametroDiaSemana(', $espelho, 'O espelho deixou de marcar o DSR.');
    }, $summary);

    runnerRunCase('integration', 'escala: jornada prevista propria dispensa horario fixo', function (): void {
        runnerAssertSame(
            '08:00',
            escalaDiaJornadaPrevista(['esca_tx_jornadaPrevista' => '08:00', 'esca_tx_horaInicio' => '', 'esca_tx_horaFim' => '', 'esca_tx_intervaloInterno' => '']),
            'Jornada prevista preenchida deveria valer sem inicio/fim.'
        );
        runnerAssertSame(
            '08:24',
            escalaDiaJornadaPrevista(['esca_tx_jornadaPrevista' => '8:24']),
            'A jornada prevista deveria ser normalizada para HH:MM.'
        );
        runnerAssertSame(
            '08:00',
            escalaDiaJornadaPrevista(['esca_tx_horaInicio' => '08:00', 'esca_tx_horaFim' => '17:00', 'esca_tx_intervaloInterno' => '01:00', 'esca_tx_jornadaPrevista' => '']),
            'Sem jornada propria o calculo deveria continuar sendo fim - inicio - intervalo.'
        );
        runnerAssertSame(
            '08:00',
            escalaDiaJornadaPrevista(['esca_tx_horaInicio' => '22:00', 'esca_tx_horaFim' => '06:00', 'esca_tx_intervaloInterno' => '00:00']),
            'A virada de meia-noite deveria continuar somando 24h.'
        );
        runnerAssertSame(
            '06:00',
            escalaDiaJornadaPrevista(['esca_tx_horaInicio' => '08:00', 'esca_tx_horaFim' => '12:00', 'esca_tx_intervaloInterno' => '00:00', 'esca_tx_jornadaPrevista' => '06:00']),
            'Quando os dois estao preenchidos, a jornada prevista propria prevalece.'
        );
        runnerAssertSame('00:00', escalaDiaJornadaPrevista([]), 'Dia vazio deveria dar jornada 00:00.');
        runnerAssertSame(
            '08:00',
            escalaDiaJornadaPrevista(['', '', '', 'nao', null, '08:00']),
            'O formato posicional da tela tambem precisa aceitar a jornada prevista no indice 5.'
        );
    }, $summary);

    runnerRunCase('integration', 'escala: resumo e avisos da jornada nao bloqueiam e seguem a EC 141', function (): void {
        $dias5x2 = [];
        for ($n = 1; $n <= 7; $n++) {
            $dias5x2[] = [
                'esca_nb_numeroDia'       => $n,
                'esca_tx_jornadaPrevista' => $n <= 5 ? '08:00' : '',
                'esca_tx_horaInicio'      => '',
                'esca_tx_horaFim'         => '',
                'esca_tx_intervaloInterno' => '',
                'esca_tx_ehDsr'           => $n <= 5 ? 'nao' : 'sim',
                'esca_nb_percTrabalhado'  => $n <= 5 ? null : 100,
            ];
        }
        $resumo = parametroResumoJornada(['para_tx_tipo' => 'escala'], $dias5x2, 7);
        runnerAssertSame('40:00', $resumo['carga_semanal'], 'O 5x2 de 8h/dia deveria somar 40h por semana.');
        runnerAssertSame(5, $resumo['dias_trabalho'], 'O 5x2 deveria ter 5 dias de trabalho.');
        runnerAssertSame(2, $resumo['dsr'], 'O 5x2 deveria ter 2 DSR.');
        runnerAssertSame([], $resumo['avisos'], 'O 5x2 40h com 2 DSR nao deveria gerar aviso.');

        $dias8h24 = [];
        for ($n = 1; $n <= 7; $n++) {
            $dias8h24[] = [
                'esca_nb_numeroDia'       => $n,
                'esca_tx_jornadaPrevista' => $n <= 5 ? '08:24' : '',
                'esca_tx_ehDsr'           => $n <= 5 ? 'nao' : 'sim',
            ];
        }
        $resumo8h24 = parametroResumoJornada(['para_tx_tipo' => 'escala'], $dias8h24, 7);
        runnerAssertSame('42:00', $resumo8h24['carga_semanal'], 'O 5x2 de 8h24 deveria somar 42h por semana.');
        runnerAssertTrue(
            strpos(implode(' | ', $resumo8h24['avisos']), '08:24') !== false,
            'O 5x2 em 8h24 deveria avisar da exigencia de CCT/acordo.'
        );

        $diasUmaFolga = [];
        for ($n = 1; $n <= 7; $n++) {
            $diasUmaFolga[] = [
                'esca_nb_numeroDia'       => $n,
                'esca_tx_jornadaPrevista' => $n <= 6 ? '07:20' : '',
                'esca_tx_ehDsr'           => $n <= 6 ? 'nao' : 'sim',
            ];
        }
        $resumo44 = parametroResumoJornada(['para_tx_tipo' => 'escala'], $diasUmaFolga, 7);
        runnerAssertSame('44:00', $resumo44['carga_semanal'], 'O 6x1 de 07:20 deveria dar 44h.');
        $textoAvisos44 = implode(' | ', $resumo44['avisos']);
        runnerAssertTrue(strpos($textoAvisos44, '44:00') !== false, 'O aviso deveria citar a carga de 44:00.');
        runnerAssertTrue(strpos($textoAvisos44, '42:00') !== false, 'O aviso deveria citar o limite de 42h.');
        runnerAssertTrue(strpos($textoAvisos44, 'exige 2 dias de repouso') !== false, 'O aviso deveria citar os 2 DSR.');

        $diasDsrComJornada = $dias5x2;
        $diasDsrComJornada[5]['esca_tx_jornadaPrevista'] = '08:00';
        $resumoDsr = parametroResumoJornada(['para_tx_tipo' => 'escala'], $diasDsrComJornada, 7);
        runnerAssertTrue(
            strpos(implode(' | ', $resumoDsr['avisos']), 'marcado como DSR mas tem jornada') !== false,
            'Dia DSR com jornada prevista deveria gerar aviso.'
        );

        $diasRotativo = [];
        for ($n = 1; $n <= 14; $n++) {
            $trabalha = ($n <= 5 || ($n >= 8 && $n <= 12));
            $diasRotativo[] = [
                'esca_nb_numeroDia'       => $n,
                'esca_tx_jornadaPrevista' => $trabalha ? '08:00' : '',
                'esca_tx_ehDsr'           => $trabalha ? 'nao' : 'sim',
            ];
        }
        $resumoRotativo = parametroResumoJornada(['para_tx_tipo' => 'escala'], $diasRotativo, 14);
        runnerAssertSame('40:00', $resumoRotativo['carga_semanal'], 'O ciclo de 14 dias deveria ter media de 40h.');
        runnerAssertSame([], $resumoRotativo['avisos'], 'O ciclo de 14 dias com 4 DSR nao deveria gerar aviso.');
        $htmlResumo = parametroResumoEscalaHtml(['para_tx_tipo' => 'escala'], $dias5x2, 7);
        runnerAssertContains('Dias do ciclo:', $htmlResumo, 'O resumo da tela deveria listar os dias do ciclo.');
        runnerAssertContains('Dia 6: DSR', $htmlResumo, 'O resumo deveria marcar o dia 6 como DSR.');

        $resumoHorasDia = parametroResumoJornada([
            'para_tx_tipo'            => 'horas_por_dia',
            'para_tx_jornadaSemanal'  => '07:20',
            'para_tx_jornadaSabado'   => '07:20',
        ]);
        runnerAssertSame('44:00', $resumoHorasDia['carga_semanal'], 'Horas/Dia 07:20 x 6 deveria dar 44h.');
        runnerAssertTrue(
            strpos($resumoHorasDia['observacao'] ?? '', 'Horas/Dia não define dias de DSR') !== false,
            'O resumo de Horas/Dia deveria avisar que o regime nao define DSR.'
        );

        runnerAssertSame(44 * 60, diaSemanaLimiteJornadaSemanalMinutos('2026-12-15'), 'Ate 15/12/2026 o limite ainda e 44h.');
        runnerAssertSame(42 * 60, diaSemanaLimiteJornadaSemanalMinutos('2026-12-16'), 'De 16/12/2026 a 15/12/2027 o limite e 42h.');
        runnerAssertSame(40 * 60, diaSemanaLimiteJornadaSemanalMinutos('2027-12-16'), 'A partir de 16/12/2027 o limite e 40h.');
    }, $summary);

    runnerRunCase('integration', 'escala: exibicao da grade cobre horario fixo, jornada prevista, DSR e ausente', function (): void {
        $motorista = [
            'para_tx_tipo'           => 'escala',
            'para_tx_percHEEx'       => '100',
            'esca_tx_dataInicio'     => '2026-10-01',
            'esca_nb_periodicidade'  => 7,
            'diasEscala'             => [
                ['esca_nb_numeroDia' => 1, 'esca_tx_ehDsr' => 'nao', 'esca_nb_percTrabalhado' => null, 'esca_tx_jornadaPrevista' => null],
                ['esca_nb_numeroDia' => 2, 'esca_tx_ehDsr' => 'nao', 'esca_nb_percTrabalhado' => null, 'esca_tx_jornadaPrevista' => '08:00'],
                ['esca_nb_numeroDia' => 3, 'esca_tx_ehDsr' => 'sim', 'esca_nb_percTrabalhado' => 50, 'esca_tx_jornadaPrevista' => null],
            ],
        ];

        $fixo = diaSemanaExibicaoEscalaDia($motorista, '2026-10-01', [
            'inicioEscala' => '08:00', 'fimEscala' => '17:00', 'jornadaPrevista' => '08:00',
        ]);
        runnerAssertSame('08:00 - 17:00', $fixo['valor'], 'Horario fixo deveria continuar aparecendo como inicio - fim.');
        runnerAssertSame(480, $fixo['jornada_min'], 'A jornada prevista do dia fixo deveria ser 08:00.');

        $meiaNoite = diaSemanaExibicaoEscalaDia($motorista, '2026-10-01', [
            'inicioEscala' => '00:00', 'fimEscala' => '08:20', 'jornadaPrevista' => '08:20',
        ]);
        runnerAssertSame('00:00 - 08:20', $meiaNoite['valor'], 'Inicio a meia-noite com fim preenchido deveria mostrar 00:00 - fim.');

        $variavel = diaSemanaExibicaoEscalaDia($motorista, '2026-10-02', [
            'inicioEscala' => '00:00', 'fimEscala' => '00:00', 'jornadaPrevista' => '08:00',
        ]);
        runnerAssertSame('08:00', $variavel['valor'], 'Dia sem horario fixo deveria mostrar a jornada prevista.');
        runnerAssertSame(480, $variavel['jornada_min'], 'A jornada prevista da variavel deveria ser 08:00.');
        runnerAssertContains('sem horário fixo', $variavel['tooltip'], 'A tooltip deveria indicar jornada sem horario fixo.');

        $dsr = diaSemanaExibicaoEscalaDia($motorista, '2026-10-03', [
            'inicioEscala' => '00:00', 'fimEscala' => '00:00', 'jornadaPrevista' => '00:00',
        ]);
        runnerAssertSame('DSR', $dsr['valor'], 'Dia de DSR deveria aparecer como DSR.');
        runnerAssertTrue($dsr['eh_dsr'], 'O DSR deveria ser sinalizado.');
        runnerAssertContains('50%', $dsr['tooltip'], 'A tooltip do DSR deveria citar o percentual configurado.');
        runnerAssertSame(0, $dsr['jornada_min'], 'Dia de DSR sem jornada prevista deveria ter 0 min.');

        $ausente = diaSemanaExibicaoEscalaDia($motorista, '2026-10-04', [
            'inicioEscala' => '00:00', 'fimEscala' => '00:00', 'jornadaPrevista' => '00:00',
        ]);
        runnerAssertSame('----', $ausente['valor'], 'Dia sem dados deveria continuar como ----.');

        $horasDia = diaSemanaExibicaoEscalaDia(['para_tx_tipo' => 'horas_por_dia'], '2026-10-01', [
            'inicioEscala' => '00:00', 'fimEscala' => '00:00', 'jornadaPrevista' => '07:20',
        ]);
        runnerAssertSame('07:20', $horasDia['valor'], 'Horas/Dia deveria exibir a jornada prevista do dia.');
        runnerAssertSame(
            420,
            diaSemanaJornadaPrevistaDiaMinutos(['jornadaPrevista' => "<a><i title='Jornada Original: 08:00'></i></a>&nbsp; 07:00"]),
            'A extracao da jornada prevista deveria ignorar os icones HTML e pegar o valor ajustado.'
        );
    }, $summary);

    runnerRunCase('integration', 'escala: facultativo cobre DSR em dia de semana, feriado e paga excedente sempre 100%', function (): void {
        $dias = [];
        for ($n = 1; $n <= 7; $n++) {
            $dias[] = [
                'esca_nb_numeroDia'       => $n,
                'esca_tx_horaInicio'      => null,
                'esca_tx_horaFim'         => null,
                'esca_tx_intervaloInterno' => null,
                'esca_tx_ehDsr'           => ($n === 2 ? 'sim' : 'nao'),
                'esca_nb_percTrabalhado'  => ($n === 2 ? 50 : null),
                'esca_tx_jornadaPrevista' => ($n === 2 ? null : '08:00'),
            ];
        }
        $motorista = [
            'enti_nb_id'                         => 0,
            'enti_tx_matricula'                  => 'TESTE_FACULTATIVO_SEM_CADASTRO',
            'enti_tx_ocupacao'                   => 'Funcionário',
            'enti_nb_parametro'                  => 0,
            'para_tx_tipo'                       => 'escala',
            'para_tx_jornadaDomingoFacultativo'  => '07:20',
            'para_tx_percHESemanal'              => '50',
            'para_tx_percHEEx'                   => '100',
            'para_tx_maxHESemanalDiario'         => '02:00',
            'para_tx_tolerancia'                 => '0',
            'para_tx_adi5322'                    => 'nao',
            'para_tx_pagarAdicNoturno'           => 'sim',
            'para_tx_abonarFeriadoEscala'        => 'nao',
            'para_tx_ignorarCampos'              => '',
            'esca_tx_dataInicio'                 => '2026-06-01',
            'esca_nb_periodicidade'              => 7,
            'diasEscala'                         => $dias,
        ];
        $pontos9h = [
            ['pont_tx_tipo' => '1', 'pont_tx_data' => '2026-06-02 08:00:00'],
            ['pont_tx_tipo' => '2', 'pont_tx_data' => '2026-06-02 17:00:00'],
        ];
        $pontos5h = [
            ['pont_tx_tipo' => '1', 'pont_tx_data' => '2026-06-02 08:00:00'],
            ['pont_tx_tipo' => '2', 'pont_tx_data' => '2026-06-02 13:00:00'],
        ];

        /* Dia 2 do ciclo = terça-feira 02/06/2026, marcado DSR com % se trab. 50%. */
        $r9 = diaDetalhePonto($motorista, '2026-06-02', $pontos9h);
        runnerAssertContains('07:20', strip_tags(strval($r9['jornadaPrevista'])), 'A prevista do DSR facultativo deveria ser 07:20.');
        runnerAssertSame('01:40', strip_tags(strval($r9['he100'])), 'Acima do facultativo o excedente deveria ir a 100% (01:40).');
        runnerAssertSame('00:00', strip_tags(strval($r9['he50'])), 'Com facultativo o excedente nao pode ir para a faixa de 50%.');
        runnerAssertSame('01:40', strip_tags(strval($r9['diffSaldo'])), 'O saldo do dia deveria ser o excedente acima do facultativo.');

        $r5 = diaDetalhePonto($motorista, '2026-06-02', $pontos5h);
        runnerAssertSame('00:00', strip_tags(strval($r5['he100'])), 'Trabalhar menos que o facultativo nao gera extraordinaria.');
        runnerAssertSame('00:00', strip_tags(strval($r5['he50'])), 'Trabalhar menos que o facultativo nao gera faixa comum.');
        runnerAssertSame('00:00', strip_tags(strval($r5['diffSaldo'])), 'Trabalhar menos que o facultativo nao pode gerar saldo negativo.');

        $r0 = diaDetalhePonto($motorista, '2026-06-02', []);
        runnerAssertSame('00:00', strip_tags(strval($r0['diffSaldo'])), 'DSR facultativo sem batida nao pode gerar falta.');
        runnerAssertContains('Facultativo', strval($r0['jornadaPrevista']), 'Sem batida o espelho deveria indicar dia facultativo.');

        /* Sem o facultativo o % se trab. 50% do DSR volta a mandar. */
        $semFacultativo = $motorista;
        $semFacultativo['para_tx_jornadaDomingoFacultativo'] = '';
        $rSem = diaDetalhePonto($semFacultativo, '2026-06-02', $pontos9h);
        runnerAssertSame('00:00', strip_tags(strval($rSem['he100'])), 'Sem facultativo o DSR a 50% nao deveria pagar 100%.');
        runnerAssertSame('09:00', strip_tags(strval($rSem['he50'])), 'Sem facultativo o DSR a 50% deveria pagar as horas na faixa comum.');

        /* Domingo 07/06/2026 e dia 7 do ciclo, escalado normalmente (nao DSR): o facultativo nao se aplica. */
        $pontosDomingo = [
            ['pont_tx_tipo' => '1', 'pont_tx_data' => '2026-06-07 08:00:00'],
            ['pont_tx_tipo' => '2', 'pont_tx_data' => '2026-06-07 17:00:00'],
        ];
        $rDomingo = diaDetalhePonto($motorista, '2026-06-07', $pontosDomingo);
        runnerAssertSame('00:00', strip_tags(strval($rDomingo['he100'])), 'Domingo escalado como dia normal nao deveria usar o facultativo.');
        runnerAssertSame('01:00', strip_tags(strval($rDomingo['he50'])), 'Domingo escalado normal deveria seguir a faixa comum no excedente.');

        /* Feriado em dia escalado: com abonarFeriadoEscala=sim o facultativo vale. */
        $feriado = runnerFetchOne("SELECT feri_tx_data FROM feriado WHERE feri_tx_status = 'ativo' AND feri_tx_data >= '2026-01-01' ORDER BY feri_tx_data ASC LIMIT 1");
        if (!empty($feriado['feri_tx_data'])) {
            $dataFeriado = substr(strval($feriado['feri_tx_data']), 0, 10);
            $motoristaFeriado = $motorista;
            $motoristaFeriado['esca_tx_dataInicio'] = $dataFeriado;
            $motoristaFeriado['abonarFeriadoEscala'] = 'sim';
            $motoristaFeriado['para_tx_abonarFeriadoEscala'] = 'sim';
            $motoristaFeriado['diasEscala'] = [[
                'esca_nb_numeroDia' => 1,
                'esca_tx_horaInicio' => null, 'esca_tx_horaFim' => null, 'esca_tx_intervaloInterno' => null,
                'esca_tx_ehDsr' => 'nao', 'esca_nb_percTrabalhado' => null, 'esca_tx_jornadaPrevista' => '08:00',
            ]];
            $pf = [
                ['pont_tx_tipo' => '1', 'pont_tx_data' => $dataFeriado . ' 08:00:00'],
                ['pont_tx_tipo' => '2', 'pont_tx_data' => $dataFeriado . ' 17:00:00'],
            ];
            $rFer = diaDetalhePonto($motoristaFeriado, $dataFeriado, $pf);
            runnerAssertSame('01:40', strip_tags(strval($rFer['he100'])), 'Feriado com abonar sim e facultativo deveria pagar o excedente a 100%.');
            runnerAssertSame('00:00', strip_tags(strval($rFer['he50'])), 'Feriado facultativo nao deveria ir para a faixa comum.');

            $motoristaFeriadoSemAbono = $motoristaFeriado;
            $motoristaFeriadoSemAbono['para_tx_abonarFeriadoEscala'] = 'nao';
            $rFerSemAbono = diaDetalhePonto($motoristaFeriadoSemAbono, $dataFeriado, $pf);
            runnerAssertSame('00:00', strip_tags(strval($rFerSemAbono['he100'])), 'Feriado em dia escalado com CCT regime proprio nao deveria usar facultativo.');
            runnerAssertSame('01:00', strip_tags(strval($rFerSemAbono['he50'])), 'Feriado ignorado na escala deveria seguir dia normal (excedente na faixa comum).');
        }

        /* Aviso no resumo quando facultativo + % se trab. de faixa comum. */
        $paramResumo = [
            'para_tx_tipo'                      => 'escala',
            'para_tx_percHEEx'                  => '100',
            'para_tx_jornadaDomingoFacultativo' => '07:20',
        ];
        $resumo = parametroResumoJornada($paramResumo, $dias, 7);
        $textoAvisos = implode(' | ', $resumo['avisos']);
        runnerAssertContains('sempre a 100%', $textoAvisos, 'O resumo deveria avisar que o facultativo paga o excedente sempre a 100%.');
        runnerAssertContains('Dia 2 (50%)', $textoAvisos, 'O aviso deveria citar o dia e o percentual em conflito.');
        runnerAssertSame('07:20', $resumo['facultativo'], 'O resumo deveria informar o valor do facultativo.');

        $paramSemFac = $paramResumo;
        $paramSemFac['para_tx_jornadaDomingoFacultativo'] = '';
        $resumoSemFac = parametroResumoJornada($paramSemFac, $dias, 7);
        runnerAssertTrue(strpos(implode(' | ', $resumoSemFac['avisos']), 'sempre a 100%') === false, 'Sem facultativo nao deveria haver aviso de conflito.');
    }, $summary);

    runnerRunCase('integration', 'escala: painel normal e escala inteligente seguem o mesmo fluxo para motoristas', function (): void {
        global $appDir;

        $painel = runnerReadFile($appDir . '/paineis/escala_parametro.php');
        runnerAssertContains('diaSemanaExibicaoEscalaDia(', $painel, 'O painel de escalas deixou de usar a regra unica de exibicao.');
        runnerAssertContains('COALESCE(NULLIF(entidade.enti_nb_parametro, 0), empresa.empr_nb_parametro)', $painel, 'O painel deveria considerar o parametro herdado da empresa.');

        $jornadaEscala = runnerReadFile($appDir . '/paineis/jornada_escala.php');
        runnerAssertContains('diaSemanaExibicaoEscalaDia(', $jornadaEscala, 'O popup de escala deveria usar a mesma regra de exibicao.');

        $jornada = runnerReadFile($appDir . '/paineis/jornada.php');
        runnerAssertContains('item.ehDsr', $jornada, 'A coluna Escala de Jornada Aberta deveria exibir DSR.');
        runnerAssertContains('item.jornadaDia', $jornada, 'A coluna Escala de Jornada Aberta deveria usar a jornada prevista como fallback.');

        $integracao = runnerReadFile($appDir . '/escala_inteligente/lib/integracao.php');
        runnerAssertContains('$funcionariosElegiveis = $funcionarios;', $integracao, 'A Escala Inteligente voltou a excluir motoristas dos elegiveis.');
        runnerAssertContains('motoristas_incluidos', $integracao, 'O resumo da Escala Inteligente deveria contar motoristas incluidos.');

        $render = runnerReadFile($appDir . '/escala_inteligente/lib/render.php');
        runnerAssertContains('motoristas_incluidos', $render, 'A grade mensal da Escala Inteligente deveria mostrar motoristas incluidos.');

        $cenario = runnerReadFile($appDir . '/escala_inteligente/cenario.php');
        runnerAssertTrue(strpos($cenario, 'exceto motoristas') === false, 'O texto da Escala Inteligente ainda exclui motoristas.');
    }, $summary);

    /* ── Daqui para baixo precisa de funcionario com escala ───────────── */

    $alvo = runnerFetchOne(
        "SELECT en.enti_nb_id, en.enti_tx_matricula, en.enti_nb_parametro, es.esca_nb_id
            FROM entidade en
            JOIN parametro p ON p.para_nb_id = en.enti_nb_parametro
            JOIN escala es ON es.esca_nb_parametro = p.para_nb_id
            WHERE p.para_tx_tipo = 'escala'
              AND en.enti_tx_matricula IS NOT NULL
              AND en.enti_tx_matricula <> ''
            ORDER BY en.enti_nb_id ASC
            LIMIT 1"
    );

    if (empty($alvo)) {
        runnerRunCase('integration', 'escala: calculo do dia de descanso trabalhado', function (): void {
            runnerSkip('SKIP: nenhum funcionario com parametro de escala no banco.');
        }, $summary);
        return;
    }

    $idEscala = intval($alvo['esca_nb_id']);
    $matricula = (string) $alvo['enti_tx_matricula'];

    /* Snapshot da escala inteira, tirado uma vez e devolvido uma vez. */
    $snapshot = runnerFetchAll(
        "SELECT esca_nb_numeroDia, esca_tx_horaInicio, esca_tx_horaFim, esca_tx_intervaloInterno,
                esca_tx_ehDsr, esca_nb_percTrabalhado, esca_tx_jornadaPrevista
            FROM escala_dia WHERE esca_nb_escala = {$idEscala} ORDER BY esca_nb_numeroDia"
    );

    $devolverSnapshot = function () use ($idEscala, $snapshot): void {
        $sqlValor = function ($v): string {
            return $v === null ? 'NULL' : "'" . str_replace("'", "''", strval($v)) . "'";
        };
        foreach ($snapshot as $linha) {
            $p = $linha['esca_nb_percTrabalhado'];
            query(
                "UPDATE escala_dia SET esca_tx_horaInicio = " . $sqlValor($linha['esca_tx_horaInicio'])
                . ", esca_tx_horaFim = " . $sqlValor($linha['esca_tx_horaFim'])
                . ", esca_tx_intervaloInterno = " . $sqlValor($linha['esca_tx_intervaloInterno'])
                . ", esca_tx_ehDsr = '" . ($linha['esca_tx_ehDsr'] === 'sim' ? 'sim' : 'nao') . "',"
                . " esca_nb_percTrabalhado = " . ($p === null ? 'NULL' : intval($p))
                . ", esca_tx_jornadaPrevista = " . $sqlValor($linha['esca_tx_jornadaPrevista'])
                . " WHERE esca_nb_escala = {$idEscala} AND esca_nb_numeroDia = " . intval($linha['esca_nb_numeroDia'])
            );
        }
    };

    /* O $motorista do diaDetalhePonto leva a escala junto: o SELECT da tela faz
       isso em funcoes_ponto.php, e sem diasEscala o ramo da escala nao resolve
       dia nenhum. */
    $motoristaDe = function () use ($alvo, $idEscala): array {
        $m = runnerFetchOne(
            "SELECT * FROM entidade
                LEFT JOIN parametro ON enti_nb_parametro = para_nb_id
                LEFT JOIN escala ON para_nb_id = esca_nb_parametro
                WHERE enti_nb_id = " . intval($alvo['enti_nb_id']) . "
                LIMIT 1"
        );
        $m = is_array($m) ? $m : [];
        $m['diasEscala'] = runnerFetchAll(
            "SELECT * FROM escala_dia WHERE esca_nb_escala = {$idEscala} ORDER BY esca_nb_numeroDia"
        );
        return $m;
    };

    /* Dia do ciclo sem jornada prevista: o descanso da escala. E nele que a
       regra atua, porque hoje ele paga sempre a faixa extraordinaria. */
    $motoristaBase = $motoristaDe();
    $dataFolga = null;
    $diaDoCiclo = null;
    for ($i = 0; $i < 21; $i++) {
        $candidata = date('Y-m-d', strtotime('2026-06-01 +' . $i . ' day'));
        $r = diaDetalhePonto($motoristaBase, $candidata);
        if (($r['jornadaPrevista'] ?? '') === '00:00') {
            $dataFolga = $candidata;
            $diaDoCiclo = diaSemanaDiaDoCiclo($motoristaBase, $candidata);
            break;
        }
    }

    if ($dataFolga === null || $diaDoCiclo === null) {
        runnerRunCase('integration', 'escala: calculo do dia de descanso trabalhado', function (): void {
            runnerSkip('SKIP: a escala do funcionario nao tem dia sem jornada prevista.');
        }, $summary);
        return;
    }

    $marcarDia = function (?int $perc, string $ehDsr) use ($idEscala, $diaDoCiclo): void {
        query(
            "UPDATE escala_dia SET esca_tx_ehDsr = '{$ehDsr}',"
            . " esca_nb_percTrabalhado = " . ($perc === null ? 'NULL' : intval($perc))
            . " WHERE esca_nb_escala = {$idEscala} AND esca_nb_numeroDia = " . intval($diaDoCiclo)
        );
    };

    $limparPonto = function () use ($matricula, $dataFolga): void {
        query(
            "DELETE FROM ponto WHERE pont_tx_matricula = '" . $matricula . "'"
            . " AND DATE(pont_tx_data) = '" . $dataFolga . "'"
            . " AND pont_tx_descricao = 'TESTE_REGRESSAO_ESCALA_DSR'"
        );
    };

    $limparPonto();
    foreach ([['1', '08:00:00'], ['2', '16:00:00']] as $batida) {
        query(
            "INSERT INTO ponto (pont_tx_matricula, pont_tx_data, pont_tx_tipo, pont_tx_status, pont_tx_descricao, pont_tx_dataCadastro)"
            . " VALUES ('" . $matricula . "', '" . $dataFolga . " " . $batida[1] . "', '" . $batida[0] . "', 'ativo', 'TESTE_REGRESSAO_ESCALA_DSR', NOW())"
        );
    }

    try {
        runnerRunCase('integration', 'escala: dia de descanso sem percentual paga a extraordinaria', function () use ($marcarDia, $motoristaDe, $dataFolga): void {
            $marcarDia(null, 'nao');
            $r = diaDetalhePonto($motoristaDe(), $dataFolga);

            runnerAssertSame('00:00', $r['jornadaPrevista'], 'O dia do ciclo escolhido deveria estar sem jornada prevista.');
            runnerAssertTrue($r['he100'] !== '00:00', 'Sem percentual, as horas da escala deveriam cair em he100.');
            runnerAssertSame('00:00', $r['he50'], 'Sem percentual, he50 deveria ficar zerado.');
        }, $summary);

        runnerRunCase('integration', 'escala: dia marcado a 50% no quadrado paga a faixa comum', function () use ($marcarDia, $motoristaDe, $dataFolga): void {
            $marcarDia(null, 'nao');
            $antes = diaDetalhePonto($motoristaDe(), $dataFolga);

            /* Agora como a tela grava: dia de DSR, 50% se trabalhado. */
            $marcarDia(50, 'sim');
            $depois = diaDetalhePonto($motoristaDe(), $dataFolga);

            runnerAssertSame($antes['he100'], $depois['he50'], 'As horas de he100 deveriam ter ido para he50.');
            runnerAssertSame('00:00', $depois['he100'], 'he100 deveria ficar zerado com o dia da escala a 50%.');
            runnerAssertSame(
                $antes['diffSaldo'],
                $depois['diffSaldo'],
                'O saldo do dia nao pode mudar: muda a faixa, nao o total.'
            );
        }, $summary);

        runnerRunCase('integration', 'escala: dia marcado a 100% continua na extraordinaria', function () use ($marcarDia, $motoristaDe, $dataFolga): void {
            $marcarDia(100, 'sim');
            $r = diaDetalhePonto($motoristaDe(), $dataFolga);

            runnerAssertTrue($r['he100'] !== '00:00', 'A 100% as horas deveriam continuar em he100.');
            runnerAssertSame('00:00', $r['he50'], 'A 100% he50 deveria ficar zerado.');
        }, $summary);

        runnerRunCase('integration', 'escala: a marca do quadrado chega pelo parametroDiaSemana', function () use ($marcarDia, $motoristaDe, $dataFolga, $diaDoCiclo): void {
            $marcarDia(50, 'sim');
            $cfg = parametroDiaSemana($motoristaDe(), $dataFolga);

            runnerAssertTrue($cfg['ehDsr'], 'O dia ' . $diaDoCiclo . ' do ciclo deveria vir como DSR.');
            runnerAssertSame(50, intval($cfg['perc']), 'O percentual do quadrado nao chegou ao calculo.');

            $marcarDia(null, 'nao');
            $cfg = parametroDiaSemana($motoristaDe(), $dataFolga);
            runnerAssertTrue(empty($cfg['ehDsr']), 'Desmarcado, o dia nao pode continuar como DSR.');
            runnerAssertTrue($cfg['perc'] === null, 'Desmarcado, o percentual deveria voltar para NULL.');
        }, $summary);

        runnerRunCase('integration', 'escala: o espelho ve o DSR sem carregar a escala', function () use ($marcarDia, $alvo, $dataFolga, $diaDoCiclo): void {
            /* O espelho monta o $motorista com um SELECT que nao faz join na
               escala e nao traz escala_dia - quem carrega e o funcoes_ponto por
               dentro. O endosso, o cadastro_endosso, a nao_conformidade e os
               paineis fazem igual. Sem o parametroDiaSemana buscar a escala
               sozinho, o icone de DSR nunca apareceria nessas telas. */
            $marcarDia(50, 'sim');
            carregarEscalaParametro(intval($alvo['enti_nb_parametro']), true);

            $comoNoEspelho = runnerFetchOne(
                "SELECT * FROM entidade
                    LEFT JOIN parametro ON enti_nb_parametro = para_nb_id
                    WHERE enti_nb_id = " . intval($alvo['enti_nb_id']) . "
                    LIMIT 1"
            );
            $comoNoEspelho = is_array($comoNoEspelho) ? $comoNoEspelho : [];

            /* Confirma que esta mesmo sem a escala: e disso que se trata. */
            runnerAssertTrue(empty($comoNoEspelho['diasEscala']), 'O motorista do espelho nao deveria ter diasEscala.');
            runnerAssertTrue(empty($comoNoEspelho['esca_tx_dataInicio']), 'O motorista do espelho nao deveria ter a data de inicio da escala.');

            $cfg = parametroDiaSemana($comoNoEspelho, $dataFolga);
            runnerAssertTrue(
                $cfg['ehDsr'],
                'O dia ' . $diaDoCiclo . ' do ciclo deveria aparecer como DSR tambem para quem nao carregou a escala.'
            );
            runnerAssertSame(50, intval($cfg['perc']), 'O percentual do quadrado nao chegou ao espelho.');

            $marcarDia(null, 'nao');
            carregarEscalaParametro(intval($alvo['enti_nb_parametro']), true);
            $cfg = parametroDiaSemana($comoNoEspelho, $dataFolga);
            runnerAssertTrue(empty($cfg['ehDsr']), 'Desmarcado, o espelho nao pode continuar mostrando DSR.');
        }, $summary);

        runnerRunCase('integration', 'escala: dia COM jornada prevista nao muda de faixa', function () use ($marcarDia, $motoristaDe, $idEscala, $dataFolga): void {
            /* A regra so vale para dia sem jornada prevista. Dia escalado
               continua como sempre: excesso na faixa semanal, extraordinaria
               so acima do limite diario. */
            $comJornada = runnerFetchOne(
                "SELECT esca_nb_numeroDia FROM escala_dia
                    WHERE esca_nb_escala = {$idEscala}
                      AND (
                        (esca_tx_horaInicio IS NOT NULL AND esca_tx_horaInicio <> '00:00' AND esca_tx_horaInicio <> '00:00:00')
                        OR (esca_tx_jornadaPrevista IS NOT NULL AND esca_tx_jornadaPrevista <> '' AND esca_tx_jornadaPrevista <> '00:00')
                      )
                    ORDER BY esca_nb_numeroDia ASC LIMIT 1"
            );

            if (empty($comJornada)) {
                runnerSkip('SKIP: a escala nao tem dia com jornada prevista.');
                return;
            }

            $motoristaBase = $motoristaDe();
            $dataCheia = null;
            for ($i = 0; $i < 21; $i++) {
                $candidata = date('Y-m-d', strtotime('2026-06-01 +' . $i . ' day'));
                if (diaSemanaDiaDoCiclo($motoristaBase, $candidata) === intval($comJornada['esca_nb_numeroDia'])) {
                    $dataCheia = $candidata;
                    break;
                }
            }

            if ($dataCheia === null) {
                runnerSkip('SKIP: nao foi encontrada data para o dia escalado.');
                return;
            }

            query(
                "UPDATE escala_dia SET esca_tx_ehDsr = 'sim', esca_nb_percTrabalhado = 50
                    WHERE esca_nb_escala = {$idEscala} AND esca_nb_numeroDia = " . intval($comJornada['esca_nb_numeroDia'])
            );

            $r = diaDetalhePonto($motoristaDe(), $dataCheia);
            runnerAssertTrue(
                ($r['jornadaPrevista'] ?? '00:00') !== '00:00',
                'O dia escolhido deveria ter jornada prevista.'
            );
            /* Nao devolve nada aqui: o snapshot do inicio cobre tudo. */
        }, $summary);

        runnerRunCase('integration', 'escala: jornada prevista propria sem horario fixo vale no calculo', function () use ($idEscala, $diaDoCiclo, $motoristaDe, $dataFolga): void {
            query(
                "UPDATE escala_dia SET esca_tx_horaInicio = NULL, esca_tx_horaFim = NULL, esca_tx_intervaloInterno = NULL,"
                . " esca_tx_ehDsr = 'nao', esca_nb_percTrabalhado = NULL, esca_tx_jornadaPrevista = '06:30'"
                . " WHERE esca_nb_escala = {$idEscala} AND esca_nb_numeroDia = " . intval($diaDoCiclo)
            );
            $r = diaDetalhePonto($motoristaDe(), $dataFolga);
            $prevista = trim(strip_tags(strval($r['jornadaPrevista'] ?? '')));
            runnerAssertSame('06:30', $prevista, 'A jornada prevista deveria vir de esca_tx_jornadaPrevista.');
            runnerAssertSame('00:00', $r['inicioEscala'] ?? '', 'Dia sem horario fixo nao pode inventar inicio de escala.');
            runnerAssertSame('00:00', $r['fimEscala'] ?? '', 'Dia sem horario fixo nao pode inventar fim de escala.');
            /* Nao devolve nada aqui: o snapshot do inicio cobre tudo. */
        }, $summary);
    } finally {
        $devolverSnapshot();
        $limparPonto();
    }

    runnerRunCase('integration', 'escala: teste devolveu a escala e limpou o ponto', function () use ($idEscala, $snapshot, $matricula, $dataFolga): void {
        $atual = runnerFetchAll(
            "SELECT esca_nb_numeroDia, esca_tx_horaInicio, esca_tx_horaFim, esca_tx_intervaloInterno,
                    esca_tx_ehDsr, esca_nb_percTrabalhado, esca_tx_jornadaPrevista
                FROM escala_dia WHERE esca_nb_escala = {$idEscala} ORDER BY esca_nb_numeroDia"
        );
        runnerAssertSame(
            json_encode($snapshot),
            json_encode($atual),
            'A escala nao voltou ao estado em que estava antes dos testes.'
        );

        $sobrou = runnerFetchOne(
            "SELECT COUNT(*) AS total FROM ponto
                WHERE pont_tx_matricula = '" . $matricula . "'
                  AND DATE(pont_tx_data) = '" . $dataFolga . "'
                  AND pont_tx_descricao = 'TESTE_REGRESSAO_ESCALA_DSR'"
        );
        runnerAssertSame(0, intval($sobrou['total'] ?? -1), 'As batidas do teste nao foram removidas.');
    }, $summary);
}

/**
 * Logo TechPS no carimbo, no padrao gov.br.
 *
 * A logo ficava estampada no canto da RUBRICA. Foi movida para o carimbo, a
 * esquerda dos dados, por pedido do cliente: na rubrica ela disputava espaco
 * com o traco a mao, que e o que se quer ver ali.
 *
 * Nao precisa de banco: o desenho das marcas e uma funcao de arquivo para
 * arquivo. Quando nao ha PDF nem rubrica de amostra na pasta, o caso de
 * desenho e pulado em vez de falhar — checkout limpo nao traz esses arquivos.
 */
function runnerSeloRubricaTests(array &$summary): void
{
    global $appDir;

    $assinatura = $appDir . '/assinatura';
    require_once $assinatura . '/marcas_helper.php';

    runnerRunCase('selo', 'a logo do selo e encontrada e nao esta deitada', function () use ($assinatura): void {
        $selo = assinaturaMarcas_seloArquivo();
        runnerAssertTrue($selo['caminho'] !== '', 'assinaturaMarcas_seloArquivo nao achou a logo.');
        runnerAssertTrue($selo['proporcao'] > 1, 'A logo deveria ser mais larga que alta.');
    }, $summary);

    runnerRunCase('selo', 'o fundo branco da logo vira transparente', function (): void {
        $selo = assinaturaMarcas_seloArquivo();
        if (strlen($selo['caminho']) === 0 || $selo['caminho'][0] !== '@') {
            runnerSkip('GD indisponivel: o selo caiu no arquivo original, com fundo branco.');
            return;
        }
        /* Fundo opaco estampado por cima do documento apagaria o texto de
           baixo. Confere no PNG gerado, nao no arquivo de origem. */
        $img = @imagecreatefromstring(substr($selo['caminho'], 1));
        runnerAssertTrue($img !== false, 'O PNG do selo nao pode ser lido de volta.');
        $canto = imagecolorat($img, 0, 0);
        $alfa = ($canto >> 24) & 0x7F;
        imagedestroy($img);
        runnerAssertSame(127, $alfa, 'O canto do selo deveria ser totalmente transparente.');
    }, $summary);

    runnerRunCase('selo', 'a logo fica na coluna da esquerda do carimbo, centrada na altura', function (): void {
        /* Padrao gov.br: marca na frente, dados depois. Era no canto superior
           direito da RUBRICA; mudou de marca e de lado. */
        $x = 30.0;
        $y = 100.0;
        $w = 0.40 * 210;
        $h = 0.085 * 297;
        $prop = 4.617;
        $pad = min(1.5, $h * 0.12);

        $c = assinaturaMarcas_seloCaixaCarimbo($x, $y, $w, $h, $prop, $pad);
        runnerAssertTrue($c['w'] > 0, 'Carimbo de tamanho padrao deveria receber a logo.');
        runnerAssertTrue($c['x'] >= $x, 'Logo saiu pela esquerda do carimbo.');
        runnerAssertTrue(($c['x'] + $c['w']) <= $x + $w + 0.001, 'Logo saiu pela direita do carimbo.');
        runnerAssertTrue($c['y'] >= $y, 'Logo saiu por cima do carimbo.');
        runnerAssertTrue(($c['y'] + $c['h']) <= $y + $h + 0.001, 'Logo saiu por baixo do carimbo.');

        $folgaEsquerda = $c['x'] - $x;
        $folgaDireita = ($x + $w) - ($c['x'] + $c['w']);
        runnerAssertTrue($folgaEsquerda < $folgaDireita, 'A logo deveria estar encostada na ESQUERDA.');

        /* Centrada na vertical: as duas folgas iguais, a menos de arredondamento. */
        $folgaTopo = $c['y'] - $y;
        $folgaBaixo = ($y + $h) - ($c['y'] + $c['h']);
        runnerAssertTrue(abs($folgaTopo - $folgaBaixo) < 0.01, 'A logo deveria ficar centrada na altura.');

        runnerAssertTrue(abs(($c['w'] / $c['h']) - $prop) < 0.01, 'Logo saiu deformada.');
        runnerAssertTrue($c['w'] <= $w * 0.39, 'Logo passou de 38% da largura do carimbo.');
    }, $summary);

    runnerRunCase('selo', 'carimbo pequeno demais dispensa a logo', function (): void {
        /* Abaixo de 8 mm de largura a logo vira borrao: melhor carimbo sem
           logo que logo ilegivel no documento assinado. Nesse caso o texto
           ocupa a largura inteira. */
        $minimo = assinaturaMarcas_seloCaixaCarimbo(0, 0, 0.06 * 210, 0.02 * 297, 4.617, 0.5);
        runnerAssertSame(0.0, $minimo['w'], 'Carimbo minimo nao deveria receber a logo.');

        $semProporcao = assinaturaMarcas_seloCaixaCarimbo(0, 0, 80, 20, 0, 1.5);
        runnerAssertSame(0.0, $semProporcao['w'], 'Proporcao invalida nao deveria desenhar.');
    }, $summary);

    runnerRunCase('selo', 'a logo saiu da rubrica e so o carimbo a leva', function () use ($assinatura): void {
        $fonte = runnerReadFile($assinatura . '/marcas_helper.php');

        /* O desenho da logo tem de estar no ramo do bloco (carimbo), nao no
           ramo da imagem (rubrica e assinatura). */
        runnerAssertTrue(
            strpos($fonte, '$fonte === "imagem" && $tipo === "rubrica"') === false,
            'A logo ainda esta presa ao tipo rubrica.'
        );
        /* A busca comeca dentro do desenharUma: fora dele a primeira ocorrencia
           de seloCaixaCarimbo e a DEFINICAO da funcao, que vem antes de tudo e
           faria o teste medir a ordem errada. */
        $inicio = strpos($fonte, 'function assinaturaMarcas_desenharUma(');
        runnerAssertTrue($inicio !== false, 'Nao achei o desenharUma para ancorar a busca.');
        $posBloco = strpos($fonte, 'if ($fonte === "bloco") {', $inicio);
        $posLogo = strpos($fonte, 'assinaturaMarcas_seloCaixaCarimbo(', $inicio);
        $posTexto = strpos($fonte, '$alturaLinhaMm = $areaH / count($linhas);', $inicio);
        runnerAssertTrue(
            $posBloco !== false && $posLogo !== false && $posTexto !== false
                && $posLogo > $posBloco && $posLogo < $posTexto,
            'A logo deveria ser desenhada dentro do bloco do carimbo, antes do texto.'
        );

        /* Filete separando a logo dos dados, como no gov.br. */
        runnerAssertContains('$pdf->Line($fileteX', $fonte, 'O filete do carimbo sumiu.');
        /* O texto do carimbo precisa comecar depois do filete, senao escreve
           por cima da logo. */
        runnerAssertContains('$textoX = $fileteX + $pad;', $fonte,
            'O texto do carimbo deveria comecar depois do filete.');
    }, $summary);

    runnerRunCase('selo', 'a tela e o PDF usam as mesmas medidas', function () use ($assinatura): void {
        /* Se a tela mostrar a logo num lugar e o PDF estampar noutro, o
           signatario assina uma coisa e recebe outra. */
        $editor = runnerReadFile($assinatura . '/editor_marcas.js');
        runnerAssertContains('flex:0 0 38%', $editor, 'A coluna de 38% da logo sumiu do editor.');
        runnerAssertContains('border-right', $editor, 'O filete do carimbo sumiu do editor.');
        runnerAssertContains('function pintarCarimbo', $editor, 'O editor deveria desenhar o carimbo a parte.');
        runnerAssertTrue(
            strpos($editor, 'function seloTechps') === false,
            'O editor ainda carimba a logo na rubrica.'
        );

        $fonte = runnerReadFile($assinatura . '/marcas_helper.php');
        runnerAssertContains('$w * 0.38', $fonte, 'A largura de 38% sumiu do PHP.');
    }, $summary);

    runnerRunCase('selo', 'no PDF a logo acompanha o carimbo, nao a rubrica', function () use ($assinatura): void {
        $rubricas = glob($assinatura . '/rubricas/*.png') ?: [];
        $pdfs = glob($assinatura . '/uploads/*.pdf') ?: [];
        if (empty($rubricas) || empty($pdfs)) {
            runnerSkip('Sem PDF ou rubrica de amostra na pasta para desenhar.');
            return;
        }

        $tmp = sys_get_temp_dir() . '/selo_teste_' . getmypid();
        @mkdir($tmp, 0777, true);

        $marca = [
            'tipo' => 'rubrica', 'pagina' => 1,
            'pos_x' => 0.10, 'pos_y' => 0.20,
            'larg' => 0.16, 'alt' => 0.045,
            'rotacao' => 0, 'conteudo' => '',
            'caminho_imagem' => 'rubricas/' . basename($rubricas[0]),
        ];
        $carimbo = [
            'tipo' => 'carimbo', 'pagina' => 1,
            'pos_x' => 0.10, 'pos_y' => 0.50,
            'larg' => 0.40, 'alt' => 0.085,
            'rotacao' => 0, 'caminho_imagem' => '',
            'conteudo' => "Assinado eletronicamente\nFulano de Tal\nCPF 000.000.000-00\n01/01/2026 10:00",
        ];

        /* O PDF de origem tem imagem propria: o que vale e a diferenca para
           uma passada sem marca nenhuma. */
        $semMarca = $tmp . '/base.pdf';
        $comRubrica = $tmp . '/rubrica.pdf';
        $comAssinatura = $tmp . '/assinatura.pdf';
        $comCarimbo = $tmp . '/carimbo.pdf';

        assinaturaMarcas_desenharNoArquivo([], $pdfs[0], $semMarca, $assinatura);
        $r = assinaturaMarcas_desenharNoArquivo([$marca], $pdfs[0], $comRubrica, $assinatura);
        assinaturaMarcas_desenharNoArquivo(
            [array_merge($marca, ['tipo' => 'assinatura'])], $pdfs[0], $comAssinatura, $assinatura
        );
        $rc = assinaturaMarcas_desenharNoArquivo([$carimbo], $pdfs[0], $comCarimbo, $assinatura);

        runnerAssertTrue(!empty($r['ok']), 'Desenho da rubrica falhou: ' . strval($r['error'] ?? ''));
        runnerAssertSame([], $r['avisos'] ?? [], 'O desenho da rubrica reclamou de alguma coisa.');
        runnerAssertTrue(!empty($rc['ok']), 'Desenho do carimbo falhou: ' . strval($rc['error'] ?? ''));
        runnerAssertSame([], $rc['avisos'] ?? [], 'O desenho do carimbo reclamou de alguma coisa.');

        $conta = function (string $arquivo): int {
            $bruto = @file_get_contents($arquivo);
            if ($bruto === false) { return -1; }
            $texto = '';
            if (preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $bruto, $m)) {
                foreach ($m[1] as $s) {
                    $d = @gzuncompress($s);
                    if ($d === false) { $d = @gzinflate($s); }
                    if ($d !== false && strpos($d, ' Do') !== false) { $texto .= $d . "\n"; }
                }
            }
            return preg_match_all('/[\d.\-]+ 0 0 [\d.\-]+ [\d.\-]+ [\d.\-]+ cm\s*\/[A-Za-z0-9_]+ Do/', $texto);
        };

        $base = $conta($semMarca);
        runnerAssertSame(1, $conta($comRubrica) - $base, 'A rubrica deveria entrar SOZINHA, sem logo.');
        runnerAssertSame(1, $conta($comAssinatura) - $base, 'A assinatura nao deveria levar logo.');
        runnerAssertSame(1, $conta($comCarimbo) - $base, 'O carimbo deveria acrescentar a logo.');

        foreach ([$semMarca, $comRubrica, $comAssinatura, $comCarimbo] as $f) { @unlink($f); }
        @rmdir($tmp);
    }, $summary);
}

/**
 * Fontes do texto livre.
 *
 * O pedido foi tres opcoes, uma delas parecida com uma rubrica. O que nao
 * pode e a tela oferecer uma fonte e o PDF sair noutra, nem um POST forjado
 * escolher uma fonte que nao existe no servidor.
 */
function runnerFonteTextoTests(array &$summary): void
{
    global $appDir;

    $assinatura = $appDir . '/assinatura';
    require_once $assinatura . '/marcas_helper.php';

    runnerRunCase('fonte-texto', 'sao tres fontes, e uma delas e manuscrita', function (): void {
        $fontes = assinaturaMarcas_fontes();
        runnerAssertSame(3, count($fontes), 'Deveriam ser tres opcoes de fonte.');
        runnerAssertTrue(isset($fontes['arial']), 'Falta a Arial.');
        runnerAssertTrue(isset($fontes['serifada']), 'Falta a serifada.');
        runnerAssertTrue(isset($fontes['manuscrita']), 'Falta a manuscrita, que foi o pedido.');
        foreach ($fontes as $chave => $f) {
            runnerAssertTrue(trim(strval($f['rotulo'])) !== '', "A fonte {$chave} esta sem rotulo.");
            runnerAssertTrue(trim(strval($f['css'])) !== '', "A fonte {$chave} esta sem CSS para a previa.");
        }
    }, $summary);

    runnerRunCase('fonte-texto', 'fonte desconhecida cai no padrao, nunca no PDF', function (): void {
        /* O nome da fonte vai para o SetFont do TCPDF. Aceitar o que a tela
           mandar deixaria o POST escolher arquivo no servidor. */
        runnerAssertSame('arial', assinaturaMarcas_normalizarFonte(''), 'Vazio deveria cair no padrao.');
        runnerAssertSame('arial', assinaturaMarcas_normalizarFonte('comic'), 'Fonte inventada deveria cair no padrao.');
        runnerAssertSame('arial', assinaturaMarcas_normalizarFonte('../../etc/passwd'), 'Caminho deveria cair no padrao.');
        runnerAssertSame('arial', assinaturaMarcas_normalizarFonte(null), 'Nulo deveria cair no padrao.');
        runnerAssertSame('manuscrita', assinaturaMarcas_normalizarFonte('MANUSCRITA'), 'Deveria aceitar em maiusculas.');
        runnerAssertSame('serifada', assinaturaMarcas_normalizarFonte(' serifada '), 'Deveria aceitar com espacos.');
    }, $summary);

    runnerRunCase('fonte-texto', 'so o texto livre escolhe fonte', function (): void {
        /* Carimbo, nome, CPF e data tem conteudo montado no servidor: deixar
           cada um com uma fonte faria o documento virar colcha de retalhos. */
        $marcas = assinaturaMarcas_normalizarLista([
            ['tipo' => 'texto',   'pagina' => 1, 'pos_x' => 0.1, 'pos_y' => 0.1, 'larg' => 0.3, 'alt' => 0.02,
             'conteudo' => 'Ciente', 'fonte_texto' => 'manuscrita'],
            ['tipo' => 'carimbo', 'pagina' => 1, 'pos_x' => 0.1, 'pos_y' => 0.3, 'larg' => 0.4, 'alt' => 0.08,
             'conteudo' => 'nao usado', 'fonte_texto' => 'manuscrita'],
        ], 3);

        runnerAssertSame(2, count($marcas), 'As duas marcas deveriam passar.');
        runnerAssertSame('manuscrita', $marcas[0]['fonte_texto'], 'O texto livre deveria manter a fonte escolhida.');
        runnerAssertSame('arial', $marcas[1]['fonte_texto'], 'O carimbo deveria ficar na fonte padrao.');
    }, $summary);

    runnerRunCase('fonte-texto', 'a tela oferece as mesmas tres chaves do servidor', function () use ($assinatura): void {
        /* Chave so na tela = marca gravada com fonte que o PHP descarta.
           Chave so no PHP = opcao que ninguem consegue escolher. */
        $editor = runnerReadFile($assinatura . '/editor_marcas.js');
        foreach (array_keys(assinaturaMarcas_fontes()) as $chave) {
            runnerAssertTrue(
                preg_match('/\b' . preg_quote($chave, '/') . '\s*:\s*\{/', $editor) === 1,
                "A fonte {$chave} existe no PHP e nao no editor."
            );
        }
        runnerAssertContains('fonte_texto', $editor, 'O editor nao envia a fonte escolhida.');
        runnerAssertTrue(
            strpos($editor, 'window.prompt("Texto do carimbo:"') === false,
            'O texto livre ainda usa o prompt do navegador, que nao deixa escolher fonte.'
        );
    }, $summary);

    runnerRunCase('fonte-texto', 'sem a fonte manuscrita instalada o PDF nao quebra', function (): void {
        /* O TCPDF nao traz nenhuma fonte manuscrita: ela precisa ser
           convertida e posta na pasta fonts/. Faltando, cai no Times italico
           em vez de derrubar a finalizacao. */
        $instalada = assinaturaMarcas_fonteManuscrita();

        $registro = [];
        $falso = new class($registro) {
            public $familia = '';
            public $estilo = '';
            private $ref;
            public function __construct(&$ref) { $this->ref = &$ref; }
            public function SetFont($familia, $estilo = '', $corpo = 0) {
                $this->familia = $familia;
                $this->estilo = $estilo;
            }
        };

        assinaturaMarcas_aplicarFonte($falso, 'manuscrita', 8.0, false);
        if ($instalada === '') {
            runnerAssertSame('times', $falso->familia, 'Sem a fonte instalada deveria cair no Times.');
            runnerAssertSame('I', $falso->estilo, 'O retrato deveria ao menos sair inclinado.');
        } else {
            runnerAssertSame($instalada, $falso->familia, 'Deveria usar a fonte manuscrita instalada.');
        }

        assinaturaMarcas_aplicarFonte($falso, 'arial', 8.0, false);
        runnerAssertSame('helvetica', $falso->familia, 'Arial deveria virar helvetica no TCPDF.');

        assinaturaMarcas_aplicarFonte($falso, 'serifada', 8.0, true);
        runnerAssertSame('times', $falso->familia, 'A serifada deveria virar times no TCPDF.');
        runnerAssertContains('B', $falso->estilo, 'O negrito pedido deveria chegar ao TCPDF.');
    }, $summary);

    runnerRunCase('fonte-texto', 'a coluna fonte_texto nasce com a tabela e e gravada', function () use ($assinatura): void {
        $fonte = runnerReadFile($assinatura . '/marcas_helper.php');
        runnerAssertContains("fonte_texto VARCHAR(20) NOT NULL DEFAULT 'arial'", $fonte,
            'A coluna fonte_texto saiu do CREATE TABLE.');
        runnerAssertContains("ADD COLUMN fonte_texto", $fonte,
            'Falta o ALTER para as bases que criaram a tabela antes da coluna.');
        runnerAssertContains('rotacao, conteudo, fonte_texto, caminho_imagem', $fonte,
            'O INSERT nao grava a fonte escolhida.');

        /* Um ? a mais no VALUES sem um tipo a mais no bind_param derruba a
           gravacao de TODAS as marcas, nao so a da fonte. */
        if (preg_match('/VALUES \(([^)]*)\)/', $fonte, $mv) === 1) {
            $interrogacoes = substr_count($mv[1], '?');
            runnerAssertSame(16, $interrogacoes, 'O INSERT deveria ter 16 valores.');
        }
        if (preg_match('/"iisidddd" \. "([a-z]+)"/', $fonte, $mb) === 1) {
            runnerAssertSame(16, 8 + strlen($mb[1]), 'Os tipos do bind_param nao batem com os 16 valores.');
        }
    }, $summary);
}

/**
 * Escolher o tipo e clicar onde a marca vai.
 *
 * O botao da barra soltava a marca na pagina a vista, a 80% da altura. Quem
 * estava olhando o topo do documento nao via nada acontecer e tinha de rolar
 * atras da marca. Agora o botao arma o tipo e a marca nasce no ponto clicado.
 *
 * Nao precisa de navegador: o que nao pode voltar esta no codigo — o padrao
 * de 80%, o segundo controle que fazia a mesma coisa, e a legenda presa a uma
 * barra que sai de vista ao rolar.
 */
function runnerPosicionarMarcaTests(array &$summary): void
{
    global $appDir;

    $assinatura = $appDir . '/assinatura';

    runnerRunCase('posicionar', 'o botao arma o tipo, nao solta a marca', function () use ($assinatura): void {
        $editor = runnerReadFile($assinatura . '/editor_marcas.js');
        runnerAssertContains('armar: function (tipo)', $editor, 'A API do editor nao expoe o armar().');
        runnerAssertTrue(
            strpos($editor, 'adicionar: function') === false,
            'O adicionar() continua na API: e ele que soltava a marca longe.'
        );

        foreach (['assinar_via_link.php', 'nova_assinatura.php'] as $tela) {
            $src = runnerReadFile($assinatura . '/' . $tela);
            runnerAssertContains('Ed.armar(', $src, "A tela {$tela} nao arma o tipo ao clicar no botao.");
            runnerAssertTrue(
                strpos($src, 'Ed.adicionar(') === false,
                "A tela {$tela} ainda chama Ed.adicionar()."
            );
        }
    }, $summary);

    runnerRunCase('posicionar', 'sumiu o segundo controle que fazia a mesma coisa', function () use ($assinatura): void {
        /* Havia um select "clicar na pagina insere" alem dos botoes. Dois
           controles para a mesma decisao, com comportamentos diferentes, era
           o que confundia. */
        foreach (['assinar_via_link.php', 'nova_assinatura.php'] as $tela) {
            $src = runnerReadFile($assinatura . '/' . $tela);
            runnerAssertTrue(
                strpos($src, 'id="marcaTipoAtivo"') === false,
                "O select marcaTipoAtivo voltou a {$tela}."
            );
        }
        $editor = runnerReadFile($assinatura . '/editor_marcas.js');
        runnerAssertTrue(
            strpos($editor, 'marcaTipoAtivo') === false,
            'O editor ainda le o select que foi removido das telas.'
        );
    }, $summary);

    runnerRunCase('posicionar', 'a marca nasce no ponto clicado, nunca mais a 80% da altura', function () use ($assinatura): void {
        $editor = runnerReadFile($assinatura . '/editor_marcas.js');

        /* O padrao 0.80 no criarMarca era a origem do problema. */
        runnerAssertTrue(
            preg_match('/posY\s*!==\s*undefined\s*\?\s*posY\s*:\s*0\.80/', $editor) !== 1,
            'Voltou o padrao de 0.80 da altura no criarMarca.'
        );
        runnerAssertContains('marca.pos_y = prender(posY, 0, 1 - marca.alt);', $editor,
            'O criarMarca deveria usar a posicao recebida, sem padrao.');

        /* O clique tem de criar a partir do tipo armado e da coordenada do
           evento. */
        runnerAssertContains('if (!ST.armado) { selecionar(null); return; }', $editor,
            'O clique na pagina nao consulta o tipo armado.');
        runnerAssertContains('(e.clientX - r.left)', $editor, 'O clique nao usa a coordenada do evento.');
        runnerAssertContains('(e.clientY - r.top)', $editor, 'O clique nao usa a coordenada do evento.');
    }, $summary);

    runnerRunCase('posicionar', 'a legenda fica fixa na janela, nao na barra', function () use ($assinatura): void {
        /* Presa a barra de botoes, a legenda sai de vista assim que o
           documento rola — e e rolando que a pessoa procura onde assinar. */
        $editor = runnerReadFile($assinatura . '/editor_marcas.js');
        $inicio = strpos($editor, 'function legenda()');
        runnerAssertTrue($inicio !== false, 'Nao achei a funcao que monta a legenda.');
        $trecho = substr($editor, $inicio, 900);
        runnerAssertContains('position:fixed', $trecho, 'A legenda deixou de ser fixa na janela.');
        runnerAssertContains('Clique no documento para posicionar', $editor, 'O texto da legenda sumiu.');
    }, $summary);

    runnerRunCase('posicionar', 'da para desistir: Esc, cancelar, ou o mesmo botao de novo', function () use ($assinatura): void {
        $editor = runnerReadFile($assinatura . '/editor_marcas.js');
        runnerAssertContains('e.key === "Escape" && ST.armado', $editor, 'Esc nao desarma mais.');
        runnerAssertContains('if (ST.armado === tipo) { desarmar(); return false; }', $editor,
            'Clicar de novo no mesmo botao deveria desarmar.');

        /* Limpar e reiniciar tem de desarmar tambem: as paginas somem e a
           legenda ficaria pedindo clique num documento que nao existe. */
        $posLimpar = strpos($editor, 'limpar: function ()');
        runnerAssertTrue($posLimpar !== false, 'Nao achei o limpar() na API.');
        runnerAssertContains('desarmar();', substr($editor, $posLimpar, 200), 'O limpar() nao desarma.');
    }, $summary);

    runnerRunCase('posicionar', 'a previa mostra o tipo escolhido no tamanho real', function () use ($assinatura): void {
        /* Sem ver o tamanho antes de soltar, posicionar vira tentativa e erro
           — sobretudo o carimbo, que e a maior das marcas. */
        $editor = runnerReadFile($assinatura . '/editor_marcas.js');
        runnerAssertContains('function moverFantasma', $editor, 'A previa que segue o cursor sumiu.');
        runnerAssertContains('pointermove', $editor, 'A previa nao acompanha o cursor.');
        runnerAssertContains('f.textContent = rotuloDoTipo(ST.armado);', $editor,
            'A previa deveria dizer qual tipo esta sendo posicionado.');
        /* Mesmo calculo de tamanho do criarMarca, senao a previa mente. */
        runnerAssertContains("f.style.width = ((t.larg || 0.1) * 100)", $editor,
            'A previa nao usa a largura do tipo.');
        runnerAssertContains("f.style.height = ((t.alt || 0.03) * 100)", $editor,
            'A previa nao usa a altura do tipo.');
    }, $summary);
}

/**
 * Tamanho da letra do texto livre.
 *
 * A marca crescia e a letra nao: o corpo da fonte estava preso em 13 pt, que
 * num A4 e letra miuda, e na tela o CSS fixava 9px para qualquer tamanho. Quem
 * esticava a marca ganhava um quadro grande com a mesma letrinha dentro.
 *
 * Os campos montados pelo servidor (nome, CPF, RG, data) continuam presos em
 * 13 pt de proposito: sao etiquetas de rodape, e soltas ficariam maiores que a
 * propria assinatura.
 */
function runnerTamanhoTextoTests(array &$summary): void
{
    global $appDir;

    $assinatura = $appDir . '/assinatura';

    /* TCPDF de mentira: guarda o maior corpo de fonte que foi pedido e deixa
       passar o resto das chamadas. O GetStringWidth e aproximado, so para a
       conta que encolhe por largura ter o que medir: meia largura de corpo por
       caractere, convertida de ponto para milimetro. */
    $desenhar = static function (string $tipo, float $larg, float $alt, string $conteudo): float {
        $falso = new class {
            public $corpo = 10.0;
            public $desenhado = 0.0;
            public function SetFont($familia, $estilo = '', $corpo = 0) {
                $this->corpo = floatval($corpo);
            }
            public function GetStringWidth($s) {
                return strlen((string) $s) * $this->corpo * 0.5 / 2.834;
            }
            /* O corpo que vale e o que estava valendo na hora de escrever.
               Pegar o maior SetFont nao serve: para medir a largura, o
               desenharUma aplica a fonte no tamanho de antes de encolher. */
            public function Cell($w, $h = 0, $txt = '') {
                $this->desenhado = $this->corpo;
            }
            public function __call($nome, $args) { return null; }
        };

        assinaturaMarcas_desenharUma($falso, [
            'tipo'        => $tipo,
            'pagina'      => 1,
            'pos_x'       => 0.1,
            'pos_y'       => 0.1,
            'larg'        => $larg,
            'alt'         => $alt,
            'rotacao'     => 0,
            'conteudo'    => $conteudo,
            'fonte_texto' => 'arial',
        ], 210.0, 297.0, __DIR__);

        return $falso->desenhado;
    };

    runnerRunCase('texto-tamanho', 'esticar a marca aumenta a letra do texto livre', function () use ($desenhar): void {
        $p = $desenhar('texto', 0.80, 0.022, 'OK');
        $m = $desenhar('texto', 0.80, 0.050, 'OK');
        $g = $desenhar('texto', 0.80, 0.100, 'OK');

        runnerAssertTrue($p > 0, 'O texto livre nao chegou a ser escrito.');
        runnerAssertTrue($m > $p, "Marca mais alta deveria dar letra maior ({$p} -> {$m}).");
        runnerAssertTrue($g > $m, "Marca mais alta ainda deveria dar letra maior ({$m} -> {$g}).");
        runnerAssertTrue($g > 13.0,
            "O teto de 13 pt continua prendendo o texto livre: {$g} pt na marca de 10% da pagina.");
    }, $summary);

    runnerRunCase('texto-tamanho', 'os campos montados pelo servidor seguem presos em 13 pt', function () use ($desenhar): void {
        /* Se estes soltassem junto, uma data esticada sem querer sairia
           maior que a assinatura.
           O conteudo tem de vir preenchido: sem ele o desenharUma nao escreve
           nada, e o teste passaria sem ter medido coisa alguma. */
        foreach (['nome', 'cpf', 'rg', 'data'] as $tipo) {
            $g = $desenhar($tipo, 0.80, 0.120, 'PABLO DANTAS');
            runnerAssertTrue($g > 0, "O campo {$tipo} nao chegou a ser escrito: o caso nao mediu nada.");
            runnerAssertTrue($g <= 13.0 + 0.001,
                "O campo {$tipo} passou de 13 pt ({$g}): o teto dele nao deveria ter mudado.");
        }

        /* E o contraste que da sentido ao caso: mesma marca, mesmo conteudo,
           so mudando o tipo, o texto livre passa de 13 pt e o campo nao. */
        $livre = $desenhar('texto', 0.80, 0.120, 'PABLO DANTAS');
        runnerAssertTrue($livre > 13.0,
            "O texto livre deveria passar de 13 pt na mesma marca ({$livre}).");
    }, $summary);

    runnerRunCase('texto-tamanho', 'frase longa encolhe para caber na largura, sem achatar', function () use ($desenhar): void {
        /* Crescer so pela altura jogaria a frase fora da borda. O Cell recebe
           stretch = 1 e comprimiria as letras na horizontal para caber, e
           letra achatada e pior que letra pequena. */
        $curta = $desenhar('texto', 0.30, 0.080, 'OK');
        $longa = $desenhar('texto', 0.30, 0.080,
            'ESTA FRASE E BEM MAIS COMPRIDA DO QUE CABE NA LARGURA DESSA MARCA');

        runnerAssertTrue($longa < $curta,
            "A frase longa deveria ter reduzido o corpo ({$curta} -> {$longa}).");
        runnerAssertTrue($longa >= 4.0, "A reducao passou do piso de 4 pt: {$longa}.");
    }, $summary);

    runnerRunCase('texto-tamanho', 'a previa na tela usa a mesma conta do PDF', function () use ($assinatura): void {
        $editor = runnerReadFile($assinatura . '/editor_marcas.js');

        runnerAssertContains('function dimensionarLetra', $editor,
            'A previa nao dimensiona a letra: voltaria ao 9px fixo do CSS.');
        runnerAssertContains('dimensionarLetra(corpo, marca, pag);', $editor,
            'O pintar() nao chama o dimensionamento.');
        /* Mesmo 0.72 do PHP: e o que faz tela e PDF concordarem. */
        runnerAssertContains('* 0.72', $editor, 'A proporcao 0.72 do PHP nao aparece na previa.');
        runnerAssertContains('measureText', $editor,
            'A previa nao mede a largura, entao cortaria o texto que o PDF encolhe.');

        /* O corpo da letra sai em pixel; sem repintar, o zoom esticaria a
           marca e deixaria a letra do tamanho antigo. */
        $inicio = strpos($editor, 'function desenharPagina(pag)');
        runnerAssertTrue($inicio !== false, 'Nao achei o desenharPagina.');
        $trecho = substr($editor, $inicio, 1400);
        runnerAssertContains('pag.escala = escala;', $trecho, 'A escala nao fica guardada para a previa.');
        runnerAssertContains('pintar(m);', $trecho, 'O zoom nao repinta as marcas.');
    }, $summary);

    runnerRunCase('texto-tamanho', 'o texto livre nasce legivel, e nao do tamanho de uma etiqueta', function () use ($assinatura): void {
        /* Em 0.022 a marca nascia com 13 pt. O pedido foi justamente que nao
           nascesse miuda. Tela e servidor tem de combinar no mesmo numero. */
        $tipos = assinaturaMarcas_tipos();
        runnerAssertTrue(isset($tipos['texto']), 'O tipo texto saiu da lista.');
        $alt = floatval($tipos['texto']['alt']);
        runnerAssertTrue($alt > 0.022,
            "O texto livre voltou a nascer do tamanho de etiqueta (alt = {$alt}).");

        $editor = runnerReadFile($assinatura . '/editor_marcas.js');
        runnerAssertContains('larg: 0.34, alt: 0.034', $editor,
            'O tamanho inicial do texto na tela nao bate com o do PHP.');
        runnerAssertSame(0.034, $alt, 'O PHP e a tela discordam do tamanho inicial do texto.');
    }, $summary);
}

/**
 * Link de assinatura copiavel na tela de consulta.
 *
 * O link e a credencial de quem assina. Estes casos cobrem as duas coisas
 * que nao podem sair erradas: o endereco tem de ser o MESMO que foi no
 * e-mail, e o link nao pode aparecer para quem ja assinou.
 */
function runnerLinkConsultaTests(array &$summary): void
{
    global $appDir;

    $consulta = $appDir . '/assinatura/consultar.php';

    runnerRunCase('link-consulta', 'o link sai da mesma funcao que monta o do e-mail', function () use ($consulta): void {
        $fonte = runnerReadFile($consulta);

        /* Endereco montado "na mao" daria uma tela mostrando um link e o
           signatario tendo recebido outro. */
        runnerAssertContains('require_once __DIR__ . "/email_helper.php";', $fonte,
            'A consulta deveria incluir o email_helper.php.');
        runnerAssertContains('assinatura_getBaseUrl()', $fonte,
            'O link deveria vir do assinatura_getBaseUrl(), como o do e-mail.');
        runnerAssertContains('"/assinar_via_link.php?token=" . rawurlencode($tokenA)', $fonte,
            'O link deveria apontar para o assinar_via_link.php com o token do signatario.');

        /* O mesmo formato do processar_envio.php / renovar_link.php. */
        $email = runnerReadFile(dirname($consulta) . '/email_assinatura.php');
        runnerAssertContains('"/assinar_via_link.php?token=" . urlencode((string)$token)', $email,
            'O e-mail mudou o formato do link; a consulta ficou para tras.');
    }, $summary);

    runnerRunCase('link-consulta', 'o token vem do banco e some depois de assinado', function () use ($consulta): void {
        $fonte = runnerReadFile($consulta);

        runnerAssertMatches('/a\.token,/', $fonte,
            'A consulta do assinantes deveria trazer a.token.');

        /* O bloco do link e o ramo "else" de quem NAO assinou. */
        $posAssinado = strpos($fonte, '<?php if ($stA === "assinado"): ?>');
        $posLink = strpos($fonte, 'Link de assinatura');
        runnerAssertTrue($posAssinado !== false, 'Sumiu o desvio para quem ja assinou.');
        runnerAssertTrue($posLink !== false, 'Sumiu o bloco do link.');
        runnerAssertTrue($posAssinado < $posLink,
            'O link deveria estar no ramo de quem ainda nao assinou.');
        runnerAssertContains('Ja assinou: o link nao vale mais.', $fonte,
            'Quem ja assinou deveria ver o aviso no lugar do link.');
    }, $summary);

    runnerRunCase('link-consulta', 'envio com um signatario so tambem mostra o link', function () use ($consulta): void {
        /* O modal era criado so com mais de um signatario, e avulso com um
           signatario e o caso comum: sem esta mudanca justamente ele ficaria
           sem link. */
        $fonte = runnerReadFile($consulta);
        runnerAssertContains('<?php if ($totalSig >= 1): ?>', $fonte,
            'O modal de signatarios deveria existir tambem com um signatario.');
        runnerAssertTrue(
            strpos($fonte, '<?php if ($totalSig > 1): ?>') === false,
            'Ainda ha bloco preso a mais de um signatario escondendo o link.'
        );
        runnerAssertContains('Ver / copiar link', $fonte,
            'O botao que abre o modal deveria ter rotulo proprio para um signatario.');
    }, $summary);

    runnerRunCase('link-consulta', 'o WhatsApp usa o telefone do cadastro', function () use ($consulta): void {
        $fonte = runnerReadFile($consulta);

        /* Regra de telefone ha uma so no projeto: a do modulo de WhatsApp.
           Uma segunda copia aqui divergiria da primeira com o tempo. */
        runnerAssertContains('require_once __DIR__ . "/../whatsapp/lib/telefone.php";', $fonte,
            'A consulta deveria reusar o normalizador do modulo de WhatsApp.');
        runnerAssertContains('wa_normalizar_telefone(', $fonte,
            'O numero deveria passar pelo wa_normalizar_telefone().');
        runnerAssertContains('e.enti_tx_fone1,', $fonte,
            'O telefone do funcionario deveria vir na consulta dos assinantes.');
        runnerAssertContains('e.enti_tx_fone2,', $fonte,
            'O fone2 deveria entrar como segunda tentativa.');

        /* Signatario externo nao tem cadastro, logo nao tem telefone: o
           botao tem de continuar funcionando, caindo no seletor de contato. */
        runnerAssertContains('"https://wa.me/" . ($foneWa !== "" ? $foneWa : "")', $fonte,
            'Sem telefone, o link deveria cair no seletor de contato do WhatsApp.');
    }, $summary);

    runnerRunCase('link-consulta', 'o normalizador devolve E.164 do jeito que o wa.me pede', function (): void {
        global $appDir;
        require_once $appDir . '/whatsapp/lib/telefone.php';

        runnerAssertSame('5521984763488', wa_normalizar_telefone('(21) 98476-3488'),
            'Celular com mascara deveria virar 55 + DDD + numero.');
        runnerAssertSame('5521984763488', wa_normalizar_telefone('5521984763488'),
            'Numero que ja vem com 55 nao deveria ganhar outro.');
        runnerAssertSame('5521984763488', wa_normalizar_telefone('021 98476-3488'),
            'O zero de discagem deveria sair.');
        runnerAssertSame(null, wa_normalizar_telefone(''),
            'Cadastro sem telefone nao deveria virar numero.');
        runnerAssertSame(null, wa_normalizar_telefone('12345'),
            'Numero curto demais nao deveria virar link.');
    }, $summary);

    runnerRunCase('link-consulta', 'copiar funciona fora de contexto seguro', function () use ($consulta): void {
        /* Cliente que abre o sistema por http num IP interno nao tem o
           navigator.clipboard — e e justamente quem mais precisa do botao. */
        $fonte = runnerReadFile($consulta);
        runnerAssertContains('function tpCopiarLink', $fonte, 'Sumiu o helper de copiar.');
        runnerAssertContains('window.isSecureContext', $fonte,
            'O copiar deveria conferir o contexto seguro antes de usar o clipboard.');
        runnerAssertContains('document.execCommand("copy")', $fonte,
            'Falta a alternativa de copia para http.');
    }, $summary);
}

/**
 * Cadastro de placas: a coluna da placa compartilhada nao pode derrubar a lista.
 *
 * O que aconteceu: o SELECT da grid passou a citar plac_tx_compartilhada e a
 * criacao da coluna ficou solta no corpo do arquivo, depois do include do
 * conecta.php — que nunca roda, porque o funcoes.php chama index() e da exit
 * de dentro desse include. Resultado: em banco sem a coluna a consulta morria
 * inteira e o cadastro mostrava zero placa.
 */
function runnerPlacaGridTests(array &$summary): void
{
    global $appDir;

    $cadastro = $appDir . '/cadastro_placa.php';
    $endpoints = $appDir . '/ws/endpoints.php';

    runnerRunCase('placa-grid', 'criar a coluna nao fica solta depois do include', function () use ($cadastro): void {
        $fonte = runnerReadFile($cadastro);

        $posFuncao = strpos($fonte, 'function placaTemColunaCompartilhada');
        runnerAssertTrue($posFuncao !== false,
            'Sumiu a funcao que confere/cria a coluna.');

        /* O ALTER tem de morar dentro da funcao. Solto no corpo do arquivo
           ele nunca executa: o include do conecta.php ja chama index() e sai. */
        $posAlter = strpos($fonte, 'ALTER TABLE placa ADD COLUMN plac_tx_compartilhada');
        runnerAssertTrue($posAlter !== false, 'Sumiu a criacao da coluna.');
        runnerAssertTrue($posAlter > $posFuncao,
            'O ALTER esta fora da funcao; ali ele nao roda.');
        runnerAssertSame(1, substr_count($fonte, 'ALTER TABLE placa ADD COLUMN plac_tx_compartilhada'),
            'Ha mais de um lugar criando a coluna.');

        /* Chamada solta no corpo do arquivo e codigo morto e engana quem le. */
        runnerAssertTrue(
            !runnerMatchesLinha($fonte, '/^\s{0,8}placaTemColunaCompartilhada\(\);\s*$/m'),
            'Ha chamada solta no corpo do arquivo, que nunca executa.'
        );
    }, $summary);

    runnerRunCase('placa-grid', 'a grid so cita a coluna depois de conferir', function () use ($cadastro): void {
        $fonte = runnerReadFile($cadastro);

        $posIf = strpos($fonte, 'if(placaTemColunaCompartilhada()){');
        runnerAssertTrue($posIf !== false,
            'A montagem da grid deveria conferir a coluna antes de cita-la.');

        /* A unica mencao a coluna no SELECT tem de estar depois da conferencia. */
        $posColuna = strpos($fonte, '"COMPARTILHADA" => "IF(plac_tx_compartilhada');
        runnerAssertTrue($posColuna !== false, 'Sumiu a coluna da grid.');
        runnerAssertTrue($posColuna > $posIf,
            'A coluna entra no SELECT sem conferir se existe no banco.');

        /* O formulario e o INSERT tambem. */
        runnerAssertSame(3, substr_count($fonte, 'if(placaTemColunaCompartilhada()){'),
            'Grid, formulario e gravacao deveriam conferir a coluna — um deles nao confere.');
    }, $summary);

    runnerRunCase('placa-grid', 'o /plates do app nao quebra sem a coluna', function () use ($endpoints): void {
        $fonte = runnerReadFile($endpoints);
        runnerAssertContains('$filtroCompartilhada', $fonte,
            'O /plates deveria montar o filtro so quando a coluna existe.');
        runnerAssertContains('WHERE {$filtroCompartilhada}(', $fonte,
            'O WHERE do /plates deveria usar o filtro condicional.');
        runnerAssertTrue(
            strpos($fonte, "WHERE p.plac_tx_compartilhada = 'sim'") === false,
            'O /plates ainda cita a coluna direto no WHERE.'
        );
    }, $summary);

    runnerRunCase('grid-coluna-expressao', 'coluna calculada nao perde as aspas ao achar o valor', function () use ($appDir): void {
        /* O chamado: na tela de feriados a coluna DATA aparecia vazia.

           O gridFields traz DATE_FORMAT(feri_tx_data, '%d/%m/%Y ') sem
           apelido, e o getTableInfo.php devolve a linha indexada por esse
           texto exato, aspas inclusive. O JS limpava as aspas antes de
           procurar a chave, nunca achava nada e imprimia celula vazia.

           Vale para todo grid com coluna calculada (celular, ferias,
           funcionario, parametro, placa...), nao so feriado. */
        $js = runnerReadFile(dirname($appDir) . '/contex20/js/grid_dinamico.js');

        runnerAssertContains('const campoSqlBase = (expr) => {', $js,
            'Sumiu o helper que resolve o nome da coluna.');

        /* Sem apelido e com parenteses: devolve o texto inteiro, porque as
           aspas fazem parte do nome da chave e tambem do SQL do ORDER BY. */
        runnerAssertMatches('/indexOf\(.\(.\) >= 0\)\{\s*return texto;/', $js,
            'Uma expressao com parenteses deveria sair do helper sem perder as aspas.');

        /* Os quatro lugares que leem a linha tem de usar o helper: tela, CSV,
           impressao e a coluna de ordenacao. Nenhum deles pode voltar a
           limpar as aspas por conta propria. */
        runnerAssertContains('const dbKey = campoSqlBase(fields[colLabel]);', $js,
            'As celulas do grid deveriam usar o helper.');
        runnerAssertContains('const dbField = campoSqlBase(window.tableConfig.fields[headerLabel]);', $js,
            'O CSV deveria usar o helper.');
        runnerAssertContains('dataArray[campoSqlBase(fields[colLabel])]', $js,
            'A impressao deveria usar o helper.');
        runnerAssertContains('camposBd[key] = campoSqlBase(camposBd[key]);', $js,
            'O ORDER BY deveria usar o helper.');

        /* A limpeza de aspas existe em dois pontos, os dois dentro do helper. */
        $aspas = "replace(/[" . chr(96) . chr(39) . chr(34) . "]/g, '')";
        runnerAssertTrue(substr_count($js, $aspas) === 2,
            'A limpeza de aspas deveria existir so dentro do campoSqlBase.');
    }, $summary);

    runnerRunCase('placa-grid', 'grid avisa na tela quando a consulta falha', function () use ($appDir): void {
        /* Antes o erro so ia para o console: a tela ficava vazia e parecia
           que nao havia registro, que foi o que atrasou achar este bug. */
        $js = runnerReadFile(dirname($appDir) . '/contex20/js/grid_dinamico.js');
        runnerAssertContains('Não foi possível carregar a lista.', $js,
            'A grid deveria mostrar o motivo quando a consulta falha.');
        runnerAssertContains('response.error', $js,
            'A grid deveria ler o campo error da resposta.');
    }, $summary);
}

function runnerMatchesLinha(string $texto, string $regex): bool
{
    return preg_match($regex, $texto) === 1;
}

/**
 * Dia abonado: a jornada prevista zera, e as horas trabalhadas sao 100%.
 *
 * O chamado: feriado com abono de 00:00 sobre uma jornada original de 07:20.
 * A jornada prevista virou 00:00 e mesmo assim as horas sairam a 50%.
 *
 * Causa: o campo jornadaPrevista do retorno e de TELA. Quando ha abono ou
 * ferias ele recebe o icone da justificativa grudado na frente e passa a valer
 * algo como "<a><i ...></i></a>&nbsp; 00:00". A decisao da faixa comparava
 * esse campo com a string "00:00", dava falso e mandava tudo para he50.
 */
function runnerAbonoFaixaTests(array &$summary): void
{
    global $appDir;

    runnerRunCase('abono-faixa', 'a faixa nao olha o campo de tela da jornada prevista', function () use ($appDir): void {
        $fonte = runnerReadFile($appDir . '/funcoes_ponto.php');

        runnerAssertContains('$jornadaPrevistaNum = $jornadaPrevista;', $fonte,
            'Sumiu o valor limpo da jornada prevista.');
        runnerAssertContains('if(($jornadaPrevistaNum == "00:00" || $ehDomingoFeriadoFacultativo)){', $fonte,
            'A decisao da faixa deveria comparar o valor limpo, nao o campo de tela.');

        /* O dia abonado tem de cair na faixa extraordinaria, nao na de 50%. */
        $posFaixa = strpos($fonte, 'if(($jornadaPrevistaNum == "00:00" || $ehDomingoFeriadoFacultativo)){');
        $trecho = substr($fonte, $posFaixa, 400);
        runnerAssertContains('$aRetorno["he100"] = $aRetorno["diffSaldo"];', $trecho,
            'Com jornada prevista 00:00 o saldo positivo e 100%.');
        runnerAssertContains('$aRetorno["he50"] = "00:00";', $trecho,
            'E nada deveria sobrar na faixa de 50%.');

        /* O campo de tela nunca mais pode ser comparado nem somado: o icone do
           abono viaja junto dele. */
        runnerAssertTrue(
            strpos($fonte, '$aRetorno["jornadaPrevista"] == "00:00"') === false,
            'Ainda ha comparacao com o campo de tela; o dia abonado volta a cair em he50.'
        );
        runnerAssertTrue(
            strpos($fonte, 'operarHorarios([$aRetorno["he100"], $aRetorno["jornadaPrevista"]]') === false,
            'Ainda ha conta somando o campo de tela, que pode vir com HTML.'
        );
    }, $summary);

    runnerRunCase('abono-faixa', 'ferias e facultativo tambem mantem o valor limpo', function () use ($appDir): void {
        $fonte = runnerReadFile($appDir . '/funcoes_ponto.php');

        /* Os tres pontos que reescrevem o campo de tela tem de atualizar o
           valor limpo junto, senao um deles volta a divergir. */
        runnerAssertContains('$aRetorno["jornadaPrevista"] = "00:00".$infoFerias;', $fonte,
            'Sumiu o tratamento de ferias.');
        runnerAssertSame(1, substr_count($fonte, '$jornadaPrevistaNum = "00:00";'),
            'Ferias deveria zerar tambem o valor limpo, uma vez.');
        runnerAssertContains('$jornadaPrevistaNum = strval($motorista["para_tx_jornadaDomingoFacultativo"]);', $fonte,
            'Domingo facultativo deveria atualizar o valor limpo.');
    }, $summary);

    runnerRunCase('abono-faixa', 'feriado com abono zera a jornada, e sem HTML', function (): void {
        runnerLoadAppCore();

        /* O caso do chamado, rodando de verdade: feriado com abono de 00:00
           sobre uma jornada de 07:20. */
        $prevista = calcularJornadaPrevista('07:20', true, '00:00');

        runnerAssertSame('00:00', $prevista,
            'Feriado com abono deveria zerar a jornada prevista.');
        runnerAssertSame($prevista, strip_tags($prevista),
            'O valor que decide a faixa nao pode vir com HTML: e nele que mora o 00:00.');
    }, $summary);

    runnerRunCase('abono-faixa', 'o icone do abono realmente suja o campo', function (): void {
        /* Guarda a premissa: se um dia o icone sair do campo, estes testes
           perdem o sentido e e melhor saber na hora. */
        $campoDeTela = "<a><i class='fa fa-info-circle'></i></a>&nbsp; 00:00";

        runnerAssertTrue($campoDeTela != "00:00",
            'Premissa do teste: o campo de tela nao e igual a "00:00".');
        runnerAssertTrue(strip_tags($campoDeTela) != "00:00",
            'Nem strip_tags resolve: sobra o &nbsp;, por isso existe o valor limpo.');
    }, $summary);
}

/**
 * Jornada iniciada em DSR ou feriado: todo o excedente a 100%.
 *
 * A faixa vem do dia em que a jornada COMEÇOU. Quem comeca a jornada no
 * descanso semanal ou no feriado e termina no dia seguinte tem toda a hora
 * excedente na faixa extraordinaria - inclusive a parte que caiu depois da
 * meia-noite, e mesmo que o dia seguinte seja dia de trabalho.
 *
 * Antes havia o contrario: um ajuste media a jornada depois da meia-noite e
 * passava essa parte para he50 sempre que o dia seguinte fosse escalado. O
 * total nunca mudava, so a faixa - e era justamente a faixa que saia errada.
 */
function runnerDsrViradaTests(array &$summary): void
{
    global $appDir;

    runnerRunCase('dsr-virada', 'o dia sem jornada prevista nao rebaixa faixa nenhuma', function () use ($appDir): void {
        $fonte = runnerReadFile($appDir . '/funcoes_ponto.php');

        $ini = strpos($fonte, 'if(($jornadaPrevistaNum == "00:00" || $ehDomingoFeriadoFacultativo)){');
        runnerAssertTrue($ini !== false, 'Sumiu o ramo do dia sem jornada prevista.');

        /* Fim do ramo: a primeira linha do ramo contrario, o do dia COM jornada
           prevista. Ancorar no "}else{" nao serve: ha outro no meio. */
        $fim = strpos($fonte, '$limiteDiarioHE = endossoMinutosOuNulo(', $ini);
        runnerAssertTrue($fim !== false && $fim > $ini, 'Nao achei o fim do ramo.');

        $ramo = substr($fonte, $ini, $fim - $ini);

        runnerAssertContains('$aRetorno["he100"] = $aRetorno["diffSaldo"];', $ramo,
            'O saldo positivo do dia sem jornada prevista e 100%.');

        /* As unicas duas escritas em he50 permitidas no ramo: o zero inicial e a
           troca de faixa configurada por dia da semana (sabado de folga a 50%
           pela CCT). Qualquer outra significa faixa rebaixada por conta propria. */
        preg_match_all('/\$aRetorno\["he50"\]\s*=\s*([^;]+);/', $ramo, $escritas);
        runnerAssertSame(
            ['"00:00"', 'operarHorarios([$aRetorno["he50"], $aRetorno["he100"]], "+")'],
            $escritas[1],
            'he50 no ramo do DSR/feriado so pode ser zerado ou receber a troca de faixa configurada.'
        );
    }, $summary);

    runnerRunCase('dsr-virada', 'feriado escalado so cai para a faixa comum sem a checkbox', function () use ($appDir): void {
        /* O rebaixamento do feriado escalado entrou em 04/02/2026 e continua
           valendo. A unica saida sem mexer em codigo e a checkbox de 28/04/2026:
           se o "!\$abonarFeriadoEscala" sair da conta, nao ha mais como pagar a
           faixa extraordinaria num feriado escalado. */
        $fonte = runnerReadFile($appDir . '/funcoes_ponto.php');

        runnerAssertContains('&& !$abonarFeriadoEscala);', $fonte,
            'A checkbox parou de desligar o rebaixamento do feriado escalado.');
        runnerAssertContains('|| (!empty($stringFeriado) && !$ignorarFeriadoEscala)', $fonte,
            'Sumiu a condicao de feriado aplicavel para o facultativo na escala.');

        /* A faixa sai da jornada prevista LIMPA. Comparar o campo de tela, que
           leva icone de abono grudado na frente, dava falso justamente no dia
           de feriado trabalhado, e as horas iam para 50%. Foi bug de verdade. */
        runnerAssertContains('$jornadaPrevistaNum = $jornadaPrevista;', $fonte,
            'O valor limpo da jornada prevista sumiu: a faixa volta a depender do campo com HTML.');
        runnerAssertContains('if(($jornadaPrevistaNum == "00:00" || $ehDomingoFeriadoFacultativo)){', $fonte,
            'A condicao da faixa extraordinaria mudou de forma.');
    }, $summary);

    runnerRunCase('dsr-virada', 'a checkbox do parametro diz em que faixa o feriado cai', function () use ($appDir): void {
        /* O rotulo falava em "abonar" e em "jornada prevista zerada" e nunca em
           faixa de pagamento. O efeito que interessa a quem configura e o
           percentual, e era justamente o que a tela nao dizia. */
        $fonte = runnerReadFile($appDir . '/cadastro_parametro.php');

        runnerAssertContains('Feriado trabalhado paga a faixa extraordinária', $fonte,
            'O rotulo da checkbox voltou a nao dizer em que faixa o feriado cai.');
        runnerAssertTrue(
            strpos($fonte, 'Abonar feriados automaticamente na escala') === false,
            'O rotulo antigo voltou: ele nao menciona faixa nenhuma.'
        );

        /* Os dois lados do interruptor precisam estar escritos: so "marcado"
           deixa o leitor adivinhando o que acontece ao desmarcar. */
        runnerAssertContains('feriado trabalhado paga a faixa extraordinária (100%)', $fonte,
            'Sumiu a explicacao do estado marcado.');
        runnerAssertContains('conta como dia normal de trabalho e paga a faixa comum (50%)', $fonte,
            'Sumiu a explicacao do estado desmarcado.');

        /* O desmarcado so faz sentido com o motivo: e a CCT que trata a escala
           como regime proprio. Sem isso a tela parece oferecer um desconto. */
        runnerAssertContains('CCT', $fonte,
            'A explicacao do desmarcado parou de dizer que o caso e de CCT.');

        /* O terceiro caso nao e obvio nem pela regra nem pelo rotulo: feriado
           que cai na folga do ciclo paga a extraordinaria dos dois lados do
           interruptor, e quem muda isso e o percentual do dia da escala. */
        runnerAssertContains('folga do ciclo paga a extraordinária', $fonte,
            'Sumiu o caso do feriado que cai em dia de folga.');

        /* Os dois rotulos de estado, sem depender de como estao formatados. */
        runnerAssertContains('<b>Marcado', $fonte, 'Sumiu o rotulo do estado marcado.');
        runnerAssertContains('<b>Desmarcado', $fonte, 'Sumiu o rotulo do estado desmarcado.');
    }, $summary);

    runnerRunCase('dsr-virada', 'a jornada depois da meia-noite nao muda de faixa sozinha', function () use ($appDir): void {
        $fonte = runnerReadFile($appDir . '/funcoes_ponto.php');

        /* Se alguem reintroduzir o ajuste, que falhe aqui com o motivo escrito. */
        foreach (['$horasPosMeiaNoite', '$proximoDiaEscalado', '$intervalosPosMeiaNoite'] as $resto) {
            runnerAssertTrue(strpos($fonte, $resto) === false,
                'Voltou o ajuste de virada de meia-noite (' . $resto . '): a jornada iniciada em'
                . ' DSR ou feriado deve ser 100% ate o fim, mesmo terminando em dia de trabalho.');
        }

        /* A troca de faixa por dia da semana continua, porque e configurada. */
        runnerAssertContains('diaSemanaFaixaComum($motorista, $cfgDiaSemana["perc"])', $fonte,
            'A faixa comum configurada por dia da semana nao deveria ter saido.');
    }, $summary);
}

/** Sessao dos endpoints centrais, widget do WhatsApp e exclusao de endosso. */
function runnerSessaoEndossoTests(array &$summary): void
{
    global $appDir;

    runnerRunCase('sessao-endpoints', 'consultas internas nao abrem sessao nem trocam o cookie', function () use ($appDir): void {
        $conecta = runnerReadFile($appDir . '/conecta.php');
        runnerAssertContains("defined('TECHPS_NO_SESSION') && TECHPS_NO_SESSION", $conecta,
            'conecta.php precisa respeitar a trava de endpoint sem sessao.');
        runnerAssertContains('$techpsSemSessao && !isset($_SESSION)', $conecta,
            'Sem sessao o conecta nao pode iniciar array de sessao.');
        runnerAssertContains('if(!$techpsSemSessao){', $conecta,
            'Sem sessao o conecta nao pode gravar last_activity.');

        foreach (['select2.php', 'select3.php', 'select.php', 'sendInfoToPost.php', 'server-side.php'] as $arquivo) {
            $src = runnerReadFile(dirname($appDir) . '/contex20/' . $arquivo);
            runnerAssertContains("define('TECHPS_NO_SESSION', true);", $src,
                "{$arquivo} precisa definir TECHPS_NO_SESSION antes do conecta.php.");
        }

        $gridConfig = runnerReadFile(dirname($appDir) . '/contex20/grid_config_controller.php');
        runnerAssertContains("ini_set('session.use_cookies', '0');", $gridConfig,
            'grid_config_controller nao pode enviar Set-Cookie de sessao.');
        runnerAssertContains('session_id($techpsSid);', $gridConfig,
            'grid_config_controller deve ler o id do cookie na mao em modo somente leitura.');
        runnerAssertContains('$interno = true;', $gridConfig,
            'grid_config_controller precisa manter $interno para o conecta.php.');
    }, $summary);

    runnerRunCase('sessao-widget', 'a API do widget nao troca o cookie de sessao', function () use ($appDir): void {
        $fonte = runnerReadFile($appDir . '/whatsapp/api.php');
        $posCookies = strpos($fonte, "ini_set('session.use_cookies', '0');");
        $posBoot = strpos($fonte, "require_once __DIR__ . '/bootstrap.php';");

        runnerAssertTrue($posCookies !== false,
            'A API do widget precisa desligar session.use_cookies para nunca mandar Set-Cookie.');
        runnerAssertTrue($posBoot !== false, 'Sumiu o include do bootstrap.php no whatsapp/api.php.');
        runnerAssertTrue($posCookies < $posBoot,
            'session.use_cookies tem de ser desligado antes do bootstrap/conecta.');
        runnerAssertContains('session_id($waSessaoId);', $fonte,
            'Com use_cookies=0 o id da sessao precisa ser lido do cookie na mao.');
        runnerAssertContains("ini_set('session.use_strict_mode', '1');", $fonte,
            'O strict mode continua ligado na API para nao aceitar id forjado.');
    }, $summary);

    runnerRunCase('sessao-widget', 'com o painel fechado o widget nao consulta nada', function () use ($appDir): void {
        $js = runnerReadFile($appDir . '/whatsapp/assets/widget.js');
        runnerAssertSame(1, preg_match_all('/setInterval\(carregarConversas/', $js),
            'A lista de conversas so pode ter um setInterval, dentro de abrirPainel().');

        $posAbrir = strpos($js, 'function abrirPainel()');
        $posFechar = strpos($js, 'function fecharPainel()');
        $posTimer = strpos($js, 'setInterval(carregarConversas');
        runnerAssertTrue($posAbrir !== false && $posFechar !== false, 'Sumiu abrirPainel/fecharPainel do widget.');
        runnerAssertTrue($posTimer > $posAbrir && $posTimer < $posFechar,
            'O setInterval da lista tem de ficar dentro de abrirPainel().');
        runnerAssertContains('if (timerLista) { clearInterval(timerLista); timerLista = null; }', $js,
            'fecharPainel precisa desligar o timer da lista.');
        runnerAssertContains('if (!aberto) return;', $js,
            'visibilitychange nao pode consultar com o painel fechado.');

        $widget = runnerReadFile($appDir . '/whatsapp/widget.php');
        runnerAssertContains('filemtime(__DIR__ . \'/assets/widget.js\')', $widget,
            'widget.php deve versionar o JS pelo filemtime para furar cache.');
        runnerAssertContains('widget.js?v=<?= wa_e($waVersaoJs) ?>', $widget,
            'A URL do widget.js deve usar a versao por filemtime.');
    }, $summary);

    runnerRunCase('endosso-exclusao', 'exclusao de endosso tem colunas, valida e confere o update', function () use ($appDir): void {
        $conecta = runnerReadFile($appDir . '/conecta.php');
        foreach (['endo_tx_dataExclusao' => 'DATETIME NULL',
                  'endo_tx_justificativaExclusao' => 'TEXT NULL',
                  'endo_nb_userExclusao' => 'INT NULL'] as $coluna => $definicao) {
            runnerAssertContains(
                "bancoGarantirColuna(\$conn, \"endosso\", \"{$coluna}\", \"{$definicao}\")",
                $conecta,
                "Migracao da coluna {$coluna} do endosso ausente."
            );
        }

        $endosso = runnerReadFile($appDir . '/cadastro_endosso.php');
        runnerAssertContains('function excluirEndosso(){', $endosso, 'Funcao excluirEndosso sumiu.');
        runnerAssertContains('mysqli_stmt_affected_rows($stmt)', $endosso,
            'excluirEndosso precisa conferir se o UPDATE afetou a linha.');
        runnerAssertContains('Endosso excluído com sucesso.', $endosso,
            'excluirEndosso deve informar sucesso apenas quando excluir.');
        runnerAssertContains('if($id <= 0){', $endosso,
            'excluirEndosso precisa validar o id numerico.');
        runnerAssertContains('AND endo_tx_status = \'ativo\'', $endosso,
            'excluirEndosso so pode inativar endosso ativo.');

        runnerAssertContains("$(document).on('click.endossoExclusao', '.search-remove'", $endosso,
            'O clique da exclusao deve usar delegacao de eventos.');
        runnerAssertContains("row.attr('data-row-id')", $endosso,
            'A exclusao deve ler o id do data-row-id da linha.');
        runnerAssertContains("Swal.showValidationMessage('Informe a justificativa'); return false;", $endosso,
            'Justificativa vazia precisa manter o SweetAlert aberto.');
        runnerAssertContains('const fd = new FormData(baseForm);', $endosso,
            'A exclusao deve copiar os filtros via FormData, sem clonar os selects do Select2.');
    }, $summary);
}

function runnerPrintSummary(array $summary, bool $jsonMode): void
{
    if ($jsonMode) {
        fwrite(STDOUT, json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n");
        return;
    }

    runnerPrintLine('');
    runnerPrintLine('Resumo final');
    runnerPrintLine('  Passou : ' . $summary['passed']);
    runnerPrintLine('  Falhou : ' . $summary['failed']);
    runnerPrintLine('  Pulou  : ' . $summary['skipped']);
}

runnerRequireDatabase(['DB_HOST', 'DB_USER', 'DB_PASSWORD', 'DB_NAME']);
runnerLoadAppCore();

if (isset($argumentos['endosso-runtime'])) {
    runnerLoadEndossoRuntime();
}

$summary = [
    'passed' => 0,
    'failed' => 0,
    'skipped' => 0,
    'tests' => [],
];

runnerPrintLine('Executando contratos de fonte...');
runnerRunCase('source-contracts', 'arquivos principais mantem contratos sensiveis', function (): void {
    runnerSourceContracts();
}, $summary);

/**
 * Ticket #74: RG de 11 digitos e data de cadastro do celular.
 *
 * Duas telas, duas coisas que nao tinham nada no codigo segurando: um
 * maxlength que nao batia com a mascara, e uma coluna do banco que era
 * gravada e nunca exibida.
 */
function runnerTicketsDezembroTests(array &$summary): void
{
    global $appDir;

    $raiz = dirname($appDir);

    runnerRunCase('ticket-rg', 'o RG aceita os 11 digitos da identidade nova', function () use ($raiz, $appDir): void {
        /* A Carteira de Identidade Nacional usa o numero do CPF: 11 digitos.
           A mascara antiga, '999.999.999', travava em 9 e nenhum maxlength
           resolvia isso sozinho. */
        $funcoes = runnerReadFile($raiz . '/contex20/funcoes.php');
        $inicio = strpos($funcoes, 'case "MASCARA_RG":');
        runnerAssertTrue($inicio !== false, 'Nao achei a MASCARA_RG.');
        $trecho = substr($funcoes, $inicio, 1400);

        runnerAssertContains("'999.999.999-99'", $trecho,
            'A mascara do RG nao aceita os 11 digitos da identidade nova.');
        runnerAssertContains("'999.999.999'", $trecho,
            'A mascara do RG deixou de aceitar o formato antigo, de 9 digitos.');
        runnerAssertTrue(
            strpos($trecho, 'numericInput: true') === false,
            'O numericInput voltou: ele preenche da direita para a esquerda e trava o campo numa mascara so.'
        );
    }, $summary);

    runnerRunCase('ticket-rg', 'o maxlength conta os pontos, nao os digitos', function () use ($appDir): void {
        /* '999.999.999-99' sao 14 caracteres na tela. Com maxlength 11 o campo
           cortaria em '999.999.999' e os 11 digitos nunca entrariam — e o erro
           seria invisivel, porque a mascara ja estaria certa. */
        foreach (['cadastro_funcionario.php', 'correcao_funcionario.php'] as $tela) {
            $src = runnerReadFile($appDir . '/' . $tela);
            $pos = strpos($src, '"MASCARA_RG"');
            runnerAssertTrue($pos !== false, "Nao achei o campo de RG em {$tela}.");
            $trecho = substr($src, $pos, 120);
            runnerAssertContains("maxlength='14'", $trecho,
                "O RG de {$tela} ficaria cortado antes dos 11 digitos.");
        }
    }, $summary);

    runnerRunCase('ticket-74', 'o grid de celulares mostra a data de cadastro', function () use ($appDir): void {
        /* A coluna celu_tx_dataCadastro ja era gravada no insert; faltava
           aparecer. */
        $src = runnerReadFile($appDir . '/cadastro_celular.php');
        runnerAssertContains('"CADASTRO"', $src, 'A coluna CADASTRO nao esta no grid.');
        runnerAssertContains('celu_tx_dataCadastro', $src, 'O grid nao le a data de cadastro.');
        runnerAssertContains("IFNULL(DATE_FORMAT(celu_tx_dataCadastro", $src,
            'Sem o IFNULL, registro antigo deixaria a celula vazia, que parece defeito.');

        /* E continua sendo gravada: mostrar coluna que ninguem preenche
           so troca um problema por outro. */
        runnerAssertContains('$novoCelular["celu_tx_dataCadastro"]', $src,
            'O insert deixou de gravar a data de cadastro.');
    }, $summary);
}

/**
 * Filtro de subsetor do espelho de ponto: marcar varios de uma vez.
 *
 * Era um combo de escolha unica. Quem precisava de dois subsetores rodava o
 * espelho duas vezes e juntava na mao. Virou o mesmo grupo de caixas de marcar
 * que Empresa e Funcionario ja usam no mesmo formulario.
 */
function runnerEspelhoSubsetorTests(array &$summary): void
{
    global $appDir;

    $espelho = $appDir . '/espelho_ponto.php';

    runnerRunCase('espelho-subsetor', 'o filtro marca varios, nao um por vez', function () use ($espelho): void {
        $src = runnerReadFile($espelho);

        runnerAssertTrue(
            strpos($src, 'combo_bd("!Subsetor"') === false,
            'O combo de escolha unica voltou: e ele que obriga a rodar um subsetor por vez.'
        );
        runnerAssertContains('renderFiltroCheckboxGroup(', $src, 'O filtro de subsetor nao usa o grupo de caixas.');

        /* O mesmo componente de Empresa e Funcionario, para o formulario nao
           ficar com dois jeitos de escolher a mesma coisa. */
        $pos = strpos($src, '"busca_subsetor",');
        runnerAssertTrue($pos !== false, 'Nao achei o filtro de subsetor na montagem dos campos.');
        $antes = substr($src, max(0, $pos - 400), 400);
        runnerAssertContains('renderFiltroCheckboxGroup(', $antes,
            'O subsetor nao esta sendo montado pelo grupo de caixas.');
    }, $summary);

    runnerRunCase('espelho-subsetor', 'o SQL aceita varios ids e descarta lixo', function () use ($espelho): void {
        $src = runnerReadFile($espelho);

        runnerAssertContains('enti_subSetor_id IN (', $src,
            'O filtro continua comparando com um id so.');
        runnerAssertTrue(
            strpos($src, 'enti_subSetor_id = ".intval($_POST["busca_subsetor"]') === false,
            'Voltou a comparacao com um unico subsetor.'
        );
        /* intval em cada item e descarte do que nao for positivo: e o que
           impede um "9 OR 1=1" vindo do POST de virar SQL. */
        runnerAssertContains("array_map('intval', normalizarFiltroArray(", $src,
            'Os ids do subsetor nao passam por intval: abriria injecao.');
    }, $summary);

    runnerRunCase('espelho-subsetor', 'uma consulta so decide e monta as opcoes', function () use ($espelho): void {
        /* Antes eram duas: um COUNT para saber se o filtro aparecia e, mais
           abaixo, a do proprio combo_bd para listar. */
        $src = runnerReadFile($espelho);
        runnerAssertContains('$subsetoresOpcoes', $src, 'As opcoes de subsetor nao sao mais montadas aqui.');
        runnerAssertContains('$hasSubsetor = count($subsetoresOpcoes);', $src,
            'A decisao de mostrar o filtro deveria sair da propria lista.');
        runnerAssertTrue(
            strpos($src, 'SELECT COUNT(*) AS c FROM sbgrupos_documentos') === false,
            'O COUNT separado voltou: sao duas consultas para a mesma coisa.'
        );
    }, $summary);
}

/**
 * Carimbo de tamanho fixo e barra sem CPF/RG/Data.
 *
 * Dava para encolher o carimbo ate os dados ficarem ilegiveis. E a barra tinha
 * tres botoes (CPF, RG, Data) repetindo o que o proprio carimbo ja traz.
 */
function runnerCarimboFixoTests(array &$summary): void
{
    global $appDir;

    $assinatura = $appDir . '/assinatura';

    runnerRunCase('carimbo', 'o tamanho do carimbo nao muda, nem pela tela nem pelo POST', function (): void {
        $tipos = assinaturaMarcas_tipos();
        runnerAssertTrue(!empty($tipos['carimbo']['tamanhoFixo']),
            'O carimbo voltou a ser redimensionavel.');

        /* Esconder a alca resolve para quem usa a tela. A regra tem de valer
           aqui tambem, que e por onde o dado entra de verdade. */
        $forcado = assinaturaMarcas_normalizarLista(json_encode([[
            'tipo' => 'carimbo', 'pagina' => 1, 'pos_x' => 0.1, 'pos_y' => 0.1,
            'larg' => 0.15, 'alt' => 0.03,
        ]]), 1);
        runnerAssertSame(1, count($forcado), 'A marca de carimbo nao sobreviveu a normalizacao.');
        runnerAssertSame($tipos['carimbo']['larg'], $forcado[0]['larg'],
            'A largura mandada pela tela nao foi substituida pela do tipo.');
        runnerAssertSame($tipos['carimbo']['alt'], $forcado[0]['alt'],
            'A altura mandada pela tela nao foi substituida pela do tipo.');
    }, $summary);

    runnerRunCase('carimbo', 'a alca some e o gesto de redimensionar fica bloqueado', function () use ($assinatura): void {
        $editor = runnerReadFile($assinatura . '/editor_marcas.js');
        runnerAssertContains('if (!t.fixo) {', $editor,
            'A alca voltou a ser criada para todo tipo, inclusive o carimbo.');
        runnerAssertContains('redimensionando && !(TIPOS[marca.tipo] || {}).fixo', $editor,
            'O gesto de redimensionar nao checa mais o tipo de tamanho fixo.');
    }, $summary);

    runnerRunCase('carimbo', 'tela e servidor concordam no tamanho do carimbo', function () use ($assinatura): void {
        /* Dois numeros em dois arquivos: discordando, a previa mostra um
           carimbo de um tamanho e o PDF sai de outro. */
        $tipos = assinaturaMarcas_tipos();
        $editor = runnerReadFile($assinatura . '/editor_marcas.js');
        $esperado = sprintf('larg: %s, alt: %s', $tipos['carimbo']['larg'], $tipos['carimbo']['alt']);
        runnerAssertContains($esperado, $editor,
            "O editor nao usa o tamanho do PHP ({$esperado}).");
    }, $summary);

    runnerRunCase('carimbo', 'a logo ocupa mais largura que antes', function () use ($assinatura): void {
        $fonte = runnerReadFile($assinatura . '/marcas_helper.php');
        runnerAssertContains('$maxW = $w * 0.38;', $fonte, 'A logo do carimbo voltou a ser menor.');

        $editor = runnerReadFile($assinatura . '/editor_marcas.js');
        runnerAssertContains('flex:0 0 38%', $editor,
            'A previa nao acompanha os 38% da logo: mostraria um carimbo diferente do PDF.');
    }, $summary);

    runnerRunCase('carimbo', 'o texto do carimbo encolhe em vez de ser achatado', function (): void {
        /* O Cell recebe stretch = 1 e comprimiria as letras na horizontal
           para caber. Com a logo maior sobra menos largura, entao isso passou
           a importar mais. */
        $conteudo = "Assinado eletronicamente\nPABLO DANTAS DA SILVA\n"
            . "CPF 123.456.789-00 RG 12.345.678\n14/12/2026 09:41:22\nProtocolo 7F3A-91BC-2D40";

        $medir = static function (string $conteudo): float {
            $falso = new class {
                public $corpo = 0.0;
                public $desenhado = 0.0;
                public function SetFont($f, $e = '', $c = 0) { $this->corpo = floatval($c); }
                public function GetStringWidth($s) { return strlen((string) $s) * $this->corpo * 0.48 / 2.834; }
                public function Cell($w, $h = 0, $t = '') { if ($this->desenhado == 0.0) { $this->desenhado = $this->corpo; } }
                public function __call($n, $a) { return null; }
            };
            $t = assinaturaMarcas_tipos()['carimbo'];
            assinaturaMarcas_desenharUma($falso, [
                'tipo' => 'carimbo', 'pagina' => 1, 'pos_x' => 0.02, 'pos_y' => 0.1,
                'larg' => $t['larg'], 'alt' => $t['alt'], 'rotacao' => 0,
                'conteudo' => $conteudo, 'fonte_texto' => 'arial',
            ], 210.0, 297.0, __DIR__);
            return $falso->desenhado;
        };

        $normal = $medir($conteudo);
        $comprido = $medir(str_replace('PABLO DANTAS DA SILVA',
            'PABLO DANTAS DA SILVA SOBRENOME MUITO COMPRIDO DE VERDADE', $conteudo));

        runnerAssertTrue($normal > 0, 'O carimbo nao chegou a ser escrito.');
        runnerAssertTrue($comprido < $normal,
            "Nome comprido deveria reduzir o corpo ({$normal} -> {$comprido}), nao achatar as letras.");
    }, $summary);

    runnerRunCase('carimbo', 'CPF e RG saem em linhas separadas', function (): void {
        /* Juntos passavam de 30 caracteres e eram a linha mais comprida do
           carimbo. Como o corpo encolhe ate a linha mais comprida caber, era
           essa linha que mandava na largura do carimbo inteiro. */
        $c = assinaturaMarcas_montarConteudos(
            'PABLO DANTAS DA SILVA', '123.456.789-00', '12.345.678',
            '14/12/2026 09:41:22', '7F3A-91BC-2D40'
        );
        $linhas = explode("\n", $c['carimbo']);

        runnerAssertTrue(in_array('CPF 123.456.789-00', $linhas, true),
            'O CPF nao esta numa linha so dele.');
        runnerAssertTrue(in_array('RG 12.345.678', $linhas, true),
            'O RG nao esta numa linha so dele.');

        $maior = 0;
        foreach ($linhas as $l) { $maior = max($maior, mb_strlen($l)); }
        runnerAssertTrue($maior <= 26,
            "A linha mais comprida do carimbo tem {$maior} caracteres; acima de 26 o carimbo volta a precisar ser largo.");

        /* A previa monta as linhas por conta propria, em JS. Divergindo no
           numero de linhas, a tela mostra um carimbo e o PDF sai com outro. */
        $editor = runnerReadFile(dirname(__DIR__) . '/assinatura/editor_marcas.js');
        runnerAssertTrue(
            strpos($editor, '"CPF " + (campo("cpf") || "—") + "  ·  RG "') === false,
            'A previa voltou a juntar CPF e RG na mesma linha; o PDF os separa.'
        );
        runnerAssertContains('+ "RG " + (campo("rg") || "—") + "\\n"', $editor,
            'A previa nao tem o RG em linha propria.');
    }, $summary);

    runnerRunCase('carimbo', 'a borda do carimbo encosta nos dados', function (): void {
        /* O pedido era esse: nada de carimbo largo com vazio a direita. O
           layout gasta quatro recuos (borda-logo, logo-filete, filete-texto,
           texto-borda); fora esses, a linha mais comprida tem de ocupar a
           largura toda. Sobrando bem mais que isso, alguem alargou o carimbo
           sem alargar o conteudo, e o vazio voltou. */
        $tipos = assinaturaMarcas_tipos();
        $t = $tipos['carimbo'];
        $c = assinaturaMarcas_montarConteudos(
            'PABLO DANTAS DA SILVA', '123.456.789-00', '12.345.678',
            '14/12/2026 09:41:22', '7F3A-91BC-2D40'
        );

        $falso = new class {
            public $corpo = 0.0;
            public $logo = 0.0;
            public $maior = 0.0;
            public function SetFont($f, $e = '', $c = 0) { $this->corpo = floatval($c); }
            public function GetStringWidth($s) { return strlen((string) $s) * $this->corpo * 0.48 / 2.834; }
            public function Cell($w, $h = 0, $t = '') { $this->maior = max($this->maior, $this->GetStringWidth($t)); }
            public function Image($f, $x, $y, $w, $h) { $this->logo = $w; }
            public function __call($n, $a) { return null; }
        };
        assinaturaMarcas_desenharUma($falso, [
            'tipo' => 'carimbo', 'pagina' => 1, 'pos_x' => 0.02, 'pos_y' => 0.1,
            'larg' => $t['larg'], 'alt' => $t['alt'], 'rotacao' => 0,
            'conteudo' => $c['carimbo'], 'fonte_texto' => 'arial',
        ], 210.0, 297.0, dirname(__DIR__) . '/assinatura');

        runnerAssertTrue($falso->logo > 0, 'A logo do carimbo nao foi desenhada.');
        runnerAssertTrue($falso->maior > 0, 'Nenhuma linha do carimbo foi escrita.');

        $larguraMm = $t['larg'] * 210.0;
        $sobra = $larguraMm - $falso->logo - $falso->maior;
        runnerAssertTrue($sobra <= 7.5, sprintf(
            'Sobram %.1f mm a direita dos dados; acima de 7.5 mm (os quatro recuos) o carimbo esta largo a toa.',
            $sobra
        ));
    }, $summary);

    runnerRunCase('carimbo', 'CPF, RG e Data sairam da barra das duas telas', function () use ($assinatura): void {
        foreach ([['assinar_via_link.php', 'data-marca'], ['nova_assinatura.php', 'data-posmarca']] as $par) {
            $src = runnerReadFile($assinatura . '/' . $par[0]);
            foreach (['cpf', 'rg', 'data'] as $tipo) {
                runnerAssertTrue(
                    strpos($src, $par[1] . '="' . $tipo . '"') === false,
                    "O botao {$tipo} voltou a barra de {$par[0]}."
                );
            }
            /* Os que ficam: o carimbo e o nome continuam oferecidos. */
            runnerAssertContains($par[1] . '="carimbo"', $src, "Sumiu o botao de carimbo de {$par[0]}.");
            runnerAssertContains($par[1] . '="nome"', $src, "Sumiu o botao de nome de {$par[0]}.");
        }
    }, $summary);

    runnerRunCase('carimbo', 'os tipos antigos continuam desenhando', function () use ($assinatura): void {
        /* Sair da barra e uma coisa; sumir do renderizador e outra. Documento
           ja criado tem marcas desses tipos gravadas, e sem a entrada o
           desenharUma devolveria "tipo desconhecido". */
        $tipos = assinaturaMarcas_tipos();
        foreach (['cpf', 'rg', 'data'] as $tipo) {
            runnerAssertTrue(isset($tipos[$tipo]),
                "O tipo {$tipo} saiu do marcas_helper.php: marca de documento antigo sumiria do PDF.");
        }
        $editor = runnerReadFile($assinatura . '/editor_marcas.js');
        foreach (['cpf:', 'rg:', 'data:'] as $chave) {
            runnerAssertContains($chave, $editor,
                "O tipo {$chave} saiu do editor: marca antiga sumiria da tela.");
        }
    }, $summary);
}

/**
 * Ordem de assinatura: as setinhas valem para todos os signatários.
 *
 * As setinhas só trocavam de lugar DENTRO do container de extras. O signatário
 * externo ficava fora dele, então "para cima" no primeiro extra não achava
 * vizinho e não fazia nada: não havia como pôr um interno para assinar antes do
 * externo. O recalcularOrdens ainda cravava ordemBase = 2 ou 3, o que impedia
 * um extra de ser 1º mesmo que subisse.
 */
function runnerOrdemSignatariosTests(array &$summary): void
{
    global $appDir;

    $assinatura = $appDir . '/assinatura';

    runnerRunCase('ordem', 'os tres tipos de bloco entram na mesma fila', function () use ($assinatura): void {
        /* Um mecanismo so. Blocos em filas separadas nao conseguem passar um
           na frente do outro, que era exatamente o problema. */
        $src = runnerReadFile($assinatura . '/nova_assinatura.php');

        runnerAssertContains('id="bloco_externo" class="border border-blue-100 rounded-xl p-4 bg-blue-50/40 signatario-ordenavel"', $src,
            'O bloco do signatario externo saiu da fila de ordenacao.');
        runnerAssertContains('id="bloco_responsavel" class="hidden border border-gray-200 rounded-xl p-4 bg-gray-50 signatario-ordenavel"', $src,
            'O bloco do responsavel interno saiu da fila de ordenacao.');
        runnerAssertContains('signatario-extra signatario-ordenavel', $src,
            'O bloco de signatario extra saiu da fila de ordenacao.');

        /* Tres pares de setinhas: externo, responsavel e o template do extra.
           Duas grafias: solta no HTML dos blocos fixos, e escapada dentro do
           template em string do extra. Contar so uma delas nao enxerga a
           outra, e o teste passaria com um bloco sem setinha. */
        $setas = substr_count($src, "moverSignatario(this, 'up')")
               + substr_count($src, "moverSignatario(this, \\'up\\')");
        runnerAssertTrue($setas >= 3,
            "So {$setas} blocos tem setinha para cima; os tres tipos precisam ter, senao algum fica preso no lugar.");
    }, $summary);

    runnerRunCase('ordem', 'a setinha olha o vizinho da fila, nao o do DOM', function () use ($assinatura): void {
        /* previousElementSibling caia no primeiro elemento anterior qualquer,
           que entre dois blocos ordenaveis pode nem ser um signatario. */
        $src = runnerReadFile($assinatura . '/nova_assinatura.php');

        runnerAssertContains('function blocosOrdenaveis()', $src,
            'Sumiu a funcao que monta a fila de signatarios.');
        runnerAssertContains("var alvo = (direcao === 'up') ? blocos[i - 1] : blocos[i + 1];", $src,
            'O mover voltou a procurar o vizinho fora da fila.');
        runnerAssertTrue(strpos($src, 'bloco.previousElementSibling') === false,
            'O mover voltou ao previousElementSibling: o extra nao alcanca o bloco externo.');

        /* Bloco escondido nao assina e nao pode ocupar lugar na fila. */
        runnerAssertContains("if (el.classList.contains('hidden')) { return; }", $src,
            'A fila voltou a contar bloco escondido, empurrando a ordem dos outros.');
    }, $summary);

    runnerRunCase('ordem', 'o extra nasce irmao dos blocos fixos', function () use ($assinatura): void {
        /* Preso dentro do container de extras, ele nunca alcancaria o externo. */
        $src = runnerReadFile($assinatura . '/nova_assinatura.php');

        runnerAssertContains("ancora.insertAdjacentHTML('beforebegin', html)", $src,
            'O signatario extra voltou a nascer dentro do container proprio.');
        runnerAssertTrue(
            strpos($src, "container.insertAdjacentHTML('beforeend', html);\n    recalcularOrdens();") === false,
            'O extra voltou a ser so anexado ao container, sem virar irmao dos blocos fixos.'
        );

        /* E os campos dele precisam ser reabilitados onde quer que estejam. */
        runnerAssertContains("document.querySelectorAll('.signatario-extra').forEach", $src,
            'Os campos dos extras sao procurados dentro do container de novo; fora dele, ficariam desabilitados.');
    }, $summary);

    runnerRunCase('ordem', 'a ordem sai da posicao, sem base cravada', function () use ($assinatura): void {
        $src = runnerReadFile($assinatura . '/nova_assinatura.php');

        runnerAssertTrue(strpos($src, 'ordemBase') === false,
            'Voltou a existir uma base de ordem cravada: com ela, extra nenhum chega a 1o.');
        runnerAssertContains('var nova  = i + 1;', $src,
            'A ordem nao sai mais da posicao na fila.');

        /* Ligar a governanca mete o responsavel na fila: sem recalcular, ele
           entra como 2o pelo valor do HTML e empata com um extra que ja era 2o. */
        runnerAssertContains("? 'Use as setinhas para definir quem assina primeiro.'", $src,
            'O subtitulo do modo governanca nao fala das setinhas.');
        $chamadas = substr_count($src, 'recalcularOrdens();');
        runnerAssertTrue($chamadas >= 4,
            "recalcularOrdens e chamado {$chamadas}x; faltando na troca de modo, dois signatarios ficam com a mesma ordem.");
    }, $summary);

    runnerRunCase('ordem', 'as marcas acompanham a pessoa, nao o numero', function () use ($assinatura): void {
        /* A marca guarda o NUMERO do signatario. Mudada a ordem sem remapear, um
           carimbo posto para quem era o 1o continuaria do 1o, que agora e outra
           pessoa, e a assinatura cairia no lugar errado. */
        $src = runnerReadFile($assinatura . '/nova_assinatura.php');
        runnerAssertContains('window.MarcasEditor.remapearDonos(mapa)', $src,
            'A mudanca de ordem nao reatribui o dono das marcas ja posicionadas.');

        /* O mapa precisa ser montado lendo tudo ANTES de escrever. */
        runnerAssertContains('var antigas = blocos.map(function (bloco) {', $src,
            'O mapa de ordens voltou a ser montado no mesmo laco que escreve: sai contaminado.');

        $editor = runnerReadFile($assinatura . '/editor_marcas.js');
        runnerAssertContains('remapearDonos: function (mapa)', $editor,
            'O editor nao expoe mais o remapearDonos.');
        /* Mesma armadilha do outro lado: com o mapa {1:2, 2:3} a marca do 1
           iria para 2 e, na vez do 2, para 3. */
        runnerAssertContains('var destinos = ST.marcas.map(function (m) {', $editor,
            'O remapearDonos voltou a escrever dentro do laco: marca remapeada seria remapeada de novo.');
        runnerAssertContains('pintar(m);', $editor,
            'O remapearDonos nao repinta: as marcas ficariam com a cor do dono antigo.');

        /* O seletor de dono vive dentro de uma IIFE; o recalculo e global. */
        runnerAssertContains('window.marcasRemontarSeletorDonos = montarSeletorDonos;', $src,
            'Sumiu a ponte que deixa o recalculo remontar o seletor de dono.');
        runnerAssertContains('if (window.marcasRemontarSeletorDonos) { window.marcasRemontarSeletorDonos(); }', $src,
            'O recalculo de ordem nao remonta o seletor de dono das marcas.');
    }, $summary);

    runnerRunCase('ordem', 'o servidor segue quem assina primeiro', function () use ($assinatura): void {
        $src = runnerReadFile($assinatura . '/processar_envio.php');

        /* $signatarios[0] e a POSICAO no formulario, nao a ordem. */
        runnerAssertContains('intval($sigCandidato["ordem"] ?? 0) < intval($primeiroSignatario["ordem"] ?? 0)', $src,
            'O cabecalho da solicitacao voltou a usar a posicao no array em vez da ordem.');
        runnerAssertContains("intval(\$a['ordem'] ?? 0) - intval(\$b['ordem'] ?? 0)", $src,
            'Os assinantes nao sao mais ordenados pelo campo ordem.');
    }, $summary);

    runnerRunCase('ordem', 'a setinha sem destino fica apagada', function () use ($assinatura): void {
        /* Uma setinha que nao tem para onde ir ficava identica a uma que
           funciona. O remetente clicava, nada acontecia, e concluia que a
           ordenacao estava quebrada -- foi exatamente a queixa recebida. */
        $src = runnerReadFile($assinatura . '/nova_assinatura.php');

        runnerAssertContains('function estadoDaSeta(btn, ativa) {', $src,
            'Sumiu o helper que liga e desliga a setinha.');
        runnerAssertContains("estadoDaSeta(bloco.querySelector('[data-mover=\"up\"]'),   i > 0);", $src,
            'A setinha de subir nao e mais apagada no primeiro da fila.');
        runnerAssertContains("estadoDaSeta(bloco.querySelector('[data-mover=\"down\"]'), i < blocos.length - 1);", $src,
            'A setinha de descer nao e mais apagada no ultimo da fila.');

        /* Desligar sem mudar o visual nao resolve nada: o botao continua com
           cara de clicavel, e era esse o engano. */
        runnerAssertContains("btn.classList.toggle('opacity-30', !ativa);", $src,
            'A setinha desligada voltou a parecer ligada.');
        runnerAssertContains("btn.classList.toggle('hover:text-blue-600', ativa);", $src,
            'A setinha desligada ainda azula no hover, fingindo que funciona.');

        /* O JS acha a setinha por data-mover; sem o atributo nos tres tipos de
           bloco, o estado so e aplicado em alguns deles. */
        $cima = substr_count($src, 'data-mover="up"') + substr_count($src, 'data-mover=\"up\"');
        runnerAssertTrue($cima >= 4,
            'Faltou data-mover="up" em algum bloco (achei ' . $cima . ' de 4: externo, responsavel, molde do extra e a busca do JS).');
    }, $summary);

    runnerRunCase('ordem', 'a tela diz que a ordem pode ser mudada', function () use ($assinatura): void {
        /* No envio simples a tela nao mencionava as setinhas em lugar nenhum:
           o recurso existia e ninguem achava. */
        $src = runnerReadFile($assinatura . '/nova_assinatura.php');

        runnerAssertContains("'Selecione o signatário ou preencha manualmente. Use as setinhas para definir quem assina primeiro.'", $src,
            'O envio simples voltou a nao avisar que da para mudar a ordem.');
        runnerAssertContains("'Use as setinhas para definir quem assina primeiro.'", $src,
            'A governanca parou de avisar que da para mudar a ordem.');

        /* Dois chevrons cinzas sem contorno nem rotulo nao se leem como
           controle de ordem. O rotulo precisa estar nos tres tipos de bloco. */
        $rotulo = substr_count($src, '>ordem</span>');
        runnerAssertTrue($rotulo >= 3,
            'Faltou o rotulo "ordem" ao lado das setinhas (achei ' . $rotulo . ' de 3).');
    }, $summary);

    runnerRunCase('ordem', 'o aviso nao cita um papel que pode nao ser o primeiro', function () use ($assinatura): void {
        /* Dizia "o responsavel so recebe apos o signatario externo assinar".
           Com as setinhas, isso mente metade das vezes. */
        $src = runnerReadFile($assinatura . '/nova_assinatura.php');
        runnerAssertTrue(
            strpos($src, 'O responsável só receberá o documento após o signatário externo assinar.') === false,
            'O aviso voltou a cravar quem assina primeiro.'
        );
        runnerAssertContains('Cada signatário só recebe o documento depois que o anterior assinar.', $src,
            'Sumiu o aviso que vale para qualquer ordem.');
    }, $summary);
}

/**
 * Cadastro de signatário externo: campos em branco e erro de SQL.
 *
 * Gravar o 2o signatário sem RG dava HTTP 500 em branco. Duas causas somadas.
 */
/**
 * Permissao das telas de Diarias.
 *
 * As tres telas do modulo nasceram fora do sistema de permissao: duas nao
 * conferiam nada (bastava estar logado) e a de parametros tinha uma trava fixa
 * de super administrador que ignorava o perfil - era ela que mandava o usuario
 * para a ../index.php, ou seja, para a Torre de Comando, mesmo com
 * "Parametros de Diarias" marcado em Permissoes de Usuario.
 */
/**
 * O menu promete o que a tela cumpre?
 *
 * O menu mostra um item quando perfil_menu_item tem perm_ver = 1 para aquele
 * menu_tx_path. Se a tela de destino conferir OUTRA coisa, marcar a permissao
 * nao garante acesso: a pessoa clica e e devolvida para a bem_vindo.php sem
 * nenhuma explicacao. Foi assim no assistente e nas conversas de treinamento.
 */
function runnerPermissaoMenuCoerenteTests(array &$summary): void
{
    global $appDir;

    runnerRunCase('permissao-menu', 'a tela confere o proprio caminho, nao o do vizinho', function () use ($appDir): void {
        /* Cada par: a tela, e o caminho que ela TEM de conferir - o mesmo que o
           menu oferece e que a tela de permissoes deixa marcar. */
        $pares = [
            '/treinamento/treinamento_chat_gestao.php' => '/treinamento/treinamento_chat_gestao.php',
            '/diarias/gestao_diarias.php'              => '/diarias/gestao_diarias.php',
            '/diarias/bases_diarias.php'               => '/diarias/bases_diarias.php',
            '/diarias/parametros_diarias.php'          => '/diarias/parametros_diarias.php',
        ];

        foreach ($pares as $tela => $path) {
            $src = runnerReadFile($appDir . $tela);
            runnerAssertContains("verificaPermissao('" . $path . "')", $src,
                "A tela {$tela} nao confere a permissao do proprio item do menu.");
        }

        /* O caso que deu o bug: as conversas de treinamento cobravam o item
           "Gerenciar Treinamentos". Se voltar, quem marcou so as conversas e
           barrado de novo. */
        $chat = runnerReadFile($appDir . '/treinamento/treinamento_chat_gestao.php');
        runnerAssertTrue(
            strpos($chat, "verificaPermissao('/treinamento/cadastro_treinamento.php')") === false,
            'As conversas de treinamento voltaram a cobrar a permissao de Gerenciar Treinamentos.'
        );
    }, $summary);

    runnerRunCase('permissao-menu', 'o item marcado no perfil vale mesmo com o flag do .env desligado', function () use ($appDir): void {
        $menu = runnerReadFile($appDir . '/menu_estrutura.php');

        /* Os dois modulos ligados por .env passam pelo mesmo portao, e o portao
           aceita TRES caminhos: super admin, flag do tenant, ou o item marcado
           no perfil. O terceiro e o que faltava: marcar a permissao e nao ter
           acesso e o defeito que isto conserta. */
        runnerAssertContains('$moduloLiberadoPorPerfil', $menu,
            'Sumiu o portao unico dos modulos ligados por .env.');
        runnerAssertContains('temPermissaoMenu($caminho)', $menu,
            'O menu voltou a ignorar o item marcado no perfil e so olhar o flag do .env.');
        runnerAssertContains('$moduloLiberadoPorPerfil("WHATSAPP_ENABLED"', $menu, 'O WhatsApp saiu do portao comum.');
        runnerAssertContains('$moduloLiberadoPorPerfil("ASSISTENTE_ENABLED"', $menu, 'O assistente saiu do portao comum.');

        /* Super Administrador nao tem perfil onde marcar, entao ve sempre. */
        runnerAssertContains('if ($ehSuperAdmin) { return true; }', $menu,
            'O Super Administrador deixou de ver os modulos ligados por .env.');

        /* A tela tem de concordar com o menu, senao volta o bounce silencioso
           para a bem_vindo.php. */
        $ia = runnerReadFile($appDir . '/assistente_virtual/lib/config.php');
        runnerAssertContains("temPermissaoMenu('/assistente_virtual/index.php')", $ia,
            'O portao da tela do assistente voltou a exigir o flag alem da permissao.');
    }, $summary);

    runnerRunCase('permissao-menu', 'as telas presas a /techps e /demo continuam presas', function () use ($appDir): void {
        /* Decisao do dono do produto: Comunicado, Gestao e Dashboard de Suporte
           sao telas da TechPS, nao do cliente. Nao entram na regra acima. */
        $menu = runnerReadFile($appDir . '/menu_estrutura.php');

        runnerAssertContains('$showComunicado = (strpos($path, "/techps") !== false)', $menu,
            'O Comunicado deixou de ser restrito ao dominio techps.');
        runnerAssertContains('strpos($path, "/techps") !== false || strpos($path, "/demo") !== false', $menu,
            'A Gestao/Dashboard de Suporte deixou de ser restrita a techps e demo.');
    }, $summary);
}

function runnerPermissaoDiariasTests(array &$summary): void
{
    global $appDir;

    $telas = [
        'gestao_diarias.php'     => '/diarias/gestao_diarias.php',
        'bases_diarias.php'      => '/diarias/bases_diarias.php',
        'parametros_diarias.php' => '/diarias/parametros_diarias.php',
    ];

    runnerRunCase('permissao-diarias', 'as tres telas de diarias conferem o perfil de acesso', function () use ($appDir, $telas): void {
        foreach ($telas as $arquivo => $path) {
            $src = runnerReadFile($appDir . '/diarias/' . $arquivo);

            /* O caminho tem de ser o MESMO que esta no menu_estrutura.php e na
               tabela menu_item: verificaPermissao compara menu_tx_path por
               igualdade exata, entao '/gestao_diarias.php' sem a pasta nao
               casa com nada e barraria todo mundo. */
            runnerAssertContains("verificaPermissao('" . $path . "')", $src,
                "A tela {$arquivo} parou de conferir a permissao do perfil.");
        }
    }, $summary);

    runnerRunCase('permissao-diarias', 'o caminho conferido e o mesmo que o menu cadastra', function () use ($appDir, $telas): void {
        $menu = runnerReadFile($appDir . '/menu_estrutura.php');
        foreach ($telas as $arquivo => $path) {
            runnerAssertContains('"' . $path . '"', $menu,
                "O menu nao oferece mais {$path}: a permissao gravada nunca casaria com a tela.");
        }
    }, $summary);

    runnerRunCase('permissao-diarias', 'parametros de diarias nao volta a travar em super admin', function () use ($appDir): void {
        $src = runnerReadFile($appDir . '/diarias/parametros_diarias.php');

        /* A trava antiga: conferia super admin e mandava para ../index.php.
           Se ela voltar, o perfil deixa de valer e o usuario cai na Torre. */
        runnerAssertTrue(
            strpos($src, 'Acesso restrito a super administradores') === false,
            'Voltou a trava fixa de super administrador na entrada da tela.'
        );
        runnerAssertTrue(
            strpos($src, 'header("Location: ../index.php")') === false,
            'Voltou o desvio para a ../index.php, que e o que leva a Torre de Comando.'
        );

        /* Mas a zeragem dos lancamentos NAO pode afrouxar junto: aquela apaga
           dados, e continua exigindo super admin, senha e a palavra ZERAR. */
        runnerAssertContains('function zerarLancamentosDiarias', $src, 'Sumiu a funcao de zerar lancamentos.');
        runnerAssertContains('Apenas super administrador pode zerar os lancamentos', $src,
            'A zeragem dos lancamentos deixou de exigir super administrador.');
        runnerAssertContains("'ZERAR'", $src, 'A zeragem perdeu a confirmacao digitada.');
        runnerAssertContains('diar_verificarSenhaUsuario', $src, 'A zeragem perdeu a confirmacao por senha.');
    }, $summary);
}

function runnerCadastroSignatarioTests(array &$summary): void
{
    global $appDir;

    $arquivo = $appDir . '/assinatura/cadastro_signatario.php';

    runnerRunCase('signatario', 'campo unico em branco grava NULL, nao string vazia', function () use ($arquivo): void {
        /* sign_tx_rg e sign_tx_email tem indice UNIQUE. Gravando '' o primeiro
           cadastro passa e o SEGUNDO sem RG bate em "Duplicate entry '' for key
           uk_rg". Num indice unico, NULL repete a vontade; '' nao.

           Conta as ocorrencias em vez de so procurar: sao DOIS caminhos de
           gravacao, o INSERT e o UPDATE, e consertar um so deixa o outro
           quebrado. */
        $src = runnerReadFile($arquivo);

        $rg = substr_count($src, '($rgEsc !== "" ? "\'$rgEsc\'" : "NULL")');
        runnerAssertTrue($rg >= 2,
            "O RG so vira NULL em {$rg} dos 2 caminhos de gravacao (INSERT e UPDATE); no outro, o 2o cadastro sem RG quebra.");

        $email = substr_count($src, '($emailEsc !== "" ? "\'$emailEsc\'" : "NULL")');
        runnerAssertTrue($email >= 2,
            "O e-mail so vira NULL em {$email} dos 2 caminhos de gravacao; no outro, o 2o cadastro sem e-mail quebra.");

        /* E as formas antigas, que gravavam a string vazia, nao podem voltar. */
        runnerAssertTrue(strpos($src, 'sign_tx_rg         = \'$rgEsc\'') === false,
            'O UPDATE voltou a gravar o RG como string vazia.');
        runnerAssertTrue(strpos($src, 'sign_tx_email      = \'$emailEsc\'') === false,
            'O UPDATE voltou a gravar o e-mail como string vazia.');
        runnerAssertTrue(strpos($src, '(\'$nomeEsc\', \'$rgEsc\',') === false,
            'O INSERT voltou a gravar o RG como string vazia.');
    }, $summary);

    runnerRunCase('signatario', 'erro de SQL vira mensagem na tela, nao HTTP 500', function () use ($arquivo): void {
        /* O conecta.php religa o MYSQLI_REPORT_ERROR no fim: mysqli_query que
           falha LANCA excecao em vez de devolver false. O "else" que lia o
           mysqli_error era codigo morto, e a tela virava um 500 em branco. */
        $src = runnerReadFile($arquivo);

        runnerAssertTrue(
            strpos($src, 'mysqli_error($conn)') === false,
            'Voltou a ler mysqli_error() num else que nunca roda: a falha de SQL vira HTTP 500 em branco.'
        );
        runnerAssertContains('} catch (Throwable $e) {', $src,
            'O gravar do signatario nao trata mais a excecao de SQL.');
        runnerAssertContains('signatarioRecadoDeErro($e)', $src,
            'A mensagem de erro do cadastro nao passa mais pelo tradutor.');
    }, $summary);

    runnerRunCase('signatario', 'duplicidade diz qual campo repetiu', function () use ($arquivo): void {
        /* Mensagem de banco nao serve para quem esta cadastrando. As tres de
           duplicidade sao as unicas que a pessoa resolve sozinha; o resto vai
           para o log em vez de aparecer cru na tela. */
        $src = runnerReadFile($arquivo);
        foreach (['uk_cpf' => 'CPF já cadastrado.',
                  'uk_rg' => 'RG já cadastrado.',
                  'uk_email' => 'E-mail já cadastrado.'] as $indice => $recado) {
            runnerAssertContains($indice, $src, "A duplicidade de {$indice} nao e mais reconhecida.");
            runnerAssertContains($recado, $src, "Sumiu a mensagem \"{$recado}\".");
        }
        runnerAssertContains('error_log("[cadastro_signatario] " . $bruto)', $src,
            'O erro desconhecido nao vai mais para o log: ninguem descobre o que houve.');
    }, $summary);
}

function runnerPeriodoEndossoTests(array &$summary): void
{
    global $appDir;
    require_once dirname($appDir) . '/contex20/periodo_endosso.php';

    runnerRunCase('periodo-endosso', 'periodo personalizado 26 a 25 usa o mes de fechamento como competencia', function (): void {
        $cfg = ['ativo' => true, 'dia_inicio' => 26, 'dia_fim' => 25];
        $p = periodoEndossoCalcular($cfg, '2026-01');
        runnerAssertSame('2025-12-26', $p['inicio'], 'Competencia 01/2026 comeca em 26/12/2025.');
        runnerAssertSame('2026-01-25', $p['fim'], 'Competencia 01/2026 termina em 25/01/2026.');
        $nov = periodoEndossoCalcular($cfg, '2026-11');
        runnerAssertSame('2026-10-26', $nov['inicio'], 'Competencia 11/2026 comeca em 26/10/2026.');
        runnerAssertSame('2026-11-25', $nov['fim'], 'Competencia 11/2026 termina em 25/11/2026.');
        runnerAssertSame([], periodoEndossoValidarConfig($cfg), '26 a 25 deve ser valido.');
        $p2 = periodoEndossoPorData($cfg, '2026-02-10');
        runnerAssertSame('2026-02-01', $p2['ref'] ?? null, 'Data no meio do periodo pertence a competencia do fechamento.');
        runnerAssertSame('2026-12', periodoEndossoReferenciaPadrao($cfg, '2026-12-28'), 'Ultima competencia fechada antes de 28/12.');
        runnerAssertSame('2026-11', periodoEndossoReferenciaPadrao($cfg, '2026-12-25'), 'No proprio dia do fim ainda nao fechou.');
    }, $summary);

    runnerRunCase('periodo-endosso', '1 a 31 equivale ao mes civil com ajuste de fevereiro', function (): void {
        $cfg = ['ativo' => true, 'dia_inicio' => 1, 'dia_fim' => 31];
        $p = periodoEndossoCalcular($cfg, '2026-02');
        runnerAssertSame('2026-02-01', $p['inicio'], 'Inicio do mes civil.');
        runnerAssertSame('2026-02-28', $p['fim'], 'Fim de fevereiro comum.');
        $bissexto = periodoEndossoCalcular($cfg, '2024-02');
        runnerAssertSame('2024-02-29', $bissexto['fim'], 'Fim de fevereiro bissexto.');
        runnerAssertSame([], periodoEndossoValidarConfig($cfg), '1 a 31 deve ser valido como mes civil.');
    }, $summary);

    runnerRunCase('periodo-endosso', '1 a 30 e 25 a 26 sao bloqueados com alerta', function (): void {
        $erros = periodoEndossoValidarConfig(['ativo' => true, 'dia_inicio' => 1, 'dia_fim' => 30]);
        runnerAssertTrue(!empty($erros) && strpos($erros[0], 'dia 31') !== false,
            '1 a 30 precisa alertar que deixa o dia 31 sem fechamento.');
        $erros2 = periodoEndossoValidarConfig(['ativo' => true, 'dia_inicio' => 25, 'dia_fim' => 26]);
        runnerAssertTrue(!empty($erros2) && strpos($erros2[0], 'nao pode ser maior') !== false,
            'Dia final maior que o inicial precisa bloquear a sobreposicao.');
    }, $summary);

    runnerRunCase('periodo-endosso', 'inicio de vigencia recorta a primeira competencia personalizada', function (): void {
        /* Empresa fechou outubro 01-31 e comeca o ciclo 26-25 em novembro:
           competencia 11/2026 vira 01/11 a 25/11 (transicao) e dezembro ja
           segue o ciclo normal 26/11 a 25/12. */
        $cfg = ['ativo' => true, 'dia_inicio' => 26, 'dia_fim' => 25, 'inicio_vigencia' => '2026-11-01'];
        runnerAssertSame([], periodoEndossoValidarConfig($cfg), 'Vigencia valida nao pode invalidar o ciclo.');
        $nov = periodoEndossoCalcular($cfg, '2026-11');
        runnerAssertSame('2026-11-01', $nov['inicio'], 'Primeira competencia comeca na vigencia.');
        runnerAssertSame('2026-11-25', $nov['fim'], 'Primeira competencia termina no dia de fechamento.');
        $dez = periodoEndossoCalcular($cfg, '2026-12');
        runnerAssertSame('2026-11-26', $dez['inicio'], 'Segunda competencia volta ao ciclo normal.');
        runnerAssertSame('2026-12-25', $dez['fim'], 'Fim da segunda competencia.');
        $out = periodoEndossoCalcular($cfg, '2026-10');
        runnerAssertTrue(!empty($out['erro']), 'Competencia anterior a vigencia deve ser recusada.');

        $cfgDez = ['ativo' => true, 'dia_inicio' => 26, 'dia_fim' => 25, 'inicio_vigencia' => '2026-12-01'];
        $dezm = periodoEndossoCalcular($cfgDez, '2026-12');
        runnerAssertSame('2026-12-01', $dezm['inicio'], 'Vigencia em 01/12 recorta dezembro em 01/12.');
        runnerAssertSame('2026-12-25', $dezm['fim'], 'Dezembro de transicao termina em 25/12.');
        $jan = periodoEndossoCalcular($cfgDez, '2027-01');
        runnerAssertSame('2026-12-26', $jan['inicio'], 'Janeiro seguinte ja e ciclo normal.');
        runnerAssertSame('2026-11', periodoEndossoPrimeiraCompetenciaFechavel($cfg, '2026-12-28'), 'Primeira competencia fechavel deve ser a transicao 11/2026.');
    }, $summary);

    runnerRunCase('periodo-endosso', 'periodo padrao usa mes civil e tambem aceita parcial', function () use ($appDir): void {
        $cfg = ['ativo' => false];
        $p = periodoEndossoCalcular($cfg, '2026-02');
        runnerAssertSame('2026-02-01', $p['inicio'], 'No periodo padrao o inicio e o dia 01.');
        runnerAssertSame('2026-02-28', $p['fim'], 'No periodo padrao o fim e o ultimo dia do mes.');
        runnerAssertTrue(empty($p['ativo']), 'Periodo padrao nao e personalizado.');
        runnerAssertSame([], periodoEndossoValidarConfig($cfg), 'Configuracao padrao e valida.');
        runnerAssertSame('2026-11', periodoEndossoReferenciaPadrao($cfg, '2026-12-29'),
            'No mes civil a ultima competencia fechavel antes de 29/12 e 11/2026.');
        runnerAssertSame('2026-12', periodoEndossoReferenciaPadrao($cfg, '2027-01-01'),
            'Em 01/01/2027 a ultima competencia fechavel e 12/2026.');
        $parcial = periodoEndossoClassificar([
            ['endo_tx_tipo' => 'parcial', 'endo_tx_status' => 'ativo', 'endo_tx_de' => '2026-12-01', 'endo_tx_ate' => '2026-12-10', 'endo_nb_id' => 1],
        ], $p);
        runnerAssertSame('EP', $parcial['status'], 'Parcial no mes civil e previa (EP).');

        $fonte = runnerReadFile($appDir . '/cadastro_endosso.php');
        runnerAssertContains('function endossoPeriodoPeriodoPost(', $fonte,
            'O cadastro precisa resolver tanto o periodo personalizado quanto o mes civil.');
        runnerAssertContains('$periodo = endossoPeriodoPeriodoPost($configPeriodo);', $fonte,
            'O fluxo padrao deve usar o mesmo cadastro/parcial do periodo personalizado.');
    }, $summary);

    runnerRunCase('periodo-endosso', 'classificacao distingue parcial, final e antecipado', function (): void {
        $cfg = ['ativo' => true, 'dia_inicio' => 26, 'dia_fim' => 25];
        $p = periodoEndossoCalcular($cfg, '2026-02');
        $parcial = periodoEndossoClassificar([
            ['endo_tx_tipo' => 'parcial', 'endo_tx_status' => 'ativo', 'endo_tx_de' => '2026-01-26', 'endo_tx_ate' => '2026-02-10', 'endo_nb_id' => 1],
        ], $p);
        runnerAssertSame('EP', $parcial['status'], 'So parcial = EP.');
        $final = periodoEndossoClassificar([
            ['endo_tx_tipo' => 'final', 'endo_tx_status' => 'ativo', 'endo_tx_de' => '2026-01-26', 'endo_tx_ate' => '2026-02-15', 'endo_tx_periodoFim' => '2026-02-25', 'endo_nb_id' => 2],
            ['endo_tx_tipo' => 'parcial', 'endo_tx_status' => 'ativo', 'endo_tx_de' => '2026-01-26', 'endo_tx_ate' => '2026-02-10', 'endo_nb_id' => 1, 'endo_nb_consolidadoEm' => 2],
        ], $p);
        runnerAssertSame('E', $final['status'], 'Final = E.');
        runnerAssertTrue($final['antecipado'], 'Final antes do fim configurado e antecipado.');
        runnerAssertSame('2026-02-01', periodoEndossoInicioEfetivo($p, '2026-02-01'), 'Admissao limita inicio efetivo.');
    }, $summary);

    runnerRunCase('periodo-endosso', 'previa soma horas sem tocar em saldoAnterior', function (): void {
        $r = periodoEndossoSomarPrevia(
            ['saldoAnterior' => '10:00', 'diffSaldo' => '01:00', 'he50' => '02:00', 'he50APagar' => '00:00'],
            ['saldoAnterior' => '10:00', 'diffSaldo' => '02:00', 'he50' => '03:00', 'he50APagar' => '00:00']
        );
        runnerAssertSame('10:00', $r['saldoAnterior'], 'Saldo anterior nao pode ser somado.');
        runnerAssertSame('03:00', $r['diffSaldo'], 'Saldo do periodo soma.');
        runnerAssertSame('05:00', $r['he50'], 'Horas 50 somam.');
    }, $summary);

    runnerRunCase('periodo-endosso', 'legenda do relatorio do painel segue o periodo personalizado', function () use ($appDir): void {
        $cfg = [
            'empr_tx_periodoAtivo' => 'sim',
            'empr_nb_periodoDiaInicio' => 26,
            'empr_nb_periodoDiaFim' => 25,
            'empr_dt_inicioPeriodoPersonalizado' => '2026-09-01',
        ];
        $dez = periodoEndossoIntervaloRelatorio($cfg, '2026-12');
        runnerAssertSame('2026-11-26', $dez['inicio'], 'Competencia 12/2026 personalizada comeca em 26/11/2026.');
        runnerAssertSame('2026-12-25', $dez['fim'], 'Competencia 12/2026 personalizada termina em 25/12/2026.');
        runnerAssertTrue($dez['ativo'], 'Periodo personalizado deve ser sinalizado como ativo.');

        $jan = periodoEndossoIntervaloRelatorio($cfg, '2027-01');
        runnerAssertSame('2026-12-26', $jan['inicio'], 'Competencia 01/2027 personalizada comeca em 26/12/2026.');
        runnerAssertSame('2027-01-25', $jan['fim'], 'Competencia 01/2027 personalizada termina em 25/01/2027.');

        $default = periodoEndossoIntervaloRelatorio(['ativo' => false], '2026-12');
        runnerAssertSame('2026-12-01', $default['inicio'], 'Sem periodo personalizado a legenda usa o mes civil.');
        runnerAssertSame('2026-12-31', $default['fim'], 'Sem periodo personalizado o fim e o ultimo dia do mes.');
        runnerAssertTrue(!$default['ativo'], 'Mes civil nao pode ser marcado como personalizado.');

        $funcoesPaineis = runnerReadFile($appDir . '/paineis/funcoes_paineis.php');
        runnerAssertContains('periodoEndossoPeriodoRelatorio(', $funcoesPaineis,
            'O relatorio do painel de endosso deve gravar o periodo personalizado da empresa.');
        $painelEndosso = runnerReadFile($appDir . '/paineis/endosso.php');
        runnerAssertContains('periodoEndossoPeriodoRelatorio(', $painelEndosso,
            'O painel de endosso deve exibir o periodo personalizado da empresa.');
        $exportPaineis = runnerReadFile($appDir . '/paineis/export_paineis.php');
        runnerAssertContains('periodoEndossoPeriodoRelatorio(', $exportPaineis,
            'A exportacao do painel de endosso deve usar o periodo personalizado da empresa.');
    }, $summary);

    runnerRunCase('periodo-endosso', 'legenda do painel de saldo segue o periodo configurado da empresa', function () use ($appDir): void {
        $painelSaldo = runnerReadFile($appDir . '/paineis/saldo.php');
        runnerAssertContains('periodoLegendaSaldoEmpresa(', $painelSaldo,
            'O painel de saldo deve exibir o periodo conforme a configuracao da empresa.');
        runnerAssertTrue(strpos($painelSaldo, 'periodoFechamentoEmpresaCompetencia(') === false,
            'A legenda do painel de saldo nao pode depender de como a competencia foi endossada.');
        runnerAssertContains('$periodoRelatorioCfgFallback', $painelSaldo,
            'A legenda do painel de saldo deve aplicar o periodo da empresa no filtro.');
        runnerAssertContains('$periodoRelatorioCfg', $painelSaldo,
            'A legenda do modo detalhe deve aplicar o periodo da empresa.');

        $funcoesPaineis = runnerReadFile($appDir . '/paineis/funcoes_paineis.php');
        $inicioSaldo = strpos($funcoesPaineis, 'function criar_relatorio_saldo()');
        $fimSaldo = strpos($funcoesPaineis, 'function criar_relatorio_endosso()');
        runnerAssertTrue($inicioSaldo !== false && $fimSaldo !== false && $fimSaldo > $inicioSaldo,
            'Nao foi possivel localizar o gerador do relatorio de saldo.');
        $geradorSaldo = substr($funcoesPaineis, $inicioSaldo, $fimSaldo - $inicioSaldo);
        runnerAssertContains('periodoLegendaSaldoEmpresa(', $geradorSaldo,
            'O relatorio de saldo deve gravar o periodo conforme a configuracao da empresa.');
        runnerAssertTrue(strpos($geradorSaldo, 'periodoFechamentoEmpresaCompetencia(') === false,
            'O periodo gravado no relatorio de saldo nao pode depender do endosso.');

        $exportSaldo = runnerReadFile($appDir . '/paineis/export_paineis.php');
        runnerAssertContains('periodoLegendaSaldoEmpresa(', $exportSaldo,
            'A exportacao do painel de saldo deve usar o mesmo periodo do painel.');
    }, $summary);

    runnerRunCase('periodo-endosso', 'legenda do painel de saldo escolhe personalizado ou mes civil padrao', function () use ($appDir): void {
        require_once $appDir . '/paineis/funcoes_paineis.php';

        $cfg = ['ativo' => true, 'dia_inicio' => 26, 'dia_fim' => 25];
        $dez = periodoLegendaSaldoComConfig($cfg, '2026-12', '2026-12-30');
        runnerAssertSame('2026-11-26', $dez['inicio'], 'Periodo personalizado ativo comeca em 26/11.');
        runnerAssertSame('2026-12-25', $dez['fim'], 'Periodo personalizado ativo termina em 25/12.');
        runnerAssertTrue(!empty($dez['personalizado']), 'Periodo personalizado deve ser sinalizado.');

        $cfgVig = ['ativo' => true, 'dia_inicio' => 26, 'dia_fim' => 25, 'inicio_vigencia' => '2026-09-01'];
        $ago = periodoLegendaSaldoComConfig($cfgVig, '2026-08', '2026-12-30');
        runnerAssertSame('2026-08-01', $ago['inicio'], 'Antes da vigencia a legenda usa o mes civil.');
        runnerAssertSame('2026-08-31', $ago['fim'], 'Antes da vigencia o fim e o ultimo dia do mes civil.');
        runnerAssertTrue(empty($ago['personalizado']), 'Antes da vigencia nao e personalizado.');

        $padrao = periodoLegendaSaldoComConfig(['ativo' => false], '2026-12', '2026-12-30');
        runnerAssertSame('2026-12-01', $padrao['inicio'], 'Sem periodo personalizado a legenda usa o dia 01.');
        runnerAssertSame('2026-12-30', $padrao['fim'], 'No mes atual o padrao civil limita o fim a hoje.');
        runnerAssertTrue(empty($padrao['personalizado']), 'Mes civil padrao nao e personalizado.');

        $passado = periodoLegendaSaldoComConfig(['ativo' => false], '2026-11', '2026-12-30');
        runnerAssertSame('2026-11-30', $passado['fim'], 'Mes civil passado vai ate o ultimo dia.');

        $viaEmpresa = periodoLegendaSaldoEmpresa(0, '2026-12');
        runnerAssertSame('2026-12-01', $viaEmpresa['inicio'], 'Sem empresa valida a legenda cai no mes civil padrao.');
    }, $summary);

    runnerRunCase('periodo-endosso', 'painel de saldo mostra os totais da previa no endosso parcial', function () use ($appDir): void {
        $funcoesPaineis = runnerReadFile($appDir . '/paineis/funcoes_paineis.php');
        $inicioSaldo = strpos($funcoesPaineis, 'function criar_relatorio_saldo()');
        $fimSaldo = strpos($funcoesPaineis, 'function criar_relatorio_endosso()');
        runnerAssertTrue($inicioSaldo !== false && $fimSaldo !== false && $fimSaldo > $inicioSaldo,
            'Nao foi possivel localizar o gerador do relatorio de saldo.');
        $geradorSaldo = substr($funcoesPaineis, $inicioSaldo, $fimSaldo - $inicioSaldo);
        runnerAssertTrue(strpos($geradorSaldo, '$statusEndosso === "E" && !empty($montadoSaldo["totalResumo"])') === false,
            'O endosso parcial (EP) tambem deve usar o totalResumo da previa no painel de saldo.');
        runnerAssertContains('if(!empty($montadoSaldo["totalResumo"])){', $geradorSaldo,
            'O painel de saldo deve preencher os totais para endosso final e parcial.');
    }, $summary);

    runnerRunCase('periodo-endosso', 'detalhes do endosso mostram a tabela de resumo e parciais podem ser excluidos em lote', function () use ($appDir): void {
        $fonte = runnerReadFile($appDir . '/cadastro_endosso.php');
        runnerAssertContains('function endossoResumoLinhaHtml(', $fonte,
            'A linha da tabela de resumo do endosso deve ser compartilhada entre cadastro e detalhes.');
        runnerAssertContains('periodoEndossoLinhaComCsv($a_mod)', $fonte,
            'A pagina de detalhes deve ler o totalResumo salvo no arquivo do endosso.');
        runnerAssertContains('function excluirParciaisCompetencia(', $fonte,
            'O cadastro de endosso deve permitir excluir os parciais da competencia em lote.');
        runnerAssertContains('abrirExclusaoParciaisCompetencia()', $fonte,
            'A tela deve oferecer a acao de excluir parciais da competencia.');
        runnerAssertContains('"periodo_ref" => "DATE_FORMAT(endosso.endo_tx_mes, \'%Y-%m\')"', $fonte,
            'A competencia selecionada na tela deve filtrar a lista de endossos.');
        runnerAssertContains("endo_tx_tipo = 'parcial'", $fonte,
            'A exclusao em lote deve atingir somente endossos parciais.');
    }, $summary);

    runnerRunCase('periodo-endosso', 'nao conformidade juridica segue o periodo personalizado e limita a ontem', function () use ($appDir): void {
        require_once $appDir . '/paineis/funcoes_paineis.php';

        $passado = periodoRelatorioNaoConformidade(0, '2020-02');
        runnerAssertSame('2020-02-01', $passado['inicio']->format('Y-m-d'), 'Sem personalizacao o inicio e o dia 01 do mes.');
        runnerAssertSame('2020-02-29', $passado['fim']->format('Y-m-d'), 'Mes passado vai ate o ultimo dia do mes.');
        runnerAssertTrue(empty($passado['ativo']), 'Mes civil nao e periodo personalizado.');

        $hoje = new DateTime();
        $ontem = (clone $hoje)->modify('-1 day')->format('Y-m-d');
        $mesAtual = $hoje->format('Y-m');
        $atual = periodoRelatorioNaoConformidade(0, $mesAtual);
        runnerAssertSame($ontem, $atual['fim']->format('Y-m-d'), 'O mes atual nao pode apurar o dia de hoje.');

        runnerAssertSame(30, contarDiasPeriodoRelatorio('26/11/2026', '25/12/2026'), 'Periodo 26/11 a 25/12 tem 30 dias.');
        runnerAssertSame(8, contarDiasPeriodoRelatorio('01/12/2026', '08/12/2026'), 'Periodo 01/12 a 08/12 tem 8 dias.');
        runnerAssertSame(28, contarDiasPeriodoRelatorio('', '', '2026-02'), 'Sem datas, usa os dias do mes civil.');

        $gerador = runnerReadFile($appDir . '/paineis/funcoes_paineis.php');
        runnerAssertContains('periodoRelatorioNaoConformidade($idEmpresa, $_POST["busca_dataMes"])', $gerador,
            'O gerador da NC juridica deve usar o periodo personalizado da empresa.');
        runnerAssertContains('contarDiasPeriodoRelatorio(', $gerador,
            'Os calculos percentuais da NC juridica devem usar os dias do periodo do relatorio.');
        $painelNc = runnerReadFile($appDir . '/paineis/nc_juridica.php');
        runnerAssertContains('periodoRelatorioNaoConformidade(', $painelNc,
            'A legenda do painel de NC juridica deve usar o periodo personalizado da empresa.');
        runnerAssertContains('contarDiasPeriodoRelatorio(', $painelNc,
            'O painel de NC juridica deve calcular os denominadores pelos dias do periodo.');
        $exportNc = runnerReadFile($appDir . '/paineis/export_paineis.php');
        runnerAssertContains('periodoRelatorioNaoConformidade(', $exportNc,
            'A exportacao da NC juridica deve exibir o periodo personalizado da empresa.');
        runnerAssertContains('contarDiasPeriodoRelatorio(', $exportNc,
            'A exportacao da NC juridica deve usar os dias do periodo do relatorio.');
    }, $summary);

    runnerRunCase('periodo-endosso', 'espelho tem filtro de competencia sem perder o periodo manual', function () use ($appDir): void {
        $espelho = runnerReadFile($appDir . '/espelho_ponto.php');
        runnerAssertContains('function espelhoPeriodoCompetencia(', $espelho,
            'O espelho deve resolver o periodo da competencia pela forma de fechamento da empresa.');
        runnerAssertContains('"busca_competencia"', $espelho,
            'O espelho deve oferecer o campo de competencia.');
        runnerAssertContains('echo campo_hidden("periodo_manual", "");', $espelho,
            'O espelho deve manter o periodo manual separado da competencia.');
        runnerAssertContains('MASCARA_PERIODO_MES_ATUAL', $espelho,
            'O campo de periodo especifico deve continuar disponivel no espelho.');
        runnerAssertContains('periodoFechamentoEmpresaCompetencia(', runnerReadFile(dirname($appDir) . '/contex20/periodo_endosso.php'),
            'A resolucao do periodo por competencia deve considerar como o mes foi fechado.');
    }, $summary);

    runnerRunCase('periodo-endosso', 'intervalo antes da vigencia permanece no mes civil', function (): void {
        $cfg = [
            'ativo' => true,
            'dia_inicio' => 26,
            'dia_fim' => 25,
            'inicio_vigencia' => '2026-09-01',
        ];
        $ago = periodoEndossoIntervaloRelatorio($cfg, '2026-08');
        runnerAssertSame('2026-08-01', $ago['inicio'], 'Competencia anterior a vigencia deve usar o dia 01.');
        runnerAssertSame('2026-08-31', $ago['fim'], 'Competencia anterior a vigencia deve terminar no fim do mes civil.');
        runnerAssertTrue(empty($ago['ativo']), 'Antes da vigencia o periodo nao e personalizado.');

        $set = periodoEndossoIntervaloRelatorio($cfg, '2026-09');
        runnerAssertSame('2026-09-01', $set['inicio'], 'A primeira competencia personalizada comeca na vigencia.');
        runnerAssertSame('2026-09-25', $set['fim'], 'A primeira competencia personalizada termina no dia de fechamento.');
        runnerAssertTrue(!empty($set['ativo']), 'A competencia da vigencia ja usa o periodo personalizado.');

        $dez = periodoEndossoIntervaloRelatorio($cfg, '2026-12');
        runnerAssertSame('2026-11-26', $dez['inicio'], 'Competencia 12/2026 segue o ciclo personalizado.');
        runnerAssertSame('2026-12-25', $dez['fim'], 'Fim do ciclo personalizado de 12/2026.');
    }, $summary);

    runnerRunCase('periodo-endosso', 'consulta de endosso so lista funcionario a partir da admissao', function () use ($appDir): void {
        $endosso = runnerReadFile($appDir . '/endosso.php');
        runnerAssertContains('function endosso_cond_admissao(', $endosso,
            'Falta a condicao de admissao da consulta de endosso.');
        runnerAssertContains('$condAdmissao = endosso_cond_admissao($empresaId, strval($_POST["busca_data"]));', $endosso,
            'A lista de funcionarios da busca deve aplicar o filtro de admissao.');
        runnerAssertContains('$condAdmissaoCombo = endosso_cond_admissao(', $endosso,
            'O combo de funcionarios deve aplicar o filtro de admissao.');
        $html = runnerReadFile($appDir . '/html/endosso_html.php');
        runnerAssertContains('enti_tx_admissao IS NULL OR enti_tx_admissao <= "', $html,
            'O combo recriado via JS deve aplicar o filtro de admissao.');
    }, $summary);

    runnerRunCase('espelho-proprio', 'saldo usa o periodo completo mesmo com janela de 48 horas', function () use ($appDir): void {
        $espelho = runnerReadFile($appDir . '/espelho_ponto.php');
        runnerAssertContains('function espelhoPeriodoSaldoProprio(', $espelho,
            'O saldo do proprio espelho deve resolver o periodo efetivo da empresa.');
        runnerAssertContains('periodoEndossoPorData($cfgPeriodo, $hoje)', $espelho,
            'O periodo do saldo deve localizar o ciclo que contem o dia de hoje.');
        runnerAssertContains('$periodo = espelhoPeriodoSaldoProprio($motorista);', $espelho,
            'O modo mes competencia tambem deve usar o periodo efetivo da empresa.');
        runnerAssertContains('function espelhoCalcularLinhasMotorista(', $espelho,
            'O calculo das linhas deve poder ser reutilizado para o periodo do saldo.');
        runnerAssertContains('espelhoCalcularLinhasMotorista($motorista, $rotulosMotorista, $periodoSaldoInicio, $periodoSaldoFim, $modoProprio)', $espelho,
            'No modo proprio o saldo deve ser calculado no periodo efetivo, nao apenas na janela visivel.');
        runnerAssertContains('$totalResumoSaldo', $espelho,
            'O painel de saldos deve usar o total do periodo.');
        runnerAssertContains('" AND endo_tx_ate < \'".$periodoSaldoInicio->format("Y-m-d")."\'"', $espelho,
            'O saldo anterior deve ser buscado antes do inicio do periodo do saldo.');
        runnerAssertContains('Saldos do per', $espelho,
            'O espelho deve informar o periodo usado no saldo quando a janela visivel for menor.');
    }, $summary);

    runnerRunCase('gamificacao-periodo', 'fontes usam o periodo personalizado da empresa quando vigente', function () use ($appDir): void {
        require_once $appDir . '/gamificacao/lib/helpers.php';
        require_once $appDir . '/gamificacao/lib/fontes.php';

        $civil = gam_fonte_intervalo('2026-12');
        runnerAssertSame('2026-12-01 00:00:00', $civil['inicio'], 'Sem empresa, o intervalo fica no mes civil.');
        runnerAssertSame('2026-12-31 23:59:59', $civil['fim'], 'Fim do mes civil sem empresa.');

        $periodo = gam_fonte_intervalo_empresa(0, '2026-12');
        runnerAssertSame('2026-12-01', $periodo['inicio'], 'Empresa 0 usa o mes civil.');
        runnerAssertSame('2026-12-31', $periodo['fim'], 'Fim do mes civil para empresa 0.');
        runnerAssertSame('civil', $periodo['origem'], 'Origem civil.');

        $fontes = runnerReadFile($appDir . '/gamificacao/lib/fontes.php');
        runnerAssertContains('periodoFechamentoEmpresaCompetencia(', $fontes,
            'As fontes devem respeitar como a competencia foi fechada.');
        runnerAssertContains('periodoEndossoPeriodoRelatorio(', $fontes,
            'As fontes devem usar o periodo configurado da empresa.');
        runnerAssertContains('gam_fonte_intervalo($competencia, $empresaPeriodo)', $fontes,
            'Ajustes e assinatura devem passar a empresa para o intervalo.');
        runnerAssertContains('gam_fonte_intervalo_empresa(', runnerReadFile($appDir . '/gamificacao/lib/motor.php'),
            'O motor deve usar o periodo da empresa para os participantes.');
        runnerAssertContains('gam_fonte_intervalo_empresa(', runnerReadFile($appDir . '/gamificacao/lib/nc.php'),
            'A geracao da NC deve usar o periodo da empresa.');
    }, $summary);
}

runnerPrintLine('Executando testes de funcoes puras...');
runnerCoreFunctionTests($summary);
runnerToleranciaSaldoTests($summary);
runnerOrdemPagamentoTests($summary);
runnerEspelhoRegrasTests($summary);
runnerParametrosTests($summary);
runnerPeriodoEndossoTests($summary);
runnerLegendaTests($summary);
runnerSaqueBancoTests($summary);
runnerSessaoEndossoTests($summary);

runnerPrintLine('Executando testes da logo no carimbo e das fontes do texto livre...');
runnerSeloRubricaTests($summary);
runnerFonteTextoTests($summary);
runnerPosicionarMarcaTests($summary);
runnerTamanhoTextoTests($summary);

runnerPrintLine('Executando testes do link na consulta...');
runnerLinkConsultaTests($summary);

runnerPrintLine('Executando testes do cadastro de placas...');
runnerPlacaGridTests($summary);

runnerPrintLine('Executando testes da faixa em dia abonado...');
runnerAbonoFaixaTests($summary);

runnerPrintLine('Executando testes da jornada iniciada em DSR ou feriado...');
runnerDsrViradaTests($summary);

runnerPrintLine('Executando testes dos tickets de dezembro (RG e celular)...');
runnerTicketsDezembroTests($summary);

runnerPrintLine('Executando testes do filtro de subsetor do espelho...');
runnerEspelhoSubsetorTests($summary);

runnerPrintLine('Executando testes do carimbo de tamanho fixo...');
runnerCarimboFixoTests($summary);

runnerPrintLine('Executando testes da ordem dos signatarios...');
runnerOrdemSignatariosTests($summary);

runnerPrintLine('Executando testes do cadastro de signatario externo...');
runnerCadastroSignatarioTests($summary);

runnerPrintLine('Executando testes de permissao das telas de diarias...');

function runnerApiFuncionariosTests(array &$summary): void
{
    $appDir = dirname(__DIR__);

    runnerRunCase('api-funcionarios', 'a chave e conferida antes de tocar no banco', function () use ($appDir): void {
        $api = runnerReadFile($appDir . '/api/funcionarios.php');

        /* Na ordem inversa, uma requisicao sem chave abriria conexao e, com o
           banco fora do ar, receberia de volta o mysqli_connect_error() - host
           e usuario do banco entregues a quem nao provou nada. */
        $posAuth = strpos($api, 'hash_equals($apiKeyEsperada, $apiKey)');
        $posConn = strpos($api, 'mysqli_connect(');
        runnerAssertTrue($posAuth !== false, 'Sumiu a conferencia da chave da API de funcionarios.');
        runnerAssertTrue($posConn !== false, 'Sumiu a conexao da API de funcionarios.');
        runnerAssertTrue($posAuth < $posConn,
            'A API de funcionarios passou a conectar no banco ANTES de conferir a chave.');

        runnerAssertContains('FUNCIONARIOS_API_KEY', $api, 'Sumiu o nome da variavel da chave.');
        runnerAssertContains("jsonError(401", $api, 'A API parou de responder 401 sem chave.');
    }, $summary);

    runnerRunCase('api-funcionarios', 'o spread do bind_param usa array_values', function () use ($appDir): void {
        /* A rota e a biblioteca sao a mesma API: o que estes casos travam vive
           hoje em _funcionarios_lib.php, de onde funcionarios.php e admissao.php
           tiram o cadastro. Lidos juntos, mover codigo entre os dois nao quebra
           o teste - so apagar a regra quebra, que e o que ele existe para pegar. */
        $api = runnerReadFile($appDir . '/api/funcionarios.php')
             . runnerReadFile($appDir . '/api/_funcionarios_lib.php');

        /* array_map preserva as chaves de texto e, no PHP 8, chave de texto no
           spread vira PARAMETRO NOMEADO: o bind_param morre com "does not
           accept unknown named parameters" e o cadastro devolve 500. Aconteceu
           uma vez; este caso existe para nao acontecer de novo. */
        runnerAssertContains('array_values(array_map(fn($d) => $d[0], $dados))', $api,
            'O INSERT da API voltou a passar array com chave de texto para o bind_param.');
        runnerAssertContains('array_values(array_map(fn($d) => $d[0], $preencher))', $api,
            'O UPDATE da API voltou a passar array com chave de texto para o bind_param.');
    }, $summary);

    runnerRunCase('api-funcionarios', 'o contrato minimo continua de seis campos', function () use ($appDir): void {
        /* A rota e a biblioteca sao a mesma API: o que estes casos travam vive
           hoje em _funcionarios_lib.php, de onde funcionarios.php e admissao.php
           tiram o cadastro. Lidos juntos, mover codigo entre os dois nao quebra
           o teste - so apagar a regra quebra, que e o que ele existe para pegar. */
        $api = runnerReadFile($appDir . '/api/funcionarios.php')
             . runnerReadFile($appDir . '/api/_funcionarios_lib.php');

        /* Mexer nesta lista muda o que a outra empresa precisa mandar. Se
           mudar de proposito, atualize tambem o api/README.md. */
        runnerAssertContains(
            "const OBRIGATORIOS = ['matricula', 'nome', 'cpf', 'empresa', 'ocupacao', 'admissao'];",
            $api, 'Os campos obrigatorios da API mudaram - confira o api/README.md junto.');
        runnerAssertContains(
            "const OCUPACOES    = ['Motorista', 'Ajudante', 'Funcionário', 'Terceirizado'];",
            $api, 'A lista de ocupacoes aceitas pela API mudou.');

        $readme = runnerReadFile($appDir . '/api/README.md');
        foreach (['matricula', 'nome', 'cpf', 'empresa', 'ocupacao', 'admissao'] as $campo) {
            runnerAssertContains('`' . $campo . '`', $readme,
                "O campo obrigatorio {$campo} nao esta documentado no api/README.md.");
        }
    }, $summary);

    runnerRunCase('api-funcionarios', 'a API recusa CPF de digitos repetidos', function () use ($appDir): void {
        /* A rota e a biblioteca sao a mesma API: o que estes casos travam vive
           hoje em _funcionarios_lib.php, de onde funcionarios.php e admissao.php
           tiram o cadastro. Lidos juntos, mover codigo entre os dois nao quebra
           o teste - so apagar a regra quebra, que e o que ele existe para pegar. */
        $api = runnerReadFile($appDir . '/api/funcionarios.php')
             . runnerReadFile($appDir . '/api/_funcionarios_lib.php');

        /* O validarCPF() do sistema aceita 000.000.000-00: a sequencia passa no
           calculo dos digitos verificadores. Numa carga automatica isso entra
           como CPF de verdade - e vira a senha da pessoa, porque a senha e o
           md5 do CPF. */
        runnerAssertContains('{10}$/', $api,
            'A API parou de recusar CPF com todos os digitos iguais.');
        runnerAssertContains('function cpfValido(', $api,
            'Sumiu o validador de CPF proprio da API.');
    }, $summary);

    runnerRunCase('api-funcionarios', 'data ruim e recusada, nao virada em nulo', function () use ($appDir): void {
        /* A rota e a biblioteca sao a mesma API: o que estes casos travam vive
           hoje em _funcionarios_lib.php, de onde funcionarios.php e admissao.php
           tiram o cadastro. Lidos juntos, mover codigo entre os dois nao quebra
           o teste - so apagar a regra quebra, que e o que ele existe para pegar. */
        $api = runnerReadFile($appDir . '/api/funcionarios.php')
             . runnerReadFile($appDir . '/api/_funcionarios_lib.php');

        /* Na importacao por CSV, uma data em formato americano vira null sem
           avisar: o dado some calado. Aqui paraData() devolve false e o item
           volta recusado, dizendo qual campo estava errado. */
        runnerAssertContains('function paraData(string $v): string|false|null', $api,
            'paraData deixou de poder devolver false - data ruim volta a virar nulo calado.');
        runnerAssertContains('em formato inválido', $api,
            'Sumiu a recusa explicita de campo mal formatado.');
    }, $summary);

    runnerRunCase('api-funcionarios', 'a API gera o id quando a tabela nao tem auto_increment', function () use ($appDir): void {
        /* A rota e a biblioteca sao a mesma API: o que estes casos travam vive
           hoje em _funcionarios_lib.php, de onde funcionarios.php e admissao.php
           tiram o cadastro. Lidos juntos, mover codigo entre os dois nao quebra
           o teste - so apagar a regra quebra, que e o que ele existe para pegar. */
        $api = runnerReadFile($appDir . '/api/funcionarios.php')
             . runnerReadFile($appDir . '/api/_funcionarios_lib.php');

        /* Conferido no banco de desenvolvimento: entidade.enti_nb_id e chave
           primaria SEM auto_increment, e um INSERT sem o id morre com
           "Field 'enti_nb_id' doesn't have a default value". A API descobre
           isso sozinha em vez de depender do ambiente. */
        runnerAssertContains('function temAutoIncrement(', $api,
            'A API parou de conferir se a tabela gera o id sozinha.');
        runnerAssertContains('FOR UPDATE', $api,
            'O id gerado pela API deixou de ser lido sob trava - duas chamadas simultaneas colidem.');
    }, $summary);

}

function runnerApiAdmissaoTests(array &$summary): void
{
    $appDir = dirname(__DIR__);

    runnerRunCase('api-admissao', 'a chave e conferida antes de tocar no banco', function () use ($appDir): void {
        $rota = runnerReadFile($appDir . '/api/admissao.php');

        /* Mesma regra da outra rota: na ordem inversa, uma chamada sem chave
           abriria conexao e, com o banco fora, levaria de volta host e usuario
           no mysqli_connect_error(). */
        $posAuth = strpos($rota, 'hash_equals($apiKeyEsperada, $apiKey)');
        $posDb   = strpos($rota, 'mysqli_connect(');
        if ($posAuth === false || $posDb === false) {
            throw new RuntimeException('Sumiu a conferencia da chave ou a conexao em api/admissao.php.');
        }
        if ($posAuth > $posDb) {
            throw new RuntimeException('A rota de admissao passou a abrir o banco antes de conferir a chave.');
        }
    }, $summary);

    runnerRunCase('api-admissao', 'o arquivo e conferido pelos bytes, nao pela extensao', function () use ($appDir): void {
        $rota = runnerReadFile($appDir . '/api/admissao.php');

        /* assinatura_integracao_validarArquivoPdfAbs() so olha a extensao, e
           extensao e o que o cliente disser que e. Um .pdf que na verdade e
           outra coisa entraria na fila e so quebraria na hora de assinar. */
        runnerAssertContains("substr(\$pdfBytes, 0, 5) !== '%PDF-'", $rota,
            'A rota de admissao parou de conferir se o arquivo e mesmo um PDF.');
    }, $summary);

    runnerRunCase('api-admissao', 'o colaborador e sempre o primeiro da fila', function () use ($appDir): void {
        $rota = runnerReadFile($appDir . '/api/admissao.php');

        /* Nao e preferencia: processar_finalizacao.php resolve a entidade do
           documento pelo PRIMEIRO assinante (ORDER BY ordem ASC LIMIT 1). Com a
           governanca na frente, o PDF assinado iria para a pasta dela em vez da
           do recem-admitido - calado, que e o pior jeito de errar. */
        $posColab = strpos($rota, "'ordem'      => 1,");
        if ($posColab === false) {
            throw new RuntimeException('O colaborador deixou de ser fixado na ordem 1 da fila de assinatura.');
        }
        runnerAssertContains("'ordem'      => \$i + 2,", $rota,
            'A governanca deixou de comecar na ordem 2 - pode ter passado na frente do colaborador.');
    }, $summary);

    runnerRunCase('api-admissao', 'a governanca e cadastrada com CPF e RG antes de receber o link', function () use ($appDir): void {
        $rota = runnerReadFile($appDir . '/api/admissao.php');

        /* assinar.php confere CPF e RG contra entidade ou signatarios_externos
           e, sem achar, recusa a assinatura. Governanca fora dessas duas
           tabelas recebe o link e trava na hora de assinar. */
        runnerAssertContains('INSERT INTO signatarios_externos', $rota,
            'A rota parou de cadastrar a governanca - ela recebe o link e nao consegue assinar.');
        runnerAssertContains("\$erros[] = \"Governança \" . (\$i + 1) . \": RG ausente ou curto demais.\"", $rota,
            'O RG da governanca deixou de ser exigido na entrada.');
    }, $summary);

    runnerRunCase('api-admissao', 'reenvio com a mesma referencia nao duplica a solicitacao', function () use ($appDir): void {
        $rota = runnerReadFile($appDir . '/api/admissao.php');

        /* Sem isso, um retry do cliente manda um segundo link para a mesma
           pessoa e cria outra solicitacao do mesmo documento. */
        runnerAssertContains('WHERE grupo_envio = ?', $rota,
            'A rota parou de procurar a referencia ja usada - retry duplica a solicitacao.');
        runnerAssertContains("'ja_processado'", $rota,
            'Sumiu a resposta de referencia ja processada.');
    }, $summary);

    runnerRunCase('api-admissao', 'a assinatura confere o CPF e o RG de quem esta assinando', function () use ($appDir): void {
        $assinar = runnerReadFile($appDir . '/assinatura/assinar.php');

        /* s.email guarda o PRIMEIRO da fila. Enquanto a conferencia usava esse
           campo, o segundo signatario sem enti_nb_id - tipica governanca - era
           checado contra o CPF e o RG do colaborador, e nunca conseguia
           assinar: "CPF e RG informados nao conferem com o cadastro". */
        runnerAssertContains('$emailDoAssinante = trim(strval($row["email"] ?? ""));', $assinar,
            'A assinatura voltou a conferir CPF e RG pelo e-mail da solicitacao, nao pelo do assinante.');
    }, $summary);

    runnerRunCase('api-admissao', 'a integracao grava a empresa e o pedido de copia', function () use ($appDir): void {
        $int = runnerReadFile($appDir . '/assinatura/integracao/assinatura_integracao.php');

        /* Sem esses dois campos no INSERT, o documento finalizado nunca chega a
           pasta da empresa: assinar.php so salva la quando a solicitacao diz
           salvar_documentos_empresa = sim e tem empresa_id. */
        runnerAssertContains('salvar_documentos_empresa', $int,
            'A integracao parou de gravar salvar_documentos_empresa - a copia da empresa some.');
        runnerAssertContains('empresa_id', $int,
            'A integracao parou de gravar empresa_id - a copia da empresa some.');
    }, $summary);

    runnerRunCase('api-admissao', 'o link de assinatura aponta para a pasta da assinatura', function () use ($appDir): void {
        $helper = runnerReadFile($appDir . '/assinatura/email_helper.php');

        /* assinatura_getBaseUrl() montava o endereco com dirname(SCRIPT_NAME).
           Chamada de fora - pela rota /api/admissao.php - devolvia
           ".../api/assinar_via_link.php", que nao existe, e esse endereco ia
           assim para dentro do e-mail do colaborador. */
        runnerAssertContains('$esteDir = str_replace("\\\\", "/", __DIR__);', $helper,
            'A URL base da assinatura voltou a depender da pasta do script que esta rodando.');
    }, $summary);

    runnerRunCase('api-admissao', 'conflito de governanca e recusado antes de cadastrar', function () use ($appDir): void {
        $rota = runnerReadFile($appDir . '/api/admissao.php');

        /* signatarios_externos tem UNIQUE em CPF, RG e e-mail. Conferido so na
           hora de gravar, o colaborador ja estava criado e a chamada voltava
           500 com "Duplicate entry ... for key 'uk_rg'" - nome de chave do
           banco entregue a quem chamou, e trabalho pela metade. */
        $posConflito = strpos($rota, 'Dados da governança em conflito');
        $posCadastro = strpos($rota, 'funcionarioProcessarItem($conn, $funcionario');
        if ($posConflito === false) {
            throw new RuntimeException('Sumiu a conferencia de conflito da governanca.');
        }
        if ($posCadastro === false || $posConflito > $posCadastro) {
            throw new RuntimeException('A conferencia de conflito passou para depois do cadastro - a recusa deixa colaborador criado.');
        }
    }, $summary);

    runnerRunCase('api-admissao', 'nenhuma excecao escapa como pagina de erro', function () use ($appDir): void {
        $rota = runnerReadFile($appDir . '/api/admissao.php');

        /* No PHP 8 o mysqli lanca excecao. Sem este laco, uma que escapasse
           sairia como erro de servidor com o texto do banco dentro - nome de
           tabela, de coluna e de chave para quem chamou. */
        runnerAssertContains('set_exception_handler(', $rota,
            'A rota perdeu a rede de seguranca - excecao do banco volta a vazar para o cliente.');
    }, $summary);

    runnerRunCase('api-admissao', 'so quem ja pode assinar recebe o link', function () use ($appDir): void {
        $int = runnerReadFile($appDir . '/assinatura/integracao/assinatura_integracao.php');

        /* A integracao mandava e-mail para TODOS os assinantes de uma vez. A
           governanca recebia o link antes de o colaborador ter assinado e, ao
           abrir, batia em "Aguardando assinatura anterior" - assinar.php barra
           fora de ordem. Agora so a MENOR ordem recebe na criacao; o proximo
           recebe de assinar.php quando chega a vez dele. O criterio e a menor
           ordem, e nao "o primeiro da lista", para nao quebrar solicitacao em
           que todos assinam em paralelo (todos com ordem 1). */
        runnerAssertContains('$ordemInicial = min($ordemInicial, intval($d["ordem"] ?? 1));', $int,
            'A integracao voltou a mandar o link para todos os assinantes de uma vez.');
        runnerAssertContains('if(intval($d["ordem"] ?? 1) !== $ordemInicial){', $int,
            'Sumiu o corte por ordem - a governanca volta a receber link antes da vez.');
    }, $summary);

    runnerRunCase('api-admissao', 'o avanco da fila fica registrado', function () use ($appDir): void {
        $assinar = runnerReadFile($appDir . '/assinatura/assinar.php');

        /* Sem registro, "a governanca nao recebeu" nao se distingue de "o
           sistema nao mandou" - e nao da para saber onde procurar. Sem
           endereco nenhum no log: ele nao e lugar de e-mail de ninguem. */
        runnerAssertContains('fila avancou, link enviado ao proximo', $assinar,
            'O avanco da fila deixou de ser registrado.');
    }, $summary);

    runnerRunCase('api-admissao', 'a governanca aceita mais de um assinante, em ordem', function () use ($appDir): void {
        $rota = runnerReadFile($appDir . '/api/admissao.php');

        /* Verificado em execucao com tres na fila: colaborador, RH e Diretoria.
           Cada um recebeu o link so na sua vez, e a Diretoria tentando assinar
           antes do RH levou 409 "Aguardando assinatura anterior". O que trava
           aqui e a numeracao continua: a governanca comeca na ordem 2 e segue
           somando, sem repetir ordem nem pular o colaborador. */
        runnerAssertContains("'ordem'      => \$i + 2,", $rota,
            'A governanca deixou de ser numerada em sequencia a partir da ordem 2.');
        runnerAssertContains("usort(\$govNorm, fn(\$a, \$b) => (\$a['ordem'] ?: 99) <=> (\$b['ordem'] ?: 99));", $rota,
            'A governanca deixou de ser ordenada pelo campo ordem que o cliente manda.');
    }, $summary);

    runnerRunCase('api-admissao', 'lista no lugar de objeto tem mensagem propria', function () use ($appDir): void {
        $rota = runnerReadFile($appDir . '/api/admissao.php');
        $lib  = runnerReadFile($appDir . '/api/_funcionarios_lib.php');

        /* Quem conhece /api/funcionarios, que recebe lote, manda lista aqui. Os
           campos ficavam um nivel mais fundo e a resposta acusava "email
           ausente" com o e-mail logo ali - mensagem que manda procurar no lugar
           errado. */
        runnerAssertContains('deve ser um objeto, não uma lista', $rota,
            'Sumiu a mensagem propria para lista no lugar de objeto.');

        /* array_is_list() so existe no PHP 8.1, e as pastas de cliente no cPanel
           nao rodam todas na mesma versao: em pasta mais velha derrubaria a rota
           inteira com "Call to undefined function". */
        if (strpos($rota, 'array_is_list(') !== false || strpos($lib, 'array_is_list(') !== false) {
            throw new RuntimeException('Voltou array_is_list() - quebra a rota em pasta com PHP anterior ao 8.1.');
        }
        runnerAssertContains('function ehListaJson(', $lib,
            'Sumiu a checagem de lista portavel entre versoes de PHP.');
    }, $summary);

    runnerRunCase('api-admissao', 'documento so do colaborador exige lista vazia explicita', function () use ($appDir): void {
        $rota = runnerReadFile($appDir . '/api/admissao.php');

        /* Recibo de entrega, codigo de conduta: ha documento que so o
           colaborador assina, e verificado em execucao que funciona - um
           assinante, is_final na primeira assinatura, ICP aplicado e PDF nas
           duas pastas.

           O que este caso trava e a chave ter de EXISTIR. Aceitar a chave
           ausente faria um erro de digitacao no nome do campo ("governansa")
           virar, calado, documento sem a contra-assinatura da empresa - e
           ninguem perceberia antes de precisar dele. */
        runnerAssertContains("array_key_exists('governanca', \$payload)", $rota,
            'A rota parou de exigir a chave governanca - campo mal digitado vira documento sem contra-assinatura.');
        runnerAssertContains('a lista vazia', $rota,
            'Sumiu a instrucao de como admitir sem governanca.');

        /* Se voltar a barrar lista vazia, o caso de um assinante so morre. */
        if (strpos($rota, "if (!\$governanca) {") !== false) {
            throw new RuntimeException('Voltou a recusa de governanca vazia - documento so do colaborador deixa de ser possivel.');
        }
    }, $summary);
}

runnerPermissaoDiariasTests($summary);
runnerPermissaoMenuCoerenteTests($summary);
runnerApiFuncionariosTests($summary);
runnerApiAdmissaoTests($summary);

if (isset($argumentos['integration'])) {
    runnerPrintLine('Executando testes de integracao...');
    runnerIntegrationTests($summary);
} else {
    runnerPrintLine('Testes de integracao ignorados. Use --integration para executa-los.');
}

if (isset($argumentos['endosso-runtime'])) {
    runnerPrintLine('Executando testes de runtime do endosso...');
    runnerOptionalEndossoRuntimeTests($summary);
} else {
    runnerPrintLine('Testes de runtime do endosso ignorados. Use --endosso-runtime para executa-los.');
}

runnerPrintSummary($summary, isset($argumentos['json']));

if ($summary['failed'] > 0) {
    exit(1);
}

exit(0);
