<?php
$interno = true;

header("Content-Type: application/json; charset=utf-8");
ob_start();

$GLOBALS["__assinatura_json_sent"] = false;

register_shutdown_function(function (): void {
    $err = error_get_last();
    if (!$err) {
        return;
    }
    $fatalTypes = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];
    if (!in_array(intval($err["type"] ?? 0), $fatalTypes, true)) {
        return;
    }
    if (!empty($GLOBALS["__assinatura_json_sent"])) {
        return;
    }

    while (ob_get_level() > 0) {
        @ob_end_clean();
    }

    http_response_code(500);
    header("Content-Type: application/json; charset=utf-8");
    echo json_encode(
        [
            "status" => "error",
            "message" => "Erro interno ao processar a assinatura.",
            "detail" => ($err["message"] ?? "") . " em " . ($err["file"] ?? "") . ":" . ($err["line"] ?? "")
        ],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
});

include __DIR__ . "/../conecta.php";
include __DIR__ . "/email_config.php";

$phpmailerPath = __DIR__ . "/../../PHPMailer/src/";
$phpmailerCandidates = [
    $phpmailerPath,
    __DIR__ . "/../../../PHPMailer/src/",
    dirname(__DIR__, 2) . "/PHPMailer/src/"
];
foreach ($phpmailerCandidates as $base) {
    $base = rtrim(str_replace("\\", "/", strval($base)), "/") . "/";
    if (file_exists($base . "Exception.php") && file_exists($base . "PHPMailer.php") && file_exists($base . "SMTP.php")) {
        require_once $base . "Exception.php";
        require_once $base . "PHPMailer.php";
        require_once $base . "SMTP.php";
        break;
    }
}

$helperPath = __DIR__ . "/email_helper.php";
if (file_exists($helperPath)) {
    require_once $helperPath;
}

$finalizacaoPath = __DIR__ . "/processar_finalizacao.php";
if (file_exists($finalizacaoPath)) {
    require_once $finalizacaoPath;
}

function logDebug(string $message): void {
    $path = __DIR__ . "/log_assinar.txt";
    $ts = date("Y-m-d H:i:s");
    @file_put_contents($path, "[{$ts}] {$message}\n", FILE_APPEND);
}

function jsonError(string $message, int $code = 400): void {
    $GLOBALS["__assinatura_json_sent"] = true;
    http_response_code($code);
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
    echo json_encode(["status" => "error", "message" => $message], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function ensureAssinaturaTables(mysqli $conn): void {
    $res = mysqli_query($conn, "SHOW TABLES LIKE 'solicitacoes_assinatura'");
    if ($res && mysqli_num_rows($res) == 0) {
        $sql = "CREATE TABLE IF NOT EXISTS solicitacoes_assinatura (
            id INT AUTO_INCREMENT PRIMARY KEY,
            token VARCHAR(64) NOT NULL UNIQUE,
            email VARCHAR(255) NOT NULL,
            nome VARCHAR(255),
            caminho_arquivo VARCHAR(255) NOT NULL,
            nome_arquivo_original VARCHAR(255),
            tipo_documento_id INT NULL,
            validar_icp ENUM('sim','nao') NOT NULL DEFAULT 'nao',
            data_solicitacao DATETIME DEFAULT CURRENT_TIMESTAMP,
            expires_at DATETIME NULL,
            status VARCHAR(50) DEFAULT 'pendente',
            id_documento VARCHAR(100),
            data_assinatura DATETIME NULL,
            status_final VARCHAR(50) DEFAULT 'pendente'
        )";
        mysqli_query($conn, $sql);
    } else {
        $cols = [
            "nome" => "ALTER TABLE solicitacoes_assinatura ADD COLUMN nome VARCHAR(255)",
            "nome_arquivo_original" => "ALTER TABLE solicitacoes_assinatura ADD COLUMN nome_arquivo_original VARCHAR(255)",
            "tipo_documento_id" => "ALTER TABLE solicitacoes_assinatura ADD COLUMN tipo_documento_id INT NULL",
            "validar_icp" => "ALTER TABLE solicitacoes_assinatura ADD COLUMN validar_icp ENUM('sim','nao') NOT NULL DEFAULT 'nao'",
            "expires_at" => "ALTER TABLE solicitacoes_assinatura ADD COLUMN expires_at DATETIME NULL",
            "data_assinatura" => "ALTER TABLE solicitacoes_assinatura ADD COLUMN data_assinatura DATETIME NULL",
            "status_final" => "ALTER TABLE solicitacoes_assinatura ADD COLUMN status_final VARCHAR(50) DEFAULT 'pendente'",
            "empresa_id" => "ALTER TABLE solicitacoes_assinatura ADD COLUMN empresa_id INT NULL",
            "salvar_documentos_empresa" => "ALTER TABLE solicitacoes_assinatura ADD COLUMN salvar_documentos_empresa ENUM('sim','nao') NOT NULL DEFAULT 'nao'",
            "prazo_expiracao_dias" => "ALTER TABLE solicitacoes_assinatura ADD COLUMN prazo_expiracao_dias INT NOT NULL DEFAULT 1",
            "preservar_assinaturas" => "ALTER TABLE solicitacoes_assinatura ADD COLUMN preservar_assinaturas ENUM('sim','nao') NOT NULL DEFAULT 'nao'"
        ];
        foreach ($cols as $col => $ddl) {
            $check = mysqli_query($conn, "SHOW COLUMNS FROM solicitacoes_assinatura LIKE '{$col}'");
            if ($check && mysqli_num_rows($check) == 0) {
                mysqli_query($conn, $ddl);
            }
        }

        $hasCreatedAt = false;
        $chkCreatedAt = mysqli_query($conn, "SHOW COLUMNS FROM solicitacoes_assinatura LIKE 'created_at'");
        if($chkCreatedAt && mysqli_num_rows($chkCreatedAt) > 0){
            $hasCreatedAt = true;
        }
        $baseExpr = $hasCreatedAt
            ? "COALESCE(NULLIF(created_at,'0000-00-00 00:00:00'), NULLIF(data_solicitacao,'0000-00-00 00:00:00'))"
            : "NULLIF(data_solicitacao,'0000-00-00 00:00:00')";
        @mysqli_query($conn, "UPDATE solicitacoes_assinatura SET expires_at = DATE_ADD({$baseExpr}, INTERVAL 24 HOUR) WHERE (expires_at IS NULL OR expires_at = '0000-00-00 00:00:00') AND {$baseExpr} IS NOT NULL AND (prazo_expiracao_dias IS NULL OR prazo_expiracao_dias <> 0)");
    }

    $resA = mysqli_query($conn, "SHOW TABLES LIKE 'assinantes'");
    if ($resA && mysqli_num_rows($resA) == 0) {
        $sql = "CREATE TABLE IF NOT EXISTS assinantes (
            id INT AUTO_INCREMENT PRIMARY KEY,
            id_solicitacao INT NOT NULL,
            enti_nb_id INT NULL,
            nome VARCHAR(255) NOT NULL,
            email VARCHAR(255) NOT NULL,
            cpf VARCHAR(20),
            funcao VARCHAR(100),
            ordem INT NOT NULL DEFAULT 1,
            token VARCHAR(64) NOT NULL UNIQUE,
            status VARCHAR(50) DEFAULT 'pendente',
            data_assinatura DATETIME NULL,
            ip VARCHAR(45),
            metadados TEXT,
            salvar_documento_funcionario ENUM('sim','nao') NOT NULL DEFAULT 'nao',
            INDEX (id_solicitacao),
            INDEX (token)
        )";
        mysqli_query($conn, $sql);
    } else {
        $cols = [
            "enti_nb_id" => "ALTER TABLE assinantes ADD COLUMN enti_nb_id INT NULL AFTER id_solicitacao",
            "cpf" => "ALTER TABLE assinantes ADD COLUMN cpf VARCHAR(20)",
            "funcao" => "ALTER TABLE assinantes ADD COLUMN funcao VARCHAR(100)",
            "ordem" => "ALTER TABLE assinantes ADD COLUMN ordem INT NOT NULL DEFAULT 1",
            "data_assinatura" => "ALTER TABLE assinantes ADD COLUMN data_assinatura DATETIME NULL",
            "ip" => "ALTER TABLE assinantes ADD COLUMN ip VARCHAR(45)",
            "metadados" => "ALTER TABLE assinantes ADD COLUMN metadados TEXT",
            "salvar_documento_funcionario" => "ALTER TABLE assinantes ADD COLUMN salvar_documento_funcionario ENUM('sim','nao') NOT NULL DEFAULT 'nao'"
        ];
        foreach ($cols as $col => $ddl) {
            $check = mysqli_query($conn, "SHOW COLUMNS FROM assinantes LIKE '{$col}'");
            if ($check && mysqli_num_rows($check) == 0) {
                mysqli_query($conn, $ddl);
            }
        }
    }

    $resS = mysqli_query($conn, "SHOW TABLES LIKE 'assinatura_eletronica'");
    if ($resS && mysqli_num_rows($resS) == 0) {
        $sql = "CREATE TABLE IF NOT EXISTS assinatura_eletronica (
            id INT AUTO_INCREMENT PRIMARY KEY,
            nome VARCHAR(255),
            email VARCHAR(255),
            cpf VARCHAR(20),
            rg VARCHAR(50),
            data_assinatura DATETIME NULL,
            ip_address VARCHAR(45),
            user_agent TEXT,
            latitude VARCHAR(50),
            longitude VARCHAR(50),
            hash_assinatura VARCHAR(64),
            id_documento VARCHAR(100),
            caminho_arquivo VARCHAR(255)
        )";
        mysqli_query($conn, $sql);
    } else {
        $cols = [
            "nome" => "ALTER TABLE assinatura_eletronica ADD COLUMN nome VARCHAR(255) NULL",
            "email" => "ALTER TABLE assinatura_eletronica ADD COLUMN email VARCHAR(255) NULL",
            "cpf" => "ALTER TABLE assinatura_eletronica ADD COLUMN cpf VARCHAR(20) NULL",
            "rg" => "ALTER TABLE assinatura_eletronica ADD COLUMN rg VARCHAR(50) NULL",
            "data_assinatura" => "ALTER TABLE assinatura_eletronica ADD COLUMN data_assinatura DATETIME NULL",
            "ip_address" => "ALTER TABLE assinatura_eletronica ADD COLUMN ip_address VARCHAR(45) NULL",
            "user_agent" => "ALTER TABLE assinatura_eletronica ADD COLUMN user_agent TEXT NULL",
            "latitude" => "ALTER TABLE assinatura_eletronica ADD COLUMN latitude VARCHAR(50) NULL",
            "longitude" => "ALTER TABLE assinatura_eletronica ADD COLUMN longitude VARCHAR(50) NULL",
            "hash_assinatura" => "ALTER TABLE assinatura_eletronica ADD COLUMN hash_assinatura VARCHAR(64) NULL",
            "id_documento" => "ALTER TABLE assinatura_eletronica ADD COLUMN id_documento VARCHAR(100) NULL",
            "caminho_arquivo" => "ALTER TABLE assinatura_eletronica ADD COLUMN caminho_arquivo VARCHAR(255) NULL"
        ];
        foreach ($cols as $col => $ddl) {
            $check = mysqli_query($conn, "SHOW COLUMNS FROM assinatura_eletronica LIKE '{$col}'");
            if ($check && mysqli_num_rows($check) == 0) {
                try {
                    mysqli_query($conn, $ddl);
                } catch (Throwable $e) {
                }
            }
        }
    }
}

function normalizarCpf(string $cpf): string {
    return preg_replace('/\D+/', '', $cpf) ?? "";
}

function normalizarRg(string $rg): string {
    $rg = strtoupper(trim($rg));
    return preg_replace('/[^0-9A-Z]+/', '', $rg) ?? "";
}

function parseDataHora(string $value): string {
    $v = trim($value);
    if ($v === "") {
        return date("Y-m-d H:i:s");
    }
    $ts = strtotime($v);
    if ($ts === false) {
        return date("Y-m-d H:i:s");
    }
    return date("Y-m-d H:i:s", $ts);
}

function assinatura_salvarDocumentoEmpresa(
    mysqli $conn,
    int $empresaId,
    int $tipoDocumentoId,
    string $caminhoFinal,
    string $nomeArquivoOriginal
): void {
    if ($empresaId <= 0 || $caminhoFinal === "") {
        return;
    }

    $rootEmpresa = dirname(__DIR__) . "/arquivos/docu_empresa/" . $empresaId . "/";
    if (!is_dir($rootEmpresa)) {
        @mkdir($rootEmpresa, 0777, true);
    }

    $nomeBase = $nomeArquivoOriginal !== "" ? $nomeArquivoOriginal : basename($caminhoFinal);
    $nomeBase = preg_replace('/[^\p{L}\p{N}\s\.\-\_]/u', '_', basename($nomeBase));
    if (strtolower(pathinfo($nomeBase, PATHINFO_EXTENSION)) !== "pdf") {
        $nomeBase .= ".pdf";
    }

    $destAbs = rtrim(str_replace("\\", "/", $rootEmpresa), "/") . "/" . $nomeBase;
    $rel = "arquivos/docu_empresa/" . $empresaId . "/" . $nomeBase;

    $srcAbs = __DIR__ . "/" . ltrim($caminhoFinal, "/\\");
    if (!file_exists($srcAbs)) {
        return;
    }

    if (file_exists($destAbs)) {
        $info = pathinfo($nomeBase);
        $baseName = strval($info["filename"] ?? "documento");
        $ext = isset($info["extension"]) && $info["extension"] !== "" ? "." . $info["extension"] : ".pdf";
        $nomeBase = $baseName . "_" . time() . $ext;
        $destAbs = rtrim(str_replace("\\", "/", $rootEmpresa), "/") . "/" . $nomeBase;
        $rel = "arquivos/docu_empresa/" . $empresaId . "/" . $nomeBase;
    }

    if (!@copy($srcAbs, $destAbs)) {
        return;
    }

    $nomeDoc = strval(pathinfo($nomeBase, PATHINFO_FILENAME));
    if ($nomeDoc === "") {
        $nomeDoc = "Documento assinado";
    }

    $descricao = "Documento assinado eletronicamente.";
    $dataCadastro = date("Y-m-d H:i:s");
    $usuarioCadastro = 0;

    $docId = 0;
    $stmtFind = @mysqli_prepare($conn, "SELECT docu_nb_id FROM documento_empresa WHERE empr_nb_id = ? AND docu_tx_caminho = ? LIMIT 1");
    if ($stmtFind) {
        mysqli_stmt_bind_param($stmtFind, "is", $empresaId, $rel);
        @mysqli_stmt_execute($stmtFind);
        $rowDoc = @mysqli_fetch_assoc(mysqli_stmt_get_result($stmtFind));
        mysqli_stmt_close($stmtFind);
        $docId = intval($rowDoc["docu_nb_id"] ?? 0);
    }

    if ($docId > 0) {
        $stmtUp = @mysqli_prepare(
            $conn,
            "UPDATE documento_empresa
                SET
                    docu_tx_assinado = 'sim',
                    docu_tx_tipo = NULLIF(?,0),
                    docu_tx_descricao = CASE WHEN docu_tx_descricao IS NULL OR TRIM(docu_tx_descricao) = '' THEN ? ELSE docu_tx_descricao END
            WHERE docu_nb_id = ?
            LIMIT 1"
        );
        if ($stmtUp) {
            mysqli_stmt_bind_param($stmtUp, "isi", $tipoDocumentoId, $descricao, $docId);
            @mysqli_stmt_execute($stmtUp);
            mysqli_stmt_close($stmtUp);
        }
        return;
    }

    $stmtIns = @mysqli_prepare(
        $conn,
        "INSERT INTO documento_empresa
            (empr_nb_id, docu_tx_nome, docu_tx_descricao, docu_tx_dataCadastro, docu_tx_datavencimento, docu_tx_tipo, docu_nb_sbgrupo, docu_tx_usuarioCadastro, docu_tx_assinado, docu_tx_visivel, docu_tx_caminho)
        VALUES
            (?, ?, ?, ?, NULL, NULLIF(?,0), NULL, ?, 'sim', 'sim', ?)"
    );
    if ($stmtIns) {
        mysqli_stmt_bind_param($stmtIns, "isssiis", $empresaId, $nomeDoc, $descricao, $dataCadastro, $tipoDocumentoId, $usuarioCadastro, $rel);
        @mysqli_stmt_execute($stmtIns);
        mysqli_stmt_close($stmtIns);
    }
}

function assinatura_entregarParaFuncionarioEFinalizarNotificacao(
    mysqli $conn,
    int $idSolicitacao,
    string $caminhoFinal,
    string $emailSolicitacao,
    string $nomeArquivoOriginal,
    int $tipoDocumentoId,
    string $docIdGlobal,
    bool $sendEmailFinal = true
): void {
    if (function_exists("assinatura_inserirDocumentoFuncionario") && function_exists("assinatura_sanitizarNomeArquivo") && function_exists("assinatura_obterEntidadeIdPorCpfOuEmail")) {
        $docRow = [
            "email" => $emailSolicitacao,
            "nome_arquivo_original" => $nomeArquivoOriginal,
            "tipo_documento_id" => $tipoDocumentoId
        ];

        $srcAbs = __DIR__ . "/" . ltrim($caminhoFinal, "/\\");
        if ($idSolicitacao > 0 && $caminhoFinal !== "" && file_exists($srcAbs)) {
            $entidadesSalvar = [];

            $stmtList = mysqli_prepare(
                $conn,
                "SELECT enti_nb_id, cpf, email, ordem, salvar_documento_funcionario
                 FROM assinantes
                 WHERE id_solicitacao = ?
                 ORDER BY ordem ASC, id ASC"
            );
            if ($stmtList) {
                mysqli_stmt_bind_param($stmtList, "i", $idSolicitacao);
                mysqli_stmt_execute($stmtList);
                $resList = mysqli_stmt_get_result($stmtList);
                if ($resList) {
                    while ($a = mysqli_fetch_assoc($resList)) {
                        $salvarDoc = strtolower(trim(strval($a["salvar_documento_funcionario"] ?? "nao"))) === "sim";
                        if (!$salvarDoc) {
                            continue;
                        }

                        $entiId = intval($a["enti_nb_id"] ?? 0);
                        if ($entiId <= 0) {
                            $cpf = trim(strval($a["cpf"] ?? ""));
                            $emailAss = trim(strval($a["email"] ?? ""));
                            $emailSol = trim(strval($docRow["email"] ?? ""));
                            $entiId = assinatura_obterEntidadeIdPorCpfOuEmail($conn, $cpf, $emailAss, $emailSol);
                        }

                        if ($entiId > 0) {
                            $entidadesSalvar[$entiId] = true;
                        }
                    }
                }
                mysqli_stmt_close($stmtList);
            }

            foreach (array_keys($entidadesSalvar) as $entidadeId) {
                $entidadeId = intval($entidadeId);
                if ($entidadeId <= 0) {
                    continue;
                }

                $root = dirname(__DIR__) . "/arquivos/Funcionarios/" . $entidadeId . "/";
                if (!is_dir($root)) {
                    @mkdir($root, 0777, true);
                }

                $nomeSafe = assinatura_sanitizarNomeArquivo($nomeArquivoOriginal !== "" ? $nomeArquivoOriginal : basename($caminhoFinal));
                if (strtolower(pathinfo($nomeSafe, PATHINFO_EXTENSION)) !== "pdf") {
                    $nomeSafe .= ".pdf";
                }

                $destBase = rtrim(str_replace("\\", "/", $root), "/") . "/" . $nomeSafe;
                $dest = $destBase;
                $rel = "arquivos/Funcionarios/" . $entidadeId . "/" . $nomeSafe;

                $hasRegistroMesmoCaminho = false;
                $stmtDoc = @mysqli_prepare($conn, "SELECT docu_nb_id FROM documento_funcionario WHERE docu_nb_entidade = ? AND docu_tx_caminho = ? LIMIT 1");
                if ($stmtDoc) {
                    mysqli_stmt_bind_param($stmtDoc, "is", $entidadeId, $rel);
                    @mysqli_stmt_execute($stmtDoc);
                    $rowDoc = @mysqli_fetch_assoc(mysqli_stmt_get_result($stmtDoc));
                    mysqli_stmt_close($stmtDoc);
                    $hasRegistroMesmoCaminho = !empty($rowDoc["docu_nb_id"]);
                }

                if (file_exists($dest) && !$hasRegistroMesmoCaminho) {
                    $info = pathinfo($nomeSafe);
                    $baseName = strval($info["filename"] ?? "documento");
                    $ext = isset($info["extension"]) ? ("." . $info["extension"]) : ".pdf";
                    $dest = rtrim(str_replace("\\", "/", $root), "/") . "/" . $baseName . "_" . $idSolicitacao . "_" . time() . $ext;
                    $nomeSafe = basename($dest);
                    $rel = "arquivos/Funcionarios/" . $entidadeId . "/" . $nomeSafe;
                }

                if (@copy($srcAbs, $dest)) {
                    assinatura_inserirDocumentoFuncionario($conn, $entidadeId, $tipoDocumentoId, $nomeSafe, $rel);
                }
            }
        }
    }

    if ($sendEmailFinal && class_exists("PHPMailer\\PHPMailer\\PHPMailer") && function_exists("enviarEmailFinalizacao")) {
        enviarEmailFinalizacao($conn, $idSolicitacao, $docIdGlobal !== "" ? $docIdGlobal : strval($idSolicitacao), $caminhoFinal);
    }
}

if (($_SERVER["REQUEST_METHOD"] ?? "") !== "POST") {
    jsonError("Método inválido.", 405);
}

ensureAssinaturaTables($conn);
require_once __DIR__ . "/tipo_assinatura_helper.php";
require_once __DIR__ . "/marcas_helper.php";
require_once __DIR__ . "/assinatura_incremental_helper.php";
assinatura_garantirColunasRubrica($conn);
assinaturaMarcas_garantirEstrutura($conn);

$token = trim(strval($_POST["token_solicitacao"] ?? ""));
if ($token === "") {
    jsonError("Token inválido.");
}

$cpf = trim(strval($_POST["cpf"] ?? ""));
$rg = trim(strval($_POST["rg"] ?? ""));
$nome = trim(strval($_POST["nome"] ?? ""));
$latitude = trim(strval($_POST["latitude"] ?? ""));
$longitude = trim(strval($_POST["longitude"] ?? ""));
$deviceInfo = trim(strval($_POST["device_info"] ?? ""));
$hash = trim(strval($_POST["hash_assinatura"] ?? ""));
$dataHora = parseDataHora(strval($_POST["data_hora"] ?? ""));
$rubricaDataUrl = strval($_POST["rubrica"] ?? "");
$marcasBrutas = strval($_POST["marcas"] ?? "");

$arquivo = $_FILES["arquivo_assinado"] ?? null;

$sql = "SELECT a.*, s.id as solicitacao_id, s.email as email_solicitacao, s.nome_arquivo_original, s.tipo_documento_id, s.validar_icp, s.caminho_arquivo, s.id_documento as doc_id_global, s.expires_at, s.modo_envio, s.empresa_id, s.salvar_documentos_empresa, s.preservar_assinaturas
        FROM assinantes a
        JOIN solicitacoes_assinatura s ON a.id_solicitacao = s.id
        WHERE a.token = ?
        LIMIT 1";
$stmt = mysqli_prepare($conn, $sql);
if (!$stmt) {
    jsonError("Falha ao preparar consulta do token.");
}
mysqli_stmt_bind_param($stmt, "s", $token);
mysqli_stmt_execute($stmt);
$row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
mysqli_stmt_close($stmt);

if (!$row) {
    jsonError("Solicitação não encontrada.", 404);
}

$idSolicitacao = intval($row["solicitacao_id"] ?? 0);
if ($idSolicitacao <= 0) {
    jsonError("Solicitação inválida.");
}

$docIdGlobal = trim(strval($row["doc_id_global"] ?? ""));
$emailSolicitacao = trim(strval($row["email_solicitacao"] ?? ""));
$nomeArquivoOriginal = trim(strval($row["nome_arquivo_original"] ?? ""));
$tipoDocumentoId = intval($row["tipo_documento_id"] ?? 0);
$validarIcp = strtolower(trim(strval($row["validar_icp"] ?? "nao"))) === "sim" ? "sim" : "nao";
$postPreservar = trim(strval($_POST["preservar_assinatura_existente"] ?? ""));
$caminhoOrigRow = trim(strval($row["caminho_arquivo"] ?? ""));
$origAbs = function_exists("assinatura_resolverArquivoAbs") ? assinatura_resolverArquivoAbs($caminhoOrigRow) : "";
$origTemAssinatura = ($origAbs !== "" && file_exists($origAbs) && function_exists("assinatura_pdfTemAssinaturaDigital") && assinatura_pdfTemAssinaturaDigital($origAbs));
$preservarConfig = (strtolower(trim(strval($row["preservar_assinaturas"] ?? "nao"))) === "sim") || ($postPreservar === "1");
$devePreservar = ($preservarConfig && $origTemAssinatura);
$preservarDbVal = (strtolower(trim(strval($row["preservar_assinaturas"] ?? "nao"))) === "sim") ? "sim" : "nao";
$modoEnvio = strtolower(trim(strval($row["modo_envio"] ?? "")));

$statusAss = strtolower(trim(strval($row["status"] ?? "")));
$jaAssinado = ($statusAss === "assinado");
$warning = $jaAssinado ? "Este link já foi utilizado para assinatura." : "";
$protocolo = "";
$caminhoRel = "";
$idAssinatura = 0;

if ($jaAssinado) {
    $metadados = [];
    $metadadosRaw = strval($row["metadados"] ?? "");
    if ($metadadosRaw !== "") {
        $tmp = json_decode($metadadosRaw, true);
        if (is_array($tmp)) {
            $metadados = $tmp;
        }
    }
    $protocolo = trim(strval($metadados["hash"] ?? ""));
    if ($protocolo === "") {
        $protocolo = $hash !== "" ? $hash : bin2hex(random_bytes(16));
    }

    $dataHoraDb = trim(strval($row["data_assinatura"] ?? ""));
    if ($dataHoraDb !== "") {
        $dataHora = $dataHoraDb;
    }

    $caminhoRel = trim(strval($row["caminho_arquivo"] ?? ""));
}

$expiresRaw = trim(strval($row["expires_at"] ?? ""));
if (!$jaAssinado && $expiresRaw !== "" && $expiresRaw !== "0000-00-00 00:00:00") {
    try {
        $exp = new DateTimeImmutable($expiresRaw, new DateTimeZone("UTC"));
        $now = new DateTimeImmutable("now", new DateTimeZone("UTC"));
        if ($now > $exp) {
            jsonError("Link expirado. Solicite um novo envio.", 410);
        }
    } catch (Throwable $e) {
        $expTs = strtotime($expiresRaw . " UTC");
        if ($expTs && time() > $expTs) {
            jsonError("Link expirado. Solicite um novo envio.", 410);
        }
    }
}

$ordem = intval($row["ordem"] ?? 1);
if ($ordem > 1) {
    $ordemAnterior = $ordem - 1;
    $stmtPrev = mysqli_prepare($conn, "SELECT status FROM assinantes WHERE id_solicitacao = ? AND ordem = ? LIMIT 1");
    if ($stmtPrev) {
        mysqli_stmt_bind_param($stmtPrev, "ii", $idSolicitacao, $ordemAnterior);
        mysqli_stmt_execute($stmtPrev);
        $prev = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtPrev));
        mysqli_stmt_close($stmtPrev);
        $prevStatus = strtolower(trim(strval($prev["status"] ?? "")));
        if ($prevStatus !== "assinado") {
            jsonError("Aguardando assinatura anterior.", 409);
        }
    }
}

if (!$jaAssinado) {
    $entiId = intval($row["enti_nb_id"] ?? 0);
    $cpfCad = "";
    $rgCad = "";
    if ($entiId > 0) {
        $stmtCad = mysqli_prepare($conn, "SELECT enti_tx_cpf, enti_tx_rg FROM entidade WHERE enti_nb_id = ? LIMIT 1");
        if ($stmtCad) {
            mysqli_stmt_bind_param($stmtCad, "i", $entiId);
            mysqli_stmt_execute($stmtCad);
            $cad = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtCad));
            mysqli_stmt_close($stmtCad);
            if (is_array($cad)) {
                $cpfCad = trim(strval($cad["enti_tx_cpf"] ?? ""));
                $rgCad = trim(strval($cad["enti_tx_rg"] ?? ""));
            }
        }
    } else {
        /* O e-mail conferido é o DESTE assinante, não o da solicitação.
           s.email guarda o primeiro da fila, então, numa solicitação com
           governança, o segundo signatário sem enti_nb_id era checado contra o
           CPF e o RG do primeiro — e nunca conseguia assinar, com a mensagem
           de que os dados "não conferem com o cadastro". Com um assinante só os
           dois e-mails são o mesmo, e nada muda. */
        $emailDoAssinante = trim(strval($row["email"] ?? ""));
        if ($emailDoAssinante === "" || !filter_var($emailDoAssinante, FILTER_VALIDATE_EMAIL)) {
            $emailDoAssinante = $emailSolicitacao;
        }
        $em = strtolower(trim($emailDoAssinante));
    }

    if ($entiId <= 0 && isset($em) && $em !== "" && filter_var($em, FILTER_VALIDATE_EMAIL)) {
        // Tenta primeiro na tabela de funcionários
        $stmtCad = mysqli_prepare($conn, "SELECT enti_tx_cpf, enti_tx_rg FROM entidade WHERE LOWER(TRIM(enti_tx_email)) = ? LIMIT 1");
        if ($stmtCad) {
            mysqli_stmt_bind_param($stmtCad, "s", $em);
            mysqli_stmt_execute($stmtCad);
            $cad = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtCad));
            mysqli_stmt_close($stmtCad);
            if (is_array($cad)) {
                $cpfCad = trim(strval($cad["enti_tx_cpf"] ?? ""));
                $rgCad = trim(strval($cad["enti_tx_rg"] ?? ""));
            }
        }
        // Se não encontrou na entidade, tenta na tabela de signatários externos
        if ($cpfCad === "" && $rgCad === "") {
            $stmtExt = mysqli_prepare($conn, "SELECT sign_tx_cpf, sign_tx_rg FROM signatarios_externos WHERE LOWER(TRIM(sign_tx_email)) = ? AND sign_tx_status = 'ativo' LIMIT 1");
            if ($stmtExt) {
                mysqli_stmt_bind_param($stmtExt, "s", $em);
                mysqli_stmt_execute($stmtExt);
                $cadExt = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtExt));
                mysqli_stmt_close($stmtExt);
                if (is_array($cadExt)) {
                    $cpfCad = trim(strval($cadExt["sign_tx_cpf"] ?? ""));
                    $rgCad  = trim(strval($cadExt["sign_tx_rg"]  ?? ""));
                }
            }
        }
    }

    // Tipo de assinatura exigido pela empresa (cadastro de empresa): cpf_rg | rubrica | ambos
    $tipoAssinatura = assinatura_obterTipoAssinatura($conn, $entiId, strval($emailSolicitacao ?? ""), intval($row["empresa_id"] ?? 0));
    $exigeCpfRg = assinatura_tipoExigeCpfRg($tipoAssinatura);
    $exigeRubrica = assinatura_tipoExigeRubrica($tipoAssinatura);

    $cpfDigitsCad = normalizarCpf($cpfCad);
    $rgNormCad = normalizarRg($rgCad);
    if ($exigeCpfRg) {
        if (strlen($cpfDigitsCad) !== 11 || $rgNormCad === "") {
            jsonError("Não foi possível validar CPF e RG com o cadastro. Verifique se CPF e RG estão preenchidos no cadastro antes de assinar.", 422);
        }
        $cpfDigitsInput = normalizarCpf($cpf);
        $rgNormInput = normalizarRg($rg);
        if ($cpfDigitsInput !== $cpfDigitsCad || $rgNormInput !== $rgNormCad) {
            jsonError("CPF e RG informados não conferem com o cadastro. Revise os dados e tente novamente.", 422);
        }
    } else {
        // Assinatura só por rubrica: registra os dados do cadastro para auditoria
        if (normalizarCpf($cpf) === "") $cpf = $cpfCad;
        if (normalizarRg($rg) === "") $rg = $rgCad;
    }
    if ($exigeRubrica && !preg_match('#^data:image/png;base64,#i', trim($rubricaDataUrl))) {
        jsonError("A rubrica é obrigatória. Desenhe sua rubrica no quadro indicado.", 422);
    }
    if (!$arquivo || !is_array($arquivo) || ($arquivo["error"] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        jsonError("Arquivo assinado não enviado.");
    }

    $ext = strtolower(pathinfo(strval($arquivo["name"] ?? ""), PATHINFO_EXTENSION));
    if ($ext !== "pdf") {
        jsonError("Apenas PDF é permitido.");
    }

    $protocolo = $hash !== "" ? $hash : bin2hex(random_bytes(16));
    $dirAss = __DIR__ . "/docAssinado/";
    if (!is_dir($dirAss)) {
        @mkdir($dirAss, 0777, true);
    }

    $fileName = "assinado_" . time() . "_" . $protocolo . ".pdf";
    $destAbs = $dirAss . $fileName;

    if (!move_uploaded_file(strval($arquivo["tmp_name"] ?? ""), $destAbs)) {
        jsonError("Falha ao salvar o arquivo no servidor.");
    }

    $caminhoRel = "docAssinado/" . $fileName;

    $rubricaPath = "";
    if ($exigeRubrica) {
        $rubricaPath = assinatura_salvarRubricaBase64($rubricaDataUrl, $protocolo);
        if ($rubricaPath === "") {
            jsonError("Rubrica inválida. Limpe o quadro e desenhe novamente.", 422);
        }
    }

    $ip = trim(strval($_SERVER["REMOTE_ADDR"] ?? ""));
    $ua = trim(strval($_SERVER["HTTP_USER_AGENT"] ?? ""));

    $metadados = [
        "hash" => $protocolo,
        "rg" => $rg,
        "latitude" => $latitude,
        "longitude" => $longitude,
        "device_info" => $deviceInfo,
        "tipo_assinatura" => $tipoAssinatura,
        "rubrica_path" => $rubricaPath
    ];
    $metadadosJson = json_encode($metadados, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $cpfDigits = normalizarCpf($cpf);
    $rubricaPathDb = $rubricaPath !== "" ? $rubricaPath : null;
    $stmtUpd = mysqli_prepare($conn, "UPDATE assinantes SET status = 'assinado', data_assinatura = ?, ip = ?, metadados = ?, cpf = ?, rubrica_path = ? WHERE token = ? LIMIT 1");
    if ($stmtUpd) {
        mysqli_stmt_bind_param($stmtUpd, "ssssss", $dataHora, $ip, $metadadosJson, $cpfDigits, $rubricaPathDb, $token);
        mysqli_stmt_execute($stmtUpd);
        mysqli_stmt_close($stmtUpd);
    }

    /* ── Carimbos e rubricas posicionados pelo signatário ──────────────
       A tela manda apenas tipo, página e coordenadas; o conteúdo de cada
       marca é montado aqui, com o que o signatário declarou, e o desenho no
       PDF acontece na finalização (carimbo aplicado depois da assinatura
       ICP invalidaria a assinatura).

       O total de páginas vai como 0 porque o servidor não abre o PDF neste
       ponto: página inexistente simplesmente não encontra onde ser
       desenhada na finalização. */
    $marcas = assinaturaMarcas_normalizarLista($marcasBrutas, 0);
    $idAssinanteAtual = intval($row["id"] ?? 0);
    $conteudosMarcas = assinaturaMarcas_montarConteudos(
        $nome,
        $cpf,
        $rg,
        $dataHora !== "" ? date("d/m/Y H:i", strtotime($dataHora)) : date("d/m/Y H:i"),
        $protocolo
    );

    if (!empty($marcas)) {
        assinaturaMarcas_salvar(
            $conn,
            $idSolicitacao,
            $idAssinanteAtual,
            $marcas,
            $conteudosMarcas,
            $rubricaPath,
            $ip
        );
    }

    /* Lugares que o remetente reservou para este signatário: a posição é dele,
       o conteúdo entra agora — nome, CPF, RG, data, protocolo e a rubrica só
       existem neste momento. */
    assinaturaMarcas_preencherDoRemetente(
        $conn,
        $idSolicitacao,
        $idAssinanteAtual,
        $conteudosMarcas,
        $rubricaPath
    );

    // Se o assinante que acabou de assinar tem funcao 'Responsável', vamos marcar todos os outros assinantes com funcao 'Responsável' desta mesma solicitação como 'dispensado'.
    // Isso garante que apenas um responsável precise assinar.
    $funcaoAssinante = strtolower(trim(strval($row["funcao"] ?? "")));
    if ($funcaoAssinante === 'responsável') {
        mysqli_query($conn, "UPDATE assinantes SET status = 'dispensado' WHERE id_solicitacao = {$idSolicitacao} AND LOWER(funcao) = 'responsável' AND status = 'pendente'");
    }

    $stmtUpSol = mysqli_prepare($conn, "UPDATE solicitacoes_assinatura SET caminho_arquivo = ?, status = 'em_progresso', preservar_assinaturas = ? WHERE id = ? LIMIT 1");
    if ($stmtUpSol) {
        mysqli_stmt_bind_param($stmtUpSol, "ssi", $caminhoRel, $preservarDbVal, $idSolicitacao);
        mysqli_stmt_execute($stmtUpSol);
        mysqli_stmt_close($stmtUpSol);
    }

    try {
        $stmtIns = mysqli_prepare($conn, "INSERT INTO assinatura_eletronica (nome, email, cpf, rg, data_assinatura, ip_address, user_agent, latitude, longitude, hash_assinatura, id_documento, caminho_arquivo)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        if ($stmtIns) {
            mysqli_stmt_bind_param(
                $stmtIns,
                "ssssssssssss",
                $nome,
                $emailSolicitacao,
                $cpfDigits,
                $rg,
                $dataHora,
                $ip,
                $ua,
                $latitude,
                $longitude,
                $protocolo,
                $docIdGlobal,
                $caminhoRel
            );
            mysqli_stmt_execute($stmtIns);
            $idAssinatura = intval(mysqli_insert_id($conn));
            mysqli_stmt_close($stmtIns);
        }
    } catch (Throwable $e) {
    }
} else {
    if ($protocolo === "") {
        $protocolo = $hash !== "" ? $hash : bin2hex(random_bytes(16));
    }
    if ($caminhoRel === "") {
        $caminhoRel = trim(strval($row["caminho_arquivo"] ?? ""));
    }
}
$total = 0;
$assinados = 0;
$stmtCount = mysqli_prepare($conn, "SELECT COUNT(*) as total, SUM(CASE WHEN LOWER(status) IN ('assinado', 'dispensado') THEN 1 ELSE 0 END) as assinados FROM assinantes WHERE id_solicitacao = ?");
if ($stmtCount) {
    mysqli_stmt_bind_param($stmtCount, "i", $idSolicitacao);
    mysqli_stmt_execute($stmtCount);
    $cnt = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtCount));
    mysqli_stmt_close($stmtCount);
    $total = intval($cnt["total"] ?? 0);
    $assinados = intval($cnt["assinados"] ?? 0);
}

$ultimo = ($total > 0 && $assinados >= $total);
$pendentes = [];
if (!$ultimo) {
    $stmtPend = mysqli_prepare($conn, "SELECT ordem, nome, funcao FROM assinantes WHERE id_solicitacao = ? AND LOWER(status) NOT IN ('assinado', 'dispensado') ORDER BY ordem ASC, id ASC");
    if ($stmtPend) {
        mysqli_stmt_bind_param($stmtPend, "i", $idSolicitacao);
        mysqli_stmt_execute($stmtPend);
        $resPend = mysqli_stmt_get_result($stmtPend);
        if ($resPend) {
            while ($p = mysqli_fetch_assoc($resPend)) {
                $pendentes[] = [
                    "ordem" => intval($p["ordem"] ?? 0),
                    "nome" => trim(strval($p["nome"] ?? "")),
                    "funcao" => trim(strval($p["funcao"] ?? "Signatário"))
                ];
            }
        }
        mysqli_stmt_close($stmtPend);
    }
}

if (!$ultimo) {
    $stmtNext = mysqli_prepare($conn, "SELECT nome, email, token, funcao, enti_nb_id FROM assinantes WHERE id_solicitacao = ? AND LOWER(status) NOT IN ('assinado', 'dispensado') ORDER BY ordem ASC, id ASC LIMIT 1");
    if ($stmtNext) {
        mysqli_stmt_bind_param($stmtNext, "i", $idSolicitacao);
        mysqli_stmt_execute($stmtNext);
        $next = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtNext));
        mysqli_stmt_close($stmtNext);

        if ($next && class_exists("PHPMailer\\PHPMailer\\PHPMailer") && function_exists("enviarEmailProximo")) {
            enviarEmailProximo(
                trim(strval($next["email"] ?? "")),
                trim(strval($next["nome"] ?? "")),
                trim(strval($next["token"] ?? "")),
                $nomeArquivoOriginal !== "" ? $nomeArquivoOriginal : basename($caminhoRel),
                $docIdGlobal !== "" ? $docIdGlobal : strval($idSolicitacao),
                trim(strval($next["funcao"] ?? "Signatário")),
                $caminhoRel,
                intval($next["enti_nb_id"] ?? 0)
            );
            /* Sem endereço: o log do servidor não é lugar de e-mail de ninguém.
               Serve para saber que a fila andou — sem isso, "a governança não
               recebeu" não dá para distinguir de "o sistema não mandou". */
            error_log(sprintf(
                "[assinar] solicitacao %d: fila avancou, link enviado ao proximo (funcao: %s)",
                $idSolicitacao, trim(strval($next["funcao"] ?? "Signatário"))
            ));
        }
    }
} else {
    $stmtDone = mysqli_prepare($conn, "UPDATE solicitacoes_assinatura SET status = 'assinado', data_assinatura = ?, preservar_assinaturas = ? WHERE id = ? LIMIT 1");
    if ($stmtDone) {
        mysqli_stmt_bind_param($stmtDone, "ssi", $dataHora, $preservarDbVal, $idSolicitacao);
        mysqli_stmt_execute($stmtDone);
        mysqli_stmt_close($stmtDone);
    }

    $caminhoFinal = $caminhoRel;

    /* ── Desenho dos carimbos, no servidor ─────────────────────────────
       Tem de vir ANTES do ICP: o setSignature() assina uma faixa de bytes
       do arquivo, então carimbo aplicado depois invalidaria a assinatura.
       Roda também quando o ICP está desligado — senão metade dos clientes
       não veria carimbo nenhum. */
    $resMarcas = assinaturaMarcas_aplicarNoPdf($conn, $idSolicitacao, $caminhoRel);
    if (!empty($resMarcas["ok"]) && $resMarcas["caminho"] !== "") {
        $caminhoFinal = strval($resMarcas["caminho"]);
        $caminhoRel = $caminhoFinal;
        $stmtMar = mysqli_prepare($conn, "UPDATE solicitacoes_assinatura SET caminho_arquivo = ? WHERE id = ? LIMIT 1");
        if ($stmtMar) {
            mysqli_stmt_bind_param($stmtMar, "si", $caminhoFinal, $idSolicitacao);
            @mysqli_stmt_execute($stmtMar);
            mysqli_stmt_close($stmtMar);
        }
    } elseif (!empty($resMarcas["error"]) && $warning === "") {
        /* Assinatura não é descartada por causa de carimbo: o documento
           continua assinado e a falha aparece como aviso. */
        $warning = strval($resMarcas["error"]);
    }

    // Finalização e assinatura digital do documento conforme as 4 regras do módulo:
    // - Regra 1 (sem ICP, sem preservar): FPDI descarta assinaturas anteriores e assina digitalmente sem carimbo ICP.
    // - Regra 2 (com ICP, sem preservar): FPDI descarta assinaturas anteriores e assina digitalmente com carimbo ICP.
    // - Regra 3 (sem ICP, com preservar): pyHanko preserva assinaturas anteriores e assina digitalmente sem folha ICP.
    // - Regra 4 (com ICP, com preservar): pyHanko preserva assinaturas anteriores e assina digitalmente com folha ICP.
    if (function_exists("assinatura_finalizar_documento_icp")) {
        $res = assinatura_finalizar_documento_icp($conn, $idSolicitacao, ["send_email" => false]);
        if (!empty($res["ok"]) && !empty($res["caminho_arquivo"])) {
            $caminhoFinal = strval($res["caminho_arquivo"]);
            $alreadyFinalized = !empty($res["already_finalized"]);
            assinatura_entregarParaFuncionarioEFinalizarNotificacao($conn, $idSolicitacao, $caminhoFinal, $emailSolicitacao, $nomeArquivoOriginal, $tipoDocumentoId, $docIdGlobal, !$alreadyFinalized);
        } elseif (!empty($res["error"])) {
            if ($warning === "") {
                $warning = strval($res["error"]);
            }
            assinatura_entregarParaFuncionarioEFinalizarNotificacao($conn, $idSolicitacao, $caminhoFinal, $emailSolicitacao, $nomeArquivoOriginal, $tipoDocumentoId, $docIdGlobal, true);
        }
    } else {
        assinatura_entregarParaFuncionarioEFinalizarNotificacao($conn, $idSolicitacao, $caminhoFinal, $emailSolicitacao, $nomeArquivoOriginal, $tipoDocumentoId, $docIdGlobal, true);
    }

    $caminhoRel = $caminhoFinal;

    $empresaIdFinal = intval($row["empresa_id"] ?? 0);
    $salvarEmpresaFinal = strtolower(trim(strval($row["salvar_documentos_empresa"] ?? "nao"))) === "sim";
    if ($salvarEmpresaFinal && $empresaIdFinal > 0) {
        assinatura_salvarDocumentoEmpresa($conn, $empresaIdFinal, $tipoDocumentoId, $caminhoFinal, $nomeArquivoOriginal);
    }
}

$GLOBALS["__assinatura_json_sent"] = true;
while (ob_get_level() > 0) {
    @ob_end_clean();
}
echo json_encode(
    [
        "status" => "success",
        "protocolo" => $protocolo,
        "data_hora" => $dataHora,
        "id_assinatura" => $idAssinatura,
        "caminho_arquivo" => $caminhoRel,
        "warning" => $warning !== "" ? $warning : null,
        "is_final" => $ultimo,
        "assinados" => $assinados,
        "total" => $total,
        "pendentes" => $pendentes,
        "modo_envio" => $modoEnvio,
        "id_solicitacao" => $idSolicitacao
    ],
    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
);
