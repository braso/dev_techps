# API de Cadastro de Funcionário

Recebe funcionários de outro sistema e cadastra aqui. Feita para alimentar uma
automação: aceita um funcionário ou um lote, responde item a item e nunca
derruba o lote inteiro por causa de um registro ruim.

## A rota

```
POST  https://<dominio>/<pasta-do-cliente>/api/funcionarios
```

Exemplo real, no cliente Cirne Pneus:

```
POST  https://techpsgj.com.br/gestaodeponto/cirne_pneus_comercio_e_servicos_ltda/api/funcionarios
```

Também responde em `/api/funcionarios.php`. As duas formas funcionam — o
`.htaccess` do sistema reescreve a URL sem extensão.

Mais dois endereços, só de leitura, para quem está integrando se testar:

```
GET  .../api/funcionarios?recurso=status   → confere se a chave está valendo
GET  .../api/funcionarios?recurso=campos   → devolve os campos aceitos
```

## Autenticação

A chave vai **no header**, nunca na URL — URL fica gravada em log de acesso,
no histórico do navegador e no `Referer`.

```
X-Api-Key: <a chave combinada>
```

Sem chave ou com chave errada, a resposta é `401` e nada é lido do banco.

### O que precisa estar no `.env` do cliente

| Variável | Para quê |
|---|---|
| `FUNCIONARIOS_API_KEY` | a chave que o integrador vai mandar no header. **Obrigatória** — sem ela a API devolve 500 e registra o motivo no log |
| `FUNCIONARIOS_API_USER_ID` | id do usuário que assina os cadastros (vai para `enti_nb_userCadastro`). Opcional, mas é o que permite saber depois que o registro veio da API |
| `FUNCIONARIOS_CORS_ORIGIN` | opcional, só se a chamada partir de um navegador |

Gere a chave com algo como `openssl rand -hex 24` e guarde fora do
repositório.

## O mínimo para cadastrar: 6 campos

```json
{
  "matricula": "000123",
  "nome": "Angelo da Silva",
  "cpf": "529.982.247-25",
  "empresa": "CIRNE PNEUS COMERCIO E SERVICOS LTDA",
  "ocupacao": "Funcionário",
  "admissao": "02/01/2026"
}
```

| Campo | Observação |
|---|---|
| `matricula` | É a **chave**: é por ela que a API decide se cria ou completa. Máx. 11 caracteres. Zeros à esquerda são removidos (`000123` vira `123`), igual à tela |
| `nome` | Texto livre |
| `cpf` | Com ou sem máscara. Recusa CPF inválido **e** as sequências repetidas (`000.000.000-00`, `111.111.111-11`…), que o resto do sistema aceita |
| `empresa` | Id, nome ou nome fantasia, entre as **ativas**. Não existe empresa padrão: se não resolver, o item é recusado |
| `ocupacao` | `Motorista`, `Ajudante`, `Funcionário` ou `Terceirizado` |
| `admissao` | `AAAA-MM-DD` ou `DD/MM/AAAA` |

### Exemplo completo

```bash
curl -X POST \
  "https://techpsgj.com.br/gestaodeponto/cirne_pneus_comercio_e_servicos_ltda/api/funcionarios" \
  -H "X-Api-Key: SUA_CHAVE" \
  -H "Content-Type: application/json" \
  -d '{
        "matricula": "000123",
        "nome": "Angelo da Silva",
        "cpf": "529.982.247-25",
        "empresa": "CIRNE PNEUS COMERCIO E SERVICOS LTDA",
        "ocupacao": "Funcionário",
        "admissao": "02/01/2026"
      }'
```

Resposta:

```json
{
  "ok": true,
  "recebidos": 1, "criados": 1, "atualizados": 0, "recusados": 0,
  "itens": [
    { "posicao": 0, "matricula": "123", "resultado": "criado",
      "enti_nb_id": 207, "user_nb_id": 163, "login": "123" }
  ]
}
```

Repare que a `matricula` volta **normalizada**: é assim que ela ficou gravada.

## Lote

Até 500 por chamada. Mesmo formato, dentro de `funcionarios`:

```json
{ "funcionarios": [ { "matricula": "...", "...": "..." }, { "...": "..." } ] }
```

Cada item é gravado na sua própria transação e tem o seu próprio resultado.
Um item ruim é recusado sozinho; os outros entram.

## O que a API faz por você

**Preenche o que a origem não tem como saber.** Se `parametro` não vier, herda
o parâmetro de jornada da empresa. Jornada semanal, sábado e os percentuais de
hora extra são herdados do parâmetro quando não vierem.

**Cria o login junto.** Além do funcionário, grava o usuário de acesso:

- `login` = o que você mandar, ou a **matrícula** se não mandar nada
- `senha` = **md5 do CPF**, igual ao que a tela faz, para o funcionário
  importado ficar igual a todos os outros. Mandando `senha` no payload, usa a
  sua.

**Não cria perfil de acesso.** Isso continua sendo feito em *Permissões de
Usuário*. O funcionário entra enxergando só o que o nível dele permite.

## Se a matrícula já existe

Não duplica e **não sobrescreve**: completa apenas os campos que estão vazios.
A resposta diz quais foram:

```json
{ "resultado": "atualizado", "enti_nb_id": 207,
  "campos_preenchidos": ["enti_tx_fone1", "enti_tx_email"] }
```

É de propósito: a automação pode rodar de novo sem desfazer correção feita à
mão aqui dentro. A contrapartida é que dado **corrigido na origem** também não
entra, porque o campo aqui não está vazio.

## Campos opcionais

Qualquer um deles pode vir junto. Campo vazio é ignorado, não gravado como
texto em branco.

| Campo | Coluna | Tipo | Normalização |
|---|---|---|---|
| `cidade` | `enti_nb_cidade` | id | — |
| `setor` | `enti_setor_id` | id | — |
| `subsetor` | `enti_subSetor_id` | id | — |
| `cargo` | `enti_tx_tipoOperacao` | texto | — |
| `rg` | `enti_tx_rg` | texto | só dígitos |
| `nascimento` | `enti_tx_nascimento` | texto | data |
| `status` | `enti_tx_status` | texto | — |
| `desligamento` | `enti_tx_desligamento` | texto | data |
| `cep` | `enti_tx_cep` | texto | — |
| `endereco` | `enti_tx_endereco` | texto | — |
| `numero` | `enti_tx_numero` | texto | — |
| `complemento` | `enti_tx_complemento` | texto | — |
| `bairro` | `enti_tx_bairro` | texto | — |
| `referencia` | `enti_tx_referencia` | texto | — |
| `email` | `enti_tx_email` | texto | — |
| `salario` | `enti_nb_salario` | decimal | decimal |
| `jornada_semanal` | `enti_tx_jornadaSemanal` | texto | — |
| `jornada_sabado` | `enti_tx_jornadaSabado` | texto | — |
| `he_semanal` | `enti_tx_percHESemanal` | texto | — |
| `he_extraordinaria` | `enti_tx_percHEEx` | texto | — |
| `banco_horas` | `enti_tx_banco` | texto | — |
| `civil` | `enti_tx_civil` | texto | — |
| `sexo` | `enti_tx_sexo` | texto | — |
| `raca_cor` | `enti_tx_racaCor` | texto | — |
| `tipo_sanguineo` | `enti_tx_tipoSanguineo` | texto | — |
| `pai` | `enti_tx_pai` | texto | — |
| `mae` | `enti_tx_mae` | texto | — |
| `conjuge` | `enti_tx_conjugue` | texto | — |
| `rg_orgao` | `enti_tx_rgOrgao` | texto | — |
| `rg_data_emissao` | `enti_tx_rgDataEmissao` | texto | data |
| `rg_uf` | `enti_tx_rgUf` | texto | MAIÚSCULAS |
| `pis` | `enti_tx_pis` | texto | só dígitos |
| `ctps_numero` | `enti_tx_ctpsNumero` | texto | só dígitos |
| `ctps_serie` | `enti_tx_ctpsSerie` | texto | só dígitos |
| `ctps_uf` | `enti_tx_ctpsUf` | texto | MAIÚSCULAS |
| `titulo_numero` | `enti_tx_tituloNumero` | texto | só dígitos |
| `titulo_zona` | `enti_tx_tituloZona` | texto | só dígitos |
| `titulo_secao` | `enti_tx_tituloSecao` | texto | só dígitos |
| `reservista` | `enti_tx_reservista` | texto | só dígitos |
| `registro_funcional` | `enti_tx_registroFuncional` | texto | só dígitos |
| `orgao_regime_funcional` | `enti_tx_OrgaoRegimeFuncional` | texto | — |
| `vencimento_registro` | `enti_tx_vencimentoRegistro` | texto | data |
| `cnh_registro` | `enti_tx_cnhRegistro` | texto | — |
| `cnh_categoria` | `enti_tx_cnhCategoria` | texto | MAIÚSCULAS |
| `cnh_cidade` | `enti_nb_cnhCidade` | id | — |
| `cnh_emissao` | `enti_tx_cnhEmissao` | texto | data |
| `cnh_validade` | `enti_tx_cnhValidade` | texto | data |
| `cnh_primeira_habilitacao` | `enti_tx_cnhPrimeiraHabilitacao` | texto | data |
| `cnh_permissao` | `enti_tx_cnhPermissao` | texto | — |
| `cnh_pontuacao` | `enti_tx_cnhPontuacao` | texto | — |
| `cnh_atividade_remunerada` | `enti_tx_cnhAtividadeRemunerada` | texto | — |
| `cnh_obs` | `enti_tx_cnhObs` | texto | — |
| `subcontratado` | `enti_tx_subcontratado` | texto | — |
| `observacao` | `enti_tx_obs` | texto | — |
Nos campos marcados como **id** dá para mandar o id ou o nome: `cidade`,
`cnh_cidade`, `setor`, `subsetor` e `cargo` são resolvidos pelas duas formas.

Mais dois que não aparecem na tabela por não serem colunas da entidade:
`login` e `senha`.

## Erros

| Código | Quando |
|---|---|
| `200` | A requisição foi processada. **Olhe `recusados` e o resultado de cada item** — item recusado não muda o código HTTP |
| `400` | Corpo não é JSON válido, ou `recurso` desconhecido no GET |
| `401` | Chave ausente ou errada |
| `405` | Método diferente de GET, POST ou OPTIONS |
| `413` | Mais de 500 funcionários na mesma chamada |
| `500` | `FUNCIONARIOS_API_KEY` não configurada, ou erro ao gravar |
| `503` | Banco indisponível |

Mensagem de erro de banco vai para o log do servidor, não para a resposta:
nome de tabela e de coluna é mapa da casa para quem ataca.

### Motivos de recusa por item

- `Campo obrigatório ausente: <campo>.`
- `CPF inválido.`
- `Ocupação inválida. Use: Motorista, Ajudante, Funcionário, Terceirizado.`
- `Status inválido. Use ativo ou inativo.`
- `Matrícula com mais de 11 caracteres.`
- `RG com menos de 3 dígitos.`
- `Empresa não encontrada entre as ativas.`
- `Parâmetro de jornada não encontrado entre os ativos.`
- `Parâmetro de jornada não informado e a empresa não tem parâmetro padrão.`
- `Campo <campo> em formato inválido.` — data ou decimal mal formatado. A API
  **recusa** em vez de gravar nulo calado, que é o que a importação por CSV faz
- `Status inativo exige a data de desligamento.`
- `Desligamento anterior a hoje não combina com status ativo.`
- `Login já existe entre os usuários ativos: <login>.`

## Detalhes do levantamento

O documento com todos os campos do cadastro, as regras de obrigatoriedade da
tela e da importação por CSV, e as armadilhas que essa API resolve está em
`docs/cadastro_funcionario_api.html`.
