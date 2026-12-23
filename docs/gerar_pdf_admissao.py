# -*- coding: utf-8 -*-
"""Gera o PDF de integracao da rota de ADMISSAO COM ASSINATURA.

Vai para quem consome a API, do lado do cliente. Pela mesma regra do
gerar_pdf_integracao.py, nao fala de .env, deploy, caminho de arquivo nem
coluna de banco: quem integra precisa do contrato HTTP, nao da casa por dentro.

A lista de campos do colaborador nao e digitada aqui - sai de
api/_funcionarios_lib.php, para o documento nao envelhecer calado quando a
API mudar.

    python docs/gerar_pdf_admissao.py
"""
import os
import re
from reportlab.lib.units import mm
from reportlab.platypus import KeepTogether, PageBreak, Paragraph, Spacer

from _pdf_estilo import (ACENTO, SUAVE,
                         AVISO, CODE, H1, H2, LI, P, TABELA, montar_documento,
                         S_RODAPE, S_SUB, S_TITULO)

REPO = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
SAIDA = os.path.join(REPO, "docs", "API_Admissao_Guia_de_Integracao.pdf")
FONTE_LIB = os.path.join(REPO, "armazem_paraiba", "api", "_funcionarios_lib.php")
FONTE_ROTA = os.path.join(REPO, "armazem_paraiba", "api", "admissao.php")

MONO = '<font face="Mono" size="8">%s</font>'


def ler(caminho):
    with open(caminho, encoding="utf-8") as fh:
        return fh.read()


def obrigatorios_do_codigo():
    """Os seis do cadastro + os tres que a assinatura exige, lidos do codigo."""
    lib = ler(FONTE_LIB)
    rota = ler(FONTE_ROTA)
    m = re.search(r"const OBRIGATORIOS\s*=\s*\[(.*?)\];", lib, re.S)
    base = re.findall(r"'([^']+)'", m.group(1)) if m else []
    m2 = re.search(r"const ADMISSAO_EXIGIDOS\s*=\s*\[(.*?)\];", rota, re.S)
    extra = re.findall(r"'([^']+)'", m2.group(1)) if m2 else []
    return base, extra


def ocupacoes_do_codigo():
    m = re.search(r"const OCUPACOES\s*=\s*\[(.*?)\];", ler(FONTE_LIB), re.S)
    return re.findall(r"'([^']+)'", m.group(1)) if m else []


BASE, EXTRA = obrigatorios_do_codigo()
OCUPACOES = ocupacoes_do_codigo()

ROTULO = {
    "matricula": "Matrícula do colaborador na empresa",
    "nome": "Nome completo",
    "cpf": "CPF (com ou sem máscara)",
    "empresa": "Empresa, pelo nome cadastrado ou pelo código",
    "ocupacao": "Vínculo: " + ", ".join("<b>%s</b>" % o for o in OCUPACOES),
    "admissao": "Data de admissão (AAAA-MM-DD ou DD/MM/AAAA)",
    "email": "E-mail do colaborador — é para onde vai o link de assinatura",
    "rg": "RG — conferido na hora de assinar",
    "fone1": "Telefone de contato",
}

EXEMPLO = """{
  "referencia_externa": "ADM-2026-00417",

  "funcionario": {
    "matricula": "8100",
    "nome": "MARCOS VINICIUS DE ARAUJO LIMA",
    "cpf": "529.982.247-25",
    "rg": "3.112.880",
    "email": "marcos.lima@exemplo.com.br",
    "fone1": "(86) 99645-2088",
    "empresa": "QUALY TRANSPORTES E LOCACOES LTDA",
    "ocupacao": "Funcion\\u00e1rio",
    "admissao": "02/01/2026",
    "cargo": "Frentista",
    "setor": "Operacional",
    "salario": "R$ 3.450,75"
  },

  "governanca": [
    {
      "nome": "ANA PAULA SOUZA",
      "email": "ana.souza@exemplo.com.br",
      "cpf": "918.427.350-04",
      "rg": "1.998.776",
      "funcao": "Recursos Humanos",
      "ordem": 1
    },
    {
      "nome": "CARLOS EDUARDO MENDES",
      "email": "carlos.mendes@exemplo.com.br",
      "cpf": "400.123.472-64",
      "rg": "7.666.333",
      "funcao": "Diretoria",
      "ordem": 2
    }
  ],

  "documento": {
    "nome": "contrato_de_trabalho.pdf",
    "arquivo_base64": "JVBERi0xLjcKJc...",
    "prazo_dias": 10
  }
}"""

RESPOSTA = """{
  "ok": true,
  "resultado": "admitido",
  "referencia_externa": "ADM-2026-00417",
  "funcionario": {
    "matricula": "8100",
    "resultado": "criado",
    "enti_nb_id": 1207,
    "user_nb_id": 884,
    "login": "8100"
  },
  "assinatura": {
    "id_solicitacao": 5,
    "id_documento": "DOC-20261223173427-6b2c0623258aa",
    "validar_icp": "sim",
    "salvar_empresa": "sim",
    "qtd_assinantes": 2,
    "assinantes": [
      { "ordem": 1, "nome": "MARCOS VINICIUS DE ARAUJO LIMA",
        "funcao": "Colaborador", "status": "pendente",
        "link": "https://.../assinar_via_link.php?token=4798..." },
      { "ordem": 2, "nome": "ANA PAULA SOUZA",
        "funcao": "Recursos Humanos", "status": "pendente",
        "link": "https://.../assinar_via_link.php?token=9043..." }
    ]
  }
}"""

CURL = """BASE="https://SEU-ENDERECO/api"

curl -X POST "$BASE/admissao.php" \\
  -H "X-Api-Key: SUA_CHAVE" \\
  -F "arquivo=@contrato_de_trabalho.pdf;type=application/pdf" \\
  -F "dados=<admissao.json\""""


def construir():
    s = []
    s.append(Paragraph("Admissão com assinatura", S_TITULO))
    s.append(Paragraph(
        "Guia de integração &middot; uma chamada cadastra o colaborador, "
        "manda o documento para assinar e devolve o documento assinado "
        "arquivado", S_SUB))
    s.append(Spacer(1, 7 * mm))

    s.append(H1("O que esta rota faz"))
    s.append(P(
        "Você envia, de uma vez, os dados do novo colaborador, o documento que "
        "ele precisa assinar e quem da sua empresa assina depois dele. A partir "
        "daí o processo corre sozinho:"))
    for i, t in enumerate([
        "o colaborador é cadastrado no sistema;",
        "ele recebe por e-mail o link para assinar;",
        "assim que assina, o link segue para a sua governança, na ordem que "
        "você definiu;",
        "havendo mais de uma pessoa na governança, o link segue de uma para a "
        "outra, na ordem — nunca em paralelo;",
        "assinada a última, o documento é finalizado com certificado "
        "<b>ICP-Brasil</b>;",
        "o arquivo final é arquivado na pasta de documentos do colaborador "
        "<b>e</b> na da empresa.",
    ], 1):
        s.append(LI("<b>%d.</b>&nbsp; %s" % (i, t)))
    s.append(Spacer(1, 3 * mm))
    s.append(AVISO("Uma chamada só.",
                   "Você não precisa acompanhar as etapas nem chamar a API de "
                   "novo a cada assinatura. Depois do envio, o sistema conduz "
                   "a fila inteira até o arquivamento."))

    s.append(H2("Um colaborador por chamada"))
    s.append(P(
        "Cada chamada admite <b>um</b> colaborador, porque cada admissão tem o "
        "seu documento e a sua fila de assinatura. Para admitir várias pessoas, "
        "faça uma chamada por pessoa — elas são independentes e podem ser "
        "disparadas em paralelo. Se o que você precisa é apenas cadastrar "
        "colaboradores em lote, sem documento para assinar, use a rota de "
        "cadastro de funcionários, que aceita vários de uma vez."))

    s.append(H2("Quantas pessoas assinam"))
    s.append(TABELA(
        ["Cenário", "Como enviar", "O que acontece"],
        [["Colaborador e uma pessoa da empresa",
          'um item em <b>governanca</b>',
          "O colaborador assina, depois a pessoa da empresa, e finaliza"],
         ["Colaborador e várias pessoas da empresa",
          'vários itens em <b>governanca</b>, com <b>ordem</b> 1, 2, 3&hellip;',
          "A fila segue de uma para a outra, na ordem. Nunca em paralelo"],
         ["Só o colaborador",
          '<b>governanca</b> como lista vazia: <b>[ ]</b>',
          "Assinou, acabou: finaliza na mesma hora, com ICP e arquivamento"]],
        [43 * mm, 48 * mm, 74 * mm], mono_cols=()))
    s.append(Spacer(1, 3 * mm))
    s.append(AVISO("A lista vazia precisa ser explícita.",
                   "Para um documento que só o colaborador assina, mande "
                   "<b>\"governanca\": []</b>. Omitir o campo é recusado de "
                   "propósito: assim, um erro de digitação no nome dele não vira "
                   "um documento sem a assinatura da empresa sem ninguém "
                   "perceber."))

    s.append(H1("Endereço e autenticação"))
    s.append(P("Método <b>POST</b>, no endereço:"))
    s.append(CODE("POST  https://SEU-ENDERECO/api/admissao.php"))
    s.append(Spacer(1, 2 * mm))
    s.append(P("Toda chamada leva a chave que lhe foi entregue, no cabeçalho:"))
    s.append(CODE("X-Api-Key: SUA_CHAVE"))
    s.append(Spacer(1, 2 * mm))
    s.append(P(
        "Para conferir se a chave está valendo, antes de integrar, faça um "
        "<b>GET</b> no mesmo endereço: a resposta confirma a autenticação e "
        "repete a lista de campos obrigatórios. Sem chave, ou com chave errada, "
        "a resposta é <b>401</b>."))

    s.append(H1("Como enviar o documento"))
    s.append(P("Duas formas, à sua escolha. O conteúdo tem de ser um PDF de verdade: "
               "o arquivo é conferido pelos primeiros bytes, não pela extensão."))
    s.append(H2("1. multipart/form-data — recomendado"))
    s.append(P("O PDF vai no campo <b>arquivo</b> e os demais dados no campo "
               "<b>dados</b>, como texto JSON."))
    s.append(CODE(CURL))
    s.append(Spacer(1, 2 * mm))
    s.append(H2("2. application/json"))
    s.append(P("Tudo em um JSON só, com o PDF em "
               "<b>documento.arquivo_base64</b>. Prefira a primeira forma para "
               "arquivos grandes: em base64 o corpo cresce cerca de um terço."))

    s.append(PageBreak())

    s.append(H1("Campos obrigatórios"))
    s.append(H2("funcionario"))
    s.append(P("Os seis primeiros são os mesmos do cadastro comum. Os três "
               "últimos existem porque sem eles o colaborador não consegue "
               "assinar — então são recusados já na entrada, em vez de travarem "
               "lá na frente."))
    linhas = [[c, ROTULO.get(c, "")] for c in BASE]
    linhas += [[c, ROTULO.get(c, "")] for c in EXTRA]
    s.append(KeepTogether([TABELA(["Campo", "O que é"], linhas,
                                  [38 * mm, 127 * mm])]))
    s.append(Spacer(1, 3 * mm))
    s.append(P("Qualquer outro campo do cadastro de colaborador pode ser "
               "enviado junto, no mesmo objeto, e é gravado igual. A lista "
               "completa está no guia de integração do cadastro de "
               "funcionários."))

    s.append(H2("governanca"))
    s.append(P("Uma <b>lista</b> — sempre entre colchetes, mesmo com um único "
               "assinante. Cada item é uma pessoa da sua empresa que assina "
               "<b>depois</b> do colaborador. Pode ter quantas pessoas forem "
               "necessárias: o campo <b>ordem</b> define a sequência, e cada uma "
               "só recebe o link quando chega a sua vez. Quem tentar assinar "
               "fora de ordem recebe um aviso de que a assinatura anterior ainda "
               "está pendente."))
    s.append(P("O campo <b>governanca</b> é sempre obrigatório; o que pode ser "
               "vazio é a lista. Dentro de cada item:"))
    s.append(TABELA(
        ["Campo", "Obrigatório", "O que é"],
        [["nome", "sim", "Nome completo de quem assina"],
         ["email", "sim", "Para onde vai o link quando chegar a vez dessa pessoa"],
         ["cpf", "sim", "Conferido na hora de assinar"],
         ["rg", "sim", "Conferido na hora de assinar"],
         ["funcao", "não", "Como aparece no documento. Padrão: <i>Governança</i>"],
         ["ordem", "não", "1, 2, 3&hellip; define quem assina antes de quem"]],
        [26 * mm, 22 * mm, 117 * mm]))
    s.append(Spacer(1, 3 * mm))
    s.append(AVISO("CPF e RG da governança não são opcionais.",
                   "Na hora de assinar, o sistema confere os dois contra o "
                   "cadastro. Sem eles a pessoa recebe o link e não consegue "
                   "concluir — por isso a chamada é recusada antes de o "
                   "documento sair."))

    s.append(H2("documento"))
    s.append(TABELA(
        ["Campo", "Obrigatório", "O que é"],
        [["arquivo_base64", "sim*", "O PDF, em base64. *Só no envio em JSON; "
                                    "em multipart use o campo <b>arquivo</b>"],
         ["nome", "não", "Nome do arquivo. É também o nome com que o documento "
                         "é arquivado"],
         ["prazo_dias", "não", "Dias até o link expirar. Sem isso, não expira"],
         ["funcao_colaborador", "não", "Como o colaborador aparece no documento. "
                                       "Padrão: <i>Colaborador</i>"],
         ["validar_icp", "não", "<b>sim</b> (padrão) finaliza com certificado "
                                "ICP-Brasil"],
         ["salvar_documentos_empresa", "não", "<b>sim</b> (padrão) arquiva também "
                                              "na pasta da empresa"]],
        [44 * mm, 22 * mm, 99 * mm]))

    s.append(PageBreak())

    s.append(H1("Exemplo completo"))
    s.append(P("Em multipart, este é o conteúdo do campo <b>dados</b>; em JSON, "
               "é o corpo inteiro. Aqui com duas pessoas na governança."))
    s.append(CODE(EXEMPLO))
    s.append(Spacer(1, 3 * mm))
    s.append(H2("E o documento que só o colaborador assina"))
    s.append(P("Mesmo corpo, trocando apenas a governança:"))
    s.append(CODE('  "governanca": [],'))

    s.append(H1("Resposta"))
    s.append(P("Status <b>200</b>. Os links de assinatura vêm na resposta para "
               "que você possa reenviá-los caso um e-mail não chegue."))
    s.append(CODE(RESPOSTA))
    s.append(Spacer(1, 2 * mm))
    s.append(AVISO("Trate os links como senha.",
                   "Cada link permite assinar em nome daquela pessoa. Não os "
                   "registre em log aberto nem os repasse a terceiros."))

    s.append(PageBreak())

    s.append(H1("Reenvio seguro"))
    s.append(P(
        "Mande sempre um <b>referencia_externa</b>: o número que identifica "
        "essa admissão no seu sistema. Se a mesma referência chegar de novo — "
        "por timeout, por reprocessamento, por clique duplo — a resposta volta "
        "com <b>resultado: \"ja_processado\"</b> e a solicitação que já existe. "
        "Nada é duplicado e nenhum e-mail novo é enviado."))
    s.append(P(
        "Sem a referência, uma segunda chamada idêntica cria uma segunda "
        "solicitação e manda um segundo link para a mesma pessoa."))

    s.append(H1("Quando a chamada é recusada"))
    s.append(TABELA(
        ["Status", "O que houve", "O que fazer"],
        [["400", "Corpo malformado, arquivo ausente ou que não é PDF",
          "Confira o formato do envio e o conteúdo do arquivo"],
         ["401", "Chave ausente ou inválida",
          "Confira o cabeçalho <b>X-Api-Key</b>"],
         ["405", "Método diferente de POST",
          "A admissão é sempre POST"],
         ["413", "PDF acima do tamanho permitido",
          "Reduza o arquivo"],
         ["422", "Dados insuficientes ou colaborador recusado",
          "A resposta traz a lista do que faltou, campo a campo"],
         ["409", "CPF, RG ou e-mail da governança conflita com um cadastro já existente",
          "Use o mesmo e-mail do cadastro dessa pessoa, ou corrija o dado"],
         ["502", "Colaborador cadastrado, mas a assinatura não saiu",
          "Reenvie a <b>mesma</b> chamada: o cadastro não é duplicado"],
         ["503", "Serviço temporariamente indisponível",
          "Tente de novo em alguns instantes"]],
        [16 * mm, 76 * mm, 73 * mm], mono_cols=(0,)))
    s.append(Spacer(1, 3 * mm))
    s.append(P("Em caso de recusa por dados (<b>422</b> ou <b>409</b>), <b>nada "
               "é criado</b> — nem colaborador, nem solicitação — e nenhum "
               "e-mail é enviado. Corrija e reenvie à vontade. A resposta tem o "
               "formato:"))
    s.append(CODE("""{
  "ok": false,
  "erro": "Dados insuficientes.",
  "erros": [
    "Campo obrigatório ausente em funcionario: rg.",
    "Governança 1: CPF inválido."
  ]
}"""))

    s.append(H1("Depois do envio"))
    s.append(P(
        "O acompanhamento é feito pelo próprio painel, no módulo de "
        "assinaturas, onde aparecem a fila, quem já assinou e o documento "
        "final. Guarde o <b>id_documento</b> devolvido na resposta: é por ele "
        "que o documento é localizado."))

    s.append(Spacer(1, 8 * mm))
    s.append(Paragraph(
        "Dúvidas sobre a integração: fale com o suporte técnico responsável "
        "pelo seu contrato.", S_RODAPE))
    return s


if __name__ == "__main__":
    montar_documento(
        SAIDA, construir(),
        titulo_pdf="Admissão com assinatura — Guia de integração",
        cabecalho="Admissão com assinatura · Guia de integração",
        rodape_esq="Admissão com assinatura",
        assunto="Guia de integração da rota de admissão com assinatura")
    print("PDF gerado: %s" % SAIDA)
