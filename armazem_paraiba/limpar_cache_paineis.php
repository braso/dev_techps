<?php
/**
 * Limpa o cache em disco dos paineis.
 *
 * Os paineis gravam JSON por funcionario e por empresa debaixo de arquivos/.
 * Esses arquivos sao DERIVADOS: saem do banco e se refazem na proxima vez que
 * o painel e aberto. O problema e que nada os invalida: corrigir um calculo e
 * nao limpar o cache faz o painel continuar mostrando o numero velho por tempo
 * indeterminado, com toda a aparencia de que a correcao nao funcionou. Foi
 * assim que mais de uma correcao passou por errada.
 *
 * Rode isto depois de mexer em qualquer regra de calculo.
 *
 *   php limpar_cache_paineis.php              lista o que seria apagado
 *   php limpar_cache_paineis.php --confirmar   apaga
 *
 * NAO apaga arquivos/endosso_csv nem arquivos/assinatura: aqueles sao o
 * documento do fechamento e a assinatura, nao cache.
 */

/** As raizes de cache dos paineis. Veja o teste de regressao "painel-cache". */
function cachePaineisRaizes(): array
{
	return [
		"arquivos/saldos",
		"arquivos/endossos",
		"arquivos/jornada",
		"arquivos/nao_conformidade_juridica",
		"arquivos/ajustes",
		"arquivos/nc_logistica",
	];
}

/** O que nunca pode ser apagado por aqui, nem que apareca na lista acima. */
function cachePaineisProtegidos(): array
{
	return ["arquivos/endosso_csv", "arquivos/assinatura", "arquivos/endosso_assinado"];
}

function cachePaineisArquivos(string $base): array
{
	$achados = [];
	foreach (cachePaineisRaizes() as $raiz) {
		foreach (cachePaineisProtegidos() as $protegido) {
			if ($raiz === $protegido || strpos($raiz . "/", $protegido . "/") === 0) {
				fwrite(STDERR, "Raiz protegida na lista de cache: {$raiz}\n");
				exit(1);
			}
		}
		$dir = $base . "/" . $raiz;
		if (!is_dir($dir)) {
			continue;
		}
		$it = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
		);
		foreach ($it as $arquivo) {
			if ($arquivo->isFile() && strtolower($arquivo->getExtension()) === "json") {
				$achados[] = $arquivo->getPathname();
			}
		}
	}
	return $achados;
}

/* Daqui para baixo e a execucao. Incluir este arquivo - o teste de
   regressao inclui, para conferir a lista de raizes contra o que os
   paineis gravam - expoe so as funcoes e nao apaga nada. */
if (realpath(get_included_files()[0]) !== realpath(__FILE__)) {
	return;
}
if (PHP_SAPI !== "cli") {
	http_response_code(404);
	exit;
}

$base = __DIR__;
$confirmar = in_array("--confirmar", $argv ?? [], true);
$arquivos = cachePaineisArquivos($base);

if (count($arquivos) === 0) {
	echo "Nenhum JSON de cache encontrado em " . $base . "/arquivos.\n";
	exit(0);
}

$porRaiz = [];
$bytes = 0;
foreach ($arquivos as $arquivo) {
	$rel = str_replace("\\", "/", substr($arquivo, strlen($base) + 1));
	$partes = explode("/", $rel);
	$raiz = $partes[0] . "/" . ($partes[1] ?? "");
	$porRaiz[$raiz] = ($porRaiz[$raiz] ?? 0) + 1;
	$bytes += filesize($arquivo);
}

ksort($porRaiz);
foreach ($porRaiz as $raiz => $qtd) {
	printf("  %-40s %5d arquivo(s)\n", $raiz, $qtd);
}
printf("  %-40s %5d arquivo(s), %.1f MB\n", "TOTAL", count($arquivos), $bytes / 1048576);

if (!$confirmar) {
	echo "\nNada foi apagado. Rode com --confirmar para apagar.\n";
	exit(0);
}

$apagados = 0;
$falhas = [];
foreach ($arquivos as $arquivo) {
	if (@unlink($arquivo)) {
		$apagados++;
	} else {
		$falhas[] = $arquivo;
	}
}

echo "\nApagados: {$apagados} de " . count($arquivos) . "\n";
if (count($falhas) > 0) {
	echo "Nao consegui apagar " . count($falhas) . ":\n";
	foreach (array_slice($falhas, 0, 10) as $f) {
		echo "  {$f}\n";
	}
	exit(1);
}
echo "Os paineis vao reconstruir o cache no proximo acesso.\n";
