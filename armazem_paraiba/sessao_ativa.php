<?php
/**
 * Mantem viva a sessao de quem esta com uma tela aberta.
 *
 * Segunda trava do mesmo problema: a coleta de lixo do PHP apaga arquivo de
 * sessao por IDADE, e o PHP so atualiza essa idade quando a sessao e gravada.
 * Navegar grava (o conecta.php escreve last_activity em cada pagina); ficar
 * meia hora preenchendo o ajuste de ponto nao grava nada.
 *
 * A trava principal e o contex20/sessao.php: diretorio de sessao nosso e
 * gc_maxlifetime de 12 horas em TODA requisicao do sistema. Isto aqui cobre o
 * caso de a hospedagem nao deixar usar um diretorio nosso - ai as sessoes
 * continuam no diretorio padrao, ao alcance do cron de limpeza da hospedagem, e
 * tocar no arquivo de 5 em 5 minutos e o que sobra.
 *
 * Nao passa pelo conecta.php de proposito: ele abre conexao com o banco e roda
 * as migracoes a cada acesso, e isto aqui e chamado por cada aba aberta.
 */

header("Content-Type: application/json; charset=utf-8");
header("Cache-Control: no-store, private");

include_once dirname(__DIR__)."/contex20/sessao.php";
iniciarSessao();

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
