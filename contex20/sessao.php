<?php
/**
 * O único lugar do sistema que abre uma sessão.
 *
 * Por que isto existe: a coleta de lixo do PHP apaga arquivo de sessão por
 * IDADE do arquivo, e usa o session.gc_maxlifetime DA REQUISIÇÃO QUE SORTEIA a
 * coleta — não o de quem gravou o arquivo. Com o padrão gc_probability=1 e
 * gc_divisor=100, 1% de todo session_start() roda a coleta.
 *
 * O conecta.php pedia 12 horas, mas o logout.php, o grid_config_controller.php,
 * o cabecalho.php, a assinatura, o whatsapp e o assistente_virtual abriam sessão
 * com o valor do php.ini (1440s, 24 minutos no padrão do cPanel). Bastava um
 * AJAX desses sortear a coleta para a sessão de quem estava há 25 minutos
 * preenchendo o ajuste de ponto ser apagada: o clique em Gravar chegava sem
 * sessão, a pessoa caía na tela de login e perdia o que havia digitado.
 *
 * Duas travas, as duas aqui dentro para não divergirem outra vez:
 *
 * 1. Todo mundo abre a sessão por aqui, então nenhuma requisição do sistema
 *    roda a coleta com 24 minutos.
 * 2. Os arquivos de sessão ficam num diretório nosso, fora do document root.
 *    Nem outro site da mesma conta nem o cron de limpeza da hospedagem — que
 *    varrem o diretório padrão do PHP — alcançam as nossas sessões.
 */

if(!function_exists('diretorioSessoes')){

    /**
     * Diretório dos arquivos de sessão: nosso, fora do alcance do navegador e
     * legível só pelo nosso usuário (0700 — em hospedagem compartilhada o /tmp
     * é de todo mundo).
     *
     * Devolve "" quando nenhum candidato serve, e aí a sessão continua no
     * diretório padrão do PHP. Um diretório sem permissão de escrita derrubaria
     * o login de todo mundo, o que é bem pior do que o problema que isto
     * resolve.
     */
    function diretorioSessoes(): string{
        static $escolhido = null;

        if($escolhido !== null){
            return $escolhido;
        }

        $candidatos = [];

        /* Deixa a hospedagem mandar o lugar, se ela quiser. */
        $doServidor = trim(strval(getenv('TECHPS_SESSION_PATH') ?: ''));
        if($doServidor !== ''){
            $candidatos[] = $doServidor;
        }

        /* Um nível acima do document root: no cPanel é /home/usuario, que o
           navegador não alcança e nenhum cron de sessão varre. */
        $docRoot = rtrim(strval($_SERVER['DOCUMENT_ROOT'] ?? ''), "/\\");
        if($docRoot !== '' && is_dir($docRoot)){
            $candidatos[] = dirname($docRoot).DIRECTORY_SEPARATOR.'sessoes_techps';
        }

        /* Último recurso, gravável em qualquer lugar. O sufixo separa
           instalações que dividam a mesma máquina. */
        $temp = rtrim(strval(sys_get_temp_dir()), "/\\");
        if($temp !== ''){
            $candidatos[] = $temp.DIRECTORY_SEPARATOR.'sessoes_techps_'.substr(md5(__DIR__), 0, 12);
        }

        foreach($candidatos as $dir){
            if(!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)){
                continue;
            }
            if(!is_writable($dir)){
                continue;
            }

            @chmod($dir, 0700);
            $escolhido = $dir;

            return $escolhido;
        }

        $escolhido = '';

        return $escolhido;
    }

    /**
     * Abre a sessão com as mesmas travas em toda tela, AJAX e endpoint.
     *
     * Chamar duas vezes não faz mal: se a sessão já está aberta, não mexe em
     * nada (as travas de cookie só valem antes do session_start, e trocá-las no
     * meio da navegação perderia a sessão justamente o que queremos evitar).
     */
    function iniciarSessao(): bool{
        if(session_status() === PHP_SESSION_ACTIVE){
            return true;
        }

        /* 12 horas. Quem decide deslogar por inatividade é o sistema (o timer
           da batida_ponto.php), não o faxineiro do PHP. */
        ini_set('session.gc_maxlifetime', strval(12*60*60));

        $dir = diretorioSessoes();
        if($dir !== ''){
            session_save_path($dir);

            /* A coleta precisa continuar rodando no nosso diretório: há
               hospedagem que desliga a do PHP (gc_probability=0) e varre o
               diretório padrão por cron. Sem isto, arquivo de sessão se
               acumularia aqui para sempre. */
            ini_set('session.gc_probability', '1');
            ini_set('session.gc_divisor', '100');
        }

        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_strict_mode', '1');
        ini_set('session.cookie_httponly', '1');
        ini_set('session.cookie_samesite', 'Lax');

        $https = (!empty($_SERVER['HTTPS']) && strtolower(strval($_SERVER['HTTPS'])) !== 'off')
            || strtolower(strval($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
        if($https){
            ini_set('session.cookie_secure', '1');
        }

        return (bool)session_start();
    }
}
