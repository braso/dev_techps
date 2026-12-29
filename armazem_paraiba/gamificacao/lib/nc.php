<?php
/**
 * Geração automática da NC Jurídica para a apuração.
 *
 * Reaproveita o relatório existente do painel de NC. Quando a competência tem
 * endosso, gera o Pós-fechamento; quando há participantes sem endosso, também
 * mantém o Atualizado para que eles apareçam como Prévia em vez de Pendente.
 */

if (!function_exists('gam_nc_gerar_para_apuracao')) {
    /**
     * @return array{ok:bool, mensagem:string, modos:array, arquivos:array}
     */
    function gam_nc_gerar_para_apuracao(int $versaoId, int $empresaId, string $competencia): array
    {
        $versao = gam_motor_carregar_versao($versaoId);
        if (!$versao) {
            return ["ok" => false, "mensagem" => "Versão não encontrada para gerar a NC.", "modos" => [], "arquivos" => []];
        }

        $competencia = gam_competencia_parse($competencia);
        if ($competencia === "") {
            return ["ok" => false, "mensagem" => "Competência inválida para gerar a NC.", "modos" => [], "arquivos" => []];
        }

        $empresaId = intval($empresaId);
        if ($empresaId <= 0) {
            return ["ok" => false, "mensagem" => "Empresa inválida para gerar a NC.", "modos" => [], "arquivos" => []];
        }

        $programaId = intval($versao["gav_nb_programa"]);
        $dataAdesao = trim(strval($versao["gav_dt_vigenciaInicio"] ?? ""));
        if ($dataAdesao === "") {
            $dataAdesao = $competencia . "-01";
        }

        try {
            gam_motor_participantes($programaId, $empresaId, $competencia, $dataAdesao);
        } catch (Throwable $e) {
            // Segue com o que já existe; o motor também tenta garantir os participantes.
        }

        $inicioCompetencia = $competencia . "-01";
        $periodoEmpresa = gam_fonte_intervalo_empresa($empresaId, $competencia);

        $rsEndossos = query(
            "SELECT COUNT(*) AS total FROM endosso
              WHERE endo_tx_status = 'ativo'
                AND endo_nb_empresa = ?
                AND (endo_tx_tipo IS NULL OR endo_tx_tipo = 'final')
                AND (endo_nb_consolidadoEm IS NULL OR endo_nb_consolidadoEm = 0)
                AND (endo_tx_mes = ? OR (endo_tx_periodoRef IS NOT NULL AND endo_tx_periodoRef = ?))",
            "iss",
            [$empresaId, $inicioCompetencia, $inicioCompetencia]
        );
        $totalEndossos = $rsEndossos ? intval(mysqli_fetch_assoc($rsEndossos)["total"] ?? 0) : 0;

        $rsSemEndosso = query(
            "SELECT COUNT(*) AS total
               FROM gam_participante p
               JOIN entidade e ON e.enti_nb_id = p.gpa_nb_entidade
               LEFT JOIN endosso es
                 ON es.endo_nb_entidade = p.gpa_nb_entidade
                AND es.endo_tx_status = 'ativo'
                AND (es.endo_tx_tipo IS NULL OR es.endo_tx_tipo = 'final')
                AND (es.endo_nb_consolidadoEm IS NULL OR es.endo_nb_consolidadoEm = 0)
                AND (es.endo_tx_mes = ? OR (es.endo_tx_periodoRef IS NOT NULL AND es.endo_tx_periodoRef = ?))
              WHERE p.gpa_nb_programa = ?
                AND p.gpa_tx_status = 'ativo'
                AND e.enti_nb_empresa = ?
                AND (p.gpa_dt_saida IS NULL OR p.gpa_dt_saida >= ?)
                AND es.endo_nb_id IS NULL",
            "ssiis",
            [$inicioCompetencia, $inicioCompetencia, $programaId, $empresaId, $periodoEmpresa["inicio"]]
        );
        $semEndosso = $rsSemEndosso ? intval(mysqli_fetch_assoc($rsSemEndosso)["total"] ?? 0) : 0;

        $modos = [];
        if ($totalEndossos > 0) {
            $modos[] = "endossado";
        }
        if ($totalEndossos === 0 || $semEndosso > 0) {
            $modos[] = "nao_endossado";
        }
        if (empty($modos)) {
            $modos[] = "nao_endossado";
        }

        require_once __DIR__ . "/../../paineis/funcoes_paineis.php";
        require_once __DIR__ . "/../../funcoes_ponto.php";

        $postAntes = $_POST;
        $cwdAntes = getcwd();
        $arquivos = [];
        $erros = [];
        @set_time_limit(300);

        ob_start();
        try {
            chdir(__DIR__ . "/../../paineis");
            foreach ($modos as $modo) {
                $_POST = [
                    "busca_dataMes" => $competencia,
                    "busca_ocupacao" => "",
                    "operacao" => "",
                    "busca_setor" => "",
                    "busca_subsetor" => "",
                    "busca_endossado" => $modo === "endossado" ? "endossado" : "naoEndossado",
                    "busca_dataInicio" => "",
                    "busca_dataFim" => "",
                    "empresa" => $empresaId,
                    "status" => "ativo",
                ];
                try {
                    relatorio_nao_conformidade_juridica($empresaId);
                    $pasta = $modo === "endossado" ? "endossado" : "nao_endossado";
                    $dir = __DIR__ . "/../../paineis/arquivos/nao_conformidade_juridica/"
                        . $competencia . "/" . $empresaId . "/" . $pasta;
                    $arquivos[$modo] = is_dir($dir) ? count(glob($dir . "/*.json")) : 0;
                } catch (Throwable $e) {
                    $erros[] = $modo . ": " . $e->getMessage();
                    $arquivos[$modo] = 0;
                }
            }
        } finally {
            $_POST = $postAntes;
            if ($cwdAntes !== false) {
                @chdir($cwdAntes);
            }
            if (ob_get_level() > 0) {
                @ob_end_clean();
            }
        }

        $totalArquivos = array_sum($arquivos);
        if ($totalArquivos <= 0) {
            return [
                "ok" => false,
                "mensagem" => "Não foi possível gerar a NC automaticamente" . (!empty($erros) ? ": " . implode(" | ", $erros) : "."),
                "modos" => $modos,
                "arquivos" => $arquivos,
            ];
        }

        $partes = [];
        if (isset($arquivos["endossado"]) && $arquivos["endossado"] > 0) {
            $partes[] = "Pós-fechamento (" . $arquivos["endossado"] . " arquivo(s))";
        }
        if (isset($arquivos["nao_endossado"]) && $arquivos["nao_endossado"] > 0) {
            $partes[] = "Atualizado (" . $arquivos["nao_endossado"] . " arquivo(s))";
        }
        $mensagem = "NC atualizada automaticamente: " . implode(" e ", $partes) . ".";
        if (!empty($erros)) {
            $mensagem .= " Aviso: " . implode(" | ", $erros);
        }

        return [
            "ok" => true,
            "mensagem" => $mensagem,
            "modos" => $modos,
            "arquivos" => $arquivos,
        ];
    }
}
