if (typeof (appPath) == typeof (undefined)) {
	alert('Erro');
	console.log('appPath indefinido');
	exit();
}
if (typeof (contexPath) == typeof (undefined)) {
	alert('Erro');
	console.log('contexPath indefinido');
	exit();
}

const radioSim = document.getElementById('extraSim');
const radioNao = document.getElementById('extraNao');

function bloquearNaoNumericosHoras(event){
	if(event.ctrlKey || event.metaKey || event.altKey){ return; }
	const tecla = event.key;
	if(tecla === null || tecla === undefined || tecla.length > 1){ return; }
	if(!/[0-9:]/.test(tecla)){
		event.preventDefault();
	}
}

function sanitizarCampoHoras(input){
	if(!input){ return; }
	const original = input.value;
	let v = String(original).replace(/[^0-9:]/g, '');
	const posDoisPontos = v.indexOf(':');
	if(posDoisPontos !== -1){
		const horas = v.slice(0, posDoisPontos).replace(/:/g, '').slice(0, 4);
		const minutos = v.slice(posDoisPontos + 1).replace(/:/g, '').slice(0, 2);
		v = horas + ':' + minutos;
	}else{
		v = v.slice(0, 6);
	}
	if(v !== original){
		input.value = v;
	}
}

function normalizarCampoHoras(input){
	if(!input){ return; }
	sanitizarCampoHoras(input);
	let v = input.value;
	if(v === ''){ return; }
	if(v.indexOf(':') === -1){
		const minutos = v.slice(-2);
		const horas = (v.length > 2 ? v.slice(0, -2) : v).padStart(2, '0').slice(0, 4);
		// Se digitou apenas 1 ou 2 digitos, interpreta como horas.
		v = horas + ':' + (v.length > 2 ? minutos : '00');
	}else{
		const partes = v.split(':');
		const horas = (partes[0] || '').padStart(2, '0').slice(0, 4);
		const minutos = (partes[1] || '').padStart(2, '0').slice(0, 2);
		v = horas + ':' + minutos;
	}
	input.value = v;
}

function aplicarMascaraHorasCampos(){
	document.querySelectorAll('[name="extraPago"], [name="horas_a_descontar"]').forEach(function(input){
		if(input.dataset.horasMaskBound === '1'){ return; }
		input.dataset.horasMaskBound = '1';
		input.setAttribute('inputmode', 'numeric');
		input.addEventListener('keydown', bloquearNaoNumericosHoras);
		input.addEventListener('input', function(){ sanitizarCampoHoras(input); });
		input.addEventListener('blur', function(){ normalizarCampoHoras(input); });
		sanitizarCampoHoras(input);
	});
	document.querySelectorAll('form').forEach(function(form){
		if(form.dataset.horasMaskBound === '1'){ return; }
		form.dataset.horasMaskBound = '1';
		form.addEventListener('submit', function(){
			form.querySelectorAll('[name="extraPago"], [name="horas_a_descontar"]').forEach(function(input){
				if(!input.disabled){ normalizarCampoHoras(input); }
			});
		});
	});
}

const campoAPagar = document.getElementById('max50APagar');
const campoDesc = document.getElementById('descEmFolha');
function atualizarDependentesFechamento(){
	if (campoAPagar) {
		const pagarExtras = !!(radioSim && radioSim.checked);
		campoAPagar.style.display = pagarExtras ? 'block' : 'none';
		const inputExtra = campoAPagar.querySelector('[name="extraPago"]');
		if (inputExtra) {
			inputExtra.disabled = !pagarExtras || !!(radioSim && radioSim.disabled);
		}
	}
	if (campoDesc) {
		const descontarAtrasos = !!(descSim && descSim.checked);
		campoDesc.style.display = descontarAtrasos ? 'block' : 'none';
		const inputDesconto = campoDesc.querySelector('[name="horas_a_descontar"]');
		if (inputDesconto) {
			inputDesconto.disabled = !descontarAtrasos || !!(descSim && descSim.disabled);
		}
	}
}

// Adicionando um ouvinte de eventos aos elementos de rádio
if (radioSim) {
	radioSim.addEventListener('change', atualizarDependentesFechamento);
}
if (radioNao) {
	radioNao.addEventListener('change', atualizarDependentesFechamento);
}


const descSim = document.getElementById('descSim');
const descNao = document.getElementById('descNao');
$('[name=\"descHoras\"]').inputmask({ mask: ['99:99', '999:99'] });
if (descSim) {
	descSim.addEventListener('change', atualizarDependentesFechamento);
}
if (descNao) {
	descNao.addEventListener('change', atualizarDependentesFechamento);
}
atualizarDependentesFechamento();
aplicarMascaraHorasCampos();


function carregarMotorista() {
	alert('carregarMotorista()');
}
function selecionaMotorista(idEmpresa) {
    const setor = $('select[name="busca_setor"]').val();
    const subsetor = $('select[name="busca_subsetor"]').val();
    const cargo = $('select[name="busca_operacao"]').val();

    let buscaExtra = encodeURI('AND enti_tx_ocupacao IN ("Motorista", "Ajudante", "Funcionário")'
        + (idEmpresa > 0 ? ' AND enti_nb_empresa = "' + idEmpresa + '"' : '')
        + (setor ? ' AND enti_setor_id = "' + setor + '"' : '')
        + (subsetor ? ' AND enti_subSetor_id = "' + subsetor + '"' : '')
        + (cargo ? ' AND enti_tx_tipoOperacao = "' + cargo + '"' : '')
    );

	if ($('.busca_motorista').data('select2')) {// Verifica se o elemento está usando Select2 antes de destruí-lo
		$('.busca_motorista').select2('destroy');
		$('.busca_motorista').html('');
		$('.busca_motorista').val('');
	}

	$.fn.select2.defaults.set('theme', 'bootstrap');
    $('.busca_motorista').select2({
        language: 'pt-BR',
        placeholder: 'Selecione um item',
        allowClear: true,
        ajax: {
            url: appPath + '/contex20/select2.php?path=' + contexPath + '&tabela=entidade&colunas=enti_tx_matricula&condicoes=' + buscaExtra + '&ordem=&limite=15',
            dataType: 'json',
            delay: 250,
            processResults: function (data) {
                return { results: data };
            },
			cache: true,
			success: function (result) {
			},
			error: function (jqxhr, status, exception) {
				alert('Exception:', exception);
			}
		}
	});
}

function pegarSaldoTotal() {
	if (Array.isArray(document.forms[0].acao)) {
		button = document.forms[0].acao[0];
	} else {
		button = document.forms[0].acao;
	}
	button.value = 'pegarSaldoTotal';
	button.click();
}

function pegarSaldoPeriodo() {
	if (Array.isArray(document.forms[0].acao)) {
		button = document.forms[0].acao[0];
	} else {
		button = document.forms[0].acao;
	}
	button.value = 'pegarSaldoPeriodo';
	button.click();
}

function pegarSaldoPeriodoNegativo() {
	if (Array.isArray(document.forms[0].acao)) {
		button = document.forms[0].acao[0];
	} else {
		button = document.forms[0].acao;
	}
	button.value = 'pegarSaldoPeriodoNegativo';
	button.click();
}

$(document).ready(function(){
    const getEmpresa = function(){
        const el = document.getElementsByName('empresa')[0];
        return el ? el.value : '';
    };
    $('select[name="busca_setor"], select[name="busca_subsetor"], select[name="busca_operacao"]').on('change', function(){
        selecionaMotorista(getEmpresa());
    });
    attachPeriodoPersonalizadoEventos();
});

function empresaConfigPeriodoAtual(){
    if(typeof empresasPeriodoConfig === 'undefined' || !empresasPeriodoConfig){ return {ativo:false}; }
    const sel = document.getElementsByName('empresa')[0];
    const id = sel ? String(sel.value) : '';
    if(!id || !empresasPeriodoConfig[id]){ return {ativo:false}; }
    return empresasPeriodoConfig[id];
}

function periodoPersonalizadoJS(config, ref){
    if(!config || !config.ativo){ return null; }
    const diaInicio = parseInt(config.dia_inicio, 10);
    const diaFim = parseInt(config.dia_fim, 10);
    if(!diaInicio || !diaFim){ return null; }
    let partes = String(ref || '').split('-');
    if(partes.length < 2 || !/^\d{4}$/.test(partes[0]) || !/^\d{2}$/.test(partes[1])){ return null; }
    const anoRef = parseInt(partes[0], 10);
    const mesRef = parseInt(partes[1], 10);
    if(mesRef < 1 || mesRef > 12){ return null; }
    const ultimoDia = (y, m) => new Date(y, m, 0).getDate();
    const pad = v => String(v).padStart(2, '0');
    // Competencia = mes de fechamento (fim do periodo).
    const fimDia = Math.min(diaFim, ultimoDia(anoRef, mesRef));
    const fim = `${anoRef}-${pad(mesRef)}-${pad(fimDia)}`;

    let anoIni = anoRef, mesIni = mesRef;
    if(diaFim < diaInicio){
        mesIni = mesRef - 1;
        if(mesIni < 1){ mesIni = 12; anoIni--; }
    }
    const inicioDia = Math.min(diaInicio, ultimoDia(anoIni, mesIni));
    let inicio = `${anoIni}-${pad(mesIni)}-${pad(inicioDia)}`;
    const vigencia = (config.inicio_vigencia && /^\d{4}-\d{2}-\d{2}$/.test(String(config.inicio_vigencia))) ? String(config.inicio_vigencia) : '';
    if(vigencia){
        if(fim < vigencia){ return null; }
        if(inicio < vigencia){ inicio = vigencia; }
    }
    return {inicio: inicio, fim: fim, ref: `${anoRef}-${pad(mesRef)}`};
}

function periodoPorDataJS(config, iso){
    if(!config || !config.ativo){ return null; }
    if(!/^\d{4}-\d{2}-\d{2}$/.test(String(iso || ''))){ return null; }
    const partes = iso.split('-').map(Number);
    const y = partes[0], m = partes[1];
    const pad = v => String(v).padStart(2, '0');
    for(const off of [0, 1, -1]){
        let dt = new Date(y, m - 1 + off, 1);
        let ref = `${dt.getFullYear()}-${pad(dt.getMonth() + 1)}`;
        const p = periodoPersonalizadoJS(config, ref);
        if(p && iso >= p.inicio && iso <= p.fim){ return p; }
    }
    return null;
}

function referenciaPadraoJS(config){
    if(!config || !config.ativo){ return ''; }
    if(config.ref_padrao){ return String(config.ref_padrao); }
    const pad = v => String(v).padStart(2, '0');
    let hoje = (typeof hojeServidor === 'string' && hojeServidor) ? hojeServidor : '';
    if(!/^\d{4}-\d{2}-\d{2}$/.test(hoje)){
        const d = new Date();
        hoje = `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
    }
    const partes = hoje.split('-').map(Number);
    for(let i = 0; i < 24; i++){
        const dt = new Date(partes[0], partes[1] - 1 - i, 1);
        const ref = `${dt.getFullYear()}-${pad(dt.getMonth() + 1)}`;
        const p = periodoPersonalizadoJS(config, ref);
        if(p && p.fim < hoje){ return ref; }
    }
    if(config.inicio_vigencia && /^\d{4}-\d{2}-\d{2}$/.test(String(config.inicio_vigencia))){
        return String(config.inicio_vigencia).slice(0, 7);
    }
    return `${partes[0]}-${pad(partes[1])}`;
}

function dataIsoParaBr(iso){
    if(!iso || !/^\d{4}-\d{2}-\d{2}$/.test(iso)){ return iso || ''; }
    const p = iso.split('-');
    return `${p[2]}/${p[1]}/${p[0]}`;
}

function atualizarModoEndossoPersonalizado(){
    const wrap = document.getElementById('fechamentoEfetivoWrap');
    if(!wrap){ return; }
    const config = empresaConfigPeriodoAtual();
    const refEl = document.getElementById('periodo_ref');
    const ateEl = document.getElementById('data_ate');
    let parcial = false;
    let foraDoPeriodo = false;
    let periodoAtual = null;
    if(config.ativo && refEl && refEl.value){
        periodoAtual = periodoPersonalizadoJS(config, refEl.value);
    }
    if(periodoAtual && ateEl && ateEl.value){
        if(ateEl.value < periodoAtual.inicio || ateEl.value > periodoAtual.fim){
            foraDoPeriodo = true;
        }else if(ateEl.value < periodoAtual.fim){
            parcial = true;
        }
    }
    wrap.querySelectorAll('.campo-fit-content').forEach(function(el){
        if(el.dataset.origDisplay === undefined){
            el.dataset.origDisplay = el.style.display || '';
        }
        el.style.display = parcial ? 'none' : el.dataset.origDisplay;
    });
    wrap.querySelectorAll('input, select, textarea').forEach(function(el){
        el.disabled = parcial;
    });
    atualizarDependentesFechamento();
    const resumo = document.getElementById('periodoResumoCustom');
    if(resumo && config.ativo && refEl && refEl.value){
        if(!periodoAtual){
            if(config.inicio_vigencia){
                resumo.innerHTML = '<strong style="color:#a94442;">Competência anterior ao início do período personalizado ('
                    + dataIsoParaBr(config.inicio_vigencia) + ').</strong>';
            }
            return;
        }
        const comp = refEl.value.split('-').reverse().join('/');
        let situacao = ' — Endosso final (fechamento efetivo do período)';
        if(foraDoPeriodo){
            situacao = ' <strong style="color:#a94442;">— Data Até fora do período selecionado</strong>';
        }else if(parcial){
            situacao = ' <strong style="color:#a94442;">— Endosso parcial (prévia, sem pagamentos/descontos)</strong>';
        }
        resumo.innerHTML = 'Competência ' + comp + ': ' + dataIsoParaBr(periodoAtual.inicio) + ' a ' + dataIsoParaBr(periodoAtual.fim) + situacao;
    }
}

function atualizarResumoPeriodoCustom(){
    const config = empresaConfigPeriodoAtual();
    const wrapRef = document.getElementById('periodo_ref');
    const resumo = document.getElementById('periodoResumoCustom');
    const ativo = !!(config && config.ativo);
    if(wrapRef){
        const field = wrapRef.closest('.campo-fit-content');
        if(field){ field.style.display = ativo ? '' : 'none'; }
    }
    if(resumo){ resumo.style.display = ativo ? '' : 'none'; }
    if(!ativo){
        const wrapEfetivo = document.getElementById('fechamentoEfetivoWrap');
        if(wrapEfetivo){
            wrapEfetivo.querySelectorAll('.campo-fit-content').forEach(function(el){
                if(el.dataset.origDisplay === undefined){ el.dataset.origDisplay = el.style.display || ''; }
                el.style.display = el.dataset.origDisplay;
            });
            wrapEfetivo.querySelectorAll('input, select, textarea').forEach(function(el){ el.disabled = false; });
        }
        return;
    }
    if(wrapRef && !wrapRef.value){
        wrapRef.value = referenciaPadraoJS(config);
    }
    atualizarModoEndossoPersonalizado();
}

function preencherDatasDoPeriodoPersonalizado(){
    const config = empresaConfigPeriodoAtual();
    const refEl = document.getElementById('periodo_ref');
    const deEl = document.getElementById('data_de');
    const ateEl = document.getElementById('data_ate');
    if(!config || !config.ativo){ atualizarModoEndossoPersonalizado(); return; }
    if(!refEl || !refEl.value){
        if(refEl){ refEl.value = referenciaPadraoJS(config); }
    }
    if(!refEl || !refEl.value){ return; }
    const periodo = periodoPersonalizadoJS(config, refEl.value);
    if(!periodo){ return; }
    if(deEl){ deEl.value = periodo.inicio; }
    if(ateEl){ ateEl.value = periodo.fim; }
    atualizarModoEndossoPersonalizado();
}

function aplicarEmpresaPeriodoPersonalizado(){
    const config = empresaConfigPeriodoAtual();
    const refEl = document.getElementById('periodo_ref');
    if(config && config.ativo){
        if(refEl){ refEl.value = referenciaPadraoJS(config); }
        preencherDatasDoPeriodoPersonalizado();
    }
    atualizarResumoPeriodoCustom();
}

function sincronizarCompetenciaPelaDataDe(){
    const config = empresaConfigPeriodoAtual();
    const refEl = document.getElementById('periodo_ref');
    const deEl = document.getElementById('data_de');
    const ateEl = document.getElementById('data_ate');
    if(!config || !config.ativo || !refEl || !deEl || !deEl.value){ return; }
    const porData = periodoPorDataJS(config, deEl.value);
    if(!porData){ return; }
    if(refEl.value !== porData.ref){
        refEl.value = porData.ref;
        deEl.value = porData.inicio;
        if(ateEl){ ateEl.value = porData.fim; }
    }
}

function sincronizarCompetenciaPelaDataAte(){
    const config = empresaConfigPeriodoAtual();
    const refEl = document.getElementById('periodo_ref');
    const deEl = document.getElementById('data_de');
    const ateEl = document.getElementById('data_ate');
    if(!config || !config.ativo || !refEl || !ateEl){ return; }
    if(!/^\d{4}-\d{2}-\d{2}$/.test(ateEl.value)){ return; }
    const periodoAtual = refEl.value ? periodoPersonalizadoJS(config, refEl.value) : null;
    if(periodoAtual && ateEl.value >= periodoAtual.inicio && ateEl.value <= periodoAtual.fim){
        return;
    }
    const porData = periodoPorDataJS(config, ateEl.value);
    if(porData){
        refEl.value = porData.ref;
        if(deEl){ deEl.value = porData.inicio; }
    }
}

function attachPeriodoPersonalizadoEventos(){
    const selEmpresa = document.getElementsByName('empresa')[0];
    if(selEmpresa && !selEmpresa.dataset.periodoBound){
        selEmpresa.dataset.periodoBound = '1';
        selEmpresa.addEventListener('change', aplicarEmpresaPeriodoPersonalizado);
        if(window.jQuery){
            $('select[name="empresa"]').on('change', aplicarEmpresaPeriodoPersonalizado);
        }
    }
    const refEl = document.getElementById('periodo_ref');
    if(refEl && !refEl.dataset.periodoBound){
        refEl.dataset.periodoBound = '1';
        refEl.addEventListener('change', function(){ preencherDatasDoPeriodoPersonalizado(); });
    }
    const deEl = document.getElementById('data_de');
    if(deEl && !deEl.dataset.periodoBound){
        deEl.dataset.periodoBound = '1';
        deEl.addEventListener('change', function(){
            sincronizarCompetenciaPelaDataDe();
            atualizarModoEndossoPersonalizado();
        });
    }
    const ateEl = document.getElementById('data_ate');
    if(ateEl && !ateEl.dataset.periodoBound){
        ateEl.dataset.periodoBound = '1';
        ateEl.addEventListener('change', function(){
            sincronizarCompetenciaPelaDataAte();
            atualizarModoEndossoPersonalizado();
        });
        ateEl.addEventListener('input', function(){ atualizarModoEndossoPersonalizado(); });
    }
    const config = empresaConfigPeriodoAtual();
    if(config && config.ativo){
        if(refEl && !refEl.value){
            refEl.value = referenciaPadraoJS(config);
        }
        const deElAtual = document.getElementById('data_de');
        const ateElAtual = document.getElementById('data_ate');
        if(refEl && refEl.value && (!deElAtual || !deElAtual.value) && (!ateElAtual || !ateElAtual.value)){
            preencherDatasDoPeriodoPersonalizado();
        }
    }
    atualizarResumoPeriodoCustom();
}

function abrirFinalizacaoParcial(id){
    if(typeof Swal === 'undefined'){
        if(!confirm('Finalizar o período deste endosso parcial? Pagamentos e descontos serão aplicados agora.')){ return; }
        const form = document.createElement('form');
        form.method = 'post';
        form.action = window.location.pathname;
        const add = (name, value) => {
            const input = document.createElement('input');
            input.type = 'hidden'; input.name = name; input.value = value;
            form.appendChild(input);
        };
        add('id', id);
        add('acao', 'finalizarParcial()');
        add('pagar_horas', 'nao');
        add('descontar_horas', 'nao');
        add('zerarSaldoNegativo', 'nao');
        document.body.appendChild(form);
        form.submit();
        return;
    }
    Swal.fire({
        title: 'Finalizar período',
        width: 720,
        html:
            '<div style="text-align:left;font-size:13px;line-height:1.5;">' +
            '<p>Este fechamento consolidará todos os endossos parciais ativos do período e aplicará <b>pagamentos, descontos e faltas</b> uma única vez.</p>' +
            '<div style="margin-top:8px;"><b>Pagar Horas Extras?</b><br>' +
            '<label><input type="radio" name="swal_pagar_horas" value="nao" checked> Não (ordem automática)</label> ' +
            '<label style="margin-left:10px;"><input type="radio" name="swal_pagar_horas" value="sim"> Sim</label>' +
            '<div style="margin-top:4px;"><label>Máx. de HE a pagar (HE 50% + banco): <input id="swal_extraPago" type="text" inputmode="numeric" autocomplete="off" placeholder="00:00" style="width:90px;" disabled></label></div></div>' +
            '<div style="margin-top:8px;"><b>Descontar atrasos?</b><br>' +
            '<label><input type="radio" name="swal_descontar_horas" value="nao" checked> Não</label> ' +
            '<label style="margin-left:10px;"><input type="radio" name="swal_descontar_horas" value="sim"> Sim</label>' +
            '<div style="margin-top:4px;"><label>Horas a descontar: <input id="swal_horas_descontar" type="text" inputmode="numeric" autocomplete="off" placeholder="00:00" style="width:90px;" disabled></label></div></div>' +
            '<div style="margin-top:8px;"><b>Zerar saldos negativos?</b><br>' +
            '<label><input type="radio" name="swal_zerar" value="nao" checked> Não</label> ' +
            '<label style="margin-left:10px;"><input type="radio" name="swal_zerar" value="sim"> Sim</label></div>' +
            '</div>',
        showCancelButton: true,
        confirmButtonText: 'Finalizar período',
        cancelButtonText: 'Cancelar',
        focusConfirm: false,
        didOpen: function(){
            const syncDependentes = function(){
                const pagarSim = document.querySelector('input[name="swal_pagar_horas"]:checked')?.value === 'sim';
                const descontarSim = document.querySelector('input[name="swal_descontar_horas"]:checked')?.value === 'sim';
                const campoExtra = document.getElementById('swal_extraPago');
                const campoHoras = document.getElementById('swal_horas_descontar');
                if(campoExtra){
                    campoExtra.disabled = !pagarSim;
                    campoExtra.style.backgroundColor = pagarSim ? '' : '#e9ecef';
                    campoExtra.style.cursor = pagarSim ? '' : 'not-allowed';
                }
                if(campoHoras){
                    campoHoras.disabled = !descontarSim;
                    campoHoras.style.backgroundColor = descontarSim ? '' : '#e9ecef';
                    campoHoras.style.cursor = descontarSim ? '' : 'not-allowed';
                }
            };
            document.querySelectorAll('input[name="swal_pagar_horas"], input[name="swal_descontar_horas"]').forEach(function(el){
                el.addEventListener('change', syncDependentes);
            });
            ['swal_extraPago', 'swal_horas_descontar'].forEach(function(id){
                const campo = document.getElementById(id);
                if(!campo){ return; }
                campo.addEventListener('keydown', bloquearNaoNumericosHoras);
                campo.addEventListener('input', function(){ sanitizarCampoHoras(campo); });
                campo.addEventListener('blur', function(){ normalizarCampoHoras(campo); });
            });
            syncDependentes();
        },
        preConfirm: function(){
            const getRadio = (name) => {
                const el = document.querySelector('input[name="' + name + '"]:checked');
                return el ? el.value : 'nao';
            };
            const pagar = getRadio('swal_pagar_horas');
            const campoExtra = document.getElementById('swal_extraPago');
            if(pagar === 'sim'){ normalizarCampoHoras(campoExtra); }
            const extra = pagar === 'sim' ? (campoExtra?.value.trim() || '') : '';
            const descontar = getRadio('swal_descontar_horas');
            const campoHoras = document.getElementById('swal_horas_descontar');
            if(descontar === 'sim'){ normalizarCampoHoras(campoHoras); }
            const horas = descontar === 'sim' ? (campoHoras?.value.trim() || '') : '';
            const zerar = getRadio('swal_zerar');
            if(pagar === 'sim' && extra !== '' && !/^\d{2,4}:\d{2}$/.test(extra)){
                Swal.showValidationMessage('Máx. de HE inválido. Use hh:mm.');
                return false;
            }
            if(descontar === 'sim' && horas !== '' && !/^\d{2,4}:\d{2}$/.test(horas)){
                Swal.showValidationMessage('Horas a descontar inválidas. Use hh:mm.');
                return false;
            }
            return {pagar_horas: pagar, extraPago: extra, descontar_horas: descontar, horas_a_descontar: horas, zerarSaldoNegativo: zerar};
        }
    }).then(function(res){
        if(!res.isConfirmed || !res.value){ return; }
        const form = document.createElement('form');
        form.method = 'post';
        form.action = window.location.pathname;
        const add = (name, value) => {
            const input = document.createElement('input');
            input.type = 'hidden'; input.name = name; input.value = value;
            form.appendChild(input);
        };
        add('id', id);
        add('acao', 'finalizarParcial()');
        add('pagar_horas', res.value.pagar_horas);
        add('extraPago', res.value.extraPago);
        add('descontar_horas', res.value.descontar_horas);
        add('horas_a_descontar', res.value.horas_a_descontar);
        add('zerarSaldoNegativo', res.value.zerarSaldoNegativo);
        document.body.appendChild(form);
        form.submit();
    });
}
