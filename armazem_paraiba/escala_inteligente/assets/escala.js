(function () {
    "use strict";

    function ready(fn) {
        if (document.readyState === "loading") {
            document.addEventListener("DOMContentLoaded", fn);
        } else {
            fn();
        }
    }

    ready(function () {
        // Base semanal: 44h é legado até 15/12/2026; 42h só vale até
        // 15/12/2027. A data de início do cenário manda na validação.
        var baseSelect = document.querySelector('select[name="base_jornada"]');
        var dataInicio = document.querySelector('input[name="data_inicio"]');
        if (baseSelect && dataInicio) {
            var syncBaseJornada = function () {
                var data = dataInicio.value || "";
                var opt42 = baseSelect.querySelector('option[value="42"]');
                var opt44 = baseSelect.querySelector('option[value="44"]');
                if (opt44) opt44.disabled = data >= "2026-12-16";
                if (opt42) opt42.disabled = data >= "2027-12-16";
                if (baseSelect.selectedOptions && baseSelect.selectedOptions[0] && baseSelect.selectedOptions[0].disabled) {
                    baseSelect.value = data >= "2027-12-16" ? "40" : (data >= "2026-12-16" ? "42" : "44");
                }
            };
            dataInicio.addEventListener("change", syncBaseJornada);
            dataInicio.addEventListener("input", syncBaseJornada);
            syncBaseJornada();
        }

        // Escala mensal: os dois modos de cadastro são mutuamente exclusivos.
        var modosCadastro = document.querySelectorAll("[data-esci-modo]");
        modosCadastro.forEach(function (checkbox) {
            checkbox.addEventListener("change", function () {
                if (!this.checked) return;
                modosCadastro.forEach(function (outro) {
                    if (outro !== checkbox) outro.checked = false;
                });
            });
        });

        // Operação: liga/desliga horários conforme "aberto" e "24h".
        document.querySelectorAll("[data-op-row]").forEach(function (row) {
            var aberto = row.querySelector(".esci-op-aberto");
            var is24 = row.querySelector(".esci-op-24h");
            var times = row.querySelectorAll(".esci-op-time");

            function sync() {
                if (!aberto || !is24) return;
                if (is24.checked) {
                    aberto.checked = true;
                }
                var disabled = !aberto.checked || is24.checked;
                times.forEach(function (input) {
                    input.disabled = disabled;
                    if (is24.checked) {
                        if (input.name.indexOf("[abre]") !== -1) input.value = "00:00";
                        if (input.name.indexOf("[fecha]") !== -1) input.value = "24:00";
                    }
                });
            }

            if (aberto) aberto.addEventListener("change", sync);
            if (is24) is24.addEventListener("change", sync);
            sync();
        });

        // Demanda: adicionar, remover, reindexar e copiar domingo.
        function nextIndex(tbody) {
            var max = -1;
            tbody.querySelectorAll("tr").forEach(function (tr) {
                tr.querySelectorAll("input, select").forEach(function (el) {
                    var m = (el.name || "").match(/faixas\[\d+\]\[(\d+)\]/);
                    if (m) max = Math.max(max, parseInt(m[1], 10));
                });
            });
            return max + 1;
        }

        function reindex(tbody, fid) {
            var idx = 0;
            tbody.querySelectorAll("tr").forEach(function (tr) {
                tr.querySelectorAll("input, select").forEach(function (el) {
                    if (!el.name) return;
                    var re = new RegExp("faixas\\[" + fid + "\\]\\[\\d+\\]");
                    el.name = el.name.replace(re, "faixas[" + fid + "][" + idx + "]");
                });
                idx++;
            });
        }

        document.querySelectorAll(".esci-add-faixa").forEach(function (btn) {
            btn.addEventListener("click", function () {
                var targetId = btn.getAttribute("data-target");
                var templateId = btn.getAttribute("data-template");
                var tbody = document.getElementById(targetId);
                var template = document.getElementById(templateId);
                if (!tbody || !template) return;
                var fid = (tbody.id || "").replace("faixas-", "");
                var idx = nextIndex(tbody);
                var html = template.innerHTML.replace(/__IDX__/g, String(idx));
                var temp = document.createElement("tbody");
                temp.innerHTML = html;
                var row = temp.querySelector("tr");
                if (!row) return;
                tbody.appendChild(row);
            });
        });

        document.addEventListener("click", function (e) {
            var remove = e.target.closest(".esci-remove-faixa");
            if (remove) {
                var tr = remove.closest("tr");
                var tbody = tr ? tr.parentElement : null;
                if (tbody) {
                    var fid = (tbody.id || "").replace("faixas-", "");
                    tr.remove();
                    reindex(tbody, fid);
                }
                return;
            }

            var copy = e.target.closest(".esci-copy-row");
            if (copy) {
                var row = copy.closest("tr");
                if (!row) return;
                var inputs = row.querySelectorAll(".esci-demand-input");
                if (!inputs.length) return;
                var first = inputs[0].value;
                inputs.forEach(function (input) { input.value = first; });
            }
        });

        // Demanda: escala mínima dispensa as faixas detalhadas.
        var escalaMinima = document.querySelector("[data-escala-minima]");
        var demandDetail = document.querySelector("[data-demand-detail]");
        var demandSummary = document.querySelector("[data-demand-min-summary]");

        function syncDemandMode() {
            if (!escalaMinima) return;
            var on = escalaMinima.checked;
            if (demandDetail) {
                demandDetail.hidden = on;
                demandDetail.querySelectorAll("input, select, button").forEach(function (el) {
                    el.disabled = on;
                });
            }
            if (demandSummary) {
                demandSummary.hidden = !on;
            }
        }

        if (escalaMinima) {
            escalaMinima.addEventListener("change", syncDemandMode);
            syncDemandMode();
        }

        // Máscara de horário: digita a hora, os dois-pontos entram sozinhos e
        // depois os minutos. Ex.: 8 -> 08: | 18 -> 18: | 830 -> 08:30.
        function formatarHoraDigitada(valor) {
            var digitos = String(valor || "").replace(/\D/g, "").slice(0, 4);
            if (digitos === "") return "";

            if (digitos.length === 4) {
                return digitos.slice(0, 2) + ":" + digitos.slice(2);
            }
            if (digitos.length === 3) {
                if (parseInt(digitos.charAt(0), 10) >= 3) {
                    return "0" + digitos.charAt(0) + ":" + digitos.slice(1);
                }
                return digitos.slice(0, 2) + ":" + digitos.slice(2);
            }
            if (digitos.length === 1) {
                var primeiro = parseInt(digitos, 10);
                if (primeiro >= 3) return "0" + digitos + ":";
                return digitos;
            }

            var hora = parseInt(digitos, 10);
            if (hora > 24) {
                return "0" + digitos.charAt(0) + ":" + digitos.charAt(1);
            }
            return digitos + ":";
        }

        document.addEventListener("keydown", function (e) {
            var el = e.target;
            if (!el.classList || !el.classList.contains("esci-time")) return;
            if (e.ctrlKey || e.metaKey || e.altKey) return;
            if (e.key !== "Backspace" && e.key !== "Delete" && !/^\d$/.test(e.key)) return;

            e.preventDefault();
            var digitos = String(el.value || "").replace(/\D/g, "");
            var inicio = el.selectionStart;
            var fim = el.selectionEnd;

            if (e.key === "Backspace") {
                digitos = (inicio !== fim) ? "" : digitos.slice(0, -1);
            } else if (e.key === "Delete") {
                digitos = "";
            } else {
                if (inicio !== fim) digitos = "";
                digitos = (digitos + e.key).slice(0, 4);
            }

            var formatado = formatarHoraDigitada(digitos);
            el.value = formatado;
            try {
                el.setSelectionRange(formatado.length, formatado.length);
            } catch (err) {}
        }, true);

        document.addEventListener("input", function (e) {
            var el = e.target;
            if (!el.classList || !el.classList.contains("esci-time")) return;
            var formatado = formatarHoraDigitada(el.value);
            if (formatado === el.value) return;
            el.value = formatado;
            try {
                el.setSelectionRange(formatado.length, formatado.length);
            } catch (err) {}
        }, true);

        // Normaliza horários digitados (7:5 -> 07:05; 18: -> 18:00; 24:00 é permitido).
        function normalizarHora(el) {
            var v = (el.value || "").trim();
            if (v === "") return;
            var m = v.match(/^(\d{1,2}):?(\d{0,2})$/);
            if (!m) return;
            var h = parseInt(m[1], 10);
            var min = m[2] === "" ? 0 : parseInt(m[2], 10);
            if (h === 24 && min === 0) {
                el.value = "24:00";
                return;
            }
            if (h < 0 || h > 23 || min < 0 || min > 59) return;
            el.value = String(h).padStart(2, "0") + ":" + String(min).padStart(2, "0");
        }

        document.addEventListener("blur", function (e) {
            var el = e.target;
            if (!el.classList || !el.classList.contains("esci-time")) return;
            normalizarHora(el);
        }, true);

        // Garante que um horário incompleto (ex.: "08:") seja completado
        // mesmo quando o formulário é enviado com Enter.
        document.addEventListener("submit", function (e) {
            var form = e.target;
            if (!form || !form.querySelectorAll) return;
            form.querySelectorAll(".esci-time").forEach(function (el) {
                if (!el.disabled) normalizarHora(el);
            });
        }, true);
    });
})();

/* Exporta uma ou mais tabelas mensais para CSV (separador ;). */
window.esciExportTables = function (selector, filename) {
    var tabelas = Array.prototype.slice.call(document.querySelectorAll(selector || "table"));
    if (!tabelas.length) {
        alert("Nenhuma tabela para exportar.");
        return;
    }

    function limpar(texto) {
        return String(texto || "").replace(/\s+/g, " ").trim();
    }

    var linhas = [];
    tabelas.forEach(function (tabela) {
        var bloco = tabela.closest(".esci-monthly-block");
        var titulo = bloco ? limpar(bloco.querySelector("h5") ? bloco.querySelector("h5").innerText : "") : "";
        if (titulo) {
            linhas.push([titulo]);
        }
        tabela.querySelectorAll("tr").forEach(function (tr) {
            var colunas = [];
            tr.querySelectorAll("th,td").forEach(function (celula) {
                colunas.push(limpar(celula.innerText));
            });
            if (colunas.length) {
                linhas.push(colunas);
            }
        });
        linhas.push([]);
    });

    var csv = linhas.map(function (linha) {
        return linha.map(function (valor) {
            return '"' + String(valor || "").replace(/"/g, '""') + '"';
        }).join(";");
    }).join("\r\n");

    var blob = new Blob(["\ufeff" + csv], { type: "text/csv;charset=utf-8;" });
    var link = document.createElement("a");
    link.href = URL.createObjectURL(blob);
    link.download = filename || "escala_mensal.csv";
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
    setTimeout(function () { URL.revokeObjectURL(link.href); }, 1000);
};
