<?php
	include_once dirname(__DIR__)."/contex20/sessao.php";
	iniciarSessao();
	$origemTotem = !empty($_SESSION["origem_totem"]);
	/* A tela que a pessoa tentou abrir sobrevive ao logout: o conecta.php
	   guardou o POST na sessao e o index.php reenvia depois do login.

	   So no desvio automatico, que chega por POST com o sourcePage. Quem
	   clicou em "Sair" vem por GET e nao quer ser levado de volta para a
	   tela de onde saiu. */
	$saidaAutomatica = (strtoupper(strval($_SERVER["REQUEST_METHOD"] ?? "")) === "POST");
	$requisicaoPendente = $saidaAutomatica? ($_SESSION["requisicaoPendente"] ?? null): null;
	$_SESSION = [];
    session_destroy();

	if(!empty($requisicaoPendente)){
		/* Sessao nova e id novo. Reaproveitar o id da sessao encerrada seria
		   deixar a porta aberta para fixacao de sessao. */
		iniciarSessao();
		session_regenerate_id(true);
		$_SESSION["requisicaoPendente"] = $requisicaoPendente;
	}
?>

<form name='logoutForm' action='<?=($origemTotem ? "totem_ponto.php" : "../index.php")?>' method='post'>
	<input type='hidden' name='sourcePage' value='<?=($_POST["sourcePage"]?? "")?>'>
</form>
<script>document.logoutForm.submit();</script>