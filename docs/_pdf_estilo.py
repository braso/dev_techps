# -*- coding: utf-8 -*-
"""Estilo visual compartilhado pelos PDFs da documentacao (docs/gerar_pdf_*.py).

Fontes, cores, paragrafos, blocos de codigo, tabelas e caixas de aviso.
Separado para os dois PDFs nao divergirem de aparencia."""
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




# ---------------------------------------------------------------- montagem
LARG, ALT = A4
MARG_X, MARG_SUP, MARG_INF = 22.5 * mm, 20 * mm, 18 * mm

def montar_documento(saida, story, titulo_pdf, cabecalho, rodape_esq, assunto=""):
    """Monta o PDF: primeira pagina sem cabecalho, demais com; rodape numerado."""
    def pinta(canv, doc, com_cabecalho):
        canv.saveState()
        if com_cabecalho:
            canv.setFont("Txt", 7.5)
            canv.setFillColor(SUAVE)
            canv.drawString(MARG_X, ALT - 13 * mm, cabecalho)
            canv.setStrokeColor(LINHA)
            canv.setLineWidth(0.5)
            canv.line(MARG_X, ALT - 15 * mm, LARG - MARG_X, ALT - 15 * mm)
        canv.setStrokeColor(LINHA)
        canv.setLineWidth(0.5)
        canv.line(MARG_X, MARG_INF - 1 * mm, LARG - MARG_X, MARG_INF - 1 * mm)
        canv.setFont("Txt", 7.5)
        canv.setFillColor(SUAVE)
        canv.drawString(MARG_X, MARG_INF - 6 * mm, rodape_esq)
        canv.drawRightString(LARG - MARG_X, MARG_INF - 6 * mm, "P\u00e1gina %d" % doc.page)
        canv.restoreState()

    doc = BaseDocTemplate(saida, pagesize=A4,
                          leftMargin=MARG_X, rightMargin=MARG_X,
                          topMargin=MARG_SUP, bottomMargin=MARG_INF,
                          title=titulo_pdf, author="TECH PS", subject=assunto)
    quadro_1 = Frame(MARG_X, MARG_INF, LARG - 2 * MARG_X, ALT - MARG_SUP - MARG_INF,
                     id="primeira", leftPadding=0, rightPadding=0, topPadding=0, bottomPadding=0)
    quadro_n = Frame(MARG_X, MARG_INF, LARG - 2 * MARG_X, ALT - MARG_SUP - MARG_INF - 8 * mm,
                     id="demais", leftPadding=0, rightPadding=0, topPadding=0, bottomPadding=0)
    doc.addPageTemplates([
        PageTemplate(id="primeira", frames=[quadro_1], onPage=lambda c, d: pinta(c, d, False)),
        PageTemplate(id="demais",  frames=[quadro_n], onPage=lambda c, d: pinta(c, d, True)),
    ])
    doc.build([NextPageTemplate("demais")] + story)
    return saida
