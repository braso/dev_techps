# Plano de Implementação — Módulo Gamificação & Bonificação (TechPS)

> **Repositório-alvo:** `C:\Users\Ornilio Neto\Documents\Techps\dev_techps`
> **Módulo novo:** `armazem_paraiba/gamificacao/`
> **Documento de negócio de origem:** `Documentacao/Premiação_2026.docx`
> **Data:** 07/12/2026
> **Versão do plano:** 1.0
> **Board:** Task64 — projeto **TechPS — Módulo Gamificação & Bonificação** (id 13)
> <https://tasks.64solucoes.bid/projects/13/views/60>
> **Status:** implementação em andamento — F0 concluída e F1 iniciada
> (programas, versões, templates, pilares/pesos e trilha de auditoria)
> **Guia operacional:** [README.md](README.md) — como funciona, fluxo de configuração, exemplo de cálculo e como testar.
>
> **Atualização 14/12/2026:** a pontuação por pilar e o ranking foram implementados na própria página de resultados (`apuracao.php`), com coluna de posição, coluna de pontos, filtros, ordenação, CSV e impressão. **Não há tela `ranking.php`.** Ver também `plano_pontuacao_ranking_gamificacao.md` e `README.md`.

### Progresso da implementação

| Fase | Status | Entrega |
|---|---|---|
| C0 | Concluída | Decisões D1/D2 confirmadas e arquitetura documentada |
| F0 | Concluída | Schema com 23 tabelas de negócio + controle de schema, bootstrap, menu, flag, helpers e auditoria |
| F1 | Concluída (exceto edição de métricas) | Programas, versões, templates, clonagem automática da versão anterior de 3 blocos, pilares/pesos, faixas configuráveis (até 5, grupos add/delete), Pilar 2 por documentos do módulo de assinatura, Pilar 3 por faltas injustificadas + advertências formais, meta derivada, publicação direta com validação e hash; quatro olhos opcional via `GAMIFICACAO_QUATRO_OLHOS`; edição de métricas pendente |
| F2 | Em andamento | Conectores de fontes, motor determinístico, snapshot com hash e telas de apuração/resultado; a NC depende do relatório da competência |
| F3 | Em andamento | Resultado por competência, drill-down, pontuação por pilar e ranking na página de resultados concluídos; dashboard, contestação e fechamento pendentes |
| F4 | Em andamento | Meu Extrato e Extratos da equipe concluídos; notificações e regulamento com aceite pendentes |
| F5–F7 | Não iniciadas | Pagamento, governança e piloto |

---

## 0. Como usar este plano

1. Leia o documento inteiro antes de alterar código.
2. Implemente uma fase por vez, na ordem da seção 10.
3. Não altere módulos fora de `armazem_paraiba/gamificacao/`, exceto os pontos de integração listados na seção 8.
4. Ao final de cada fase, execute os testes da seção 11 e valide os critérios de aceite do card.
5. Se faltar uma decisão de negócio, pare e pergunte; não invente regra de dinheiro.
6. **Nenhuma regra financeira pode ficar hardcoded.** Valor, peso, faixa, meta, vigência e exceção são dados de configuração versionados.

### 0.1 Rastreabilidade no board

O plano é executado no projeto **TechPS — Módulo Gamificação & Bonificação** (id 13) no Task64:

| Grupo | Cards | Entrega |
|---|---|---|
| C0 | GAM-202612-001 e 002 | Decisões de negócio/jurídicas e arquitetura de dados |
| F0 | GAM-202612-003 a 005 | Fundação, schema, menu, permissões e auditoria |
| F1 | GAM-202612-006 a 012 | Painel de configuração do programa (programas, versões, pilares, réguas, metas, elegibilidade, exceções) |
| F2 | GAM-202612-013 a 017 | Integração com relatórios existentes, motor de cálculo, snapshot e simulador |
| F3 | GAM-202612-018 a 022 | Painel de gestão, apuração, ranking, contestações e fechamento |
| F4 | GAM-202612-023 a 025 | Portal do colaborador, notificações e regulamento com aceite |
| F5 | GAM-202612-026 e 027 | Folha, rubrica, lote de pagamento e comprovantes |
| F6 | GAM-202612-028 a 030 | Relatórios, segurança/LGPD e testes |
| F7 | GAM-202612-031 | Piloto, treinamento e go-live |

Cada card é uma funcionalidade/entrega e percorre as 8 listas do board:
Entrada/Triagem → Refinamento/Ready → Em Desenvolvimento → Review/CI →
QA/UAT → Pronto para Produção → Entregue/Monitoramento → Concluído.
Não se cria um card por etapa; a etapa é a lista.

### 0.2 Decisões de negócio

O card **GAM-202612-001** fecha as decisões abaixo. Sem elas, F1 pode ser construída
com regra errada e F2 pode calcular dinheiro errado.

**Confirmado em 07/12/2026 (revisado em 08/12/2026):** D1 = 3 blocos
independentes; D2 = "Espera vs Descanso" como indicador dentro do Bloco 1, sem
pagamento separado. O Pilar 2 passou a medir **documentos não assinados**, e o
Status E virou pré-requisito do lote, não do prêmio.

| # | Decisão | Definição |
|---|---|---|
| D1 | Modelo canônico: 4 pilares (40/30/20/10) ou 3 blocos (R$ 100/60/40)? | **Confirmado: 3 blocos independentes** — Pilar 2 por documentos não assinados; sem trava total de assinatura |
| D2 | "Espera vs Descanso" é pilar pago ou indicador de diagnóstico? | **Confirmado: indicador dentro do Bloco 1**, sem pagamento separado, para não punir duas vezes o mesmo ajuste |
| D3 | Ajustes contam somente motivos `moti_tx_advertencia='sim'`? | **Sim**, com exceção técnica comprovada e aprovada |
| D4 | Pilar 2: aceite em 48h ou documentos não assinados? | **Confirmado: documentos não assinados** (0 = 100%; 1–10 = 70%; 11–20 = 50%; 21+ = 0%). Endosso é pré-requisito do lote |
| D5 | Regulamento entra como modelo de termo assinável? | **Sim**, `modelo_termo` + `termo_gerado`, versionado por vigência |
| D6 | Advertência formal tem registro próprio? | **Sim**, novo registro `gam_penalidade` (o sistema hoje só tem "advertência candidata" via abono) |
| D7 | Pagamento é por exportação para folha ou cálculo de líquido? | **Exportação de lote** com rubrica configurável; o TechPS não é folha de pagamento |
| D8 | Ranking é público ou opt-in? | **Opt-in por empresa**, com nomes mascarados por padrão na visão coletiva (LGPD) |
| D9 | Escopo: empresa, operação, setor ou colaborador? | **Empresa + cargo** no MVP; operação/setor na evolução |
| D10 | Quem aprova a publicação e o pagamento? | **Duas pessoas distintas** (quatro olhos), com perfis separados. Na implementação inicial, a exigência fica atrás da flag `GAMIFICACAO_QUATRO_OLHOS` (padrão `0`) para permitir homologação com um único usuário |

---

## 1. Sumário executivo

O documento de premiação propõe um programa mensal de até **R$ 200,00** por
colaborador (motorista e ajudante), com o objetivo de reduzir ajustes manuais no
espelho de ponto, melhorar a qualidade das marcações e garantir conformidade com
a Lei 13.103/2015.

Hoje o TechPS já produz quase todos os dados necessários, mas de forma dispersa:

- o **Painel de Ajustes** conta INS/EXC por funcionário, porém não filtra por motivo nem guarda o detalhe por ajuste;
- o **Painel de Não Conformidade Jurídica** calcula refeição, interstício, MDC, espera e descanso, mas não expõe uma API de apuração;
- o **Relatório de Endossos** informa o status E/EP/N, mas não registra o aceite do colaborador com data e hora;
- o módulo de **Assinatura Eletrônica/Termos** já tem o ciclo `gerado → notificado → visualizado → assinado`, mas não é consultado por nenhuma regra de bonificação;
- não existe cadastro de programa, pilar, peso, régua, meta, exceção, apuração, contestação ou pagamento.

A proposta é criar um módulo **configurável, auditável e versionado**, que:

1. lê os dados existentes sem alterar ponto, espelho ou endosso;
2. aplica regras versionadas com vigência e aprovação;
3. gera um **snapshot imutável** por competência;
4. permite contestação e exceção com evidência;
5. fecha a competência em quatro olhos;
6. exporta o lote de pagamento para a folha;
7. entrega transparência ao colaborador (extrato e “quanto falta para a próxima faixa”).

**Esforço estimado:** 55–86 dias úteis (média 71) para o módulo completo.
**MVP recomendado:** 40–55 dias úteis, com piloto em uma empresa.

---

## 2. Contexto e diagnóstico

### 2.1 O que o documento de premiação propõe

O documento tem quatro blocos de conteúdo, escritos em momentos diferentes, e
precisa ser lido como uma evolução:

1. **Diagnóstico (nov/2026):** 5.835 ajustes no mês (3.916 INS + 1.919 EXC); os
   maiores gargalos são Início/Fim de Espera (1.186/1.190) e Início/Fim de
   Descanso (765/766); há motoristas com 300–511 ajustes e outros com 63–71.
2. **Primeira estrutura:** 4 pilares — Autonomia (40%), Conformidade Legal (30%),
   Espera vs Descanso (20%) e Disciplina/Endosso (10%).
3. **Modelo financeiro final:** 3 blocos independentes — Autonomia (R$ 100),
   Documentos (R$ 60) e Disciplina/Conformidade (R$ 40). Documento não assinado
   afeta só o Pilar 2; o Status E é pré-requisito do lote, não trava total.
4. **Fluxo oficial de 8 etapas:** habilitação documental → coleta → NC pré →
   auditoria/ciclo de 6 dias → NC pós → fechamento/endosso → extração de ajustes
   pós-endosso → checagem final de assinaturas e liquidação.

**Ponto de atenção:** os percentuais dos 4 pilares (40/30/20/10) e os valores dos
3 blocos (100/60/40) **não são a mesma régua**. 40% de R$ 200 seriam R$ 80, e não
R$ 100. O módulo deve suportar os dois modelos, mas o **modelo canônico inicial**
recomendado é o dos 3 blocos, por ser o que está minutarado para assinatura.

### 2.2 O que já existe no TechPS

| Ativo | Onde está | O que entrega hoje | Como o módulo usa |
|---|---|---|---|
| Painel de Ajustes | `armazem_paraiba/paineis/ajustes.php` + `funcoes_paineis.php` (`criar_relatorio_ajustes`) | Contagem INS/EXC por macro, por funcionário, com JSON em `paineis/arquivos/ajustes/AAAA-MM/empresa/` | Base do Bloco 1, após filtro por motivo e exceção |
| Cadastro de Motivo | `armazem_paraiba/cadastro_motivo.php` | Campo `moti_tx_advertencia` = sim/não | Define o que conta como ajuste punível |
| NC Jurídica | `armazem_paraiba/paineis/nc_juridica.php` + `relatorio_nao_conformidade_juridica()` | Contadores de refeição, interstício, MDC, espera, descanso, falta, performance | Base do Bloco 3 |
| Relatório de Endossos | `armazem_paraiba/paineis/endosso.php` | Status E / EP / N por funcionário | Pré-requisito do lote de pagamento (não é métrica do colaborador) |
| Cadastro de Endosso | `armazem_paraiba/cadastro_endosso.php` | Grava `endosso`, `endo_tx_dataCadastro`, `endo_tx_pontos` | Fonte do status E e do período |
| Termos e Assinaturas | `armazem_paraiba/documentos/termos/` (`termo_gerado`, `termo_visualizacao`, `modelo_termo`) | Ciclo de status e evidências de assinatura | Base do Pilar 2 (documentos não assinados) |
| Assinatura Eletrônica | `armazem_paraiba/assinatura/` (`assinatura_eletronica`) | Hash, IP, data e caminho do documento assinado | Prova complementar para auditoria |
| Abonos e advertências candidatas | `armazem_paraiba/cadastro_abono.php`, `torre_comando.php`, `notificacoes.php` | Abono com motivo marcado como passível de advertência | Alerta operacional; não substitui o registro formal em `gam_penalidade` |
| Menu e permissões | `menu_estrutura.php`, `check_permission.php`, `menu_item`, `perfil_menu_item` | Controle por perfil e por path | Item de menu e permissões do módulo |
| Log do sistema | `log_sistema` + `registrar_log()` | Log multi-módulo | Log operacional; a trilha financeira fica em `gam_evento` |
| Notificações | `armazem_paraiba/whatsapp/`, sino de `notificacoes.php` | Envio de mensagens e avisos | Canal dos lembretes semanais e de prazo |
| Padrão de módulo novo | `armazem_paraiba/escala_inteligente/` (`schema.php`, `esci_ensure_schema`, `esci_seed_menu`) | Estrutura de schema idempotente, menu e layout | Referência de implementação |
| Padrão de plano/cards | `armazem_paraiba/checklist/PLANO_IMPLEMENTACAO_CHECKLIST.md` | Plano + board com 8 listas | Referência de documentação e rastreabilidade |

### 2.3 Lacunas identificadas

| # | Lacuna | Impacto | Card que resolve |
|---|---|---|---|
| L1 | `criar_relatorio_ajustes()` não grava o motivo nem `moti_tx_advertencia` por ajuste | Não é possível filtrar só ajustes puníveis sem reconsultar o banco | GAM-202612-013 |
| L2 | O JSON de ajustes agrega por macro e não guarda o `pont_nb_id` | Perde rastreabilidade e dificulta contestação | GAM-202612-013 |
| L3 | Não há contagem consolidada de documentos não assinados/vencidos por colaborador | Pilar 2 não consegue medir 0/1–10/11–20/21+ sem consolidar termos, comunicados e notificações | GAM-202612-013 e 014 |
| L4 | A NC de espera/descanso não entra nos baldes de gravidade do relatório endossado | Recorte de espera/descanso é apenas diagnóstico; erros já entram no Pilar 1 via ajustes | GAM-202612-013 e 014 |
| L5 | Não há registro formal de advertência/suspensão | **Resolvido em F1** com `gam_penalidade` e a tela `penalidades.php`; falta o conector F2 | GAM-202612-013 |
| L6 | Não há versionamento de regra nem snapshot imutável | Impossível auditar “por que pagou” meses depois | GAM-202612-007 e 016 |
| L7 | Não há simulação antes de publicar | Risco de publicar régua com custo acima do orçamento | GAM-202612-017 |
| L8 | Não há contestação com SLA | Risco trabalhista e de insatisfação | GAM-202612-021 |
| L9 | Não há lote de pagamento nem rubrica | Fechamento manual em planilha | GAM-202612-026 |
| L10 | Extrato do colaborador não existe | Falta de transparência e aumento de contestação | GAM-202612-023 |

---

## 3. Objetivos, escopo e não escopo

### 3.1 Objetivos

1. **Reduzir ajustes manuais** com incentivo claro, justo e previsível.
2. **Melhorar a conformidade legal** de intervalos e descansos.
3. **Aumentar a adesão documental** (termos, comunicados, ciências e endosso).
4. **Dar segurança jurídica** ao prêmio (regulamento versionado, cálculo auditável, natureza jurídica correta).
5. **Eliminar planilha manual** no fechamento, com lote de pagamento rastreável.
6. **Dar transparência ao colaborador**, reduzindo atrito com a gestão.
7. **Permitir calibragem por cargo e por mês de programa**, sem alterar código.

### 3.2 Entra no MVP

- Cadastro de programa, versão, pilares, pesos, faixas, metas e vigência.
- Painel de configuração com validação e simulação.
- Importação/leitura de ajustes, NC jurídica, endossos e assinaturas.
- Motor de cálculo determinístico com exceções.
- Snapshot imutável por competência.
- Painel de apuração com drill-down e evidências.
- Ranking semanal e extrato do colaborador.
- Contestação com prazo e trilha.
- Fechamento em quatro olhos.
- Exportação de lote de pagamento e comprovante em PDF.
- Permissões, auditoria e feature flag por tenant.

### 3.3 Fora do escopo (nesta versão)

- Substituir a folha de pagamento ou calcular encargos/INSS/IRRF.
- Pagamento instantâneo (PIX) ou integração bancária.
- App mobile nativo (as telas serão responsivas).
- Gamificação de vendas, CRM ou metas comerciais.
- Leaderboard público obrigatório.
- Recompensas não financeiras (medalhas, badges) no MVP — o motor já nasce
  pronto para receber esse tipo de pilar, mas não será o foco.
- Migração histórica anterior a 2026 (a competência piloto é 2026-12 ou 2027-01).

---

## 4. Princípios de design (benchmark e melhores práticas)

O módulo combina três disciplinas que o mercado trata separadamente. A tabela
abaixo consolida as práticas e como cada uma aparece no produto.

### 4.1 Incentive Compensation Management (ICM)

Sistemas de gestão de incentivos (ICM) maduros seguem um ciclo parecido com o de
folha: **planejar → configurar → calcular → revisar → aprovar → pagar → auditar**.
As práticas que vamos adotar:

- **Plano versionado com vigência:** a regra que valeu em janeiro não muda quando
  alguém edita a regra em março. Versão publicada é imutável; correção gera nova versão.
- **Elegibilidade separada do cálculo:** primeiro decide quem participa; depois calcula.
- **Fonte única e linhagem:** cada valor exibido aponta para o registro de origem.
- **Simulação antes da publicação:** impacto financeiro e distribuição por faixa.
- **Teto e piso:** nenhum pagamento acima do teto do programa.
- **Conciliação e contestação:** divergência tem prazo, evidência e decisão registrada.
- **Aprovação em quatro olhos:** quem configura não paga; quem paga não configura.
- **Trilha imutável:** evento append-only, com antes/depois, ator, IP e hash.
- **Declaração de resultado (“statement”):** o colaborador vê a conta aberta, não só o valor.

### 4.2 Balanced Scorecard e OKR

- **Poucos indicadores:** 3 a 5 pilares. Mais que isso dilui o foco e aumenta a contestação.
- **Peso explícito:** a soma dos pesos é 100% e o sistema bloqueia publicação se não fechar.
- **Meta desafiadora, mas alcançável:** a régua de transição (mês 1/2/3) existe para isso.
- **Cadência semanal:** o resultado parcial é acompanhado semanalmente, não só no fechamento.
- **Linha de visão:** o colaborador consegue calcular o próprio prêmio com os dados que vê.
- **Leading e lagging:** ajustes e NC são lagging; adesão semanal e pendências de assinatura são leading.

### 4.3 Gamificação com propósito

- **Feedback imediato:** “faltam 3 ajustes para a faixa Ouro” vale mais que um relatório mensal.
- **Progresso visível:** barra de progresso, faixa atual e próxima faixa.
- **Streaks e consistency:** meses consecutivos no alvo podem gerar destaque (sem dinheiro extra no MVP).
- **Ranking opt-in:** competição pode motivar ou constranger; a empresa escolhe.
- **Sem “pay-to-win” e sem meta móvel:** a regra publicada não muda no meio do mês.
- **Autonomia, competência e vínculo** (Self-Determination Theory): explicar o porquê,
  dar controle sobre o próprio registro e reconhecer o esforço.
- **Evitar overjustification:** o prêmio é por conformidade extraordinária, não por
  fazer o básico; o texto do regulamento precisa deixar isso claro.
- **Anti-gaming:** detectar padrões anômalos (ex.: muitos ajustes no último dia,
  endosso em massa no fim do prazo) e revisar antes de pagar.

### 4.4 Governança financeira

- **Segregação de funções:** Configurador ≠ Aprovador ≠ Pagador.
- **Maker-checker:** toda publicação e todo fechamento têm solicitante e aprovador.
- **Imutabilidade:** snapshot com hash; reabertura cria revisão, não sobrescreve.
- **Reconciliação:** total do lote = soma dos itens aprovados; divergência bloqueia.
- **Clawback:** pagamento indevido pode ser estornado com evento e justificativa.
- **Retenção:** guardar regra, snapshot, evidências e comprovantes pelo prazo trabalhista definido pelo jurídico.

### 4.5 Jurídico e LGPD

- **Natureza jurídica:** prêmio por desempenho, nos termos do art. 457, §§ 2º e 4º
  da CLT, sem integrar o salário. O regulamento deve ser validado pelo jurídico e
  pela CCT da categoria.
- **Metas verificáveis e não discriminatórias:** mesmas regras para cargos iguais,
  com calibragem objetiva por função.
- **Transparência:** regulamento assinado, extrato acessível, critério explicado.
- **LGPD:** ranking com opt-in, minimização de dados, base legal documentada,
  retenção definida e acesso restrito por perfil.
- **Trilha de auditoria:** quem viu, quem alterou, quando e com qual evidência.
- **Não substituir salário:** o valor é adicional e condicionado; não pode ser
  usado para reduzir a remuneração variável já existente sem acordo.

### 4.6 Resumo: prática → aplicação no módulo

| Prática | Aplicação |
|---|---|
| Plano versionado | `gam_programa_versao` com status e hash |
| Elegibilidade separada | `gam_regra_elegibilidade` + `gam_participante` |
| Fonte única | `gam_apuracao_item_pilar` com JSON de origem |
| Simulação | `gam_simulacao` + tela de impacto |
| Teto/piso | `gpi_nb_tetoCentavos` e `gpr_nb_valorMaxCentavos` |
| Contestação | `gam_contestacao` com SLA e decisão |
| Quatro olhos | `gam_evento` + perfis `aprovador`/`pagador` |
| Imutabilidade | snapshot + hash SHA-256 |
| Statement | `meu_extrato.php` + PDF |
| Anti-gaming | alertas de anomalia e revisão manual |
| LGPD | ranking opt-in e mascaramento |

---

## 5. Regras do programa (modelo configurável)

### 5.1 Hierarquia de configuração

```text
Programa (empresa, vigência, teto)
└── Versão publicada (imutável)
    ├── Pilares (peso, teto, obrigatório)
    │   └── Métricas (fonte, campo, filtro, direção)
    │       └── Réguas/faixas (Ouro/Prata/Bronze, % de conquista)
    ├── Metas (cargo, escopo, etapa 1/2/3+)
    ├── Regras de elegibilidade (travas)
    └── Regras de exceção (isenções)
```

O motor percorre essa árvore. Um pilar pode ter mais de uma métrica (ex.: Bloco 3
= faltas injustificadas + advertências formais), com peso interno ou regra de “todas devem passar”.

### 5.2 Modelo canônico recomendado (3 blocos independentes)

| Bloco | Valor | Métrica principal | Régua padrão |
|---|---|---|---|
| **1. Autonomia nos registros** | R$ 100,00 | Ajustes INS/EXC com motivo `moti_tx_advertencia='sim'`, após exceções | Ouro 100% / Prata 50% / Bronze 0% |
| **2. Colaboração e documentos** | R$ 60,00 | Documentos enviados pelo módulo de assinatura e não assinados | 0 não assinados = 100%; 1–10 = 70%; 11–20 = 50%; 21+ = 0% |
| **3. Disciplina** | R$ 40,00 | Zero faltas injustificadas e zero advertências formais | Binária: 0 = 100%; 1+ = 0% (editável) |

**Total máximo:** R$ 200,00 por colaborador/mês.

Este é o modelo **confirmado para a versão 1**. Os pilares são **independentes**:
falha em um perde só o valor daquele pilar. **Não há trava total de assinatura** no
modelo padrão; o Status E (endosso) é pré-requisito do lote de pagamento, não do
prêmio. O Bloco 3 é binário no padrão (paga R$ 40 ou R$ 0) e cobre apenas faltas
injustificadas e advertências formais. “Espera vs Descanso” e os intervalos legais
ficam como diagnóstico no extrato; se houver erro, ele já é tratado no Bloco 1
como ajuste. As faixas do Bloco 3 são editáveis como nos demais pilares.

### 5.3 Réguas padrão do Bloco 1

**Motoristas (escada de transição):**

| Etapa | Ouro (100% = R$ 100) | Prata (50% = R$ 50) | Bronze (0%) |
|---|---|---|---|
| Mês 1 — adaptação | ≤ 80 ajustes | 81 a 130 | > 130 |
| Mês 2 — evolução | ≤ 40 ajustes | 41 a 70 | > 70 |
| Mês 3 em diante — padrão | ≤ 15 ajustes | 16 a 30 | > 30 |

**Ajudantes (meta fixa):**

| Faixa | Ajustes no mês | Valor |
|---|---|---|
| Ouro | ≤ 6 | R$ 100,00 |
| Prata | 7 a 12 | R$ 50,00 |
| Bronze | > 12 | R$ 0,00 |

**Regras de justiça:**

- Só entram ajustes com motivo marcado como passível de advertência.
- Ajuste por falha técnica/sistema/área de sombra, com evidência e aprovação, é excluído.
- Ajuste feito pelo próprio colaborador no app não conta como intervenção da gestão.
- A régua é absoluta (quantidade de ajustes), não percentual, no MVP. O motor aceita
  régua percentual para evolução futura.

**Recorte de Espera vs Descanso (confirmado):**

O Bloco 1 usa o total de ajustes puníveis. Espera e descanso não têm valor próprio;
eles são um **recorte informativo** desse total:

```text
ajustes_total              = todos os ajustes puníveis do mês
ajustes_espera_descanso    = subconjunto de Início/Fim de Espera e Início/Fim de Descanso
ajustes_outros             = ajustes_total - ajustes_espera_descanso
```

- O valor do Bloco 1 é calculado sobre `ajustes_total`.
- O extrato, o dashboard e o ranking mostram o recorte “dos seus X ajustes, Y foram
  de espera/descanso”.
- Não existe segunda cobrança pelos mesmos ajustes.
- Se a empresa quiser peso financeiro próprio no futuro, publica-se uma versão 2
  com as métricas particionadas: o Bloco 1 passa a contar `ajustes_outros` e o
  novo pilar conta `ajustes_espera_descanso`.

**Faixas editáveis (implementado):** o gestor informa apenas o **“Até”** e o
**“%”** de cada faixa; o sistema calcula o “De” como `Até anterior + 1` e deixa a
última faixa aberta. São números inteiros, de 1 a 5 faixas. O botão
**Aplicar exemplo de 5 faixas** preenche 0–10 / 11–50 / 51–100 / 101–200 / 201+
com 100% / 60% / 30% / 10% / 0%. O recorte de espera/descanso saiu da tela e do
template; ele aparece apenas como diagnóstico no extrato.

**Grupos (cargo + etapa):** o template cria Motorista 1, 2, 3+ e Ajudante 1+.
O gestor pode adicionar um grupo (ex.: Ajudante 2) ou excluir um grupo existente.
O sistema bloqueia grupos com etapas sobrepostas no mesmo cargo. “1+” vale para
todos os meses; “3+” vale do mês 3 em diante.

### 5.4 Escada de transição

A escada é por **participante**, não por empresa. O mês 1 é o primeiro mês em que o
colaborador participa do programa (data de adesão). Quem entra depois começa no mês 1.
Quem muda de cargo reinicia a etapa do novo cargo, salvo decisão em contrário.

- `gam_participante.data_adesao` define a etapa.
- `gam_meta` tem `etapa_inicio` e `etapa_fim` (1, 2, 3+).
- A etapa pode ser sobrescrita manualmente com justificativa (ex.: afastamento).
- A etapa é congelada no snapshot da competência.

> **Removido do produto em 11/12/2026:** o campo **Bloqueio total** e a trava de
> elegibilidade foram retirados da configuração. O módulo usa os 3 pilares
> independentes; documentos ficam no Pilar 2 e o endosso é pré-requisito do lote.
> As referências a elegibilidade abaixo ficam como registro histórico do plano.

### 5.5 Elegibilidade (opcional)

No modelo padrão a elegibilidade fica **vazia**: não há trava total de assinatura.
A checagem está no **Pilar 2**, que conta **todos os documentos enviados pelo módulo
de assinatura** e que não foram assinados ou estão fora do prazo. Não há lista
configurável: o que foi enviado pelo módulo entra na conta, independente do tipo
(termo, regulamento, comunicado, notificação etc.).

Documento não assinado ou fora do prazo afeta **apenas o Pilar 2** (R$ 60).
Não é necessário separar o ciclo de 6 dias: o Pilar 2 conta qualquer documento
enviado pelo módulo de assinatura que não foi assinado.
O **Status E (endosso)** é pré-requisito do **lote de pagamento**: o valor é
conquistado, mas o lote fica “aguardando endosso” até a gestão fechar o espelho.

A elegibilidade total continua disponível para **outras** condições (ex.:
colaborador ativo). Se for usada, qualquer regra ativa de `bloqueio_total` zera o
pagamento; `bloqueio_pilar` zera só o pilar. Não use elegibilidade para assinatura
ou endosso, para não punir o colaborador por ação da gestão.

### 5.6 Exceções técnicas

- Abertura pelo gestor ou pelo colaborador, com motivo e evidência obrigatória.
- Tipos: falha do app/teclado, área de sombra, erro de telemetria, erro de integração,
  decisão judicial/administrativa, erro comprovado da gestão.
- Aprovação por um segundo usuário (quatro olhos).
- A exceção remove o ajuste/NC da contagem, mas **não apaga o dado original**.
- Toda exceção tem valor de impacto e aparece no relatório de auditoria.
- Limite de exceções por competência (configurável) para evitar uso indiscriminado.

### 5.7 Conciliação dos dois modelos

| Visão | Como fica no módulo | Quando usar |
|---|---|---|
| 4 pilares (40/30/20/10) | Template alternativo com 4 pilares e valores R$ 80/60/40/20; exige particionar as métricas (Bloco 1 sem espera/descanso) | Somente em versão futura ou análise, se a empresa quiser separar “Espera vs Descanso” como pilar pago |
| 3 blocos (100/60/40) | Template padrão confirmado | Modelo oficial da versão 1 |
| Só autonomia | Programa com 1 pilar e trava de elegibilidade | Piloto inicial de baixo risco |

O motor não conhece “bloco” nem “pilar” por nome: conhece **pilar → métrica → régua**.
Os templates são apenas seeds de configuração. Na criação de uma nova versão,
o sistema clona a última versão de 3 blocos (pilares, métricas, réguas, metas e
elegibilidade); se não houver, aplica o template padrão de 3 blocos. O template
de 4 pilares fica apenas como referência futura e não aparece na UI.

---

## 6. Arquitetura

### 6.1 Visão em camadas

```text
┌────────────────────────────────────────────────────────────┐
│ Telas (PHP + layout Metronic/Tailwind do TechPS)           │
│ configuração | apuração | ranking | extrato | relatórios   │
├────────────────────────────────────────────────────────────┤
│ Serviços do módulo (lib/)                                  │
│ regras | motor | fontes | snapshot | exceções | pagamento  │
├────────────────────────────────────────────────────────────┤
│ Dados próprios (gam_*)                                     │
│ programa, versão, pilar, métrica, régua, meta, participante│
│ apuração, item, evento, exceção, contestação, pagamento    │
├────────────────────────────────────────────────────────────┤
│ Dados de origem (somente leitura)                          │
│ ponto, motivo, macroponto, endosso, abono, entidade, user  │
│ termo_gerado, termo_visualizacao, assinatura_eletronica    │
└────────────────────────────────────────────────────────────┘
```

**Princípio:** o módulo **não altera** ponto, espelho, endosso, abono ou assinatura.
Ele lê, normaliza, calcula e guarda o resultado com linhagem.

### 6.2 Fluxo de apuração (8 etapas do documento)

| Etapa | No módulo | Status da apuração |
|---|---|---|
| 1. Habilitação documental | Consulta termos, regulamento, notificações e ciências | `aberta` |
| 2. Coleta de registros | Lê ponto, ajustes, NC, endosso | `coletando` |
| 3. Leitura inicial de NC | Importa contadores pré-endosso | `coletando` |
| 4. Auditoria e ciclo de 6 dias | Registra exceções e aceites | `em_auditoria` |
| 5. Reprocessamento pós-ajuste | Recalcula NC pós-endosso | `calculando` |
| 6. Fechamento/endosso | Exige status E e congela a base | `calculada` |
| 7. Extração de ajustes pós-endosso | Conta INS/EXC filtrando motivo | `calculada` |
| 8. Checagem final e liquidação | Verifica assinaturas, aprova e paga | `aprovada` → `paga` |

### 6.3 Estrutura de arquivos proposta

```text
armazem_paraiba/gamificacao/
├── index.php                     # Dashboard do módulo
├── programas.php                 # Lista de programas
├── programa.php                  # Formulário do programa
├── versao.php                    # Versionamento e publicação
├── pilares.php                   # Pilares, pesos e tetos
├── metricas.php                  # Métricas por pilar
├── reguas.php                    # Faixas e percentuais
├── metas.php                     # Metas por cargo/escopo/etapa
├── elegibilidade.php             # Travas documentais
├── excecoes.php                  # Exceções técnicas
├── apuracao.php                  # Lista de apurações
├── apuracao_item.php             # Drill-down do colaborador
├── simulador.php                 # Simulação "e se"
├── ranking.php                   # Ranking e acompanhamento semanal
├── contestacoes.php              # Central de contestações
├── fechamento.php                # Aprovação em quatro olhos
├── pagamentos.php                # Lotes e conciliação
├── meu_extrato.php               # Portal do colaborador
├── relatorios.php                # Relatórios e exportações
├── schema.php                    # Migrações idempotentes + menu
├── bootstrap.php                 # Includes, feature flag e schema
├── lib/
│   ├── helpers.php               # Dinheiro, competência, CSRF, status
│   ├── auditoria.php             # Eventos e hash
│   ├── templates.php             # Templates 3 blocos e 4 pilares
│   ├── regras.php                # Faixas configuráveis (até 5)
│   ├── seguranca.php             # (F2) CSRF, sanitização, escopo de empresa
│   ├── fontes.php                # (F2) Consultas às tabelas de origem
│   ├── normalizador.php          # (F2) Converte fontes em métricas
│   ├── motor.php                 # (F2) Cálculo determinístico
│   ├── snapshot.php              # (F2) Hash, congelamento, revisão
│   ├── elegibilidade.php         # (F2) Trava documental
│   ├── pagamento.php             # (F5) Lote, rubrica, conciliação
│   ├── notificacoes.php          # (F4) Avisos e lembretes
│   └── pdf.php                   # (F5) Extrato e comprovante
├── assets/
│   ├── gamificacao.css
│   └── gamificacao.js
├── PLANO_IMPLEMENTACAO_GAMIFICACAO.md
└── README.md
```

### 6.4 Modelo de dados

Todas as tabelas usam `utf8mb4`, `InnoDB`, chaves `INT`/`BIGINT` e valores
monetários em **centavos** (`BIGINT`), nunca `FLOAT`.

#### Configuração

| Tabela | Campos principais | Observações |
|---|---|---|
| `gam_programa` | `gpr_nb_id`, `gpr_nb_empresa`, `gpr_tx_nome`, `gpr_tx_descricao`, `gpr_tx_status`, `gpr_nb_valorMaxCentavos`, `gpr_tx_bloqueioTotal`, `gpr_nb_userCadastro`, `gpr_dt_dataCadastro` | `empresa=0` = global do tenant |
| `gam_programa_versao` | `gav_nb_id`, `gav_nb_programa`, `gav_nb_versao`, `gav_tx_rotulo`, `gav_dt_vigenciaInicio`, `gav_dt_vigenciaFim`, `gav_tx_status`, `gav_tx_hashRegra`, `gav_nb_userAprovacao`, `gav_dt_aprovacao`, `gav_nb_userPublicacao`, `gav_dt_publicacao` | Versão publicada é imutável |
| `gam_pilar` | `gpi_nb_id`, `gpi_nb_versao`, `gpi_tx_codigo`, `gpi_tx_nome`, `gpi_tx_descricao`, `gpi_nb_pesoBp`, `gpi_nb_tetoCentavos`, `gpi_nb_pisoCentavos`, `gpi_tx_obrigatorio`, `gpi_nb_ordem`, `gpi_tx_status` | Peso em **basis points** (10000 = 100%) |
| `gam_metrica` | `gme_nb_id`, `gme_nb_pilar`, `gme_tx_codigo`, `gme_tx_nome`, `gme_tx_tipo`, `gme_tx_fonte`, `gme_tx_campoFonte`, `gme_tx_agregacao`, `gme_tx_sentido`, `gme_tx_filtroJson`, `gme_nb_pesoInternoBp`, `gme_tx_obrigatoria`, `gme_tx_status` | Ex.: `ajustes_puniveis`, `faltas_injustificadas`, `advertencias_formais`, `documentos_nao_assinados` |
| `gam_regua` | `gru_nb_id`, `gru_nb_metrica`, `gru_tx_nome`, `gru_tx_cor`, `gru_nb_ordem`, `gru_nb_limiteInferior`, `gru_nb_limiteSuperior`, `gru_nb_percentualBp`, `gru_nb_valorFixoCentavos`, `gru_tx_tipoLimite` | Faixas contíguas, sem sobreposição |
| `gam_meta` | `gmt_nb_id`, `gmt_nb_versao`, `gmt_nb_metrica`, `gmt_tx_cargo`, `gmt_tx_escopoTipo`, `gmt_nb_escopoId`, `gmt_nb_etapaInicio`, `gmt_nb_etapaFim`, `gmt_nb_valorMeta`, `gmt_tx_unidade`, `gmt_tx_status` | Escada por etapa |
| `gam_participante` | `gpa_nb_id`, `gpa_nb_programa`, `gpa_nb_entidade`, `gpa_tx_cargo`, `gpa_dt_adesao`, `gpa_dt_saida`, `gpa_nb_etapaManual`, `gpa_tx_status` | Define a etapa da escada |
| `gam_regra_elegibilidade` | `gel_nb_id`, `gel_nb_versao`, `gel_tx_codigo`, `gel_tx_nome`, `gel_tx_tipo`, `gel_tx_fonte`, `gel_tx_condicaoJson`, `gel_nb_ordem`, `gel_tx_status` | Trava total ou por pilar |
| `gam_excecao` | `gex_nb_id`, `gex_nb_empresa`, `gex_tx_competencia`, `gex_nb_entidade`, `gex_tx_tipo`, `gex_tx_motivo`, `gex_tx_evidencia`, `gex_tx_status`, `gex_nb_userSolicitacao`, `gex_nb_userAprovacao`, `gex_dt_solicitacao`, `gex_dt_aprovacao`, `gex_nb_impactoCentavos` | Não apaga o dado de origem |
| `gam_excecao_item` | `gei_nb_id`, `gei_nb_excecao`, `gei_tx_origem`, `gei_nb_origemId`, `gei_tx_detalhe` | Liga a exceção ao ponto/NC |
| `gam_documento_regra` | `gdr_nb_id`, `gdr_nb_versao`, `gdr_nb_modeloTermo`, `gdr_tx_obrigatorio`, `gdr_tx_prazo`, `gdr_tx_status` | Tabela opcional/legada; o Pilar 2 lê o módulo de assinatura e não usa esta configuração |
| `gam_penalidade` | `gpe_nb_id`, `gpe_nb_entidade`, `gpe_tx_competencia`, `gpe_tx_tipo`, `gpe_tx_descricao`, `gpe_tx_evidencia`, `gpe_nb_userCadastro`, `gpe_dt_dataCadastro`, `gpe_tx_status` | Advertência/suspensão formal |

#### Apuração e auditoria

| Tabela | Campos principais | Observações |
|---|---|---|
| `gam_apuracao` | `gap_nb_id`, `gap_nb_programa`, `gap_nb_versao`, `gap_tx_competencia`, `gap_nb_empresa`, `gap_nb_revisao`, `gap_tx_status`, `gap_tx_hashDados`, `gap_nb_totalColaboradores`, `gap_nb_totalElegiveis`, `gap_nb_totalBloqueados`, `gap_nb_valorTotalCentavos`, `gap_dt_inicio`, `gap_dt_calculo`, `gap_dt_fechamento`, `gap_nb_userAprovacao` | Uma linha por revisão |
| `gam_apuracao_item` | `gai_nb_id`, `gai_nb_apuracao`, `gai_nb_entidade`, `gai_tx_cargo`, `gai_nb_etapa`, `gai_tx_elegivel`, `gai_tx_status`, `gai_nb_valorBrutoCentavos`, `gai_nb_valorBloqueadoCentavos`, `gai_nb_valorLiquidoCentavos`, `gai_tx_detalheJson`, `gai_tx_evidenciasJson`, `gai_tx_hashDetalhe` | Snapshot do colaborador |
| `gam_apuracao_item_pilar` | `gip_nb_id`, `gip_nb_item`, `gip_nb_pilar`, `gip_nb_metrica`, `gip_nb_valorMedido`, `gip_tx_faixa`, `gip_nb_percentualBp`, `gip_nb_valorCentavos`, `gip_tx_origemJson` | Breakdown auditável |
| `gam_evento` | `gev_nb_id`, `gev_nb_apuracao`, `gev_nb_item`, `gev_tx_tipo`, `gev_tx_ator`, `gev_tx_antesJson`, `gev_tx_depoisJson`, `gev_tx_ip`, `gev_tx_userAgent`, `gev_tx_hash`, `gev_dt_data` | Append-only |
| `gam_contestacao` | `gco_nb_id`, `gco_nb_item`, `gco_nb_entidade`, `gco_tx_motivo`, `gco_tx_detalhe`, `gco_tx_anexo`, `gco_tx_status`, `gco_dt_prazo`, `gco_dt_resposta`, `gco_tx_resposta`, `gco_nb_userResposta`, `gco_nb_ajusteCentavos` | SLA e decisão |
| `gam_pagamento_lote` | `gpl_nb_id`, `gpl_nb_apuracao`, `gpl_tx_competencia`, `gpl_tx_status`, `gpl_nb_totalCentavos`, `gpl_nb_userGeracao`, `gpl_dt_geracao`, `gpl_tx_arquivo`, `gpl_tx_hash` | Um lote por competência/revisão |
| `gam_pagamento` | `gpg_nb_id`, `gpg_nb_lote`, `gpg_nb_apuracao`, `gpg_nb_entidade`, `gpg_nb_valorCentavos`, `gpg_tx_rubrica`, `gpg_tx_status`, `gpg_tx_referenciaFolha`, `gpg_dt_pagamento`, `gpg_tx_comprovante`, `gpg_tx_hash` | Conciliação |
| `gam_notificacao` | `gno_nb_id`, `gno_nb_entidade`, `gno_tx_competencia`, `gno_tx_tipo`, `gno_tx_canal`, `gno_tx_status`, `gno_dt_agendada`, `gno_dt_enviada`, `gno_tx_payloadJson`, `gno_tx_erro` | Log de envio |
| `gam_simulacao` | `gsi_nb_id`, `gsi_nb_programa`, `gsi_nb_versao`, `gsi_tx_competencia`, `gsi_tx_parametrosJson`, `gsi_tx_resultadoJson`, `gsi_nb_user`, `gsi_dt_data` | Simulação não publica |
| `gam_aceite` | `gac_nb_id`, `gac_nb_entidade`, `gac_tx_competencia`, `gac_tx_tipo`, `gac_tx_referencia`, `gac_dt_notificacao`, `gac_dt_aceite`, `gac_tx_canal`, `gac_tx_hash` | Resolve o prazo de 48h |
| `gam_regulamento` | `gre_nb_id`, `gre_nb_versao`, `gre_nb_modeloTermo`, `gre_tx_versaoTexto`, `gre_dt_publicacao`, `gre_tx_status` | Liga versão ao termo assinável |
| `gam_schema_controle` | `gsc_nb_id`, `gsc_nb_versao`, `gsc_dt_atualizacao` | Controle de migração do módulo (evita `CREATE TABLE` em todo request) |

#### Regras de integridade

- `gam_programa_versao`: único (`gav_nb_programa`, `gav_nb_versao`).
- `gam_pilar`: único (`gpi_nb_versao`, `gpi_tx_codigo`); validação de soma de pesos = 10000 bp.
- `gam_regua`: unicidade por métrica + ordem; validação de faixas contíguas.
- `gam_meta`: unicidade por versão + métrica + cargo + escopo + etapa.
- `gam_participante`: um participante ativo por programa + entidade.
- `gam_apuracao`: único (`programa`, `competencia`, `empresa`, `revisao`).
- `gam_apuracao_item`: único (`apuracao`, `entidade`).
- `gam_pagamento`: único (`apuracao`, `entidade`).
- `gam_evento`: sem update/delete; correção = novo evento.

### 6.5 Fórmulas e arredondamento

Para cada pilar:

```text
valor_pilar = teto_pilar × percentual_conquista
percentual_conquista = régua(valor_medido)   # 0 a 10000 bp
valor_pilar = clamp(valor_pilar, piso_pilar, teto_pilar)
```

Para pilar com mais de uma métrica:

```text
# modo "todas devem passar"
valor_pilar = min(valor_metrica_i)

# modo "média ponderada"
valor_pilar = Σ (valor_metrica_i × peso_interno_i) / Σ peso_interno_i
```

Total:

```text
valor_bruto = Σ valor_pilar
valor_liquido = elegivel ? min(valor_bruto, teto_programa) : 0
```

Arredondamento:

- Calcular em centavos (inteiro) desde o início.
- Percentual em basis points (10000 = 100%).
- Arredondar **half-up** apenas no final de cada pilar, nunca no meio da soma.
- Nunca usar `float` para dinheiro; usar `intdiv`/inteiros.
- Exibir `R$ 1.234,56` com `number_format($centavos / 100, 2, ',', '.')`.

### 6.6 Snapshot e hash

- O snapshot é gerado no momento do cálculo e **não muda** depois.
- `hash_dados = sha256(json_canonico(itens + versao_hash + competencia))`.
- JSON canônico: chaves ordenadas, sem espaços, UTF-8, números como string quando monetários.
- Reabertura: cria `revisao + 1`, marca a anterior como `substituida` e registra evento.
- O PDF do extrato carrega o hash e a versão da regra.
- A conferência do lote compara `sum(itens) = total_lote` e `hash` do arquivo exportado.

---

## 7. Telas e experiência

### 7.1 Painel de configuração (gestor/admin)

**Programas** — lista com empresa, vigência, status, valor máximo, versão vigente e ações.

**Programa** — nome, descrição, empresa, valor máximo, política de bloqueio total,
centro de custo, rubrica padrão e observações.

**Versão** — status (rascunho, em simulação, aprovada, publicada, arquivada),
vigência, clone automático da versão anterior de 3 blocos, comparação com a
anterior e botão “publicar” (validação e hash; quatro olhos opcional). Se não
houver versão anterior de 3 blocos, aplica o template padrão. O seletor de
template não fica exposto na UI. No fluxo simplificado, a versão em rascunho
pode ser publicada diretamente; a simulação é opcional e feita na tela de
apuração.

**Pilares** — nome, código, peso, teto, piso, obrigatório, ordem. Barra de validação
“soma dos pesos: 100%” em tempo real. Bloqueia salvar se não fechar.

**Métricas** — por pilar: tipo, fonte, campo, agregação, sentido (menor é melhor),
filtro, peso interno e obrigatoriedade. Exemplos prontos (seeds) para reduzir erro.

**Réguas** — tabela visual de faixas com cor, “Até”, “De” calculado, percentual e
valor no pilar. O gestor informa apenas o “Até” e o “%”, com 1 a 5 faixas inteiras;
a última fica aberta. Botão **Aplicar exemplo de 5 faixas** (0–10 / 11–50 / 51–100 /
101–200 / 201+).

**Metas** — a meta é **derivada da faixa de 100% (Ouro)** e sincronizada em
`gam_meta`; não é uma tabela separada. O cabeçalho de cada grupo mostra “Meta Ouro:
X ajustes”. Alterar a faixa Ouro atualiza a meta; excluir o grupo remove a meta.

**Elegibilidade** — checklist de travas, com fonte, obrigatoriedade e prazo.

**Exceções** — tipos, limite por competência, alçada de aprovação e exigência de evidência.

**Simulação** — escolher competência e empresa, rodar sem gravar, ver custo total,
distribuição por faixa, quantos bloqueados e comparação com o mês anterior.

### 7.2 Painel de gestão

**Dashboard** — KPIs: elegíveis, bloqueados, custo previsto, custo realizado,
distribuição por faixa, evolução 12 meses, top 10 variações, pendências de assinatura.

**Apuração** — lista por competência/empresa, status, revisão, totais e ações
(calcular, recalcular, abrir exceção, contestar, aprovar, pagar). Drill-down por
colaborador com breakdown por pilar, valor medido, faixa, valor e origem.

> **Implementado no MVP:** `apuracao.php` calcula e lista as revisões;
> `apuracao_item.php` mostra o drill-down por pilar/métrica com evidências.
> Antes do cálculo, a NC da empresa/competência é gerada automaticamente
> (Pós-fechamento para endossados e Atualizado para os demais), com opção de
> desmarcar no formulário. A tela mostra o custo total por pilar e o total pago
> no snapshot. Ainda faltam as ações de exceção, contestação, aprovação e pagamento.

**Ranking semanal** — visão verde/amarelo/vermelho, posição, variação, filtros por
cargo/empresa e opção de ocultar nomes. Exportação CSV/PDF.

**Contestações** — fila com SLA, prioridade, anexos, resposta e histórico.

**Fechamento** — checklist de pré-requisitos, aprovação em quatro olhos, bloqueio
de edição após aprovação e geração do lote.

**Pagamentos** — lotes, status, totais, conciliação, exportação e comprovantes.

### 7.3 Portal do colaborador

- **Meu extrato:** valor previsto, valor conquistado, status de elegibilidade,
  cada pilar com “quanto falta para a próxima faixa”, histórico de 12 meses.
- **Regulamento:** versão vigente, botão “li e concordo” e comprovante.
- **Contestações:** abrir, anexar evidência, acompanhar prazo e resposta.
- **Ranking (opt-in):** posição e faixa, com nomes mascarados por padrão.

> **Implementado em 11/12/2026:** `meu_extrato.php` entrega o extrato pessoal
> (valor, pilares, métricas, próxima faixa e histórico de 12 meses) e
> `extrato_equipe.php` entrega a visão do gestor com seletor de colaborador,
> opção **Mostrar todos**, grid com o resumo de cada um e filtro por empresa.
> Regulamento, contestações e ranking opt-in continuam pendentes.

### 7.4 Padrões de UX

- Layout do TechPS (`cabecalho()` / `rodape()`), responsivo.
- Glossário no topo das telas de configuração (como em Escala Inteligente).
- Ajuda contextual em cada campo (“para que serve”).
- Tooltips em cabeçalhos de tabela e valores.
- Confirmação para ações irreversíveis (publicar, fechar, pagar, reabrir).
- Estados vazios explicativos, nunca tela em branco.
- Cores das faixas consistentes: Ouro `#d97706`, Prata `#6b7280`, Bronze `#92400e`.
- Acessibilidade: contraste, foco visível, labels associados, navegação por teclado.

### 7.5 Perfis e permissões

| Perfil | Acesso |
|---|---|
| Super Administrador | Tudo, inclusive reabrir e configurar |
| Administrador/RH | Configurar, apurar, aprovar (não paga) |
| Gestor de Ponto | Apurar, abrir exceção, contestar, ver ranking |
| Financeiro | Ver lote, exportar, conciliar e marcar como pago |
| Colaborador | Meu extrato, regulamento, contestação e ranking opt-in |
| Auditor | Somente leitura + relatórios de auditoria |

Permissões por path em `perfil_menu_item`:
`/gamificacao/index.php`, `/gamificacao/programas.php`, `/gamificacao/apuracao.php`,
`/gamificacao/ranking.php`, `/gamificacao/fechamento.php`, `/gamificacao/pagamentos.php`,
`/gamificacao/relatorios.php`, `/gamificacao/meu_extrato.php`.

---

## 8. Integrações com o sistema atual

### 8.1 Ajustes (Bloco 1)

**Fonte:** `ponto` + `motivo` + `macroponto`, via `criar_relatorio_ajustes()`.

Definição canônica:

- **INS:** registro com `pont_tx_status='ativo'`, criado por usuário diferente do
  colaborador (`pont_nb_userCadastro != user do colaborador`), na competência.
- **EXC:** registro com `pont_tx_status='inativo'` (exclusão lógica), na competência.
- **Punível:** `motivo.moti_tx_advertencia='sim'`.
- **Não punível:** motivo técnico/operacional (`='nao'`) ou exceção aprovada.
- **Fora:** ajuste feito pelo próprio colaborador no app.

O motor expõe três números por colaborador:

- `ajustes_total` — todos os ajustes puníveis (base do Bloco 1).
- `ajustes_espera_descanso` — recorte de Início/Fim de Espera e Início/Fim de Descanso.
- `ajustes_outros` — total menos o recorte.

**Mudança necessária:** incluir `moti_nb_id`, `moti_tx_advertencia`, `pont_nb_id`,
`pont_nb_userCadastro` e o recorte `espera_descanso` no JSON de ajustes (hoje só há
nome do motivo e macro). Sem isso, o motor precisa reconsultar o banco a cada
apuração (mais lento e sem linhagem no arquivo). O card 013 faz essa adequação de
forma retrocompatível.

### 8.2 Não conformidade jurídica (Bloco 3 e indicadores)

**Fonte:** `relatorio_nao_conformidade_juridica()` e `montarEndossoMes()`.

Contadores usados:

| Métrica | Campo | Uso |
|---|---|---|
| Refeição | `refeicao` | Diagnóstico (não entra no Pilar 3) |
| Interstício inferior | `intersticioInferior` | Diagnóstico (não entra no Pilar 3) |
| Interstício superior | `intersticioSuperior` | Diagnóstico (não entra no Pilar 3) |
| Jornada efetiva | `jornadaEfetiva` | Diagnóstico |
| MDC | `mdc` | Diagnóstico |
| Espera | `espera` | Diagnóstico no extrato (recorte do Pilar 1) |
| Descanso | `descanso` | Diagnóstico no extrato (recorte do Pilar 1) |
| Falta | `falta` | Base para faltas injustificadas |
| Falta justificada | `faltaJustificada` | Não penaliza |
| Falta injustificada | `falta - faltaJustificada` | Pilar 3 |

**Atenção:** no caminho “endossado” do relatório, `espera` e `descanso` entram no
total, mas não nos baldes de gravidade. O motor deve ler os contadores brutos, não
apenas os baldes, para o diagnóstico de espera/descanso. Erros de espera/descanso
já são ajustados e contam no Pilar 1; não há métrica paga separada para eles.

### 8.3 Endossos (pré-requisito do lote)

**Fonte:** `endosso` + relatório `paineis/endosso.php`.

- Status E = endossado; EP = parcial; N = não endossado.
- `endo_tx_de` / `endo_tx_ate` delimitam a competência.
- `endo_tx_dataCadastro` é a data do endosso pela gestão; **não** é ação do
  colaborador e **não** entra no Pilar 2.
- O Status E é **pré-requisito do lote de pagamento**: se o espelho não estiver E,
  o lote fica “aguardando endosso”; o valor conquistado não é perdido.
- O atraso do endosso é um **KPI da gestão**, não desconto no prêmio do colaborador.

### 8.4 Assinaturas e termos (Pilar 2)

**Fonte:** `modelo_termo`, `termo_gerado`, `termo_visualizacao`, `assinatura_eletronica`.

- `termo_gerado.terg_tx_status` cobre `gerado`, `notificado`, `visualizado`,
  `aguardando_assinatura`, `assinado`, `erro`, `cancelado`.
- `terg_dt_data_assinatura` é a data da assinatura.
- `termo_visualizacao` registra `abertura` e `confirmacao` (ciência).
- `assinatura_eletronica` guarda hash, IP, user agent e caminho do documento.
- O Pilar 2 lê **todos os documentos enviados pelo módulo de assinatura** para o
  colaborador, independentemente do tipo (termo, regulamento, comunicado,
  notificação etc.). Conta os que não estão assinados ou estão fora do prazo.
- A contagem é o **backlog pendente até o fim da competência**: documento antigo
  ainda sem assinatura continua contando; documento assinado depois conta como
  pendente naquele mês.
- **Não há cadastro de documentos** no módulo de gamificação. A lista
  `gam_documento_regra` é opcional/legada e não é usada pelo Pilar 2.
- Faixas: 0 não assinados = 100%; 1–10 = 70%; 11–20 = 50%; 21+ = 0%.
- Se o documento não foi enviado pelo módulo de assinatura, ele **não entra** na
  contagem.

### 8.5 Faltas e advertências (Bloco 3)

- **Faltas:** `falta - faltaJustificada` do relatório de NC. Só a falta
  injustificada penaliza; a justificada continua fora da conta.
- **Advertências:** registro formal em `gam_penalidade`, com funcionário,
  competência, tipo, descrição, evidência, usuário e data. A tela
  **Advertências e suspensões** (`penalidades.php`) faz o CRUD e a auditoria.
- Tipos: advertência verbal, advertência escrita e suspensão. Apenas registros
  com `gpe_tx_status='ativo'` **e** dos tipos formais (`advertencia_escrita` ou
  `suspensao`) contam no Pilar 3. A advertência verbal fica no histórico e não
  desconta o prêmio.
- O filtro padrão da métrica é
  `{"status":"ativo","tipos":["advertencia_escrita","suspensao"]}`.
- Cancelar um registro mantém o histórico e remove a ocorrência da contagem;
  reativar volta a contar.
- O proxy de abono (`moti_tx_advertencia='sim'`) continua apenas como alerta,
  não como punição automática.

### 8.6 Notificações

- Reutilizar o módulo WhatsApp (`WHATSAPP_ENABLED`) e o sino de notificações.
- Nova categoria “Gamificação” no sino (resultado, risco de perder faixa, prazo).
- Registrar todos os envios em `gam_notificacao` (canal, status, erro).
- Respeitar opt-out de comunicação não obrigatória; avisos de prazo e resultado
  são comunicações do programa e podem ser obrigatórios, conforme regulamento.

### 8.7 Pontos de alteração fora do módulo

| Arquivo | Alteração | Card |
|---|---|---|
| `paineis/funcoes_paineis.php` | Incluir motivo/advertência/ID no JSON de ajustes | 013 |
| `paineis/nc_juridica.php` | Expor contadores brutos de espera/descanso para o motor | 013 |
| `paineis/endosso.php` | Expor status e período por competência de forma estável | 013 |
| `cadastro_motivo.php` | Nenhuma (já tem `moti_tx_advertencia`) | — |
| `menu_estrutura.php` | Adicionar itens do módulo | 004 |
| `cadastro_perfil_acesso.php` | Reconhecer os novos paths | 004 |
| `conecta.php` / `gamificacao/schema.php` | Nenhuma alteração global; schema do módulo é próprio | 003 |
| `.env-example` | `GAMIFICACAO_ENABLED=0` | 004 |

---

## 9. Segurança, auditoria e LGPD

### 9.1 Segurança

- Prepared statements em todas as consultas; nunca concatenar entrada.
- CSRF em todos os formulários; token por sessão.
- Validação de empresa na sessão/tenant em toda consulta.
- Permissão por path + verificação de nível.
- Upload de evidência: extensão, MIME real, tamanho e nome aleatório.
- Download de evidência sempre autenticado, nunca por URL pública.
- Rate limit em endpoints de cálculo, exportação e contestação.
- Log de acesso a dados sensíveis (quem viu o quê).

### 9.2 Auditoria

- `gam_evento` append-only, com antes/depois, ator, IP, user agent, hash e data.
- Eventos mínimos: criação de programa/versão, publicação, cálculo, exceção,
  contestação, aprovação, reabertura, geração de lote, pagamento e estorno.
- Hash do snapshot e do arquivo de lote.
- Relatório “trilha do pagamento”: regra → métrica → origem → item → lote → comprovante.

### 9.3 LGPD

- Base legal: execução de contrato/obrigação legal e legítimo interesse documentado.
- Minimização: o extrato mostra apenas o necessário; ranking pode ocultar nomes.
- Retenção: definir com o jurídico (sugestão: 5 anos após a competência).
- Direitos do titular: acesso, correção e informação sobre tratamento.
- Dados sensíveis (saúde, biometria) não entram no módulo.
- Ranking é opt-in por empresa e configurável por cargo.

### 9.4 Anti-fraude

- Alertas de anomalia: muitos ajustes no último dia, endosso em massa, exceções
  acima do limite, mesmo usuário aprovando e pagando.
- Bloqueio de autoaprovação.
- Conferência de totais (lote x apuração).
- Revisão amostral antes do primeiro pagamento.

---

## 10. Plano de implementação por fases

### 10.1 Resumo

| Fase | Cards | Entrega | Mín. (dias) | Máx. (dias) | Média |
|---|---|---|---|---|---|
| C0 | 001–002 | Decisões e arquitetura | 1,5 | 2,5 | 2,0 |
| F0 | 003–005 | Fundação | 3,5 | 6,5 | 5,0 |
| F1 | 006–012 | Painel de configuração | 12,0 | 20,0 | 16,0 |
| F2 | 013–017 | Integração, motor, snapshot e simulador | 10,0 | 15,0 | 12,5 |
| F3 | 018–022 | Gestão, apuração, ranking e fechamento | 10,0 | 14,0 | 12,0 |
| F4 | 023–025 | Colaborador, notificações e regulamento | 5,0 | 7,5 | 6,25 |
| F5 | 026–027 | Folha, lote e comprovantes | 3,0 | 5,0 | 4,0 |
| F6 | 028–030 | Relatórios, segurança e testes | 7,0 | 11,0 | 9,0 |
| F7 | 031 | Piloto e go-live | 3,0 | 5,0 | 4,0 |
| **Total** | **31 cards** | **Módulo completo** | **55,0** | **86,0** | **70,75** |

> Estimativas em dias úteis de um desenvolvedor familiarizado com o TechPS.
> Incluem implementação, teste local e documentação, mas não incluem espera por
> decisão de negócio, revisão jurídica externa ou homologação do cliente.

### 10.2 MVP recomendado (40–55 dias)

Ordem mínima para colocar em piloto com segurança:

1. C0 completo (001–002).
2. F0 completo (003–005).
3. F1 completo (006–012).
4. F2 completo (013–017).
5. F3 parcial: dashboard (018), apuração (019) e fechamento (022).
6. F4 parcial: extrato (023) e regulamento/aceite (025).
7. F5 parcial: lote de pagamento (026).
8. F6 parcial: testes e golden master (030).

O ranking semanal (020), contestações (021), notificações (024), comprovantes (027),
relatórios completos (028), segurança/LGPD (029) e piloto formal (031) entram na
sequência, antes do rollout para todas as empresas.

### 10.3 Cronograma sugerido (3 frentes em paralelo quando possível)

```text
Semanas 1–2      C0 + F0
Semanas 3–6      F1 (configuração)
Semanas 7–9      F2 (dados + motor + snapshot + simulador)
Semanas 10–12    F3 (gestão + apuração + fechamento)
Semanas 12–13    F4 (colaborador + regulamento)
Semanas 13–14    F5 (lote + comprovantes)
Semanas 14–16    F6 (relatórios + segurança + testes)
Semanas 16–17    F7 (piloto + go-live)
```

O caminho crítico é **F1 → F2 → F3 → F6**. F4 e F5 podem rodar em paralelo com F3.

---

## 11. Critérios de aceite e testes

### 11.1 Golden master — novembro/2026 (documento)

O documento traz uma simulação com dados reais da Rodomilan. Ela será usada como
**golden master comportamental** (não como verdade absoluta de valores, porque a
base final filtra apenas motivos puníveis, o que pode mudar a contagem).

| Colaborador | Cargo | Ajustes brutos | Faixa esperada | Bloco 1 | Bloco 2 | Bloco 3 | Total esperado |
|---|---|---|---|---|---|---|---|
| Claudio Rodrigues | Motorista | 5 | Ouro | 100 | 60 | 40 | 200 |
| Paulo José Santiago | Motorista | 63 | Ouro mês 1 | 100 | 60 | 0 (NC refeição) | 160 |
| Robson de Araujo | Motorista | 71 | Ouro mês 1 | 100 | 60 | 40 | 200 |
| Adimilson Gusmão | Motorista | 511 | Bronze | 0 | 60 | 0 (NC interstício) | 60 |
| Robert Moreira | Ajudante | 2 | Ouro | 100 | 60 | 40 | 200 |
| Jacy Santos | Ajudante | 6 | Ouro | 100 | 60 | 40 | 200 |
| Yghor Augusto | Ajudante | 8 | Prata | 50 | 60 | 40 | 150 |

**Aceite do golden master:**

- Com a base bruta (todos os motivos), os valores acima batem.
- Com a base filtrada (`moti_tx_advertencia='sim'`), o teste registra a diferença
  e a explica no relatório de homologação.
- Não há trava total de assinatura no modelo padrão; documento não assinado afeta só o Pilar 2.
- O arredondamento em centavos não gera diferença de R$ 0,01.
- O recorte de espera/descanso é exibido no detalhe, mas **não altera** nenhum valor
  do golden master (ele é informativo no modelo de 3 blocos).

### 11.2 Testes do motor

- Soma dos pesos diferente de 100% bloqueia publicação.
- Faixas com sobreposição ou lacuna bloqueiam publicação.
- Faixa sem limite superior funciona como “infinito”.
- Empate de faixa usa a ordem (menor limite vence).
- Exceção aprovada remove o item da contagem sem apagar o original.
- Exceção rejeitada não altera a contagem.
- Reabertura cria revisão e preserva a anterior.
- Hash do snapshot é reprodutível (mesma entrada = mesmo hash).
- Recálculo sem mudança de dados não altera o hash.
- Valor nunca ultrapassa o teto do pilar nem o teto do programa.
- Colaborador sem participante ativo não entra na apuração (ou entra bloqueado,
  conforme decisão D9).
- Colaborador desligado no mês tem tratamento definido (proporcional ou fora).

### 11.3 Testes de integração

- Ajustes: INS/EXC por motivo, com e sem `moti_tx_advertencia`.
- NC: refeição, interstício, jornada, MDC, espera, descanso.
- Endosso: E, EP, N; período correto; competência sem endosso.
- Termos: status `assinado`, `notificado`, `cancelado`, `erro`.
- Assinatura: hash e data presentes.
- Faltas: justificada não penaliza; injustificada penaliza.
- Advertência: registro formal penaliza; abono candidato não penaliza automático.

### 11.4 Testes de segurança e tenant

- Usuário de outra empresa não vê apuração, item, lote ou extrato.
- Colaborador não acessa painel de gestão.
- Financeiro não configura programa.
- Configurador não aprova pagamento.
- CSRF, upload malicioso, SQL injection e XSS.
- Download de evidência sem sessão retorna 401/403.
- Reabertura e estorno exigem permissão e justificativa.

### 11.5 UAT (homologação com o cliente)

- Rodar uma competência fechada (nov/2026) em modo simulação.
- Conferir 10 colaboradores amostrais com o RH.
- Validar o regulamento com o jurídico.
- Validar o extrato com 3 colaboradores.
- Validar o lote com o financeiro.
- Registrar aceite formal no card 031.

---

## 12. Riscos e mitigações

| Risco | Probabilidade | Impacto | Mitigação |
|---|---|---|---|
| Regra muda no meio do mês | Média | Alto | Versão publicada imutável; mudança só na competência seguinte |
| Base de ajustes inconsistente | Alta | Alto | Card 013; conciliação com o relatório atual; golden master |
| Contagem punir falha técnica | Alta | Alto | Exceção com evidência e aprovação; filtro por motivo |
| Colaborador contestar o valor | Média | Médio | Extrato aberto, régua clara, contestação com SLA |
| Custo acima do orçamento | Média | Alto | Simulador + teto por programa + aprovação |
| Fraude de ajuste/endosso | Baixa | Alto | Anti-gaming, quatro olhos, auditoria |
| Passivo trabalhista | Baixa | Alto | Regulamento validado, natureza de prêmio, CCT |
| LGPD no ranking | Média | Médio | Opt-in, mascaramento, base legal |
| Dependência de pessoa única | Média | Médio | Documentação, testes, revisão de código |
| Atraso na assinatura digital | Alta | Médio | Lembretes, prazo, painel de pendências |
| Mudança de escopo | Alta | Médio | MVP congelado; evolução em cards separados |
| Integração com folha | Média | Médio | Exportação CSV/TXT padrão e conciliação |

---

## 13. Rollout e comunicação

### 13.1 Estratégia de implantação

1. **Mês 0 — preparação:** regulamento assinado, empresas e cargos definidos, base
   histórica validada, simulação aprovada.
2. **Mês 1 — educativo:** meta de até 80 ajustes para motoristas e 6 para ajudantes.
   Comunicar que é adaptação; não pagar retroativo.
3. **Mês 2 — evolução:** meta de até 40 ajustes para motoristas.
4. **Mês 3+ — padrão:** meta de até 15 ajustes para motoristas.
5. **Acompanhamento semanal:** toda segunda-feira, ranking verde/amarelo/vermelho,
   com contagem parcial e “quanto falta”.
6. **Fechamento:** extrato, contestação e pagamento no calendário da folha.

### 13.2 Comunicação

- Reunião de lançamento com linguagem direta e visual.
- Cartaz/QR com as três faixas e o valor.
- Mensagem semanal no WhatsApp corporativo (opt-in).
- Extrato acessível no portal.
- Perguntas frequentes e canal de contestação.

### 13.3 Critérios de go-live

- Golden master aprovado.
- Regulamento assinado pela empresa e pelo jurídico.
- Simulação de custo aprovada pelo financeiro.
- 100% dos participantes com termo e regulamento assinados.
- Piloto com uma empresa por 1 ciclo completo.
- Plano de rollback: desligar a flag e manter o pagamento manual por uma competência.

---

## 14. Anexos

### 14.1 Glossário

| Termo | Significado |
|---|---|
| INS | Inserção manual de marcação no espelho |
| EXC | Exclusão manual de marcação no espelho |
| NC | Não conformidade |
| MDC | Movimento de descanso/intervalo (conforme nomenclatura do sistema) |
| Interstício inferior | Violação do intervalo mínimo entre jornadas (11h) |
| Interstício superior | Violação do intervalo superior de descanso/refeição |
| Endosso E | Espelho endossado e travado |
| Endosso EP | Endosso parcial |
| Elegibilidade | Condição documental que libera ou bloqueia o pagamento |
| Snapshot | Foto imutável do cálculo de uma competência |
| Quatro olhos | Aprovação por duas pessoas distintas |
| Clawback | Estorno de pagamento indevido |
| Basis point (bp) | 1/100 de 1% (10000 bp = 100%) |

### 14.2 Dicionário de dados de origem

| Origem | Tabela/campo | Uso |
|---|---|---|
| Colaborador | `entidade.enti_nb_id`, `enti_tx_matricula`, `enti_tx_nome`, `enti_tx_ocupacao`, `enti_nb_empresa` | Identificação e escopo |
| Usuário | `user.user_nb_id`, `user_nb_entidade`, `user_tx_nivel` | Ajuste feito pelo próprio colaborador |
| Ponto | `ponto.pont_nb_id`, `pont_tx_data`, `pont_tx_matricula`, `pont_tx_status`, `pont_tx_tipo`, `pont_nb_motivo`, `pont_nb_userCadastro` | INS/EXC |
| Motivo | `motivo.moti_nb_id`, `moti_tx_nome`, `moti_tx_advertencia` | Filtro de punibilidade |
| Macro | `macroponto.macr_tx_nome`, `macr_tx_codigoInterno` | Tipo de marcação |
| Endosso | `endosso.endo_tx_de`, `endo_tx_ate`, `endo_tx_status`, `endo_tx_dataCadastro` | Bloco 2 |
| Termo | `termo_gerado.terg_tx_status`, `terg_dt_data_assinatura` | Elegibilidade |
| Visualização | `termo_visualizacao.tevi_tx_evento`, `tevi_dt_data` | Ciência |
| Assinatura | `assinatura_eletronica.data_assinatura`, `hash_assinatura` | Prova |
| Abono | `abono.abon_nb_motivo`, `abon_tx_status` | Alerta de advertência |
| Falta injustificada | `falta - faltaJustificada` da NC | Bloco 3 |
| Advertência formal | `gam_penalidade` com `gpe_tx_status='ativo'` e tipo `advertencia_escrita` ou `suspensao` | Bloco 3 |
| Empresa | `empresa.empr_nb_id`, `empr_tx_nome` | Escopo |

### 14.3 Catálogo de cards

| ID | Título | Fase | Estimativa | Depende de |
|---|---|---|---|---|
| GAM-202612-001 | Fechar decisões de negócio, jurídicas e regulamentares | C0 | 2–4 h | — |
| GAM-202612-002 | Mapear dados, integrações e arquitetura | C0 | 1–2 d | 001 |
| GAM-202612-003 | Fundação: schema, migrações e seeds | F0 | 2–3 d | 001, 002 |
| GAM-202612-004 | Menu, permissões, feature flag e layout | F0 | 1–2 d | 003 |
| GAM-202612-005 | Auditoria, eventos e trilha de alteração | F0 | 0,5–1,5 d | 003 |
| GAM-202612-006 | Programas: CRUD e vigência | F1 | 1,5–2,5 d | 003, 004 |
| GAM-202612-007 | Versionamento: rascunho, aprovação e publicação | F1 | 2–3 d | 006 |
| GAM-202612-008 | Pilares, pesos e tetos | F1 | 1,5–3 d | 007 |
| GAM-202612-009 | Réguas e faixas de conquista | F1 | 1,5–3 d | 008 |
| GAM-202612-010 | Metas por cargo, escopo e escada | F1 | 2–3 d | 008 |
| GAM-202612-011 | Elegibilidade e travas documentais | F1 | 2–3 d | 007 |
| GAM-202612-012 | Exceções técnicas e isenções | F1 | 1,5–2,5 d | 007 |
| GAM-202612-013 | Adequar relatórios de origem | F2 | 2–3 d | 002 |
| GAM-202612-014 | Camada de coleta e normalização | F2 | 2–3 d | 013 |
| GAM-202612-015 | Motor de cálculo determinístico | F2 | 3–4 d | 008, 009, 010, 014 |
| GAM-202612-016 | Snapshot imutável da apuração | F2 | 1,5–2,5 d | 015 |
| GAM-202612-017 | Simulador “e se” | F2 | 1,5–2,5 d | 015 |
| GAM-202612-018 | Dashboard do programa | F3 | 2–3 d | 016 |
| GAM-202612-019 | Apuração mensal com drill-down | F3 | 3–4 d | 016 |
| GAM-202612-020 | Ranking e acompanhamento semanal | F3 | 1,5–2 d | 014 |
| GAM-202612-021 | Central de contestações e SLA | F3 | 2–3 d | 019 |
| GAM-202612-022 | Aprovação em quatro olhos e fechamento | F3 | 1,5–2 d | 019, 021 |
| GAM-202612-023 | Meu extrato | F4 | 2–3 d | 016 |
| GAM-202612-024 | Notificações e lembretes | F4 | 1,5–2,5 d | 014 |
| GAM-202612-025 | Regulamento versionado e aceite | F4 | 1,5–2 d | 011 |
| GAM-202612-026 | Folha, rubrica e lote | F5 | 2–3 d | 022 |
| GAM-202612-027 | Comprovantes e conciliação | F5 | 1–2 d | 026 |
| GAM-202612-028 | Relatórios e exportações | F6 | 2–3 d | 019, 026 |
| GAM-202612-029 | Segurança, LGPD e anti-fraude | F6 | 2–3 d | 004, 019 |
| GAM-202612-030 | Testes, golden master e homologação | F6 | 3–5 d | 015–028 |
| GAM-202612-031 | Piloto, treinamento e go-live | F7 | 3–5 d | 030 |

### 14.4 Checklist de go-live

- [ ] Regulamento aprovado pelo jurídico e pela CCT.
- [ ] Programa, versão, pilares, réguas e metas publicados.
- [ ] Empresa e participantes do piloto definidos.
- [ ] Motivos revisados (`moti_tx_advertencia`).
- [ ] Base de novembro/2026 conciliada.
- [ ] Golden master aprovado.
- [ ] Simulação de custo aprovada.
- [ ] Termos e regulamento enviados e assinados.
- [ ] Perfis e permissões revisados.
- [ ] Feature flag ligada apenas na empresa piloto.
- [ ] Plano de rollback definido.
- [ ] Treinamento do RH e do financeiro realizado.
- [ ] Canal de contestação divulgado.
- [ ] Primeiro fechamento acompanhado pelo time de produto.
