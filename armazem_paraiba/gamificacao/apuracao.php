<?php
/**
 * Apuração mensal e resultado por colaborador.
 *
 * Permite calcular uma competência a partir da versão configurada, listar as
 * revisões e abrir o resultado com o detalhe por pilar/métrica.
 */
require_once __DIR__ . "/bootstrap.php";
gam_verifica_permissao('/gamificacao/apuracao.php');

if (!function_exists('gam_apuracao_conquista_item')) {
    function gam_apuracao_conquista_item(array $item): string
    {
        $detalhe = $item["detalhe"] ?? [];
        $pilares = $detalhe["pilares"] ?? [];
        if (empty($pilares)) {
            return "pendente";
        }
        $preliminar = strval($item["gai_tx_status"] ?? "") === "preliminar";
        foreach ($pilares as $pilar) {
            $statusPilar = strval($pilar["status"] ?? "");
            if (in_array($statusPilar, ["pendente", "sem_metrica", "divergente"], true)) {
                return "pendente";
            }
            if ($statusPilar === "preliminar") {
                $preliminar = true;
            }
        }
        if ($preliminar) {
            return "previa";
        }
        $todos100 = true;
        foreach ($pilares as $pilar) {
            if (intval($pilar["percentualBp"] ?? 0) !== 10000) {
                $todos100 = false;
                break;
            }
        }
        if ($todos100) {
            return "100";
        }
        if (intval($item["gai_nb_valorLiquidoCentavos"] ?? 0) <= 0) {
            return "zero";
        }
        return "parcial";
    }
}

if (!function_exists('gam_apuracao_conquista_resumo')) {
    function gam_apuracao_conquista_resumo(string $conquista): array
    {
        $mapa = [
            "100" => ["texto" => "100% · bateu a meta", "classe" => "gam-badge gam-badge-ok"],
            "parcial" => ["texto" => "Parcial", "classe" => "gam-badge gam-badge-warn"],
            "zero" => ["texto" => "Zero", "classe" => "gam-badge gam-badge-danger"],
            "previa" => ["texto" => "Prévia", "classe" => "gam-badge gam-badge-warn"],
            "pendente" => ["texto" => "Pendente", "classe" => "gam-badge gam-badge-muted"],
        ];
        return $mapa[$conquista] ?? $mapa["pendente"];
    }
}

if (!function_exists('gam_apuracao_pilar_resumo')) {
    function gam_apuracao_pilar_resumo(?array $pilar): array
    {
        if (!$pilar) {
            return ["texto" => "—", "classe" => "gam-badge gam-badge-muted"];
        }
        $status = strval($pilar["status"] ?? "");
        $percentualBp = intval($pilar["percentualBp"] ?? 0);
        $valor = intval($pilar["valorCentavos"] ?? 0);
        if (in_array($status, ["pendente", "sem_metrica"], true)) {
            return [
                "texto" => "Pendente · " . gam_money($valor),
                "classe" => "gam-badge gam-badge-muted",
            ];
        }
        if ($status === "divergente") {
            return [
                "texto" => "Arquivo divergente · " . gam_money(0),
                "classe" => "gam-badge gam-badge-danger",
            ];
        }
        if ($status === "preliminar") {
            return [
                "texto" => "Prévia · " . gam_bp_label($percentualBp) . " · " . gam_money($valor),
                "classe" => "gam-badge gam-badge-warn",
            ];
        }
        $classe = "gam-badge gam-badge-soft";
        if ($percentualBp >= 10000) {
            $classe = "gam-badge gam-badge-ok";
        } elseif ($percentualBp <= 0) {
            $classe = "gam-badge gam-badge-danger";
        } else {
            $classe = "gam-badge gam-badge-warn";
        }
        return [
            "texto" => gam_bp_label($percentualBp) . " · " . gam_money($valor),
            "classe" => $classe,
        ];
    }
}

if (!function_exists('gam_apuracao_qtd_ajustes')) {
    /**
     * Quantidade de ajustes puníveis da competência (métrica com fonte
     * "ajustes"). É usada como critério de desempate do ranking: quanto menor,
     * melhor a colocação.
     */
    function gam_apuracao_qtd_ajustes(array $item): int
    {
        $detalhe = $item["detalhe"] ?? [];
        $fallback = null;
        foreach (($detalhe["pilares"] ?? []) as $pilar) {
            foreach (($pilar["metricas"] ?? []) as $metrica) {
                $codigo = strtolower(trim(strval($metrica["codigo"] ?? "")));
                $valor = intval($metrica["valor"] ?? 0);
                if ($codigo === "ajustes_puniveis") {
                    return $valor;
                }
                if ($codigo === "ajustes_outros") {
                    return $valor;
                }
                $fonte = strtolower(trim(strval($metrica["fonte"] ?? "")));
                if ($fallback === null && ($fonte === "ajustes" || strpos($codigo, "ajustes") === 0)) {
                    $fallback = $valor;
                }
            }
        }
        return $fallback ?? 0;
    }
}

if (!function_exists('gam_apuracao_pilares_cem')) {
    function gam_apuracao_pilares_cem(array $item): int
    {
        $cem = 0;
        foreach (($item["detalhe"]["pilares"] ?? []) as $pilar) {
            if (intval($pilar["percentualBp"] ?? 0) >= 10000) {
                $cem++;
            }
        }
        return $cem;
    }
}

$id = intval(gam_get("id", 0));
$printMode = strval(gam_get("print", ""));
$printMode = in_array($printMode, ["completo", "resumo", "lista"], true) ? $printMode : "";
$modoImpressao = $id > 0 && $printMode !== "";
$exportCsv = $id > 0 && strval(gam_get("export", "")) === "csv";
$erros = [];
$urlNc = rtrim(strval($CONTEX["path"] ?? ""), "/") . "/paineis/nc_juridica.php";
$urlEndosso = rtrim(strval($CONTEX["path"] ?? ""), "/") . "/paineis/endosso.php";

if (($_SERVER["REQUEST_METHOD"] ?? "") === "POST") {
    if (!gam_csrf_check()) {
        gam_flash("Sessão expirada. Tente novamente.", "danger");
        gam_redirect(gam_url("apuracao.php"));
    }

    $acaoForm = strval(gam_post("acao_form", ""));
    if ($acaoForm === "calcular") {
        $versaoId = intval(gam_post("versao_id", 0));
        $empresaId = intval(gam_post("empresa", 0));
        $competencia = gam_competencia_parse(gam_post("competencia", ""));
        $atualizarNc = strval(gam_post("atualizar_nc", "0")) === "1";

        if ($versaoId <= 0) {
            $erros[] = "Selecione a versão do programa.";
        }
        if ($empresaId <= 0) {
            $erros[] = "Selecione a empresa.";
        }
        if ($competencia === "") {
            $erros[] = "Informe a competência no formato MM/AAAA.";
        }

        if (empty($erros)) {
            $mensagemNc = "";
            if ($atualizarNc) {
                $nc = gam_nc_gerar_para_apuracao($versaoId, $empresaId, $competencia);
                $mensagemNc = strval($nc["mensagem"] ?? "");
                if (empty($nc["ok"])) {
                    $mensagemNc = "Aviso: " . $mensagemNc;
                }
            }

            $resultado = gam_motor_apurar($versaoId, $empresaId, $competencia);
            if (!empty($resultado["ok"])) {
                $resumo = $resultado["resumo"] ?? [];
                $mensagem = "Apuração calculada: " . intval($resumo["total_colaboradores"] ?? 0)
                    . " colaborador(es), total de " . gam_money($resumo["valor_total_centavos"] ?? 0) . ".";
                if ($mensagemNc !== "") {
                    $mensagem .= " " . $mensagemNc;
                }
                gam_flash($mensagem);
                gam_redirect(gam_url("apuracao.php?id=" . intval($resultado["apuracao_id"])));
            }
            $erros[] = strval($resultado["mensagem"] ?? "Falha ao calcular a apuração.");
        }

        gam_flash(implode(" ", $erros), "danger");
        gam_redirect(gam_url("apuracao.php"));
    }
}

$versoes = [];
$rs = query(
    "SELECT v.gav_nb_id, v.gav_nb_versao, v.gav_tx_rotulo, v.gav_tx_status, v.gav_dt_vigenciaInicio,
            p.gpr_nb_id, p.gpr_tx_nome, p.gpr_nb_empresa, p.gpr_nb_valorMaxCentavos
       FROM gam_programa_versao v
       JOIN gam_programa p ON p.gpr_nb_id = v.gav_nb_programa
      WHERE v.gav_tx_status IN ('rascunho', 'em_simulacao', 'aprovada', 'publicada')
      ORDER BY p.gpr_nb_id DESC, v.gav_nb_versao DESC"
);
$versoes = $rs ? mysqli_fetch_all($rs, MYSQLI_ASSOC) : [];

$versaoSel = intval(gam_get("versao_id", 0));
if ($versaoSel <= 0 && !empty($versoes)) {
    $versaoSel = intval($versoes[0]["gav_nb_id"]);
}
$versaoForm = null;
foreach ($versoes as $versao) {
    if (intval($versao["gav_nb_id"]) === $versaoSel) {
        $versaoForm = $versao;
        break;
    }
}

$empresas = gam_empresas();
$empresaSel = intval(gam_get("empresa", 0));
if ($empresaSel <= 0 && $versaoForm) {
    $empresaSel = intval($versaoForm["gpr_nb_empresa"]);
}
if ($empresaSel <= 0 && !empty($empresas)) {
    $empresaSel = intval($empresas[0]["empr_nb_id"]);
}
$competenciaSel = gam_competencia_parse(gam_get("competencia", gam_competencia_atual()));
if ($competenciaSel === "") {
    $competenciaSel = gam_competencia_atual();
}

$apuracao = null;
$itens = [];
$pilaresConfig = [];
$custoPilares = [];
$custoTotalPilares = 0;
$custoTotalPago = 0;
$resumo = [
    "colaboradores" => 0,
    "elegiveis" => 0,
    "bloqueados" => 0,
    "valor" => 0,
    "meta100" => 0,
    "parcial" => 0,
    "zero" => 0,
    "previas" => 0,
    "pendentes" => 0,
];
$busca = trim(strval(gam_get("busca", "")));
$conquistaFiltro = strval(gam_get("conquista", ""));
$cargoFiltro = trim(strval(gam_get("cargo", "")));
$ordenar = strval(gam_get("ordenar", "ranking"));
if (!in_array($ordenar, ["ranking", "nome"], true)) {
    $ordenar = "ranking";
}
$direcao = strtolower(strval(gam_get("dir", "asc"))) === "desc" ? "desc" : "asc";

if ($id > 0) {
    $rs = query(
        "SELECT a.*, p.gpr_tx_nome, p.gpr_nb_valorMaxCentavos,
                v.gav_nb_versao, v.gav_tx_rotulo, v.gav_tx_status, v.gav_dt_vigenciaInicio,
                v.gav_tx_hashRegra, e.empr_tx_nome
           FROM gam_apuracao a
           JOIN gam_programa p ON p.gpr_nb_id = a.gap_nb_programa
           JOIN gam_programa_versao v ON v.gav_nb_id = a.gap_nb_versao
           LEFT JOIN empresa e ON e.empr_nb_id = a.gap_nb_empresa
          WHERE a.gap_nb_id = ? LIMIT 1",
        "i",
        [$id]
    );
    $apuracao = $rs ? mysqli_fetch_assoc($rs) : null;
    if (!$apuracao) {
        gam_flash("Apuração não encontrada.", "danger");
        gam_redirect(gam_url("apuracao.php"));
    }

    $rs = query(
        "SELECT i.*, e.enti_tx_nome, e.enti_tx_matricula, e.enti_tx_ocupacao
           FROM gam_apuracao_item i
           JOIN entidade e ON e.enti_nb_id = i.gai_nb_entidade
          WHERE i.gai_nb_apuracao = ?
          ORDER BY e.enti_tx_nome ASC",
        "i",
        [$id]
    );
    $itens = $rs ? mysqli_fetch_all($rs, MYSQLI_ASSOC) : [];
    foreach ($itens as $indice => $item) {
        $detalhe = json_decode(strval($item["gai_tx_detalheJson"] ?? ""), true);
        $itens[$indice]["detalhe"] = is_array($detalhe) ? $detalhe : [];
        $itens[$indice]["conquista"] = gam_apuracao_conquista_item($itens[$indice]);
    }

    $rs = query(
        "SELECT gpi_tx_codigo, gpi_tx_nome, gpi_nb_tetoCentavos, gpi_nb_pontosMax
           FROM gam_pilar
          WHERE gpi_nb_versao = ? AND gpi_tx_status = 'ativo'
          ORDER BY gpi_nb_ordem, gpi_nb_id",
        "i",
        [intval($apuracao["gap_nb_versao"])]
    );
    $pilaresConfig = $rs ? mysqli_fetch_all($rs, MYSQLI_ASSOC) : [];

    foreach ($pilaresConfig as $pilarConfig) {
        $custoPilares[strval($pilarConfig["gpi_tx_codigo"])] = [
            "nome" => strval($pilarConfig["gpi_tx_nome"]),
            "valor" => 0,
            "cem" => 0,
            "parcial" => 0,
            "zero" => 0,
            "pendente" => 0,
            "previa" => 0,
        ];
    }

    $resumo["colaboradores"] = count($itens);
    $resumo["elegiveis"] = intval($apuracao["gap_nb_totalElegiveis"]);
    $resumo["bloqueados"] = intval($apuracao["gap_nb_totalBloqueados"]);
    $resumo["valor"] = intval($apuracao["gap_nb_valorTotalCentavos"]);
    $nomesPrevia = [];
    foreach ($itens as $item) {
        foreach (($item["detalhe"]["pilares"] ?? []) as $pilarDetalhe) {
            $codigoPilar = strval($pilarDetalhe["codigo"] ?? "");
            if ($codigoPilar === "") {
                continue;
            }
            if (!isset($custoPilares[$codigoPilar])) {
                $custoPilares[$codigoPilar] = [
                    "nome" => strval($pilarDetalhe["nome"] ?? $codigoPilar),
                    "valor" => 0,
                    "cem" => 0,
                    "parcial" => 0,
                    "zero" => 0,
                    "pendente" => 0,
                    "previa" => 0,
                ];
            }
            $valorPilar = intval($pilarDetalhe["valorCentavos"] ?? 0);
            $statusPilar = strval($pilarDetalhe["status"] ?? "");
            $pctPilar = intval($pilarDetalhe["percentualBp"] ?? 0);
            $custoPilares[$codigoPilar]["valor"] += $valorPilar;

            if (in_array($statusPilar, ["pendente", "sem_metrica", "divergente"], true)) {
                $custoPilares[$codigoPilar]["pendente"]++;
            } else {
                if ($statusPilar === "preliminar") {
                    $custoPilares[$codigoPilar]["previa"]++;
                }
                if ($pctPilar >= 10000) {
                    $custoPilares[$codigoPilar]["cem"]++;
                } elseif ($pctPilar > 0) {
                    $custoPilares[$codigoPilar]["parcial"]++;
                } else {
                    $custoPilares[$codigoPilar]["zero"]++;
                }
            }
        }

        if ($item["conquista"] === "100") {
            $resumo["meta100"]++;
        } elseif ($item["conquista"] === "parcial") {
            $resumo["parcial"]++;
        } elseif ($item["conquista"] === "zero") {
            $resumo["zero"]++;
        } elseif ($item["conquista"] === "previa") {
            $resumo["previas"]++;
            $nomesPrevia[] = [
                "nome" => strval($item["enti_tx_nome"] ?? ""),
                "matricula" => strval($item["enti_tx_matricula"] ?? ""),
            ];
        } else {
            $resumo["pendentes"]++;
        }
    }
    $custoTotalPilares = array_sum(array_column($custoPilares, "valor"));
    $custoTotalPago = intval($apuracao["gap_nb_valorTotalCentavos"]);
    $baseMax = intval($resumo["elegiveis"]);
    if ($baseMax <= 0) {
        $baseMax = intval($resumo["colaboradores"]);
    }
    $programaMax = intval($apuracao["gpr_nb_valorMaxCentavos"] ?? 0);

    $itensBase = $itens;
    $cargosDisponiveis = [];
    foreach ($itensBase as $itemCargo) {
        $cargo = trim(strval($itemCargo["gai_tx_cargo"] ?? ""));
        if ($cargo !== "") {
            $cargosDisponiveis[$cargo] = $cargo;
        }
    }
    $cargosDisponiveis = array_values($cargosDisponiveis);
    sort($cargosDisponiveis, SORT_NATURAL | SORT_FLAG_CASE);

    $pontosMaxTotal = array_sum(array_map(fn($p) => intval($p["gpi_nb_pontosMax"] ?? 0), $pilaresConfig));

    $itensRanking = $itensBase;
    usort($itensRanking, function ($a, $b) {
        $pa = intval($a["gai_nb_pontosTotal"] ?? 0);
        $pb = intval($b["gai_nb_pontosTotal"] ?? 0);
        if ($pa !== $pb) {
            return $pb <=> $pa;
        }
        // Desempate: menor quantidade de ajustes fica melhor colocado.
        $qa = gam_apuracao_qtd_ajustes($a);
        $qb = gam_apuracao_qtd_ajustes($b);
        if ($qa !== $qb) {
            return $qa <=> $qb;
        }
        $va = intval($a["gai_nb_valorLiquidoCentavos"] ?? 0);
        $vb = intval($b["gai_nb_valorLiquidoCentavos"] ?? 0);
        if ($va !== $vb) {
            return $vb <=> $va;
        }
        $cemA = gam_apuracao_pilares_cem($a);
        $cemB = gam_apuracao_pilares_cem($b);
        if ($cemA !== $cemB) {
            return $cemB <=> $cemA;
        }
        return strcasecmp(strval($a["enti_tx_nome"] ?? ""), strval($b["enti_tx_nome"] ?? ""));
    });

    $rankingPorItem = [];
    $ordemRankingPorItem = [];
    $posicaoRanking = 0;
    $indiceRanking = 0;
    $ultimaChaveRanking = null;
    foreach ($itensRanking as $itemRank) {
        $idItem = intval($itemRank["gai_nb_id"] ?? 0);
        $pontosItem = intval($itemRank["gai_nb_pontosTotal"] ?? 0);
        $temPontos = array_key_exists("pontosTotal", $itemRank["detalhe"] ?? []) || $pontosItem > 0;
        if ($temPontos) {
            $indiceRanking++;
            $chaveRankingItem = $pontosItem
                . "|" . gam_apuracao_qtd_ajustes($itemRank)
                . "|" . intval($itemRank["gai_nb_valorLiquidoCentavos"] ?? 0)
                . "|" . gam_apuracao_pilares_cem($itemRank);
            if ($ultimaChaveRanking === null || $chaveRankingItem !== $ultimaChaveRanking) {
                $posicaoRanking = $indiceRanking;
                $ultimaChaveRanking = $chaveRankingItem;
            }
            $rankingPorItem[$idItem] = $posicaoRanking;
            $ordemRankingPorItem[$idItem] = $indiceRanking;
        } else {
            $rankingPorItem[$idItem] = 0;
            $ordemRankingPorItem[$idItem] = PHP_INT_MAX;
        }
    }

    if ($busca !== "" || $conquistaFiltro !== "" || $cargoFiltro !== "") {
        $itens = array_values(array_filter($itens, function ($item) use ($busca, $conquistaFiltro, $cargoFiltro) {
            if ($busca !== "") {
                $nome = strval($item["enti_tx_nome"] ?? "");
                $matricula = strval($item["enti_tx_matricula"] ?? "");
                if (stripos($nome, $busca) === false && stripos($matricula, $busca) === false) {
                    return false;
                }
            }
            if ($conquistaFiltro !== "" && $item["conquista"] !== $conquistaFiltro) {
                return false;
            }
            if ($cargoFiltro !== "" && strval($item["gai_tx_cargo"] ?? "") !== $cargoFiltro) {
                return false;
            }
            return true;
        }));
    }

    usort($itens, function ($a, $b) use ($ordenar, $direcao, $rankingPorItem, $ordemRankingPorItem) {
        if ($ordenar === "nome") {
            $cmp = strcasecmp(strval($a["enti_tx_nome"] ?? ""), strval($b["enti_tx_nome"] ?? ""));
        } else {
            $ra = intval($rankingPorItem[intval($a["gai_nb_id"] ?? 0)] ?? 0);
            $rb = intval($rankingPorItem[intval($b["gai_nb_id"] ?? 0)] ?? 0);
            if ($ra <= 0 && $rb > 0) {
                return 1;
            }
            if ($rb <= 0 && $ra > 0) {
                return -1;
            }
            $cmp = $ra <=> $rb;
            if ($cmp === 0) {
                $oa = intval($ordemRankingPorItem[intval($a["gai_nb_id"] ?? 0)] ?? PHP_INT_MAX);
                $ob = intval($ordemRankingPorItem[intval($b["gai_nb_id"] ?? 0)] ?? PHP_INT_MAX);
                $cmp = $oa <=> $ob;
            }
        }
        return $direcao === "desc" ? -$cmp : $cmp;
    });
}

if ($exportCsv && $apuracao) {
    $competenciaArquivo = preg_replace('/[^0-9A-Za-z_-]+/', '_', strval($apuracao["gap_tx_competencia"]));
    $nomeArquivo = "apuracao_" . $competenciaArquivo
        . "_empresa_" . intval($apuracao["gap_nb_empresa"])
        . "_revisao_" . intval($apuracao["gap_nb_revisao"])
        . ".csv";

    header("Content-Type: text/csv; charset=UTF-8");
    header("Content-Disposition: attachment; filename=\"" . $nomeArquivo . "\"");
    header("Pragma: no-cache");
    header("Expires: 0");

    $saidaCsv = fopen("php://output", "w");
    fwrite($saidaCsv, "\xEF\xBB\xBF");

    $cabecalhoCsv = [
        "Competência", "Programa", "Versão", "Empresa", "Revisão",
        "Matrícula", "Nome", "Cargo", "Etapa", "Status", "Conquista", "Ranking", "Pontos",
    ];
    foreach ($pilaresConfig as $pilarCsv) {
        $cabecalhoCsv[] = strval($pilarCsv["gpi_tx_nome"]) . " (%)";
        $cabecalhoCsv[] = strval($pilarCsv["gpi_tx_nome"]) . " (R$)";
    }
    $cabecalhoCsv[] = "Valor bruto (R$)";
    $cabecalhoCsv[] = "Valor líquido (R$)";
    fputcsv($saidaCsv, $cabecalhoCsv, ";");

    foreach ($itens as $itemCsv) {
        $detalheCsv = $itemCsv["detalhe"] ?? [];
        $statusItemCsv = strval($itemCsv["gai_tx_status"] ?? "");
        $statusLabelCsv = $statusItemCsv === "preliminar" ? "Prévia" : gam_status_label($statusItemCsv);
        $conquistaCsv = gam_apuracao_conquista_resumo(strval($itemCsv["conquista"] ?? ""));
        $linhaCsv = [
            strval($apuracao["gap_tx_competencia"]),
            strval($apuracao["gpr_tx_nome"]),
            intval($apuracao["gav_nb_versao"]),
            strval($apuracao["empr_tx_nome"] ?: gam_empresa_nome($apuracao["gap_nb_empresa"])),
            intval($apuracao["gap_nb_revisao"]),
            strval($itemCsv["enti_tx_matricula"] ?? ""),
            strval($itemCsv["enti_tx_nome"] ?? ""),
            strval($itemCsv["gai_tx_cargo"] ?? ""),
            intval($itemCsv["gai_nb_etapa"] ?? 0),
            $statusLabelCsv,
            strval($conquistaCsv["texto"] ?? ""),
        ];
        $posicaoCsv = intval($rankingPorItem[intval($itemCsv["gai_nb_id"] ?? 0)] ?? 0);
        $temPontosCsv = array_key_exists("pontosTotal", $detalheCsv) || intval($itemCsv["gai_nb_pontosTotal"] ?? 0) > 0;
        $linhaCsv[] = $temPontosCsv && $posicaoCsv > 0 ? $posicaoCsv : "";
        $linhaCsv[] = $temPontosCsv ? intval($itemCsv["gai_nb_pontosTotal"] ?? 0) : "";
        foreach ($pilaresConfig as $pilarCsv) {
            $pilarDetalheCsv = gam_motor_pilar_detalhe($detalheCsv, strval($pilarCsv["gpi_tx_codigo"]));
            $percentualCsv = $pilarDetalheCsv ? intval($pilarDetalheCsv["percentualBp"] ?? 0) : 0;
            $valorCsv = $pilarDetalheCsv ? intval($pilarDetalheCsv["valorCentavos"] ?? 0) : 0;
            $linhaCsv[] = number_format($percentualCsv / 100, 2, ",", ".");
            $linhaCsv[] = number_format($valorCsv / 100, 2, ",", ".");
        }
        $linhaCsv[] = number_format(intval($itemCsv["gai_nb_valorBrutoCentavos"] ?? 0) / 100, 2, ",", ".");
        $linhaCsv[] = number_format(intval($itemCsv["gai_nb_valorLiquidoCentavos"] ?? 0) / 100, 2, ",", ".");
        fputcsv($saidaCsv, $linhaCsv, ";");
    }

    fclose($saidaCsv);
    exit;
}

$rotuloVersao = $apuracao ? trim(strval($apuracao["gav_tx_rotulo"] ?? "")) : "";
$mostrarRotuloVersao = $apuracao && $rotuloVersao !== "" && $rotuloVersao !== strval(intval($apuracao["gav_nb_versao"]));

$apuracoes = [];
if ($id <= 0) {
    $rs = query(
        "SELECT a.*, p.gpr_tx_nome, v.gav_nb_versao, v.gav_tx_rotulo, v.gav_tx_status,
                e.empr_tx_nome
           FROM gam_apuracao a
           JOIN gam_programa p ON p.gpr_nb_id = a.gap_nb_programa
           JOIN gam_programa_versao v ON v.gav_nb_id = a.gap_nb_versao
           LEFT JOIN empresa e ON e.empr_nb_id = a.gap_nb_empresa
          ORDER BY a.gap_dt_calculo DESC, a.gap_nb_id DESC
          LIMIT 100"
    );
    $apuracoes = $rs ? mysqli_fetch_all($rs, MYSQLI_ASSOC) : [];
}

$printParams = ["id" => $id];
if ($busca !== "") {
    $printParams["busca"] = $busca;
}
if ($cargoFiltro !== "") {
    $printParams["cargo"] = $cargoFiltro;
}
if ($conquistaFiltro !== "") {
    $printParams["conquista"] = $conquistaFiltro;
}
$printParams["ordenar"] = $ordenar;
$printParams["dir"] = $direcao;
$printBase = "apuracao.php?" . http_build_query($printParams);
$mostrarResumo = !$modoImpressao || $printMode !== "lista";
$mostrarLista = !$modoImpressao || $printMode !== "resumo";
$totalColaboradoresImpressao = $printMode === "lista" ? count($itens) : intval($resumo["colaboradores"]);
$filtroImpressao = $busca !== "" || $conquistaFiltro !== "" || $cargoFiltro !== "";

$sortParams = ["id" => $id];
if ($busca !== "") {
    $sortParams["busca"] = $busca;
}
if ($cargoFiltro !== "") {
    $sortParams["cargo"] = $cargoFiltro;
}
if ($conquistaFiltro !== "") {
    $sortParams["conquista"] = $conquistaFiltro;
}
$dirRanking = ($ordenar === "ranking" && $direcao === "asc") ? "desc" : "asc";
$dirNome = ($ordenar === "nome" && $direcao === "asc") ? "desc" : "asc";
$urlSortRanking = "apuracao.php?" . http_build_query(array_merge($sortParams, ["ordenar" => "ranking", "dir" => $dirRanking]));
$urlSortNome = "apuracao.php?" . http_build_query(array_merge($sortParams, ["ordenar" => "nome", "dir" => $dirNome]));
$iconeSortRanking = $ordenar === "ranking" ? ($direcao === "asc" ? "fa-sort-asc" : "fa-sort-desc") : "fa-sort";
$iconeSortNome = $ordenar === "nome" ? ($direcao === "asc" ? "fa-sort-asc" : "fa-sort-desc") : "fa-sort";

cabecalho("Gamificação & Bonificação");
?>
<link rel="stylesheet" href="<?= gam_e(gam_asset("gamificacao.css")) ?>">

<div class="gam-page">
    <?php if (!$modoImpressao): ?>
        <?= gam_flash_html() ?>
    <?php endif; ?>
    <div class="gam-page-head<?= $modoImpressao ? " gam-no-print" : "" ?>">
        <div>
            <?php if ($modoImpressao): ?>
                <span class="gam-kicker">Impressão</span>
                <h2>Visualização de impressão</h2>
                <p class="gam-muted">
                    <?= $printMode === "resumo" ? "Somente resumo" : ($printMode === "lista" ? "Somente lista de colaboradores" : "Resultado completo") ?>
                    <span class="gam-dot">·</span>
                    <?= gam_e($apuracao["gpr_tx_nome"]) ?>
                    <span class="gam-dot">·</span>
                    <?= gam_e(gam_competencia_br($apuracao["gap_tx_competencia"])) ?>
                </p>
            <?php elseif ($id > 0): ?>
                <a class="gam-back" href="<?= gam_e(gam_url("apuracao.php")) ?>"><i class="fa fa-arrow-left"></i> Todas as apurações</a>
                <h2>Resultado da competência</h2>
                <p class="gam-muted">
                    <?= gam_e($apuracao["gpr_tx_nome"]) ?>
                    <span class="gam-dot">·</span>
                    <?= gam_e(gam_competencia_br($apuracao["gap_tx_competencia"])) ?>
                    <span class="gam-dot">·</span>
                    <?= gam_e($apuracao["empr_tx_nome"] ?: gam_empresa_nome($apuracao["gap_nb_empresa"])) ?>
                </p>
            <?php else: ?>
                <a class="gam-back" href="<?= gam_e(gam_url("index.php")) ?>"><i class="fa fa-arrow-left"></i> Dashboard</a>
                <h2>Apuração e resultados</h2>
                <p class="gam-muted">Calcule a competência e veja quem bateu a meta, quem ficou parcial e quem zerou.</p>
            <?php endif; ?>
        </div>
        <div class="gam-head-actions">
            <?php if ($modoImpressao): ?>
                <button type="button" class="btn btn-primary" onclick="window.print()"><i class="fa fa-print"></i> Imprimir</button>
                <a class="btn btn-default" href="<?= gam_e(gam_url($printBase)) ?>"><i class="fa fa-arrow-left"></i> Voltar ao resultado</a>
            <?php elseif ($id > 0): ?>
                <a class="btn btn-default" href="<?= gam_e(gam_url("versao.php?id=" . intval($apuracao["gap_nb_versao"]))) ?>"><i class="fa fa-sliders"></i> Ver versão</a>
                <a class="btn btn-default" href="<?= gam_e(gam_url("apuracao.php")) ?>"><i class="fa fa-calculator"></i> Nova apuração</a>
                <div class="btn-group">
                    <a class="btn btn-default" href="<?= gam_e(gam_url($printBase . "&print=completo")) ?>" target="_blank" rel="noopener"><i class="fa fa-print"></i> Completo</a>
                    <a class="btn btn-default" href="<?= gam_e(gam_url($printBase . "&print=resumo")) ?>" target="_blank" rel="noopener">Resumo</a>
                    <a class="btn btn-default" href="<?= gam_e(gam_url($printBase . "&print=lista")) ?>" target="_blank" rel="noopener">Lista</a>
                </div>
                <a class="btn btn-default" href="<?= gam_e(gam_url($printBase . "&export=csv")) ?>"><i class="fa fa-file-text-o"></i> CSV</a>
            <?php else: ?>
                <a class="btn btn-default" href="<?= gam_e(gam_url("index.php")) ?>">Dashboard</a>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($modoImpressao): ?>
        <div class="gam-print-header">
            <div class="gam-print-brand">
                <strong><?= gam_e($apuracao["empr_tx_nome"] ?: gam_empresa_nome($apuracao["gap_nb_empresa"])) ?></strong>
                <span>Gamificação &amp; Bonificação</span>
            </div>
            <h1><?= $printMode === "lista" ? "Lista de colaboradores" : "Resultado da competência" ?></h1>
            <p>
                <?= gam_e($apuracao["gpr_tx_nome"]) ?>
                <span class="gam-dot">·</span>
                versão <?= intval($apuracao["gav_nb_versao"]) ?><?= $mostrarRotuloVersao ? " · " . gam_e($rotuloVersao) : "" ?>
                <span class="gam-dot">·</span>
                <?= gam_e(gam_competencia_br($apuracao["gap_tx_competencia"])) ?>
                <span class="gam-dot">·</span>
                revisão <?= intval($apuracao["gap_nb_revisao"]) ?>
            </p>
            <div class="gam-print-meta">
                <span>Gerado em <?= gam_e(date("d/m/Y H:i")) ?> por <?= gam_e(gam_usuario_nome()) ?></span>
                <span>
                    <?= gam_e(gam_status_label($apuracao["gap_tx_status"])) ?>
                    <span class="gam-dot">·</span>
                    <?= intval($totalColaboradoresImpressao) ?> colaborador(es)<?= $printMode === "lista" && $filtroImpressao ? " no filtro" : "" ?>
                </span>
            </div>
            <div class="gam-print-meta">
                <span>
                    <?php if ($filtroImpressao): ?>
                        Filtro:
                        <?php if ($busca !== ""): ?>busca "<?= gam_e($busca) ?>"<?php endif; ?>
                        <?php if ($busca !== "" && $cargoFiltro !== ""): ?> · <?php endif; ?>
                        <?php if ($cargoFiltro !== ""): ?>cargo <?= gam_e($cargoFiltro) ?><?php endif; ?>
                        <?php if (($busca !== "" || $cargoFiltro !== "") && $conquistaFiltro !== ""): ?> · <?php endif; ?>
                        <?php if ($conquistaFiltro !== ""): ?><?= gam_e(gam_apuracao_conquista_resumo($conquistaFiltro)["texto"]) ?><?php endif; ?>
                    <?php else: ?>
                        Sem filtro
                    <?php endif; ?>
                </span>
                <span>
                    Ordenação:
                    <?php if ($ordenar === "nome"): ?>
                        nome <?= $direcao === "asc" ? "A–Z" : "Z–A" ?>
                    <?php else: ?>
                        ranking <?= $direcao === "asc" ? "melhor → pior" : "pior → melhor" ?>
                    <?php endif; ?>
                </span>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($erros): ?>
        <div class="alert alert-danger">
            <strong>Corrija os itens abaixo:</strong>
            <ul class="gam-list-tight">
                <?php foreach ($erros as $erro): ?><li><?= gam_e($erro) ?></li><?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <?php if ($id <= 0): ?>
        <div class="gam-card">
            <div class="gam-card-head">
                <div>
                    <span class="gam-kicker">Calcular</span>
                    <h3>Nova apuração da competência</h3>
                    <p class="gam-muted gam-small">
                        O cálculo lê as fontes configuradas (ajustes, assinaturas, NC e advertências) e grava um snapshot com hash.
                        Versão em rascunho gera uma simulação.
                    </p>
                </div>
            </div>
            <?php if (empty($versoes)): ?>
                <div class="gam-empty">
                    <i class="fa fa-calculator"></i>
                    <h4>Nenhuma versão disponível</h4>
                    <p>Crie um programa e uma versão com pilares e faixas antes de apurar.</p>
                    <a class="btn btn-primary" href="<?= gam_e(gam_url("programas.php")) ?>">Ir para programas</a>
                </div>
            <?php else: ?>
                <form method="post" action="<?= gam_e(gam_url("apuracao.php")) ?>" class="gam-form-inline" data-nc-calc>
                    <input type="hidden" name="gam_csrf" value="<?= gam_e(gam_csrf_token()) ?>">
                    <input type="hidden" name="acao_form" value="calcular">
                    <div class="gam-field gam-field-grow">
                        <label>Versão do programa</label>
                        <select name="versao_id" class="form-control" required>
                            <?php foreach ($versoes as $versao): ?>
                                <option value="<?= intval($versao["gav_nb_id"]) ?>" <?= $versaoSel === intval($versao["gav_nb_id"]) ? "selected" : "" ?>>
                                    <?= gam_e($versao["gpr_tx_nome"]) ?> · versão <?= intval($versao["gav_nb_versao"]) ?><?= $versao["gav_tx_rotulo"] ? " · " . gam_e($versao["gav_tx_rotulo"]) : "" ?> (<?= gam_e(gam_status_label($versao["gav_tx_status"])) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="gam-field">
                        <label>Empresa</label>
                        <select name="empresa" class="form-control" required>
                            <?php foreach ($empresas as $empresa): ?>
                                <option value="<?= intval($empresa["empr_nb_id"]) ?>" <?= $empresaSel === intval($empresa["empr_nb_id"]) ? "selected" : "" ?>>
                                    <?= gam_e($empresa["empr_tx_nome"]) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="gam-field">
                        <label>Competência</label>
                        <input type="month" name="competencia" class="form-control" value="<?= gam_e($competenciaSel) ?>" required>
                    </div>
                    <div class="gam-field">
                        <label>NC</label>
                        <label class="checkbox-inline" style="display:block;padding-top:7px;white-space:nowrap;">
                            <input type="hidden" name="atualizar_nc" value="0">
                            <input type="checkbox" name="atualizar_nc" value="1" checked> Atualizar antes de calcular
                        </label>
                    </div>
                    <div class="gam-field gam-field-action">
                        <button class="btn btn-primary" type="submit"><i class="fa fa-play"></i> Calcular resultado</button>
                    </div>
                </form>
                <p class="help-block gam-help">
                    Participantes: motoristas e ajudantes ativos da empresa. A etapa é calculada pela data de adesão ao programa.
                    Antes do cálculo, a NC é atualizada automaticamente: <strong>Pós-fechamento</strong> para quem tem endosso
                    e <strong>Atualizado</strong> para os demais. Isso pode levar alguns segundos.
                </p>
            <?php endif; ?>
        </div>

        <div class="gam-card">
            <div class="gam-card-head">
                <div>
                    <span class="gam-kicker">Histórico</span>
                    <h3>Apurações calculadas</h3>
                </div>
            </div>
            <?php if (empty($apuracoes)): ?>
                <div class="gam-empty">
                    <i class="fa fa-chart-line"></i>
                    <h4>Nenhuma apuração ainda</h4>
                    <p>Use o formulário acima para calcular a primeira competência.</p>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-striped gam-table">
                        <thead>
                            <tr>
                                <th>Competência</th>
                                <th>Programa / versão</th>
                                <th>Empresa</th>
                                <th>Status</th>
                                <th>Colaboradores</th>
                                <th>Valor total</th>
                                <th>Calculada em</th>
                                <th class="text-right">Ações</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($apuracoes as $a): ?>
                                <tr>
                                    <td><strong><?= gam_e(gam_competencia_br($a["gap_tx_competencia"])) ?></strong><br><small class="gam-muted">revisão <?= intval($a["gap_nb_revisao"]) ?></small></td>
                                    <td><?= gam_e($a["gpr_tx_nome"]) ?><br><small class="gam-muted">versão <?= intval($a["gav_nb_versao"]) ?> · <?= gam_e(gam_status_label($a["gav_tx_status"])) ?></small></td>
                                    <td><?= gam_e($a["empr_tx_nome"] ?: gam_empresa_nome($a["gap_nb_empresa"])) ?></td>
                                    <td><span class="<?= gam_e(gam_status_class($a["gap_tx_status"])) ?>"><?= gam_e(gam_status_label($a["gap_tx_status"])) ?></span></td>
                                    <td><?= intval($a["gap_nb_totalColaboradores"]) ?><br><small class="gam-muted"><?= intval($a["gap_nb_totalElegiveis"]) ?> elegíveis</small></td>
                                    <td><?= gam_e(gam_money($a["gap_nb_valorTotalCentavos"])) ?></td>
                                    <td><?= gam_e(gam_dt_br($a["gap_dt_calculo"], true)) ?></td>
                                    <td class="text-right">
                                        <a class="btn btn-primary btn-sm" href="<?= gam_e(gam_url("apuracao.php?id=" . intval($a["gap_nb_id"]))) ?>">Abrir resultado</a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <?php if ($mostrarResumo): ?>
        <div class="gam-collapse-bar gam-no-print">
            <button type="button" class="btn btn-default btn-sm" data-gam-toggle="gam-valores-custos" aria-expanded="true" aria-controls="gam-valores-custos">
                <i class="fa fa-chevron-up"></i>
                <span data-gam-toggle-label>Recolher valores e custos</span>
            </button>
        </div>
        <div id="gam-valores-custos">
        <div class="gam-kpis">
            <div class="gam-kpi">
                <span class="gam-kpi-label">Colaboradores</span>
                <strong><?= intval($resumo["colaboradores"]) ?></strong>
                <small><?= intval($resumo["elegiveis"]) ?> elegíveis · <?= intval($resumo["bloqueados"]) ?> bloqueados</small>
            </div>
            <div class="gam-kpi">
                <span class="gam-kpi-label">Bateram 100%</span>
                <strong><?= intval($resumo["meta100"]) ?></strong>
                <small>todos os pilares em 100%</small>
            </div>
            <div class="gam-kpi">
                <span class="gam-kpi-label">Parcial / zero</span>
                <strong><?= intval($resumo["parcial"]) ?> / <?= intval($resumo["zero"]) ?></strong>
                <small>faixa parcial ou total zerado</small>
            </div>
            <div class="gam-kpi <?= (intval($resumo["pendentes"]) > 0 || intval($resumo["previas"]) > 0) ? "gam-kpi-warn" : "" ?>">
                <span class="gam-kpi-label">Pendentes / prévias</span>
                <strong><?= intval($resumo["pendentes"]) ?> / <?= intval($resumo["previas"]) ?></strong>
                <small>dado faltando / NC ainda não endossada</small>
            </div>
        </div>

        <div class="gam-card">
            <div class="gam-card-head">
                <div>
                    <span class="gam-kicker">Custo da competência</span>
                    <h3>Total por pilar</h3>
                    <p class="gam-muted gam-small">Soma dos valores conquistados por todos os colaboradores nesta apuração.</p>
                </div>
            </div>
            <div class="gam-blocks">
                <?php foreach ($custoPilares as $codigoPilar => $pilarCusto): ?>
                    <?php
                    $pctPilar = $custoTotalPilares > 0 ? ($pilarCusto["valor"] * 100 / $custoTotalPilares) : 0;
                    $partesPilar = [];
                    if ($pilarCusto["cem"] > 0) {
                        $partesPilar[] = $pilarCusto["cem"] . " em 100%";
                    }
                    if ($pilarCusto["parcial"] > 0) {
                        $partesPilar[] = $pilarCusto["parcial"] . ($pilarCusto["parcial"] === 1 ? " parcial" : " parciais");
                    }
                    if ($pilarCusto["zero"] > 0) {
                        $partesPilar[] = $pilarCusto["zero"] . ($pilarCusto["zero"] === 1 ? " zerado" : " zerados");
                    }
                    if ($pilarCusto["pendente"] > 0) {
                        $partesPilar[] = $pilarCusto["pendente"] . ($pilarCusto["pendente"] === 1 ? " pendente" : " pendentes");
                    }
                    $textoPilar = !empty($partesPilar) ? implode(" · ", $partesPilar) : "Sem colaboradores";
                    if ($pilarCusto["previa"] > 0) {
                        $textoPilar .= " (" . $pilarCusto["previa"] . " em prévia)";
                    }
                    ?>
                    <div class="gam-block">
                        <span class="gam-block-value"><?= gam_money($pilarCusto["valor"]) ?></span>
                        <strong><?= gam_e($pilarCusto["nome"]) ?></strong>
                        <p><?= gam_e($textoPilar) ?> · <?= gam_numero($pctPilar) ?>% do custo total</p>
                    </div>
                <?php endforeach; ?>
                <div class="gam-block gam-block-elig">
                    <span class="gam-block-value"><?= gam_money($custoTotalPilares) ?></span>
                    <strong>Total dos pilares</strong>
                    <p>
                        Total pago no snapshot: <?= gam_money($custoTotalPago) ?>
                        <?php if ($custoTotalPilares > $custoTotalPago): ?>
                            · limitado pelo teto do programa
                        <?php endif; ?>
                    </p>
                </div>
            </div>
            <?php if (intval($resumo["pendentes"]) > 0 || intval($resumo["previas"]) > 0): ?>
                <p class="help-block gam-help">
                    Os valores de prévia estão incluídos. Colaboradores com dado pendente entram como R$ 0 até a regularização.
                </p>
            <?php endif; ?>
        </div>

        <div class="gam-card">
            <div class="gam-card-head">
                <div>
                    <span class="gam-kicker">Limites do programa</span>
                    <h3>Valor máximo por pilar</h3>
                    <p class="gam-muted gam-small">
                        Teto por colaborador e máximo da equipe considerando
                        <?= intval($baseMax) ?> colaborador(es) elegível(is) nesta apuração.
                    </p>
                </div>
            </div>
            <div class="gam-blocks">
                <?php foreach ($pilaresConfig as $pilarConfig): ?>
                    <?php
                    $codigoMax = strval($pilarConfig["gpi_tx_codigo"]);
                    $tetoMax = intval($pilarConfig["gpi_nb_tetoCentavos"]);
                    $maxEquipe = $tetoMax * $baseMax;
                    $pagoMax = intval($custoPilares[$codigoMax]["valor"] ?? 0);
                    $usoMax = $maxEquipe > 0 ? ($pagoMax * 100 / $maxEquipe) : 0;
                    ?>
                    <div class="gam-block">
                        <span class="gam-block-value"><?= gam_money($tetoMax) ?></span>
                        <strong><?= gam_e($pilarConfig["gpi_tx_nome"]) ?></strong>
                        <p>
                            Máximo por colaborador
                            <?php if ($baseMax > 0): ?>
                                <br>Máximo da equipe: <?= gam_money($maxEquipe) ?>
                            <?php endif; ?>
                            <br>Pago: <?= gam_money($pagoMax) ?>
                            <?php if ($maxEquipe > 0): ?>
                                · <?= gam_numero($usoMax) ?>% do máximo
                            <?php endif; ?>
                        </p>
                    </div>
                <?php endforeach; ?>
                <div class="gam-block gam-block-elig">
                    <span class="gam-block-value"><?= gam_money($programaMax) ?></span>
                    <strong>Total do programa</strong>
                    <p>
                        Máximo por colaborador
                        <?php if ($baseMax > 0): ?>
                            <br>Máximo da equipe: <?= gam_money($programaMax * $baseMax) ?>
                        <?php endif; ?>
                        <br>Pago: <?= gam_money($custoTotalPago) ?>
                        <?php if ($programaMax > 0 && $baseMax > 0): ?>
                            · <?= gam_numero($custoTotalPago * 100 / ($programaMax * $baseMax)) ?>% do máximo
                        <?php endif; ?>
                    </p>
                </div>
            </div>
            <p class="help-block gam-help">
                O máximo da equipe é o teto por colaborador multiplicado pelos colaboradores elegíveis.
                Os valores por pilar são a soma dos valores conquistados; o total do programa respeita o teto do snapshot.
            </p>
        </div>
        </div><!-- /gam-valores-custos -->

        <?php if (intval($resumo["pendentes"]) > 0): ?>
            <div class="alert alert-warning">
                <strong>Atenção:</strong> <?= intval($resumo["pendentes"]) ?> colaborador(es) com dado pendente.
                O valor pendente não foi pago no snapshot. Gere o relatório de NC Jurídica da competência
                <?= gam_e(gam_competencia_br($apuracao["gap_tx_competencia"])) ?> e clique em <strong>Recalcular</strong>.
                <a class="btn btn-default btn-sm" href="<?= gam_e($urlNc) ?>" target="_blank" rel="noopener">
                    <i class="fa fa-external-link"></i> Abrir NC Jurídica
                </a>
            </div>
        <?php endif; ?>

        <?php if (intval($resumo["previas"]) > 0): ?>
            <div class="alert alert-warning">
                <strong>Prévia — a NC desses colaboradores ainda não é a versão final.</strong>
                <p>
                    Os colaboradores abaixo estão usando a NC <strong>Atualizada (pré-fechamento)</strong>
                    porque ainda não existe o arquivo <strong>Pós-fechamento (endossado)</strong> para eles
                    nesta competência:
                </p>
                <ul class="gam-list-tight">
                    <?php foreach ($nomesPrevia as $previa): ?>
                        <li>
                            <strong><?= gam_e($previa["nome"]) ?></strong>
                            <?php if ($previa["matricula"] !== ""): ?>
                                <span class="gam-muted">— matrícula <?= gam_e($previa["matricula"]) ?></span>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <p>
                    Isso normalmente acontece quando o colaborador ainda não tem <strong>endosso ativo</strong>
                    no mês ou quando a NC <strong>Pós-fechamento</strong> não foi gerada para ele.
                </p>
                <p>
                    Para oficializar: endosse o espelho, gere a NC Pós-fechamento da competência
                    <strong><?= gam_e(gam_competencia_br($apuracao["gap_tx_competencia"])) ?></strong>
                    e clique em <strong>Recalcular</strong>.
                </p>
                <a class="btn btn-default btn-sm" href="<?= gam_e($urlEndosso) ?>" target="_blank" rel="noopener">
                    <i class="fa fa-external-link"></i> Abrir Endossos
                </a>
                <a class="btn btn-default btn-sm" href="<?= gam_e($urlNc) ?>" target="_blank" rel="noopener">
                    <i class="fa fa-external-link"></i> Abrir NC Jurídica
                </a>
            </div>
        <?php endif; ?>

        <?php endif; ?>

        <?php if ($mostrarLista): ?>
        <div class="gam-card gam-print-list-card">
            <div class="gam-card-head">
                <div>
                    <span class="gam-kicker">Snapshot</span>
                    <h3>Versão <?= intval($apuracao["gav_nb_versao"]) ?><?= $mostrarRotuloVersao ? " · " . gam_e($rotuloVersao) : "" ?></h3>
                    <p class="gam-muted gam-small">
                        Revisão <?= intval($apuracao["gap_nb_revisao"]) ?>
                        <span class="gam-dot">·</span>
                        <?= gam_e(gam_status_label($apuracao["gav_tx_status"])) ?>
                        <span class="gam-dot">·</span>
                        calculada em <?= gam_e(gam_dt_br($apuracao["gap_dt_calculo"], true)) ?>
                        <span class="gam-dot">·</span>
                        valor total <?= gam_e(gam_money($apuracao["gap_nb_valorTotalCentavos"])) ?>
                    </p>
                    <?php if (!empty($apuracao["gap_tx_observacoes"])): ?>
                        <p class="gam-muted gam-small"><?= gam_e($apuracao["gap_tx_observacoes"]) ?></p>
                    <?php endif; ?>
                </div>
                <?php if (!$modoImpressao): ?>
                <div class="gam-head-actions">
                    <form method="post" action="<?= gam_e(gam_url("apuracao.php")) ?>" class="gam-inline" data-nc-calc onsubmit="return confirm('Recalcular a competência? Isso cria uma nova revisão e preserva a atual.');">
                        <input type="hidden" name="gam_csrf" value="<?= gam_e(gam_csrf_token()) ?>">
                        <input type="hidden" name="acao_form" value="calcular">
                        <input type="hidden" name="versao_id" value="<?= intval($apuracao["gap_nb_versao"]) ?>">
                        <input type="hidden" name="empresa" value="<?= intval($apuracao["gap_nb_empresa"]) ?>">
                        <input type="hidden" name="competencia" value="<?= gam_e($apuracao["gap_tx_competencia"]) ?>">
                        <input type="hidden" name="atualizar_nc" value="1">
                        <button class="btn btn-default" type="submit"><i class="fa fa-refresh"></i> Recalcular</button>
                    </form>
                </div>
                <?php endif; ?>
            </div>

            <?php if (!$modoImpressao): ?>
            <form method="get" action="<?= gam_e(gam_url("apuracao.php")) ?>" class="gam-filter">
                <input type="hidden" name="id" value="<?= $id ?>">
                <input type="hidden" name="ordenar" value="<?= gam_e($ordenar) ?>">
                <input type="hidden" name="dir" value="<?= gam_e($direcao) ?>">
                <div class="gam-filter-field gam-filter-grow">
                    <label>Buscar</label>
                    <input type="text" name="busca" class="form-control" value="<?= gam_e($busca) ?>" placeholder="Nome ou matrícula">
                </div>
                <div class="gam-filter-field">
                    <label>Cargo</label>
                    <select name="cargo" class="form-control">
                        <option value="">Todos</option>
                        <?php foreach ($cargosDisponiveis as $cargo): ?>
                            <option value="<?= gam_e($cargo) ?>" <?= $cargoFiltro === $cargo ? "selected" : "" ?>><?= gam_e($cargo) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="gam-filter-field">
                    <label>Situação</label>
                    <select name="conquista" class="form-control">
                        <option value="">Todas as situações</option>
                        <option value="100" <?= $conquistaFiltro === "100" ? "selected" : "" ?>>100% · bateu a meta</option>
                        <option value="parcial" <?= $conquistaFiltro === "parcial" ? "selected" : "" ?>>Parcial</option>
                        <option value="zero" <?= $conquistaFiltro === "zero" ? "selected" : "" ?>>Zero</option>
                        <option value="previa" <?= $conquistaFiltro === "previa" ? "selected" : "" ?>>Prévia</option>
                        <option value="pendente" <?= $conquistaFiltro === "pendente" ? "selected" : "" ?>>Pendente</option>
                    </select>
                </div>
                <div class="gam-filter-actions">
                    <button class="btn btn-primary" type="submit"><i class="fa fa-search"></i> Filtrar</button>
                    <a class="btn btn-default" href="<?= gam_e(gam_url("apuracao.php?id=" . $id)) ?>">Limpar</a>
                </div>
            </form>
            <?php endif; ?>
            <p class="gam-muted gam-small"><?= count($itens) ?> colaborador(es) encontrados.</p>

            <?php if (empty($itens)): ?>
                <div class="gam-empty">
                    <i class="fa fa-users"></i>
                    <h4>Nenhum colaborador no filtro</h4>
                    <p>Ajuste a busca ou o filtro de conquista.</p>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-striped gam-table<?= $modoImpressao ? " gam-print-list-table" : "" ?>">
                        <?php if ($modoImpressao): ?>
                            <?php $larguraPilarImpressao = 41 / max(1, count($pilaresConfig)); ?>
                            <colgroup>
                                <col style="width:9%">
                                <col style="width:18%">
                                <col style="width:8%">
                                <?php foreach ($pilaresConfig as $pilar): ?>
                                    <col style="width:<?= number_format($larguraPilarImpressao, 2, ".", "") ?>%">
                                <?php endforeach; ?>
                                <col style="width:12%">
                                <col style="width:12%">
                            </colgroup>
                        <?php endif; ?>
                        <thead>
                            <tr>
                                <th><a class="gam-sort" href="<?= gam_e(gam_url($urlSortRanking)) ?>">Ranking <i class="fa <?= gam_e($iconeSortRanking) ?>"></i></a></th>
                                <th><a class="gam-sort" href="<?= gam_e(gam_url($urlSortNome)) ?>">Funcionário <i class="fa <?= gam_e($iconeSortNome) ?>"></i></a></th>
                                <th>Pontos</th>
                                <?php foreach ($pilaresConfig as $pilar): ?>
                                    <th><?= gam_e($pilar["gpi_tx_nome"]) ?></th>
                                <?php endforeach; ?>
                                <th>Total</th>
                                <th>Situação</th>
                                <?php if (!$modoImpressao): ?>
                                    <th class="text-right"></th>
                                <?php endif; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($itens as $item): ?>
                                <?php
                                $detalhe = $item["detalhe"];
                                $idItemTabela = intval($item["gai_nb_id"] ?? 0);
                                $posicaoItem = intval($rankingPorItem[$idItemTabela] ?? 0);
                                $temPontosItem = array_key_exists("pontosTotal", $detalhe) || intval($item["gai_nb_pontosTotal"] ?? 0) > 0;
                                ?>
                                <tr>
                                    <td><strong><?= $temPontosItem && $posicaoItem > 0 ? $posicaoItem . "º" : "—" ?></strong></td>
                                    <td>
                                        <strong><?= gam_e($item["enti_tx_nome"]) ?></strong>
                                        <br><small class="gam-muted">
                                            <?= gam_e($item["enti_tx_matricula"] ?: "—") ?>
                                            <span class="gam-dot">·</span>
                                            <?= gam_e($item["gai_tx_cargo"]) ?>
                                            <span class="gam-dot">·</span>
                                            etapa <?= intval($item["gai_nb_etapa"]) ?>
                                        </small>
                                    </td>
                                    <td>
                                        <?php if ($temPontosItem): ?>
                                            <strong><?= intval($item["gai_nb_pontosTotal"]) ?></strong>
                                            <?php if ($pontosMaxTotal > 0): ?>
                                                <small class="gam-muted">/ <?= intval($pontosMaxTotal) ?></small>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <span class="gam-muted">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <?php foreach ($pilaresConfig as $pilarConfig): ?>
                                        <?php
                                        $pilarDetalhe = gam_motor_pilar_detalhe($detalhe, strval($pilarConfig["gpi_tx_codigo"]));
                                        $resumoPilar = gam_apuracao_pilar_resumo($pilarDetalhe);
                                        ?>
                                        <td><span class="<?= gam_e($resumoPilar["classe"]) ?>"><?= gam_e($resumoPilar["texto"]) ?></span></td>
                                    <?php endforeach; ?>
                                    <td><strong><?= gam_e(gam_money($item["gai_nb_valorLiquidoCentavos"])) ?></strong><br><small class="gam-muted">bruto <?= gam_e(gam_money($item["gai_nb_valorBrutoCentavos"])) ?></small></td>
                                    <?php $resumoConquista = gam_apuracao_conquista_resumo($item["conquista"]); ?>
                                    <td><span class="<?= gam_e($resumoConquista["classe"]) ?>"><?= gam_e($resumoConquista["texto"]) ?></span></td>
                                    <?php if (!$modoImpressao): ?>
                                        <td class="text-right">
                                            <a class="btn btn-default btn-sm" href="<?= gam_e(gam_url("apuracao_item.php?id=" . intval($item["gai_nb_id"]))) ?>">Detalhar</a>
                                        </td>
                                    <?php endif; ?>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <p class="help-block gam-help">
                    Cada pilar é pago uma vez. O total é a soma dos pilares, limitado ao teto do programa.
                    Desempate do ranking: pontos, menor quantidade de ajustes, maior valor líquido,
                    mais pilares em 100% e nome.
                </p>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    <?php endif; ?>

    <?php if ($modoImpressao): ?>
        <div class="gam-print-footer">
            <p>
                <strong>Hash do snapshot:</strong> <span class="gam-mono"><?= gam_e(substr(strval($apuracao["gap_tx_hashDados"]), 0, 16)) ?></span>
                <span class="gam-dot">·</span>
                <strong>Regra:</strong> <span class="gam-mono"><?= gam_e(substr(strval($apuracao["gav_tx_hashRegra"]), 0, 16)) ?></span>
                <span class="gam-dot">·</span>
                revisão <?= intval($apuracao["gap_nb_revisao"]) ?>
            </p>
            <p>
                Gerado em <?= gam_e(date("d/m/Y H:i")) ?> por <?= gam_e(gam_usuario_nome()) ?>.
                <?php if (strval($apuracao["gap_tx_status"]) === "calculada"): ?>
                    Valores sujeitos a alteração até o fechamento da competência.
                <?php endif; ?>
            </p>
        </div>
    <?php endif; ?>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('form[data-nc-calc]').forEach(function (form) {
        form.addEventListener('submit', function () {
            var botao = form.querySelector('button[type="submit"]');
            if (botao) {
                botao.disabled = true;
                botao.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Atualizando NC...';
            }
        });
    });

    document.querySelectorAll('[data-gam-toggle]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var target = document.getElementById(btn.getAttribute('data-gam-toggle'));
            if (!target) {
                return;
            }
            var collapsed = target.classList.toggle('gam-collapsed');
            btn.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
            var label = btn.querySelector('[data-gam-toggle-label]');
            if (label) {
                label.textContent = collapsed ? 'Expandir valores e custos' : 'Recolher valores e custos';
            }
            var icon = btn.querySelector('i');
            if (icon) {
                icon.className = collapsed ? 'fa fa-chevron-down' : 'fa fa-chevron-up';
            }
        });
    });
});
</script>

<?php if ($modoImpressao): ?>
<script>
window.addEventListener('load', function () {
    window.print();
});
</script>
<?php endif; ?>

<?php rodape(); ?>
