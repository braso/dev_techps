<?php
/**
 * O único lugar do sistema que abre a sessão.
 *
 * Por que existe
 * --------------
 * A sessão de quem estava com uma tela aberta morria, e no Gravar a pessoa
 * caía no login. São dois mecanismos diferentes, e os dois apagam o ARQUIVO
 * da sessão por mtime:
 *
 * 1. A coleta de lixo do próprio PHP, sorteada dentro do session_start()
 *    (gc_probability/gc_divisor). Ela usa o session.gc_maxlifetime de QUEM
 *    SORTEIA a coleta — não o de quem gravou o arquivo. Então bastava um
 *    endpoint abrir a sessão sem declarar as 12h para varrer a sessão de
 *    todos os outros com o valor do php.ini (24 min).
 *
 * 2. A limpeza de sessões da hospedagem. No cPanel existe uma rotina que
 *    apaga os arquivos de sessão da conta de fora do PHP, lendo o
 *    gc_maxlifetime do php.ini. Nenhum ini_set nosso aparece para ela: é
 *    outro processo. Por isso o localhost ficava bom e a produção continuava
 *    derrubando. A única defesa é guardar a sessão num diretório nosso, que
 *    essa rotina não conhece.
 *
 * Como usar
 * ---------
 * Nunca chame session_start() direto. Inclua este arquivo:
 *
 *     require_once __DIR__ . '/../contex20/sessao.php';
 *
 * Ele já abre a sessão ao ser incluído, e é seguro incluir mais de uma vez.
 * O teste de regressão "sessao-gc" falha se algum arquivo voltar a chamar
 * session_start() por conta própria — porque quem não passar por aqui vai
 * procurar a sessão no diretório errado e enxergar a pessoa como deslogada.
 */

if (PHP_SAPI !== 'cli'
    && basename(strval($_SERVER['SCRIPT_FILENAME'] ?? '')) === basename(__FILE__)) {
    http_response_code(404);
    exit;
}

/* 12 horas: um turno inteiro. O logout por inatividade continua sendo o da
   batida_ponto.php, feito na tela, não por morte de sessão. */
if (!defined('TECHPS_SESSAO_VIDA')) {
    define('TECHPS_SESSAO_VIDA', 12 * 60 * 60);
}

if (!function_exists('techpsDiretorioSessoes')) {
    /**
     * Diretório das sessões: nosso, fora do document root.
     *
     * Devolve "" quando não dá para criar nem escrever. Nesse caso a sessão
     * fica no diretório padrão do PHP — volta o risco da limpeza da
     * hospedagem, mas ninguém fica sem conseguir entrar no sistema. Entre
     * perder o endurecimento e derrubar o login de todo mundo, perde-se o
     * endurecimento.
     */
    function techpsDiretorioSessoes(): string
    {
        static $resolvido = null;
        if ($resolvido !== null) {
            return $resolvido;
        }

        $docRoot = strval($_SERVER['DOCUMENT_ROOT'] ?? '');
        $docRoot = $docRoot !== '' ? rtrim(str_replace('\\', '/', $docRoot), '/') : '';

        $candidatos = [];

        /* 1. Caminho definido pelo servidor, quando houver. */
        $explicito = trim(strval(getenv('TECHPS_SESSION_PATH') ?: ''));
        if ($explicito !== '') {
            $candidatos[] = $explicito;
        }

        /* 2. Raiz da conta no cPanel: o que vem antes do public_html. Serve
              tanto para o domínio principal (.../public_html) quanto para um
              subdomínio (.../public_html/dev), e nos dois casos cai em
              /home/conta/sessoes_techps — fora de qualquer document root e
              fora do alcance da rotina de limpeza da hospedagem. */
        if ($docRoot !== '' && preg_match('#^(.*)/public_html(/.*)?$#', $docRoot, $mConta)) {
            $candidatos[] = $mConta[1] . '/sessoes_techps';
        }

        /* 3. Irmão do document root, para quem não é cPanel. */
        if ($docRoot !== '') {
            $candidatos[] = dirname($docRoot) . '/sessoes_techps';
        }

        /* 4. Último recurso: temporário com nome próprio deste deploy. */
        $candidatos[] = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/')
            . '/sessoes_techps_' . substr(md5(__DIR__), 0, 12);

        foreach ($candidatos as $candidato) {
            $dir = rtrim(str_replace('\\', '/', strval($candidato)), '/');
            if ($dir === '') {
                continue;
            }

            /* Arquivo de sessão dentro do document root é sessão servida por
               HTTP. Nunca. */
            if ($docRoot !== '' && strpos($dir . '/', $docRoot . '/') === 0) {
                continue;
            }

            if (!is_dir($dir)) {
                @mkdir($dir, 0700, true);
            }
            if (!is_dir($dir) || !is_writable($dir)) {
                continue;
            }
            @chmod($dir, 0700);

            /* Cinto e suspensório, para o caso de o diretório acabar exposto
               por alguma configuração de Apache. */
            if (!is_file($dir . '/.htaccess')) {
                @file_put_contents(
                    $dir . '/.htaccess',
                    "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
                    . "<IfModule !mod_authz_core.c>\n    Order deny,allow\n    Deny from all\n</IfModule>\n"
                );
            }

            $resolvido = $dir;
            return $resolvido;
        }

        $resolvido = '';
        return $resolvido;
    }
}

if (!function_exists('techpsIniciarSessao')) {
    function techpsIniciarSessao(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        /* Precisa vir antes do session_start(): depois dele o sorteio da
           coleta já aconteceu e o save_path já foi lido. */
        ini_set('session.gc_maxlifetime', strval(TECHPS_SESSAO_VIDA));

        $dir = techpsDiretorioSessoes();
        if ($dir !== '') {
            session_save_path($dir);
            ini_set('session.save_path', $dir);
        }

        /* Mesmas opções de cookie que o conecta.php já aplicava, agora iguais
           em todo endpoint. Fora dessa lista fica de propósito o
           cookie_secure: o domínio não força HTTPS, e marcar o cookie como
           Secure derrubaria o login de quem entrasse por http. */
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_strict_mode', '1');
        ini_set('session.cookie_httponly', '1');
        ini_set('session.cookie_samesite', 'Lax');

        session_start();
    }
}

techpsIniciarSessao();
