/* NOC 360: recolher grupos da Tabela principal, abrir a gaveta pelo endereço (#abrir=chave) e os avisos dos formulários. */
(() => {
    document.addEventListener('click', (ev) => {
        const t = ev.target.closest('.noc-grp-title[data-toggle]');
        if (!t) return;
        const g = t.closest('.noc-grp');
        const closed = g.classList.toggle('closed');
        t.setAttribute('aria-expanded', closed ? 'false' : 'true');
    });
    // links "voltar ao dia" etc.: #abrir=d-2026-06-12 abre a gaveta daquele item
    window.addEventListener('load', () => {
        const m = /abrir=([\w-]+)/.exec(location.hash);
        if (m && window.OakDrawer) setTimeout(() => window.OakDrawer.fromTemplate(m[1]), 150);
    });
    // confirmação sem onclick inline (CSP): <button data-confirm="texto">
    document.addEventListener('click', (ev) => {
        const b = ev.target.closest('[data-confirm]');
        if (b && !window.confirm(b.dataset.confirm)) { ev.preventDefault(); ev.stopPropagation(); }
    }, true);
    // dia de início/fim das férias: fim acompanha o início
    document.addEventListener('change', (ev) => {
        const i = ev.target.closest('input[data-fim]');
        if (!i) return;
        const f = document.getElementById(i.dataset.fim);
        if (f && (!f.value || f.value < i.value)) f.value = i.value;
        if (f) f.min = i.value;
    });
})();

// tipo de escala: os dias da semana só valem para 8x5 (apaga o seletor no 12x36)
(function () {
    document.addEventListener('change', function (ev) {
        const s = ev.target.closest('[data-sched]');
        if (!s) return;
        const wd = s.closest('form').querySelector('.noc-wd');
        if (wd) wd.classList.toggle('off', s.value !== '8x5');
    });
})();
