<?php
/**
 * Mantém viva a sessão de quem está com uma tela aberta.
 *
 * O arquivo da sessão é apagado pela coleta de lixo do PHP por IDADE do
 * arquivo, e o PHP só atualiza essa idade quando a sessão é gravada. Navegar
 * grava (o conecta.php escreve last_activity em cada página); ficar meia hora
 * preenchendo o ajuste de ponto não grava nada. Resultado: o POST do Gravar
 * chegava sem sessão e a pessoa caía na tela de login, perdendo o que digitou.
 *
 * O session.gc_maxlifetime que o código pede com ini_set vale só para a
 * requisição atual — não protege o arquivo da limpeza disparada por outras
 * requisições nem do cron da hospedagem, que usam o valor do php.ini (1440s,
 * 24 minutos, no padrão do cPanel). Por isso o jeito que funciona em qualquer
 * hospedagem é tocar no arquivo de tempo em tempo, e é o que o rodapé faz
 * chamando isto a cada 5 minutos.
 *
 * Não passa pelo conecta.php de propósito: ele abre conexão com o banco e roda
 * as migrações a cada acesso, e isto aqui é chamado por cada aba aberta.
 */

header("Content-Type: application/json; charset=utf-8");
header("Cache-Control: no-store, private");

if(empty(session_id())){
	/* As mesmas travas do conecta.php. Se divergirem, o cookie muda de forma no
	   meio da navegação e a sessão se perde justamente aqui. */
	ini_set('session.use_only_cookies', '1');
	ini_set('session.use_strict_mode', '1');
	ini_set('session.cookie_httponly', '1');
	ini_set('session.cookie_samesite', 'Lax');
	$httpsSessao = (!empty($_SERVER['HTTPS']) && strtolower(strval($_SERVER['HTTPS'])) !== 'off')
		|| strtolower(strval($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
	if($httpsSessao){
		ini_set('session.cookie_secure', '1');
	}
	session_start();
}

/* Sem login não há o que renovar — e não há o que contar para quem perguntou. */
if(empty($_SESSION['domain']) || empty($_SESSION['user_tx_login'])){
	http_response_code(401);
	echo json_encode(["ativa" => false]);
	exit;
}

/* Teto de 12 horas, o mesmo que o conecta.php pede no gc_maxlifetime: uma aba
   que ficou dormindo além disso não ganha sessão nova de graça. Como o rodapé
   renova de 5 em 5 minutos, isto só barra a aba que passou da conta. */
$ultima = intval($_SESSION['last_activity'] ?? 0);
if($ultima > 0 && (time() - $ultima) > 12*60*60){
	http_response_code(401);
	echo json_encode(["ativa" => false]);
	exit;
}

/* A gravação é o que importa: ela atualiza a data do arquivo da sessão e tira
   esse arquivo da mira da coleta de lixo. */
$_SESSION['last_activity'] = time();
session_write_close();

echo json_encode(["ativa" => true]);
