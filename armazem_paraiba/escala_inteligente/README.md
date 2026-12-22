# Escala Inteligente

Módulo novo de **dimensionamento e sugestão de escala** para operações de
diversos segmentos. Ele é uma ferramenta de apoio à decisão: **não altera**
`parametro`, `escala`, `escala_dia`, ponto ou folha.

## Acesso

- Menu: **Painel → Escala Inteligente**
- URL: `/braso/armazem_paraiba/escala_inteligente/index.php`
- Permissão: `verificaPermissao('/escala_inteligente/index.php')`.
  Administrador/Super Administrador entram por padrão. Para outros perfis,
  libere o item **Escala Inteligente** em **Cadastros → Perfil de Acesso**.

## O que o gestor faz

1. Cria um cenário (empresa, período, jornada, CCT, absenteísmo).
2. Ajusta o horário de funcionamento (incluindo 24h). Esse horário é uma
   restrição obrigatória: os turnos gerados — e também a escala mensal —
   precisam caber na janela de funcionamento da operação e, quando houver,
   no horário próprio da função. Demandas em horários fechados são ignoradas.
3. Cadastra as funções da operação:
   - Atendimento
   - Operação
   - Apoio
   - Vendas
   - Gestão
   Cada função tem **postos de trabalho**, **pessoas desejadas**,
   **almoço/intervalo**, custo/hora, encargos, adicionais e padrões permitidos.
   A lista de **Função** vem da Ocupação do cadastro de funcionário; o
   **Tipo** vem do Cargo cadastrado. A base de cobertura é calculada pelo
   sistema.
4. Informa a demanda por faixa de horário (opcional):
   - **Pessoas:** quantidade exata na faixa; prevalece sobre a base.
   - Linha toda em 0 fica **livre** e usa a maior demanda do dia.
   - Fora das faixas, vale a base de Postos/Pessoas; sem base nem faixa, o
     sistema aplica o mínimo automático.
5. Escolhe os padrões permitidos por função: 5x2, 12x36 e 6x1 legado.
6. Gera a proposta e vê:
   - headcount base + reserva;
   - cobertura por bloco de 3h;
   - escala nominal com nomes fictícios, horários e folgas;
   - custo mensal estimado;
   - alertas legais.
   A escala nominal é apenas visualização; os nomes não são funcionários reais.
7. Na aba **Escala mensal**, confere a grade do mês com nomes reais (se a
   integração estiver ligada), férias, abonos, domingos, feriados e impressão.
   Também pode ligar o modo **Todo o cadastro em 5x2**, que não precisa de
   proposta e usa todos os setores (incluindo motoristas).

O botão **Criar exemplo 24h** monta um cenário completo para demonstração,
com base 42h e acordo ilustrativo para 8h24.

## Legendas e ajudas na tela

O módulo foi pensado para quem nunca viu um sistema de dimensionamento:

- **Glossário** no topo de cada tela, com a explicação de todos os termos.
- **Ajuda abaixo dos campos** (texto pequeno em cinza) explicando para que serve.
- **Legenda rápida** acima das tabelas e dos resultados, com o significado das colunas.
- **Blocos “O que significa cada coluna?” / “Como preencher”** expansíveis.
- **Títulos (tooltips)** ao passar o mouse nos cabeçalhos, botões e células da escala.
- **Campos de horário** com máscara automática: digite `8` e aparece `08:`; digite `830` e aparece `08:30`. Ao sair do campo, `08:` vira `08:00`.

## Impressão / PDF

O botão **Imprimir** usa a impressão do navegador em **A4 paisagem**:

- oculta navegação, botões, abas, glossário e ajudas recolhidas;
- remove a rolagem horizontal para a escala caber inteira na página;
- repete o cabeçalho da tabela quando a escala continua na página seguinte;
- mantém resumo, escala, alertas e método em blocos legíveis, sem cortar
  colunas como Sábado, Folgas ou Domingos.

## Integração com o cadastro

Na aba **Operação**, em **Origem dos funcionários**, existem dois modos
mutuamente exclusivos para a escala mensal.

### Modo 1: Todo o cadastro em 5x2

- Usa **todos os funcionários ativos da empresa**, de todos os setores.
- **Motoristas entram no mesmo fluxo** dos demais funcionários (jornada prevista/turno do cadastro ou padrão 5x2).
- **Não cria fictícios** e **não aumenta nem diminui** a quantidade de pessoas:
  usa exatamente quem está cadastrado.
- Adapta cada pessoa para **5x2** (5 dias de trabalho e 2 folgas por semana).
- Preserva o horário de início e o intervalo já cadastrado. Se o funcionário
  não tiver horário no parâmetro/escala, usa um horário padrão 5x2.
- O horário de cada pessoa respeita o **funcionamento da operação**: se o
  horário cadastrado ou o turno padrão cair fora da janela (ex.: noturno
  23:00–08:00 numa operação 05:00–22:00), o turno é deslocado para dentro da
  janela preservando duração e intervalo.
- Com **base 42h + acordo para 8h24 ativo**, a jornada efetiva do cadastro é
  ajustada para **8h24/dia** a partir de 16/12/2026, mantendo o horário de
  início e o intervalo. Ex.: 08:00–17:24 com 1h de almoço = 8h24 efetivas.
- Dias anteriores ao início do cenário não entram na grade mensal.
- Dias em que a operação está fechada são folga obrigatória. As duas folgas
  do 5x2 são completadas com a preferência atual e depois balanceadas por
  setor/cargo; quem já tem 5x2 mantém as folgas atuais quando compatíveis.
- Não precisa de proposta semanal; a aba **Escala mensal** monta a grade
  diretamente do cadastro.
- Funcionárias mulheres continuam com a **folga quinzenal de domingo**
  (CLT art. 386), marcada com `FQ`.

### Modo 2: Integrar funcionários compatíveis na proposta

Este é o modo anterior, usado em conjunto com a proposta semanal.

- A comparação é feita por **Ocupação + Cargo**. Exemplo: uma função
  `Frentista` não usa um funcionário cadastrado como `Trocador de óleo`.
- Se a função foi cadastrada pela ocupação (`Funcionário`, `Motorista`), o
  sistema exige a ocupação e, quando informado, também o cargo.
- A escala mensal usa primeiro os funcionários reais compatíveis. Se a proposta
  sugeriu 10 pessoas e existem 8 compatíveis, entram os 8 nomes reais e 2
  fictícios.
- O horário de trabalho vem do parâmetro/escala do funcionário, quando existe
  e quando cabe no funcionamento da operação/função. Se ficar fora da janela,
  é deslocado para dentro dela mantendo duração e intervalo (a coluna Horário
  indica **ajustado ao funcionamento**). Os dias de trabalho seguem os padrões
  calculados na proposta.
- Férias e abonos ativos aparecem na grade mensal e não contam como trabalho.

Nada é gravado em `entidade`, `parametro`, `escala`, `escala_dia`, ponto ou
folha. A integração é somente leitura.

A aba **Escala mensal** mostra a grade completa do mês, com nomes, setor/cargo,
horário, **tempo de almoço/intervalo**, férias, abonos, domingos, feriados e
horas previstas. Os botões **Imprimir** e **CSV** ficam no topo da grade.

## Demo pública (sem login)

Existe uma demonstração pública para enviar a futuros clientes:

```text
/braso/armazem_paraiba/escala_inteligente/demo.php
```

- **Sem login**, com sessão própria.
- Até **2 funções**, com opções para diversas áreas (atendimento, caixa,
  vendas, estoque, gestão, cozinha, limpeza, serviços etc.).
- A quantidade informada é **simultânea**: quantas pessoas precisam estar
  trabalhando ao mesmo tempo naquela função. O total de pessoas da escala é
  calculado depois, considerando folgas e turnos.
- A **simulação padrão** já vem com **1 pessoa em cada função**; basta manter
  esse valor e gerar o resultado.
- Gera **5x2** e **12x36** lado a lado.
- A demo usa premissas ilustrativas de **base 42h + acordo para 8h24**, por
  isso o 5x2 aparece em 8h24/dia. Não representa uma CCT real.
- Mostra resultado completo na tela: pessoas, cobertura e escala semanal
  fictícia.
- Não exibe custo mensal nem alertas de regime na demo.
- Usa apenas os dados digitados no formulário. **Não lê empresa, funcionários,
  escalas ou ponto reais.**
- O resultado na tela tem watermark de simulação.
- O **PDF** é liberado após um pré-cadastro com **nome, empresa, e-mail e
  telefone**.
- O mesmo cadastro convida o visitante para uma **simulação completa e real**;
  a TechPS entra em contato pelo telefone/e-mail informado.
- O PDF abre a página `demo_pdf.php`, com token e watermark, para o navegador
  salvar como PDF.
- Leads ficam em `esci_demo_lead` com origem `demo_publico`.
- O cálculo é feito em memória por `lib/demo.php`; a única escrita no banco é o
  lead.

## Estrutura

```text
escala_inteligente/
  index.php          lista/criação de cenários
  cenario.php        operação, funções, demanda, padrões, resultado e escala mensal
  schema.php         criação das tabelas esci_* e seeds
  demo.php           demo pública sem login
  demo_pdf.php       PDF/impressão do lead da demo
  lib/
    helpers.php      acesso a dados, defaults, utilidades
    engine.php       cálculo de demanda, candidatos e proposta
    integracao.php   funcionários do cadastro, horários e escala mensal
    demo.php         cálculo puro, validação e lead da demo
    demo_render.php  telas de resultado e formulário de lead
    render.php       escala nominal, escala mensal, turnos e validações
  assets/
    escala.css
    escala.js
    demo.css
    demo.js
```

## Tabelas

Todas com prefixo `esci_`:

- `esci_cenario`
- `esci_operacao_dia`
- `esci_funcao`
- `esci_demanda_faixa`
- `esci_padrao`
- `esci_proposta`
- `esci_proposta_turno`
- `esci_validacao`
- `esci_demo_lead`
- `esci_regra_legal`

A criação é idempotente (`CREATE TABLE IF NOT EXISTS`) e roda no primeiro acesso.
O item de menu também é criado se não existir.

## Como o cálculo funciona

### Presença × jornada efetiva

O horário do turno (ex.: 08:00–18:00) representa a **presença**. O campo
**Almoço/intervalo** é descontado para calcular a jornada efetiva:

```text
jornada efetiva = presença − almoço/intervalo
ex.: 08–18 (10h) − 2h = 8h efetivas
```

O custo e o limite semanal usam a jornada efetiva; a escala nominal usa a
presença. Essa distinção é o que permite representar corretamente o gerente
de 08–18 com 2h de almoço como um turno de 8h.

### Base da função e demanda

Buckets de 30 minutos (7 dias × 48 = 336).

A base de cada função segue esta ordem:

```text
Pessoas desejadas > Postos de trabalho > mínimo automático
```

- **Pessoas desejadas:** se maior que 0, é a base.
- **Postos:** se pessoas for 0, a base é 1 pessoa por posto.
- **0/0 operacional:** 1 pessoa em todo horário aberto; as faixas podem
  elevar ou reduzir.
- **0/0 gerência sem faixas:** 1 pessoa no horário administrativo (08–18, seg–sex).
- **0/0 gerência com faixas:** base 0; as faixas definem a janela e a
  necessidade.

A demanda detalhada é opcional. Fora das faixas vale a base da função; dentro
de uma faixa preenchida vale a **quantidade exata** informada:

```text
fora da faixa = base da função
dentro da faixa com valor > 0 = valor da faixa (para cima ou para baixo)
linha toda em 0 = faixa livre com a maior demanda do dia
```

Nunca soma base e faixa. Exemplos:

- 4 postos e 2 pessoas → base 2;
- 4 postos e 0 pessoas → base 4;
- base 2 e faixa 3 → 3 no horário da faixa, 2 nos demais;
- base 4 e faixa 1 → 1 no horário da faixa, 4 nos demais;
- três faixas livres em 0 e uma faixa com 3 → as três faixas livres recebem 3.

Pessoas/Postos valem para **todo o horário aberto da função**. Se a função tem
uma janela diferente da operação — por exemplo, operação 24h e gerente 08–18,
de segunda a sexta — use o bloco **Horário específico por função** na aba
Funções, informando horário e dias. A base e as faixas de demanda são
consideradas somente dentro dessa janela.

### Ignorar demanda detalhada

A flag **Ignorar demanda detalhada** vem marcada em cenários novos. Quando
ativa, o motor ignora as faixas existentes e usa somente a base de
Postos/Pessoas. Para voltar a usar as faixas de demanda, desmarque a flag e salve a demanda.

### FTE (cálculo interno) e reserva

```text
FTE nominal   = pessoas-hora por semana / jornada semanal
FTE ajustado  = pessoas-hora por semana / (jornada × (1 - absenteísmo))
reserva       = ceil(headcount_base × absenteísmo / (1 - absenteísmo))
```

O FTE é usado internamente para dimensionamento e comparação; não é exibido
como card na tela. O headcount final é o da escala + reserva.

### Otimização da escala

Quando a função permite mais de um padrão, o motor compara:

- solução só com 5x2;
- solução só com 12x36;
- solução só com 6x1;
- combinações mistas;
- alternativas de remoção e troca de turnos.

A escolha prioriza **cobrir 100% da demanda** e, depois, **o menor número de
pessoas**. Custo e sobrecobertura só desempatam. Um candidato 12x36 conta como
2 pessoas (equipe A/B), mesmo cobrindo 1 pessoa por horário.

### Padrões

- **5x2:** 5 dias de trabalho, 2 folgas (consecutivas ou não), turnos de 8h
  (40h) ou 8h24 (42h, somente com CCT/decisão judicial). A escala nominal
  mostra uma semana base e a coluna **Domingos (4 sem)** com o rodízio de
  folgas dominicais. Em operação 24/7 não é possível todos folgarem no mesmo
  domingo; o sistema mantém a cobertura e alterna as pessoas nas semanas
  seguintes. As folgas são distribuídas ao longo da semana para não concentrar
  todas nos mesmos dias e sobrecarregar os demais.
- **12x36:** equipe de 2 pessoas (A/B) cobre um turno de 12h todos os dias;
  média de 42h de presença por pessoa (35h efetivas com intervalo de 2h).
  Turnos que cruzam a meia-noite aparecem no dia de início: o turno de sábado
  18:00–06:00 cobre domingo 00:00–06:00, e o de domingo cobre segunda
  00:00–06:00. A grade mostra a semana 1; na semana 2 as equipes A/B se
  invertem.
- **6x1:** somente para diagnóstico em cenários que começam antes de
  16/12/2026; o motor não gera 6x1 depois dessa data.

### Horários dos turnos e funcionamento

O motor não usa horários fixos de início. Para cada função ele combina:

- abertura e fechamento efetivos de cada dia (operação ∩ horário próprio da
  função);
- a grade de referência de 2h em 2h;
- as transições das faixas de demanda (início e fim de cada faixa).

Depois descarta todo turno que não caiba inteiramente na janela efetiva em
todos os dias em que trabalha — inclusive turnos que cruzariam a meia-noite
para um dia fechado. Em operação 05:00–22:00, por exemplo, os turnos 5x2 e
12x36 ficam entre 05:00 e 22:00; horários como 23:00 e 00:00 só aparecem se a
operação estiver realmente aberta nesse horário. Na validação, um turno fora
da janela gera erro `CAND_FORA_OPERACAO`.

O motor escolhe os turnos por cobertura e custo. A escala é uma **sugestão
inicial**; o gestor pode ajustar demanda e padrões e gerar outra versão.

### Custo

Inclui:

- horas normais × custo/hora;
- encargos;
- adicional noturno (22h–05h);
- adicional de domingo/feriado;
- reserva de absenteísmo/férias.

É uma estimativa para comparação de cenários, não substitui a folha.

## Regras legais cobertas

O catálogo legal completo fica no banco (`esci_regra_legal`), mas não é exibido
na tela do cenário. O gestor vê apenas o resultado da validação em
**Resultado → Alertas da proposta**, com os rótulos **Erro**, **Atenção** e
**Informativo**.

- EC 141/2026: 5x2, 2 RSR, 42h a partir de 16/12/2026 e 40h a partir de
  16/12/2027.
- Base semanal única: **40h, 42h ou 44h**. 44h é legado até 15/12/2026;
  42h vale até 15/12/2027; 40h a partir de 16/12/2027.
- Com base **42h + acordo para 8h24 ativo**, os turnos 5x2 são gerados em
  **8h24/dia (42h/semana)**. Sem o acordo, o 5x2 fica em 8h/dia (40h).
- A base semanal vale para **5x2, 12x36 e 6x1**.
- 5x2: 40h em 5 dias de 8h; 42h em 5 dias de 8h24 somente com base legal
  (CCT/STF); 44h é legado e depende do regime compatível.
- 12x36 (CLT art. 59-A): média de 42h. Cabe no teto de 42h, mas não no de
  40h; por isso o 12x36 não é gerado quando a base é 40h e a proposta
  informa que o regime precisa de ajuste/negociação.
- 6x1 como regra em extinção.
- Intervalo intrajornada e descanso de 11h (referências de validação).
- Adicional noturno.
- CCT e acordo para 8h24 configuráveis na aba Operação. Com base 42h e acordo
  ativo, o 5x2 usa 8h24/dia. Se a função também permitir 12x36, o motor compara
  os dois regimes e escolhe o que melhor atende à demanda, principalmente quando
  há quantidades exatas por horário.

O catálogo `esci_regra_legal` é versionado por vigência. A validação final é do
RH/jurídico; o módulo não substitui parecer trabalhista.

## Testes manuais

1. Abrir o módulo e clicar em **Criar exemplo 24h**.
2. Conferir as abas Operação, Funções, Demanda e Padrões.
3. Clicar em **Gerar proposta**.
4. Verificar:
   - headcount e cobertura;
   - escala nominal com nomes fictícios, horários e folgas;
   - alertas.
5. Alterar uma função para permitir apenas 12x36 e gerar outra proposta.
6. Alterar a data para 2027 e verificar o alerta de 40h/12x36.

## Limitações atuais / próximos passos

- A otimização é gulosa + remoção de sobrecobertura, não um solver exato.
- A integração mensal compara ocupação/cargo e, como apoio, a classe funcional
  do módulo. Funções muito genéricas (sem cargo) podem exigir ajuste manual do
  cadastro.
- Se a janela de funcionamento for menor que a duração mínima de um regime
  permitido, o regime não gera turnos e a proposta aponta cobertura
  incompleta/erro para o gestor revisar o horário ou os padrões.
- A integração não publica a escala em `escala`/`parametro`; ela apenas monta a
  grade mensal para conferência e impressão.
- O catálogo tem 5x2, 12x36 e 6x1; 4x3 e ciclos customizados podem ser
  adicionados em `esci_padrao` + gerador.
- A demanda histórica (vendas/transações) ainda é manual; a próxima fase pode
  importar do ERP/PDV.
- A operação deve ser 24h ou no mesmo dia. Janelas que cruzam a meia-noite
  (ex.: 18h–02h) precisam ser divididas em duas faixas nesta versão.
- A publicação para `parametro`/`escala` não é feita automaticamente, por
  decisão de segurança.
