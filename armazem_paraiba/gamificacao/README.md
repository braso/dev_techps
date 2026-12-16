# Gamificação & Bonificação

Módulo de premiação por desempenho do TechPS. Calcula, audita e paga um prêmio
mensal por conformidade operacional (ajustes de ponto, intervalos legais,
documentos/assinaturas e disciplina), sem alterar ponto, espelho ou endosso.

> **Situação:** fundação, painel de configuração, apuração e Meu Extrato
> implementados (11/12/2026). Programas, versões, pilares/pesos, faixas,
> apuração e extrato do colaborador já funcionam. Decisões D1 e D2 confirmadas:
> modelo de 3 blocos independentes; documentos no Pilar 2 e Status E como
> pré-requisito do lote de pagamento.

## Documentos

| Documento | Para que serve |
|---|---|
| [PLANO_IMPLEMENTACAO_GAMIFICACAO.md](PLANO_IMPLEMENTACAO_GAMIFICACAO.md) | Plano completo: regras, arquitetura, modelo de dados, fases, riscos e aceite |
| [Board Task64](https://tasks.64solucoes.bid/projects/13/views/60) | 31 cards de desenvolvimento, 8 listas de fluxo |

## Regras de ouro

1. **Nada de regra hardcoded.** Valor, peso, faixa, meta, vigência e exceção são
   configuração versionada.
2. **Versão publicada é imutável.** Correção gera nova versão e nova vigência.
3. **Dinheiro em centavos.** Nunca `float`.
4. **O módulo só lê** ponto, motivo, endosso, abono, termos e assinaturas.
5. **Toda apuração tem snapshot e hash.** Reabertura cria revisão, não sobrescreve.
6. **Quatro olhos (opcional):** quem configura não aprova; quem aprova não paga.
   Controlado por `GAMIFICACAO_QUATRO_OLHOS`; por padrão está desligado (0).
7. **Pilares independentes:** falha em um pilar perde só o valor dele. Não há
   trava total de assinatura; o Status E é pré-requisito do lote de pagamento.
8. **Exceção não apaga o dado de origem.** Ela apenas o exclui da contagem, com evidência.

## Convenções do módulo

- Navegação interna usa `gam_acao` (ex.: `programas.php?gam_acao=novo`). O parâmetro
  `acao` é reservado pelo dispatcher global do TechPS (`contex20/funcoes.php`) e
  tenta executar uma função PHP com o nome informado.
- Formulários usam `acao_form` para a ação interna e `gam_csrf` para o token.
- Dinheiro em centavos (`BIGINT`); percentual em basis points (`10000 = 100%`).
- Datas operacionais (publicação, apuração e auditoria) usam `NOW()` do banco,
  com a sessão do módulo ajustada para America/Fortaleza (`SET time_zone = '-03:00'`).
  Assim os horários gravados batem com a hora exibida na aplicação.

## Modelo confirmado (versão 1)

| Bloco | Valor | Critério |
|---|---|---|
| Autonomia | R$ 100,00 | Ajustes INS/EXC puníveis, com escada mês 1/2/3+ |
| Documentos | R$ 60,00 | Documentos enviados pelo módulo de assinatura e não assinados: 0 = 100%; 1–10 = 70%; 11–20 = 50%; 21+ = 0% |
| Disciplina | R$ 40,00 | Faltas injustificadas e advertências formais: 0 = 100%; 1+ = 0% |

Total máximo: **R$ 200,00** por colaborador/mês.

Os pilares são **independentes**: se o colaborador falhar em um, perde apenas o valor daquele pilar. **Não há trava total de assinatura** no modelo padrão. O Status E (endosso) é pré-requisito do **lote de pagamento** — segura o pagamento até a gestão endossar, mas não zera o valor conquistado.

**Espera vs Descanso** não é bloco pago: é um recorte do Bloco 1. O valor usa o
total de ajustes puníveis; o extrato mostra quantos foram de espera/descanso e
quantos foram dos demais tipos. Não há dupla penalidade. O modelo de 4 pilares
(40/30/20/10) fica disponível apenas como template futuro/análise, e exige métricas
particionadas.

## Como funciona

O módulo tem duas camadas: **configuração** (já implementada) e **apuração**
(em construção). A configuração define a regra; a apuração vai ler os dados do
mês, calcular e congelar o resultado.

```text
FONTES DE ORIGEM (somente leitura)
  ajustes INS/EXC · NC jurídica · endossos · termos/assinaturas · faltas/advertências
        │
        ▼
CONFIGURAÇÃO VERSIONADA
  programa → versão → pilares → métricas → réguas → metas
        │
        ▼
MOTOR DE APURAÇÃO (F2, em construção)
  coleta → normaliza → aplica exceções → calcula → snapshot com hash
        │
        ▼
FECHAMENTO (F3, em construção)
  contestação → quatro olhos → lote de pagamento → comprovante
```

### Fluxo de configuração (já funcionando)

1. **Painel → Gamificação** abre o dashboard.
2. Em **Programas → Novo programa**, informe empresa, teto e rubrica.
3. Abra o programa e clique em **Criar versão** (vigência e rótulo).
4. A versão já nasce como rascunho com a **estrutura padrão de 3 pilares**.
   Se existir uma versão anterior de 3 blocos, ela é **copiada automaticamente**
   (pilares, métricas, réguas e metas). Se não existir, o template
   padrão de 3 blocos é aplicado. O template de 4 pilares fica como referência
   futura e não está exposto na tela.
5. Abra **Pilares e pesos** para revisar peso, teto, piso, **pontos máximos**,
   obrigatoriedade e ordem. Os pontos máximos aceitam de 1 a 100 e não precisam
   somar 100 no total; o template sugere 50/30/20. A criação de novos pilares
   está **temporariamente indisponível**: o botão **Novo pilar** mostra um aviso
   e o servidor bloqueia a criação. Edite os 3 pilares padrão.
6. Abra **Faixas de pontuação** para definir o “Até” e o “%” de cada faixa (até 5).
   Use o botão **Aplicar exemplo de 5 faixas** para ver o formato 0–10 / 11–50 /
   51–100 / 101–200 / 201+ e depois ajuste os números. Para **adicionar um grupo**
   (cargo + etapa), escolha o cargo/etapa e clique em **Carregar este grupo**; se
   ele não existir, a tela mostra uma sugestão — clique em **Salvar faixas** para
   criá-lo. Para **excluir**, abra o grupo e use **Excluir este grupo**.
7. Quando a configuração estiver pronta, clique em **Publicar versão**. A simulação
   é opcional: use **Calcular resultados** antes de publicar se quiser conferir os
   valores. A versão publicada fica imutável, com hash da regra. Correção = nova versão.
8. A versão publicada fica **imutável**, com hash da regra. Correção = nova versão.

### Versionamento e versão anterior

- Ao **criar uma nova versão**, o sistema pega a última versão do programa:
  - se ela tiver a estrutura de 3 blocos, copia pilares, métricas, réguas e metas;
  - se não tiver, aplica o template padrão de 3 blocos.
- A **versão anterior não é apagada nem alterada**. Se estava publicada, continua publicada e imutável.
- A nova versão nasce como **rascunho** e só passa a valer depois de simulação, aprovação e publicação.
- A publicação é bloqueada se a vigência da nova versão se sobrepuser a uma versão já publicada.
- Cada versão tem seus próprios snapshots de apuração; a nova não herda apurações da anterior.

### Fluxo mensal (desenho completo)

| Etapa | O que acontece | Status |
|---|---|---|
| 1. Habilitação documental | Termos, regulamento, notificações e ciências assinados | Planejado (F1/F2) |
| 2. Coleta de registros | Lê ponto, ajustes, NC e endosso da competência | Planejado (F2) |
| 3. NC pré-endosso | Calcula o diagnóstico inicial de conformidade | Planejado (F2) |
| 4. Auditoria e ciclo de 6 dias | Exceções com evidência e aceite do colaborador | Planejado (F2/F3) |
| 5. NC pós-endosso | Recalcula a conformidade depois dos ajustes | Planejado (F2) |
| 6. Fechamento/endosso | Exige Status E e congela a base | Planejado (F3) |
| 7. Extração de ajustes | Conta INS/EXC puníveis, já com exceções | Planejado (F2) |
| 8. Checagem final e liquidação | Verifica assinaturas, aprova e gera o lote | Planejado (F3/F5) |

### Exemplo de cálculo

Motorista no **mês 1**, com **12 ajustes puníveis** (7 de espera/descanso),
**0 documentos não assinados**, **0 faltas injustificadas** e **0 advertências formais**:

| Bloco | Cálculo | Valor |
|---|---|---|
| Autonomia | 12 ajustes ≤ 80 → faixa Ouro (100%) | R$ 100,00 |
| Documentos | 0 não assinados → Ouro (100%) | R$ 60,00 |
| Disciplina | Sem faltas injustificadas e sem advertências formais | R$ 40,00 |
| **Total** | | **R$ 200,00** |

O extrato mostra o recorte: **“12 ajustes, 7 de espera/descanso”**. Isso é
informativo; os 7 já estão dentro dos 12 e **não** são cobrados de novo.

Se o mesmo motorista tivesse **100 ajustes** no mês 1, cairia na faixa Prata
(81–130) e receberia R$ 50 + R$ 60 + R$ 40 = **R$ 150,00**.

Se tivesse **5 documentos não assinados**, o Pilar 2 cairia para a faixa Prata
(1–10 = 70%) e pagaria R$ 42; os outros pilares continuariam: R$ 100 + R$ 42 + R$ 40
= **R$ 182,00**. Com **21 ou mais** documentos não assinados, o Pilar 2 pagaria
R$ 0 e o total seria **R$ 140,00** (R$ 100 + R$ 40). Os pilares são independentes.

### O que já está implementado

| Entrega | Status |
|---|---|
| Schema com 23 tabelas de negócio + controle de migração | Concluído |
| Menu, permissão, feature flag e layout | Concluído |
| Auditoria (`gam_evento` + hash) | Concluído |
| CRUD de programas | Concluído |
| Versões: criar com estrutura padrão/clonagem, simulação opcional, publicação direta e hash | Concluído |
| Pilares: peso, teto, piso, pontos máximos, obrigatoriedade e ordem | Concluído |
| Faixas configuráveis (até 5, inteiros, exemplo de 5 faixas, adicionar/excluir grupo) | Concluído |
| Pilar 2 por documentos não assinados (0 = 100%, 1–10 = 70%, 11–20 = 50%, 21+ = 0%) | Concluído |
| Pilar 2 lê todos os documentos do módulo de assinatura, sem cadastro de documentos | Concluído |
| Pilar 3 por faltas injustificadas e advertências formais (0 = 100%; 1+ = 0%) | Concluído |
| Registro formal de advertências e suspensões (`penalidades.php`) | Concluído |
| Meta Ouro derivada da faixa de 100% e sincronizada com `gam_meta` | Concluído |
| Conectores de fontes: ajustes, assinatura, NC jurídica e penalidades | Concluído |
| Motor de apuração, snapshot com hash e revisão por competência | Concluído |
| Tela de apuração e resultado por colaborador (`apuracao.php` + `apuracao_item.php`) | Concluído |
| Cards de custo e valor máximo por pilar na apuração | Concluído |
| Impressão e CSV da apuração (completo, resumo, lista e detalhe) | Concluído |
| Pontuação por pilar e ranking na página de resultados (coluna, ordenação e CSV) | Concluído |
| Meu Extrato do colaborador (`meu_extrato.php` + `lib/extrato.php`) | Concluído |
| Extratos da equipe para gestores (`extrato_equipe.php`) | Concluído |
| Edição de métricas (fonte, filtro e sentido) | Em desenvolvimento |
| Exceções (tela) | Backlog |
| Contestação, fechamento e pagamento | Backlog (F3–F5) |

### Apuração e resultados

A tela **Apuração e resultados** (`apuracao.php`) calcula a competência e grava
um snapshot em `gam_apuracao` / `gam_apuracao_item`. Cada cálculo gera uma nova
revisão; o histórico anterior é preservado.

- **Participantes:** motoristas e ajudantes ativos da empresa. Na primeira
  apuração, o módulo cria `gam_participante` automaticamente com adesão na
  vigência da versão. A etapa (1/2/3+) é calculada pela data de adesão.
- **NC automática:** antes de calcular, o módulo gera/atualiza a NC da empresa e
  competência. Usa **Pós-fechamento** para quem tem endosso e **Atualizado** para
  os demais. O checkbox **Atualizar antes de calcular** vem marcado; desmarque
  para reaproveitar a NC já existente.
- **Conquista:** `100% · bateu a meta` quando todos os pilares ficam em 100%;
  `Parcial` quando há faixa intermediária; `Zero` quando o total é R$ 0;
  `Prévia` quando a NC ainda é a versão atualizada (pré-fechamento);
  `Pendente` quando falta dado de fonte ou o arquivo de NC não corresponde ao funcionário.
- **Pendente não paga:** se a geração automática da NC falhar, o Pilar 3 fica
  pendente e entra como R$ 0 no snapshot. Nesse caso, verifique o painel de NC e
  clique em **Recalcular**. Se a NC estiver no modo **Atualizado**, o Pilar 3
  aparece como **Prévia** e o valor é exibido, mas o número oficial só sai com o
  **Pós-fechamento**.
- **Custo por pilar:** a tela soma os valores conquistados por pilar na
  competência e mostra o total pago no snapshot. Também mostra a distribuição:
  quantos ficaram em 100%, parciais, zerados, pendentes e, quando houver, quantos
  estão em prévia. Se a soma dos pilares superar o teto do programa, o cartão
  indica que o total foi limitado.
- **Valor máximo por pilar:** a tela mostra o teto por colaborador, o máximo da
  equipe (teto × colaboradores elegíveis), o valor pago e o percentual utilizado.
  O cartão final mostra o total do programa. O bloco de KPIs, custos e valores
  máximos pode ser recolhido/expandido pelo botão no topo; na impressão ele sai
  sempre expandido.
- **Drill-down:** `apuracao_item.php` mostra cada pilar, métrica, valor medido,
  faixa, percentual, valor e explicação do cálculo. O valor do pilar é pago
  **uma única vez**; as métricas são critérios cumulativos e não valores
  somados por métrica.
- **Prévia:** quando algum colaborador está usando a NC atualizada, a tela lista
  os nomes e matrículas e mostra o caminho para oficializar: endossar o espelho,
  gerar a NC Pós-fechamento e recalcular.

> **Tenants sem `user`/`usuario_perfil`:** o relatório de NC usa um fallback por
> funcionários ativos da empresa e ignora os filtros de usuário/perfil. Nesse
> caso, o Pilar 1 não consegue excluir autoajuste e registra
> `exclusao_autoajuste=false` na evidência.

**Fontes usadas:**

| Métrica | Fonte |
|---|---|
| Ajustes puníveis | Tabela `ponto` + `motivo.moti_tx_advertencia='sim'`, excluindo ajuste feito pelo próprio colaborador |
| Documentos não assinados | `solicitacoes_assinatura` + `assinantes` + `documento_funcionario` / `tipos_documentos`; avalia a assinatura de cada signatário individualmente e o backlog pendente até o fim da competência |
| Faltas injustificadas | JSON da NC jurídica (`falta - faltaJustificada`), priorizando `endossado` e usando `nao_endossado` como prévia |
| Advertências formais | `gam_penalidade` ativa, tipos `advertencia_escrita` e `suspensao` |

### Pontuação e ranking

A pontuação é **adicional** ao prêmio em dinheiro: o valor em reais continua
calculado e pago exatamente como antes.

- **Pontos por pilar:** cada pilar tem um campo **Pontos máximos** (1 a 100),
  configurável em **Pilares e pesos**. Os pontos do pilar são proporcionais ao
  percentual conquistado (`pontosMax × percentual`), então conquistas parciais
  também geram pontos proporcionais.
- **Template:** a estrutura padrão de 3 pilares sugere 50/30/20 pontos, mas o
  gestor pode alterar livremente; não é obrigatório somar 100.
- **Snapshot:** os pontos por pilar, o total do colaborador (`pontosTotal`),
  o máximo possível (`pontosMaxTotal`) e a coluna `gai_nb_pontosTotal` entram no
  cálculo, no JSON e no hash do snapshot. Versões publicadas continuam imutáveis.
- **Ranking na página de resultados:** fica em `apuracao.php`, sem tela própria.
  A lista traz as colunas **Ranking** e **Pontos** e abre ordenada do melhor para
  o pior (ranking crescente). Clicar em **Ranking** alterna 1→último e
  último→1; clicar em **Funcionário** alterna A–Z e Z–A.
- **Filtros:** busca por nome/matrícula, cargo e situação (100%, parcial, zero,
  prévia, pendente). Os filtros e a ordenação escolhidos são preservados na
  navegação e na impressão/CSV. A posição no ranking é sempre calculada sobre a
  lista completa; o filtro não renumera o ranking.
- **Critérios:** ordena por pontos totais; desempate por **menor quantidade de
  ajustes**, depois valor líquido, quantidade de pilares em 100% e, por fim,
  pelo nome. Documentos com mesma pontuação, ajustes, valor e pilares em 100%
  compartilham a mesma posição (ranking de competição). Itens de apurações
  antigas, sem pontos no snapshot, aparecem com “—” e vão para o fim; recalcule
  a apuração para gerá-los.
- **Visibilidade do colaborador:** o ranking completo e a posição são exclusivos
  da gestão. Em **Meu Extrato** o colaborador vê apenas os próprios pontos
  (total, por pilar e no histórico), sem posição.

### Impressão e exportação da apuração

A tela de resultado (`apuracao.php?id=...`) tem opções de impressão e exportação:

- **Completo:** resumo, custo por pilar, alertas e lista de colaboradores;
- **Resumo:** somente KPIs, custo por pilar, alertas e hash;
- **Lista:** somente a tabela de colaboradores (com Ranking, Pontos e pilares);
- **CSV:** lista completa para Excel/planilha, respeitando os filtros atuais e
  incluindo as colunas de Ranking e Pontos.

A lista respeita os filtros de busca, cargo e situação, a ordenação atual e o
cabeçalho de impressão mostra o filtro aplicado. A impressão é configurada para
A4 paisagem, sem rolagem lateral, para caber todas as colunas da tabela; as
larguras das colunas são fixadas na impressão e os cabeçalhos se repetem a cada
página.

Os modos de impressão usam:

```text
apuracao.php?id=6&print=completo
apuracao.php?id=6&print=resumo
apuracao.php?id=6&print=lista
apuracao.php?id=6&export=csv
```

Cada modo de impressão:

- abre uma visualização de impressão e dispara o diálogo de impressão;
- esconde formulário de cálculo, filtros, histórico e botões;
- mostra cabeçalho com empresa, programa, versão, competência, revisão,
  data/hora e usuário;
- mostra rodapé com hash do snapshot, hash da regra e revisão;
- repete o cabeçalho da tabela em cada página.

No drill-down (`apuracao_item.php`), o botão **Imprimir detalhe** gera o relatório
individual com pilares, métricas, explicação do cálculo e código de conferência.

### Meu Extrato do colaborador

A tela **Ponto → Meu Extrato** (`meu_extrato.php`) mostra ao próprio colaborador
como o prêmio do mês foi calculado. Na visão pessoal, ela usa sempre a entidade
vinculada à sessão (`user_nb_entidade`) e ignora qualquer colaborador informado
por parâmetro. Na visão do gestor, o seletor só aceita colaboradores da empresa
do usuário.

O extrato lê o snapshot da apuração e mostra:

- valor conquistado e teto do programa;
- pontos conquistados no mês e pontos por pilar (sem posição ou ranking);
- quantos pilares ficaram em 100%;
- valor, percentual e faixa de cada pilar;
- cada métrica com o resultado medido, a faixa e a conquista;
- quanto falta para a próxima faixa do pilar limitante;
- status do mês: **Calculado**, **Prévia**, **Oficial** ou **Pago**;
- histórico das últimas 12 competências;
- hash do snapshot e da regra para conferência.

Regras de visibilidade:

- só aparecem apurações de **programas ativos ou arquivados** com **versão publicada**;
- rascunhos, simulações e revisões substituídas não aparecem;
- se o item estiver em **Prévia**, o valor é exibido com aviso de que só será
  oficial depois do endosso e do novo cálculo;
- se o item estiver **Pendente**, o pilar entra como R$ 0 até a regularização.

O acesso é liberado automaticamente para os perfis que já acessam o
**Registro de Ponto** (`/batida_ponto.php`). Novos perfis podem ser liberados em
**Cadastros → Perfil de Acesso** pelo caminho `/gamificacao/meu_extrato.php`.

#### Visão do gestor (Extratos da equipe)

A tela **Painel → Extratos da equipe** (`extrato_equipe.php`) usa o mesmo extrato,
mas permite ao gestor escolher um colaborador da empresa. Ela é liberada por uma
permissão própria e configurável:

- **Super Administrador** e usuários com nível **Administrador** têm acesso
  irrestrito, como em qualquer página do sistema;
- os demais perfis recebem a permissão em **Cadastros → Perfil de Acesso** pelo
  caminho `/gamificacao/extrato_equipe.php`;
- por padrão, os perfis de **ADM/Gestão** já nascem com essa permissão marcada e
  o administrador pode desmarcar quando quiser;
- o gestor sem vínculo de colaborador consegue abrir a página e escolher alguém
  da empresa, em vez de ver a mensagem “usuário sem vínculo”;
- a opção **Mostrar todos** exibe um resumo (colaboradores, valor total,
  100% em todos e prévias/pendentes) e um grid com todos os colaboradores da
  empresa, com valor, status, pilares em 100% e a competência mais recente de
  cada um;
- o filtro **Empresas** lista as empresas ativas com colaboradores e permite
  escolher quais aparecem no grid e no seletor de colaboradores. Para gestores,
  a empresa é fixa; para administradores, é possível marcar uma ou várias;
- o grid mostra apenas colaboradores com apuração de **programa ativo ou
  arquivado** e **versão publicada**. Uma empresa com programa em rascunho
  aparece no filtro, mas fica sem resultado até a publicação;
- clique em um cartão do grid para abrir o extrato completo do colaborador;
- **Meu Extrato** e **Extratos da equipe** aparecem separados na matriz de
  permissões: um é pessoal, o outro é de gestão.

### Como testar o que já existe

1. Confirme `GAMIFICACAO_ENABLED=1` no `.env` do tenant.
2. Entre como administrador ou super administrador.
3. Abra **Painel → Gamificação**.
4. Crie um programa e uma versão; a versão já nasce com a estrutura padrão de 3 pilares (ou cópia da versão anterior).
5. Abra **Pilares e pesos** e altere um peso para ver a validação de 100%.
6. Abra **Faixas de pontuação**, edite o “Até” e o “%” e teste o botão
   **Aplicar exemplo de 5 faixas** (0–10, 11–50, 51–100, 101–200, 201+).
   Teste também **Carregar este grupo** em outra etapa e **Excluir este grupo**.
7. No **Pilar 3**, use **Registrar advertências** para cadastrar uma ocorrência,
   confira a contagem na lista e teste **Cancelar** e **Reativar**. A faixa padrão
   é 0 = 100% e 1+ = 0%, mas pode ser editada como nos demais pilares. Só
   advertência escrita e suspensão contam; a verbal fica no histórico.
8. Abra **Apuração e resultados**, escolha versão, empresa e competência e clique
   em **Calcular resultado**. A tela mostra quem bateu 100%, quem ficou parcial,
   quem zerou e quem está pendente. O drill-down mostra cada pilar e métrica.
9. Para publicar, com a flag de quatro olhos desligada, o mesmo usuário pode
   publicar. Com `GAMIFICACAO_QUATRO_OLHOS=1`, a publicação exige uma pessoa
   diferente do criador.
10. Entre com um usuário de colaborador que tenha o perfil de **Registro de
    Ponto** e abra **Ponto → Meu Extrato**. A tela mostra o valor, os pilares,
    a próxima faixa e o histórico. Ela só aparece para usuários vinculados a um
    colaborador (`user_nb_entidade`).
11. Entre com um usuário de gestão (ADM/Gestão) e abra **Painel → Extratos da
    equipe**. Escolha **Mostrar todos** para ver o grid com todos os
    colaboradores, ou selecione um nome para abrir o extrato individual. Para
    administradores, o filtro **Empresas** permite marcar quais empresas
    aparecem no grid. Essa permissão é configurável em
    **Cadastros → Perfil de Acesso**.

> **Observação:** a navegação interna usa `gam_acao`, não `acao`. O parâmetro
> `acao` é reservado pelo dispatcher global do TechPS e executa funções PHP.

### Dicionário de campos

#### Programa

| Campo | O que significa | Entra no cálculo? |
|---|---|---|
| **Nome** | Identificação do programa. | Não. |
| **Empresa** | Empresa dona do programa. `Global` vale para todas. | Sim: define quais colaboradores entram. |
| **Status** | Rascunho, ativo ou arquivado. | Indireto: só programa ativo/publicado deve apurar. |
| **Valor máximo** | Teto total por colaborador/mês. No modelo padrão, R$ 200,00. | Sim: o total nunca passa disso. |
| **Rubrica** | Código do provento na folha (ex.: `PRM001`). | Não: só vai para o lote de pagamento. |
| **Centro de custo** | Rateio contábil do prêmio. | Não: só vai para o lote. |
| **Descrição** | Observações e objetivo do programa. | Não. |

#### Versão

| Campo | O que significa | Entra no cálculo? |
|---|---|---|
| **Número / rótulo** | Identificação da versão (v1, v2, “Versão 2027”). | Não. |
| **Vigência início/fim** | Período em que a regra vale. | Sim: o motor escolhe a versão publicada que cobre a competência. |
| **Status** | Rascunho → em simulação → aprovada → publicada → arquivada. | Sim: só versão `publicada` apura. |
| **Hash da regra** | Impressão digital SHA-256 da configuração publicada. | Não: serve para provar qual regra gerou o resultado. |
| **Criador / aprovador / publicador** | Quem fez cada etapa. | Não: é controle de quatro olhos e auditoria. |

#### Pilar

| Campo | O que significa | Entra no cálculo? |
|---|---|---|
| **Código** | Identificador único dentro da versão (ex.: `autonomia`). | Não: é a chave. |
| **Nome / descrição** | Texto exibido ao gestor e ao colaborador. | Não. |
| **Peso (%)** | Fatia do prêmio. No modelo padrão: 50%, 30% e 20%. | Indireto: valida a composição. O pagamento usa o **teto** do pilar, que no template é `peso × teto do programa`. |
| **Teto (R$)** | Valor máximo que o pilar pode pagar. Ex.: R$ 100, R$ 60, R$ 40. | Sim: `valor do pilar = teto × percentual da faixa`. |
| **Piso (R$)** | Valor mínimo do pilar, mesmo com desempenho ruim. Normalmente R$ 0. | Sim: o resultado é limitado entre piso e teto. |
| **Obrigatório** | Campo informativo no modelo de 3 blocos. Os pilares são independentes: falha em um desconta apenas o pilar. | Não. |
| **Ordem** | Ordem de exibição. | Não. |
| **Status** | Ativo ou inativo. | Sim: pilar inativo não entra na soma dos pesos nem no cálculo. |

> **Regra prática:** mantenha `teto do pilar = peso × teto do programa`. O template
> já cria assim: 50% × R$ 200 = R$ 100; 30% × R$ 200 = R$ 60; 20% × R$ 200 = R$ 40.
> Se mudar o peso, ajuste o teto na mesma proporção.

#### Métrica

| Campo | O que significa | Entra no cálculo? |
|---|---|---|
| **Código / nome** | Identificação da métrica (ex.: `ajustes_puniveis`). | Não. |
| **Tipo** | Contagem, booleano, percentual ou tempo. | Sim: define como o valor é lido e agregado. |
| **Fonte** | De onde vem o dado: `ajustes`, `nc_juridica`, `assinatura`, `penalidade`. | Sim. |
| **Campo fonte** | Indicador específico: `ajustes_total`, `falta_injustificada`, `advertencias`, `nao_assinados`. O recorte de espera/descanso não é métrica configurável; aparece apenas no extrato como diagnóstico. | Sim. |
| **Agregação** | Como resumir o período: soma, contagem, mínimo, máximo. | Sim. |
| **Sentido** | `menor_melhor` (menos ajustes/faltas) ou `maior_melhor` (cumpriu/não cumpriu). | Sim: orienta a leitura e as faixas. |
| **Filtro (JSON)** | Restringe a fonte. Ex.: `{"advertencia":"sim"}` conta só motivo punível; `{"status":"ativo","tipos":["advertencia_escrita","suspensao"]}` conta só advertências formais ativas. | Sim. |
| **Peso interno** | Usado quando o pilar tem várias métricas e o modo é média ponderada. | Sim, apenas no modo `média`. |
| **Obrigatória** | Se a métrica precisa passar para o pilar pagar. | Sim no modo `todas`. |
| **Modo** | `todas` = todas as métricas precisam passar (pilar = menor percentual); `média` = média ponderada. | Sim. |
| **Status** | Ativo ou inativo. O recorte de espera/descanso não é uma métrica configurável. | Sim: inativo não calcula. |

**Como a métrica vira número:** o motor lê a fonte, aplica o filtro, desconta
exceções aprovadas e produz um **valor medido** por colaborador e competência.
Exemplos:
- `ajustes_puniveis` = quantidade de INS/EXC com `moti_tx_advertencia='sim'` menos exceções.
- `faltas_injustificadas` = `falta - faltaJustificada` da NC jurídica.
- `advertencias_formais` = registros ativos de `gam_penalidade` na competência, somente advertência escrita e suspensão.
- `documentos_nao_assinados` = quantidade de documentos vinculados ao colaborador no módulo de assinatura que não estavam com assinatura concluída até o fim da competência (inclui pendências de multiassinatura e documentos pendentes de tipos que exigem assinatura).

#### Documentos do Pilar 2

O Pilar 2 **não tem cadastro de documentos**. Ele lê os documentos vinculados ao
colaborador no módulo de assinatura, independentemente do tipo (termo,
regulamento, comunicado, notificação etc.). Conta como não assinado o documento
que não esteja com a assinatura concluída até o fim da competência.

Regras de vínculo e conclusão:

- **Vínculo com o funcionário:** é signatário da solicitação
  (`assinantes.enti_nb_id`, com fallback de CPF e de e-mail único quando o
  signatário não tem entidade vinculada), dono da solicitação
  (`solicitacoes_assinatura.enti_nb_id`) ou documento salvo na pasta do
  funcionário (`documento_funcionario`) correspondente ao arquivo solicitado.
- **Multiassinatura:** cada signatário é avaliado pela **própria assinatura**.
  Se o documento tem 3 pessoas para assinar e 2 já assinaram, os 2 que
  assinaram ficam OK; somente quem ainda está pendente conta como documento não
  assinado. A data da assinatura é comparada com o fim da competência:
  assinatura posterior ao corte conta como pendente para aquele signatário.
  Quando o colaborador está vinculado apenas como dono/documento (sem ser
  signatário), o documento só fica OK quando todos os signatários concluíram.
- **Documentos do funcionário pendentes:** registros de `documento_funcionario`
  ainda não assinados (`docu_tx_assinado='nao'`) de tipos que exigem assinatura
  (`tipos_documentos.tipo_tx_assinatura='sim'`) também contam, mesmo quando não
  há uma solicitação registrada. Documentos sem exigência de assinatura (CNH,
  atestado médico, holerite etc.) não entram.
- **Deduplicação:** o mesmo documento presente tanto na solicitação quanto na
  pasta do funcionário é contado uma única vez.
- **Cancelados:** solicitações canceladas não contam como pendentes.
- **Backlog:** documento antigo ainda pendente continua contando. Se o
  documento for assinado depois, ele conta como pendente na competência do
  corte e deixa de contar nas competências seguintes.

> **Atenção à configuração da versão:** a contagem de documentos pendentes só
> reduz o valor/percentual do Pilar 2 se a versão tiver as faixas configuradas
> em **Faixas de pontuação** (ex.: 0 = 100%, 1–10 = 70%, 11–20 = 50%, 21+ = 0%).
> Versões publicadas são imutáveis; para alterar faixas, crie uma nova versão.

#### Advertências e suspensões do Pilar 3

O Pilar 3 tem duas métricas: **faltas injustificadas** e **advertências formais**.
As advertências são registradas na tela **Advertências e suspensões**
(`penalidades.php`), que mantém o histórico e alimenta a contagem:

| Campo | O que significa |
|---|---|
| **Funcionário** | Colaborador que recebeu a medida. |
| **Competência** | Mês em que a ocorrência é contabilizada no prêmio. |
| **Tipo** | Advertência verbal (histórico), advertência escrita (conta) ou suspensão (conta). |
| **Descrição** | Motivo, fato ocorrido, data e providências. |
| **Evidência** | Link ou referência objetiva para auditoria (opcional). |
| **Status** | `Ativo` conta no Pilar 3; `Cancelado` mantém o histórico e não conta. |

O registro ativo é somado por funcionário e competência. **Somente advertência
escrita e suspensão contam como advertência formal**; a advertência verbal fica
registrada para histórico e não desconta o prêmio. As faixas do Pilar 3 são
editáveis como nos Pilares 1 e 2: o padrão é **0 = 100%** e **1 ou mais = 0%**,
podendo o gestor criar faixas graduadas (até 5). Cancelar um registro não apaga o
dado; a alteração fica na trilha de auditoria.

#### Régua (faixa)

| Campo | O que significa | Entra no cálculo? |
|---|---|---|
| **Cargo** | Motorista, Ajudante ou todos. | Sim: escolhe a régua do cargo. |
| **Etapa início/fim** | Mês do programa: 1, 2 ou 3+ (padrão). | Sim: escolhe a régua da etapa do participante. |
| **Nome / cor** | Ouro, Prata, Bronze ou Conforme/Não conforme. | Não: é visual. |
| **Ordem** | Ordem de exibição e desempate. | Sim se houver sobreposição; o ideal é não haver. |
| **Limite inferior/superior** | Faixa do valor medido. Superior vazio = infinito. Ex.: Ouro 0–80; Prata 81–130; Bronze 131–∞. | Sim: é o que define a faixa. |
| **Percentual (%)** | Quanto do teto do pilar a faixa paga. Ex.: 100%, 50%, 0%. | Sim: `valor do pilar = teto × percentual`. |
| **Valor fixo (R$)** | Se preenchido, paga um valor fixo em vez do percentual. | Sim: substitui o percentual. |
| **Tipo de limite** | Absoluto ou percentual da meta (evolução futura). | Sim, quando usado. |

**Exemplo:** teto do pilar = R$ 100; valor medido = 12 ajustes; régua Ouro (0–80)
= 100% → paga R$ 100. Se o valor fosse 100, cairia na Prata (81–130) = 50% → paga R$ 50.

**Editor de faixas:** o gestor informa apenas o **“Até”** e o **“%”**. O sistema
calcula o **“De”** da próxima faixa como `Até anterior + 1`. A última faixa fica
sem “Até” e representa “acima de...”. O máximo é **5 faixas**. O botão
**Aplicar exemplo de 5 faixas** preenche 0–10 / 11–50 / 51–100 / 101–200 / 201+,
com 100% / 60% / 30% / 10% / 0%.

**Grupos (cargo + etapa):** o template cria Motorista 1, Motorista 2,
Motorista 3+ e Ajudante 1+. “1+” vale para todos os meses; “3+” vale do mês 3 em
diante. Para **adicionar**, escolha cargo/etapa e salve a sugestão; para
**excluir**, use **Excluir este grupo**. O sistema impede grupos com etapas
sobrepostas no mesmo cargo (ex.: Ajudante 1+ e Ajudante 2 ao mesmo tempo). Se um
cargo/etapa ficar sem grupo, ele não terá regra para aquela métrica.

#### Meta

A meta **não é uma tabela separada** e não precisa ser preenchida duas vezes. Ela é
**derivada da faixa de 100% (Ouro)** e sincronizada na tabela `gam_meta`:

| Campo | O que significa | Como é definido |
|---|---|---|
| **Cargo** | Público da meta. | Vem do grupo (Motorista/Ajudante/todos). |
| **Etapa** | Mês do programa: 1, 2, 3+ ou 1+. | Vem do grupo. |
| **Escopo** | Empresa, operação, setor ou colaborador. No MVP, empresa. | `empresa`. |
| **Valor da meta** | Alvo do indicador. Ex.: 80, 40, 15, 50 ou 6. | Limite superior da faixa de 100% (`menor_melhor`); limite inferior da faixa de 100% (`maior_melhor`/binária). |
| **Unidade** | Ajustes, ocorrências ou cumprido. | Derivada do tipo da métrica. |

> **Meta x régua:** a régua paga; a meta é a referência exibida no cabeçalho do
> grupo (“Meta Ouro: 50 ajustes”). Se você mudar a faixa Ouro, a meta é atualizada
> automaticamente. Excluir o grupo também remove a meta correspondente.

#### Campos calculados (saída)

| Campo | O que é | Fórmula |
|---|---|---|
| **Valor medido** | Número extraído da fonte para o colaborador/competência. | Ex.: contagem de ajustes puníveis. |
| **Faixa** | Régua em que o valor medido caiu. | Ouro/Prata/Bronze/Conforme. |
| **Percentual de conquista** | Percentual da faixa. | 100%, 50% ou 0% (ou valor fixo). |
| **Valor do pilar** | Quanto o pilar paga. | `teto × percentual`, limitado entre piso e teto. |
| **Valor bruto** | Soma dos pilares. | `Σ valor dos pilares`. |
| **Valor líquido** | Quanto será pago. | `min(valor bruto, teto do programa)`. |
| **Hash do snapshot** | Prova do cálculo. | SHA-256 da regra + itens + competência. |

#### Como o motor calcula

1. Usa a **versão escolhida**; se estiver em rascunho/simulação, o resultado é uma prévia.
2. Seleciona os **participantes** e a **etapa** de cada um (1/2/3+).
3. Lê as **métricas** de cada pilar e aplica filtro, recorte e exceções aprovadas.
4. Para cada métrica, encontra a **régua** do cargo/etapa que contém o valor medido.
5. Converte a régua em **percentual de conquista** (ou valor fixo).
6. Se o pilar tem várias métricas, aplica `todas` (menor percentual) ou `média`.
7. Calcula `valor do pilar = teto × percentual`, limitado por piso e teto.
8. Soma os pilares e aplica o **teto do programa**.
9. Grava o **snapshot** com o detalhe por pilar/métrica e o hash.

> **Hoje:** o motor já lê as fontes, aplica as réguas e grava o snapshot
> (`gam_apuracao` / `gam_apuracao_item`) com hash. As telas `apuracao.php` e
> `apuracao_item.php` mostram o resultado. Quando a NC jurídica ainda não foi
> gerada para a competência, o Pilar 3 fica pendente e o valor não é pago até o
> recálculo.

## Estrutura do módulo

**Implementados hoje:** `index.php`, `programas.php`, `programa.php`, `versao.php`,
`pilares.php`, `reguas.php`, `penalidades.php`, `apuracao.php`, `apuracao_item.php`,
`meu_extrato.php`, `extrato_equipe.php`, `schema.php`, `bootstrap.php`,
`lib/helpers.php`, `lib/auditoria.php`, `lib/templates.php`, `lib/regras.php`,
`lib/fontes.php`, `lib/motor.php`, `lib/extrato.php`, `assets/gamificacao.css` e
`assets/gamificacao.js`.
**Previstos:** os demais arquivos da árvore abaixo.

```text
gamificacao/
├── index.php, programas.php, programa.php, versao.php
├── pilares.php, metricas.php, reguas.php, metas.php
├── excecoes.php
├── apuracao.php, apuracao_item.php, simulador.php
├── ranking.php, contestacoes.php, fechamento.php, pagamentos.php
├── meu_extrato.php, extrato_equipe.php, relatorios.php
├── schema.php
├── bootstrap.php
├── lib/          # helpers, segurança, auditoria, fontes, motor, snapshot...
└── assets/       # css e js do módulo
```

## Acesso

- Menu: **Painel → Gamificação** (gestão).
- **Advertências e suspensões** em `penalidades.php`, acessível pelo Pilar 3, pelas faixas ou pelo dashboard.
- **Apuração e resultados** em `apuracao.php`, acessível pelo dashboard, pela versão ou pelo programa.
- **Ponto → Meu Extrato** em `meu_extrato.php`, para o colaborador ver o próprio resultado.
- **Painel → Extratos da equipe** em `extrato_equipe.php`, para gestores/admins escolherem um colaborador e ver o mesmo extrato.
- Permissão de gestão: `verificaPermissao('/gamificacao/index.php')`. Permissão do colaborador: `/gamificacao/meu_extrato.php`. Permissão da equipe: `/gamificacao/extrato_equipe.php`.
- Flag por tenant: `GAMIFICACAO_ENABLED=1`.
- Quatro olhos opcional: `GAMIFICACAO_QUATRO_OLHOS=1` (padrão `0`, desligado).
- Super Administrador entra por padrão.

## Próximo passo

**Concluído em 11/12/2026:** Meu Extrato do colaborador e a visão de gestão em `extrato_equipe.php`.

Continuar a apuração e a gestão de resultados:

1. **Gerar o relatório de NC jurídica** da competência e clicar em **Recalcular** para tirar o Pilar 3 de “pendente” (card 013).
2. **Dashboard do programa** com indicadores, distribuição por faixa e evolução (card 018).
3. **Ranking e acompanhamento semanal** (card 020) e **contestações** (card 021).
4. **Exceções** (card 012) e **edição de métricas** (parte restante do card 009).
5. **Fechamento, pagamento e relatórios** (F5/F6).
6. **Notificações e regulamento com aceite** (cards 024 e 025).
