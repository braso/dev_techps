<?php
/**
 * Glossário e ajudas contextuais do módulo.
 */

if (!function_exists('esci_render_glossary')) {
    function esci_render_glossary(): string
    {
        $termos = [
            ["Cenário", "Uma simulação salva. Ele não altera a escala oficial, o ponto ou a folha."],
            ["Operação", "Dias e horários em que o negócio funciona. Pode ser 24h ou ter horário de abertura/fechamento."],
            ["Jornada semanal", "Base única do cenário: 40h, 42h ou 44h. Com 42h e acordo para 8h24, o 5x2 usa 8h24/dia."],
            ["Horário da função", "Janela e dias em que a função funciona quando é diferente da operação. Ex.: operação 24h, gerente 08–18 de segunda a sexta."],
            ["Presença", "Tempo total entre entrada e saída, incluindo o almoço/intervalo. Ex.: 08–18 = 10h de presença."],
            ["Jornada efetiva", "Horas realmente trabalhadas, sem contar o almoço/intervalo. Ex.: presença 10h – 2h de almoço = 8h efetivas."],
            ["Almoço/intervalo", "Pausa dentro do turno. O sistema desconta esse tempo das horas efetivas e do custo, mas mantém o horário de presença para a cobertura."],
            ["Limite legal", "Máximo de horas semanais permitido pela legislação na data do cenário: 44h até 15/12/2026, 42h até 15/12/2027 e 40h depois."],
            ["Proposta", "Resultado calculado pelo motor: turnos, headcount, custo e alertas. Cada geração cria uma versão."],
            ["Calculado", "Cenário com uma proposta gerada e sem alterações posteriores."],
            ["Rascunho", "Cenário criado ou alterado depois da última proposta; é preciso gerar novamente."],
            ["Proposta desatualizada", "Aviso de que o cenário mudou depois do último cálculo; os números exibidos podem estar antigos."],
            ["Déficit", "Horas ou pessoas que faltam para atender a necessidade."],
            ["Turno", "Bloco de trabalho com horário de início e fim."],
            ["Folga", "Dia ou período sem trabalho. No 5x2 são duas folgas por semana."],
            ["Absenteísmo/férias", "Percentual estimado de faltas, férias, afastamentos e treinamentos. Serve para calcular a reserva de pessoas."],
            ["CCT", "Convenção ou acordo coletivo da categoria. Pode prever intervalo, domingo, 12x36, adicional noturno e outras regras."],
            ["Acordo para 8h24", "Com base 42h e acordo ativo (CCT ou decisão judicial), o 5x2 é gerado em 8h24/dia (42h/semana). Sem acordo, o 5x2 fica em 8h/dia (40h)."],
            ["STF", "Supremo Tribunal Federal. A opção “Decisão judicial (STF)” se refere à cautelar que autorizou a distribuição de 42h em 8h24; confirme a vigência antes de usar."],
            ["DSR", "Descanso semanal remunerado. A EC 141/2026 prevê dois dias por semana, um deles preferencialmente no domingo."],
            ["Intervalo intrajornada", "Pausa para descanso/alimentação. Acima de 6h, a regra geral é 1h; CCT pode reduzir para 30 min."],
            ["Adicional", "Valor extra pago sobre a hora normal em condições específicas, como noturno, domingo ou feriado."],
            ["Função", "Agrupamento de atividades com a mesma necessidade de cobertura (frentista, caixa, loja, gerência etc.)."],
            ["Postos de trabalho", "Quantidade de locais de trabalho da função. Ex.: 4 bombas, 2 guichês, 3 consultórios."],
            ["Pessoas desejadas", "Quantidade de pessoas que o gestor quer para a função. Se preenchida, vence a quantidade de postos."],
            ["Base da função", "Regra de cobertura: Pessoas desejadas > Postos (1 pessoa por posto) > mínimo automático."],
            ["Cobertura mínima automática", "Se a função não tiver postos, pessoas nem faixas, o sistema usa 1 pessoa por função operacional. A gerência usa 1 pessoa no horário administrativo padrão (08–18)."],
            ["Custo/hora", "Custo bruto de uma hora de trabalho, antes dos encargos."],
            ["Encargos", "Percentual de encargos sociais e trabalhistas sobre a hora (ex.: 70%)."],
            ["Adicional noturno", "Percentual pago pelas horas entre 22h e 5h."],
            ["Adicional domingo/feriado", "Percentual pago pelo trabalho em domingos e feriados, conforme CCT."],
            ["Faixa livre", "Faixa com todos os dias em zero. Não define quantidade: o sistema usa a maior demanda do dia naquele horário."],
            ["Demanda", "Quantidade exata de pessoas por horário. Faixas preenchidas prevalecem sobre a base; faixas livres recebem a maior demanda do dia."],
            ["Faixa de demanda", "Intervalo de horário com a mesma necessidade. Ex.: 18:00–22:00 com 3 pessoas."],
            ["5x2", "Cinco dias de trabalho e dois dias de folga por semana, que podem ser consecutivos ou não. Pode ser fixo (ex.: seg–sex) ou rotativo."],
            ["12x36", "Doze horas de trabalho e 36 horas de descanso. Para cobrir todos os dias, o sistema considera uma equipe de 2 pessoas (A/B) por turno."],
            ["6x1", "Seis dias de trabalho e um de folga. É legado: não é mais a regra geral a partir de 16/12/2026."],
            ["Headcount", "Quantidade de pessoas físicas necessárias, incluindo a reserva para faltas/férias."],
            ["Reserva", "Pessoas extras para cobrir absenteísmo, férias e treinamento sem descobrir a operação."],
            ["Cobertura", "Percentual da necessidade que a escala consegue atender."],
            ["Sobrecobertura", "Horas escaladas acima da necessidade. Pode ser folga operacional ou custo evitável."],
            ["Carga semanal", "Soma de pessoas-hora necessárias por semana."],
            ["Vagas", "Quantidade de turnos iguais sugeridos. Ex.: 2 vagas de 06:00–14:00."],
            ["Pessoas (no turno)", "Quantidade de pessoas físicas naquele turno. No 12x36, uma vaga usa 2 pessoas (A/B)."],
            ["Custo mensal", "Estimativa com horas normais, encargos, noturno, domingo/feriado e reserva. Não substitui a folha."],
            ["Erro", "Impede uma escala de ser considerada válida. Ex.: 6x1 após 16/12/2026."],
            ["Atenção", "Ponto que precisa de revisão ou validação jurídica. Ex.: 12x36 sem CCT."],
            ["Informativo", "Observação ou boa prática. Ex.: conferir as duas folgas semanais."],
        ];

        $html = '<details class="esci-glossary">'
            . '<summary><i class="fa fa-question-circle"></i> Entenda os termos e campos do módulo</summary>'
            . '<div class="esci-glossary-grid">';
        foreach ($termos as $termo) {
            $html .= '<div class="esci-glossary-item">'
                . '<strong>' . esci_e($termo[0]) . '</strong>'
                . '<span>' . esci_e($termo[1]) . '</span>'
                . '</div>';
        }
        $html .= '</div></details>';
        return $html;
    }
}

if (!function_exists('esci_render_help_details')) {
    function esci_render_help_details(string $resumo, string $conteudo): string
    {
        return '<details class="esci-table-help">'
            . '<summary><i class="fa fa-info-circle"></i> ' . esci_e($resumo) . '</summary>'
            . '<div class="esci-table-help-body">' . $conteudo . '</div>'
            . '</details>';
    }
}
