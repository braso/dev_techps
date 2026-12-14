<?php

error_reporting(E_ALL);
ini_set("display_errors", "1");


include_once "../conecta.php";
// Simulação de recebimento de dados via GET (em produção viria do banco ou link criptografado)
$id_documento = isset($_GET['doc']) ? $_GET['doc'] : '';
$nome_funcionario = isset($_GET['nome']) ? $_GET['nome'] : 'Funcionário Exemplo';

// Se não tiver documento selecionado, permitir upload
$modo_upload = empty($id_documento);

include_once "componentes/layout_header.php";

$modoTela = $_GET["modo"] ?? "avulso";
$modoTela = in_array($modoTela, ["avulso", "funcionarios", "separar_paginas", "signatario_externo"], true) ? $modoTela : "avulso";

$funcionarios = [];
if(in_array($modoTela, ["avulso", "funcionarios", "separar_paginas", "signatario_externo"], true)){
    $funcionarios = mysqli_fetch_all(query(
        "SELECT
            enti_nb_id,
            enti_tx_nome,
            enti_tx_email,
            enti_tx_cpf,
            enti_tx_matricula
        FROM entidade
        WHERE enti_tx_status = 'ativo'
        ORDER BY enti_tx_nome ASC"
    ), MYSQLI_ASSOC);
}

$tiposDocumentos = [];
if(in_array($modoTela, ["avulso", "separar_paginas", "signatario_externo"], true)){
    $tiposDocumentos = mysqli_fetch_all(query(
        "SELECT tipo_nb_id, tipo_tx_nome, tipo_tx_vencimento
        FROM tipos_documentos
        WHERE tipo_tx_status = 'ativo'
        ORDER BY tipo_tx_nome ASC"
    ), MYSQLI_ASSOC);
}

// Carrega signatários externos para o modo específico
$signatariosExternos = [];
if($modoTela === "signatario_externo"){
    // Garante que a tabela existe antes de consultar
    mysqli_query($conn, "
        CREATE TABLE IF NOT EXISTS signatarios_externos (
            sign_nb_id        INT AUTO_INCREMENT PRIMARY KEY,
            sign_tx_nome      VARCHAR(255)  NOT NULL,
            sign_tx_rg        VARCHAR(30)   NULL,
            sign_tx_cpf       VARCHAR(20)   NULL,
            sign_tx_email     VARCHAR(255)  NULL,
            sign_tx_telefone  VARCHAR(100)  NULL,
            sign_tx_status    ENUM('ativo','inativo') NOT NULL DEFAULT 'ativo',
            sign_tx_dataCadastro DATETIME   NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uk_cpf (sign_tx_cpf)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");
    $resSign = mysqli_query($conn, "SELECT sign_nb_id, sign_tx_nome, sign_tx_email, sign_tx_cpf FROM signatarios_externos WHERE sign_tx_status = 'ativo' ORDER BY sign_tx_nome ASC");
    if($resSign){
        while($r = mysqli_fetch_assoc($resSign)){
            $signatariosExternos[] = $r;
        }
    }
}

function contarPaginasPdf(string $path): int {
    if(extension_loaded("imagick")){
        try {
            $im = new Imagick();
            if(method_exists($im, "pingImage")){
                $im->pingImage($path);
            } else {
                $im->readImage($path);
            }
            $n = intval($im->getNumberImages());
            $im->clear();
            $im->destroy();
            return $n > 0 ? $n : 0;
        } catch (Throwable $e) {
        }
    }

    $content = @file_get_contents($path);
    if($content === false){
        return 0;
    }
    if(preg_match_all("/\\/Type\\s*\\/Page(?!s)/", $content, $m) === false){
        return 0;
    }
    return max(0, count($m[0] ?? []));
}

function isFunctionDisabled(string $fn): bool {
    $disabled = ini_get("disable_functions");
    if(!$disabled){
        return false;
    }
    $list = array_filter(array_map("trim", explode(",", $disabled)));
    return in_array($fn, $list, true);
}

function canExec(): bool {
    return function_exists("exec") && !isFunctionDisabled("exec");
}

function findCommand(array $candidates): ?string {
    if(!canExec()){
        return null;
    }

    $isWindows = (PHP_OS_FAMILY ?? "") === "Windows" || DIRECTORY_SEPARATOR === "\\";
    foreach($candidates as $cmd){
        $out = [];
        $code = 1;
        if($isWindows){
            @exec("where " . escapeshellarg($cmd), $out, $code);
        } else {
            @exec("command -v " . escapeshellarg($cmd) . " 2>/dev/null", $out, $code);
            if($code !== 0 || empty($out)){
                $out = [];
                $code = 1;
                @exec("which " . escapeshellarg($cmd) . " 2>/dev/null", $out, $code);
            }
        }
        if($code === 0 && !empty($out)){
            $path = trim(strval($out[0]));
            if($path !== ""){
                return $path;
            }
        }
    }
    return null;
}

function gerarPreviewPaginaPdf(string $input, int $page, string $output): bool {
    if($page <= 0){
        return false;
    }

    if(extension_loaded("imagick")){
        try {
            $im = new Imagick();
            $im->setResolution(130, 130);
            $im->readImage($input . "[" . ($page - 1) . "]");
            $im->setImageBackgroundColor("white");
            if(defined("Imagick::ALPHACHANNEL_REMOVE")){
                $im->setImageAlphaChannel(Imagick::ALPHACHANNEL_REMOVE);
            }
            if(method_exists($im, "mergeImageLayers") && defined("Imagick::LAYERMETHOD_FLATTEN")){
                $im = $im->mergeImageLayers(Imagick::LAYERMETHOD_FLATTEN);
            }
            $im->setImageFormat("jpeg");
            if(method_exists($im, "setImageCompressionQuality")){
                $im->setImageCompressionQuality(78);
            }
            $im->writeImage($output);
            $im->clear();
            $im->destroy();
            return file_exists($output);
        } catch (Throwable $e) {
        }
    }

    $gs = findCommand(["gswin64c", "gswin32c", "gs"]);
    if($gs){
        $cmd =
            escapeshellarg($gs)
            . " -dSAFER -sDEVICE=jpeg -r130 -dJPEGQ=78 -dNOPAUSE -dBATCH"
            . " -dFirstPage=" . intval($page)
            . " -dLastPage=" . intval($page)
            . " -sOutputFile=" . escapeshellarg($output)
            . " " . escapeshellarg($input);
        $out = [];
        $code = 1;
        @exec($cmd, $out, $code);
        return $code === 0 && file_exists($output);
    }

    return false;
}

function assinatura_apenasDigitos(string $s): string {
    return preg_replace('/\D+/', '', $s) ?? "";
}

function assinatura_validarCpf(string $cpfDigits): bool {
    $cpf = assinatura_apenasDigitos($cpfDigits);
    if(strlen($cpf) !== 11){
        return false;
    }
    if(preg_match('/^(\d)\1{10}$/', $cpf)){
        return false;
    }
    $sum = 0;
    for($i = 0, $w = 10; $i < 9; $i++, $w--){
        $sum += intval($cpf[$i]) * $w;
    }
    $mod = $sum % 11;
    $dv1 = ($mod < 2) ? 0 : (11 - $mod);
    if(intval($cpf[9]) !== $dv1){
        return false;
    }
    $sum = 0;
    for($i = 0, $w = 11; $i < 10; $i++, $w--){
        $sum += intval($cpf[$i]) * $w;
    }
    $mod = $sum % 11;
    $dv2 = ($mod < 2) ? 0 : (11 - $mod);
    return intval($cpf[10]) === $dv2;
}

function assinatura_formatarCpf(string $cpfDigits): string {
    $cpf = assinatura_apenasDigitos($cpfDigits);
    if(strlen($cpf) !== 11){
        return $cpfDigits;
    }
    return substr($cpf, 0, 3) . "." . substr($cpf, 3, 3) . "." . substr($cpf, 6, 3) . "-" . substr($cpf, 9, 2);
}

function assinatura_extrairCpfsDoTexto(string $text): array {
    $found = [];

    if(preg_match_all('/\b\d{3}\.?\d{3}\.?\d{3}-?\d{2}\b/', $text, $m)){
        foreach($m[0] as $raw){
            $digits = assinatura_apenasDigitos($raw);
            $found[$digits] = $raw;
        }
    }

    if(preg_match_all('/\b\d{11}\b/', $text, $m2)){
        foreach($m2[0] as $raw){
            $digits = assinatura_apenasDigitos($raw);
            $found[$digits] = $raw;
        }
    }

    $out = [];
    foreach($found as $digits => $raw){
        $out[] = [
            "digits" => $digits,
            "formatted" => assinatura_formatarCpf($digits),
            "valid" => assinatura_validarCpf($digits),
            "raw" => $raw
        ];
    }

    usort($out, function($a, $b){
        if(($a["valid"] ?? false) === ($b["valid"] ?? false)){
            return strcmp(strval($a["digits"] ?? ""), strval($b["digits"] ?? ""));
        }
        return ($a["valid"] ?? false) ? -1 : 1;
    });

    return $out;
}

function assinatura_extrairTextoPdfPagina(string $pdfPath, int $page): array {
    if($page <= 0){
        return ["ok" => false, "engine" => null, "text" => "", "error" => "Página inválida"];
    }

    $pdftotext = findCommand(["pdftotext"]);
    if(!$pdftotext){
        return ["ok" => false, "engine" => null, "text" => "", "error" => "pdftotext não encontrado no servidor."];
    }

    $isWindows = (PHP_OS_FAMILY ?? "") === "Windows" || DIRECTORY_SEPARATOR === "\\";
    $cmd =
        escapeshellarg($pdftotext)
        . " -f " . intval($page)
        . " -l " . intval($page)
        . " -layout -enc UTF-8 "
        . escapeshellarg($pdfPath)
        . " -";
    $cmd .= $isWindows ? " 2>NUL" : " 2>/dev/null";

    $out = [];
    $code = 1;
    @exec($cmd, $out, $code);
    $text = implode("\n", $out);
    if($code !== 0){
        return ["ok" => false, "engine" => "pdftotext", "text" => "", "error" => "Falha ao extrair texto (exit {$code})."];
    }
    return ["ok" => true, "engine" => "pdftotext", "text" => $text, "error" => null];
}

function assinatura_getPdfExtractorUrl(): string {
    $url = $_ENV["PDF_EXTRACTOR_URL"] ?? getenv("PDF_EXTRACTOR_URL") ?? "";
    $url = trim((string)$url);
    if($url === ""){
        $url = "http://assinatura.techpsgj.com.br";
    }
    return rtrim($url, "/");
}

function assinatura_extrairPaginasPdfRemoto(string $pdfPath): array {
    $url = assinatura_getPdfExtractorUrl();
    if($url === ""){
        return ["ok" => false, "error" => "PDF_EXTRACTOR_URL não configurado."];
    }
    if(!function_exists("curl_init")){
        return ["ok" => false, "error" => "Extensão cURL não disponível no PHP."];
    }
    if(!file_exists($pdfPath)){
        return ["ok" => false, "error" => "PDF não encontrado para envio ao serviço externo."];
    }

    $endpoint = $url . "/extract";
    $ch = curl_init($endpoint);
    $file = new CURLFile($pdfPath, "application/pdf", basename($pdfPath));
    $post = ["pdf" => $file];

    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
    curl_setopt($ch, CURLOPT_TIMEOUT, 120);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ["Accept: application/json"]);

    $resp = curl_exec($ch);
    $err = curl_error($ch);
    $code = intval(curl_getinfo($ch, CURLINFO_HTTP_CODE));
    curl_close($ch);

    if($resp === false){
        return ["ok" => false, "error" => $err !== "" ? $err : "Falha ao chamar serviço externo."];
    }
    if($code < 200 || $code >= 300){
        return ["ok" => false, "error" => "Serviço externo retornou HTTP {$code}: " . substr((string)$resp, 0, 300)];
    }

    $data = json_decode((string)$resp, true);
    if(!is_array($data)){
        return ["ok" => false, "error" => "Resposta inválida do serviço externo."];
    }
    if(empty($data["ok"])){
        $msg = trim(strval($data["error"] ?? "Falha no serviço externo."));
        return ["ok" => false, "error" => $msg !== "" ? $msg : "Falha no serviço externo."];
    }
    return $data;
}

function gerarTokenPdf(): string {
    return bin2hex(random_bytes(16));
}

function assinatura_preview_status(): array {
    if(extension_loaded("imagick")){
        return ["ok" => true, "engine" => "imagick", "hint" => null];
    }
    if(canExec()){
        $gs = findCommand(["gswin64c", "gswin32c", "gs"]);
        if($gs){
            return ["ok" => true, "engine" => "ghostscript", "hint" => null];
        }
        return ["ok" => false, "engine" => null, "hint" => "Ghostscript não encontrado no servidor."];
    }
    return ["ok" => false, "engine" => null, "hint" => "Função exec() bloqueada no servidor."];
}

$tokenPdf = null;
$paginasPdf = 0;
$nomePdfOriginal = "";
$erroUploadPdf = "";
if($modoTela === "separar_paginas" && ($_SERVER["REQUEST_METHOD"] ?? "") === "POST" && isset($_POST["acao_pdf"]) && $_POST["acao_pdf"] === "upload_pdf_paginas"){
    if(session_status() === PHP_SESSION_NONE){
        session_start();
    }
    $arquivo = $_FILES["pdf_multipage"] ?? null;
    if(!$arquivo || ($arquivo["error"] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK){
        $erroUploadPdf = "Selecione um PDF válido.";
    } else {
        $original = strval($arquivo["name"] ?? "");
        $ext = strtolower(pathinfo($original, PATHINFO_EXTENSION));
        if($ext !== "pdf"){
            $erroUploadPdf = "Apenas PDF é permitido.";
        } else {
            $tmp = strval($arquivo["tmp_name"] ?? "");
            $dirTmp = __DIR__ . "/uploads/tmp/";
            if(!is_dir($dirTmp)){
                if(!@mkdir($dirTmp, 0777, true)){
                    $erroUploadPdf = "Sem permissão para criar a pasta de uploads temporários.";
                }
            }
            if($erroUploadPdf !== ""){
            } elseif(!is_writable($dirTmp)){
                $erroUploadPdf = "Sem permissão de escrita na pasta de uploads temporários.";
            }
            $token = gerarTokenPdf();
            $dest = $dirTmp . $token . ".pdf";
            if($erroUploadPdf !== ""){
            } elseif(!move_uploaded_file($tmp, $dest)){
                $erroUploadPdf = "Falha ao salvar o PDF.";
            } else {
                $paginas = contarPaginasPdf($dest);
                if($paginas <= 0){
                    @unlink($dest);
                    $erroUploadPdf = "Não foi possível identificar as páginas do PDF.";
                } else {
                    if(!isset($_SESSION["pdf_split_tokens"]) || !is_array($_SESSION["pdf_split_tokens"])){
                        $_SESSION["pdf_split_tokens"] = [];
                    }
                    $_SESSION["pdf_split_tokens"][$token] = [
                        "path" => $dest,
                        "name" => $original,
                        "created" => time(),
                        "pages" => $paginas
                    ];
                    $previewOk = 0;
                    for($p = 1; $p <= $paginas; $p++){
                        $thumb = $dirTmp . $token . "_p" . $p . ".jpg";
                        if(!file_exists($thumb)){
                            gerarPreviewPaginaPdf($dest, $p, $thumb);
                        }
                        if(file_exists($thumb)){
                            $previewOk++;
                        }
                    }
                    if($previewOk === 0){
                        $st = assinatura_preview_status();
                        $hint = trim(strval($st["hint"] ?? ""));
                        if($hint === ""){
                            $hint = "Servidor sem suporte para gerar miniaturas (Imagick/Ghostscript).";
                        }
                        $_SESSION["pdf_split_tokens"][$token]["thumb_error"] = $hint;
                    }
                    $cpfToFuncionario = [];
                    $matriculaToFuncionario = [];
                    $idToFuncionario = [];
                    foreach($funcionarios as $f){
                        $id = intval($f["enti_nb_id"] ?? 0);
                        if($id > 0){
                            $idToFuncionario[(string)$id] = $f;
                        }
                        $cpfDigits = assinatura_apenasDigitos(strval($f["enti_tx_cpf"] ?? ""));
                        if(strlen($cpfDigits) === 11){
                            $cpfToFuncionario[$cpfDigits] = $f;
                        }
                        $mat = strtoupper(trim(strval($f["enti_tx_matricula"] ?? "")));
                        if($mat !== ""){
                            $matriculaToFuncionario[$mat] = $f;
                        }
                    }

                    $extracted = [];
                    $extractError = null;
                    $cpfDbCache = [];
                    $remote = assinatura_extrairPaginasPdfRemoto($dest);
                    if(empty($remote["ok"])){
                        $remoteErr = trim(strval($remote["error"] ?? ""));
                        $extractError = $remoteErr !== "" ? $remoteErr : "Serviço externo indisponível.";
                    }
                    for($p = 1; $p <= $paginas; $p++){
                        $resText = ["ok" => false, "engine" => null, "text" => "", "error" => null];
                        if(is_array($remote) && !empty($remote["ok"])){
                            $item = $remote["items"][$p - 1] ?? null;
                            if(is_array($item) && intval($item["page"] ?? 0) === $p){
                                $resText = [
                                    "ok" => (bool)($item["ok"] ?? false),
                                    "engine" => $item["engine"] ?? "pdftotext",
                                    "text" => strval($item["text"] ?? ""),
                                    "error" => $item["error"] ?? null
                                ];
                            }
                        }

                        $text = strval($resText["text"] ?? "");
                        $cpfDigits = "";
                        $cpfFormatted = "";
                        $func = null;
                        $match = null;

                        $cpfs = assinatura_extrairCpfsDoTexto($text);
                        $firstValid = null;
                        foreach($cpfs as $c){
                            if(empty($c["valid"])){
                                continue;
                            }
                            if(!$firstValid){
                                $firstValid = $c;
                            }
                            $dig = strval($c["digits"] ?? "");
                            if($dig === ""){
                                continue;
                            }
                            if(isset($cpfToFuncionario[$dig])){
                                $func = $cpfToFuncionario[$dig];
                                $cpfDigits = $dig;
                                $cpfFormatted = strval($c["formatted"] ?? "");
                                $match = "cpf";
                                break;
                            }
                            if(!array_key_exists($dig, $cpfDbCache)){
                                $cpfDbCache[$dig] = mysqli_fetch_assoc(query(
                                    "SELECT enti_nb_id, enti_tx_nome, enti_tx_email, enti_tx_cpf, enti_tx_matricula, enti_tx_status
                                    FROM entidade
                                    WHERE REPLACE(REPLACE(REPLACE(REPLACE(enti_tx_cpf, '.', ''), '-', ''), ' ', ''), '\t', '') = ?
                                    LIMIT 1",
                                    "s",
                                    [$dig]
                                ));
                            }
                            $row = $cpfDbCache[$dig];
                            if(is_array($row) && !empty($row)){
                                $func = $row;
                                $cpfDigits = $dig;
                                $cpfFormatted = strval($c["formatted"] ?? "");
                                $match = "cpf_db";
                                break;
                            }
                        }
                        if(!$func && is_array($firstValid)){
                            $cpfDigits = strval($firstValid["digits"] ?? "");
                            $cpfFormatted = strval($firstValid["formatted"] ?? "");
                            $match = "cpf";
                        }

                        if(!$func && preg_match('/\b(?:MATRICULA|MATRÍCULA)\s*[:\-]?\s*([A-Z0-9]{4,20})\b/i', $text, $mm)){
                            $matFound = strtoupper(trim(strval($mm[1] ?? "")));
                            if($matFound !== "" && isset($matriculaToFuncionario[$matFound])){
                                $func = $matriculaToFuncionario[$matFound];
                                $match = "matricula";
                            }
                        }

                        if(!$func && preg_match('/\b(?:CODIGO|CÓDIGO|CÓD)\s*[:\-]?\s*(\d{1,6})\b/i', $text, $mc)){
                            $cod = strval($mc[1] ?? "");
                            if($cod !== "" && isset($idToFuncionario[$cod])){
                                $func = $idToFuncionario[$cod];
                                $match = "codigo";
                            }
                        }

                        $codigoExtraido = null;
                        if($func){
                            $codigoExtraido = intval($func["enti_nb_id"] ?? 0);
                        }

                        $extracted[$p] = [
                            "ok" => (bool)($resText["ok"] ?? false),
                            "engine" => $resText["engine"] ?? null,
                            "error" => $resText["error"] ?? null,
                            "cpf_digits" => $cpfDigits !== "" ? $cpfDigits : null,
                            "cpf_formatted" => $cpfFormatted !== "" ? $cpfFormatted : null,
                            "match" => $match,
                            "codigo" => $codigoExtraido,
                            "funcionario" => $func ? [
                                "id" => intval($func["enti_nb_id"] ?? 0),
                                "nome" => trim(strval($func["enti_tx_nome"] ?? "")),
                                "email" => trim(strval($func["enti_tx_email"] ?? "")),
                                "cpf" => trim(strval($func["enti_tx_cpf"] ?? "")),
                                "matricula" => trim(strval($func["enti_tx_matricula"] ?? "")),
                                "status" => trim(strval($func["enti_tx_status"] ?? ""))
                            ] : null
                        ];
                    }

                    $_SESSION["pdf_split_tokens"][$token]["extracted"] = $extracted;
                    $_SESSION["pdf_split_tokens"][$token]["extract_error"] = $extractError;
                    $tokenPdf = $token;
                    $paginasPdf = $paginas;
                    $nomePdfOriginal = $original;
                }
            }
        }
    }
}
?>

<div class="font-sans">

    <div class="max-w-4xl mx-auto px-4 py-8">

        <!-- Header simplificado -->
        <div class="flex justify-between items-center mb-6">
            <div>
                <h2 class="text-2xl font-bold text-gray-800">Assinatura Eletrônica</h2>
                <p class="text-sm text-gray-500">Módulo para envio de documentos (avulso ou em lote) para solicitação de assinatura digital com validade jurídica.</p>
            </div>
            <a href="index.php" class="text-blue-600 hover:text-blue-800 font-medium flex items-center gap-2">
                <i class="fas fa-arrow-left"></i> Voltar
            </a>
        </div>

        <div class="bg-white rounded-xl shadow-lg overflow-hidden border border-gray-100 mb-6">
            <div class="p-5 flex flex-col sm:flex-row gap-3 items-start sm:items-center justify-between">
                <div>
                    <h3 class="text-sm font-semibold text-gray-800">Modo de envio</h3>
                    <p class="text-xs text-gray-500">Escolha como você deseja enviar os documentos para assinatura.</p>
                </div>
                <div class="flex gap-2 flex-nowrap overflow-x-auto">
                    <a href="nova_assinatura.php?modo=avulso" class="<?php echo $modoTela === "avulso" ? "bg-blue-600 text-white" : "bg-gray-100 text-gray-700"; ?> px-3 py-1.5 rounded-lg text-xs font-semibold whitespace-nowrap">
                        Documento avulso
                    </a>
                    <a href="nova_assinatura.php?modo=signatario_externo" class="<?php echo $modoTela === "signatario_externo" ? "bg-blue-600 text-white" : "bg-gray-100 text-gray-700"; ?> px-3 py-1.5 rounded-lg text-xs font-semibold whitespace-nowrap">
                        Signatário Externo
                    </a>
                    <a href="nova_assinatura.php?modo=separar_paginas" class="<?php echo $modoTela === "separar_paginas" ? "bg-blue-600 text-white" : "bg-gray-100 text-gray-700"; ?> px-3 py-1.5 rounded-lg text-xs font-semibold whitespace-nowrap">
                        Enviar Documentos em Lote
                    </a>
                </div>
            </div>
        </div>

        <?php if(isset($_GET["status"])): ?>
            <?php
                $status = $_GET["status"] ?? "";
                $message = $_GET["message"] ?? "";
                $status = in_array($status, ["success", "error"], true) ? $status : "error";
                $messageSafe = htmlspecialchars((string)$message);
                $swalIcon = $status === "success" ? "success" : "error";
                $swalTitle = $status === "success" ? "Enviado com sucesso!" : "Erro no envio";
                $swalText = $messageSafe !== "" ? $messageSafe : ($status === "success" ? "O documento foi enviado para assinatura." : "Ocorreu um erro ao processar o envio.");
            ?>
            <script>
                document.addEventListener('DOMContentLoaded', function() {
                    Swal.fire({
                        icon: '<?php echo $swalIcon; ?>',
                        title: '<?php echo $swalTitle; ?>',
                        html: '<?php echo addslashes($swalText); ?>',
                        confirmButtonColor: '<?php echo $status === "success" ? "#16a34a" : "#dc2626"; ?>',
                        confirmButtonText: 'OK'
                    });
                });
            </script>
        <?php endif; ?>

        <?php if($modoTela === "separar_paginas"): ?>
            <div class="bg-white rounded-xl shadow-lg overflow-hidden border border-gray-100">
                <div class="p-6 border-b border-gray-100">
                    <h3 class="text-lg font-bold text-gray-800">Envio de Documentos em Lote</h3>
                    <p class="text-sm text-gray-500">Este módulo é usado para enviar documentos em lote para todos os funcionários. Faça upload de um PDF com várias páginas e informe para qual funcionário cada página será enviada. Caso seja para enviar apenas para alguns, use o módulo de envio avulso.</p>
                </div>

                <div class="p-6 space-y-5">
                    <?php if($erroUploadPdf !== ""): ?>
                        <div class="bg-red-50 border border-red-100 text-red-800 text-sm rounded-lg p-4">
                            <?php echo htmlspecialchars($erroUploadPdf); ?>
                        </div>
                    <?php endif; ?>

                    <?php if($tokenPdf === null): ?>
                        <form action="nova_assinatura.php?modo=separar_paginas" method="POST" enctype="multipart/form-data">
                            <input type="hidden" name="acao_pdf" value="upload_pdf_paginas">
                            <div class="max-w-xl mx-auto">
                                <div id="dropZoneMultipage" class="relative border-2 border-dashed border-gray-300 rounded-xl p-8 text-center hover:border-blue-400 hover:bg-blue-50 transition-all cursor-pointer group" onclick="document.getElementById('fileInputMultipage').click()" ondragover="event.preventDefault();event.stopPropagation();this.classList.add('border-blue-400','bg-blue-50')" ondragleave="event.preventDefault();event.stopPropagation();this.classList.remove('border-blue-400','bg-blue-50')" ondrop="event.preventDefault();event.stopPropagation();this.classList.remove('border-blue-400','bg-blue-50');var f=event.dataTransfer.files[0];if(f){try{var dt=new DataTransfer();dt.items.add(f);document.getElementById('fileInputMultipage').files=dt.files;}catch(e){}handleFileSelectMultipage(document.getElementById('fileInputMultipage'));}">
                                    <input type="file" id="fileInputMultipage" name="pdf_multipage" accept="application/pdf" class="hidden" onchange="handleFileSelectMultipage(this)">
                                    <div class="space-y-3 pointer-events-none">
                                        <p class="text-gray-600 group-hover:text-blue-600 transition-colors font-medium">Clique aqui ou arraste o PDF com múltiplas páginas</p>
                                        <p class="text-xs text-gray-400">Depois você escolhe o funcionário de cada página.</p>
                                        <span id="fileNameMultipage" class="block text-sm font-semibold text-blue-600 mt-2"></span>
                                    </div>
                                </div>
                                <div class="mt-6 text-center">
                                    <button type="submit" id="btnUploadMultipage" disabled class="bg-gray-300 text-white px-6 py-2.5 rounded-lg font-semibold shadow-sm cursor-not-allowed transition-all w-full sm:w-auto">
                                        <i class="fas fa-file-import mr-2"></i> Carregar PDF
                                    </button>
                                </div>
                            </div>
                        </form>
                    <?php else: ?>
                        <form action="processar_envio.php" method="POST">
                            <input type="hidden" name="redirect_to" value="nova_assinatura.php?modo=separar_paginas">
                            <input type="hidden" name="modo_envio" value="separar_paginas">
                            <input type="hidden" name="pdf_token" value="<?php echo htmlspecialchars($tokenPdf); ?>">

                            <div class="bg-blue-50 rounded-lg p-4 border border-blue-100">
                                <div class="text-sm font-semibold text-blue-800">PDF carregado</div>
                                <div class="text-xs text-blue-700 mt-1">
                                    <span class="font-semibold">Arquivo:</span> <?php echo htmlspecialchars($nomePdfOriginal); ?>
                                    <span class="mx-2">|</span>
                                    <span class="font-semibold">Páginas:</span> <?php echo intval($paginasPdf); ?>
                                </div>
                            </div>
                            
                            <?php
                                $thumbError = null;
                                if(session_status() === PHP_SESSION_ACTIVE){
                                    $tokenInfo = $_SESSION["pdf_split_tokens"][$tokenPdf] ?? null;
                                    if(is_array($tokenInfo)){
                                        $thumbError = trim(strval($tokenInfo["thumb_error"] ?? ""));
                                    }
                                }
                            ?>
                        

                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                <div>
                                    <label for="tipo_documento" class="block text-xs font-semibold text-gray-700 mb-1">Tipo de documento</label>
                                    <select id="tipo_documento" name="tipo_documento" required class="w-full rounded-lg border-gray-300 bg-gray-50 border focus:bg-white focus:border-blue-500 focus:ring-blue-500 text-sm py-2.5">
                                        <option value="">Selecione</option>
                                        <?php foreach($tiposDocumentos as $t): ?>
                                            <?php
                                                $tid = intval($t["tipo_nb_id"] ?? 0);
                                                $tnome = trim(strval($t["tipo_tx_nome"] ?? ""));
                                            ?>
                                            <?php if($tid > 0 && $tnome !== ""): ?>
                                                <option value="<?php echo htmlspecialchars((string)$tid); ?>"><?php echo htmlspecialchars($tnome); ?></option>
                                            <?php endif; ?>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div>
                                    <div class="block text-xs font-semibold text-gray-700 mb-1">Este documento será assinado?</div>
                                    <div class="flex gap-3">
                                        <label class="flex items-center gap-2 px-3 py-2 rounded-lg border border-gray-200 bg-gray-50 text-sm cursor-pointer">
                                            <input type="radio" name="documento_assinar" value="sim" checked>
                                            <span>Sim</span>
                                        </label>
                                        <label class="flex items-center gap-2 px-3 py-2 rounded-lg border border-gray-200 bg-gray-50 text-sm cursor-pointer">
                                            <input type="radio" name="documento_assinar" value="nao">
                                            <span>Não</span>
                                        </label>
                                    </div>
                                </div>
                            </div>

                            <div class="mt-4">
                                <div class="block text-xs font-semibold text-gray-700 mb-1">Validade ICP-Brasil (opcional)</div>
                                <label class="flex items-start gap-3 px-4 py-3 rounded-xl border border-gray-200 bg-white cursor-pointer" id="validar_icp_lote_wrap">
                                    <input type="checkbox" id="validar_icp_lote" name="validar_icp" value="sim" class="mt-1 h-4 w-4 text-blue-600 border-gray-300 rounded focus:ring-blue-500">
                                    <div>
                                        <div class="text-sm font-semibold text-gray-800">Validar com ICP-Brasil</div>
                                        <div class="text-xs text-gray-500">Ative para aplicar validação/carimbo do tempo ICP-Brasil, elevando o nível de confiança jurídica do documento final.</div>
                                    </div>
                                </label>
                                <div id="icp_info_lote" class="hidden mt-3 bg-emerald-50 border border-emerald-100 text-emerald-900 rounded-lg p-4">
                                    <div class="text-sm font-semibold flex items-center gap-2">
                                        <i class="fas fa-shield-alt"></i>
                                        Validação com ICP-Brasil
                                    </div>
                                    <div class="text-xs mt-1 leading-relaxed">
                                        Seu documento será assinado com ICP-BRASI dando válidade a o processo pela TECHPS após a assinatura do Signatário automaticamente. 
                                    </div>
                                </div>
                            </div>

                            <div class="mt-4">
                                <div class="block text-xs font-semibold text-gray-700 mb-1">Múltiplas Assinaturas (opcional)</div>
                                <label class="flex items-start gap-3 px-4 py-3 rounded-xl border border-gray-200 bg-white cursor-pointer hover:bg-gray-50 transition-colors">
                                    <input type="checkbox" id="preservar_assinaturas_lote" name="preservar_assinaturas" value="sim" class="mt-1 h-4 w-4 text-blue-600 border-gray-300 rounded focus:ring-blue-500">
                                    <div>
                                        <div class="text-sm font-semibold text-gray-800">Preservar assinaturas existentes no PDF</div>
                                        <div class="text-xs text-gray-500">Ative para manter assinaturas digitais anteriores já presentes no documento (como Gov.br / ICP), permitindo co-assinatura incremental. Se desmarcado, segue o fluxo normal.</div>
                                    </div>
                                </label>
                            </div>

                            <?php if(empty($funcionarios)): ?>
                                <div class="bg-yellow-50 border border-yellow-100 text-yellow-800 text-sm rounded-lg p-4">
                                    Nenhum funcionário ativo encontrado.
                                </div>
                            <?php else: ?>
                                <div class="space-y-3">
                                    <?php for($p = 1; $p <= $paginasPdf; $p++): ?>
                                        <div class="border border-gray-200 rounded-xl p-4 flex flex-col sm:flex-row gap-3 sm:items-center sm:justify-between">
                                            <?php
                                                $thumbRel = "uploads/tmp/" . $tokenPdf . "_p" . $p . ".jpg";
                                                $thumbAbs = __DIR__ . "/uploads/tmp/" . $tokenPdf . "_p" . $p . ".jpg";
                                                $thumbExists = file_exists($thumbAbs);
                                            ?>
                                            <div class="flex items-start gap-3">
                                                <div class="w-20">
                                                    <?php if($thumbExists): ?>
                                                        <a href="<?php echo htmlspecialchars($thumbRel); ?>" target="_blank" rel="noopener">
                                                            <img
                                                                src="<?php echo htmlspecialchars($thumbRel . "?v=" . @filemtime($thumbAbs)); ?>"
                                                                alt="Pré-visualização da página <?php echo $p; ?>"
                                                                class="w-20 h-28 object-contain bg-white border border-gray-200 rounded-md"
                                                                loading="lazy"
                                                            >
                                                        </a>
                                                    <?php else: ?>
                                                        <?php $pdfRel = "uploads/tmp/" . $tokenPdf . ".pdf"; ?>
                                                        <a href="<?php echo htmlspecialchars($pdfRel . "#page=" . $p); ?>" target="_blank" rel="noopener" class="w-20 h-28 flex items-center justify-center bg-gray-50 border border-gray-200 rounded-md text-[10px] text-blue-700 text-center px-2 hover:bg-blue-50 hover:border-blue-200">
                                                            Abrir página
                                                        </a>
                                                    <?php endif; ?>
                                                </div>
                                                <div class="text-sm font-bold text-gray-800 mt-1">Página <?php echo $p; ?></div>
                                            </div>
                                            <?php
                                                $extract = null;
                                                $extractError = null;
                                                if(session_status() === PHP_SESSION_ACTIVE){
                                                    $tokenInfo = $_SESSION["pdf_split_tokens"][$tokenPdf] ?? null;
                                                    if(is_array($tokenInfo)){
                                                        $extract = $tokenInfo["extracted"][$p] ?? null;
                                                        $extractError = $tokenInfo["extract_error"] ?? null;
                                                    }
                                                }
                                                $cpfExtraido = is_array($extract) ? trim(strval($extract["cpf_formatted"] ?? "")) : "";
                                                $cpfDigitsExtraido = is_array($extract) ? trim(strval($extract["cpf_digits"] ?? "")) : "";
                                                if($cpfExtraido === "" && $cpfDigitsExtraido !== ""){
                                                    $cpfExtraido = assinatura_formatarCpf($cpfDigitsExtraido);
                                                }
                                                $funcExtraido = is_array($extract) ? ($extract["funcionario"] ?? null) : null;
                                                $codigoExtraido = is_array($extract) ? intval($extract["codigo"] ?? 0) : 0;
                                                $nomeExtraido = is_array($funcExtraido) ? trim(strval($funcExtraido["nome"] ?? "")) : "";
                                                $emailExtraido = is_array($funcExtraido) ? trim(strval($funcExtraido["email"] ?? "")) : "";
                                                $preselectId = is_array($funcExtraido) ? intval($funcExtraido["id"] ?? 0) : 0;
                                                $statusExtraido = is_array($funcExtraido) ? trim(strval($funcExtraido["status"] ?? "")) : "";
                                                $cpfCadExtraido = is_array($funcExtraido) ? trim(strval($funcExtraido["cpf"] ?? "")) : "";
                                                $matCadExtraido = is_array($funcExtraido) ? trim(strval($funcExtraido["matricula"] ?? "")) : "";
                                                $extraOptionLabel = "";
                                                if($preselectId > 0 && $nomeExtraido !== "" && $statusExtraido !== "" && strtolower($statusExtraido) !== "ativo"){
                                                    $extraOptionLabel = $nomeExtraido;
                                                    $cpfForLabel = $cpfCadExtraido !== "" ? $cpfCadExtraido : $cpfExtraido;
                                                    if($cpfForLabel !== ""){ $extraOptionLabel .= " | CPF: " . $cpfForLabel; }
                                                    if($matCadExtraido !== ""){ $extraOptionLabel .= " | Mat: " . $matCadExtraido; }
                                                    if($emailExtraido !== ""){ $extraOptionLabel .= " | " . $emailExtraido; }
                                                    $extraOptionLabel .= " | (" . $statusExtraido . ")";
                                                }
                                            ?>
                                            <div class="w-full sm:flex-1 sm:px-2">
                                                <div class="text-xs text-gray-600">
                                                    <div>
                                                        <span class="font-semibold text-gray-700">CPF extraído:</span>
                                                        <?php echo $cpfExtraido !== "" ? htmlspecialchars($cpfExtraido) : "-"; ?>
                                                    </div>
                                                    <?php if($codigoExtraido > 0): ?>
                                                        <div class="mt-1">
                                                            <span class="font-semibold text-gray-700">Código:</span>
                                                            <?php echo htmlspecialchars((string)$codigoExtraido); ?>
                                                        </div>
                                                    <?php endif; ?>
                                                    <?php if($nomeExtraido !== ""): ?>
                                                        <div class="mt-1">
                                                            <span class="font-semibold text-gray-700">Nome:</span>
                                                            <?php echo htmlspecialchars($nomeExtraido); ?>
                                                        </div>
                                                    <?php endif; ?>
                                                    <?php if($emailExtraido !== ""): ?>
                                                        <div class="mt-1">
                                                            <span class="font-semibold text-gray-700">E-mail:</span>
                                                            <?php echo htmlspecialchars($emailExtraido); ?>
                                                        </div>
                                                    <?php endif; ?>
                                                    <?php if($nomeExtraido === "" && $cpfExtraido !== ""): ?>
                                                        <div class="mt-1 text-[11px] text-gray-500">CPF não localizado no cadastro.</div>
                                                    <?php endif; ?>
                                                    <?php if($nomeExtraido === "" && $extractError): ?>
                                                        <div class="mt-1 text-[11px] text-gray-500"><?php echo htmlspecialchars($extractError); ?></div>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                            <div class="w-full sm:w-[28rem]">
                                                <label class="block text-xs font-semibold text-gray-700 mb-1" for="page_<?php echo $p; ?>">Funcionário</label>
                                                <select id="page_<?php echo $p; ?>" name="page_funcionario[<?php echo $p; ?>]" class="w-full rounded-lg border-gray-300 bg-gray-50 border focus:bg-white focus:border-blue-500 focus:ring-blue-500 text-sm py-2.5">
                                                    <option value="">Não enviar esta página</option>
                                                    <?php if($extraOptionLabel !== ""): ?>
                                                        <option value="<?php echo htmlspecialchars((string)$preselectId); ?>" selected><?php echo htmlspecialchars($extraOptionLabel); ?></option>
                                                    <?php endif; ?>
                                                    <?php foreach($funcionarios as $f): ?>
                                                        <?php
                                                            $id = intval($f["enti_nb_id"] ?? 0);
                                                            $nome = trim(strval($f["enti_tx_nome"] ?? ""));
                                                            $email = trim(strval($f["enti_tx_email"] ?? ""));
                                                            $cpf = trim(strval($f["enti_tx_cpf"] ?? ""));
                                                            $matricula = trim(strval($f["enti_tx_matricula"] ?? ""));
                                                            $label = $nome;
                                                            if($cpf !== ""){ $label .= " | CPF: ".$cpf; }
                                                            if($matricula !== ""){ $label .= " | Mat: ".$matricula; }
                                                            if($email !== ""){ $label .= " | ".$email; }
                                                            $selected = ($preselectId > 0 && $preselectId === $id) ? "selected" : "";
                                                        ?>
                                                        <option value="<?php echo htmlspecialchars((string)$id); ?>" <?php echo $selected; ?>><?php echo htmlspecialchars($label); ?></option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </div>
                                        </div>
                                    <?php endfor; ?>
                                </div>

                                <div>
                                    <label class="block text-xs font-semibold text-gray-700 mb-1" for="prazo_expiracao_dias_lote">Prazo de expiração do link</label>
                                    <select id="prazo_expiracao_dias_lote" name="prazo_expiracao_dias" required class="w-full rounded-lg border-gray-300 bg-gray-50 border focus:bg-white focus:border-blue-500 focus:ring-blue-500 text-sm py-2.5">
                                        <?php for($d = 1; $d <= 30; $d++): ?>
                                            <option value="<?php echo $d; ?>" <?php echo $d === 1 ? 'selected' : ''; ?>><?php echo $d; ?> dia<?php echo $d > 1 ? 's' : ''; ?></option>
                                        <?php endfor; ?>
                                    </select>
                                    <p class="text-xs text-gray-500 mt-1">O link de assinatura expirará após este prazo.</p>
                                </div>

                                <div class="pt-2">
                                    <button type="submit" id="btnSepararEnviar" class="w-full flex justify-center py-3 px-4 border border-transparent rounded-lg shadow-sm text-sm font-bold text-white bg-green-600 hover:bg-green-700 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-green-500 transition-all">
                                        <i class="fas fa-paper-plane mr-2 text-lg"></i> <span id="btnSepararEnviarLabel">Separar e enviar para assinatura</span>
                                    </button>
                                </div>
                            <?php endif; ?>
                        </form>
                    <?php endif; ?>
                </div>
            </div>

        <?php elseif($modoTela === "funcionarios"): ?>
            <div class="bg-white rounded-xl shadow-lg overflow-hidden border border-gray-100">
                <form id="formEnvioFuncionarios" action="processar_envio.php" method="POST" enctype="multipart/form-data">
                    <input type="hidden" name="redirect_to" value="nova_assinatura.php?modo=funcionarios">
                    <input type="hidden" name="modo_envio" value="funcionarios">

                    <div class="p-6 border-b border-gray-100">
                        <h3 class="text-lg font-bold text-gray-800">Enviar documentos por funcionário</h3>
                        <p class="text-sm text-gray-500">Anexe um PDF para cada funcionário que deverá assinar.</p>
                    </div>

                    <div class="p-6 space-y-4">
                        <?php if(empty($funcionarios)): ?>
                            <div class="bg-yellow-50 border border-yellow-100 text-yellow-800 text-sm rounded-lg p-4">
                                Nenhum funcionário ativo encontrado.
                            </div>
                        <?php else: ?>
                            <?php foreach($funcionarios as $f): ?>
                                <?php
                                    $id = intval($f["enti_nb_id"] ?? 0);
                                    $nome = trim(strval($f["enti_tx_nome"] ?? ""));
                                    $email = trim(strval($f["enti_tx_email"] ?? ""));
                                    $cpf = trim(strval($f["enti_tx_cpf"] ?? ""));
                                    $matricula = trim(strval($f["enti_tx_matricula"] ?? ""));
                                    $idSafe = htmlspecialchars((string)$id);
                                    $nomeSafe = htmlspecialchars($nome);
                                    $emailSafe = htmlspecialchars($email);
                                    $cpfSafe = htmlspecialchars($cpf);
                                    $matriculaSafe = htmlspecialchars($matricula);
                                ?>
                                <div class="border border-gray-200 rounded-xl p-5">
                                    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-3">
                                        <div class="min-w-0">
                                            <div class="text-sm font-bold text-gray-800 truncate"><?php echo $nomeSafe; ?></div>
                                            <div class="text-xs text-gray-500 mt-1">
                                                <span class="font-semibold text-gray-700">CPF:</span> <?php echo $cpfSafe !== "" ? $cpfSafe : "-"; ?>
                                                <span class="mx-2">|</span>
                                                <span class="font-semibold text-gray-700">Matrícula:</span> <?php echo $matriculaSafe !== "" ? $matriculaSafe : "-"; ?>
                                            </div>
                                            <div class="text-xs text-gray-500 mt-1">
                                                <span class="font-semibold text-gray-700">E-mail:</span> <?php echo $emailSafe !== "" ? $emailSafe : "-"; ?>
                                            </div>
                                        </div>
                                        <div class="w-full sm:w-72">
                                            <input type="hidden" name="funcionarios[]" value="<?php echo $idSafe; ?>">
                                            <label class="block text-xs font-semibold text-gray-700 mb-1" for="arquivo_<?php echo $idSafe; ?>">Documento (PDF)</label>
                                            <input
                                                type="file"
                                                id="arquivo_<?php echo $idSafe; ?>"
                                                name="arquivos[<?php echo $idSafe; ?>]"
                                                accept="application/pdf"
                                                class="block w-full text-sm text-gray-700 file:mr-3 file:py-2 file:px-3 file:rounded-lg file:border-0 file:text-sm file:font-semibold file:bg-blue-50 file:text-blue-700 hover:file:bg-blue-100"
                                            >
                                            <?php if($emailSafe === ""): ?>
                                                <div class="text-xs text-red-600 mt-2">Sem e-mail cadastrado. O envio será ignorado.</div>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>

                            <div>
                                <label class="block text-xs font-semibold text-gray-700 mb-1" for="prazo_expiracao_dias_funcionarios">Prazo de expiração do link</label>
                                <select id="prazo_expiracao_dias_funcionarios" name="prazo_expiracao_dias" required class="w-full rounded-lg border-gray-300 bg-gray-50 border focus:bg-white focus:border-blue-500 focus:ring-blue-500 text-sm py-2.5">
                                    <?php for($d = 1; $d <= 30; $d++): ?>
                                        <option value="<?php echo $d; ?>" <?php echo $d === 1 ? 'selected' : ''; ?>><?php echo $d; ?> dia<?php echo $d > 1 ? 's' : ''; ?></option>
                                    <?php endfor; ?>
                                </select>
                                <p class="text-xs text-gray-500 mt-1">O link de assinatura expirará após este prazo.</p>
                            </div>

                            <div class="pt-2">
                                <button type="submit" class="w-full flex justify-center py-3 px-4 border border-transparent rounded-lg shadow-sm text-sm font-bold text-white bg-green-600 hover:bg-green-700 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-green-500 transition-all">
                                    <i class="fas fa-paper-plane mr-2 text-lg"></i> Enviar documentos para assinatura
                                </button>
                            </div>
                        <?php endif; ?>
                    </div>
                </form>
            </div>
        <?php else: ?>
        <?php if($modoTela !== "signatario_externo"): ?>
        <div class="bg-white rounded-xl shadow-lg overflow-hidden border border-gray-100">
            
            <form id="formEnvioIndividual" action="processar_envio.php" method="POST" enctype="multipart/form-data">
                <input type="hidden" name="redirect_to" value="nova_assinatura.php?modo=avulso">
                <input type="hidden" name="modo_envio" value="avulso">
                
                <?php if ($modo_upload): ?>
                <!-- Tela de Upload -->
                <div id="uploadStep" class="p-8">
                    <div class="mb-6 text-center">
                        <div class="inline-flex items-center justify-center w-16 h-16 rounded-full bg-blue-50 text-blue-600 mb-4">
                            <i class="fas fa-cloud-upload-alt text-3xl"></i>
                        </div>
                        <h3 class="text-lg font-semibold text-gray-800">Selecione o Documento</h3>
                        <p class="text-gray-500 text-sm">Faça o upload do arquivo PDF que deseja enviar para assinatura.</p>
                    </div>

                    <div class="max-w-xl mx-auto">
                        <div id="dropZoneAvulso" class="relative border-2 border-dashed border-gray-300 rounded-xl p-8 text-center hover:border-blue-400 hover:bg-blue-50 transition-all cursor-pointer group" onclick="document.getElementById('fileInput').click()" ondragover="event.preventDefault();event.stopPropagation();this.classList.add('border-blue-400','bg-blue-50')" ondragleave="event.preventDefault();event.stopPropagation();this.classList.remove('border-blue-400','bg-blue-50')" ondrop="event.preventDefault();event.stopPropagation();this.classList.remove('border-blue-400','bg-blue-50');var f=event.dataTransfer.files[0];if(f){try{var dt=new DataTransfer();dt.items.add(f);document.getElementById('fileInput').files=dt.files;}catch(e){}handleFileSelect(document.getElementById('fileInput'));}">
                            <input type="file" id="fileInput" name="arquivo" accept="application/pdf" class="hidden" onchange="handleFileSelect(this)">
                            
                            <div class="space-y-3 pointer-events-none">
                                <p class="text-gray-600 group-hover:text-blue-600 transition-colors font-medium">Clique aqui ou arraste o arquivo PDF</p>
                                <p class="text-xs text-gray-400">Suporta arquivos PDF de até 10MB</p>
                                <span id="fileName" class="block text-sm font-semibold text-blue-600 mt-2"></span>
                            </div>
                        </div>

                        <!-- Preview do PDF no modo avulso -->
                        <div id="pdfPreviewAvulso" class="hidden mt-4">
                            <button type="button" id="btnVisualizarPdfAvulso" onclick="togglePreviewPdfAvulso()" class="w-full flex items-center justify-center gap-2 py-2 px-4 bg-blue-50 border border-blue-200 text-blue-700 rounded-lg text-sm font-medium hover:bg-blue-100 transition-colors">
                                <i class="fas fa-eye"></i> Visualizar Documento
                            </button>
                            <div id="pdfViewerAvulso" class="hidden mt-3 rounded-lg overflow-hidden border border-gray-200 shadow-sm" style="height: 400px;">
                                <iframe id="pdfIframeAvulso" src="" class="w-full h-full" style="border: none;"></iframe>
                            </div>
                        </div>
                        
                        <div class="mt-6 text-center">
                            <button type="button" id="btnUpload" disabled class="bg-gray-300 text-white px-6 py-2.5 rounded-lg font-semibold shadow-sm cursor-not-allowed transition-all w-full sm:w-auto">
                                <i class="fas fa-file-import mr-2"></i> Carregar Documento
                            </button>
                        </div>
                    </div>
                </div>
                <?php endif; ?>

                <!-- Tela de Visualização e Dados do Signatário -->
                <div id="assinaturaStep" style="<?php echo $modo_upload ? 'display:none;' : 'display:flex;'; ?>" class="flex flex-col lg:flex-row h-full">
                    
                    <!-- Coluna da Esquerda: Visualização -->
                    <div class="lg:w-1/2 bg-gray-100 border-r border-gray-200 flex flex-col">
                        <div class="p-4 border-b border-gray-200 bg-gray-50 flex justify-between items-center">
                            <h3 class="font-semibold text-gray-700 text-sm uppercase tracking-wide">Visualização do Documento</h3>
                            <?php if (!$modo_upload): ?>
                            <div class="text-xs text-gray-500 text-right">
                                <p><strong>ID:</strong> <?php echo htmlspecialchars($id_documento); ?></p>
                            </div>
                            <?php endif; ?>
                        </div>
                        
                        <div class="flex-grow p-4 bg-gray-200 flex items-center justify-center overflow-hidden relative" style="min-height: 500px;">
                                <?php if (!$modo_upload): ?>
                                <div class="text-center p-6 bg-white rounded shadow">
                                    <i class="fas fa-file-pdf text-4xl text-red-500 mb-2"></i>
                                    <p class="text-gray-600">Documento pré-cadastrado carregado.</p>
                                </div>
                            <?php else: ?>
                                <div id="pdfPreviewContainer" class="w-full h-full">
                                    <iframe id="pdfPreview" src="" class="w-full h-full border-0 shadow-sm rounded"></iframe>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Coluna da Direita: Formulário -->
                    <div class="lg:w-1/2 p-6 lg:p-8 flex flex-col justify-center bg-white">
                        <div class="mb-6">
                            <h3 id="avulso_titulo_dados" class="text-xl font-bold text-gray-800 mb-2">Dados do Signatário</h3>
                            <p id="avulso_subtitulo_dados" class="text-sm text-gray-500">Informe quem deverá assinar este documento.</p>
                        </div>

                        <div class="space-y-5">
                            <input type="hidden" id="id_documento" name="id_documento" value="<?php echo htmlspecialchars($id_documento); ?>">
                            <input type="hidden" id="enti_nb_id" name="enti_nb_id" value="">

                            <div>
                                <label for="funcionario_select" class="block text-sm font-medium text-gray-700 mb-1">Funcionário</label>
                                <div class="relative">
                                    <div class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none">
                                        <i class="fas fa-id-badge text-gray-400"></i>
                                    </div>
                                    <select id="funcionario_select" class="pl-10 block w-full rounded-lg border-gray-300 bg-gray-50 border focus:bg-white focus:border-blue-500 focus:ring-blue-500 sm:text-sm py-2.5 transition-colors">
                                        <option value="">Selecionar funcionário</option>
                                        <?php foreach($funcionarios as $f): ?>
                                            <?php
                                                $fid = intval($f["enti_nb_id"] ?? 0);
                                                $fnome = trim(strval($f["enti_tx_nome"] ?? ""));
                                                $femail = trim(strval($f["enti_tx_email"] ?? ""));
                                                if($fid <= 0 || $fnome === ""){
                                                    continue;
                                                }
                                                $flabel = $fnome;
                                            ?>
                                            <option value="<?php echo htmlspecialchars((string)$fid); ?>" data-nome="<?php echo htmlspecialchars($fnome); ?>" data-email="<?php echo htmlspecialchars($femail); ?>"><?php echo htmlspecialchars($flabel); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="text-xs text-gray-500 mt-1">Ao selecionar, o nome e o e-mail são preenchidos automaticamente.</div>
                            </div>

                            <div>
                                <label for="tipo_documento_avulso" class="block text-sm font-medium text-gray-700 mb-1">Tipo de documento</label>
                                <div class="relative">
                                    <div class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none">
                                        <i class="fas fa-folder-open text-gray-400"></i>
                                    </div>
                                    <select id="tipo_documento_avulso" name="tipo_documento" required class="pl-10 block w-full rounded-lg border-gray-300 bg-gray-50 border focus:bg-white focus:border-blue-500 focus:ring-blue-500 sm:text-sm py-2.5 transition-colors">
                                        <option value="">Selecione</option>
                                        <?php foreach($tiposDocumentos as $t): ?>
                                            <?php
                                                $tid = intval($t["tipo_nb_id"] ?? 0);
                                                $tnome = trim(strval($t["tipo_tx_nome"] ?? ""));
                                            ?>
                                            <?php if($tid > 0 && $tnome !== ""): ?>
                                                <option value="<?php echo htmlspecialchars((string)$tid); ?>"><?php echo htmlspecialchars($tnome); ?></option>
                                            <?php endif; ?>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </div>

                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Precisa de assinatura?</label>
                                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                    <label class="flex items-start gap-3 px-4 py-3 rounded-xl border border-gray-200 bg-white cursor-pointer">
                                        <input type="radio" name="documento_assinar" value="sim" checked class="mt-1 h-4 w-4 text-blue-600 border-gray-300 focus:ring-blue-500">
                                        <div>
                                            <div class="text-sm font-semibold text-gray-800">Sim</div>
                                            <div class="text-xs text-gray-500">Enviar para assinatura eletrônica.</div>
                                        </div>
                                    </label>
                                    <label class="flex items-start gap-3 px-4 py-3 rounded-xl border border-gray-200 bg-white cursor-pointer">
                                        <input type="radio" name="documento_assinar" value="nao" class="mt-1 h-4 w-4 text-blue-600 border-gray-300 focus:ring-blue-500">
                                        <div>
                                            <div class="text-sm font-semibold text-gray-800">Não</div>
                                            <div class="text-xs text-gray-500">Enviar por e-mail (sem assinatura).</div>
                                        </div>
                                    </label>
                                </div>
                            </div>

                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1" for="salvar_pasta_funcionario_avulso">Salvar na pasta do funcionário?</label>
                                <label class="flex items-start gap-3 px-4 py-3 rounded-xl border border-gray-200 bg-white cursor-pointer">
                                    <input type="checkbox" id="salvar_pasta_funcionario_avulso" name="salvar_pasta_funcionario" value="sim" class="mt-1 h-4 w-4 text-blue-600 border-gray-300 rounded focus:ring-blue-500">
                                    <div>
                                        <div class="text-sm font-semibold text-gray-800">Salvar e cadastrar</div>
                                        <div class="text-xs text-gray-500">Salva em <span class="font-semibold">arquivos/Funcionarios</span> e registra em <span class="font-semibold">Documentos</span> do funcionário.</div>
                                    </div>
                                </label>
                            </div>

                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1" for="validar_icp_avulso">Validade ICP-Brasil (opcional)</label>
                                <label class="flex items-start gap-3 px-4 py-3 rounded-xl border border-gray-200 bg-white cursor-pointer">
                                    <input type="checkbox" id="validar_icp_avulso" name="validar_icp" value="sim" class="mt-1 h-4 w-4 text-blue-600 border-gray-300 rounded focus:ring-blue-500">
                                    <div>
                                        <div class="text-sm font-semibold text-gray-800">Validar com ICP-Brasil</div>
                                        <div class="text-xs text-gray-500">Ative para aplicar validação/carimbo do tempo ICP-Brasil, elevando o nível de confiança jurídica do documento final.</div>
                                    </div>
                                </label>
                                <div id="icp_info_avulso" class="hidden mt-3 bg-emerald-50 border border-emerald-100 text-emerald-900 rounded-lg p-4">
                                    <div class="text-sm font-semibold flex items-center gap-2">
                                        <i class="fas fa-shield-alt"></i>
                                        Validação com ICP-Brasil
                                    </div>
                                    <div class="text-xs mt-1 leading-relaxed">
                                       Seu documento será assinado com ICP-BRASI dando válidade a o processo pela TECHPS após a assinatura do Signatário automaticamente.
                                    </div>
                                </div>
                            </div>

                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1" for="preservar_assinaturas_avulso">Múltiplas Assinaturas (opcional)</label>
                                <label class="flex items-start gap-3 px-4 py-3 rounded-xl border border-gray-200 bg-white cursor-pointer hover:bg-gray-50 transition-colors">
                                    <input type="checkbox" id="preservar_assinaturas_avulso" name="preservar_assinaturas" value="sim" class="mt-1 h-4 w-4 text-blue-600 border-gray-300 rounded focus:ring-blue-500">
                                    <div>
                                        <div class="text-sm font-semibold text-gray-800">Preservar assinaturas existentes no PDF</div>
                                        <div class="text-xs text-gray-500">Ative para manter assinaturas digitais anteriores já presentes no documento (como Gov.br / ICP), permitindo co-assinatura incremental. Se desmarcado, segue o fluxo normal.</div>
                                    </div>
                                </label>
                            </div>

                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1" for="prazo_expiracao_dias_avulso">Prazo de expiração do link</label>
                                <div class="relative">
                                    <div class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none">
                                        <i class="fas fa-clock text-gray-400"></i>
                                    </div>
                                    <select id="prazo_expiracao_dias_avulso" name="prazo_expiracao_dias" required class="pl-10 block w-full rounded-lg border-gray-300 bg-gray-50 border focus:bg-white focus:border-blue-500 focus:ring-blue-500 sm:text-sm py-2.5 transition-colors">
                                        <?php for($d = 1; $d <= 30; $d++): ?>
                                            <option value="<?php echo $d; ?>" <?php echo $d === 1 ? 'selected' : ''; ?>><?php echo $d; ?> dia<?php echo $d > 1 ? 's' : ''; ?></option>
                                        <?php endfor; ?>
                                    </select>
                                </div>
                                <p class="text-xs text-gray-500 mt-1">O link de assinatura expirará após este prazo.</p>
                            </div>

                            <div id="avulso_signatario_wrap">
                                <label id="avulso_label_nome" for="nome" class="block text-sm font-medium text-gray-700 mb-1">Nome do Signatário</label>
                                <div class="relative">
                                    <div class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none">
                                        <i class="fas fa-user text-gray-400"></i>
                                    </div>
                                    <input type="text" id="nome" name="nome" placeholder="Nome Completo" required 
                                        class="pl-10 block w-full rounded-lg border-gray-300 bg-gray-50 border focus:bg-white focus:border-blue-500 focus:ring-blue-500 sm:text-sm py-2.5 transition-colors">
                                </div>
                            </div>

                            <div id="avulso_signatario_wrap_email">
                                <label id="avulso_label_email" for="email" class="block text-sm font-medium text-gray-700 mb-1">E-mail do Signatário</label>
                                <div class="relative">
                                    <div class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none">
                                        <i class="fas fa-envelope text-gray-400"></i>
                                    </div>
                                    <input type="email" id="email" name="email" placeholder="email@exemplo.com" required
                                        class="pl-10 block w-full rounded-lg border-gray-300 bg-gray-50 border focus:bg-white focus:border-blue-500 focus:ring-blue-500 sm:text-sm py-2.5 transition-colors">
                                </div>
                            </div>

                            <div id="avulso_signatario_info" class="bg-blue-50 rounded-lg p-4 border border-blue-100 mt-4">
                                <p id="avulso_info_texto" class="text-blue-700 text-xs text-justify leading-relaxed">
                                    <i class="fas fa-info-circle mr-1"></i>
                                    O signatário receberá um e-mail com um link único e seguro para realizar a assinatura eletrônica do documento.
                                </p>
                            </div>

                            <input type="hidden" name="marcas_remetente" id="marcas_remetente_ind" value="[]">
                            <button type="button" onclick="abrirPosicionador('ind')"
                                class="w-full mt-4 mb-3 flex justify-center items-center py-2.5 px-4 border border-blue-200 rounded-lg text-sm font-semibold text-blue-700 bg-blue-50 hover:bg-blue-100 transition-colors">
                                <i class="fas fa-stamp mr-2"></i>
                                <span id="ind_resumo_marcas">Posicionar carimbos no documento (opcional)</span>
                            </button>

                            <button type="submit" id="btnEnviar" class="w-full flex justify-center py-3 px-4 border border-transparent rounded-lg shadow-sm text-sm font-bold text-white bg-green-600 hover:bg-green-700 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-green-500 transition-all transform hover:-translate-y-0.5">
                                <i class="fas fa-paper-plane mr-2 text-lg"></i> <span id="btnEnviarLabel">Enviar para Assinatura</span>
                            </button>
                        </div>
                    </div>
                </div>
            </form>
        </div>

        <div class="mt-6 text-center text-xs text-gray-400">
            <p><i class="fas fa-shield-alt mr-1"></i> Ambiente seguro. Ações registradas para fins de auditoria.</p>
        </div>

    </div>
</div>
<?php endif; ?>
<?php endif; ?>

<?php if($modoTela === "signatario_externo"): ?>
<?php
// Carregar empresas para o select
$empresasAssinatura = [];
$resEmpresas = mysqli_query($conn, "SELECT empr_nb_id, empr_tx_nome FROM empresa WHERE empr_tx_status = 'ativo' ORDER BY empr_tx_nome ASC");
if($resEmpresas){
    while($rowEmp = mysqli_fetch_assoc($resEmpresas)){
        $empresasAssinatura[] = $rowEmp;
    }
}
?>
<div class="font-sans">
    <div class="max-w-4xl mx-auto px-4 py-8">

        <div class="bg-white rounded-xl shadow-lg overflow-hidden border border-gray-100">

            <!-- Toggle Simples / Governança -->
            <div class="px-6 pt-5 pb-0 flex gap-2 border-b border-gray-100">
                <button type="button" id="btnModoSimples"
                    onclick="setModoExterno('simples')"
                    class="px-4 py-2 rounded-t-lg text-xs font-semibold border-b-2 border-blue-600 text-blue-600 bg-white transition-all">
                    Envio Simples
                </button>
                <button type="button" id="btnModoGov"
                    onclick="setModoExterno('governanca')"
                    class="px-4 py-2 rounded-t-lg text-xs font-semibold border-b-2 border-transparent text-gray-500 hover:text-gray-700 bg-white transition-all">
                    Com Governança
                </button>
            </div>

            <div class="flex flex-col lg:flex-row min-h-[480px]">

                <!-- Coluna esquerda: upload PDF -->
                <div class="lg:w-1/2 bg-gray-50 p-6 lg:p-8 flex flex-col border-b lg:border-b-0 lg:border-r border-gray-100 lg:self-start lg:h-[480px]">
                    <h3 class="text-lg font-bold text-gray-800 mb-1">Documento</h3>
                    <p class="text-xs text-gray-500 mb-5">Selecione o PDF que será enviado para assinatura.</p>

                    <div id="dropZoneExterno" class="relative border-2 border-dashed border-gray-300 rounded-xl p-8 text-center hover:border-blue-400 hover:bg-blue-50 transition-all cursor-pointer group flex-1 flex flex-col items-center justify-center"
                        onclick="document.getElementById('pdfInputExterno').click()"
                        ondragover="event.preventDefault();event.stopPropagation();this.classList.add('border-blue-400','bg-blue-50')"
                        ondragleave="event.preventDefault();event.stopPropagation();this.classList.remove('border-blue-400','bg-blue-50')"
                        ondrop="event.preventDefault();event.stopPropagation();this.classList.remove('border-blue-400','bg-blue-50');var f=event.dataTransfer.files[0];if(f){try{var dt=new DataTransfer();dt.items.add(f);document.getElementById('pdfInputExterno').files=dt.files;}catch(e){}handlePdfExterno(document.getElementById('pdfInputExterno'));}">
                        <input type="file" id="pdfInputExterno" name="arquivo" accept="application/pdf" class="hidden" form="formSignatarioExterno" onchange="handlePdfExterno(this)">
                        <i class="fas fa-file-pdf text-4xl text-gray-300 group-hover:text-blue-400 transition-colors mb-3"></i>
                        <p class="text-sm text-gray-500 group-hover:text-blue-600 transition-colors font-medium">Clique ou arraste o PDF aqui</p>
                        <p class="text-xs text-gray-400 mt-1">Apenas arquivos .pdf</p>
                        <span id="pdfNomeExterno" class="block text-sm font-semibold text-blue-600 mt-3"></span>
                    </div>

                    <!-- Botão Visualizar e Preview do PDF -->
                    <div id="pdfPreviewContainer" class="hidden mt-4">
                        <button type="button" id="btnVisualizarPdf" onclick="abrirPdfNovaAba()" class="w-full flex items-center justify-center gap-2 py-2 px-4 bg-blue-50 border border-blue-200 text-blue-700 rounded-lg text-sm font-medium hover:bg-blue-100 transition-colors">
                            <i class="fas fa-external-link-alt"></i> Visualizar Documento
                        </button>
                    </div>
                </div>

                <!-- Coluna direita: formulário -->
                <div class="lg:w-1/2 p-6 lg:p-8 flex flex-col justify-start bg-white overflow-y-auto">
                    <form id="formSignatarioExterno" action="processar_envio.php" method="POST" enctype="multipart/form-data">
                        <input type="hidden" name="modo_envio" id="ext_modo_envio" value="avulso">
                        <input type="hidden" name="redirect_to" value="nova_assinatura.php?modo=signatario_externo">
                        <input type="hidden" name="sign_nb_id" id="sign_nb_id_hidden" value="">

                        <div class="mb-4">
                            <h3 class="text-lg font-bold text-gray-800 mb-1" id="ext_titulo">Signatário Externo</h3>
                            <p class="text-sm text-gray-500" id="ext_subtitulo">Selecione o signatário ou preencha manualmente.</p>
                        </div>

                        <div class="space-y-4">

                            <!-- Tipo de documento -->
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Tipo de documento</label>
                                <div class="relative">
                                    <div class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none">
                                        <i class="fas fa-folder-open text-gray-400"></i>
                                    </div>
                                    <select name="tipo_documento" required id="ext_tipo_documento"
                                        onchange="verificarVencimentoExterno(this)"
                                        class="pl-10 block w-full rounded-lg border-gray-300 bg-gray-50 border focus:bg-white focus:border-blue-500 focus:ring-blue-500 sm:text-sm py-2.5 transition-colors">
                                        <option value="">Selecione</option>
                                        <?php foreach($tiposDocumentos as $t): 
                                            $tid = intval($t["tipo_nb_id"]); 
                                            $tnome = htmlspecialchars(trim($t["tipo_tx_nome"])); 
                                            $tvenc = $t["tipo_tx_vencimento"] ?? "nao";
                                        ?>
                                            <?php if($tid > 0 && $tnome !== ""): ?>
                                                <option value="<?php echo $tid; ?>" data-vencimento="<?php echo $tvenc; ?>"><?php echo $tnome; ?></option>
                                            <?php endif; ?>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </div>

                            <!-- Data de Vencimento (condicional) -->
                            <div id="ext_vencimento_wrapper" class="hidden">
                                <label class="block text-sm font-medium text-gray-700 mb-1">Data de Vencimento <span class="text-red-500">*</span></label>
                                <input type="date" name="data_vencimento" id="ext_data_vencimento"
                                    class="block w-full rounded-lg border-gray-300 bg-gray-50 border focus:bg-white focus:border-blue-500 focus:ring-blue-500 sm:text-sm py-2.5 transition-colors">
                                <p class="text-xs text-gray-400 mt-1">Este tipo de documento exige data de vencimento.</p>
                            </div>

                            <!-- Empresa -->
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Empresa</label>
                                <div class="relative">
                                    <div class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none">
                                        <i class="fas fa-building text-gray-400"></i>
                                    </div>
                                    <select name="empresa_id" id="ext_empresa_id" required
                                        class="pl-10 block w-full rounded-lg border-gray-300 bg-gray-50 border focus:bg-white focus:border-blue-500 focus:ring-blue-500 sm:text-sm py-2.5 transition-colors">
                                        <option value="">Selecione a empresa</option>
                                        <?php foreach($empresasAssinatura as $emp): ?>
                                            <option value="<?php echo intval($emp['empr_nb_id']); ?>"><?php echo htmlspecialchars($emp['empr_tx_nome']); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </div>

                            <!-- Salvar na pasta da empresa -->
                            <div>
                                <label class="flex items-start gap-3 px-4 py-3 rounded-xl border border-gray-200 bg-white cursor-pointer">
                                    <input type="checkbox" name="salvar_documentos_empresa" value="sim" checked class="mt-1 h-4 w-4 text-blue-600 border-gray-300 rounded focus:ring-blue-500">
                                    <div>
                                        <div class="text-sm font-semibold text-gray-800">Salvar na pasta da empresa</div>
                                        <div class="text-xs text-gray-500">O documento será salvo na pasta de documentos da empresa selecionada.</div>
                                    </div>
                                </label>
                            </div>

                            <!-- Validar ICP-Brasil -->
                            <div>
                                <label class="flex items-start gap-3 px-4 py-3 rounded-xl border border-gray-200 bg-white cursor-pointer">
                                    <input type="checkbox" name="validar_icp" value="sim" class="mt-1 h-4 w-4 text-blue-600 border-gray-300 rounded focus:ring-blue-500">
                                    <div>
                                        <div class="text-sm font-semibold text-gray-800">Validar com ICP-Brasil</div>
                                        <div class="text-xs text-gray-500">Aplica validação/carimbo do tempo ICP-Brasil, elevando o nível de confiança jurídica.</div>
                                    </div>
                                </label>
                            </div>

                            <!-- Preservar Assinaturas Existentes -->
                            <div>
                                <label class="flex items-start gap-3 px-4 py-3 rounded-xl border border-gray-200 bg-white cursor-pointer hover:bg-gray-50 transition-colors">
                                    <input type="checkbox" name="preservar_assinaturas" value="sim" class="mt-1 h-4 w-4 text-blue-600 border-gray-300 rounded focus:ring-blue-500">
                                    <div>
                                        <div class="text-sm font-semibold text-gray-800">Preservar assinaturas existentes no PDF</div>
                                        <div class="text-xs text-gray-500">Ative para manter assinaturas digitais anteriores já presentes no documento (como Gov.br / ICP). Por padrão, segue o fluxo normal.</div>
                                    </div>
                                </label>
                            </div>

                            <!-- ── BLOCO SIGNATÁRIO EXTERNO ── -->
                            <div id="bloco_externo" class="border border-blue-100 rounded-xl p-4 bg-blue-50/40 signatario-ordenavel">
                                <div class="flex items-center justify-between mb-3">
                                    <p class="text-xs font-semibold text-blue-700 uppercase flex items-center gap-1">
                                        <i class="fas fa-user-tie"></i> <span class="signatario-ordem-label text-blue-400 font-normal">1º</span> Signatário Externo
                                    </p>
                                    <div class="flex items-center gap-1">
                                        <span class="text-[10px] text-gray-400 uppercase tracking-wide mr-1">ordem</span>
                                        <button type="button" data-mover="up" onclick="moverSignatario(this, 'up')" class="btn-mover w-7 h-7 flex items-center justify-center rounded-md border border-gray-300 bg-white text-gray-500 hover:text-blue-600 hover:border-blue-400 transition-colors" title="Assinar antes (subir na ordem)"><i class="fas fa-chevron-up text-xs"></i></button>
                                        <button type="button" data-mover="down" onclick="moverSignatario(this, 'down')" class="btn-mover w-7 h-7 flex items-center justify-center rounded-md border border-gray-300 bg-white text-gray-500 hover:text-blue-600 hover:border-blue-400 transition-colors" title="Assinar depois (descer na ordem)"><i class="fas fa-chevron-down text-xs"></i></button>
                                    </div>
                                </div>

                                <!-- Select signatário -->
                                <div class="mb-3">
                                    <label class="block text-xs font-medium text-gray-600 mb-1">Selecionar cadastrado</label>
                                    <div class="relative">
                                        <div class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none">
                                            <i class="fas fa-address-card text-gray-400 text-xs"></i>
                                        </div>
                                        <select id="signatario_externo_select"
                                            class="pl-9 block w-full rounded-lg border-gray-300 bg-white border focus:bg-white focus:border-blue-500 focus:ring-blue-500 text-sm py-2 transition-colors">
                                            <option value="">— Selecionar cadastrado —</option>
                                            <?php foreach($signatariosExternos as $s): ?>
                                                <?php
                                                    $sid   = intval($s["sign_nb_id"]);
                                                    $snome = htmlspecialchars(trim($s["sign_tx_nome"]), ENT_QUOTES);
                                                    $semail= htmlspecialchars(trim($s["sign_tx_email"] ?? ""), ENT_QUOTES);
                                                    $scpf  = htmlspecialchars(trim($s["sign_tx_cpf"]  ?? ""), ENT_QUOTES);
                                                    $label = $snome;
                                                    if($scpf !== "") $label .= " — CPF: $scpf";
                                                ?>
                                                <option value="<?php echo $sid; ?>"
                                                    data-nome="<?php echo $snome; ?>"
                                                    data-email="<?php echo $semail; ?>"
                                                    data-cpf="<?php echo $scpf; ?>">
                                                    <?php echo $label; ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                </div>

                                <div class="grid grid-cols-1 gap-3">
                                    <div>
                                        <label class="block text-xs font-medium text-gray-600 mb-1">Nome</label>
                                        <input type="text" id="ext_nome" name="signatarios[0][nome]" required placeholder="Nome completo"
                                            class="block w-full rounded-lg border-gray-300 bg-white border focus:border-blue-500 focus:ring-blue-500 text-sm py-2 px-3 transition-colors">
                                    </div>
                                    <div>
                                        <label class="block text-xs font-medium text-gray-600 mb-1">E-mail</label>
                                        <input type="email" id="ext_email" name="signatarios[0][email]" required placeholder="email@exemplo.com"
                                            class="block w-full rounded-lg border-gray-300 bg-white border focus:border-blue-500 focus:ring-blue-500 text-sm py-2 px-3 transition-colors">
                                    </div>
                                    <div>
                                        <label class="block text-xs font-medium text-gray-600 mb-1">Papel na Assinatura</label>
                                        <select name="signatarios[0][funcao]" id="ext_funcao" onchange="toggleOutroPapel(this)" class="block w-full rounded-lg border-gray-300 bg-white border focus:border-blue-500 focus:ring-blue-500 text-sm py-2 px-3 transition-colors">
                                            <option value="Signatário Externo">Signatário</option>
                                            <option value="Testemunha">Testemunha</option>
                                            <option value="Responsável">Responsável</option>
                                            <option value="Representante Legal">Representante Legal</option>
                                            <option value="Fiador">Fiador</option>
                                            <option value="Parte Contratante">Parte Contratante</option>
                                            <option value="Parte Contratada">Parte Contratada</option>
                                            <option value="__outro__">Outro (digitar)</option>
                                        </select>
                                        <input type="text" class="hidden mt-2 block w-full rounded-lg border-gray-300 bg-white border focus:border-blue-500 focus:ring-blue-500 text-sm py-2 px-3 transition-colors" placeholder="Digite o papel..." data-papel-outro="0">
                                    </div>
                                </div>
                                <input type="hidden" name="signatarios[0][ordem]" value="1">
                                <input type="hidden" name="signatarios[0][enti_nb_id]" value="">
                            </div>

                            <!-- ── BLOCO RESPONSÁVEL INTERNO (só no modo governança) ── -->
                            <div id="bloco_responsavel" class="hidden border border-gray-200 rounded-xl p-4 bg-gray-50 signatario-ordenavel">
                                <div class="flex items-center justify-between mb-3">
                                    <p class="text-xs font-semibold text-gray-600 uppercase flex items-center gap-1">
                                        <i class="fas fa-user-shield"></i> <span class="signatario-ordem-label text-gray-400 font-normal">2º</span> Responsável Interno
                                    </p>
                                    <div class="flex items-center gap-1">
                                        <span class="text-[10px] text-gray-400 uppercase tracking-wide mr-1">ordem</span>
                                        <button type="button" data-mover="up" onclick="moverSignatario(this, 'up')" class="btn-mover w-7 h-7 flex items-center justify-center rounded-md border border-gray-300 bg-white text-gray-500 hover:text-blue-600 hover:border-blue-400 transition-colors" title="Assinar antes (subir na ordem)"><i class="fas fa-chevron-up text-xs"></i></button>
                                        <button type="button" data-mover="down" onclick="moverSignatario(this, 'down')" class="btn-mover w-7 h-7 flex items-center justify-center rounded-md border border-gray-300 bg-white text-gray-500 hover:text-blue-600 hover:border-blue-400 transition-colors" title="Assinar depois (descer na ordem)"><i class="fas fa-chevron-down text-xs"></i></button>
                                    </div>
                                </div>

                                <div class="mb-3">
                                    <label class="block text-xs font-medium text-gray-600 mb-1">Selecionar funcionário</label>
                                    <div class="relative">
                                        <div class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none">
                                            <i class="fas fa-id-badge text-gray-400 text-xs"></i>
                                        </div>
                                        <select id="resp_funcionario_select"
                                            class="pl-9 block w-full rounded-lg border-gray-300 bg-white border focus:bg-white focus:border-blue-500 focus:ring-blue-500 text-sm py-2 transition-colors">
                                            <option value="">— Selecionar funcionário —</option>
                                            <?php foreach($funcionarios as $f): ?>
                                                <?php
                                                    $fid   = intval($f["enti_nb_id"] ?? 0);
                                                    $fnome = htmlspecialchars(trim($f["enti_tx_nome"] ?? ""), ENT_QUOTES);
                                                    $femail= htmlspecialchars(trim($f["enti_tx_email"] ?? ""), ENT_QUOTES);
                                                    if($fid <= 0 || $fnome === "") continue;
                                                ?>
                                                <option value="<?php echo $fid; ?>"
                                                    data-nome="<?php echo $fnome; ?>"
                                                    data-email="<?php echo $femail; ?>">
                                                    <?php echo $fnome; ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                </div>

                                <div class="grid grid-cols-1 gap-3">
                                    <div>
                                        <label class="block text-xs font-medium text-gray-600 mb-1">Nome</label>
                                        <input type="text" id="resp_nome" name="signatarios[1][nome]" placeholder="Nome completo"
                                            class="block w-full rounded-lg border-gray-300 bg-white border focus:border-blue-500 focus:ring-blue-500 text-sm py-2 px-3 transition-colors">
                                    </div>
                                    <div>
                                        <label class="block text-xs font-medium text-gray-600 mb-1">E-mail</label>
                                        <input type="email" id="resp_email" name="signatarios[1][email]" placeholder="email@empresa.com"
                                            class="block w-full rounded-lg border-gray-300 bg-white border focus:border-blue-500 focus:ring-blue-500 text-sm py-2 px-3 transition-colors">
                                    </div>
                                    <div>
                                        <label class="block text-xs font-medium text-gray-600 mb-1">Papel na Assinatura</label>
                                        <select name="signatarios[1][funcao]" onchange="toggleOutroPapel(this)" class="block w-full rounded-lg border-gray-300 bg-white border focus:border-blue-500 focus:ring-blue-500 text-sm py-2 px-3 transition-colors">
                                            <option value="Responsável">Responsável</option>
                                            <option value="Testemunha">Testemunha</option>
                                            <option value="Signatário">Signatário</option>
                                            <option value="Representante Legal">Representante Legal</option>
                                            <option value="Fiador">Fiador</option>
                                            <option value="Parte Contratante">Parte Contratante</option>
                                            <option value="Parte Contratada">Parte Contratada</option>
                                            <option value="__outro__">Outro (digitar)</option>
                                        </select>
                                        <input type="text" class="hidden mt-2 block w-full rounded-lg border-gray-300 bg-white border focus:border-blue-500 focus:ring-blue-500 text-sm py-2 px-3 transition-colors" placeholder="Digite o papel..." data-papel-outro="1">
                                    </div>
                                </div>
                                <input type="hidden" name="signatarios[1][ordem]" value="2">
                                <input type="hidden" id="resp_enti_nb_id" name="signatarios[1][enti_nb_id]" value="">

                                <div class="mt-3 bg-yellow-50 border border-yellow-100 rounded-lg p-3">
                                    <p id="aviso_ordem_assinatura" class="text-yellow-700 text-xs">
                                        <i class="fas fa-info-circle mr-1"></i>
                                        <!-- Redação que vale para qualquer ordem: as setinhas deixam o
                                             remetente pôr qualquer signatário em primeiro, então citar
                                             "externo" e "responsável" pelo nome mentiria metade das vezes. -->
                                        Cada signatário só recebe o documento depois que o anterior assinar.
                                    </p>
                                </div>
                            </div>

                            <!-- Container ordenável para signatários (2º em diante) -->
                            <div id="signatarios_extras_container"></div>

                            <!-- Botão adicionar signatário -->
                            <div id="btn_add_signatario_wrapper" class="flex gap-2">
                                <button type="button" onclick="adicionarSignatario('interno')" class="flex-1 flex items-center justify-center gap-2 py-2 px-4 border-2 border-dashed border-gray-300 text-gray-500 rounded-lg text-sm font-medium hover:border-blue-400 hover:text-blue-600 hover:bg-blue-50 transition-colors">
                                    <i class="fas fa-user-plus"></i> + Interno
                                </button>
                                <button type="button" onclick="adicionarSignatario('externo')" class="flex-1 flex items-center justify-center gap-2 py-2 px-4 border-2 border-dashed border-purple-300 text-purple-500 rounded-lg text-sm font-medium hover:border-purple-400 hover:text-purple-600 hover:bg-purple-50 transition-colors">
                                    <i class="fas fa-user-tie"></i> + Externo
                                </button>
                            </div>

                            <div>
                                <label class="block text-xs font-medium text-gray-600 mb-1" for="prazo_expiracao_dias_externo">Prazo de expiração do link</label>
                                <select id="prazo_expiracao_dias_externo" name="prazo_expiracao_dias" required class="block w-full rounded-lg border-gray-300 bg-white border focus:border-blue-500 focus:ring-blue-500 text-sm py-2 px-3 transition-colors">
                                    <?php for($d = 1; $d <= 30; $d++): ?>
                                        <option value="<?php echo $d; ?>" <?php echo $d === 1 ? 'selected' : ''; ?>><?php echo $d; ?> dia<?php echo $d > 1 ? 's' : ''; ?></option>
                                    <?php endfor; ?>
                                </select>
                                <p class="text-xs text-gray-400 mt-1">O link de assinatura expirará após este prazo.</p>
                            </div>

                            <!-- Carimbos que o remetente reserva para cada signatário.
                                 O campo leva só posição e a ordem do signatário; o
                                 conteúdo é montado no servidor na hora da assinatura. -->
                            <input type="hidden" name="marcas_remetente" id="marcas_remetente_ext" value="[]">
                            <button type="button" onclick="abrirPosicionador('ext')"
                                class="w-full mb-3 flex justify-center items-center py-2.5 px-4 border border-blue-200 rounded-lg text-sm font-semibold text-blue-700 bg-blue-50 hover:bg-blue-100 transition-colors">
                                <i class="fas fa-stamp mr-2"></i>
                                <span id="ext_resumo_marcas">Posicionar carimbos no documento (opcional)</span>
                            </button>

                            <button type="submit" id="btnEnviarExterno"
                                class="w-full flex justify-center py-3 px-4 border border-transparent rounded-lg shadow-sm text-sm font-bold text-white bg-green-600 hover:bg-green-700 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-green-500 transition-all transform hover:-translate-y-0.5">
                                <i class="fas fa-paper-plane mr-2 text-lg"></i>
                                <span id="ext_btn_label">Enviar para Assinatura</span>
                            </button>
                        </div>
                    </form>
                </div>

            </div>
        </div>

        <div class="mt-6 text-center text-xs text-gray-400">
            <p><i class="fas fa-shield-alt mr-1"></i> Ambiente seguro. Ações registradas para fins de auditoria.</p>
        </div>

    </div>
</div>

<script>
// ── Modo simples / governança ──────────────────────────────────────────────
function verificarVencimentoExterno(select) {
    var opt = select.options[select.selectedIndex];
    var wrapper = document.getElementById('ext_vencimento_wrapper');
    var input = document.getElementById('ext_data_vencimento');
    if (!wrapper || !input) return;
    
    var exigeVencimento = opt && opt.dataset.vencimento === 'sim';
    if (exigeVencimento) {
        wrapper.classList.remove('hidden');
        input.required = true;
    } else {
        wrapper.classList.add('hidden');
        input.required = false;
        input.value = '';
    }
}

function setModoExterno(modo) {
    const isGov = modo === 'governanca';
    document.getElementById('ext_modo_envio').value = isGov ? 'governanca' : 'avulso';

    // Tabs
    document.getElementById('btnModoSimples').className = 'px-4 py-2 rounded-t-lg text-xs font-semibold border-b-2 transition-all ' +
        (!isGov ? 'border-blue-600 text-blue-600 bg-white' : 'border-transparent text-gray-500 hover:text-gray-700 bg-white');
    document.getElementById('btnModoGov').className = 'px-4 py-2 rounded-t-lg text-xs font-semibold border-b-2 transition-all ' +
        (isGov ? 'border-blue-600 text-blue-600 bg-white' : 'border-transparent text-gray-500 hover:text-gray-700 bg-white');

    // Bloco responsável
    const blocoResp = document.getElementById('bloco_responsavel');
    blocoResp.classList.toggle('hidden', !isGov);


    // Campos required do responsável
    const respNome  = document.getElementById('resp_nome');
    const respEmail = document.getElementById('resp_email');
    respNome.required  = isGov;
    respEmail.required = isGov;
    
    // Desabilitar campos do responsável no modo simples para não enviar no POST
    respNome.disabled  = !isGov;
    respEmail.disabled = !isGov;
    const respEntiId = document.getElementById('resp_enti_nb_id');
    if (respEntiId) respEntiId.disabled = !isGov;
    // Desabilitar os hidden fields de funcao e ordem do signatario[1]
    const blocoInputs = blocoResp.querySelectorAll('input[name^="signatarios[1]"]');
    blocoInputs.forEach(function(inp) { inp.disabled = !isGov; });

    // Mostrar/ocultar botão de adicionar signatário (sempre visível)
    var btnAddWrapper = document.getElementById('btn_add_signatario_wrapper');
    if (btnAddWrapper) btnAddWrapper.classList.remove('hidden');
    
    // Mostrar/ocultar signatários extras
    var extrasContainer = document.getElementById('signatarios_extras_container');
    if (extrasContainer) { extrasContainer.classList.remove('hidden'); }
    /* Os extras são irmãos do bloco externo, não filhos do container: procurar
       dentro dele não acharia nenhum e os campos ficariam desabilitados. */
    document.querySelectorAll('.signatario-extra').forEach(function (bloco) {
        bloco.querySelectorAll('input, select').forEach(function (inp) { inp.disabled = false; });
    });

    // Textos
    document.getElementById('ext_titulo').textContent    = isGov ? 'Envio com Governança' : 'Signatário Externo';
    document.getElementById('ext_subtitulo').textContent = isGov
        ? 'Use as setinhas para definir quem assina primeiro.'
        : 'Selecione o signatário ou preencha manualmente. Use as setinhas para definir quem assina primeiro.';
    document.getElementById('ext_btn_label').textContent = isGov
        ? 'Iniciar Processo de Assinatura'
        : 'Enviar para Assinatura';

    /* Ligar ou desligar a governança entra e tira o responsável da fila, então
       a numeração toda muda. Sem recalcular, o responsável entra como 2º com o
       valor cravado no HTML e empata com o extra que já era 2º — dois
       signatários com a mesma ordem, e o usort do processar_envio desempata
       sozinho, na sorte. */
    recalcularOrdens();
}

// ── Preenche signatário externo ao selecionar ──────────────────────────────
// Inicializar modo simples (desabilitar campos do responsável)
setModoExterno('simples');

// ── Toggle campo "Outro" no papel da assinatura ────────────────────────────
function toggleOutroPapel(selectEl) {
    var inputOutro = selectEl.parentElement.querySelector('input[data-papel-outro]');
    if (!inputOutro) return;
    
    if (selectEl.value === '__outro__') {
        inputOutro.classList.remove('hidden');
        inputOutro.required = true;
        inputOutro.focus();
        // Mudar o name do select para não enviar "__outro__"
        selectEl.name = '';
        inputOutro.name = selectEl.getAttribute('data-original-name') || selectEl.dataset.originalName || '';
        // Salvar o name original
        if (!selectEl.dataset.originalName) {
            // Pegar do name antes de limpar
        }
    } else {
        inputOutro.classList.add('hidden');
        inputOutro.required = false;
        inputOutro.value = '';
        inputOutro.name = '';
        // Restaurar name do select
        if (selectEl.dataset.originalName) {
            selectEl.name = selectEl.dataset.originalName;
        }
    }
}

// Inicializar data-original-name em todos os selects de funcao
document.querySelectorAll('select[name*="funcao"]').forEach(function(sel) {
    sel.dataset.originalName = sel.name;
    var inputOutro = sel.parentElement.querySelector('input[data-papel-outro]');
    if (inputOutro) inputOutro.name = '';
});

// Sobrescrever toggleOutroPapel com versão correta
function toggleOutroPapel(selectEl) {
    var inputOutro = selectEl.parentElement.querySelector('input[data-papel-outro]');
    if (!inputOutro) return;
    
    if (selectEl.value === '__outro__') {
        inputOutro.classList.remove('hidden');
        inputOutro.required = true;
        inputOutro.name = selectEl.dataset.originalName || selectEl.name;
        selectEl.dataset.savedName = selectEl.name;
        selectEl.name = '';
        inputOutro.focus();
    } else {
        inputOutro.classList.add('hidden');
        inputOutro.required = false;
        inputOutro.value = '';
        inputOutro.name = '';
        if (selectEl.dataset.savedName || selectEl.dataset.originalName) {
            selectEl.name = selectEl.dataset.originalName || selectEl.dataset.savedName;
        }
    }
}

// ── Adicionar/Remover signatários extras (governança) ──────────────────────
var _signatarioCount = 2; // Já temos 0 (externo) e 1 (responsável)

// Opções de funcionários para selects dinâmicos
var _funcionariosOptions = '<option value="">— Selecionar —</option>';
var respSelect = document.getElementById('resp_funcionario_select');
if (respSelect) {
    for (var i = 0; i < respSelect.options.length; i++) {
        var o = respSelect.options[i];
        _funcionariosOptions += '<option value="' + o.value + '" data-nome="' + (o.dataset.nome || '') + '" data-email="' + (o.dataset.email || '') + '">' + o.textContent + '</option>';
    }
}

// Opções de signatários externos para selects dinâmicos
var _externosOptions = '<option value="">— Selecionar cadastrado —</option>';
var extSelect = document.getElementById('signatario_externo_select');
if (extSelect) {
    for (var i = 0; i < extSelect.options.length; i++) {
        var o = extSelect.options[i];
        _externosOptions += '<option value="' + o.value + '" data-nome="' + (o.dataset.nome || '') + '" data-email="' + (o.dataset.email || '') + '" data-cpf="' + (o.dataset.cpf || '') + '">' + o.textContent + '</option>';
    }
}

function adicionarSignatario(tipo) {
    tipo = tipo || 'interno';
    _signatarioCount++;
    var idx = _signatarioCount - 1;
    var ordem = _signatarioCount;
    var container = document.getElementById('signatarios_extras_container');
    if (!container) return;

    var isExterno = (tipo === 'externo');
    var corBorda = isExterno ? 'border-purple-100' : 'border-gray-200';
    var corFundo = isExterno ? 'bg-purple-50/40' : 'bg-gray-50';
    var icone = isExterno ? 'fa-user-tie' : 'fa-user';
    var labelTipo = isExterno ? 'Externo' : 'Interno';
    var selectOptions = isExterno ? _externosOptions : _funcionariosOptions;
    var selectLabel = isExterno ? 'Selecionar signatário externo' : 'Selecionar funcionário';
    var funcaoDefault = isExterno ? 'Signatário Externo' : 'Signatário';

    var html = '<div class="border ' + corBorda + ' rounded-xl p-4 ' + corFundo + ' mt-4 signatario-extra signatario-ordenavel" id="signatario_extra_' + idx + '">'
        + '<div class="flex items-center justify-between mb-3">'
        + '<p class="text-xs font-semibold text-gray-600 uppercase flex items-center gap-1 signatario-label">'
        + '<i class="fas ' + icone + '"></i> <span class="signatario-ordem-label">' + ordem + 'º</span> Signatário <span class="text-xs font-normal text-gray-400">(' + labelTipo + ')</span>'
        + '</p>'
        + '<div class="flex items-center gap-1">'
        + '<span class="text-[10px] text-gray-400 uppercase tracking-wide mr-1">ordem</span>'
        + '<button type="button" data-mover="up" onclick="moverSignatario(this, \'up\')" class="btn-mover w-7 h-7 flex items-center justify-center rounded-md border border-gray-300 bg-white text-gray-500 hover:text-blue-600 hover:border-blue-400 transition-colors" title="Assinar antes (subir na ordem)"><i class="fas fa-chevron-up text-xs"></i></button>'
        + '<button type="button" data-mover="down" onclick="moverSignatario(this, \'down\')" class="btn-mover w-7 h-7 flex items-center justify-center rounded-md border border-gray-300 bg-white text-gray-500 hover:text-blue-600 hover:border-blue-400 transition-colors" title="Assinar depois (descer na ordem)"><i class="fas fa-chevron-down text-xs"></i></button>'
        + '<button type="button" onclick="removerSignatario(' + idx + ')" class="p-1 text-red-400 hover:text-red-600 transition-colors" title="Remover"><i class="fas fa-trash-alt"></i></button>'
        + '</div>'
        + '</div>'
        + '<div class="mb-3">'
        + '<label class="block text-xs font-medium text-gray-600 mb-1">' + selectLabel + '</label>'
        + '<select onchange="preencherSignatarioExtra(this, ' + idx + ')" class="block w-full rounded-lg border-gray-300 bg-white border focus:border-blue-500 focus:ring-blue-500 text-sm py-2 px-3 transition-colors">'
        + selectOptions
        + '</select>'
        + '</div>'
        + '<div class="grid grid-cols-1 gap-3">'
        + '<div><label class="block text-xs font-medium text-gray-600 mb-1">Nome</label>'
        + '<input type="text" name="signatarios[' + idx + '][nome]" required placeholder="Nome completo" class="block w-full rounded-lg border-gray-300 bg-white border focus:border-blue-500 focus:ring-blue-500 text-sm py-2 px-3 transition-colors"></div>'
        + '<div><label class="block text-xs font-medium text-gray-600 mb-1">E-mail</label>'
        + '<input type="email" name="signatarios[' + idx + '][email]" required placeholder="email@exemplo.com" class="block w-full rounded-lg border-gray-300 bg-white border focus:border-blue-500 focus:ring-blue-500 text-sm py-2 px-3 transition-colors"></div>'
        + '<div><label class="block text-xs font-medium text-gray-600 mb-1">Papel na Assinatura</label>'
        + '<select name="signatarios[' + idx + '][funcao]" data-original-name="signatarios[' + idx + '][funcao]" onchange="toggleOutroPapel(this)" class="block w-full rounded-lg border-gray-300 bg-white border focus:border-blue-500 focus:ring-blue-500 text-sm py-2 px-3 transition-colors">'
        + '<option value="' + funcaoDefault + '">' + (isExterno ? 'Signatário' : 'Signatário') + '</option>'
        + '<option value="Testemunha">Testemunha</option>'
        + '<option value="Responsável">Responsável</option>'
        + '<option value="Representante Legal">Representante Legal</option>'
        + '<option value="Fiador">Fiador</option>'
        + '<option value="Parte Contratante">Parte Contratante</option>'
        + '<option value="Parte Contratada">Parte Contratada</option>'
        + '<option value="__outro__">Outro (digitar)</option>'
        + '</select>'
        + '<input type="text" class="hidden mt-2 block w-full rounded-lg border-gray-300 bg-white border focus:border-blue-500 focus:ring-blue-500 text-sm py-2 px-3 transition-colors" placeholder="Digite o papel..." data-papel-outro="' + idx + '" name="">'
        + '</div>'
        + '</div>'
        + '<input type="hidden" class="signatario-ordem-input" name="signatarios[' + idx + '][ordem]" value="' + ordem + '">'
        + '<input type="hidden" name="signatarios[' + idx + '][enti_nb_id]" value="">'
        + '</div>';

    /* Entra como IRMÃO do bloco externo, não dentro do container de extras:
       setinha só troca de lugar com vizinho, e um extra preso num container
       próprio nunca alcançaria o externo para passar à frente dele. */
    var ancora = document.getElementById('btn_add_signatario_wrapper');
    if (ancora && ancora.parentNode) {
        ancora.insertAdjacentHTML('beforebegin', html);
    } else {
        container.insertAdjacentHTML('beforeend', html);
    }
    recalcularOrdens();
}

function removerSignatario(idx) {
    var el = document.getElementById('signatario_extra_' + idx);
    if (el) el.remove();
    recalcularOrdens();
}

// ── Mover signatário para cima ou para baixo ───────────────────────────────
/* Todos os blocos que entram na ordem de assinatura, na ordem em que estão na
   tela: o signatário externo, o responsável interno (só na governança) e os
   extras. São irmãos no mesmo pai de propósito — é isso que permite um único
   mecanismo de ordenação, em vez de um para os extras e outro para os fixos. */
function blocosOrdenaveis() {
    var externo = document.getElementById('bloco_externo');
    if (!externo || !externo.parentNode) { return []; }

    var lista = [];
    Array.prototype.forEach.call(externo.parentNode.children, function (el) {
        if (!el.classList || !el.classList.contains('signatario-ordenavel')) { return; }
        /* O responsável fica escondido fora da governança: escondido não assina,
           e entraria na contagem empurrando os outros. */
        if (el.classList.contains('hidden')) { return; }
        lista.push(el);
    });
    return lista;
}

// ── Mover signatário para cima ou para baixo ───────────────────────────────
function moverSignatario(btn, direcao) {
    var bloco = btn.closest('.signatario-ordenavel');
    if (!bloco) { return; }

    var blocos = blocosOrdenaveis();
    var i = blocos.indexOf(bloco);
    if (i < 0) { return; }

    /* Vizinho na LISTA, não no DOM: entre dois blocos ordenáveis pode haver
       outros elementos, e previousElementSibling cairia num deles. */
    var alvo = (direcao === 'up') ? blocos[i - 1] : blocos[i + 1];
    if (!alvo) { return; }   /* já é o primeiro, ou já é o último */

    var pai = bloco.parentNode;
    if (direcao === 'up') { pai.insertBefore(bloco, alvo); }
    else                  { pai.insertBefore(alvo, bloco); }

    recalcularOrdens();
}

// ── Recalcular ordens de todos os signatários ──────────────────────────────
//
// A ordem sai da posição na tela: o 1º de cima é o 1º a assinar. O
// processar_envio.php ordena pelo campo [ordem] e renumera, então não há nada
// de back-end aqui.
/* Uma setinha desligada precisa PARECER desligada: só o disabled do HTML não
   muda nada no visual, e o hover continuaria azulando um botão que não faz
   nada. Por isso o hover sai junto. */
function estadoDaSeta(btn, ativa) {
    if (!btn) { return; }
    btn.disabled = !ativa;
    btn.classList.toggle('opacity-30', !ativa);
    btn.classList.toggle('cursor-not-allowed', !ativa);
    btn.classList.toggle('hover:text-blue-600', ativa);
    btn.classList.toggle('hover:border-blue-400', ativa);
}

function recalcularOrdens() {
    var blocos = blocosOrdenaveis();

    /* Dois passos de propósito: lê TODAS as ordens antigas antes de escrever
       qualquer uma. Lendo e escrevendo no mesmo laço, o mapa sairia
       contaminado pelos valores que o próprio laço acabou de trocar. */
    var antigas = blocos.map(function (bloco) {
        var input = bloco.querySelector('input[name$="[ordem]"]');
        return input ? (parseInt(input.value, 10) || 0) : 0;
    });

    var mapa = {};
    blocos.forEach(function (bloco, i) {
        var nova  = i + 1;
        var input = bloco.querySelector('input[name$="[ordem]"]');
        var label = bloco.querySelector('.signatario-ordem-label');

        if (input) { input.value = nova; }
        if (label) { label.textContent = nova + 'º'; }
        if (antigas[i] > 0 && antigas[i] !== nova) { mapa[antigas[i]] = nova; }
    });

    /* Liga e desliga as setinhas conforme a posição na fila. Uma setinha sem
       destino ficava idêntica a uma que funciona: o remetente clicava, nada
       acontecia, e a leitura natural disso é que a ordenação está quebrada.
       Apagada, ela mostra sozinha que ali é a ponta da fila — e com um único
       signatário as duas ficam apagadas, que é a verdade. */
    blocos.forEach(function (bloco, i) {
        estadoDaSeta(bloco.querySelector('[data-mover="up"]'),   i > 0);
        estadoDaSeta(bloco.querySelector('[data-mover="down"]'), i < blocos.length - 1);
    });

    /* As marcas já posicionadas guardam o NÚMERO do signatário, não a pessoa.
       Sem remapear, um carimbo posto para quem era o 1º continuaria do 1º, que
       depois da troca é outra pessoa, e a assinatura cairia no lugar errado. */
    if (window.MarcasEditor && window.MarcasEditor.remapearDonos) {
        window.MarcasEditor.remapearDonos(mapa);
    }

    /* O seletor de dono da janela de posicionar lista "1. Fulano, 2. Beltrano";
       sem remontar, segue mostrando a ordem antiga. */
    if (window.marcasRemontarSeletorDonos) { window.marcasRemontarSeletorDonos(); }
}

function preencherSignatarioExtra(select, idx) {
    var opt = select.options[select.selectedIndex];
    var bloco = document.getElementById('signatario_extra_' + idx);
    if (!bloco) return;
    
    var nomeInput = bloco.querySelector('input[name="signatarios[' + idx + '][nome]"]');
    var emailInput = bloco.querySelector('input[name="signatarios[' + idx + '][email]"]');
    var entiInput = bloco.querySelector('input[name="signatarios[' + idx + '][enti_nb_id]"]');
    
    if (nomeInput) {
        nomeInput.value = opt.dataset.nome || '';
        nomeInput.readOnly = (opt.value !== '');
        nomeInput.classList.toggle('bg-gray-100', opt.value !== '');
        nomeInput.classList.toggle('cursor-not-allowed', opt.value !== '');
    }
    if (emailInput) {
        emailInput.value = opt.dataset.email || '';
        emailInput.readOnly = (opt.value !== '');
        emailInput.classList.toggle('bg-gray-100', opt.value !== '');
        emailInput.classList.toggle('cursor-not-allowed', opt.value !== '');
    }
    if (entiInput) entiInput.value = opt.value || '';
}

document.getElementById('signatario_externo_select')?.addEventListener('change', function () {
    const opt = this.options[this.selectedIndex];
    const nomeInput = document.getElementById('ext_nome');
    const emailInput = document.getElementById('ext_email');
    
    nomeInput.value  = opt.dataset.nome  || '';
    emailInput.value = opt.dataset.email || '';
    document.getElementById('sign_nb_id_hidden').value = opt.value || '';
    
    // Se selecionou um signatário cadastrado, travar os campos
    if (opt.value && opt.value !== '') {
        nomeInput.readOnly = true;
        emailInput.readOnly = true;
        nomeInput.classList.add('bg-gray-100', 'cursor-not-allowed');
        emailInput.classList.add('bg-gray-100', 'cursor-not-allowed');
        nomeInput.title = 'Campo preenchido automaticamente pelo signatário selecionado';
        emailInput.title = 'Campo preenchido automaticamente pelo signatário selecionado';
    } else {
        // Se limpou a seleção, liberar os campos
        nomeInput.readOnly = false;
        emailInput.readOnly = false;
        nomeInput.classList.remove('bg-gray-100', 'cursor-not-allowed');
        emailInput.classList.remove('bg-gray-100', 'cursor-not-allowed');
        nomeInput.title = '';
        emailInput.title = '';
    }
});

// ── Preenche responsável interno ao selecionar ────────────────────────────
document.getElementById('resp_funcionario_select')?.addEventListener('change', function () {
    const opt = this.options[this.selectedIndex];
    const respNome = document.getElementById('resp_nome');
    const respEmail = document.getElementById('resp_email');
    
    respNome.value  = opt.dataset.nome  || '';
    respEmail.value = opt.dataset.email || '';
    document.getElementById('resp_enti_nb_id').value = opt.value || '';
    
    // Travar campos se selecionou um funcionário
    if (opt.value && opt.value !== '') {
        respNome.readOnly = true;
        respEmail.readOnly = true;
        respNome.classList.add('bg-gray-100', 'cursor-not-allowed');
        respEmail.classList.add('bg-gray-100', 'cursor-not-allowed');
    } else {
        respNome.readOnly = false;
        respEmail.readOnly = false;
        respNome.classList.remove('bg-gray-100', 'cursor-not-allowed');
        respEmail.classList.remove('bg-gray-100', 'cursor-not-allowed');
    }
});

// ── Mostra nome do PDF selecionado e habilita preview ──────────────────────
var _pdfBlobUrl = null;

function handlePdfExterno(input) {
    const span = document.getElementById('pdfNomeExterno');
    const previewContainer = document.getElementById('pdfPreviewContainer');
    
    if (input.files && input.files[0]) {
        span.textContent = input.files[0].name;
        
        // Criar URL temporária para o PDF
        if (_pdfBlobUrl) URL.revokeObjectURL(_pdfBlobUrl);
        _pdfBlobUrl = URL.createObjectURL(input.files[0]);
        
        // Mostrar botão de visualizar
        if (previewContainer) {
            previewContainer.classList.remove('hidden');
        }
    } else {
        span.textContent = '';
        if (previewContainer) {
            previewContainer.classList.add('hidden');
        }
        if (_pdfBlobUrl) {
            URL.revokeObjectURL(_pdfBlobUrl);
            _pdfBlobUrl = null;
        }
    }
}

// ── Abre o PDF em nova aba ─────────────────────────────────────────────────
function abrirPdfNovaAba() {
    if (_pdfBlobUrl) {
        window.open(_pdfBlobUrl, '_blank');
    }
}

// ── Drag and Drop helper ───────────────────────────────────────────────────
function ativarDragDrop(zonaEl, inputEl, callbackFn) {
    if (!zonaEl || !inputEl) return;

    zonaEl.addEventListener('dragover', function(e) {
        e.preventDefault();
        e.stopPropagation();
        zonaEl.classList.add('border-blue-400', 'bg-blue-50');
    });

    zonaEl.addEventListener('dragleave', function(e) {
        e.preventDefault();
        e.stopPropagation();
        zonaEl.classList.remove('border-blue-400', 'bg-blue-50');
    });

    zonaEl.addEventListener('drop', function(e) {
        e.preventDefault();
        e.stopPropagation();
        zonaEl.classList.remove('border-blue-400', 'bg-blue-50');

        const files = e.dataTransfer && e.dataTransfer.files;
        if (!files || files.length === 0) return;

        const file = files[0];
        if (!file.name.toLowerCase().endsWith('.pdf')) {
            alert('Apenas arquivos PDF são permitidos.');
            return;
        }

        try {
            const dt = new DataTransfer();
            dt.items.add(file);
            inputEl.files = dt.files;
        } catch(err) {
            console.warn('DataTransfer não suportado neste browser.');
        }

        if (typeof callbackFn === 'function') callbackFn(inputEl);
    });
}

// ── Valida antes de enviar ─────────────────────────────────────────────────
document.getElementById('formSignatarioExterno')?.addEventListener('submit', function (e) {
    const pdf = document.getElementById('pdfInputExterno');
    if (!pdf || !pdf.files || pdf.files.length === 0) {
        e.preventDefault();
        alert('Selecione um arquivo PDF antes de enviar.');
        return;
    }
    const isGov = document.getElementById('ext_modo_envio').value === 'governanca';
    if (isGov) {
        const respNome  = document.getElementById('resp_nome').value.trim();
        const respEmail = document.getElementById('resp_email').value.trim();
        if (!respNome || !respEmail) {
            e.preventDefault();
            alert('Preencha o nome e e-mail do responsável interno.');
        }
    }
});
</script>
<?php endif; ?>

<?php
$baseAssets = rtrim(strval($baseContex ?? ""), "/");
if (isset($hasEnvPaths) && $hasEnvPaths) {
    $baseAssets = rtrim(strval($urlBase ?? "") . strval($_ENV["APP_PATH"] ?? ""), "/");
} else {
    $pos = strrpos($baseAssets, "/");
    $baseAssets = $pos !== false ? substr($baseAssets, 0, $pos) : $baseAssets;
}
?>

<link rel="stylesheet" href="<?php echo $baseAssets; ?>/contex20/assets/global/plugins/select2/css/select2.css">
<style>
    .select2-container{width:100%!important}
    .select2-container--default .select2-selection--single{height:42px;border-color:#d1d5db;border-radius:.5rem;background-color:#f9fafb}
    .select2-container--default .select2-selection--single .select2-selection__rendered{line-height:42px;padding-left:2.5rem;padding-right:2.5rem;color:#111827}
    .select2-container--default .select2-selection--single .select2-selection__arrow{height:42px;right:.5rem}
    .select2-container--default .select2-selection--single .select2-selection__placeholder{color:#9ca3af}
</style>
<script src="<?php echo $baseAssets; ?>/contex20/assets/global/plugins/jquery.min.js"></script>
<script src="<?php echo $baseAssets; ?>/contex20/assets/global/plugins/select2/js/select2.min.js"></script>
<script src="<?php echo $baseAssets; ?>/contex20/assets/global/plugins/select2/js/i18n/pt-BR.js"></script>

<script>
    // ── Preenche nome e e-mail ao selecionar funcionário (modo avulso) ──────
    function preencherDadosFuncionarioSelecionado() {
        const sel = document.getElementById("funcionario_select");
        const nome = document.getElementById("nome");
        const email = document.getElementById("email");
        const enti = document.getElementById("enti_nb_id");
        if(!sel || !nome || !email) return;
        const selectedValue = (sel.value || "").toString();
        let opt = null;
        if(sel.selectedOptions && sel.selectedOptions.length > 0){
            opt = sel.selectedOptions[0];
        } else if(sel.options && sel.options.length > 0){
            opt = sel.options[sel.selectedIndex] || null;
        }
        if(!opt && selectedValue !== ""){
            for(let i = 0; i < sel.options.length; i++){
                if(sel.options[i] && sel.options[i].value === selectedValue){
                    opt = sel.options[i];
                    break;
                }
            }
        }
        if(!opt || selectedValue === ""){
            nome.value = "";
            email.value = "";
            if(enti) enti.value = "";
            // Liberar campos para edição manual
            nome.readOnly = false;
            email.readOnly = false;
            nome.classList.remove('bg-gray-100', 'cursor-not-allowed');
            email.classList.remove('bg-gray-100', 'cursor-not-allowed');
            nome.title = '';
            email.title = '';
            return;
        }
        const n = opt.getAttribute("data-nome") || "";
        const e = opt.getAttribute("data-email") || "";
        nome.value = n;
        email.value = e;
        if(enti) enti.value = selectedValue;
        // Travar campos para não permitir edição
        nome.readOnly = true;
        email.readOnly = true;
        nome.classList.add('bg-gray-100', 'cursor-not-allowed');
        email.classList.add('bg-gray-100', 'cursor-not-allowed');
        nome.title = 'Campo preenchido automaticamente pelo funcionário selecionado';
        email.title = 'Campo preenchido automaticamente pelo funcionário selecionado';
    }

    // Inicializa Select2 no funcionario_select (jQuery já carregado aqui)
    if(window.jQuery && jQuery.fn && typeof jQuery.fn.select2 === "function"){
        const $func = jQuery("#funcionario_select");
        if($func.length){
            $func.select2({
                placeholder: "Selecionar funcionário",
                allowClear: true,
                width: "100%",
                language: "pt-BR",
                minimumResultsForSearch: 0,
                dropdownParent: jQuery("body")
            });
            $func.on("change select2:select select2:clear", preencherDadosFuncionarioSelecionado);
        }

        const $tipo = jQuery("#tipo_documento_avulso");
        if($tipo.length){
            $tipo.select2({
                placeholder: "Selecione",
                allowClear: true,
                width: "100%",
                language: "pt-BR",
                minimumResultsForSearch: 0,
                dropdownParent: jQuery("body")
            });
        }
    } else {
        // Fallback: evento nativo caso Select2 não esteja disponível
        const funcionarioSelect = document.getElementById("funcionario_select");
        if(funcionarioSelect){
            funcionarioSelect.addEventListener("change", preencherDadosFuncionarioSelecionado);
        }
    }

    function handleFileSelectMultipage(input) {
        if (input.files && input.files[0]) {
            const file = input.files[0];
            const fileNameElement = document.getElementById('fileNameMultipage');
            if(fileNameElement) fileNameElement.textContent = file.name;

            const btnUpload = document.getElementById('btnUploadMultipage');
            if(btnUpload) {
                btnUpload.disabled = false;
                btnUpload.classList.remove('bg-gray-300', 'cursor-not-allowed');
                btnUpload.classList.add('bg-blue-600', 'hover:bg-blue-700', 'text-white', 'cursor-pointer');
            }
        }
    }

    function handleFileSelect(input) {
        if (input.files && input.files[0]) {
            const file = input.files[0];
            const fileNameElement = document.getElementById('fileName');
            if(fileNameElement) fileNameElement.textContent = file.name;
            
            const btnUpload = document.getElementById('btnUpload');
            if(btnUpload) {
                btnUpload.disabled = false;
                btnUpload.classList.remove('bg-gray-300', 'cursor-not-allowed');
                btnUpload.classList.add('bg-blue-600', 'hover:bg-blue-700', 'text-white', 'cursor-pointer');
            }

            // Preview
            const url = URL.createObjectURL(file);
            const pdfPreview = document.getElementById('pdfPreview');
            if(pdfPreview) pdfPreview.src = url;

            // Preview na drop zone (antes de carregar)
            const previewAvulso = document.getElementById('pdfPreviewAvulso');
            const iframeAvulso = document.getElementById('pdfIframeAvulso');
            if (previewAvulso) previewAvulso.classList.remove('hidden');
            if (iframeAvulso) iframeAvulso.src = url;
        }
    }

    function togglePreviewPdfAvulso() {
        const viewer = document.getElementById('pdfViewerAvulso');
        const btn = document.getElementById('btnVisualizarPdfAvulso');
        if (!viewer) return;
        if (viewer.classList.contains('hidden')) {
            viewer.classList.remove('hidden');
            if (btn) btn.innerHTML = '<i class="fas fa-eye-slash"></i> Ocultar Documento';
        } else {
            viewer.classList.add('hidden');
            if (btn) btn.innerHTML = '<i class="fas fa-eye"></i> Visualizar Documento';
        }
    }

    const btnUpload = document.getElementById('btnUpload');
    if(btnUpload) {
        btnUpload.addEventListener('click', function(e) {
            e.preventDefault(); // Impede submissão (botão é type="button", mas por segurança)
            document.getElementById('uploadStep').style.display = 'none';
            document.getElementById('assinaturaStep').style.display = 'flex';
        });
    }

    // ── Ativa drag and drop em todas as zonas de upload ──────────────────
    // Zona avulso
    ativarDragDrop(
        document.getElementById('fileInput')?.closest('.border-dashed'),
        document.getElementById('fileInput'),
        handleFileSelect
    );
    // Zona lote (multipage)
    ativarDragDrop(
        document.getElementById('fileInputMultipage')?.closest('.border-dashed'),
        document.getElementById('fileInputMultipage'),
        handleFileSelectMultipage
    );
    // Zona signatário externo
    ativarDragDrop(
        document.getElementById('pdfInputExterno')?.closest('.border-dashed'),
        document.getElementById('pdfInputExterno'),
        handlePdfExterno
    );

    // A inicialização do Select2 e os eventos do funcionario_select
    // são feitos após o carregamento do jQuery/Select2 (ver bloco abaixo dos <script> externos)


    function atualizarLabelSepararEnviar() {
        const radios = document.querySelectorAll('input[name="documento_assinar"]');
        const label = document.getElementById('btnSepararEnviarLabel');
        if(!label || !radios || radios.length === 0) return;
        let val = "sim";
        radios.forEach(r => { if(r.checked) val = r.value; });
        label.textContent = (val === "nao") ? "Separar e enviar (sem assinatura)" : "Separar e enviar para assinatura";
    }

    document.addEventListener("change", function(e){
        if(e && e.target && e.target.name === "documento_assinar"){
            atualizarLabelSepararEnviar();
        }
    });
    atualizarLabelSepararEnviar();

    document.addEventListener("DOMContentLoaded", function () {
        const icpAvulso = document.getElementById("validar_icp_avulso");
        const icpInfoAvulso = document.getElementById("icp_info_avulso");
        const btnEnviarLabel = document.getElementById("btnEnviarLabel");
        const tituloDados = document.getElementById("avulso_titulo_dados");
        const subTituloDados = document.getElementById("avulso_subtitulo_dados");
        const labelNome = document.getElementById("avulso_label_nome");
        const labelEmail = document.getElementById("avulso_label_email");
        const infoTexto = document.getElementById("avulso_info_texto");
        const radiosAssinarAvulso = Array.from(document.querySelectorAll('input[name="documento_assinar"]'));
        const obterAssinarAvulso = () => {
            const el = document.querySelector('input[name="documento_assinar"]:checked');
            return el ? String(el.value || "sim") : "sim";
        };
        const atualizarAvulso = () => {
            if(!icpAvulso || !icpInfoAvulso) return;
            const assinar = obterAssinarAvulso();
            if(assinar !== "sim"){
                icpAvulso.checked = false;
                icpAvulso.disabled = true;
                icpInfoAvulso.classList.add("hidden");
                if(tituloDados){ tituloDados.textContent = "Dados do Destinatário"; }
                if(subTituloDados){ subTituloDados.textContent = "Informe quem receberá o documento por e-mail."; }
                if(labelNome){ labelNome.textContent = "Nome do Destinatário"; }
                if(labelEmail){ labelEmail.textContent = "E-mail do Destinatário"; }
                if(infoTexto){
                    infoTexto.innerHTML = '<i class="fas fa-info-circle mr-1"></i>O destinatário receberá o PDF por e-mail (sem precisar assinar).';
                }
                if(btnEnviarLabel){ btnEnviarLabel.textContent = "Enviar Documento"; }
                return;
            }
            icpAvulso.disabled = false;
            icpInfoAvulso.classList.toggle("hidden", !icpAvulso.checked);
            if(tituloDados){ tituloDados.textContent = "Dados do Signatário"; }
            if(subTituloDados){ subTituloDados.textContent = "Informe quem deverá assinar este documento."; }
            if(labelNome){ labelNome.textContent = "Nome do Signatário"; }
            if(labelEmail){ labelEmail.textContent = "E-mail do Signatário"; }
            if(infoTexto){
                infoTexto.innerHTML = '<i class="fas fa-info-circle mr-1"></i>O signatário receberá um e-mail com um link único e seguro para realizar a assinatura eletrônica do documento.';
            }
            if(btnEnviarLabel){ btnEnviarLabel.textContent = "Enviar para Assinatura"; }
        };
        if(icpAvulso){
            icpAvulso.addEventListener("change", atualizarAvulso);
            radiosAssinarAvulso.forEach(r => r.addEventListener("change", atualizarAvulso));
            atualizarAvulso();
        }

        const icpLote = document.getElementById("validar_icp_lote");
        const icpInfoLote = document.getElementById("icp_info_lote");
        const icpWrapLote = document.getElementById("validar_icp_lote_wrap");
        const radiosAssinar = Array.from(document.querySelectorAll('input[name="documento_assinar"]'));
        const obterAssinar = () => {
            const el = document.querySelector('input[name="documento_assinar"]:checked');
            return el ? String(el.value || "sim") : "sim";
        };
        const atualizarLote = () => {
            if(!icpLote || !icpInfoLote) return;
            const assinar = obterAssinar();
            if(assinar !== "sim"){
                icpLote.checked = false;
                icpLote.disabled = true;
                if(icpWrapLote){
                    icpWrapLote.classList.add("opacity-50", "cursor-not-allowed");
                }
                icpInfoLote.classList.add("hidden");
                return;
            }
            icpLote.disabled = false;
            if(icpWrapLote){
                icpWrapLote.classList.remove("opacity-50", "cursor-not-allowed");
            }
            icpInfoLote.classList.toggle("hidden", !icpLote.checked);
        };

        if(icpLote){
            icpLote.addEventListener("change", atualizarLote);
            radiosAssinar.forEach(r => r.addEventListener("change", atualizarLote));
            atualizarLote();
        }
    });
</script>

<?php
include_once "componentes/layout_footer.php";
?>

<script>
/* Trava de duplo envio: ao submeter qualquer formulário de envio desta tela, o
   botão é desabilitado e um segundo submit é ignorado. Antes, dois cliques
   rápidos criavam duas solicitações para a mesma pessoa. */
(function(){
    document.addEventListener("submit", function(evento){
        var form = evento.target;
        if(!form || form.tagName !== "FORM"){ return; }
        if(evento.defaultPrevented){ return; }   // validação do próprio form barrou

        if(form.dataset.enviando === "1"){
            evento.preventDefault();
            return;
        }
        form.dataset.enviando = "1";

        var botoes = form.querySelectorAll('button[type="submit"], input[type="submit"]');
        for(var i = 0; i < botoes.length; i++){
            var b = botoes[i];
            if(b.tagName === "BUTTON"){
                b.dataset.textoOriginal = b.innerHTML;
                b.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Enviando...';
            }
            b.disabled = true;
            b.classList.add("opacity-60", "cursor-not-allowed");
        }

        // Se o envio não sair (validação do navegador, erro de rede), libera de novo.
        setTimeout(function(){
            if(form.dataset.enviando !== "1"){ return; }
            form.dataset.enviando = "";
            for(var j = 0; j < botoes.length; j++){
                var bt = botoes[j];
                bt.disabled = false;
                bt.classList.remove("opacity-60", "cursor-not-allowed");
                if(bt.tagName === "BUTTON" && bt.dataset.textoOriginal){
                    bt.innerHTML = bt.dataset.textoOriginal;
                }
            }
        }, 20000);
    }, true);
})();
</script>

<!-- ══════════════════════════════════════════════════════════════════════
     Posicionador de carimbos do remetente.

     Mesmo editor da tela de assinatura (editor_marcas.js), em modo
     "remetente": aqui o PDF ainda não foi enviado, então o pdf.js lê os
     bytes do arquivo escolhido. Cada marca guarda a ORDEM do signatário no
     formulário, porque os assinantes só existem no banco depois do envio.
     ══════════════════════════════════════════════════════════════════════ -->
<div id="posicionadorModal" class="hidden fixed inset-0 z-[1000] bg-black/60 p-1 sm:p-3">
  <!-- Largura quase total: posicionar carimbo exige ver a pagina grande. -->
  <div class="bg-white rounded-xl shadow-2xl w-full h-full mx-auto flex flex-col overflow-hidden">
    <div class="flex items-center justify-between gap-3 px-4 py-3 border-b border-gray-200 bg-gray-50">
      <div>
        <h3 class="font-bold text-gray-800 text-sm sm:text-base">
          <i class="fas fa-stamp text-blue-600 mr-1"></i> Posicionar carimbos
        </h3>
        <p class="text-[11px] text-gray-500">
          Escolha o signatário, clique no botão do carimbo e arraste para o lugar.
          O que você reservar aqui aparece travado para quem assina.
        </p>
      </div>
      <button type="button" id="posFechar" class="text-gray-400 hover:text-gray-700 text-xl px-2">
        <i class="fas fa-times"></i>
      </button>
    </div>

    <div class="px-4 py-2 border-b border-gray-200 bg-white space-y-2">
      <div class="flex flex-wrap items-center gap-2">
        <label class="text-[11px] font-semibold text-gray-600 uppercase tracking-wide">Signatário</label>
        <select id="posDono" class="text-xs border border-gray-300 rounded px-2 py-1 bg-white font-semibold"></select>
        <span id="posDonoCor" class="inline-block w-3 h-3 rounded-full"></span>
      </div>
      <div class="flex flex-wrap items-center gap-1.5">
        <span class="text-[11px] font-semibold text-gray-500 uppercase tracking-wide mr-1">Adicionar</span>
        <button type="button" data-posmarca="rubrica" class="btn-pos"><i class="fas fa-pen-nib mr-1"></i>Rubrica</button>
        <button type="button" data-posmarca="assinatura" class="btn-pos"><i class="fas fa-signature mr-1"></i>Assinatura</button>
        <button type="button" data-posmarca="carimbo" class="btn-pos"><i class="fas fa-stamp mr-1"></i>Carimbo</button>
        <!-- CPF, RG e Data sairam da barra a pedido do cliente: o carimbo ja
             traz os tres. Os tipos continuam no marcas_helper.php para nao
             quebrar documento ja criado com essas marcas. -->
        <button type="button" data-posmarca="nome" class="btn-pos"><i class="fas fa-user mr-1"></i>Nome</button>
      </div>
      <div class="flex flex-wrap items-center gap-2">
        <button type="button" id="posRubricarTodas" class="btn-pos text-blue-700 bg-blue-50 border-blue-200">
          <i class="fas fa-layer-group mr-1"></i>Rubricar todas as páginas
        </button>
        <button type="button" id="posLimpar" class="btn-pos text-red-600 bg-red-50 border-red-200">
          <i class="fas fa-eraser mr-1"></i>Limpar
        </button>
        <!-- O select "clicar na página insere" saiu daqui: os botões de
             Adicionar acima passaram a fazer isso. Escolher o tipo em dois
             lugares diferentes era o que confundia — um soltava a marca longe,
             o outro esperava o clique. -->
        <span class="text-[11px] text-gray-500">
          <i class="fas fa-hand-pointer mr-1"></i>Escolha acima e clique no documento
        </span>
        <div class="flex items-center gap-1.5 ml-auto">
          <span class="text-[11px] text-gray-500">Zoom</span>
          <button type="button" id="posZoomMenos" class="btn-pos"><i class="fas fa-minus"></i></button>
          <span id="marcasZoomRotulo" class="text-[11px] font-semibold text-gray-700 w-10 text-center">100%</span>
          <button type="button" id="posZoomMais" class="btn-pos"><i class="fas fa-plus"></i></button>
          <button type="button" id="posZoomAjustar" class="btn-pos" title="Ajustar à largura"><i class="fas fa-arrows-left-right-to-line"></i></button>
        </div>
      </div>
      <p id="marcasResumo" class="text-[11px] text-gray-500">Nenhuma marca posicionada.</p>
    </div>

    <div id="marcasScroll" class="flex-1"></div>

    <div class="px-4 py-3 border-t border-gray-200 bg-gray-50 flex items-center justify-end gap-2">
      <button type="button" id="posCancelar" class="px-4 py-2 text-sm font-semibold text-gray-600 hover:text-gray-800">
        Cancelar
      </button>
      <button type="button" id="posConfirmar" class="px-5 py-2 text-sm font-bold text-white bg-blue-600 hover:bg-blue-700 rounded-lg shadow-sm">
        <i class="fas fa-check mr-1"></i> Usar estas posições
      </button>
    </div>
  </div>
</div>

<style>
#marcasScroll { overflow: auto; background: #e5e7eb; padding: 12px; display: flex; flex-direction: column; align-items: center; gap: 14px; overscroll-behavior: contain; }
.pdf-pagina { position: relative; background: #fff; box-shadow: 0 1px 4px rgba(0,0,0,.18); flex: 0 0 auto; }
.pdf-pagina canvas { display: block; }
.pdf-camada { position: absolute; inset: 0; touch-action: none; }
.pdf-pagina-bloqueada .pdf-camada { cursor: not-allowed; }
.pdf-pagina-bloqueada::after { content: ''; position: absolute; inset: 0; background: repeating-linear-gradient(45deg, rgba(0,0,0,.035) 0 8px, transparent 8px 16px); pointer-events: none; }
.pdf-numero { position: absolute; left: 0; right: 0; bottom: -11px; text-align: center; font-size: 10px; color: #6b7280; }
.marca { position: absolute; border: 1.5px dashed #2563eb; background: rgba(37,99,235,.06); cursor: move; touch-action: none; box-sizing: border-box; }
.marca-bloco { background: rgba(255,255,255,.92); border-style: solid; }
.marca-sel { box-shadow: 0 0 0 2px rgba(37,99,235,.25); }
.marca-corpo { width: 100%; height: 100%; display: flex; align-items: center; justify-content: flex-start; padding: 1px 3px; font-size: 9px; line-height: 1.15; color: #111827; white-space: pre-line; overflow: hidden; pointer-events: none; }
.marca-aviso { color: #9ca3af; font-style: italic; }
.marca-alca { position: absolute; right: -7px; bottom: -7px; width: 16px; height: 16px; border-radius: 4px; background: #2563eb; color: #fff; font-size: 8px; display: flex; align-items: center; justify-content: center; cursor: nwse-resize; touch-action: none; }
.marca-excluir { position: absolute; right: -8px; top: -8px; width: 17px; height: 17px; border-radius: 50%; background: #dc2626; color: #fff; font-size: 9px; line-height: 1; border: none; cursor: pointer; display: flex; align-items: center; justify-content: center; }
.marca-etiqueta { position: absolute; left: 0; top: -15px; font-size: 9px; color: #1d4ed8; white-space: nowrap; pointer-events: none; }
.marca-anterior, .marca-obrigatoria { position: absolute; pointer-events: none; }
.btn-pos { font-size: 11px; font-weight: 600; color: #374151; background: #fff; border: 1px solid #d1d5db; border-radius: 4px; padding: 3px 7px; }
.btn-pos:hover { background: #eff6ff; border-color: #93c5fd; color: #1d4ed8; }
@media (max-width: 640px) {
  .btn-pos { font-size: 12px; padding: 5px 9px; }
  .marca-alca { width: 22px; height: 22px; right: -10px; bottom: -10px; }
  .marca-excluir { width: 22px; height: 22px; right: -11px; top: -11px; font-size: 11px; }
}
</style>

<script src="vendor_js/pdf.min.js"></script>
<?php $edV = @filemtime(__DIR__ . "/editor_marcas.js"); ?>
<script src="editor_marcas.js?v=<?php echo $edV ? $edV : time(); ?>"></script>
<script>
/* ──────────────────────────────────────────────────────────────────────────
   Posicionador: abre o modal com o PDF que o remetente escolheu e devolve as
   posições para o campo oculto do formulário.
   ────────────────────────────────────────────────────────────────────────── */
(function () {
    var modal = document.getElementById('posicionadorModal');
    if (!modal || !window.MarcasEditor) { return; }

    var Ed = window.MarcasEditor;
    var fluxoAtual = 'ext';
    var iniciado = false;

    /* De onde vem o arquivo e para onde vai o resultado, por fluxo. */
    var FLUXOS = {
        ext: { input: 'pdfInputExterno', campo: 'marcas_remetente_ext', resumo: 'ext_resumo_marcas' },
        ind: { input: 'fileInput',       campo: 'marcas_remetente_ind', resumo: 'ind_resumo_marcas' }
    };

    function avisar(titulo, texto, icone) {
        if (window.Swal) {
            Swal.fire({ icon: icone || 'info', title: titulo, text: texto, confirmButtonColor: '#3b82f6' });
        } else {
            console.warn(titulo + ': ' + texto);
        }
    }

    /* Nome dos signatários do formulário, na ordem - é o que amarra a marca. */
    function signatariosDoFormulario() {
        var lista = [];
        document.querySelectorAll('input[name^="signatarios"][name$="[nome]"]').forEach(function (campo) {
            var bloco = campo.closest('div');
            var ordemInput = null;
            while (bloco && !ordemInput) {
                ordemInput = bloco.querySelector('input[name$="[ordem]"]');
                bloco = bloco.parentElement;
            }
            var ordem = ordemInput ? (parseInt(ordemInput.value, 10) || 0) : 0;
            var nome = String(campo.value || '').trim();
            if (ordem > 0) { lista.push({ ordem: ordem, nome: nome }); }
        });

        /* Fluxo individual: há um único signatário, de ordem 1. */
        if (lista.length === 0) {
            var nomeSimples = document.getElementById('nome');
            lista.push({ ordem: 1, nome: nomeSimples ? String(nomeSimples.value || '').trim() : '' });
        }

        lista.sort(function (a, b) { return a.ordem - b.ordem; });
        var vistos = {};
        return lista.filter(function (s) {
            if (vistos[s.ordem]) { return false; }
            vistos[s.ordem] = true;
            return true;
        });
    }

    function montarSeletorDonos() {
        var sel = document.getElementById('posDono');
        var anterior = sel.value;
        sel.innerHTML = '';
        signatariosDoFormulario().forEach(function (s) {
            var o = document.createElement('option');
            o.value = s.ordem;
            o.textContent = s.ordem + '. ' + (s.nome || '(sem nome ainda)');
            sel.appendChild(o);
        });
        if (sel.options.length === 0) {
            var u = document.createElement('option');
            u.value = '1';
            u.textContent = '1. Signatário';
            sel.appendChild(u);
        }
        if (anterior) { sel.value = anterior; }
        if (!sel.value) { sel.selectedIndex = 0; }
        aplicarDono();
    }

    /* A troca de quem assina primeiro é função global do formulário, fora
       deste escopo, e precisa remontar o seletor: trocada a ordem, os rótulos
       "1. Fulano / 2. Beltrano" ficariam mostrando o contrário do que vale. */
    window.marcasRemontarSeletorDonos = montarSeletorDonos;

    function aplicarDono() {
        var sel = document.getElementById('posDono');
        var ordem = Ed.definirDono(sel.value || 1);
        var bolinha = document.getElementById('posDonoCor');
        if (bolinha) { bolinha.style.background = Ed.corDoDono(ordem); }
    }

    window.abrirPosicionador = function (fluxo) {
        fluxoAtual = FLUXOS[fluxo] ? fluxo : 'ext';
        var cfg = FLUXOS[fluxoAtual];
        var input = document.getElementById(cfg.input);
        var arquivo = input && input.files && input.files[0] ? input.files[0] : null;

        if (!arquivo) {
            return avisar('Escolha o PDF primeiro',
                'Anexe o documento para poder marcar onde cada assinatura vai ficar.', 'info');
        }

        modal.classList.remove('hidden');
        montarSeletorDonos();

        if (iniciado) {
            /* Reabrir depois de a janela ter mudado de tamanho: redesenha as
               paginas na largura atual. */
            requestAnimationFrame(function () { Ed.ajustarLargura(); });
            return;
        }

        /* pdf.js recebe os bytes do arquivo local: o PDF ainda não foi
           enviado, então não há URL no servidor para ler. */
        var leitor = new FileReader();
        leitor.onload = function () {
            Ed.iniciar(leitor.result, { modo: 'remetente', workerSrc: 'vendor_js/pdf.worker.min.js' })
                .then(function (ok) {
                    iniciado = !!ok;
                    if (!ok) {
                        avisar('Não foi possível abrir o PDF',
                            'O arquivo pode estar protegido por senha ou corrompido.', 'warning');
                    }
                });
        };
        leitor.onerror = function () {
            avisar('Não foi possível ler o arquivo', 'Tente anexar o PDF novamente.', 'error');
        };
        leitor.readAsArrayBuffer(arquivo);
    };

    function fechar() { modal.classList.add('hidden'); }

    document.getElementById('posFechar').addEventListener('click', fechar);
    document.getElementById('posCancelar').addEventListener('click', fechar);
    document.getElementById('posDono').addEventListener('change', aplicarDono);

    document.getElementById('posConfirmar').addEventListener('click', function () {
        var cfg = FLUXOS[fluxoAtual];
        var campo = document.getElementById(cfg.campo);
        var marcas = Ed.coletar();
        if (campo) { campo.value = JSON.stringify(marcas); }

        var resumo = document.getElementById(cfg.resumo);
        if (resumo) {
            resumo.textContent = marcas.length === 0
                ? 'Posicionar carimbos no documento (opcional)'
                : (marcas.length === 1 ? '1 carimbo posicionado - alterar'
                                       : marcas.length + ' carimbos posicionados - alterar');
        }
        fechar();
    });

    modal.querySelectorAll('[data-posmarca]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            if (!Ed.pronto()) {
                return avisar('Documento ainda carregando', 'Aguarde o documento aparecer.', 'info');
            }
            /* Arma o tipo. A marca nasce onde o remetente clicar no documento,
               e não mais na página à vista a 80% da altura. */
            Ed.armar(btn.getAttribute('data-posmarca'));
        });
    });

    document.getElementById('posRubricarTodas').addEventListener('click', function () {
        if (!Ed.pronto()) {
            return avisar('Documento ainda carregando', 'Aguarde o documento aparecer.', 'info');
        }
        if (Ed.rubricarTodas() === 0) {
            avisar('Nada a acrescentar',
                'Este signatário já tem rubrica reservada em todas as páginas.', 'info');
        }
    });

    document.getElementById('posLimpar').addEventListener('click', function () { Ed.limpar(); });

    /* Trocar o PDF depois de posicionar zera o editor e o campo oculto: as
       marcas do documento antigo não podem seguir com o documento novo. */
    Object.keys(FLUXOS).forEach(function (fluxo) {
        var cfg = FLUXOS[fluxo];
        var input = document.getElementById(cfg.input);
        if (!input) { return; }
        input.addEventListener('change', function () {
            if (!iniciado) { return; }
            Ed.reiniciar();
            iniciado = false;
            var campo = document.getElementById(cfg.campo);
            if (campo) { campo.value = '[]'; }
            var resumo = document.getElementById(cfg.resumo);
            if (resumo) { resumo.textContent = 'Posicionar carimbos no documento (opcional)'; }
        });
    });
    document.getElementById('posZoomMenos').addEventListener('click', function () { Ed.zoom(Ed.zoomAtual() - 0.25); });
    document.getElementById('posZoomMais').addEventListener('click', function () { Ed.zoom(Ed.zoomAtual() + 0.25); });
    document.getElementById('posZoomAjustar').addEventListener('click', function () { Ed.zoom(1); });
})();
</script>
