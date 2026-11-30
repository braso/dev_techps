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
        var horario = document.querySelector("[data-demo-horario]");
        var custom = document.querySelector("[data-demo-custom]");
        if (horario && custom) {
            function syncHorario() {
                custom.hidden = horario.value !== "custom";
            }
            horario.addEventListener("change", syncHorario);
            syncHorario();
        }

        if (document.body.getAttribute("data-auto-print") === "1") {
            var imprimir = function () {
                window.setTimeout(function () {
                    try { window.print(); } catch (err) {}
                }, 700);
            };
            if (document.readyState === "complete") {
                imprimir();
            } else {
                window.addEventListener("load", imprimir);
            }
        }
    });
})();
