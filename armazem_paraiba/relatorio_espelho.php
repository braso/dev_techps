<?php
    if(empty($CONTEX)){
        //Funciona enquanto relatorio_espelho.php estiver na mesma pasta de conecta.php
        include_once "./conecta.php";
    }
	include_once $_SERVER['DOCUMENT_ROOT'].($CONTEX['path'])."/conecta.php";
    $qtdDiasFaltasNaoJustificadas = function_exists("contarDiasFaltasNaoJustificadas")
        ? contarDiasFaltasNaoJustificadas($endossoCompleto["endo_tx_pontos"] ?? [])
        : 0;
    $textoQtdDiasFaltas = $qtdDiasFaltasNaoJustificadas . ($qtdDiasFaltasNaoJustificadas === 1 ? " dia" : " dias");
	include $_SERVER['DOCUMENT_ROOT'].($CONTEX['path'])."/csv_relatorio_espelho.php";
?>
<!DOCTYPE html>
<html lang="en">


<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Espelho de Ponto</title>
    <link rel="stylesheet" href="./css/endosso.css">

    <script>
        function imprimir() {
            // Abrir a caixa de diálogo de impressão
            setTimeout(() => {
                window.print();
            }, 500);
        }
    </script>
</head>

<body>    
    <?php if(isset($extraHeader)) echo $extraHeader; ?>
    <script>
    function downloadCSV(idMotorista, nomeMotorista) {
        // Caminho do arquivo CSV no servidor
        var filePath = './arquivos/endosso_csv/'+<?=$aEmpresa["empr_nb_id"]?>+'/'+idMotorista+'/espelho-de-ponto.csv'; // Substitua pelo caminho do seu arquivo

        // Cria um link para download
        var link = document.createElement('a');

        // Configurações do link
        link.setAttribute('href', filePath);
        link.setAttribute('download', 'espelho-de-ponto-'+nomeMotorista+'.csv');

        // Adiciona o link ao documento
        document.body.appendChild(link);

        // Simula um clique no link para iniciar o download
        link.click();

        // Remove o link
        document.body.removeChild(link);
    }
    </script>


    <br>
    <div class="relatorio">
        <div class="header">
            <img src="<?=$aEmpresa['empr_tx_logo']?>" alt="Logo Empresa Esquerda">
            <h1>Espelho de Ponto</h1>
            <div class="right-logo">
                <img src="<?=$CONTEX['path']?>/imagens/logo_topo_cliente.png" alt="Logo Empresa Direita">
            </div>
        </div>
        <div class="info">
            <table class="table-header">
                <tr class="company-info">
                    <td style="padding-left: 12px; text-align: left;"><b>Empresa:</b> <?=$aEmpresa['empr_tx_nome']?></td>
                    <td style="text-align: left;"><b>CNPJ:</b> <?=$aEmpresa['empr_tx_cnpj']?></td>
                    <td colspan="2" style="text-align: left;"><b>End.</b>
                        <?="$enderecoEmpresa, $aEmpresa[cida_tx_nome]/$aEmpresa[cida_tx_uf], $aEmpresa[empr_tx_cep]"?>
                    </td>
                    <td style="text-align: left;"><b>Período:</b>
                        <?=date("d/m/Y", strtotime($endossoCompleto['endo_tx_de']))?> -
                        <?=date("d/m/Y", strtotime($endossoCompleto['endo_tx_ate']))?>
                        <?=(!empty($ehPrevia) ? "<span style='color:#a94442;'><b>(PRÉVIA — sem pagamentos/descontos)</b></span>" : "")?></td>
                </tr>

                <tr class="employee-info">
                    <td style="padding-left: 12px; text-align: left;"><b>Nome:</b> <?=$motorista['enti_tx_nome']?>
                    </td>
                    <td style="text-align: left;"><b>Função:</b> <?=$motorista['enti_tx_ocupacao']?></td>
                    <td style="text-align: left;"><b>CPF:</b> <?=$motorista['enti_tx_cpf']?></td>
                    <td style="text-align: left;"><b>Turno:</b> <?=htmlspecialchars(parametroCabecalhoJornada($motorista), ENT_QUOTES, "UTF-8")?></td>
                    <td style="text-align: left;"><b>Matrícula:</b> <?=$motorista['enti_tx_matricula']?></td>
                    <td style="text-align: left;"><b>Admissão:</b> <?=data($motorista['enti_tx_admissao'])?></td>
                </tr>
            </table>
        </div>
        <table class="table" border="1">
            <thead>
                <tr>
                    <th colspan="<?=$colspanTitulos[0]?>">PERÍODO</th>
                    <th colspan="<?=$colspanTitulos[1]?>">REGISTROS DE JORNADA</th>
                    <th colspan="<?=$colspanTitulos[2]?>">INTERVALOS</th>
                    <th colspan="<?=$colspanTitulos[3]?>">JORNADA</th>
                    <th colspan="<?=$colspanTitulos[4]?>">APURAÇÃO DO CONTROLE DA JORNADA</th>
                    <!-- <th>TRATAMENTO</th> -->
                </tr>
                <tr>
                    <?php
                        foreach($cabecalho as $key => $cab){
                            echo "<th>{$cab}</th>";
                        }
                    ?>
                </tr>
            </thead>
            <tbody>
                <?php
                    foreach ($rows as $row) {
                        if(strpos($row["jornadaPrevista"], "00:00") !== false){
                            $row["jornadaPrevista"] = "";
                        }
                        echo "<tr>";
                        foreach($cabecalho as $key => $cab){
                            echo "<td>{$row[$key]}</td>";
                        }
                        echo "</tr>";
                    }
                ?>

            </tbody>
        </table>

        <div style="display: flex; justify-content: space-between;">
            <div><b>TOTAL: <?=$qtdDiasEndossados?> dias</b></div>
            <div><b>Criação Doc.:</b> <?=date("d/m/Y H:i:s", strtotime($endossoCompleto['endo_tx_dataCadastro']))?> (UTC-3)</div>
        </div>



        <table class="table-bottom-new">
            <thead>
                <tr>
                    <th  style="width: 240px"></th>
                    <th></th>
                    <th class="space"></th>
                    <th colspan="2" class="bordered">Legendas</th>
                    <th class="space"></th>
                    <th style="width: 250px"></th>
                    <th style="width: 75px"></th>
                    <th class="space"></th>
                    <th style="width: 250px"></th>
                    <th style="width: 75px"></th>
                    <th class="space"></th>
                    <th style="width: 250px"></th>
                    <th style="width: 75px"></th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td class="bordered">Carga Horaria Prevista:</td>
                    <td class="bordered">
                        <center><?=$totalResumo['jornadaPrevista']?></center>
                    </td>
                    <td></td>
                    <td class="bordered">
                        <center><b>I</b></center>
                    </td>
                    <td class="bordered">
                        <center>Incluída Manualmente</center>
                    </td>
                    <td></td>
                    <td class="bordered">Saldo Anterior</td>
                    <td class="bordered"><?=$totalResumo['saldoAnterior']?></td>
                    <td></td>
                    <td class="bordered">Saldo Período</td>
                    <td class="bordered"><?=$totalResumo['diffSaldo']?></td>
                    <td></td>
                    <td class="bordered">Saldo Bruto</td>
                    <td class="bordered"><?=$totalResumo['saldoBruto']?></td>
                </tr>

                <tr>
                    <td class="bordered">Carga Horaria Efetiva Realizada:</td>
                    <td class="bordered">
                        <center><?=$totalResumo['diffJornadaEfetiva']?></center>
                    </td>
                    <td></td>
                    <td class="bordered">
                        <center><b>P</b></center>
                    </td>
                    <td class="bordered">
                        <center>Pré-Assinalada</center>
                    </td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                </tr>

                <tr>
                    <td class="bordered">Adicional Noturno:</td>
                    <td class="bordered">
                        <center><?=$totalResumo['adicionalNoturno']?></center>
                    </td>
                    <td></td>
                    <td class="bordered">
                        <center><b>T</b></center>
                    </td>
                    <td class="bordered">
                        <center>Outras fontes de marcação</center>
                    </td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                </tr>

                <tr>
                    <td class="bordered">Espera Indenizada:</td>
                    <td class="bordered">
                        <center><?=$totalResumo['esperaIndenizada']?></center>
                    </td>
                    <td></td>
                    <td class="bordered">
                        <center><b>DSR</b></center>
                    </td>
                    <td class="bordered">
                        <center>Descanso Semanal Remunerado e Abono </center>
                    </td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                </tr>

                <tr>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td class="bordered">
                        <center><b>*</b></center>
                    </td>
                    <td class="bordered">
                        <center>Registros excluídos manualmente </center>
                    </td>
                    <td></td>
                    <td colspan="2">
                        <hr/>
                    </td>
                    <td></td>
                    <td colspan="2">
                        <hr/>
                    </td>
                    <td></td>
                    <td></td>
                    <td></td>
                </tr>

                <tr>
                    <td class="bordered">
                        Horas Extras (<?=$motorista["enti_tx_percHESemanal"]?>%) - a pagar:
                    </td>
                    <td class="bordered">
                        <center><?=$totalResumo["HESemanalAPagar"]?></center>
                    </td>
                    <td></td>
                    <td class="bordered">
                        <center><b>D+</b></center>
                    </td>
                    <td class="bordered">
                        <center>Jornada terminada nos dias seguintes</center>
                    </td>
                    <td></td>
                    <td colspan="2">
                        <center>
                            <p>Responsável</p>
                        </center>
                    </td>
                    <td></td>
                    <td colspan="2">
                        <center>
                            <p><?=$motorista['enti_tx_nome']?></p>
                        </center>
                    </td>
                    <td></td>
                    <td></td>
                    <td></td>
                </tr>

                <tr>
                    <td class="bordered">
                        Horas Extras (<?=$motorista["enti_tx_percHEEx"]?>%) - a pagar:
                    </td>
                    <td class="bordered">
                        <center><?=$totalResumo["HEExAPagar"]?></center>
                    </td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td colspan="2">
                        <center>
                            <p><?=$motorista['enti_tx_ocupacao']?></p>
                        </center>
                    </td>
                    <td></td>
                    <td></td>
                    <td></td>
                </tr>

                <tr>
                    <td class="bordered">
                        Descontos inseridos manualmente:
                    </td>
                    <td class="bordered">
                        <center><?=$totalResumo["desconto_manual"]?></center>
                    </td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                </tr>
                <tr>
                    <td class="bordered">
                        Descontos por falta não justificada:
                    </td>
                    <td class="bordered">
                        <center><?=$totalResumo["desconto_faltas_nao_justificadas"]?> H</center>
                    </td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                </tr>
                <tr>
                    <td class="bordered">
                        Faltas não justificadas apuradas:
                    </td>
                    <td class="bordered">
                        <center><?=$textoQtdDiasFaltas?></center>
                    </td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                </tr>
                <tr>
                    <td class="bordered">
                        Faltas abatidas das horas 50% a receber:
                    </td>
                    <td class="bordered">
                        <center><?=$totalResumo["faltas_abatidas_he50"]?></center>
                    </td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                </tr>
                <tr>
                    <td class="bordered">
                        Faltas abatidas do saldo de horas:
                    </td>
                    <td class="bordered">
                        <center><?=$totalResumo["faltas_abatidas_saldo"]?></center>
                    </td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                </tr>
                <tr>
                    <td class="bordered">
                        Faltas convertidas em saldo negativo:
                    </td>
                    <td class="bordered">
                        <center><?=$totalResumo["faltas_saldo_negativo"]?></center>
                    </td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                </tr>
                <tr>
                    <td class="bordered">
                        Faltas absorvidas pela empresa:
                    </td>
                    <td class="bordered">
                        <center><?=$totalResumo["faltas_absorvidas"]?></center>
                    </td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                </tr>
                <tr>
                    <td class="bordered">
                        Faltas perdoadas:
                    </td>
                    <td class="bordered">
                        <center><?=$totalResumo["faltas_perdoadas"]?></center>
                    </td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                </tr>
                <tr>
                    <td class="bordered">
                        Saldo Final (após pagamentos):
                    </td>
                    <td class="bordered">
                        <center><?=$totalResumo["saldoFinal"]?></center>
                    </td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td colspan="3" id="impressao"><b>Emissão Doc.:</b> <?=date("d/m/Y H:i:s")." (UTC-3)"?></td>
                </tr>

            </tbody>
        </table>
        <div id='exporta'>
            <?= implode("", $botoes) ?>
        </div>
    </div>
    <div style="page-break-after: always;"></div>
</body>
</html>