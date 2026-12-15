/* Gamificação & Bonificação — editor de faixas */
(function () {
    function init() {
        var container = document.getElementById('gam-regra-rows');
        if (!container) return;

        var max = 5;
        var teto = parseInt(container.getAttribute('data-teto') || '0', 10);
        var money = new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' });

        function rows() {
            return Array.prototype.slice.call(container.querySelectorAll('.gam-regra-row'));
        }

        function update() {
            var prev = null;
            var lista = rows();
            lista.forEach(function (row, i) {
                var num = row.querySelector('.gam-regra-num');
                var de = row.querySelector('.gam-regra-de');
                var ate = row.querySelector('input[name="ate[]"]');
                var pct = row.querySelector('input[name="pct[]"]');
                var valor = row.querySelector('.gam-regra-valor');

                if (num) num.textContent = String(i + 1);
                if (i === 0) {
                    de.textContent = '0';
                } else if (prev === null || prev === '') {
                    de.textContent = '—';
                } else {
                    de.textContent = String(parseInt(prev, 10) + 1);
                }

                if (ate) {
                    ate.placeholder = (i === lista.length - 1) ? '∞ (acima de...)' : 'ex.: 10';
                }
                if (valor && pct) {
                    var p = parseInt(pct.value || '0', 10);
                    valor.textContent = money.format((teto * p / 100) / 100);
                }
                prev = ate ? ate.value.trim() : null;
            });

            var add = container.querySelector('.gam-regra-add');
            if (add) add.disabled = lista.length >= max;
        }

        container.addEventListener('input', function (e) {
            if (e.target.matches('input[name="ate[]"], input[name="pct[]"]')) update();
        });

        container.addEventListener('click', function (e) {
            if (e.target.closest('.gam-regra-remove')) {
                e.preventDefault();
                if (rows().length > 1) {
                    e.target.closest('.gam-regra-row').remove();
                    var lista = rows();
                    var ultima = lista[lista.length - 1];
                    if (ultima) {
                        var ultimoAte = ultima.querySelector('input[name="ate[]"]');
                        if (ultimoAte) ultimoAte.value = '';
                    }
                    update();
                }
                return;
            }
            if (e.target.closest('.gam-regra-add')) {
                e.preventDefault();
                if (rows().length >= max) return;
                var tpl = document.getElementById('gam-regra-template');
                if (!tpl) return;
                var clone = tpl.content.firstElementChild.cloneNode(true);
                var nome = clone.querySelector('input[name="nome[]"]');
                if (nome) nome.value = 'Faixa ' + (rows().length + 1);
                container.appendChild(clone);
                update();
            }
        });

        update();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
