# -*- coding: utf-8 -*-
"""Gera o PDF de INTEGRACAO: o documento que vai para quem consome a API.

Deliberadamente NAO fala de .env, deploy, caminho de arquivo nem nome de
coluna do banco. Quem integra precisa do contrato HTTP, nao da casa por
dentro. O documento interno e o gerar_pdf_api.py.

    python docs/gerar_pdf_integracao.py
"""
import os
import re
from reportlab.lib.units import mm
from reportlab.platypus import KeepTogether, PageBreak, Paragraph, Spacer

from _pdf_estilo import (ACENTO, SUAVE, TINTA, LINHA,
                         AVISO, CODE, H1, H2, LI, P, TABELA, montar_documento, st,
                         S_P, S_RODAPE, S_SUB, S_TITULO)

REPO = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
SAIDA = os.path.join(REPO, "docs", "API_Funcionarios_Guia_de_Integracao.pdf")
FONTE_PHP = os.path.join(REPO, "armazem_paraiba", "api", "funcionarios.php")

MONO = '<font face="Mono" size="8">%s</font>'

# Como cada normalizacao se explica para quem esta de fora. Sem jargao interno.
FORMATOS = {
    "":           ("Texto",   ""),
    "data":       ("Data",    "AAAA-MM-DD ou DD/MM/AAAA"),
    "decimal":    ("Decimal", "Aceita 2890.40 ou \u201cR$ 2.890,40\u201d"),
    "digitos":    ("Texto",   "Guarda s\u00f3 os d\u00edgitos: a m\u00e1scara \u00e9 descartada"),
    "maiuscula":  ("Texto",   "Convertido para mai\u00fasculas"),
    "matricula":  ("Texto",   "Zeros \u00e0 esquerda s\u00e3o removidos; m\u00e1x. 11 caracteres"),
}

# Campos que aceitam o id OU o nome exato de um cadastro ja existente.
RESOLVIDOS = {"cidade", "cnh_cidade", "setor", "subsetor", "cargo", "empresa", "parametro"}

# Observacoes proprias, onde a normalizacao sozinha nao conta a historia.
NOTAS = {
    "matricula": "<b>Chave do cadastro</b>: define se o registro \u00e9 criado ou completado.",
    "cpf":       "Sequ\u00eancias de d\u00edgitos repetidos s\u00e3o recusadas.",
    "empresa":   "Id, raz\u00e3o social ou nome fantasia. Precisa existir e estar ativa.",
    "ocupacao":  "Um de: Motorista, Ajudante, Funcion\u00e1rio, Terceirizado.",
    "status":    "ativo ou inativo. Padr\u00e3o: ativo.",
    "desligamento": "Exigido quando status \u00e9 inativo.",
    "parametro": "Par\u00e2metro de jornada. Se omitido, herda o da empresa.",
    "login":     "Padr\u00e3o: a pr\u00f3pria matr\u00edcula.",
    "senha":     "Padr\u00e3o: o CPF do funcion\u00e1rio.",
    "jornada_semanal":   "Se omitido, herda do par\u00e2metro de jornada.",
    "jornada_sabado":    "Se omitido, herda do par\u00e2metro de jornada.",
    "he_semanal":        "Se omitido, herda do par\u00e2metro de jornada.",
    "he_extraordinaria": "Se omitido, herda do par\u00e2metro de jornada.",
}

GRUPO_TITULO = {
    "Resolvidos":     "Lota\u00e7\u00e3o e cargo",
    "Identifica\u00e7\u00e3o": "Identifica\u00e7\u00e3o e situa\u00e7\u00e3o",
    "Endere\u00e7o":      "Endere\u00e7o",
    "Contato":        "Contato",
    "Jornada":        "Jornada e remunera\u00e7\u00e3o",
    "Pessoais":       "Dados pessoais",
    "Documentos":     "Documentos",
    "CNH":            "CNH",
    "Outros":         "Outros",
    "Acesso":         "Acesso ao sistema",
}


def ler_campos():
    """Le a lista de campos do proprio PHP: chave, grupo e normalizacao."""
    php = open(FONTE_PHP, encoding="utf-8").read()
    bloco = php.split("function camposAceitos(): array {", 1)[1]
    bloco = bloco.split("\n}", 1)[0]
    campos, grupo = [], "Outros"
    for linha in bloco.split("\n"):
        t = linha.strip()
        m_com = re.match(r"^//\s*(.+?)\s*$", t)
        if m_com:
            grupo = m_com.group(1).split(" (")[0].strip()
            continue
        m = re.match(r"^'([a-z_0-9]+)'\s*=>\s*\['([^']+)',\s*'(\w)',\s*'(\w*)'\]", t)
        if m:
            campos.append({"chave": m.group(1), "norma": m.group(4), "grupo": grupo})
    return campos


def obrigatorios():
    php = open(FONTE_PHP, encoding="utf-8").read()
    m = re.search(r"const OBRIGATORIOS\s*=\s*\[(.*?)\];", php, re.S)
    return re.findall(r"'([a-z_]+)'", m.group(1))


def ocupacoes():
    php = open(FONTE_PHP, encoding="utf-8").read()
    m = re.search(r"const OCUPACOES\s*=\s*\[(.*?)\];", php, re.S)
    return re.findall(r"'([^']+)'", m.group(1))


CAMPOS = ler_campos()
OBRIG = obrigatorios()
OCUP = ocupacoes()
# empresa e parametro sao tratados fora da lista; login e senha gravam no usuario
CAMPOS += [{"chave": "empresa",   "norma": "", "grupo": "Resolvidos"},
           {"chave": "parametro", "norma": "", "grupo": "Resolvidos"},
           {"chave": "login",     "norma": "", "grupo": "Acesso"},
           {"chave": "senha",     "norma": "", "grupo": "Acesso"}]
assert len(CAMPOS) >= 60, "lista de campos nao foi lida: %d" % len(CAMPOS)
assert set(OBRIG) == {"matricula", "nome", "cpf", "empresa", "ocupacao", "admissao"}, OBRIG


def linha_campo(c):
    tipo, fmt = FORMATOS.get(c["norma"], ("Texto", ""))
    if c["chave"] in RESOLVIDOS:
        tipo = "Id ou nome"
    nota = NOTAS.get(c["chave"], "")
    obs = (fmt + (". " if fmt and nota else "") + nota).strip()
    return [MONO % c["chave"], tipo, obs or "\u2014"]


def conteudo():
    h = []
    h.append(P("TECH PS &nbsp;\u00b7&nbsp; Gest\u00e3o de Ponto",
               st("k", fontName="TxtB", fontSize=9, textColor=ACENTO, spaceAfter=10)))
    h.append(P("API de Cadastro de Funcion\u00e1rio", S_TITULO))
    h.append(P("Guia de integra\u00e7\u00e3o", S_SUB))
    h.append(Spacer(1, 4))
    h.append(TABELA([], [], [0]) if False else Spacer(0, 0))
    from reportlab.platypus import Table, TableStyle
    h.append(Table([[Paragraph("Vers\u00e3o 1.0 &nbsp;\u00b7&nbsp; 23 de dezembro de 2026", S_RODAPE)]],
                   colWidths=[165 * mm], style=TableStyle([
                       ("LINEABOVE", (0, 0), (-1, 0), 0.8, LINHA),
                       ("TOPPADDING", (0, 0), (-1, 0), 6),
                       ("LEFTPADDING", (0, 0), (-1, -1), 0)])))
    h.append(Spacer(1, 10))

    # 1
    h.append(H1("1. &nbsp;Vis\u00e3o geral"))
    h.append(P("A API recebe funcion\u00e1rios do seu sistema e os cadastra no Gest\u00e3o de Ponto. "
               "Aceita um funcion\u00e1rio por chamada ou um lote, e <b>responde item a item</b>: "
               "um registro recusado n\u00e3o impede os demais de entrarem."))
    h.append(P("Cada funcion\u00e1rio \u00e9 gravado na sua pr\u00f3pria transa\u00e7\u00e3o. "
               "Ou o registro entra inteiro, ou n\u00e3o entra nada dele \u2014 nunca pela metade."))
    h.append(P("Al\u00e9m do cadastro, a API cria o <b>usu\u00e1rio de acesso</b> do funcion\u00e1rio, "
               "com login e senha. Ela <b>n\u00e3o</b> define permiss\u00f5es: isso \u00e9 feito depois, "
               "dentro do sistema."))

    # 2
    h.append(H1("2. &nbsp;Endere\u00e7o e autentica\u00e7\u00e3o"))
    h.append(P("A TECH PS fornece a <b>URL base</b> e a <b>chave de acesso</b>. "
               "Cada cliente tem a sua."))
    h.append(CODE("POST  https://<url-base>/api/funcionarios.php     cadastra\n"
                  "GET   https://<url-base>/api/funcionarios.php?recurso=status\n"
                  "GET   https://<url-base>/api/funcionarios.php?recurso=campos"))
    h.append(Spacer(1, 7))
    h.append(TABELA(["Recurso", "Para qu\u00ea"], [
        ["POST", "Cadastra um funcion\u00e1rio ou um lote."],
        ["GET ?recurso=status", "Confere se a chave est\u00e1 valendo. N\u00e3o grava nada \u2014 "
                               "use para validar a configura\u00e7\u00e3o antes de come\u00e7ar."],
        ["GET ?recurso=campos", "Devolve a lista de campos aceitos e quais s\u00e3o obrigat\u00f3rios, "
                               "direto da vers\u00e3o em uso."],
    ], [42 * mm, 123 * mm], mono_cols=(0,)))
    h.append(Spacer(1, 8))
    h.append(H2("Autentica\u00e7\u00e3o"))
    h.append(P("A chave vai <b>no cabe\u00e7alho</b> de toda requisi\u00e7\u00e3o:"))
    h.append(CODE("X-Api-Key: <chave fornecida pela TECH PS>\nContent-Type: application/json"))
    h.append(Spacer(1, 6))
    h.append(P("Sem chave, ou com chave incorreta, a resposta \u00e9 <b>401</b>."))
    h.append(Spacer(1, 4))
    h.append(AVISO("N\u00e3o envie a chave na URL.",
                   "Query string fica registrada em log de servidor, hist\u00f3rico de navegador e "
                   "no cabe\u00e7alho Referer. A chave deve trafegar apenas no cabe\u00e7alho "
                   + (MONO % "X-Api-Key") + ", sobre HTTPS."))

    # 3
    h.append(H1("3. &nbsp;Campos obrigat\u00f3rios"))
    h.append(P("S\u00e3o <b>seis</b>. Todo o resto \u00e9 opcional."))
    mapa = {c["chave"]: c for c in CAMPOS}
    h.append(KeepTogether(TABELA(["Campo", "Tipo", "Observa\u00e7\u00e3o"],
                                 [linha_campo(mapa[k]) for k in OBRIG],
                                 [34 * mm, 22 * mm, 109 * mm], mono_cols=())))
    h.append(Spacer(1, 7))
    h.append(P("Valores aceitos em " + (MONO % "ocupacao") + ": " +
               ", ".join(MONO % o for o in OCUP) + ". "
               "Os acentos fazem parte do valor."))
    return h


def conteudo_b():
    h = []
    # 4
    h.append(H1("4. &nbsp;Primeira requisi\u00e7\u00e3o"))
    h.append(CODE("""curl -X POST "https://<url-base>/api/funcionarios.php" \\
  -H "X-Api-Key: <sua-chave>" \\
  -H "Content-Type: application/json" \\
  -d '{
        "matricula": "000123",
        "nome":      "Angelo da Silva",
        "cpf":       "529.982.247-25",
        "empresa":   "RAZAO SOCIAL DA EMPRESA",
        "ocupacao":  "Funcion\u00e1rio",
        "admissao":  "02/01/2026"
      }'"""))
    h.append(Spacer(1, 8))
    h.append(P("Resposta:"))
    h.append(CODE("""{
  "ok": true,
  "recebidos": 1, "criados": 1, "atualizados": 0, "recusados": 0,
  "itens": [
    { "posicao": 0, "matricula": "123", "resultado": "criado",
      "enti_nb_id": 207, "user_nb_id": 163, "login": "123" }
  ]
}"""))
    h.append(Spacer(1, 8))
    h.append(TABELA(["Campo da resposta", "Significado"], [
        ["posicao", "\u00cdndice do item no envio, a partir de zero. Use para casar a resposta "
                    "com o que voc\u00ea mandou."],
        ["matricula", "A matr\u00edcula <b>como ficou gravada</b>, j\u00e1 normalizada "
                      "(<font face=\"Mono\" size=\"8\">000123</font> \u2192 "
                      "<font face=\"Mono\" size=\"8\">123</font>). Guarde esta, n\u00e3o a que enviou."],
        ["resultado", "criado, atualizado ou recusado."],
        ["enti_nb_id", "Identificador do funcion\u00e1rio no Gest\u00e3o de Ponto."],
        ["user_nb_id", "Identificador do usu\u00e1rio de acesso criado junto."],
        ["login", "Login gerado para o funcion\u00e1rio."],
        ["erros", "Presente apenas em itens recusados: a lista de motivos."],
    ], [32 * mm, 133 * mm], mono_cols=(0,)))

    # 5
    h.append(H1("5. &nbsp;Envio em lote"))
    h.append(P("At\u00e9 <b>500 funcion\u00e1rios por chamada</b>, dentro de "
               + (MONO % "funcionarios") + ":"))
    h.append(CODE("""{
  "funcionarios": [
    { "matricula": "000123", "nome": "...", "...": "..." },
    { "matricula": "000124", "nome": "...", "...": "..." }
  ]
}"""))
    h.append(Spacer(1, 8))
    h.append(P("A resposta traz um item por funcion\u00e1rio, na mesma ordem, com os totais de "
               + (MONO % "criados") + ", " + (MONO % "atualizados") + " e "
               + (MONO % "recusados") + ". Acima de 500 a chamada \u00e9 recusada com <b>413</b>."))

    # 6
    h.append(H1("6. &nbsp;Reenvio do mesmo funcion\u00e1rio"))
    h.append(P("A <b>matr\u00edcula \u00e9 a chave</b>. Se ela j\u00e1 existir, a API <b>n\u00e3o duplica "
               "e n\u00e3o sobrescreve</b>: preenche apenas os campos que estiverem vazios e "
               "informa quais foram."))
    h.append(CODE("""{ "resultado": "atualizado", "enti_nb_id": 207,
  "campos_preenchidos": ["enti_tx_fone1", "enti_tx_email"] }"""))
    h.append(Spacer(1, 8))
    h.append(P("Na pr\u00e1tica, a opera\u00e7\u00e3o \u00e9 <b>idempotente</b>: a mesma carga pode ser "
               "reenviada quantas vezes for preciso, inclusive depois de uma falha de rede, "
               "sem criar duplicatas nem desfazer ajustes feitos dentro do sistema."))
    h.append(Spacer(1, 4))
    h.append(AVISO("A contrapartida: corre\u00e7\u00e3o na origem n\u00e3o se propaga.",
                   "Se um dado foi enviado errado e j\u00e1 est\u00e1 gravado, reenvi\u00e1-lo corrigido "
                   "<b>n\u00e3o</b> altera o valor, porque o campo deixou de estar vazio. "
                   "Corre\u00e7\u00f5es desse tipo precisam ser feitas no pr\u00f3prio sistema."))
    return h


def conteudo_c():
    h = []
    # 7
    h.append(H1("7. &nbsp;Formatos aceitos"))
    h.append(P("A API normaliza o que recebe. Vale mandar o dado como ele existe na origem, "
               "sem tratar antes."))
    h.append(TABELA(["Tipo", "O que mandar", "Como fica gravado"], [
        ["Data", "<font face=\"Mono\" size=\"8\">\"2026-01-02\"</font> ou "
                 "<font face=\"Mono\" size=\"8\">\"02/01/2026\"</font>",
         "<font face=\"Mono\" size=\"8\">2026-01-02</font>"],
        ["Decimal", "<font face=\"Mono\" size=\"8\">\"R$ 2.890,40\"</font>, "
                    "<font face=\"Mono\" size=\"8\">\"2890,40\"</font> ou "
                    "<font face=\"Mono\" size=\"8\">2890.40</font>",
         "<font face=\"Mono\" size=\"8\">2890.40</font>"],
        ["Documento", "<font face=\"Mono\" size=\"8\">\"131.45678.90-1\"</font>",
         "<font face=\"Mono\" size=\"8\">13145678901</font> \u2014 a m\u00e1scara \u00e9 descartada"],
        ["Matr\u00edcula", "<font face=\"Mono\" size=\"8\">\"000123\"</font>",
         "<font face=\"Mono\" size=\"8\">123</font> \u2014 zeros \u00e0 esquerda removidos"],
        ["Id ou nome", "<font face=\"Mono\" size=\"8\">\"3\"</font> ou "
                       "<font face=\"Mono\" size=\"8\">\"Transporte\"</font>",
         "O id correspondente"],
    ], [26 * mm, 72 * mm, 67 * mm], mono_cols=()))
    h.append(Spacer(1, 7))
    h.append(LI("<b>Campo vazio \u00e9 ignorado</b>, n\u00e3o gravado como texto em branco. "
                "N\u00e3o \u00e9 preciso omitir o campo: mandar "
                + (MONO % '""') + " tem o mesmo efeito."))
    h.append(LI("<b>Data ou decimal mal formatado \u00e9 recusado</b>, com o nome do campo na "
                "mensagem. A API n\u00e3o grava nulo no lugar nem tenta adivinhar."))
    h.append(LI("Campos <b>Id ou nome</b> exigem correspond\u00eancia <b>exata</b> do nome "
                "(mai\u00fasculas e min\u00fasculas n\u00e3o importam). Na d\u00favida, use o id."))

    # 8
    h.append(PageBreak())
    h.append(H1("8. &nbsp;Campos opcionais"))
    h.append(P("Todos podem vir no mesmo objeto do cadastro. Nenhum \u00e9 exigido."))
    mapa_grupos = {}
    for c in CAMPOS:
        if c["chave"] in OBRIG:
            continue
        mapa_grupos.setdefault(c["grupo"], []).append(c)
    for grupo, itens in mapa_grupos.items():
        # Titulo e tabela viajam juntos, para o titulo nunca sobrar sozinho no
        # rodape. Quando o grupo nao cabe numa pagina, o proprio ReportLab
        # divide a tabela e repete o cabecalho dela.
        h.append(KeepTogether([
            H2(GRUPO_TITULO.get(grupo, grupo)),
            TABELA(["Campo", "Tipo", "Observa\u00e7\u00e3o"],
                   [linha_campo(c) for c in itens],
                   [46 * mm, 22 * mm, 97 * mm], mono_cols=()),
        ]))
        h.append(Spacer(1, 4))

    # 9
    h.append(H1("9. &nbsp;Respostas e erros"))
    h.append(AVISO("Item recusado n\u00e3o muda o c\u00f3digo HTTP.",
                   "Uma chamada processada responde <b>200</b> mesmo que todos os itens tenham "
                   "sido recusados. Sempre verifique " + (MONO % "recusados") +
                   " e o " + (MONO % "resultado") + " de cada item \u2014 nunca apenas o status HTTP."))
    h.append(Spacer(1, 8))
    h.append(TABELA(["C\u00f3digo", "Significado", "O que fazer"], [
        ["200", "Chamada processada.", "Conferir o resultado item a item."],
        ["400", "Corpo n\u00e3o \u00e9 JSON v\u00e1lido.", "Revisar a serializa\u00e7\u00e3o e o Content-Type."],
        ["401", "Chave ausente ou incorreta.", "Conferir o cabe\u00e7alho X-Api-Key."],
        ["405", "M\u00e9todo n\u00e3o permitido.", "Usar POST para cadastrar."],
        ["413", "Mais de 500 por chamada.", "Dividir em lotes menores."],
        ["500", "Erro interno.", "N\u00e3o reenviar em la\u00e7o. Acionar a TECH PS."],
        ["503", "Servi\u00e7o indispon\u00edvel.", "Tentar de novo mais tarde, com espera crescente."],
    ], [16 * mm, 62 * mm, 87 * mm], mono_cols=()))
    h.append(Spacer(1, 9))
    h.append(H2("Motivos de recusa de um item"))
    h.append(P("Chegam em " + (MONO % "erros") + ", como lista de texto. Um item pode ter "
               "mais de um motivo ao mesmo tempo."))
    for m in [
        "Campo obrigat\u00f3rio ausente: &lt;campo&gt;.",
        "Campo &lt;campo&gt; em formato inv\u00e1lido.",
        "CPF inv\u00e1lido.",
        "Ocupa\u00e7\u00e3o inv\u00e1lida. Use: Motorista, Ajudante, Funcion\u00e1rio, Terceirizado.",
        "Status inv\u00e1lido. Use ativo ou inativo.",
        "Matr\u00edcula com mais de 11 caracteres.",
        "RG com menos de 3 d\u00edgitos.",
        "Empresa n\u00e3o encontrada entre as ativas.",
        "Par\u00e2metro de jornada n\u00e3o encontrado entre os ativos.",
        "Par\u00e2metro de jornada n\u00e3o informado e a empresa n\u00e3o tem par\u00e2metro padr\u00e3o.",
        "Status inativo exige a data de desligamento.",
        "Desligamento anterior a hoje n\u00e3o combina com status ativo.",
        "Login j\u00e1 existe entre os usu\u00e1rios ativos: &lt;login&gt;.",
        "Cidade / Setor / Subsetor / Cargo n\u00e3o encontrado(a): &lt;valor&gt;.",
    ]:
        h.append(LI(MONO % m))

    # 10
    h.append(H1("10. &nbsp;Recomenda\u00e7\u00f5es de integra\u00e7\u00e3o"))
    h.append(LI("<b>Comece pelo </b>" + (MONO % "?recurso=status") + ". Confirma a chave "
                "e a URL sem gravar nada."))
    h.append(LI("<b>Guarde a matr\u00edcula devolvida</b>, n\u00e3o a enviada. \u00c9 ela que identifica "
                "o funcion\u00e1rio nos pr\u00f3ximos envios."))
    h.append(LI("<b>Registre a resposta inteira</b> de cada chamada. Como o item recusado n\u00e3o "
                "altera o status HTTP, o corpo \u00e9 o \u00fanico lugar onde o motivo aparece."))
    h.append(LI("<b>Lotes de 100 a 200</b> costumam equilibrar bem desempenho e diagn\u00f3stico. "
                "O limite \u00e9 500, mas lote menor facilita identificar o que falhou."))
    h.append(LI("<b>Reenvio \u00e9 seguro.</b> Em caso de timeout sem resposta, reenvie o mesmo "
                "lote: a matr\u00edcula impede duplicatas."))
    h.append(LI("<b>Trate 5xx com espera crescente</b>, nunca em la\u00e7o imediato."))
    h.append(Spacer(1, 10))
    h.append(P("D\u00favidas sobre a integra\u00e7\u00e3o, a chave de acesso ou a URL do ambiente: "
               "falar com a equipe da TECH PS.", st("f", fontSize=9, textColor=SUAVE)))
    return h


def construir():
    return montar_documento(
        SAIDA,
        conteudo() + conteudo_b() + conteudo_c(),
        titulo_pdf="API de Cadastro de Funcionario - Guia de Integracao",
        cabecalho="API de Cadastro de Funcion\u00e1rio  \u00b7  Guia de integra\u00e7\u00e3o",
        rodape_esq="TECH PS \u00b7 Gest\u00e3o de Ponto",
        assunto="Guia de integracao da API de cadastro de funcionario")


if __name__ == "__main__":
    caminho = construir()
    print("gerado:", caminho, os.path.getsize(caminho), "bytes")
