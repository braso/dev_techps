# Checklist — módulo TechPS

Módulo de **checklist veicular** do TechPS, inspirado no projeto
[DSS](https://github.com/transp-admir/dss/tree/main/app) (Flask/MySQL).
A referência foi analisada no commit `01ccad7` (23/11/2025).

## Status

- [x] Análise do DSS e mapeamento funcional
- [x] Plano de implementação (v1.1)
- [x] Apresentação HTML
- [x] Projeto e 24 cards de desenvolvimento no Task64
- [ ] Implementação (C0 → F0–F6)

> O código do módulo ainda não foi criado. Esta pasta contém apenas a
> documentação de planejamento.

## Documentos

- [Plano de implementação](PLANO_IMPLEMENTACAO_CHECKLIST.md)
- [Apresentação HTML](../../html/PLANO_CHECKLIST_APRESENTACAO.html)

## Board (Task64)

Projeto **TechPS — Módulo Checklist** (id 12), com 8 listas de fluxo:
<https://tasks.64solucoes.bid/projects/12/views/56>

| Grupo | Cards | Entrega |
|---|---|---|
| C0 | CHK-202612-001 | Decisões e mapeamento DSS → TechPS |
| F0 | CHK-202612-002 | Fundação, banco, menu e permissões |
| F1 | CHK-202612-003 a 005 | Modelos, itens/subitens e extintores |
| F2 | CHK-202612-006 a 010 | Motorista, preenchimento, assinaturas e duplicidade |
| F3 | CHK-202612-011 a 013 | Acompanhamento, indisponibilidade e isenção |
| F4 | CHK-202612-014 a 016 | Pendências, tela e API/webhook |
| F5 | CHK-202612-017 a 019 | Relatórios consolidado/diário e PDF |
| F6 | CHK-202612-020 a 024 | Configurações, segurança, testes, piloto e importação |

### Como o board funciona

Cada card representa **uma funcionalidade/entrega**, não uma etapa. O mesmo card
percorre as 8 listas:

1. Entrada / Triagem
2. Refinamento / Ready
3. Em Desenvolvimento
4. Review / CI
5. QA / UAT
6. Pronto para Produção
7. Entregue / Monitoramento
8. Concluído

Se a funcionalidade for grande, ela é dividida em cards menores (como este
backlog de 24 cards). Não se cria um card novo para cada etapa.

## Estrutura planejada

```text
armazem_paraiba/checklist/
  bootstrap.php          # sessão, conexão, permissão e helpers
  migracoes.php          # tabelas, índices e menu
  index.php              # dashboard/lista de modelos
  modelo.php             # criar/editar modelo
  modelo_itens.php       # itens e subitens
  meus_checklists.php    # lista do motorista
  preencher.php          # preenchimento/visualização
  acompanhamento.php     # status diário/mensal por veículo
  pendencias.php         # pendências
  relatorios.php         # relatórios
  pdf.php                # geração de PDF
  configuracoes.php      # troca de veículo, webhook e retenção
  api.php                # AJAX autenticado
  assets/
    checklist.css
    checklist.js
    assinatura.js
  lib/
    checklist.php
    preenchimento.php
    pendencias.php
    relatorios.php
    seguranca.php
```

## Próximo passo

1. Fechar as decisões do **C0** (CHK-202612-001).
2. Implementar a fundação **F0** (CHK-202612-002): migrações, menu, permissões e helpers.
3. Seguir F1–F6 na ordem do plano.

## Referência DSS

- Repositório: <https://github.com/transp-admir/dss/tree/main/app>
- Commit analisado: `01ccad7` (23/11/2025).
- Modelos: `app/models.py` (bloco “MODELOS DE CHECKLIST”).
- Rotas: `app/routes.py`.
- Templates: `checklists.html`, `checklist_detalhe.html`,
  `motorista_lista_checklists.html`, `motorista_preencher_checklist.html`,
  `admin_pendencias.html`, `admin_acompanhamento_diario.html`,
  `admin_relatorios_consolidados.html`, `admin_relatorio_status_diario.html`.
- JS/CSS: `app/static/js/checklist.js`, `app/static/css/checklist.css`.
