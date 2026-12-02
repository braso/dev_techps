<?php
/**
 * Renderização da demo pública.
 */

if (!function_exists('esci_demo_render_operacao')) {
    function esci_demo_render_operacao(array $dados): string
    {
        $dias = [
            "todos" => "Todos os dias",
            "seg_sab" => "Segunda a sábado",
            "seg_sex" => "Segunda a sexta",
        ];
        $horario = $dados["horario"] === "24h"
            ? "24 horas"
            : esci_min_to_time(esci_time_to_min($dados["abre"], 0))
                . " às " . esci_min_to_time(esci_time_to_min($dados["fecha"], 0));

        return esci_e($dias[$dados["dias"]] ?? "Todos os dias")
            . " · " . esci_e($horario);
    }
}

if (!function_exists('esci_demo_render_resumo_regimes')) {
    function esci_demo_render_resumo_regimes(array $simulacao): string
    {
        $html = '<div class="demo-compare">';
        foreach (["5x2", "12x36"] as $regime) {
            $r = $simulacao["resultados"][$regime] ?? null;
            if (!$r) {
                continue;
            }
            $m = $r["metricas"];
            $html .= '<div class="demo-compare-card">'
                . '<span class="demo-pill">' . esci_e($regime) . '</span>'
                . '<strong>' . intval($m["headcount_total"]) . ' pessoa(s)</strong>'
                . '<small>Cobertura: ' . number_format(floatval($m["cobertura"]), 1, ',', '') . '%</small>'
                . '</div>';
        }
        return $html . '</div>';
    }
}

if (!function_exists('esci_demo_render_resultado')) {
    function esci_demo_render_resultado(array $simulacao, bool $paraPdf = false): string
    {
        $dados = $simulacao["dados"];
        $html = '<div class="demo-result">';
        $html .= '<div class="demo-watermark" aria-hidden="true"><span>SIMULAÇÃO</span><span>TECHPS</span></div>';
        $html .= '<div class="demo-result-inner">';

        if ($paraPdf) {
            $html .= '<div class="demo-print-head">'
                . '<div class="demo-print-brand">'
                . '<img src="../imagens/logo.png" alt="TechPS" class="demo-print-logo">'
                . '<span>Escala Inteligente · simulação gratuita</span>'
                . '</div>'
                . '<div class="demo-print-head-meta">'
                . '<span>Gerado em ' . date("d/m/Y H:i") . '</span>'
                . '<span>Documento ilustrativo — não é uma escala publicada</span>'
                . '</div>'
                . '</div>';
        }

        $html .= '<div class="demo-result-head">'
            . '<div>'
            . '<span class="demo-kicker">Resultado da simulação</span>'
            . '<h2>' . esci_e($dados["nome_negocio"]) . '</h2>'
            . '<p>' . esci_demo_render_operacao($dados) . ' · 2 funções</p>'
            . '<p class="demo-small">Premissas ilustrativas: base semanal de 42h e acordo para 8h24. Não representam uma CCT real.</p>'
            . '</div>'
            . '<div class="demo-result-stamp">SIMULAÇÃO<br>GRATUITA</div>'
            . '</div>';

        $html .= '<div class="demo-functions-line">';
        foreach ($dados["funcoes"] as $funcao) {
            $html .= '<span><strong>' . esci_e($funcao["nome"]) . '</strong> · '
                . intval($funcao["pessoas"]) . ' pessoa(s) simultânea(s) · intervalo '
                . intval($funcao["intervalo"]) . ' min</span>';
        }
        $html .= '</div>';

        $html .= esci_demo_render_resumo_regimes($simulacao);

        foreach (["5x2", "12x36"] as $regime) {
            $resultado = $simulacao["resultados"][$regime] ?? null;
            if (!$resultado) {
                continue;
            }
            $metricas = $resultado["metricas"];
            $funcoes = $resultado["funcoes"];
            $turnos = $resultado["turnos"];

            $html .= '<section class="demo-regime">'
                . '<div class="demo-regime-head">'
                . '<div>'
                . '<span class="demo-pill">' . esci_e($regime) . '</span>'
                . '<h3>Proposta em ' . esci_e($regime) . '</h3>'
                . '<p>Comparação de cobertura, pessoas e escala semanal.</p>'
                . '</div>'
                . '<div class="demo-regime-total"><span>Pessoas</span><strong>' . intval($metricas["headcount_total"]) . '</strong></div>'
                . '</div>';

            $html .= '<div class="esci-metrics-grid demo-metrics">'
                . '<div class="esci-metric esci-metric-primary"><span>Pessoas necessárias</span><strong>' . intval($metricas["headcount_total"]) . '</strong><small>' . intval($metricas["headcount_base"]) . ' na escala</small></div>'
                . '<div class="esci-metric"><span>Cobertura</span><strong>' . number_format(floatval($metricas["cobertura"]), 1, ',', '') . '%</strong><small>' . number_format(floatval($metricas["deficit_horas"]), 1, ',', '') . 'h de déficit</small></div>'
                . '<div class="esci-metric"><span>Carga semanal</span><strong>' . number_format(floatval($metricas["horas"]), 1, ',', '') . 'h</strong><small>demanda total de pessoas-hora</small></div>'
                . '</div>';

            if (empty($turnos)) {
                $html .= '<div class="esci-alert esci-alert-erro"><i class="fa fa-times-circle"></i><div>Não foi possível gerar uma escala neste regime com os dados informados.</div></div>';
            } else {
                $html .= '<div class="esci-card demo-roster-card">'
                    . '<div class="esci-card-title"><span class="esci-kicker">Escala semanal</span><h3>Nomes fictícios para visualização</h3></div>'
                    . esci_render_escala_nominal($turnos, $funcoes)
                    . '</div>';
            }

            $html .= '</section>';
        }

        $html .= '<div class="demo-disclaimer">'
            . '<strong>Simulação ilustrativa.</strong> A escala publicada precisa ser validada pelo RH/jurídico e negociada com o sindicato quando aplicável.'
            . '</div>';

        $html .= '</div></div>';
        return $html;
    }
}

if (!function_exists('esci_demo_render_lead_form')) {
    function esci_demo_render_lead_form(string $csrf, array $erros = [], array $valores = []): string
    {
        $html = '<section class="demo-lead" id="baixar-pdf">'
            . '<div class="demo-lead-copy">'
            . '<span class="demo-kicker">PDF completo + atendimento TechPS</span>'
            . '<h2>Quer baixar esta simulação?</h2>'
            . '<p>O resultado continua livre na tela. Para liberar o PDF com marca d’água, informe seus dados de contato.</p>'
            . '<div class="demo-promo">'
            . '<strong><i class="fa fa-bullhorn"></i> Quer uma simulação completa e real?</strong>'
            . '<p>Além do PDF, a TechPS pode montar um estudo completo com os seus funcionários, escalas atuais, férias, absenteísmo e as necessidades reais da sua operação.</p>'
            . '<span>Faça o cadastro abaixo e a TechPS entra em contato com você.</span>'
            . '</div>'
            . '<ul>'
            . '<li>PDF em A4 paisagem com as duas opções: 5x2 em 8h24 e 12x36.</li>'
            . '<li>Watermark de simulação e resumo executivo.</li>'
            . '<li>Atendimento para uma simulação completa com os dados reais do seu negócio.</li>'
            . '</ul>'
            . '</div>'
            . '<div class="demo-lead-form-wrap">';

        if (!empty($erros)) {
            $html .= '<div class="demo-form-errors"><strong>Revise os dados:</strong><ul>';
            foreach ($erros as $erro) {
                $html .= '<li>' . esci_e($erro) . '</li>';
            }
            $html .= '</ul></div>';
        }

        $html .= '<form method="post" action="demo.php" class="demo-lead-form" autocomplete="on">'
            . '<input type="hidden" name="acao" value="lead">'
            . '<input type="hidden" name="csrf" value="' . esci_e($csrf) . '">'
            . '<div class="demo-hp" aria-hidden="true"><label>Site<input type="text" name="site" tabindex="-1" autocomplete="off"></label></div>'
            . '<div class="demo-field"><label for="lead_nome">Nome *</label><input id="lead_nome" type="text" name="lead_nome" maxlength="160" required value="' . esci_e($valores["lead_nome"] ?? "") . '"></div>'
            . '<div class="demo-field"><label for="lead_empresa">Empresa *</label><input id="lead_empresa" type="text" name="lead_empresa" maxlength="160" required value="' . esci_e($valores["lead_empresa"] ?? "") . '"></div>'
            . '<div class="demo-field"><label for="lead_email">E-mail *</label><input id="lead_email" type="email" name="lead_email" maxlength="190" required value="' . esci_e($valores["lead_email"] ?? "") . '"></div>'
            . '<div class="demo-field"><label for="lead_telefone">Telefone/WhatsApp *</label><input id="lead_telefone" type="tel" name="lead_telefone" maxlength="40" required value="' . esci_e($valores["lead_telefone"] ?? "") . '"></div>'
            . '<label class="demo-consent"><input type="checkbox" name="lead_consentimento" value="1" required> Autorizo o contato da TechPS sobre esta simulação e sobre uma análise completa com os dados reais do meu negócio, conforme o atendimento comercial.</label>'
            . '<button type="submit" class="demo-btn demo-btn-primary demo-btn-block"><i class="fa fa-file-pdf-o"></i> Liberar PDF</button>'
            . '<p class="demo-small">O PDF abre em uma página de impressão. Use “Salvar como PDF” na janela do navegador.</p>'
            . '</form></div></section>';

        return $html;
    }
}

if (!function_exists('esci_demo_render_erros')) {
    function esci_demo_render_erros(array $erros): string
    {
        if (empty($erros)) {
            return "";
        }
        $html = '<div class="demo-form-errors"><strong>Revise os dados:</strong><ul>';
        foreach ($erros as $erro) {
            $html .= '<li>' . esci_e($erro) . '</li>';
        }
        return $html . '</ul></div>';
    }
}
