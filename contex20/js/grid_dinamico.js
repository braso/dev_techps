/*Variáveis que devem estar definidas:
    dict[string] searchFields = {'nomeInput': 'campoBd'};
    dict[string] fields = {'Título': 'campoBd'};
    string queryBase;
*/
if(typeof searchFields === 'undefined' || typeof fields === 'undefined' || typeof queryBase === 'undefined'){
    console.error('grid_dinamico.js: searchFields, fields ou queryBase não foram definidos. Verifique se o gridDinamico() foi chamado corretamente.');
}

pageNumber = 1;
total = -1;
limit = 999999;
if(typeof orderCol === 'undefined'){
    orderCol = '';
}

const camposBd = Object.values(fields);

/* Nome com que a coluna chega do banco.

   O getTableInfo.php devolve cada linha indexada pelos nomes que o MySQL deu
   às colunas: o apelido, quando a expressão tem um ` AS `, e senão o texto da
   expressão INTEIRO, aspas inclusive. Ex.: "DATE_FORMAT(feri_tx_data,
   '%d/%m/%Y ')" chega com esse texto exato como chave.

   Por isso as aspas só podem sair de um nome simples de coluna (`campo`).
   Numa expressão elas fazem parte do nome da chave e também do SQL do ORDER
   BY: tirar as duas coisas era o motivo de a coluna aparecer vazia. */
const campoSqlBase = (expr) => {
    const texto = String(expr == null ? '' : expr).trim();
    const posAs = texto.indexOf(' AS ');
    if(posAs >= 0){
        return texto.substring(posAs + 4).replace(/[`'"]/g, '').trim();
    }
    if(texto.indexOf('(') >= 0){
        return texto;
    }
    return texto.replace(/[`'"]/g, '').trim();
};
const escapeHtmlAttr = (value) => {
    const s = String(value ?? '');
    return s
        .replace(/&/g, '&amp;')
        .replace(/"/g, '&quot;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/'/g, '&#39;');
};

const normalizarFiltroValores = (value) => {
    if(Array.isArray(value)){
        return value.map((item) => String(item ?? '').trim()).filter((item) => item.length > 0);
    }

    const texto = String(value ?? '').trim();
    if(texto === ''){
        return [];
    }

    return texto
        .split(',')
        .map((item) => item.trim())
        .filter((item) => item.length > 0);
};

const escapeSqlValue = (value) => {
    return String(value ?? '')
        .replace(/\\/g, '\\\\')
        .replace(/"/g, '\\"')
        .replace(/'/g, "\\'");
};

const montarCondicaoFiltro = (campo, nomeInput, value) => {
    const valores = normalizarFiltroValores(value);
    if(valores.length === 0){
        return '';
    }

    const nome = String(nomeInput ?? '');
    const primeiro = valores[0];

    if(nome.indexOf('_like') > 0){
        if(valores.length === 1){
            return ' AND ' + campo + ' LIKE "%'+escapeSqlValue(primeiro)+'%"';
        }
        return ' AND (' + valores.map((item) => campo + ' LIKE "%' + escapeSqlValue(item) + '%"').join(' OR ') + ')';
    }

    if(nome.indexOf('_cpf') > 0){
        const cpf = primeiro.replace(/[^0-9]/g, '');
        return ' AND ' + campo + ' = "' + escapeSqlValue(cpf) + '"';
    }

    if(nome.indexOf('_ge') > 0){
        return ' AND ' + campo + ' >= "' + escapeSqlValue(primeiro) + '"';
    }

    if(nome.indexOf('_g') > 0){
        return ' AND ' + campo + ' > "' + escapeSqlValue(primeiro) + '"';
    }

    if(nome.indexOf('_le') > 0){
        return ' AND ' + campo + ' <= "' + escapeSqlValue(primeiro) + '"';
    }

    if(nome.indexOf('_l') > 0){
        return ' AND ' + campo + ' < "' + escapeSqlValue(primeiro) + '"';
    }

    if(valores.length === 1){
        return ' AND ' + campo + ' = "' + escapeSqlValue(primeiro) + '"';
    }

    return ' AND ' + campo + ' IN ("' + valores.map((item) => escapeSqlValue(item)).join('","') + '")';
};
// FUNÇÃO PARA EXPORTAR O ESTADO ATUAL DA TABELA
function exportAllToCSV() {
    const btn = $('#btnExportCSV');
    const loading = $('#csvLoading');
    
    // Desabilita o botão e mostra loading
    btn.prop('disabled', true);
    loading.show();
    
    // Faz uma nova requisição para buscar TODOS os dados
    $.ajax({
        url: urlTableInfo,
        method: 'POST',
        data: {
            'query': [
                window.tableConfig.queryBase, 
                btoa(encodeURI(window.tableConfig.conditions)), 
                btoa(1000000), // 'all' para buscar todos os registros
                btoa(0) // offset 0
            ]
        },
        dataType: 'json',
        success: function(response) {
            if(!response || !Array.isArray(response.rows)){
                console.error('Resposta inválida ao exportar CSV:', response);
                alert('Erro: resposta inválida do servidor ao exportar.');
                return;
            }
            // Prepara os dados para CSV
            let csvContent = "\uFEFFsep=;\r\n";
            
            // Cabeçalhos
            const headers = Object.keys(window.tableConfig.fields).filter(key => key !== 'actions');
            csvContent += headers.map(header => 
                `"${header.replace(/"/g, '""')}"`
            ).join(';') + '\r\n';
            
            // Dados
            response.rows.forEach(row => {
                const rowData = [];
                
                // Itera sobre os headers para garantir a ordem correta das colunas
                headers.forEach(headerLabel => {
                    const dbField = campoSqlBase(window.tableConfig.fields[headerLabel]);
                    let value = row[dbField] != null ? row[dbField].toString() : '';
                    
                    // Remove todas as tags HTML
                    value = value.replace(/<[^>]*>/g, '');

                    const campo = dbField.toLowerCase();
                    const isDoc = (
                        campo.includes("cpf") ||
                        campo.includes("cnpj") ||
                        /^[0-9]{11}$/.test(value.replace(/\D/g, '')) ||      // CPF sem máscara
                        /^[0-9]{14}$/.test(value.replace(/\D/g, ''))         // CNPJ sem máscara
                    );

                    if (isDoc) {
                        // Excel: mantém como texto
                        rowData.push(`="${value}"`);
                    } else {
                        value = value.replace(/"/g, '""');
                        rowData.push(`"${value}"`);
                    }
                });

                csvContent += rowData.join(';') + '\r\n';
            });
            
            // Cria e faz download do arquivo
            const blob = new Blob([csvContent], { type: 'text/csv;charset=utf-8;' });
            const link = document.createElement("a");
            const url = URL.createObjectURL(blob);
            
            const timestamp = new Date().toLocaleDateString('pt-BR').replace(/\//g, '-');
            link.setAttribute("href", url);
            link.setAttribute("download", `dados_completos_${timestamp}.csv`);
            link.style.visibility = 'hidden';
            
            document.body.appendChild(link);
            link.click();
            document.body.removeChild(link);
            
           // console.log('CSV exportado com todos os dados:', response.rows.length, 'registros');
        },
        error: function(errMsg) {
            console.error('Erro ao exportar CSV:', errMsg);
            alert('Erro ao exportar dados. Tente novamente.');
        },
        complete: function() {
            // Reabilita o botão e esconde loading
            btn.prop('disabled', false);
            loading.hide();
        }
    });
}


let definirFuncoesInternas = function(){
    //Ordenações{
        $('.table-col-head').click(function(event){
            campo = camposBd[parseInt($(event.target)[0].attributes.value.value)];
            if(campo.indexOf(' AS ') >= 0){
                campo = campo.split(' AS ')[1];
            }
            if(orderCol.indexOf(campo+' ASC') >= 0){
                orderCol = campo+' DESC';
            }else{
                orderCol = campo+' ASC';
            }
            consultarRegistros();
        });

        // Destaque da linha clicada em todos os grids do sistema (delegation no document
        // para sobreviver a handlers de clique das páginas)
        if (!$('#estilo_linha_destaque_global').length) {
            $('<style id="estilo_linha_destaque_global">#result tbody tr.linha-selecionada{background-color:#ffd54f !important;box-shadow:inset 4px 0 0 #f0ad4e;}#result tbody tr.linha-selecionada td{background-color:transparent !important;color:#333 !important;font-weight:bold;}</style>').appendTo('head');
        }

        if (typeof funcoesInternas === 'function') {
            try {
                funcoesInternas();
            } catch(error) {
                console.error(error);
            }
        }
        
    //}
}

function esconderInativar(classeInativar, statusColIndex){
    // Usa a última classe como seletor para compatibilidade com múltiplas classes
    var selectorClass = classeInativar.trim().split(/\s+/).pop();
    for(f = 0; f < $('.'+selectorClass).length; f++){
        let rowElements = $('.'+selectorClass)[f].parentElement.parentElement.children;
        let status = rowElements[statusColIndex].innerHTML;
        if(status == 'inativo'){
            $('[class=\"'+classeInativar+'\"]')[f].parentElement.remove();
            f--;
        }
    }
}

const consultarRegistros = function(){
    conditions = '';
    data = {};

    $('.table-loading-icon')[0].innerHTML = '<div class=\"loading-icon\" style=\"margin:10px;background-color: #ffffff;\">';

    $('form[name=\"contex_form\"] :input').each(function(key, tag){
        if(searchFields[tag.name] != undefined){
            data[searchFields[tag.name]] = this.value;
        }
    });

    let limitVal = $('input[name="limit"]').first().val();
    limit = parseInt(limitVal, 10);
    if(isNaN(limit) || limit <= 0){
        limit = 999999;
    }

    const inputNames = Object.keys(searchFields);

    for(f = 0; f < inputNames.length; f++){
        const inputName = inputNames[f];
        const campoBd = searchFields[inputName];
        if(data[campoBd] !== '' && data[campoBd] !== undefined){
            conditions += montarCondicaoFiltro(campoBd, inputName, data[campoBd]);
        }
    }

    if(orderCol != ''){
        conditions += ' ORDER BY '+orderCol;
    }
    if(pageNumber < 1){
        pageNumber = 1;
    }

    try{
    }catch(e){}
    $.ajax({
        url: urlTableInfo,
        method: 'POST',
        data: {
            'query': [queryBase, btoa(encodeURI(conditions)), btoa(limit), btoa((pageNumber-1)*limit)]
        },
        dataType: 'json',
        success: function(response) {
            if(!response || !Array.isArray(response.rows)){
                /* Antes isso so ia para o console: a grid ficava vazia, sem
                   dizer nada, e parecia que a tabela e que estava sem
                   registro. O erro do banco precisa chegar a quem olha. */
                console.error('Resposta inválida da API:', response);
                const motivo = (response && response.error)? response.error: 'resposta inválida do servidor';
                try{
                    $('#result tbody')[0].innerHTML =
                        '<tr><td colspan="99" style="padding:14px; color:#a94442; background:#f2dede;">'
                        + '<strong>Não foi possível carregar a lista.</strong><br>'
                        + $('<div>').text(motivo).html()
                        + '</td></tr>';
                    $('.total-registros').html('');
                    $('.tab-pagination').html('');
                }catch(e){}
                $('.table-loading-icon')[0].innerHTML = '';
                return;
            }
            total = response.total;
            qtdPaginas = Math.ceil((total/limit))
            statusCol = -1;

            if(fields['actions'] != null){
                if (typeof fields['actions'] === 'string') {
                    actions = JSON.parse(fields['actions']);
                } else {
                    actions = fields['actions'];
                }
            }

            //Formatando informações do header{
                const colKeys = Object.keys(fields).filter(key => key !== 'actions');
                header = [...colKeys];
                header.forEach(function(value, key){
                    if(camposBd[key] != null && camposBd[key].indexOf('status') >= 0){
                        statusCol = key;
                    }
                    camposBd[key] = campoSqlBase(camposBd[key]);
                    
                    header[key] =
                        '<th colspan="1" rowspan="1" class="table-col-head" value="'+key+'">'
                            +(orderCol.indexOf(camposBd[key]) >= 0? (orderCol.indexOf(' ASC') >= 0? '<spam class="glyphicon glyphicon-menu-down"></spam>&emsp;': '<spam class="glyphicon glyphicon-menu-up"></spam>&emsp;'): '')
                            +value
                        +'</th>'
                });

                // Adiciona cabeçalho(s) para as colunas de ação
                try {
                    if(actions && actions.length){
                        for(let a = 0; a < actions.length; a++){
                            let actionHtml = actions[a];
                            let match = actionHtml.match(/title=["']([^"']+)["']/i);
                            let actionTitle = '';
                            if (match && match[1]) {
                                actionTitle = match[1].toUpperCase();
                            } else {
                                if (actionHtml.indexOf('glyphicon-pencil') >= 0 || actionHtml.indexOf('search-button') >= 0) {
                                    actionTitle = 'ALTERAR';
                                } else if (actionHtml.indexOf('glyphicon-remove') >= 0 || actionHtml.indexOf('glyphicon-trash') >= 0) {
                                    actionTitle = 'EXCLUIR';
                                } else {
                                    actionTitle = (a === 0 ? 'AÇÕES' : '&nbsp;');
                                }
                            }
                            header.push('<th colspan="1" rowspan="1" class="table-col-head">' + actionTitle + '</th>');
                        }
                    }
                }catch(error){
                    console.log('actions not defined');
                }
            //}

            //Formatando informações das linhas{
                response.rows.forEach(function(dataArray, rowKey){
                    // row = '<td>'+dataArray.join('</td><td>')+'</td>';
                    row = '';
                    colKeys.forEach(function(colLabel){
                        const dbKey = campoSqlBase(fields[colLabel]);
                        row += '<td>'+(dataArray[dbKey] != null? dataArray[dbKey]: '')+'</td>';
                    });
                    
                    try {
                        actions.forEach(function(actionTag, key){
                            row += '<td class=\"tab-action\">'+actionTag+'</td>';
                        });
                    }catch(error){
                        console.log('actions not defined');
                    }
                    let rowId = '';
                    try{
                        const firstKey = Object.keys(dataArray)[0];
                        rowId = (firstKey != null ? dataArray[firstKey] : '');
                    }catch(e){
                        rowId = '';
                    }
                    response.rows[rowKey] = '<tr data-row-id="'+escapeHtmlAttr(rowId)+'">'+row+'</tr>';
                });
                response.rows = response.rows.join('');
            //}

            //Footer{
                if(pageNumber > qtdPaginas){
                    pageNumber = qtdPaginas;
                }
                footer = '';

                // Botão Primeira Página (<<)
                if(pageNumber > 1){
                    footer += '<div value="1" title="Primeira Página"><<</div>';
                }

                // Botão Página Anterior (<)
                if(pageNumber > 1){
                    footer += '<div value="'+(pageNumber-1)+'" title="Página Anterior"><</div>';
                }

                // Botões Numéricos
                for(f = ((pageNumber-1)<=1? 1: (pageNumber-1)-(pageNumber==qtdPaginas)); f < qtdPaginas+1 && f < pageNumber+2+(pageNumber == 1); f++){
                    if(f == pageNumber){
                        footer += '<div class=\"page-selected\" value=\"'+f+'\">'+f+'</div>'
                    }else{
                        footer += '<div value=\"'+f+'\">'+f+'</div>'
                    }
                }

                // Botão Próxima Página (>)
                if(pageNumber < qtdPaginas){
                    footer += '<div value="'+(pageNumber+1)+'" title="Próxima Página">></div>';
                }

                // Botão Última Página (>>)
                if(pageNumber < qtdPaginas){
                    footer += '<div value=\"'+(qtdPaginas)+'\" title="Última Página">>></div>'
                }


                //}
                
                btn = '<div class=\"export-csv-container\">' +
                        '<button id=\"btnExportCSV\" class=\"btn btn-success btn-sm\" title=\"Exportar TODOS os dados para CSV\">' +
                            '<i class=\"glyphicon glyphicon-download-alt\"></i> CSV (' + total + ' registros)' +
                        '</button>' +
                        '<button id=\"btnExportPDF\" class=\"btn btn-danger btn-sm\" title=\"Exportar TODOS os dados para PDF\">' +
                            '<i class=\"glyphicon glyphicon-file\"></i> PDF (' + total + ' registros)' +
                        '</button>' +
                        '<div id=\"csvLoading\" class=\"csv-loading\" style=\"display: none;\">Gerando CSV...</div>' +
                      '</div>';
            $('#result thead')[0].innerHTML = header.join('');
            $('#result tbody')[0].innerHTML = response.rows;
            $('.total-registros').html('<div>Total: '+total+' &nbsp;|&nbsp; Página '+pageNumber+' de '+qtdPaginas+'</div>');
            $('.tab-pagination').html(footer);
            $('.table-loading-icon')[0].innerHTML = '';
            $('.botao-csv')[0].innerHTML = btn;

            try{ }catch(e){}


            window.tableConfig = {
                queryBase: queryBase,
                conditions: conditions,
                fields: fields,
                camposBd: camposBd,
                totalRecords: total
            };

            $('#btnExportCSV').off('click').on('click', function() {
                exportAllToCSV();
            });

            $('#btnExportPDF').off('click').on('click', function() {
                imprimirTabelaCompleta();
            });

            definirFuncoesInternas();

            // Sincronização do scroll superior
            setTimeout(function() {
                const tableDiv = $('.table-div');
                const topScrollContainer = $('.top-scroll-container');
                const topScrollContent = $('.top-scroll-content');
                const tableElement = $('#result');

                // Ajusta a largura do conteúdo do scroll superior para igualar a tabela
                if (tableElement.width() > tableDiv.width()) {
                    topScrollContent.width(tableElement.width());
                    topScrollContainer.show();
                    
                    // Remove eventos anteriores para evitar duplicação
                    topScrollContainer.off('scroll');
                    tableDiv.off('scroll');

                    // Sincroniza os scrolls
                    topScrollContainer.on('scroll', function(){
                        if(tableDiv.scrollLeft() !== $(this).scrollLeft()){
                            tableDiv.scrollLeft($(this).scrollLeft());
                        }
                    });

                    tableDiv.on('scroll', function(){
                        if(topScrollContainer.scrollLeft() !== $(this).scrollLeft()){
                            topScrollContainer.scrollLeft($(this).scrollLeft());
                        }
                    });
                } else {
                    topScrollContainer.hide();
                }
            }, 100);

        },
        error: function(errMsg) {
            try{ console.error('Grid error', errMsg); }catch(e){}
        }
    });
};

$(document).ready(function(){
    try{ }catch(e){}

    // Destaque da linha clicada em todos os grids do sistema.
    // Usa delegation no document para sobreviver a handlers de clique das páginas
    // (ex.: páginas que fazem $(...).off("click") sem namespace).
    $(document).off('click.linha-destaque', '#result tbody tr').on('click.linha-destaque', '#result tbody tr', function() {
        $('#result tbody tr').removeClass('linha-selecionada');
        $(this).addClass('linha-selecionada');
    });

    $('form[name="contex_form"]').on('change', consultarRegistros);
    $('input[name="limit"]').on('change', function(){
        $('input[name="limit"]').val($(this).val());
        consultarRegistros();
    });
    consultarRegistros();
});

$('.tab-pagination').click(function(event) {
    if($(event.target)[0].className != 'tab-pagination'){
        pageNumber = parseInt($(event.target)[0].attributes.value.value);
        consultarRegistros();
    }
});

function imprimirTabelaCompleta() {
    // Salva valores atuais
    const limitOriginal = parseInt($('input[name="limit"]').first().val());
    const paginaOriginal = pageNumber;

    // Altera o limit para um número bem alto
    $('input[name="limit"]').val(999999);
    pageNumber = 1;

    // Monta condições de filtro com base no formulário
    let data = {};
    $('form[name="contex_form"] :input').each(function(_, tag) {
        if (searchFields[tag.name] !== undefined) {
            data[searchFields[tag.name]] = tag.value;
        }
    });

    let condicoesImpressao = '';
    const inputNamesImpressao = Object.keys(searchFields);

    for (let f = 0; f < inputNamesImpressao.length; f++) {
        const inputName = inputNamesImpressao[f];
        const campoBd = searchFields[inputName];
        if (data[campoBd] !== '') {
            condicoesImpressao += montarCondicaoFiltro(campoBd, inputName, data[campoBd]);
        }
    }

    if (orderCol !== '') {
        condicoesImpressao += ' ORDER BY ' + orderCol;
    }

    // Faz a requisição AJAX para buscar todos os dados
    $.ajax({
        url: urlTableInfo,
        method: 'POST',
        data: {
            'query': [
                queryBase,
                btoa(encodeURI(condicoesImpressao)),
                btoa(999999), // limit
                btoa(0)       // offset
            ]
        },
        dataType: 'json',
        success: function(response) {
            if(!response || !Array.isArray(response.rows)){
                console.error('Resposta inválida ao imprimir tabela:', response);
                alert('Erro: resposta inválida do servidor ao imprimir.');
                return;
            }
            // Gera o HTML da tabela
            const headerHtml = Object.keys(fields).filter(key => key !== 'actions').map((value) => {
                return `<th class="header-cell">${value}</th>`;
            }).join('');
            
            const colunasImpressao = Object.keys(fields).filter(key => key !== 'actions');
            const tableRowsHtml = response.rows.map((dataArray) => {
                let row = '';
                colunasImpressao.forEach((colLabel) => {
                    const valor = dataArray[campoSqlBase(fields[colLabel])];
                    row += `<td class="data-cell">${valor != null ? valor : ''}</td>`;
                });
                return `<tr>${row}</tr>`;
            }).join('');

            const tabelaCompleta = `
                <style>
                    /* Estilos para o TCPDF */
                    body { font-family: Arial, sans-serif; font-size: 8pt; }
                    table {
                        width: 100%;
                        border-collapse: collapse;
                    }
                    th, td {
                        border: 1px solid #000;
                        padding: 3px; /* Reduz o padding para 3px */
                        text-align: left;
                    }
                    .header-cell {
                        font-weight: bold;
                        background-color: #f2f2f2;
                        font-size: 8pt; /* Reduz a fonte para 8pt */
                        white-space: nowrap; /* Evita quebra de linha no cabeçalho */
                    }
                    .data-cell {
                        font-size: 7pt; /* Reduz a fonte da célula para 7pt */
                    }
                </style>
                <table>
                    <thead>
                        <tr>${headerHtml}</tr>
                    </thead>
                    <tbody>
                        ${tableRowsHtml}
                    </tbody>
                </table>
            `;

            // Cria e submete o formulário para a página que gera o PDF
            var form = document.createElement('form');
            form.method = 'POST';
            form.action = (typeof urlGridPdf !== 'undefined' && urlGridPdf) ? urlGridPdf : './impressao/grid.php';
            form.target = '_blank';

            var inputTabela = document.createElement('input');
            inputTabela.type = 'hidden';
            inputTabela.name = 'tabela_html';
            inputTabela.value = tabelaCompleta;
            form.appendChild(inputTabela);
            
            var selectIdEmpresa = document.getElementById('busca_empresa')
                || document.querySelector('select[name="busca_empresa"]')
                || document.getElementById('busca_filial')
                || document.querySelector('select[name="busca_filial"]')
                || document.getElementById('empresa_id')
                || document.querySelector('select[name="empresa_id"]');
            const id = selectIdEmpresa ? selectIdEmpresa.value : (typeof userEmpresaId !== 'undefined' ? userEmpresaId : '');

            var IdEmpresa = document.createElement('input');
            IdEmpresa.type = 'hidden';
            IdEmpresa.name = 'IdEmpresa';
            IdEmpresa.value = id;
            form.appendChild(IdEmpresa);

            const divElemento = document.querySelector('.page-title');
            const titulo = divElemento ? divElemento.innerText.trim() : '';
            const palavras = titulo.split(' ');
            const pagina = palavras[2] || titulo;


            var paginaTitulo = document.createElement('input');
            paginaTitulo.type = 'hidden';
            paginaTitulo.name = 'paginaTitulo';
            paginaTitulo.value = pagina;
            form.appendChild(paginaTitulo);
            
            document.body.appendChild(form);
            form.submit();
            document.body.removeChild(form);

            // Restaura os valores originais da paginação após a requisição
            $('input[name="limit"]').val(limitOriginal);
            pageNumber = paginaOriginal;
            consultarRegistros();
        },
        error: function(err) {
            console.error('Erro ao carregar todos os dados:', err);

            
        }
    });
}

/* Configuração de Colunas */

// ============================================================
// PADRÕES DE GRID (3 por usuário, globais em todos os grids)
// ============================================================

function montarSelectPadraoGrid(){
    const sel = document.getElementById('selectPadraoGrid');
    if(!sel) return;
    sel.innerHTML = '';
    const lista = (typeof padroesGrid !== 'undefined') ? padroesGrid : [];
    if(!lista.length){
        const opt = document.createElement('option');
        opt.value = 1;
        opt.text = 'Padrão 1';
        sel.appendChild(opt);
        return;
    }
    lista.forEach(function(p){
        const opt = document.createElement('option');
        opt.value = p.ordem;
        opt.text = p.nome;
        if(p.ativo) opt.selected = true;
        sel.appendChild(opt);
    });
}

function padraoAtualGrid(){
    const sel = document.getElementById('selectPadraoGrid');
    return sel ? parseInt(sel.value || '1') : (typeof padraoAtivoGrid !== 'undefined' ? parseInt(padraoAtivoGrid) : 1);
}

function mudarPadraoGrid(ordem){
    if(!ordem) return;
    $.ajax({
        url: (typeof urlGridConfig !== 'undefined' ? urlGridConfig : '../contex20/grid_config_controller.php'),
        method: 'POST',
        data: { guc_acao: 'ativar_padrao', ordem: ordem, guc_user_id: (typeof gridUserId !== 'undefined' ? gridUserId : '') },
        dataType: 'json',
        success: function(r){
            if(r.success){
                location.reload();
            } else {
                alert('Erro ao ativar padrão: ' + (r.error || ''));
            }
        },
        error: function(xhr){ console.error(xhr.responseText); alert('Erro ao conectar com o servidor.'); }
    });
}

function renomearPadraoGrid(){
    const ordem = padraoAtualGrid();
    let atual = 'Padrão ' + ordem;
    const lista = (typeof padroesGrid !== 'undefined') ? padroesGrid : [];
    lista.forEach(function(p){ if(p.ordem === ordem) atual = p.nome; });
    const nome = prompt('Digite o novo nome do padrão:', atual);
    if(nome === null) return;
    const novoNome = nome.trim();
    if(!novoNome){ alert('O nome não pode ficar vazio.'); return; }
    $.ajax({
        url: (typeof urlGridConfig !== 'undefined' ? urlGridConfig : '../contex20/grid_config_controller.php'),
        method: 'POST',
        data: { guc_acao: 'renomear_padrao', ordem: ordem, nome: novoNome, guc_user_id: (typeof gridUserId !== 'undefined' ? gridUserId : '') },
        dataType: 'json',
        success: function(r){
            if(r.success){ location.reload(); }
            else { alert('Erro ao renomear padrão: ' + (r.error || '')); }
        },
        error: function(xhr){ console.error(xhr.responseText); alert('Erro ao conectar com o servidor.'); }
    });
}

$(function(){
    montarSelectPadraoGrid();
});

function openColumnConfig(){
    const container = document.getElementById('listaColunas');
    container.innerHTML = '';

    // Botões: marcar / desmarcar todas as opções
    const btnGroup = document.createElement('div');
    btnGroup.style.marginBottom = '10px';
    btnGroup.style.display = 'flex';
    btnGroup.style.gap = '8px';

    const btnMarcar = document.createElement('button');
    btnMarcar.type = 'button';
    btnMarcar.className = 'btn btn-xs btn-success';
    btnMarcar.innerHTML = '<span class="glyphicon glyphicon-ok fa fa-check"></span> Marcar todos';
    btnMarcar.onclick = function(){
        document.querySelectorAll('.column-config-check').forEach(function(cb){ cb.checked = true; });
    };

    const btnDesmarcar = document.createElement('button');
    btnDesmarcar.type = 'button';
    btnDesmarcar.className = 'btn btn-xs btn-default';
    btnDesmarcar.innerHTML = '<span class="glyphicon glyphicon-remove fa fa-times"></span> Desmarcar todos';
    btnDesmarcar.onclick = function(){
        document.querySelectorAll('.column-config-check').forEach(function(cb){ cb.checked = false; });
    };

    btnGroup.appendChild(btnMarcar);
    btnGroup.appendChild(btnDesmarcar);
    container.appendChild(btnGroup);

    // Exibe o padrão ativo no modal
    const labelPadrao = document.getElementById('padraoAtivoLabel');
    if(labelPadrao){
        const selPadrao = document.getElementById('selectPadraoGrid');
        if(selPadrao && selPadrao.selectedOptions.length){
            labelPadrao.textContent = selPadrao.selectedOptions[0].text;
        }
    }

    // Primary key fixa: não aparece nas opções (sempre visível e em primeiro lugar)
    const primaryKeyGrid = (typeof allFields !== 'undefined')
        ? (Object.keys(allFields).find(k => k !== 'actions') || null)
        : null;

    let displayOrder = [];
    let hiddenFields = [];
    
    // Get visible fields from current 'fields' (which respects order)
    const currentKeys = Object.keys(fields);
    
    currentKeys.forEach(key => {
        if(key === primaryKeyGrid) return;
        displayOrder.push({key: key, label: key, visible: true});
    });
    
    // Get hidden fields from 'allFields'
    if(typeof allFields !== 'undefined'){
        Object.keys(allFields).forEach(key => {
            if(key === primaryKeyGrid) return;
            if(!fields[key]){
                hiddenFields.push({key: key, label: key, visible: false});
            }
        });
    }
    
    const fullList = displayOrder.concat(hiddenFields);

    // ============================================================
    // DRAG AND DROP: arrastar para reordenar
    // ============================================================
    let dragItem = null;

    function reordenarDrag(alvo){
        if(!dragItem || dragItem === alvo) return;
        const lista = alvo.parentNode;
        const items = Array.from(lista.children);
        const idxAlvo = items.indexOf(alvo);
        const idxDrag = items.indexOf(dragItem);
        if(idxDrag < idxAlvo){
            lista.insertBefore(dragItem, alvo.nextSibling);
        } else {
            lista.insertBefore(dragItem, alvo);
        }
    }

    fullList.forEach((item, index) => {
        const div = document.createElement('div');
        div.draggable = true;
        div.style.padding = '10px';
        div.style.borderBottom = '1px solid #eee';
        div.style.display = 'flex';
        div.style.justifyContent = 'space-between';
        div.style.alignItems = 'center';
        div.style.width = '100%';
        div.style.cursor = 'grab';
        div.style.userSelect = 'none';
        div.style.background = '#fff';
        div.style.transition = 'opacity .15s ease';

        // Ícone de arrastar (punho)
        const dragHandle = document.createElement('span');
        dragHandle.className = 'glyphicon glyphicon-move fa fa-arrows';
        dragHandle.style.color = '#aaa';
        dragHandle.style.margin = '0 10px 0 0';
        dragHandle.style.fontSize = '14px';
        dragHandle.title = 'Arraste para reordenar';

        const label = document.createElement('label');
        label.style.cursor = 'pointer';
        label.style.flexGrow = '1';
        label.style.margin = '0';
        label.style.display = 'flex';
        label.style.alignItems = 'center';
        label.style.fontWeight = 'normal';
        label.style.overflow = 'hidden';
        
        const input = document.createElement('input');
        input.type = 'checkbox';
        input.value = item.key;
        input.checked = item.visible;
        input.className = 'column-config-check';
        input.style.margin = '0 10px 0 0';
        input.style.minWidth = '18px';
        input.style.height = '18px';
        input.style.position = 'relative'; // Garante visibilidade
        
        const spanText = document.createElement('span');
        spanText.innerText = item.label;
        spanText.style.wordBreak = 'break-word'; // Quebra texto longo
        spanText.style.lineHeight = '1.2';

        label.appendChild(input);
        label.appendChild(spanText);
        
        // Eventos de arrastar
        div.addEventListener('dragstart', function(e){
            dragItem = this;
            this.style.opacity = '0.45';
            e.dataTransfer && e.dataTransfer.setData('text/plain', '');
        });
        div.addEventListener('dragend', function(){
            this.style.opacity = '';
            dragItem = null;
        });
        div.addEventListener('dragover', function(e){
            e.preventDefault();
            if(dragItem && dragItem !== this){
                this.style.borderTop = '2px solid #3c8dbc';
            }
        });
        div.addEventListener('dragleave', function(){
            this.style.borderTop = '';
        });
        div.addEventListener('drop', function(e){
            e.preventDefault();
            this.style.borderTop = '';
            reordenarDrag(this);
        });
        
        div.appendChild(dragHandle);
        div.appendChild(label);
        
        container.appendChild(div);
    });
    
    $('#modalConfigGrid').modal('show');
}

function saveColumnConfig(){
    const checks = document.getElementsByClassName('column-config-check');
    const config = [];
    
    for(let i=0; i<checks.length; i++){
        config.push({
            key: checks[i].value,
            visible: checks[i].checked
        });
    }
    
    if(typeof gridName === 'undefined'){
        alert('Erro: gridName não definido.');
        return;
    }

    $.ajax({
        url: (typeof urlGridConfig !== 'undefined' ? urlGridConfig : '../contex20/grid_config_controller.php'),
        method: 'POST',
        data: {
            guc_acao: 'salvar_padrao',
            ordem: padraoAtualGrid(),
            grid_name: gridName,
            columns: JSON.stringify(config),
            guc_user_id: (typeof gridUserId !== 'undefined' ? gridUserId : '')
        },
        dataType: 'json',
        success: function(response){
            if(response.success){
                location.reload();
            } else {
                alert('Erro ao salvar configuração: ' + (response.error || 'Erro desconhecido'));
            }
        },
        error: function(xhr, status, error){
            console.error(xhr.responseText);
            alert('Erro ao conectar com o servidor.');
        }
    });
}
