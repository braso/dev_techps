# Estudo: módulo de sugestão inteligente de escalas

**Data:** 24/11/2026  
**Base analisada:** `dev_techps/armazem_paraiba` (PHP + MySQL, tabelas `parametro`, `escala`, `escala_dia`, `empresa`, `funcionario`/`entidade`)  
**Status:** proposta de produto e arquitetura; **MVP implementado** em `armazem_paraiba/escala_inteligente/` (ver `README.md` do módulo).  
**Aviso:** este é um estudo técnico, não parecer jurídico. As regras abaixo precisam ser validadas pelo jurídico/contabilidade da empresa, especialmente CCT, domingo/feriado e 12x36 após 2027.

---

## 1. Resumo executivo

O sistema atual já guarda **jornadas contratuais** (`parametro`) e **padrões de escala** (`escala`/`escala_dia`), mas não tem a camada que responde à pergunta central do gestor:

> “Meu negócio funciona nesses horários, com esses picos. Quantas pessoas eu preciso e quais escalas cobrem isso com o menor custo e sem violar a lei?”

A proposta é criar um módulo **antes** da escala atual, chamado aqui de **Escala Inteligente**, com cinco camadas interligadas:

```text
Horário do negócio
      ↓
Demanda por intervalo (picos)
      ↓
Necessidade de cobertura (pessoas por horário)
      ↓
Padrões de escala permitidos (5x2, 12x36, 4x3, mistos...)
      ↓
Proposta de escala + custo + validação legal
      ↓
Alocação das pessoas e publicação
```

O valor não está só em “gerar uma escala”. Está em **simular cenários e mostrar o impacto de cada decisão**:

- abrir 1 hora mais tarde;
- aumentar 20% o movimento no pico;
- trocar 5x2 por 12x36;
- contratar mais 1 pessoa ou pagar hora extra;
- cumprir a nova regra 5x2 sem reduzir salário.

**Urgência:** a Emenda Constitucional nº 141/2026 começa a valer em **16/12/2026**, ou seja, em poucas semanas. Antes de construir o otimizador completo, vale entregar uma **Fase 0: diagnóstico 5x2** das escalas e jornadas já cadastradas. Isso gera valor imediato e reduz risco trabalhista.

---

## 2. O que já existe e o que falta

### 2.1 O que já existe

| Item | Onde está | Uso no novo módulo |
|---|---|---|
| Empresa/unidade | `empresa` | Escopo do cenário |
| Jornada contratual | `parametro` (`para_tx_tipo = escala` ou `horas_por_dia`) | Fonte da jornada atual e do custo/hora |
| Padrão de escala | `escala` + `escala_dia` | Dias do ciclo, horários, intervalo, DSR e % trabalhado |
| Funcionário | `funcionario`/`entidade`, setor (`grupos_documentos`), cargo (`operacao`) | Alocação, skills e custo |
| Feriados | `feriado_parametro`, `feriado_funcionario` | Demanda e adicionais |
| Categoria/sindicato | `parametro.para_tx_categoria`, `para_tx_sindicato`, `acordo` | Regras de CCT |
| Ponto trabalhado | Tabelas do ponto | Histórico de absenteísmo, horas extras e aderência |

### 2.2 O que falta

- Curva de demanda por dia da semana e horário.
- Cálculo de necessidade de cobertura (pessoas por intervalo).
- Catálogo de padrões combináveis (fixo + rotativo + 12x36).
- Cálculo de FTE, headcount e custo.
- Motor que monta a proposta e explica o porquê.
- Motor de regras legais versionado por vigência.
- Alocação nominal das pessoas com férias, folgas, skills e preferências.
- Comparação de cenários e publicação/exportação para a escala atual.

O ponto mais importante: **não substituir `parametro`/`escala` no primeiro momento**. O novo módulo deve ler esses dados, propor ajustes e, só depois de aprovado, publicar/exportar. Isso evita quebrar folha, ponto e histórico.

---

## 3. Conceito: cinco camadas relativas e interligadas

### Camada 1 — Negócio e horários

Entradas:

- dias e horários de funcionamento por unidade;
- horários de pico (janelas e intensidade);
- funções/setores que precisam de cobertura;
- mínimo de pessoas por função;
- produtividade e tempo médio de atendimento;
- regime contratual permitido (5x2, 12x36, 4x3, etc.);
- CCT e regras da categoria.

Saídas:

- calendário de operação;
- curvas de demanda;
- restrições do cenário.

Exemplo de entrada que o gestor preencheria:

| Dia | Funcionamento | Picos | Mínimo por função |
|---|---|---|---|
| Seg–Sex | 08:00–22:00 | 11:30–14:00 (+60%); 17:30–20:30 (+100%) | Caixa 2; reposição 2; atendimento 1 |
| Sábado | 08:00–22:00 | 10:00–14:00 (+80%); 17:00–20:00 (+100%) | Caixa 3; reposição 2; atendimento 1 |
| Domingo | 08:00–14:00 | 10:00–12:00 (+50%) | Caixa 2; reposição 1 |

O sistema converte isso em uma curva de 30 em 30 minutos. Se o gestor tiver o número de transações por hora, pode informar diretamente e o cálculo fica mais preciso.

### Camada 2 — Demanda

A demanda pode ser informada de três formas, em ordem de sofisticação:

1. **Simples:** “movimento normal = 1, pico = 1,8” + mínimo de pessoas.
2. **Por pessoas:** o gestor informa diretamente quantas pessoas quer no horário.
3. **Por volume:** transações/vendas/atendimentos por intervalo × tempo médio de serviço × ocupação desejada.

O sistema deve aceitar as três e converter tudo para uma **curva de necessidade por intervalo** (ideal: buckets de 15 ou 30 minutos).

### Camada 3 — Necessidade de cobertura

Aqui respondemos “quantas pessoas”. Há três números diferentes que não podem ser confundidos:

| Número | O que significa | Uso |
|---|---|---|
| **Pessoas por intervalo** | Quantas pessoas precisam estar trabalhando naquele horário | Cobertura do pico |
| **FTE** | Horas semanais necessárias ÷ horas produtivas por pessoa | Orçamento de mão de obra |
| **Headcount** | Pessoas físicas na folha, incluindo folguistas, férias e absenteísmo | Contratação e custo |

Fórmulas de referência:

```text
R[t] = ceil( volume[t] × tempo_medio_atendimento / (ocupacao × duracao_do_bucket) ) + minimo[t]

W = Σ R[t] × duracao_do_bucket        (em pessoas-hora por semana)

H_produtiva = horas_contratuais × (1 - absenteismo) × (1 - ferias/treinamento)

FTE = W / H_produtiva
```

O **headcount real** não é simplesmente `ceil(FTE)`: a escala é feita de blocos indivisíveis (6h, 8h, 8h24, 12h), com folgas e picos. Por isso o número final sai do otimizador, não só da divisão.

### Camada 4 — Padrões de escala

Um “padrão” é um ciclo completo que uma pessoa pode cumprir. Exemplos:

- **5x2 fixo:** seg–sex, 8h/dia, folgas sáb/dom.
- **5x2 rotativo:** 5 dias trabalhados e 2 folgas por semana, com folgas revezadas (necessário para operar 7 dias).
- **5x2 de transição:** 42h semanais distribuídas em 5 dias de até 8h24, quando houver base legal (CCT ou decisão judicial).
- **12x36:** 12h de trabalho + 36h de descanso; média de 42h semanais; duas equipes (dia/noite) para 24h.
- **4x3:** 4 dias de 9h ou 12h + 3 folgas; depende de CCT/categoria.
- **6x1:** legado; válido até 15/12/2026 como regra geral, depois deve ser auditado/adaptado.
- **Ciclo customizado:** 7, 14, 21 ou 28 dias, com dias de trabalho/folga e horários por dia.

O sistema deve permitir **misturar padrões por função**:

- administrativo: 5x2 fixo;
- loja: 5x2 rotativo + 12x36 para abertura/fechamento;
- segurança/portaria: 12x36;
- picos: 5x2 parcial ou 6h.

E também **fixas + rotativas**:

- “fixa” = mesmo horário e mesmos dias toda semana;
- “rotativa” = ciclo com folgas ou turnos alternados;
- “mista” = funções diferentes com padrões diferentes, ou um mesmo time com parte fixa e parte rotativa.

### Camada 5 — Proposta, custo e conformidade

Saídas:

- quantas vagas por padrão, por dia e horário;
- heatmap de demanda × cobertura;
- custo semanal/mensal (salário, encargos, noturno, feriado, DSR, hora extra);
- lista de violações legais (erro/alerta/informação);
- explicação: “por que 9 pessoas?”;
- cenários alternativos para comparar;
- alocação nominal e publicação.

---

## 4. Leis trabalhistas que o motor precisa considerar

### 4.1 Linha do tempo (Brasil, 24/11/2026)

| Data | O que muda | Efeito no sistema |
|---|---|---|
| 16/10/2026 | Promulgada a **EC 141/2026** | Regras antigas ainda valem até 15/12/2026 |
| Até 15/12/2026 | Jornada de 44h e 6x1 ainda permitidas como regra geral | Cenário “legado” para diagnóstico |
| **16/12/2026** | **5x2 como regra geral**, 2 dias de repouso remunerado, jornada máxima de **42h/semana**, divisor 210 | Nova regra padrão; 8h/dia; 8h24 só com base legal |
| **16/12/2027** | Jornada máxima de **40h/semana**, divisor 200 | Reavaliar 12x36 e dimensionamento |
| 16/10/2027 | Contratos com o Poder Público têm prazo de 12 meses para adequação | Regra específica por empresa |
| Em aberto | Portaria do MTE sobre DSR e regimes especiais; regulamentação de 12x36; possível lei complementar para MEI/ME/EPP | Regras precisam ser versionadas, não “chumbadas” no código |

### 4.2 Regras duras (bloqueiam publicação)

1. **Jornada semanal máxima**
   - 44h até 15/12/2026;
   - 42h de 16/12/2026 a 15/12/2027;
   - 40h a partir de 16/12/2027.
   - Verificar tanto a semana-calendário quanto a média móvel/4 semanas, para evitar “semana boa, semana ruim”.

2. **Jornada diária**
   - Regra constitucional: 8h/dia.
   - Na transição de 42h, a distribuição em 5 dias dá 8h24/dia. Isso exige **CCT/acordo coletivo** ou base judicial (há decisão cautelar do STF nas ADIs 8.041/8.042, de novembro/2026, permitindo a distribuição sem adicional pelos 24 minutos quando não houver negociação coletiva até 15/12/2026 — sujeita a confirmação).
   - O sistema deve tratar isso como **opção configurável com fonte legal**, nunca como regra universal.

3. **Dois dias de repouso semanal remunerado**
   - Regra geral: 2 dias por semana, um deles preferencialmente no domingo.
   - A EC permite, excepcionalmente, regime compensatório por CCT/acordo que assegure, por semana e na média do mês-calendário, 2 dias de repouso semanal e pelo menos 1 dia dentro do período máximo de 1 semana de trabalho.
   - Para 12x36, a forma de encaixe dos 2 repousos ainda depende de regulamentação/interpretação; o sistema deve calcular e sinalizar, não presumir.

4. **Intervalo intrajornada**
   - Jornada > 6h: 1h a 2h; pode ser reduzida a 30 min por CCT.
   - Jornada de 4h a 6h: 15 min.
   - Se não concedido, gera pagamento de hora extra (Súmula 437 do TST).
   - Em 12x36, o intervalo normalmente é de 1h e não é coberto; o sistema deve separar **horas de presença**, **horas efetivas** e **horas pagas**.

5. **Descanso entre jornadas**
   - Mínimo de 11h entre o fim de uma jornada e o início da outra (CLT art. 66).
   - Na 12x36, o descanso é de 36h após cada plantão.
   - O alocador não pode montar “fecha-abre” sem 11h.

6. **Adicional noturno**
   - 22h às 5h; hora noturna reduzida (52 min 30 s) e adicional mínimo de 20%, salvo regra mais favorável.
   - Afeta custo e, em alguns casos, a jornada legal; a cobertura usa horas de relógio, o custo usa horas legais.

7. **Horas extras**
   - Limite de 2h/dia, salvo compensação/banco de horas.
   - Adicional mínimo de 50%; 100% em domingos/feriados quando não compensados, conforme CCT.
   - O otimizador pode usar hora extra como “válvula” no pico, mas deve mostrar custo e risco (habitualidade).

8. **12x36**
   - Prevista no art. 59-A da CLT, por acordo individual escrito ou convenção coletiva.
   - Média de 42h semanais (12h × 3,5 plantões), compatível com a transição de 42h.
   - A partir de 16/12/2027, com o teto de 40h, a média de 42h ultrapassa o limite. O Decreto 13.173/2026 determina compensação ou pagamento de horas extras quando a média mensal superar o limite semanal, nos termos da CCT. Ainda não há resposta consolidada para 2027; o sistema deve tratar como **risco alto** e simular alternativas (folga adicional, plantão menor, regime diferenciado).
   - Meses com 16 plantões (192h) podem estourar a média mesmo antes de 2027; calcular por mês-calendário.

9. **Turnos ininterruptos de revezamento**
   - Regra geral: 6h/dia, salvo CCT/acordo que fixe outra duração.
   - Mesmo com CCT, a média mensal não pode ultrapassar o limite semanal (42h/40h) e devem existir 2 dias de repouso.

10. **6x1**
    - Deixa de ser regra geral em 16/12/2026.
    - Contratos em vigor precisam ser adequados; cláusulas de CCT incompatíveis perdem efeito após 2 meses da publicação.
    - O diagnóstico deve listar todos os padrões 6x1/44h ativos e o impacto da migração.

11. **Domingo, feriado e CCT**
    - Trabalho em domingo no comércio varejista tem regras próprias (ex.: Lei 10.101/2000 e CCT), inclusive folga dominical periódica.
    - Feriados podem ser trabalhados com compensação/adicional conforme CCT.
    - O motor deve carregar a CCT da categoria e da empresa; regra coletiva pode prevalecer sobre a lei em pontos permitidos (art. 611-A da CLT), mas não pode afrontar limites constitucionais.

12. **Salário e divisor**
    - A redução de jornada não pode reduzir salário.
    - Divisores: 210 para 42h e 200 para 40h.
    - O custo/hora sobe; o simulador deve mostrar o impacto financeiro, não só o headcount.

### 4.3 Regras macias (geram alerta, não bloqueiam)

- justiça na distribuição de fins de semana, feriados e noturnos;
- preferências dos funcionários;
- folgas consecutivas;
- evitar sequência “fecha-abre”;
- evitar horas extras habituais;
- equilíbrio de carga entre equipes;
- skills e experiência;
- custo total.

### 4.4 Como representar as regras sem “chumbar” a lei

Criar um catálogo `escala_regra` com:

- código (`JORNADA_SEMANAL_MAX`, `INTERVALO_MIN`, `DSR_DOIS_DIAS`, `NOTURNO`, `12X36_MEDIA_MENSAL`, etc.);
- fonte (`CF art. 7º XIII`, `EC 141/2026 art. 6º`, `Decreto 13.173/2026 art. 3º`, `CLT art. 59-A`, `CCT 2026 cláusula X`);
- vigência (`data_inicio`, `data_fim`);
- abrangência (nacional, estadual, sindicato, empresa, cargo);
- tipo (`hard`/`soft`);
- parâmetros em JSON;
- handler/validador no código (nunca `eval`).

O validador roda em dois níveis:

1. **Padrão:** o padrão é elegível para aquela função/data?
2. **Pessoa:** a alocação nominal cumpre jornada, descanso, DSR, intervalo e CCT?

Isso permite atualizar a regra quando sair a portaria do MTE ou mudar a CCT, sem deploy e sem reescrever o motor.

---

## 5. Como calcular “quantas pessoas” na prática

### 5.1 Exemplo numérico

Loja aberta:

- segunda a sábado: 10h–22h (12h/dia);
- domingo: 10h–18h (8h);
- necessidade por horário:
  - 10h–16h: 3 pessoas;
  - 16h–20h: 5 pessoas;
  - 20h–22h: 3 pessoas;
  - domingo 10h–14h: 3; 14h–18h: 4.

Carga semanal:

```text
Seg–Sáb: (3×6 + 5×4 + 3×2) = 44 pessoas-hora/dia × 6 = 264
Domingo: (3×4 + 4×4) = 28
Total W = 292 pessoas-hora/semana
```

Com jornada de 42h e 12% de absenteísmo/férias/treinamento:

```text
H_produtiva = 42 × 0,88 = 36,96h
FTE = 292 / 36,96 = 7,9 → 8 pessoas (teórico)
```

Mas o pico exige 5 pessoas simultâneas e a operação é 7 dias. O otimizador pode precisar de **9 pessoas** para cobrir folgas, picos e descanso. Com 40h:

```text
H_produtiva = 40 × 0,88 = 35,2h
FTE = 292 / 35,2 = 8,3 → 9 pessoas (teórico)
```

Ou seja: a redução de 42h para 40h pode não mudar o headcount em um caso e mudar em outro. **Só a simulação com a curva de picos responde.**

### 5.2 Tabela de referência por posto

| Operação | Padrão | Pessoas por posto |
|---|---|---:|
| 24h/dia, 7 dias | 12x36 (2 diurnos + 2 noturnos) | 4 |
| 24h/dia, 7 dias | 5x2 42h | 4,0 teórico; 5 na prática (21 turnos/semana) |
| 24h/dia, 7 dias | 5x2 40h | 4,2 teórico; 5 na prática |
| 12h/dia, 7 dias | 12x36 | 2 |
| 8h/dia, 5 dias | 5x2 40h | 1 |
| 8h/dia, 6 dias | 6x1/5x2 com folga rotativa | 1,14–1,2 (teórico) |
| 8h/dia, 7 dias | 5x2 42h/40h | 1,33–1,4 (teórico) |

Esses números são pontos de partida. O motor precisa considerar intervalo, absenteísmo, férias, treinamento, 2 RSR e picos.

### 5.3 12x36 não é solução para tudo

- Para **24h ininterruptas**, 12x36 é eficiente: 4 pessoas por posto.
- Para **14h/dia**, 12x36 pode sobrar em alguns horários e faltar em outros; muitas vezes o melhor é **12x36 + 5x2** cobrindo abertura/fechamento.
- Para **pico de 4h**, 5x2 parcial/6h pode ser mais barato que 12x36.
- O sistema deve comparar: 12x36 puro, 5x2 puro, misto, 5x2 + hora extra.

---

## 6. Catálogo de padrões e “receitas” de escala

### 6.1 Padrões iniciais

| Código | Nome | Ciclo | Uso típico | Observação legal |
|---|---|---|---|---|
| `5X2_FIXO` | 5x2 fixo | 7 dias | Administrativo, suporte | Folgas fixas; 2 RSR |
| `5X2_ROTATIVO` | 5x2 rotativo | 7/14/21 dias | Loja 7 dias | Folgas revezadas; domingo preferencial |
| `5X2_42_TRANSICAO` | 5x2 42h (8h24) | 7 dias | Transição 2026–2027 | Exige CCT ou base judicial |
| `12X36_DIA` | 12x36 diurno | 2 dias | Portaria, segurança, saúde | 12h + 36h; média 42h |
| `12X36_NOITE` | 12x36 noturno | 2 dias | 24h | Noturno + 36h |
| `4X3` | 4x3 | 7 dias | Saúde, operações contínuas | Dependente de CCT |
| `6X1_LEGADO` | 6x1 | 7 dias | Diagnóstico até 15/12/2026 | Não usar como novo padrão |
| `CUSTOM` | Ciclo customizado | 7–28 dias | Casos específicos | Validar no motor |

### 6.2 “Receita” de cenário

Um cenário pode ser descrito como:

```text
Unidade: Loja Centro
Operação: Seg–Sáb 10–22; Dom 10–18
Funções: Caixa (8), Reposição (3), Portaria (2)

Receita:
- 4 vagas 12x36 (2 dia + 2 noite) para portaria/segurança
- 6 vagas 5x2 rotativo para caixa
- 2 vagas 5x2 fixo para administrativo
- 1 vaga 5x2 parcial 6h para pico 16–22
```

O motor calcula cobertura, custo, FTE, headcount e conformidade dessa receita. O gestor pode fixar (lock) algumas vagas e pedir para o sistema otimizar o restante.

---

## 7. Modelo de dados proposto

Nomes provisórios; adaptar ao padrão da base. Usar `INT` para minutos e `DATE`/`DATETIME` para vigência. JSON em `LONGTEXT` para compatibilidade com o banco atual.

### 7.1 Tabelas principais

| Tabela | Papel | Campos-chave |
|---|---|---|
| `escala_cenario` | Cabeçalho do cenário | id, empresa_id, nome, data_inicio, data_fim, status, granularidade_min, parametros_json |
| `escala_cenario_funcao` | Funções do cenário | id, cenario_id, nome, setor_id, cargo_id, custo_hora, encargos_pct, tempo_medio_min, ocupacao_pct, produtividade_pct, min_pessoas, permite_5x2, permite_12x36 |
| `escala_demanda` | Curva de demanda | id, cenario_id, funcao_id, dia_semana, minuto_inicio, minuto_fim, volume, pessoas_min, origem, confianca |
| `escala_padrao` | Padrão de escala | id, empresa_id, codigo, nome, regime, ciclo_dias, horas_semana_media, intervalo_min, intervalo_pago, rotacao, base_legal, vigencia_inicio, vigencia_fim |
| `escala_padrao_dia` | Dias do ciclo | id, padrao_id, dia_ciclo, trabalha, hora_inicio_min, hora_fim_min, intervalo_min |
| `escala_necessidade` | Cobertura calculada | id, cenario_id, funcao_id, dia_semana, minuto_inicio, minuto_fim, pessoas_necessarias, pessoas_escaladas, deficit, cobertura_pct |
| `escala_proposta` | Versão da proposta | id, cenario_id, versao, status, headcount, custo_total, cobertura_pct, deficit_total, algoritmo, gerado_em, aprovado_por |
| `escala_proposta_turno` | Vagas por turno | id, proposta_id, padrao_id, funcao_id, dia_semana, hora_inicio_min, hora_fim_min, vagas, custo_unitario, bloqueado |
| `escala_alocacao` | Pessoa × data × turno | id, proposta_id, funcionario_id, data, turno_id, status, origem, observacao |
| `escala_regra` | Catálogo legal | id, codigo, titulo, fonte, tipo, abrangencia, abrangencia_id, vigencia_inicio, vigencia_fim, handler, parametros_json, prioridade |
| `escala_validacao` | Resultado da validação | id, proposta_id, regra_id, severidade, mensagem, entidade_tipo, entidade_id, data_referencia, detalhe_json |
| `escala_publicacao` | Histórico de publicação | id, proposta_id, data_publicacao, publicado_por, parametro_id, observacao |
| `escala_funcionario_habilidade` | Skills | id, funcionario_id, funcao_id, nivel, certificacao |
| `escala_funcionario_preferencia` | Preferências | id, funcionario_id, tipo, valor, peso, vigencia |

### 7.2 Relacionamentos

```mermaid
erDiagram
    EMPRESA ||--o{ ESCALA_CENARIO : possui
    ESCALA_CENARIO ||--o{ ESCALA_CENARIO_FUNCAO : define
    ESCALA_CENARIO ||--o{ ESCALA_DEMANDA : possui
    ESCALA_CENARIO_FUNCAO ||--o{ ESCALA_DEMANDA : demanda
    ESCALA_CENARIO ||--o{ ESCALA_PROPOSTA : gera
    ESCALA_PADRAO ||--o{ ESCALA_PADRAO_DIA : detalha
    ESCALA_PROPOSTA ||--o{ ESCALA_PROPOSTA_TURNO : contem
    ESCALA_PROPOSTA ||--o{ ESCALA_ALOCACAO : aloca
    ESCALA_PROPOSTA ||--o{ ESCALA_VALIDACAO : valida
    ESCALA_REGRA ||--o{ ESCALA_VALIDACAO : aplica
    ESCALA_PADRAO ||--o{ ESCALA_PROPOSTA_TURNO : usa
```

### 7.3 Integração com a escala atual

Fluxo recomendado:

1. O módulo novo lê `empresa`, `parametro`, `escala`, `escala_dia`, `funcionario`.
2. Gera propostas em tabelas novas.
3. Ao publicar, cria/atualiza um `parametro` com `para_tx_tipo = 'escala'` e as linhas de `escala`/`escala_dia` do padrão aprovado, **somente após confirmação**.
4. Registra o vínculo em `escala_publicacao.parametro_id` e no `log_sistema`.
5. Mantém rollback: a proposta anterior continua disponível; a publicação é versionada.

Ponto a verificar na implementação: hoje o parâmetro parece ser por empresa (`empresa.empr_nb_parametro`). Se não houver vínculo individual funcionário→parâmetro, será necessário criar esse vínculo ou usar a alocação nova como fonte de verdade e exportar para o ponto.

---

## 8. Motor de geração: como montar a proposta

### 8.1 Pipeline

```text
1. Normalizar demanda em buckets de 15/30 min
2. Calcular necessidade R[t] por função
3. Filtrar padrões elegíveis (data, CCT, função, contrato)
4. Gerar turnos candidatos (padrão + horário de início + dias)
5. Selecionar quantidade de vagas por turno (otimização)
6. Alocar pessoas nominais
7. Validar regras legais e custo
8. Explicar e comparar cenários
```

### 8.2 Geração de candidatos

Para cada padrão elegível:

- variações de horário de início a cada 30 min dentro da janela de operação;
- variações de folga (pares de dias, rotação semanal/quinzenal);
- 12x36: dois turnos (dia/noite) e duas equipes;
- 5x2: turnos de 6h, 8h, 8h24 (se permitido), 12h (se CCT);
- 4x3/custom: conforme ciclo.

Limitar a centenas de candidatos por cenário. Não gerar padrão ilegal para depois “alertar”; filtrar antes.

### 8.3 Otimização (MVP)

Para o MVP, usar **guloso + busca local** em PHP:

1. Ordenar intervalos por déficit e peso de pico.
2. Escolher o turno que cobre mais déficit por real de custo.
3. Adicionar uma vaga por vez.
4. Busca local: mover início ±30 min, trocar padrão, remover vaga com sobrecobertura, realocar folga.
5. Parar por tempo (ex.: 3–5 s) ou por melhoria mínima.

Vantagens: explicável, rápido, sem nova infraestrutura. Desvantagem: não garante ótimo global.

### 8.4 Otimização exata (fase futura)

Formulação de set covering:

```text
min  Σ custo[s] × x[s] + Σ (penalidade_deficit × u[t] + penalidade_sobra × o[t])
s.a. Σ cobertura[s,t] × x[s] + u[t] - o[t] = R[t]   para todo t
     Σ x[s] ≤ headcount_max
     x[s] ∈ inteiros ≥ 0
```

Para alocação nominal, acrescentar `y[e,s]` (funcionário × turno) com skills, disponibilidade, férias, descanso e preferências. Aí sim vale um serviço Python com OR-Tools CP-SAT, se o volume justificar.

### 8.5 Alocação nominal

Regras:

- contrato e jornada do funcionário;
- skills/certificações;
- férias, afastamentos, folgas já marcadas;
- preferências e escala anterior;
- descanso de 11h / 36h;
- 2 RSR;
- equilíbrio de fins de semana/feriados/noturnos;
- custo (evitar hora extra se há folga).

Se não houver pessoa disponível, a vaga fica “em aberto” e o sistema mostra o gap. No MVP,
a escala mensal de visualização/impressão complementa as vagas sem funcionário cadastrado
com nomes fictícios; isso não representa contratação nem publicação. A escala publicada deve
manter a vaga em aberto. O modo alternativo **todo o cadastro em 5x2** usa todos os
funcionários ativos, exceto motoristas, sem criar fictícios e sem alterar a quantidade de
pessoas; ele apenas converte os horários existentes para 5x2.

### 8.6 Explicabilidade

Cada número deve ter uma explicação:

- “9 pessoas porque 5 cobrem o pico de 16–20h, 2 cobrem a abertura, 1 cobre o fechamento e 1 é folguista.”
- “12x36 foi escolhido porque o posto é 24h; 5x2 exigiria 4,2 FTE e mais 1 pessoa.”
- “Esta vaga viola 11h de descanso entre 22h de sábado e 8h de segunda.”
- “O custo subiu R$ X porque 3 plantões noturnos geram adicional.”

Isso é o que faz o gestor confiar e ajustar.

---

## 9. Arquitetura e integração

### 9.1 Estrutura sugerida

```text
armazem_paraiba/escala_inteligente/
  index.php              dashboard e lista de cenários
  cenario.php            wizard de configuração
  proposta.php           heatmap, custo e validação
  api.php                endpoints AJAX
  lib/
    schema.php           criação/atualização das tabelas
    demanda.php          normalização e cálculo de R[t]
    padroes.php          catálogo e geração de candidatos
    otimizador.php       guloso + busca local
    alocacao.php         funcionário × turno
    regras.php           validadores legais versionados
    custo.php            custo normal, noturno, feriado, extra
    publicacao.php       exportação para parametro/escala
```

### 9.2 Endpoints

- `POST salvar_cenario`
- `POST calcular_necessidade`
- `POST gerar_proposta`
- `POST validar_proposta`
- `POST comparar_cenarios`
- `POST publicar_proposta`
- `GET  listar_cenarios`
- `GET  obter_proposta`

### 9.3 Desempenho

- Cálculo síncrono para 1 unidade e até ~50 funcionários.
- Se passar de 2–3 s, usar tabela de jobs + cron/worker, com status “calculando”.
- Cachear `R[t]` e candidatos por cenário/versão.
- Guardar snapshots imutáveis das propostas para auditoria.

### 9.4 Segurança e LGPD

- Permissões: gestor cria cenário; RH/admin publica; funcionário vê só a própria escala.
- Preferências e restrições médicas são dados sensíveis: acesso restrito; o otimizador usa apenas restrições anonimizadas.
- CSRF, prepared statements e log de auditoria seguindo o padrão atual.
- Não publicar automaticamente: sempre exigir aprovação humana.

---

## 10. UX: como o gestor usa

### 10.1 Wizard em 5 passos

1. **Meu negócio:** unidade, dias/horários, feriados.
2. **Movimento:** picos e/ou curva por horário; mínimo por função.
3. **Regras:** CCT, padrões permitidos, 12x36, 5x2, 4x3.
4. **Pessoas:** quem existe hoje, skills, férias, preferências.
5. **Resultado:** headcount, cobertura, custo, conformidade, cenários.

### 10.2 Tela de resultado

- Cartão “Quantas pessoas”: FTE, headcount sugerido, faixa (mínimo–recomendado).
- Heatmap dias × horas: demanda (cor) e cobertura (números).
- Lista de turnos propostos por função.
- Custo semanal/mensal com breakdown.
- Checklist legal: erros, alertas, informações.
- Botão “Explicar” em cada item.
- Botão “Comparar” com outro cenário.
- Botão “Publicar” (com validação e ciência).

### 10.3 What-if

Sliders e simulações:

- abrir/fechar 1h mais cedo/tarde;
- +10%/+20% no pico;
- trocar 5x2 por 12x36;
- contratar +1 ou usar hora extra;
- mudar absenteísmo;
- mudar jornada de 42h para 40h.

Cada mudança mostra impacto em headcount, cobertura, custo e conformidade. É aqui que o “relativo e interligado” aparece na prática.

---

## 11. Roadmap recomendado

### Fase 0 — Diagnóstico 5x2 (urgente)

**Objetivo:** antes de 16/12/2026, saber quem será afetado.

Entregas:

- varrer `parametro`/`escala` ativos;
- calcular jornada semanal, dias de trabalho/folga, intervalo e 12x36;
- listar 6x1, 44h, jornada diária >8h, menos de 2 folgas;
- simular gap de horas e headcount para 42h e 40h;
- relatório por empresa/unidade/função com sugestão de adequação.

Essa fase não precisa do otimizador. Usa o que já existe e entrega valor imediato.

### Fase 1 — Calculadora de necessidade

- entrada de horários, picos e funções;
- catálogo 5x2/12x36;
- cálculo de W, FTE, headcount e custo;
- heatmap de necessidade;
- comparação 42h × 40h × 12x36.

### Fase 2 — Gerador de proposta

- candidatos, guloso + busca local;
- validação legal;
- cenários lado a lado;
- explicação e what-if.

### Fase 3 — Alocação e publicação

- skills, férias, preferências;
- alocação nominal;
- exportação para `parametro`/`escala`;
- notificações e histórico.

### Fase 4 — Previsão e otimização avançada

- histórico de vendas/transações/footfall;
- sazonalidade e feriados;
- filas (Erlang C) para atendimento;
- OR-Tools/CP-SAT se necessário;
- benchmark entre unidades.

**MVP recomendado:** Fase 0 + Fase 1. Já responde “quantas pessoas” e “qual escala” com custo e conformidade, sem o risco de um otimizador complexo antes da hora.

---

## 12. Riscos e decisões

### 12.1 Riscos

| Risco | Impacto | Mitigação |
|---|---|---|
| Regra legal mudar (portaria/STF/CCT) | Alto | Catálogo versionado + revisão jurídica |
| 12x36 após 2027 | Alto | Simular folga adicional/plantão menor; sinalizar risco |
| Dados de demanda ruins | Alto | Começar manual, calibrar com histórico e vendas |
| Sugestão “no papel” não funcionar na prática | Médio | Piloto em 1 unidade; alocação com gestor |
| Custo de contratar vs hora extra | Médio | Comparar custo total e risco, não só folha |
| Funcionários contestarem folgas | Médio | Critérios de justiça, preferências e transparência |
| Complexidade do otimizador | Médio | MVP guloso; exato só se necessário |
| Multi-unidade com curvas diferentes | Médio | Cenário por unidade; benchmark depois |
| LGPD (restrições médicas) | Médio | Acesso restrito e dados anonimizados no motor |

### 12.2 Decisões que precisam ser tomadas

1. **Sugerir ou publicar automaticamente?** Recomendo sugerir e exigir aprovação.
2. **Demanda manual ou histórica?** Começar manual + picos; histórico depois.
3. **PHP nativo ou serviço de otimização?** PHP nativo no MVP; OR-Tools depois.
4. **Reusar `parametro` ou criar tabelas novas?** Tabelas novas para proposta; exportar para `parametro` só na publicação.
5. **Escopo do MVP:** uma unidade e uma função? Recomendo uma unidade piloto com 2–3 funções.
6. **Quem valida a lei?** Jurídico/contador da empresa; o sistema é apoio à decisão.
7. **12x36 entra no MVP?** Sim, como padrão e com alerta de 2027; mas o foco inicial pode ser 5x2.

---

## 13. Perguntas em aberto

1. O público é uma empresa só (ex.: Armazém Paraíba) ou multiempresa/SaaS?
2. Qual o segmento principal: varejo, farmácia, restaurante, indústria, saúde, segurança?
3. Existe CCT com regras específicas de domingo, 12x36, intervalo e feriado?
4. Há dados históricos de movimento (vendas/transações/footfall) por horário?
5. O sistema deve apenas sugerir ou também publicar no ponto/folha?
6. Qual o prazo: precisa de algo antes de 16/12/2026?
7. Quem será o piloto e quem valida juridicamente?
8. Hoje os funcionários têm `parametro` individual ou herdam o da empresa?

---

## 14. Referências principais

- **EC 141/2026** — Altera o art. 7º da Constituição (jornada e 2 dias de repouso): https://www.planalto.gov.br/ccivil_03/constituicao/emendas/emc/emc141.htm
- **Decreto 13.173/2026** — Regulamenta duração normal do trabalho e repouso semanal: https://www.planalto.gov.br/ccivil_03/_ato2023-2026/2026/decreto/d13173.htm
- **CLT** — arts. 59, 59-A, 66, 71, 73; turnos ininterruptos (art. 7º, XIV, CF): https://www.planalto.gov.br/ccivil_03/decreto-lei/del5452compilado.htm
- **Lei 605/1949** — Repouso semanal remunerado.
- **Lei 10.101/2000** — Trabalho em domingos no comércio varejista (verificar CCT).
- **MTE** — Regulamentação da escala 5x2 (notícias de 19/11/2026): https://www.gov.br/trabalho-e-emprego/pt-br/noticias-e-conteudo/2026/novembro/governo-do-brasil-regulamenta-jornada-de-trabalho-na-escala-5x2
- **Agência Brasil** — Promulgação da EC 141/2026: https://agenciabrasil.ebc.com.br/politica/noticia/2026-10/congresso-promulga-emenda-do-fim-da-6x1-escala-5x2-comeca-em-60-dias

> As datas e regras acima refletem o cenário de 24/11/2026. A portaria do MTE e a definição sobre 12x36 após 16/12/2027 ainda podem mudar. O motor deve ser atualizável por vigência, e toda publicação deve passar por validação humana.
