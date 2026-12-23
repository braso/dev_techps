# -*- coding: utf-8 -*-
"""Gera o PDF com as instrucoes da API de cadastro de funcionario."""
import os
from reportlab.lib import colors
from reportlab.lib.enums import TA_LEFT
from reportlab.lib.pagesizes import A4
from reportlab.lib.styles import ParagraphStyle, getSampleStyleSheet
from reportlab.lib.units import mm
from reportlab.pdfbase import pdfmetrics
from reportlab.pdfbase.ttfonts import TTFont
from reportlab.platypus import (BaseDocTemplate, Frame, KeepTogether, NextPageTemplate,
                                PageBreak, PageTemplate, Paragraph, Spacer, Table,
                                TableStyle)

F = "C:/Windows/Fonts/"
pdfmetrics.registerFont(TTFont("Txt", F + "arial.ttf"))
pdfmetrics.registerFont(TTFont("TxtB", F + "arialbd.ttf"))
pdfmetrics.registerFont(TTFont("TxtI", F + "ariali.ttf"))
pdfmetrics.registerFont(TTFont("Mono", F + "consola.ttf"))
pdfmetrics.registerFont(TTFont("MonoB", F + "consolab.ttf"))
pdfmetrics.registerFontFamily("Txt", normal="Txt", bold="TxtB", italic="TxtI")

TINTA   = colors.HexColor("#1f2933")
SUAVE   = colors.HexColor("#52606d")
ACENTO  = colors.HexColor("#0b5f73")
LINHA   = colors.HexColor("#cbd2d9")
FUNDO   = colors.HexColor("#f4f6f8")
FUNDOCD = colors.HexColor("#f7f9fa")
ZEBRA   = colors.HexColor("#fbfcfc")
ALERTA  = colors.HexColor("#8a4b0a")
FUNDOAL = colors.HexColor("#fdf6ec")

ss = getSampleStyleSheet()

def st(name, **kw):
    base = dict(fontName="Txt", fontSize=9.5, leading=14, textColor=TINTA,
                alignment=TA_LEFT, spaceAfter=0, spaceBefore=0)
    base.update(kw)
    return ParagraphStyle(name, **base)

S_TITULO    = st("t",  fontName="TxtB", fontSize=23, leading=27, textColor=TINTA, spaceAfter=3)
S_SUB       = st("s",  fontSize=11.5, leading=16, textColor=SUAVE, spaceAfter=2)
S_H1        = st("h1", fontName="TxtB", fontSize=14.5, leading=18, textColor=ACENTO,
                 spaceBefore=16, spaceAfter=6)
S_H2        = st("h2", fontName="TxtB", fontSize=11, leading=15, textColor=TINTA,
                 spaceBefore=11, spaceAfter=4)
S_P         = st("p",  spaceAfter=6)
S_LI        = st("li", leftIndent=12, bulletIndent=2, spaceAfter=3)
S_CODE      = st("c",  fontName="Mono", fontSize=8.5, leading=12.5, textColor=TINTA)
S_TH        = st("th", fontName="TxtB", fontSize=8.5, leading=11.5, textColor=colors.white)
S_TD        = st("td", fontSize=8.5, leading=11.5)
S_TDM       = st("tdm", fontName="Mono", fontSize=8, leading=11.5)
S_NOTA      = st("n",  fontSize=9, leading=13, textColor=ALERTA)
S_RODAPE    = st("r",  fontSize=7.5, leading=10, textColor=SUAVE)

def P(txt, s=S_P):
    return Paragraph(txt, s)

def H1(txt):
    return Paragraph(txt, S_H1)

def H2(txt):
    return Paragraph(txt, S_H2)

def LI(txt):
    return Paragraph(txt, S_LI, bulletText="\u2022")

def CODE(txt, fundo=FUNDOCD):
    """Bloco de codigo: cada linha vira uma celula, para nao quebrar o alinhamento."""
    linhas = [[Paragraph(l.replace("&", "&amp;").replace("<", "&lt;").replace(">", "&gt;")
                         .replace(" ", "&nbsp;") or "&nbsp;", S_CODE)]
              for l in txt.strip("\n").split("\n")]
    t = Table(linhas, colWidths=[165 * mm])
    t.setStyle(TableStyle([
        ("BACKGROUND",   (0, 0), (-1, -1), fundo),
        ("BOX",          (0, 0), (-1, -1), 0.6, LINHA),
        ("LEFTPADDING",  (0, 0), (-1, -1), 8),
        ("RIGHTPADDING", (0, 0), (-1, -1), 8),
        ("TOPPADDING",   (0, 0), (-1, -1), 0.6),
        ("BOTTOMPADDING",(0, 0), (-1, -1), 0.6),
        ("TOPPADDING",   (0, 0), (-1, 0), 6),
        ("BOTTOMPADDING",(0, -1), (-1, -1), 6),
    ]))
    return t

def TABELA(cabecalho, linhas, larguras, mono_cols=(0,)):
    dados = [[Paragraph(c, S_TH) for c in cabecalho]]
    for ln in linhas:
        dados.append([Paragraph(c, S_TDM if i in mono_cols else S_TD)
                      for i, c in enumerate(ln)])
    t = Table(dados, colWidths=larguras, repeatRows=1, hAlign="LEFT")
    estilo = [
        ("BACKGROUND",   (0, 0), (-1, 0), ACENTO),
        ("VALIGN",       (0, 0), (-1, -1), "TOP"),
        ("GRID",         (0, 0), (-1, -1), 0.4, LINHA),
        ("LEFTPADDING",  (0, 0), (-1, -1), 6),
        ("RIGHTPADDING", (0, 0), (-1, -1), 6),
        ("TOPPADDING",   (0, 0), (-1, -1), 4),
        ("BOTTOMPADDING",(0, 0), (-1, -1), 4),
    ]
    for i in range(1, len(dados)):
        if i % 2 == 0:
            estilo.append(("BACKGROUND", (0, i), (-1, i), ZEBRA))
    t.setStyle(TableStyle(estilo))
    return t

def AVISO(titulo, corpo):
    t = Table([[Paragraph("<b>%s</b>&nbsp; %s" % (titulo, corpo), S_NOTA)]],
              colWidths=[165 * mm], hAlign="LEFT")
    t.setStyle(TableStyle([
        ("BACKGROUND",   (0, 0), (-1, -1), FUNDOAL),
        ("BOX",          (0, 0), (-1, -1), 0.6, colors.HexColor("#e8c89a")),
        ("LINEBEFORE",   (0, 0), (0, -1), 2.2, ALERTA),
        ("LEFTPADDING",  (0, 0), (-1, -1), 9),
        ("RIGHTPADDING", (0, 0), (-1, -1), 9),
        ("TOPPADDING",   (0, 0), (-1, -1), 7),
        ("BOTTOMPADDING",(0, 0), (-1, -1), 7),
    ]))
    return t


# ---------------------------------------------------------------- conteudo
# Raiz do repositorio: este arquivo mora em docs/, entao sobe um nivel.
REPO = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
SAIDA = os.path.join(REPO, "docs", "API_Cadastro_Funcionario.pdf")

def md_inline(t):
    """`codigo` -> <font Mono>, **negrito** -> <b>, escapando o resto."""
    import re
    t = t.replace("&", "&amp;").replace("<", "&lt;").replace(">", "&gt;")
    t = re.sub(r"\*\*(.+?)\*\*", r"<b>\1</b>", t)
    t = re.sub(r"`(.+?)`", r'<font face="Mono" size="8">\1</font>', t)
    return t

def tabela_campos_opcionais():
    """Le a tabela direto do README, para o PDF nao divergir dele."""
    import re
    caminho = os.path.join(REPO, "armazem_paraiba", "api", "README.md")
    with open(caminho, encoding="utf-8") as f:
        texto = f.read()
    bloco = texto.split("## Campos opcionais", 1)[1]
    linhas = []
    for ln in bloco.split("\n"):
        ln = ln.strip()
        if not ln.startswith("|"):
            if linhas:
                break
            continue
        cels = [c.strip() for c in ln.strip("|").split("|")]
        if len(cels) != 4 or set(cels[0]) <= set("-: "):
            continue
        if cels[0].lower().startswith("campo"):
            continue
        linhas.append([md_inline(c) for c in cels])
    return linhas

CAMPOS_OPC = tabela_campos_opcionais()
assert len(CAMPOS_OPC) > 40, "tabela de campos opcionais nao foi lida: %d" % len(CAMPOS_OPC)


def conteudo():
    h = []
    # ---------------- capa / abertura
    h.append(P("TECH PS &nbsp;\u00b7&nbsp; Gest\u00e3o de Ponto", st("k", fontName="TxtB",
               fontSize=9, textColor=ACENTO, spaceAfter=10)))
    h.append(P("API de Cadastro de Funcion\u00e1rio", S_TITULO))
    h.append(P("Instru\u00e7\u00f5es de integra\u00e7\u00e3o \u2014 receber funcion\u00e1rios de outro sistema "
               "e cadastr\u00e1-los no Gest\u00e3o de Ponto", S_SUB))
    h.append(Spacer(1, 4))
    h.append(Table([[Paragraph("Vers\u00e3o 1.0 &nbsp;\u00b7&nbsp; 23 de dezembro de 2026 &nbsp;\u00b7&nbsp; "
                               "documento t\u00e9cnico para o integrador", S_RODAPE)]],
                   colWidths=[165 * mm], style=TableStyle([
                       ("LINEABOVE", (0, 0), (-1, 0), 0.8, LINHA),
                       ("TOPPADDING", (0, 0), (-1, 0), 6),
                       ("LEFTPADDING", (0, 0), (-1, -1), 0)])))
    h.append(Spacer(1, 10))
    h.append(P("Esta API recebe funcion\u00e1rios de outro sistema e os cadastra aqui. Foi feita para "
               "alimentar uma automa\u00e7\u00e3o: aceita um funcion\u00e1rio ou um lote, responde item a item "
               "e <b>nunca derruba o lote inteiro</b> por causa de um registro ruim.", S_P))

    # ---------------- 1. rota
    h.append(H1("1. &nbsp;A rota"))
    h.append(CODE("POST  https://<dominio>/<pasta-do-cliente>/api/funcionarios"))
    h.append(Spacer(1, 6))
    h.append(P("Exemplo real, no cliente Cirne Pneus:"))
    h.append(CODE("POST  https://techpsgj.com.br/gestaodeponto/\n"
                  "      cirne_pneus_comercio_e_servicos_ltda/api/funcionarios"))
    h.append(Spacer(1, 6))
    h.append(P("Tamb\u00e9m responde em <font face=\"Mono\" size=\"8\">/api/funcionarios.php</font>. "
               "As duas formas funcionam \u2014 o <font face=\"Mono\" size=\"8\">.htaccess</font> do "
               "sistema reescreve a URL sem extens\u00e3o."))
    h.append(P("Mais dois endere\u00e7os, s\u00f3 de leitura, para quem est\u00e1 integrando se testar sozinho:"))
    h.append(CODE("GET  .../api/funcionarios?recurso=status   \u2192 confere se a chave esta valendo\n"
                  "GET  .../api/funcionarios?recurso=campos   \u2192 devolve os campos aceitos"))

    # ---------------- 2. autenticacao
    h.append(H1("2. &nbsp;Autentica\u00e7\u00e3o"))
    h.append(P("A chave vai <b>no header</b>, nunca na URL \u2014 URL fica gravada em log de acesso, "
               "no hist\u00f3rico do navegador e no <font face=\"Mono\" size=\"8\">Referer</font>."))
    h.append(CODE("X-Api-Key: <a chave combinada>"))
    h.append(Spacer(1, 6))
    h.append(P("Sem chave ou com chave errada, a resposta \u00e9 <b>401</b> e <b>nada \u00e9 lido do banco</b> \u2014 "
               "a confer\u00eancia acontece antes de abrir conex\u00e3o."))
    h.append(H2("O que precisa estar no .env do cliente"))
    h.append(TABELA(["Vari\u00e1vel", "Para qu\u00ea"], [
        ["FUNCIONARIOS_API_KEY",
         "A chave que o integrador manda no header. <b>Obrigat\u00f3ria</b> \u2014 sem ela a API "
         "devolve 500 e registra o motivo no log."],
        ["FUNCIONARIOS_API_USER_ID",
         "Id do usu\u00e1rio que assina os cadastros (vai para "
         "<font face=\"Mono\" size=\"8\">enti_nb_userCadastro</font>). Opcional, mas \u00e9 o que "
         "permite saber depois que o registro veio da API."],
        ["FUNCIONARIOS_CORS_ORIGIN",
         "Opcional, s\u00f3 se a chamada partir de um navegador."],
    ], [58 * mm, 107 * mm]))
    h.append(Spacer(1, 7))
    h.append(AVISO("Gere a chave fora do reposit\u00f3rio.",
                   "Algo como <font face=\"Mono\" size=\"8\">openssl rand -hex 24</font>. O arquivo "
                   "<font face=\"Mono\" size=\"8\">.env</font> n\u00e3o entra no Git, e o "
                   "<font face=\"Mono\" size=\"8\">.htaccess</font> j\u00e1 bloqueia o acesso a ele pela web."))

    # ---------------- 3. minimo
    h.append(H1("3. &nbsp;O m\u00ednimo para cadastrar: 6 campos"))
    h.append(CODE("""{
  "matricula": "000123",
  "nome":      "Angelo da Silva",
  "cpf":       "529.982.247-25",
  "empresa":   "CIRNE PNEUS COMERCIO E SERVICOS LTDA",
  "ocupacao":  "Funcion\u00e1rio",
  "admissao":  "02/01/2026"
}"""))
    h.append(Spacer(1, 8))
    h.append(TABELA(["Campo", "Observa\u00e7\u00e3o"], [
        ["matricula", "\u00c9 a <b>chave</b>: \u00e9 por ela que a API decide se cria ou completa. "
                      "M\u00e1x. 11 caracteres. Zeros \u00e0 esquerda s\u00e3o removidos "
                      "(<font face=\"Mono\" size=\"8\">000123</font> vira "
                      "<font face=\"Mono\" size=\"8\">123</font>), igual \u00e0 tela."],
        ["nome", "Texto livre."],
        ["cpf", "Com ou sem m\u00e1scara. Recusa CPF inv\u00e1lido <b>e</b> as sequ\u00eancias repetidas "
                "(<font face=\"Mono\" size=\"8\">000.000.000-00</font>, "
                "<font face=\"Mono\" size=\"8\">111.111.111-11</font>\u2026), que o resto do sistema aceita."],
        ["empresa", "Id, nome ou nome fantasia, entre as <b>ativas</b>. N\u00e3o existe empresa padr\u00e3o: "
                    "se n\u00e3o resolver, o item \u00e9 recusado."],
        ["ocupacao", "<font face=\"Mono\" size=\"8\">Motorista</font>, "
                     "<font face=\"Mono\" size=\"8\">Ajudante</font>, "
                     "<font face=\"Mono\" size=\"8\">Funcion\u00e1rio</font> ou "
                     "<font face=\"Mono\" size=\"8\">Terceirizado</font>."],
        ["admissao", "<font face=\"Mono\" size=\"8\">AAAA-MM-DD</font> ou "
                     "<font face=\"Mono\" size=\"8\">DD/MM/AAAA</font>."],
    ], [26 * mm, 139 * mm]))
    return h


def conteudo_b():
    h = []
    # ---------------- 4. exemplo
    h.append(H1("4. &nbsp;Exemplo completo"))
    h.append(CODE("""BASE="https://techpsgj.com.br/gestaodeponto/cirne_pneus_comercio_e_servicos_ltda"

curl -X POST "$BASE/api/funcionarios" \\
  -H "X-Api-Key: SUA_CHAVE" \\
  -H "Content-Type: application/json" \\
  -d '{
        "matricula": "000123",
        "nome":      "Angelo da Silva",
        "cpf":       "529.982.247-25",
        "empresa":   "CIRNE PNEUS COMERCIO E SERVICOS LTDA",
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
    h.append(P("Repare que a <font face=\"Mono\" size=\"8\">matricula</font> volta <b>normalizada</b>: "
               "\u00e9 assim que ela ficou gravada."))

    # ---------------- 5. lote
    h.append(H1("5. &nbsp;Lote"))
    h.append(P("At\u00e9 <b>500 por chamada</b>. Mesmo formato, dentro de "
               "<font face=\"Mono\" size=\"8\">funcionarios</font>:"))
    h.append(CODE('{ "funcionarios": [ { "matricula": "...", "...": "..." }, { "...": "..." } ] }'))
    h.append(Spacer(1, 6))
    h.append(P("Cada item \u00e9 gravado na <b>sua pr\u00f3pria transa\u00e7\u00e3o</b> e tem o seu pr\u00f3prio "
               "resultado. Um item ruim \u00e9 recusado sozinho; os outros entram."))

    # ---------------- 6. o que a API faz
    h.append(H1("6. &nbsp;O que a API faz por voc\u00ea"))
    h.append(H2("Preenche o que a origem n\u00e3o tem como saber"))
    h.append(P("Se <font face=\"Mono\" size=\"8\">parametro</font> n\u00e3o vier, herda o par\u00e2metro de "
               "jornada da empresa. Jornada semanal, s\u00e1bado e os percentuais de hora extra s\u00e3o "
               "herdados do par\u00e2metro quando n\u00e3o vierem."))
    h.append(H2("Cria o login junto"))
    h.append(LI("<font face=\"Mono\" size=\"8\">login</font> = o que voc\u00ea mandar, ou a "
                "<b>matr\u00edcula</b> se n\u00e3o mandar nada."))
    h.append(LI("<font face=\"Mono\" size=\"8\">senha</font> = <b>md5 do CPF</b>, igual ao que a tela faz, "
                "para o funcion\u00e1rio importado ficar igual a todos os outros. Mandando "
                "<font face=\"Mono\" size=\"8\">senha</font> no payload, usa a sua."))
    h.append(Spacer(1, 4))
    h.append(H2("N\u00e3o cria perfil de acesso"))
    h.append(P("Isso continua sendo feito em <i>Permiss\u00f5es de Usu\u00e1rio</i>. O funcion\u00e1rio entra "
               "enxergando s\u00f3 o que o n\u00edvel dele permite."))

    # ---------------- 7. matricula existente
    h.append(H1("7. &nbsp;Se a matr\u00edcula j\u00e1 existe"))
    h.append(P("N\u00e3o duplica e <b>n\u00e3o sobrescreve</b>: completa apenas os campos que est\u00e3o vazios. "
               "A resposta diz quais foram:"))
    h.append(CODE("""{ "resultado": "atualizado", "enti_nb_id": 207,
  "campos_preenchidos": ["enti_tx_fone1", "enti_tx_email"] }"""))
    h.append(Spacer(1, 8))
    h.append(AVISO("Isso \u00e9 de prop\u00f3sito, e tem contrapartida.",
                   "A automa\u00e7\u00e3o pode rodar de novo sem desfazer corre\u00e7\u00e3o feita \u00e0 m\u00e3o aqui dentro. "
                   "Em troca, dado <b>corrigido na origem</b> tamb\u00e9m n\u00e3o entra, porque o campo "
                   "aqui n\u00e3o est\u00e1 vazio."))

    # ---------------- 8. campos opcionais
    h.append(PageBreak())
    h.append(H1("8. &nbsp;Campos opcionais"))
    h.append(P("Qualquer um deles pode vir junto, no mesmo objeto. Campo vazio \u00e9 ignorado, "
               "n\u00e3o gravado como texto em branco. S\u00e3o <b>%d</b> campos." % len(CAMPOS_OPC)))
    h.append(TABELA(["Campo", "Coluna", "Tipo", "Normaliza\u00e7\u00e3o"], CAMPOS_OPC,
                    [45 * mm, 63 * mm, 20 * mm, 37 * mm], mono_cols=(0, 1)))
    h.append(Spacer(1, 8))
    h.append(P("Nos campos marcados como <b>id</b> d\u00e1 para mandar o id <b>ou o nome</b>: "
               "<font face=\"Mono\" size=\"8\">cidade</font>, "
               "<font face=\"Mono\" size=\"8\">cnh_cidade</font>, "
               "<font face=\"Mono\" size=\"8\">setor</font>, "
               "<font face=\"Mono\" size=\"8\">subsetor</font> e "
               "<font face=\"Mono\" size=\"8\">cargo</font> s\u00e3o resolvidos pelas duas formas."))
    h.append(P("Mais dois que n\u00e3o aparecem na tabela por n\u00e3o serem colunas da entidade: "
               "<font face=\"Mono\" size=\"8\">login</font> e "
               "<font face=\"Mono\" size=\"8\">senha</font>."))
    h.append(Spacer(1, 6))
    h.append(AVISO("Campos com m\u00e1scara num\u00e9rica perdem as letras.",
                   "<font face=\"Mono\" size=\"8\">pis</font>, "
                   "<font face=\"Mono\" size=\"8\">ctps_numero</font>, "
                   "<font face=\"Mono\" size=\"8\">ctps_serie</font>, "
                   "<font face=\"Mono\" size=\"8\">titulo_numero</font>, "
                   "<font face=\"Mono\" size=\"8\">titulo_zona</font>, "
                   "<font face=\"Mono\" size=\"8\">titulo_secao</font>, "
                   "<font face=\"Mono\" size=\"8\">reservista</font>, "
                   "<font face=\"Mono\" size=\"8\">rg</font> e "
                   "<font face=\"Mono\" size=\"8\">registro_funcional</font> guardam <b>s\u00f3 d\u00edgitos</b>. "
                   "<font face=\"Mono\" size=\"8\">\"RF-2026-00910\"</font> \u00e9 gravado como "
                   "<font face=\"Mono\" size=\"8\">202600910</font>. N\u00e3o \u00e9 defeito: \u00e9 o mesmo que a tela "
                   "de cadastro faz com esses campos. Se a origem usa letra nesses n\u00fameros, avise \u2014 "
                   "d\u00e1 para soltar a m\u00e1scara."))
    return h


def conteudo_c():
    h = []
    # ---------------- 9. erros
    h.append(H1("9. &nbsp;Erros"))
    _tab_erros = TABELA(["C\u00f3digo", "Quando"], [
        ["200", "A requisi\u00e7\u00e3o foi processada. <b>Olhe <font face=\"Mono\" size=\"8\">recusados</font> "
                "e o resultado de cada item</b> \u2014 item recusado n\u00e3o muda o c\u00f3digo HTTP."],
        ["400", "Corpo n\u00e3o \u00e9 JSON v\u00e1lido, ou <font face=\"Mono\" size=\"8\">recurso</font> "
                "desconhecido no GET."],
        ["401", "Chave ausente ou errada."],
        ["405", "M\u00e9todo diferente de GET, POST ou OPTIONS."],
        ["413", "Mais de 500 funcion\u00e1rios na mesma chamada."],
        ["500", "<font face=\"Mono\" size=\"8\">FUNCIONARIOS_API_KEY</font> n\u00e3o configurada, "
                "ou erro ao gravar."],
        ["503", "Banco indispon\u00edvel."],
    ], [18 * mm, 147 * mm])
    h.append(KeepTogether(_tab_erros))
    h.append(Spacer(1, 7))
    h.append(P("Mensagem de erro de banco vai para o <b>log do servidor</b>, n\u00e3o para a resposta: "
               "nome de tabela e de coluna \u00e9 mapa da casa para quem ataca."))

    h.append(H2("Motivos de recusa por item"))
    for m in [
        "Campo obrigat\u00f3rio ausente: &lt;campo&gt;.",
        "CPF inv\u00e1lido.",
        "Ocupa\u00e7\u00e3o inv\u00e1lida. Use: Motorista, Ajudante, Funcion\u00e1rio, Terceirizado.",
        "Status inv\u00e1lido. Use ativo ou inativo.",
        "Matr\u00edcula com mais de 11 caracteres.",
        "RG com menos de 3 d\u00edgitos.",
        "Empresa n\u00e3o encontrada entre as ativas.",
        "Par\u00e2metro de jornada n\u00e3o encontrado entre os ativos.",
        "Par\u00e2metro de jornada n\u00e3o informado e a empresa n\u00e3o tem par\u00e2metro padr\u00e3o.",
        "Campo &lt;campo&gt; em formato inv\u00e1lido. \u2014 data ou decimal mal formatado. A API "
        "<b>recusa</b> em vez de gravar nulo calado, que \u00e9 o que a importa\u00e7\u00e3o por CSV faz.",
        "Status inativo exige a data de desligamento.",
        "Desligamento anterior a hoje n\u00e3o combina com status ativo.",
        "Login j\u00e1 existe entre os usu\u00e1rios ativos: &lt;login&gt;.",
    ]:
        if "\u2014" in m:
            cod, resto = m.split(" \u2014", 1)
            h.append(LI('<font face="Mono" size="8">%s</font> \u2014%s' % (cod, resto)))
        else:
            h.append(LI('<font face="Mono" size="8">%s</font>' % m))

    # ---------------- 10. teste
    h.append(H1("10. &nbsp;Teste de ponta a ponta j\u00e1 realizado"))
    h.append(P("Tudo abaixo foi <b>medido</b> contra a API rodando, no ambiente local "
               "(cliente <font face=\"Mono\" size=\"8\">armazem_paraiba</font>), n\u00e3o presumido."))
    h.append(TABELA(["O que foi enviado", "Resultado observado"], [
        ["Sem chave / chave errada", "401, e nada lido do banco"],
        ["Chave certa, <font face=\"Mono\" size=\"8\">?recurso=status</font>",
         "200, <font face=\"Mono\" size=\"8\">autenticado: true</font>"],
        ["S\u00f3 <font face=\"Mono\" size=\"8\">{\"nome\": \u2026}</font>",
         "Recusado, listando os 5 obrigat\u00f3rios ausentes"],
        ["CPF <font face=\"Mono\" size=\"8\">000.000.000-00</font> + ocupa\u00e7\u00e3o "
         "<font face=\"Mono\" size=\"8\">Chefe</font>",
         "Recusado: \u201cCPF inv\u00e1lido.\u201d + \u201cOcupa\u00e7\u00e3o inv\u00e1lida.\u201d"],
        ["Os 6 obrigat\u00f3rios, empresa <b>pelo nome</b>",
         "Criado: entidade + usu\u00e1rio de acesso, na mesma transa\u00e7\u00e3o"],
        ["Cadastro com <b>63 campos</b>, setor / subsetor / cargo / cidade <b>pelo nome</b>",
         "Criado, e os cinco nomes resolveram para o id certo"],
        ["Mesma matr\u00edcula, com <b>nome diferente</b>",
         "Atualizado: preencheu s\u00f3 os campos vazios; o nome <b>n\u00e3o</b> foi sobrescrito"],
        ["Lote de 4 (2 bons, 2 ruins)", "2 criados, 2 recusados, lote n\u00e3o caiu"],
        ["<font face=\"Mono\" size=\"8\">\"02/01/2026\"</font>",
         "Gravou <font face=\"Mono\" size=\"8\">2026-01-02</font>"],
        ["<font face=\"Mono\" size=\"8\">\"03-15-2026\"</font>",
         "<b>Recusado</b>: \u201cCampo admissao em formato inv\u00e1lido.\u201d"],
        ["<font face=\"Mono\" size=\"8\">\"R$ 2.350,90\"</font>",
         "Gravou <font face=\"Mono\" size=\"8\">2350.90</font>"],
        ["<font face=\"Mono\" size=\"8\">\"00009006\"</font>",
         "Gravou <font face=\"Mono\" size=\"8\">9006</font> e devolveu a matr\u00edcula normalizada"],
    ], [68 * mm, 97 * mm], mono_cols=()))
    h.append(Spacer(1, 7))
    h.append(P("No banco, ap\u00f3s a cria\u00e7\u00e3o: jornada e percentuais de hora extra herdados do "
               "par\u00e2metro da empresa, senha igual ao md5 do CPF, e "
               "<font face=\"Mono\" size=\"8\">enti_nb_userCadastro</font> com o id da vari\u00e1vel "
               "<font face=\"Mono\" size=\"8\">FUNCIONARIOS_API_USER_ID</font> \u2014 que \u00e9 como se "
               "identifica, depois, que o registro entrou pela API."))

    # ---------------- 11. producao
    h.append(H1("11. &nbsp;Para colocar em produ\u00e7\u00e3o"))
    h.append(P("A rota vai junto no deploy, mas <b>s\u00f3 come\u00e7a a responder depois da chave</b>. "
               "Por cliente:"))
    h.append(LI("Gerar uma chave pr\u00f3pria (<font face=\"Mono\" size=\"8\">openssl rand -hex 24</font>) "
                "e p\u00f4-la em <font face=\"Mono\" size=\"8\">FUNCIONARIOS_API_KEY</font>, no "
                "<font face=\"Mono\" size=\"8\">.env</font> daquela pasta."))
    LI_user = ("Definir <font face=\"Mono\" size=\"8\">FUNCIONARIOS_API_USER_ID</font> com o id de um "
               "usu\u00e1rio de servi\u00e7o, para os cadastros ficarem rastre\u00e1veis.")
    h.append(LI(LI_user))
    h.append(LI("Conferir com <font face=\"Mono\" size=\"8\">GET ?recurso=status</font> antes de "
                "entregar a chave ao integrador."))
    h.append(LI("<b>Chave por cliente, nunca uma s\u00f3 para todos</b> \u2014 cada pasta tem o seu "
                "<font face=\"Mono\" size=\"8\">.env</font>, e vazamento de uma n\u00e3o abre as outras."))
    h.append(Spacer(1, 8))
    h.append(P("O levantamento completo \u2014 todos os campos do cadastro, as regras de obrigatoriedade "
               "da tela e da importa\u00e7\u00e3o por CSV, e as armadilhas que esta API resolve \u2014 est\u00e1 em "
               "<font face=\"Mono\" size=\"8\">docs/cadastro_funcionario_api.html</font>. "
               "Um exemplo de payload com todos os campos preenchidos est\u00e1 em "
               "<font face=\"Mono\" size=\"8\">armazem_paraiba/api/exemplo_completo.json</font>.", S_P))
    return h


# ---------------------------------------------------------------- montagem
LARG, ALT = A4
MARG_X, MARG_SUP, MARG_INF = 22.5 * mm, 20 * mm, 18 * mm

def _rodape(canv, doc, com_cabecalho):
    canv.saveState()
    if com_cabecalho:
        canv.setFont("Txt", 7.5)
        canv.setFillColor(SUAVE)
        canv.drawString(MARG_X, ALT - 13 * mm,
                        "API de Cadastro de Funcion\u00e1rio  \u00b7  TECH PS \u2014 Gest\u00e3o de Ponto")
        canv.setStrokeColor(LINHA)
        canv.setLineWidth(0.5)
        canv.line(MARG_X, ALT - 15 * mm, LARG - MARG_X, ALT - 15 * mm)
    canv.setStrokeColor(LINHA)
    canv.setLineWidth(0.5)
    canv.line(MARG_X, MARG_INF - 1 * mm, LARG - MARG_X, MARG_INF - 1 * mm)
    canv.setFont("Txt", 7.5)
    canv.setFillColor(SUAVE)
    canv.drawString(MARG_X, MARG_INF - 6 * mm, "Documento interno TECH PS \u00b7 23/12/2026")
    canv.drawRightString(LARG - MARG_X, MARG_INF - 6 * mm, "P\u00e1gina %d" % doc.page)
    canv.restoreState()

def construir():
    doc = BaseDocTemplate(SAIDA, pagesize=A4,
                          leftMargin=MARG_X, rightMargin=MARG_X,
                          topMargin=MARG_SUP, bottomMargin=MARG_INF,
                          title="API de Cadastro de Funcionario - TECH PS Gestao de Ponto",
                          author="TECH PS", subject="Instrucoes de integracao da API de cadastro de funcionario")
    quadro_1 = Frame(MARG_X, MARG_INF, LARG - 2 * MARG_X, ALT - MARG_SUP - MARG_INF,
                     id="primeira", leftPadding=0, rightPadding=0, topPadding=0, bottomPadding=0)
    quadro_n = Frame(MARG_X, MARG_INF, LARG - 2 * MARG_X, ALT - MARG_SUP - MARG_INF - 8 * mm,
                     id="demais", leftPadding=0, rightPadding=0, topPadding=0, bottomPadding=0)
    doc.addPageTemplates([
        PageTemplate(id="primeira", frames=[quadro_1],
                     onPage=lambda c, d: _rodape(c, d, False)),
        PageTemplate(id="demais", frames=[quadro_n],
                     onPage=lambda c, d: _rodape(c, d, True)),
    ])
    story = [NextPageTemplate("demais")]
    story += conteudo()
    story += conteudo_b()
    story += conteudo_c()
    doc.build(story)
    return SAIDA

if __name__ == "__main__":
    caminho = construir()
    print("gerado:", caminho, os.path.getsize(caminho), "bytes")
