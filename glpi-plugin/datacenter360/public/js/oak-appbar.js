/* Barra do plugin: o que não cabe na linha vai para "Mais". O mesmo arquivo em todos os plugins. Sem JavaScript as abas quebram em linhas. */
(function () {
    'use strict';
    function layout(bar) {
        var nav = bar.querySelector('.oak-bar-nav'), ul = bar.querySelector('.oak-bar-items');
        var more = bar.querySelector('.oak-bar-more'), pop = bar.querySelector('.oak-bar-pop');
        if (!nav || !ul || !more) { return; }
        var items = Array.prototype.slice.call(ul.children);
        items.forEach(function (li) { li.hidden = false; });
        more.hidden = true; pop.hidden = true; pop.innerHTML = '';
        var gap = 4, avail = nav.clientWidth, used = 0, i;
        function total() { var u = 0, k; for (k = 0; k < items.length; k++) { u += items[k].offsetWidth + (k ? gap : 0); } return u; }
        bar.classList.remove('oak-bar-compact');
        used = total();
        if (used <= avail) { return; }
        bar.classList.add('oak-bar-compact'); // primeiro aperta (menos folga); só então manda o resto para "Mais"
        used = total();
        if (used <= avail) { return; }
        more.hidden = false;
        avail -= more.offsetWidth + gap;
        var hidden = [];
        // esconde do fim para o começo até caber; a aba ativa nunca sai da linha
        for (i = items.length - 1; i >= 0 && used > avail; i--) {
            if (items[i].querySelector('[aria-current]')) { continue; }
            used -= items[i].offsetWidth + gap;
            items[i].hidden = true;
            hidden.unshift(items[i]);
        }
        pop.innerHTML = hidden.map(function (li) {
            var a = li.querySelector('a').cloneNode(true);
            a.className = '';
            return a.outerHTML;
        }).join('');
        more.querySelector('span').textContent = 'Mais (' + hidden.length + ')';
    }
    function init(bar) {
        bar.classList.add('oak-bar-js');
        var btn = bar.querySelector('.oak-bar-more > button'), pop = bar.querySelector('.oak-bar-pop');
        if (btn) {
            btn.addEventListener('click', function (ev) {
                ev.stopPropagation();
                var open = pop.hidden;
                pop.hidden = !open;
                btn.setAttribute('aria-expanded', open ? 'true' : 'false');
            });
            document.addEventListener('click', function (ev) {
                if (!pop.hidden && !bar.querySelector('.oak-bar-more').contains(ev.target)) { pop.hidden = true; btn.setAttribute('aria-expanded', 'false'); }
            });
            document.addEventListener('keydown', function (ev) {
                if (ev.key === 'Escape' && !pop.hidden) { pop.hidden = true; btn.setAttribute('aria-expanded', 'false'); btn.focus(); }
            });
        }
        layout(bar);
        if (window.ResizeObserver) { new ResizeObserver(function () { layout(bar); }).observe(bar); }
        else { window.addEventListener('resize', function () { layout(bar); }); }
    }
    // o título da tela (migalha, título, subtítulo e botões) entra no cartão, como no NOC 360 de produção
    var TITLES = '.crm-title,.aj-title,.c360-title,.cf-title,.sku-title,.vmo-title,.ge-title,.rh-title,.rb-title,.noc-title,.esc-title,.oat-title,.otr-title,.sf-title,.ind-title,.si360-title,.pmo-head,.mkt-title';
    function adopt(bar) {
        var host = bar.parentNode, t = null, list = document.querySelectorAll(TITLES), i;
        for (i = 0; i < list.length; i++) {
            if (!bar.contains(list[i]) && !list[i].closest('.card, .modal, .oak-drawer')) { t = list[i]; break; }
        }
        if (!t || (host && t.compareDocumentPosition(bar) & Node.DOCUMENT_POSITION_FOLLOWING)) { return; } // só título que vem depois da barra
        t.classList.add('oak-bar-moved');
        bar.appendChild(t);
    }
    function start() { Array.prototype.forEach.call(document.querySelectorAll('.oak-bar'), function (b) { adopt(b); init(b); }); }
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', start); } else { start(); }
})();
