# Assinatura eletrônica por rubrica (desenho)

Data: 2026-09-25. Complementa `ESTUDO_ASSINATURA_APP.md`.

## Configuração
Cadastro de Empresa > campo **"Assinatura eletrônica"** (`empresa.empr_tx_tipoAssinatura`):
| Valor | Tela do link | Validação |
|---|---|---|
| `cpf_rg` (padrão) | Campos CPF e RG | CPF/RG conferidos com `entidade` |
| `rubrica` | Quadro para desenhar a rubrica (lápis + Limpar) | Rubrica obrigatória; CPF/RG do cadastro gravados na auditoria |
| `ambos` | CPF, RG e quadro de rubrica | Os dois |

A empresa do signatário é resolvida por `entidade.enti_nb_empresa` (depois `signatarios_externos.sign_nb_empresa`, `solicitacoes_assinatura.empresa_id`, matriz).
A coluna é criada automaticamente na primeira abertura do cadastro de empresa ou do link.

## Onde a rubrica aparece no PDF
- Somente na **página de comprovantes** (não no documento original).
- **Comprovante de assinatura** (páginas de auditoria no final): coluna própria à direita do card com a rubrica e, abaixo, nome completo, CPF e RG. O texto do card (hash, navegador) fica à esquerda sem sobrepor.
- A finalização ICP (`processar_finalizacao.php`) re-renderiza o PDF já carimbado, então a rubrica se mantém no documento final.

## Rubrica cadastrada no funcionário
Cadastro de Funcionário > seção "Foto e Rubrica" > campo **Rubrica (.png, .jpg, fundo branco)**. Fica em `entidade.enti_tx_rubrica` (arquivo em `arquivos/empresa/{emp}/motoristas/{matricula}/RUBRICA_{id}_{matricula}.*`), com botão "Excluir rubrica".
No link de assinatura (modo `rubrica` ou `ambos`), o quadro já abre com essa imagem (fundo branco convertido em transparente). O signatário pode manter, ou "Limpar" e desenhar; o botão "Usar rubrica do cadastro" recarrega a imagem. O carimbo usa o que estiver no quadro.

## Onde a rubrica fica gravada
- Arquivo PNG em `assinatura/rubricas/rubrica_{time}_{protocolo}.png`
- `assinantes.rubrica_path` e `assinantes.metadados` (`tipo_assinatura`, `rubrica_path`)
- No estado de auditoria dentro do PDF (`TECHPS_AUDIT_V1`), para os próximos signatários redesenharem o comprovante.

## Arquivos alterados
- `cadastro_empresa.php`: coluna, campo nas listas de salvar/carregar, combo no formulário (editável e somente leitura).
- `cadastro_funcionario.php`: coluna `enti_tx_rubrica`, upload e exclusão da rubrica, campo no formulário.
- `assinatura/tipo_assinatura_helper.php` (novo): resolve o tipo por empresa, garante colunas, salva o PNG da rubrica.
- `assinatura/assinar_via_link.php`: mostra campos conforme o tipo, quadro de rubrica (canvas, toque e mouse), flags JS.
- `assinatura/script.js`: validação por tipo, rubrica incorporada no PDF (rodapé das páginas + card do comprovante), envio no POST.
- `assinatura/assinar.php`: valida por tipo, salva a rubrica, grava `rubrica_path`.

## Testes feitos (ambiente Docker dev)
- Sem rubrica com empresa `ambos` -> 422 "A rubrica é obrigatória".
- CPF errado com rubrica -> 422 "CPF e RG não conferem".
- CPF/RG certos + rubrica -> sucesso, PNG salvo, `rubrica_path` preenchido, documento finalizado (ICP).
- Empresa `rubrica`: página sem campos CPF/RG; POST sem CPF/RG + rubrica -> sucesso.
- O carimbo no PDF (pdf-lib) roda no navegador; testar abrindo o link pendente no Chrome.

## Deploy
Copiar os 6 arquivos acima para a pasta de cada empresa em produção. Nenhum SQL manual é necessário.

## Expiração automática
Solicitações `pendente`/`em_progresso` com `expires_at` vencido passam a `status = 'expirado'` automaticamente (função `assinatura_expirarPendentes` em `tipo_assinatura_helper.php`), executada ao abrir qualquer tela do módulo (`componentes/layout_header.php`), o link de assinatura e o webservice do app (`/ws/signatures`). Ao renovar o link (`renovar_link.php`) o status volta para `pendente` (ou `em_progresso` se alguém já assinou). O filtro "Expirado" em `consultar.php` também considera esse status.

---

## 09/12/2026 — logo no carimbo, fontes do texto livre e a rubrica que não salvava

Três pedidos do cliente, e um defeito que apareceu ao apurar o terceiro.

### 1. A logo saiu da rubrica e foi para o carimbo

A logo da TechPS era estampada no canto superior direito da **rubrica**. Lá ela
disputava espaço com o traço à mão, que é justamente o que se quer ver nessa
marca. Agora ela é do **carimbo**, no desenho do gov.br: marca na coluna da
esquerda, filete, e os dados do assinante depois.

- `assinaturaMarcas_seloCaixa()` virou `assinaturaMarcas_seloCaixaCarimbo()`:
  coluna à esquerda, até **30%** da largura, centrada na altura, proporção da
  logo respeitada.
- Abaixo de **8 mm** de largura a logo não entra e o texto ocupa a caixa
  inteira — logo ilegível num documento assinado é pior que logo nenhuma.
  (O limite anterior, na rubrica, era 4 mm.)
- `editor_marcas.js` perdeu o `seloTechps()` e ganhou o `pintarCarimbo()`, que
  mostra na tela o mesmo desenho que o PDF vai estampar.

### 2. Texto livre com três fontes

`assinaturaMarcas_fontes()` define as três, e a chave é o que vai gravado:

| chave | TCPDF | para que serve |
|---|---|---|
| `arial` (padrão) | `helvetica` | texto comum |
| `serifada` | `times` | ar de documento |
| `manuscrita` | fonte instalada, ou `times` itálico | usar o texto como rubrica |

- Coluna nova `assinatura_marcas.fonte_texto`, criada no `CREATE TABLE` e por
  `ALTER` nas bases que já tinham a tabela.
- **Só o texto livre escolhe fonte.** Carimbo, nome, CPF e data têm conteúdo
  montado no servidor e seguem no padrão, para o documento não virar colcha de
  retalhos.
- `assinaturaMarcas_normalizarFonte()` só aceita as três chaves: o nome vai
  para o `SetFont()` do TCPDF, e aceitar o que a tela mandasse deixaria o POST
  escolher arquivo no servidor.
- O `window.prompt` do texto livre virou um diálogo com prévia ao vivo da
  fonte. Duplo clique na marca reabre o diálogo.

**A fonte manuscrita instalada é a Great Vibes**, caligráfica, sob licença
**SIL Open Font License 1.1** (uso comercial permitido, sem custo). Veio do
repositório do Google Fonts e foi convertida com `TCPDF_FONTS::addTTFfont()`
em modo `TrueTypeUnicode`/UTF-8, porque o módulo roda o TCPDF em unicode e com
fonte não-unicode os acentos do português sairiam errados. Os arquivos
(`greatvibes.php`, `greatvibes.z`, `greatvibes.ctg.z` e a licença
`greatvibes-OFL.txt`) estão em `assinatura/vendor/tecnickcom/tcpdf/fonts/`.
O TCPDF embute só o subconjunto usado, então o PDF final não engorda.

Para trocar por outra fonte, basta converter o `.ttf` para a mesma pasta:
`assinaturaMarcas_fonteManuscrita()` procura, nesta ordem, por
`techpsmanuscrita`, `dancingscript`, `greatvibes` e `caveat`. Sumindo todas, a
opção cai em **Times itálico** em vez de derrubar a finalização.

### 3. A rubrica do funcionário subia e não salvava

**A coluna `entidade.enti_tx_rubrica` não existe em nenhuma base de produção.**
Verificado nas 39 em 09/12/2026.

O `cadastro_funcionario.php` cria a coluna sozinho na primeira abertura da tela,
mas o `ALTER` estava num `@query()` e o `query()` engole a exceção: falhando,
ninguém ficava sabendo. O `enviar()` gravava o PNG no disco, o `atualizar()`
morria calado e a tela continuava dizendo "Nenhuma rubrica cadastrada" — por
isso a rubrica nunca aparecia no documento. Os arquivos estão lá:
`techps/arquivos/empresa/3/motoristas/*/RUBRICA_*.png` (3) e
`tigre_transportes_ltda/arquivos/empresa/1/motoristas/*/RUBRICA_*.png` (2).

Descartado na apuração: privilégio (o usuário tem `ALL`), tamanho de linha
(folga de 60 KB no MyISAM), tabela corrompida (`CHECK TABLE` = OK), banco
errado (o `conecta.php` abre o mesmo do `.env`) e falta de deploy (o arquivo em
produção tem o bloco, md5 igual nos 39). Um `ALTER` idêntico numa cópia
temporária da tabela funciona. A causa do fracasso em si continua sem
explicação — e é por isso que a correção é parar de escondê-lo.

O que mudou:

- `funcionarioGarantirColuna()` devolve se a coluna existe e **guarda o erro do
  banco**, conferindo de novo depois do `ALTER` em vez de confiar no retorno.
- Sem a coluna, a tela avisa **antes** do envio e o upload nem é feito — gravar
  o arquivo em disco só produziria lixo.
- Depois de cada anexo, um `SELECT` relê o que ficou gravado. É o que separa
  "subiu e salvou" de "subiu e sumiu", a confusão que gerou esta correção.

## 18/12/2026 — a mensagem continuava aparecendo mesmo com a coluna criada

A causa do `ALTER` que "nunca rodava" apareceu: o `contex20/funcoes.php`
(include do `conecta.php`) executa o dispatcher da ação ou o `index()` e
termina com `exit()` ainda durante o include da linha 13. O
`$colunaRubrica = funcionarioGarantirColuna(...)` na linha 54, depois do
`include "conecta.php"`, nunca era executado. Resultado: `$colunaRubrica`
ficava `null` em toda tela/ação, o aviso "Indisponível neste banco" aparecia
sempre e o `cadastrarMotorista()` recusava o upload mesmo com a coluna
existindo.

Agora a conferência é feita por `funcionarioColunaRubrica()`, chamada dentro de
`visualizarCadastro()` e `cadastrarMotorista()`, com cache na própria
requisição. Em `tech1694_transcopel` a coluna já foi criada manualmente
(`ALTER TABLE entidade ADD COLUMN enti_tx_rubrica VARCHAR(255) DEFAULT NULL`).

## 09/12/2026 — posicionar por clique e tamanho da letra do texto livre

### O botão solta a marca longe

Os botões da barra "Adicionar" criavam a marca na página à vista, sempre a
**80% da altura**. Quem estava olhando o topo do documento não via nada
acontecer e tinha de rolar atrás dela. Havia ainda um segundo controle — o
`<select>` "clicar na página insere" — que fazia a mesma escolha de outro
jeito: um soltava a marca longe, o outro esperava o clique.

Agora é um caminho só. O botão **arma** o tipo (`Ed.armar(tipo)`); a marca
nasce no ponto clicado e já sai selecionada para arrastar. Enquanto está
armado, uma legenda fica **fixa na janela** — não na barra, que sai de vista
assim que o documento rola, e é rolando que a pessoa procura onde assinar — e
uma prévia tracejada segue o cursor no tamanho real do tipo. Desiste com `Esc`,
com Cancelar, ou clicando de novo no mesmo botão.

O padrão `0.80` do `criarMarca()` foi removido: a posição passou a ser
obrigatória, para o defeito não voltar por descuido. Faltando, a marca vai para
o meio da página e o console registra.

### A letra do texto livre não crescia

`assinaturaMarcas_desenharUma()` já tirava o corpo da fonte da altura da marca
(`altura por linha × 2.834 × 0.72`), mas prendia o resultado **entre 4 e 13
pt**. O teto de 13 pt existe para o carimbo e os campos montados pelo servidor
(nome, CPF, RG, data) não ficarem maiores que a própria assinatura — mas no
texto livre era ele que deixava letra miúda dentro de um quadro grande.

- O teto do **texto livre** subiu para 96 pt; os demais tipos seguem em 13 pt.
- O texto livre agora também **encolhe pela largura**: mede a linha mais longa
  com `GetStringWidth()` e reduz na mesma proporção. Sem isso o `Cell()`, que
  recebe `stretch = 1`, comprimiria as letras na horizontal — e letra achatada é
  pior que letra pequena.
- O tamanho inicial passou de `alt 0.022` (13 pt) para `0.034` (~20 pt).

Na tela o CSS fixava `font-size: 9px` para qualquer tamanho. `dimensionarLetra()`
refaz a mesma conta do PHP em pixel, com o mesmo 0.72 e os mesmos limites
convertidos pela escala da página, e mede a largura com `measureText()`. Como o
corpo sai em pixel, `desenharPagina()` repinta as marcas: as posições são
percentuais e acompanham o zoom sozinhas, a letra não.

| altura da marca | corpo da fonte |
|---|---|
| 2,2% (6,5 mm) | 13,3 pt |
| 3,4% (10,1 mm) — padrão novo | 20,6 pt |
| 8,0% (23,8 mm) | 48,5 pt |
| 12,0% (35,6 mm) | 72,7 pt |
