<style>
	.th-align {
		text-align: center; /* Define o alinhamento horizontal desejado, pode ser center, left ou right */
		vertical-align: middle !important; /* Define o alinhamento vertical desejado, pode ser top, middle ou bottom */
	}
	
	#saldo {
		margin-top: 9px !important;
		text-align: center;
	}

	#saldo > thead > tr > th {
		text-align: center;
	}

	.caption{
		width: 100%;
	}

	div.portlet-title > div > span > div.table-responsive{
		max-width: 50%;
	}
</style>

<form name="form_imprimir_relatorio" method="post" target="_blank">
	<input type="hidden" name="acao" value="imprimir_relatorio">
	<input type="hidden" name="idMotoristaEndossado">
	<input type="hidden" name="matriculaMotoristaEndossado">
	<input type="hidden" name="busca_empresa">
	<input type="hidden" name="busca_data">
	<input type="hidden" name="busca_motorista">
	<input type="hidden" name="busca_situacao">
</form>

<script>
	var form = document.form_imprimir_relatorio;
	<?=
		"form.idMotoristaEndossado.value 		= '".(!empty($aIdMotoristaEndossado)? implode(",", $aIdMotoristaEndossado) : "")."';
		form.matriculaMotoristaEndossado.value 	= '".(!empty($aMatriculaMotoristaEndossado)? implode(",", $aMatriculaMotoristaEndossado): '')."';
		form.busca_empresa.value 				= '".(!empty($_POST["busca_empresa"])? $_POST["busca_empresa"]: "")."';
		form.busca_data.value 					= '".(!empty($_POST["busca_data"])? $_POST["busca_data"]: "")."';
		form.busca_motorista.value 				= '".(!empty($_POST["busca_motorista"])? $_POST["busca_motorista"]: "")."';
		form.busca_situacao.value 				= '".(!empty($_POST["busca_situacao"])? $_POST["busca_situacao"]: "")."';
		form.id.value 							= '".(!empty($motorista["enti_nb_id"])? $motorista["enti_nb_id"]: "")."';
		let select2URL = '{$select2URL}'"
	?>

	function ajustarPonto(idMotorista, data) {
		document.form_ajuste_ponto.idMotorista.value = idMotorista;
		document.form_ajuste_ponto.data.value = data;
		document.form_ajuste_ponto.submit();
	}

	function endossoDoisDigitos(valor) {
		return ('0' + valor).slice(-2);
	}

	function endossoDiasNoMes(ano, mes) {
		return new Date(ano, mes, 0).getDate();
	}

	function endossoFimCompetencia(empresaId, competencia) {
		var partes = String(competencia || '').split('-');
		var ano = parseInt(partes[0], 10);
		var mes = parseInt(partes[1], 10);
		if (!ano || !mes || mes < 1 || mes > 12) {
			return '';
		}
		var diasNoMes = endossoDiasNoMes(ano, mes);
		var fimCivil = competencia + '-' + endossoDoisDigitos(diasNoMes);
		var configs = window.endossoPeriodoEmpresas || {};
		var cfg = configs[String(empresaId)] || null;
		if (!cfg || !cfg.ativo) {
			return fimCivil;
		}
		var diaInicio = parseInt(cfg.dia_inicio, 10);
		var diaFim = parseInt(cfg.dia_fim, 10);
		if (!(diaInicio >= 1 && diaInicio <= 31 && diaFim >= 1 && diaFim <= 31)) {
			return fimCivil;
		}
		var vigencia = String(cfg.inicio_vigencia || '');
		if (vigencia && !/^\d{4}-\d{2}-\d{2}$/.test(vigencia)) {
			return fimCivil;
		}
		var fim = competencia + '-' + endossoDoisDigitos(Math.min(diaFim, diasNoMes));
		if (vigencia && fim < vigencia) {
			return fimCivil;
		}
		var anoIni = ano;
		var mesIni = mes;
		if (diaFim < diaInicio) {
			anoIni = mes === 1 ? ano - 1 : ano;
			mesIni = mes === 1 ? 12 : mes - 1;
		}
		var diasNoMesIni = endossoDiasNoMes(anoIni, mesIni);
		var inicio = String(anoIni) + '-' + endossoDoisDigitos(mesIni) + '-' + endossoDoisDigitos(Math.min(diaInicio, diasNoMesIni));
		if (vigencia && inicio < vigencia) {
			inicio = vigencia;
		}
		if (fim < inicio) {
			return fimCivil;
		}
		return fim;
	}

	function selecionaMotorista(idEmpresa) {
		var campoData = document.querySelector('[name="busca_data"]');
		var competencia = campoData ? String(campoData.value || '') : '';
		if (!/^\d{4}-\d{2}$/.test(competencia)) {
			var hoje = new Date();
			competencia = hoje.getFullYear() + '-' + ('0' + (hoje.getMonth() + 1)).slice(-2);
		}
		var empresaId = parseInt(idEmpresa, 10) || 0;
		var fimCompetencia = endossoFimCompetencia(empresaId, competencia);

		let condicoes = '&condicoes='+encodeURI('enti_tx_status = "ativo"');
		if(idEmpresa > 0){
			condicoes += encodeURI(' AND enti_tx_ocupacao IN ("Motorista", "Ajudante", "Funcionário") AND enti_nb_empresa = "'+idEmpresa+'"');
			$('.busca_motorista')[0].innerHTML = null;
		}else{
			condicoes += encodeURI(' AND enti_tx_ocupacao IN ("Motorista", "Ajudante", "Funcionário")');
		}
		condicoes += encodeURI(' AND (enti_tx_admissao IS NULL OR enti_tx_admissao <= "'+fimCompetencia+'")');

		// Verifique se o elemento está usando Select2 antes de destruí-lo
		if ($('.busca_motorista').data('select2')) {
			$('.busca_motorista').select2('destroy');
		}

		$.fn.select2.defaults.set("theme", "bootstrap");
		$('.busca_motorista').select2({
			language: 'pt-BR',
			placeholder: 'Selecione um item',
			allowClear: true,
			ajax: {
				url: select2URL+condicoes,
				dataType: 'json',
				delay: 250,
				processResults: function(data) {
					return {
						results: data
					};
				},
				cache: true
			}
		});
	}
</script>
