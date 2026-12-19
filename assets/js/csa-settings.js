/* Pantalla de Configuración (/gestion/settings): temas, buscador, filas
   desplegables, botones −/+, ejemplos y aviso de cambios sin guardar.
   Opt-in por [data-cfg-form]: en el resto de páginas no hace nada. */
function initSettings() {
    var form = document.querySelector('[data-cfg-form]');
    if (!form) { return; }
    var topics = Array.prototype.slice.call(document.querySelectorAll('[data-cfg-topic]'));
    // Los temas viven en el menú lateral (grupo Configuración).
    var links = Array.prototype.slice.call(document.querySelectorAll('.csa-sidebar [data-cfg-topic-link]'));
    var search = document.querySelector('[data-cfg-search]');
    var empty = document.querySelector('[data-cfg-empty]');
    var savebar = document.querySelector('[data-cfg-savebar]');
    var savebarText = document.querySelector('[data-cfg-savebar-text]');
    var submitting = false;

    // --- Temas -------------------------------------------------------
    // El tema activo va en el ancla de la URL. Las redirecciones tras
    // guardar o ejecutar una tarea conservan el ancla de la petición, así
    // que basta con ponerla también en la `action` de los formularios para
    // volver al mismo tema y no al primero.
    function showTopic(slug) {
        if (!topics.some(function (t) { return t.dataset.cfgTopic === slug; })) {
            slug = topics[0].dataset.cfgTopic;
        }
        topics.forEach(function (t) { t.hidden = t.dataset.cfgTopic !== slug; });
        links.forEach(function (a) { a.classList.toggle('csa-sidebar__link--active', a.dataset.cfgTopicLink === slug); });
        var crumb = document.querySelector('[data-cfg-crumb]');
        var title = document.querySelector('[data-cfg-topic="' + slug + '"] .cfg-topic__title');
        if (crumb && title) { crumb.textContent = title.textContent; }
        document.querySelectorAll('form[data-cfg-form], form[data-cfg-cron-form]').forEach(function (f) {
            f.action = f.action.split('#')[0] + '#' + slug;
        });
    }
    document.addEventListener('click', function (e) {
        var link = e.target.closest('[data-cfg-topic-link]');
        if (!link) { return; }
        e.preventDefault();
        if (search.value) { search.value = ''; applySearch(); }
        history.replaceState(null, '', '#' + link.dataset.cfgTopicLink);
        showTopic(link.dataset.cfgTopicLink);
        var target = link.dataset.cfgScroll && document.getElementById(link.dataset.cfgScroll);
        if (target) {
            setOpen(target, true);
            target.scrollIntoView({ block: 'center' });
        }
    });
    showTopic(location.hash.slice(1));
    // Atrás/adelante del navegador, o un enlace de otra pantalla a #tema.
    window.addEventListener('hashchange', function () { showTopic(location.hash.slice(1)); });

    // --- Filas desplegables ------------------------------------------
    // Un solo mecanismo para todas: clic en el texto, en el estado o en la
    // flecha. El control (interruptor, número, hora) no despliega.
    function setOpen(row, open) {
        row.classList.toggle('is-open', open);
        var caret = row.querySelector(':scope > .cfg-caret');
        if (caret) { caret.setAttribute('aria-expanded', open ? 'true' : 'false'); }
    }
    var OPERABLE = 'a, button:not(.cfg-caret), input, select, textarea, label, .cfg-num, .cfg-time';
    form.addEventListener('click', function (e) {
        var target = e.target;
        var row = target.closest('[data-cfg-expandable]');
        var selecting = window.getSelection && !window.getSelection().isCollapsed;
        if (!row || selecting || target.closest(OPERABLE)) { return; }
        var isOpen = row.classList.contains('is-open');
        // Cerrada, todo el hover pliega/despliega. Abierta, sólo lo que lo
        // parece: la cabecera (texto, estado, control, flecha) y el vacío de la
        // fila o del panel. El texto y los recuadros del panel no, que ahí se
        // selecciona o se opera.
        var header = target.closest('.cfg-row__main, .cfg-row__meta, .cfg-row__control, .cfg-caret');
        var onHeader = header && header.parentNode === row;
        var onBlank = target === row || (target.matches('.cfg-row__panel') && target.parentNode === row);
        if (!isOpen || onHeader || onBlank) { setOpen(row, !isOpen); }
    });

    // --- Buscador ----------------------------------------------------
    // Busca en todos los temas a la vez: con texto, enseña cada tema que
    // tenga alguna coincidencia y, dentro, sólo los ajustes que coinciden.
    function normalize(text) {
        // La marca "● sin guardar" no es del ajuste: no debe dar coincidencias.
        return text.replace(/● (ajustes )?sin guardar/g, '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');
    }
    function applySearch() {
        var q = normalize(search.value.trim());
        if (!q) {
            document.querySelectorAll('[data-cfg-item], [data-cfg-task]').forEach(function (el) { el.hidden = false; });
            document.querySelectorAll('.cfg-block').forEach(function (b) { b.hidden = false; });
            empty.hidden = true;
            showTopic((location.hash || '').slice(1));
            return;
        }
        var any = false;
        topics.forEach(function (topic) {
            var hits = 0;
            topic.querySelectorAll('[data-cfg-task]').forEach(function (task) {
                var match = normalize(task.textContent).indexOf(q) !== -1;
                task.hidden = !match;
                if (match) {
                    hits++;
                    // Si lo que coincide está en los ajustes de la tarea, se abre.
                    var panel = task.querySelector('.cfg-attached');
                    if (panel && normalize(panel.textContent).indexOf(q) !== -1) { setOpen(task, true); }
                }
            });
            topic.querySelectorAll('[data-cfg-item]').forEach(function (row) {
                if (row.closest('[data-cfg-task]')) { return; }
                var match = normalize(row.textContent).indexOf(q) !== -1;
                row.hidden = !match;
                if (match) { hits++; }
            });
            // Un bloque sin ninguna fila a la vista no deja su caja vacía.
            topic.querySelectorAll('.cfg-block').forEach(function (b) { b.hidden = !b.querySelector(':scope > .cfg-list > .cfg-row:not([hidden])'); });
            topic.hidden = hits === 0;
            any = any || hits > 0;
        });
        links.forEach(function (a) { a.classList.remove('csa-sidebar__link--active'); });
        empty.hidden = any;
    }
    search.addEventListener('input', applySearch);

    // --- Cambios sin guardar -----------------------------------------
    // Se comparan con el valor con el que se pintó la página, así deshacer
    // un cambio a mano también apaga el aviso.
    var fields = Array.prototype.slice.call(form.querySelectorAll('input[name^="settings["], textarea[name^="settings["]'));
    function current(el) { return el.type === 'checkbox' ? el.checked : el.value; }
    function initial(el) { return el.type === 'checkbox' ? el.defaultChecked : el.defaultValue; }
    function labelOf(el) {
        var row = el.closest('[data-cfg-item]');
        var label = row && row.querySelector('.cfg-row__label');
        return label ? label : null;
    }
    // Borrador: lo editado y no guardado sobrevive a una recarga (F5) dentro
    // de la pestaña. El cuadro nativo de «¿salir?» no admite estilo ni texto,
    // y conservar los cambios es mejor que preguntar por ellos.
    var DRAFT_KEY = 'cfg-settings-draft';
    function saveDraft(dirty) {
        try {
            if (dirty.length === 0) { sessionStorage.removeItem(DRAFT_KEY); return; }
            var draft = {};
            dirty.forEach(function (el) { draft[el.name] = current(el); });
            sessionStorage.setItem(DRAFT_KEY, JSON.stringify(draft));
        } catch (err) { /* sin almacenamiento: se pierde el borrador, no la pantalla */ }
    }
    function restoreDraft() {
        try {
            var draft = JSON.parse(sessionStorage.getItem(DRAFT_KEY) || '{}');
            fields.forEach(function (el) {
                if (!(el.name in draft)) { return; }
                if (el.type === 'checkbox') { el.checked = !!draft[el.name]; } else { el.value = draft[el.name]; }
            });
        } catch (err) { sessionStorage.removeItem(DRAFT_KEY); }
    }
    function refreshDirty() {
        var dirty = fields.filter(function (el) { return current(el) !== initial(el); });
        fields.forEach(function (el) {
            var label = labelOf(el);
            if (!label) { return; }
            var mark = label.querySelector('.cfg-dirty');
            var isDirty = dirty.indexOf(el) !== -1 || fields.some(function (o) { return o !== el && labelOf(o) === label && current(o) !== initial(o); });
            if (isDirty && !mark) {
                mark = document.createElement('span');
                mark.className = 'cfg-dirty';
                mark.textContent = '● sin guardar';
                label.appendChild(mark);
            } else if (!isDirty && mark) {
                mark.remove();
            }
        });
        // Los ajustes de una tarea van dentro de su detalle plegado: la marca
        // sube a la línea de la tarea para que un cambio no quede escondido.
        document.querySelectorAll('.cfg-row--task').forEach(function (row) {
            var label = row.querySelector(':scope > .cfg-row__main .cfg-row__label');
            var panel = row.querySelector(':scope > .cfg-row__panel');
            var mark = label.querySelector('.cfg-inner-dirty');
            var inner = dirty.some(function (el) { return panel.contains(el); });
            if (inner && !mark) {
                mark = document.createElement('span');
                mark.className = 'cfg-inner-dirty';
                mark.textContent = '● ajustes sin guardar';
                label.appendChild(mark);
            } else if (!inner && mark) {
                mark.remove();
            }
        });
        var n = dirty.length;
        saveDraft(dirty);
        savebar.hidden = n === 0;
        savebarText.textContent = n === 1 ? '1 cambio sin guardar' : n + ' cambios sin guardar';
        return n;
    }
    // --- Botones −/+ y ejemplos ---------------------------------------
    // Los botones mueven el valor dentro de min/max y avisan como si se
    // hubiera escrito, para que el aviso de cambios y los ejemplos se enteren.
    form.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-cfg-step]');
        if (!btn) { return; }
        var input = btn.parentNode.querySelector('.cfg-num__input');
        var next = (parseInt(input.value, 10) || 0) + parseInt(btn.dataset.cfgStep, 10);
        input.value = Math.min(parseInt(input.max, 10), Math.max(parseInt(input.min, 10), next));
        input.dispatchEvent(new Event('input', { bubbles: true }));
    });
    var deliveryParts = document.querySelector('[data-delivery-day]').dataset.deliveryDay.split('-');
    var deliveryDay = new Date(+deliveryParts[0], deliveryParts[1] - 1, +deliveryParts[2]);
    function dayName(date) {
        return new Intl.DateTimeFormat('es-ES', { weekday: 'long', day: 'numeric', month: 'long' }).format(date);
    }
    function daysBefore(days) {
        return new Date(deliveryDay.getFullYear(), deliveryDay.getMonth(), deliveryDay.getDate() - days);
    }
    // Cada ejemplo lee sus campos de la fila a la que pertenece y escribe
    // una frase con el próximo reparto como referencia.
    var examples = {
        days_before: function (row) {
            var days = parseInt(row.querySelector('.cfg-num__input').value, 10);
            if (isNaN(days)) { return ''; }
            return 'Con este valor, para el reparto del *' + dayName(deliveryDay) + '* se envía el *' + dayName(daysBefore(days)) + '*.';
        },
        deadline: function (row) {
            var days = parseInt(row.querySelector('.cfg-num__input').value, 10);
            var time = row.querySelectorAll('.cfg-time__input');
            var hh = (time[0].value || '').padStart(2, '0'), mm = (time[1].value || '').padStart(2, '0');
            if (isNaN(days)) { return ''; }
            return 'Con estos valores, para el reparto del *' + dayName(deliveryDay) + '* el plazo cierra el *' + dayName(daysBefore(days)) + ' a las ' + hh + ':' + mm + '*.';
        }
    };
    function refreshExamples() {
        document.querySelectorAll('[data-cfg-example]').forEach(function (el) {
            var text = examples[el.dataset.cfgExample](el.closest('[data-cfg-item]'));
            // Los tramos entre asteriscos van en negrita; se montan como nodos, no como HTML.
            var target = el.querySelector('.cfg-example__text');
            target.textContent = '';
            text.split('*').forEach(function (part, i) {
                if (part === '') { return; }
                var node = document.createElement(i % 2 ? 'strong' : 'span');
                node.textContent = part;
                target.appendChild(node);
            });
            el.hidden = text === '';
        });
    }
    form.addEventListener('input', refreshExamples);
    form.addEventListener('reset', function () { setTimeout(refreshExamples, 0); });
    form.addEventListener('input', refreshDirty);
    form.addEventListener('change', refreshDirty);
    form.addEventListener('reset', function () { setTimeout(refreshDirty, 0); });
    form.addEventListener('submit', function () { submitting = true; sessionStorage.removeItem(DRAFT_KEY); });
    restoreDraft();
    refreshDirty();
    refreshExamples();

    // Salir con cambios sin guardar: un enlace o un botón de tarea abren
    // nuestro cuadro. La recarga no pregunta: el borrador de arriba
    // conserva lo editado.
    var leaveDialog = document.getElementById('confirm-leave');
    var proceed = null;
    function askLeave(action) {
        if (submitting || savebar.hidden) { return false; }
        proceed = action;
        var n = refreshDirty();
        leaveDialog.querySelector('.csa-modal__body p').textContent =
            (n === 1 ? 'Hay 1 cambio sin guardar' : 'Hay ' + n + ' cambios sin guardar') +
            ' en esta pantalla. Si sales ahora, se perderán.';
        leaveDialog.showModal();
        return true;
    }
    leaveDialog.querySelector('[data-csa-confirm]').addEventListener('click', function () {
        leaveDialog.close();
        submitting = true;
        sessionStorage.removeItem(DRAFT_KEY);
        proceed();
    });
    document.addEventListener('click', function (e) {
        var a = e.target.closest('a[href]');
        if (!a || e.defaultPrevented || a.target === '_blank' || e.ctrlKey || e.metaKey || e.shiftKey) { return; }
        var url = new URL(a.href, location.href);
        var samePage = url.origin === location.origin && url.pathname === location.pathname && url.search === location.search;
        if (samePage || (url.protocol !== 'http:' && url.protocol !== 'https:')) { return; }
        if (askLeave(function () { location.href = a.href; })) { e.preventDefault(); }
    });
    document.querySelectorAll('form[data-cfg-cron-form]').forEach(function (f) {
        f.addEventListener('submit', function (e) {
            if (askLeave(function () { f.submit(); })) { e.preventDefault(); }
        });
    });
}

// app.js puede cargarse antes de que exista el formulario.
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initSettings);
} else {
    initSettings();
}
