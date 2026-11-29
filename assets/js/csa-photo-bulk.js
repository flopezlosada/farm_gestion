/*
 * csa-photo-bulk — alta en lote de productos desde fotos.
 *
 * Cada foto elegida (o arrastrada) se reduce con csa-photo-reduce.js y se
 * convierte en una fila editable: nombre (sugerido por el del fichero),
 * categoría y unidad. La foto viaja en un <input type="file"> propio de la fila
 * (rows[i][photo]), así servidor y navegador casan cada foto con su fila.
 *
 * Marcado: form[data-csa-bulk] con [data-csa-bulk-input], [data-csa-bulk-rows],
 * [data-csa-bulk-template], [data-csa-bulk-defaults], [data-csa-bulk-submit].
 */
(function () {
    'use strict';

    /** Nombres típicos de cámara/móvil: no dicen nada del producto. */
    var CAMERA_NAME = /^(img|dsc|dscn|pxl|photo|foto|image|imagen|screenshot|whatsapp)[\s._-]*[\d\s._-]/i;

    /** «tomates_cherry-2.jpg» → «Tomates cherry 2»; vacío si es un nombre de cámara. */
    function suggestName(filename) {
        var base = filename.replace(/\.[^.]*$/, '');
        if (/^[\d\s._-]*$/.test(base) || CAMERA_NAME.test(base)) { return ''; }
        var spaced = base.replace(/[_-]+/g, ' ').replace(/\s+/g, ' ').trim();
        return spaced.charAt(0).toUpperCase() + spaced.slice(1);
    }

    function init(form) {
        var input = form.querySelector('[data-csa-bulk-input]');
        var rowsBox = form.querySelector('[data-csa-bulk-rows]');
        var template = form.querySelector('[data-csa-bulk-template]');
        var defaults = form.querySelector('[data-csa-bulk-defaults]');
        var submit = form.querySelector('[data-csa-bulk-submit]');
        var drop = form.querySelector('[data-csa-bulk-drop]');
        var max = parseInt(form.getAttribute('data-max-rows'), 10) || 20;
        if (!input || !rowsBox || !template || !window.CsaPhotos || !window.DataTransfer) { return; }

        var counter = 0;

        function allValue(field) {
            var select = defaults.querySelector('[data-csa-bulk-all="' + field + '"]');
            return select ? select.value : '';
        }

        function refresh() {
            var count = rowsBox.children.length;
            submit.disabled = count === 0;
            defaults.hidden = count === 0;
        }

        function addRow(file) {
            var index = counter++;
            var row = template.content.firstElementChild.cloneNode(true);
            row.querySelector('img').src = URL.createObjectURL(file);
            Array.prototype.forEach.call(row.querySelectorAll('[data-field]'), function (el) {
                el.name = 'rows[' + index + '][' + el.getAttribute('data-field') + ']';
            });
            row.querySelector('[data-field="name"]').value = suggestName(file.name);
            row.querySelector('[data-field="category"]').value = allValue('category');
            row.querySelector('[data-field="unit"]').value = allValue('unit');

            var dt = new DataTransfer();
            dt.items.add(file);
            row.querySelector('[data-field="photo"]').files = dt.files;

            row.querySelector('[data-csa-bulk-remove]').addEventListener('click', function () {
                row.remove();
                refresh();
            });
            rowsBox.appendChild(row);
        }

        function addFiles(list) {
            var images = Array.prototype.filter.call(list, function (f) { return /^image\//.test(f.type); });
            var chosen = images.slice(0, Math.max(0, max - rowsBox.children.length));
            if (chosen.length === 0) { return; }
            rowsBox.setAttribute('aria-busy', 'true');
            Promise.all(chosen.map(window.CsaPhotos.reduce)).then(function (reduced) {
                reduced.forEach(addRow);
                rowsBox.removeAttribute('aria-busy');
                refresh();
                var firstEmpty = rowsBox.querySelector('[data-field="name"]:invalid');
                if (firstEmpty) { firstEmpty.focus(); }
            });
        }

        input.addEventListener('change', function () {
            addFiles(input.files);
            input.value = '';
        });

        ['dragenter', 'dragover'].forEach(function (type) {
            drop.addEventListener(type, function (e) { e.preventDefault(); drop.classList.add('is-over'); });
        });
        ['dragleave', 'drop'].forEach(function (type) {
            drop.addEventListener(type, function (e) { e.preventDefault(); drop.classList.remove('is-over'); });
        });
        drop.addEventListener('drop', function (e) { addFiles(e.dataTransfer.files); });

        Array.prototype.forEach.call(defaults.querySelectorAll('[data-csa-bulk-all]'), function (select) {
            select.addEventListener('change', function () {
                var field = select.getAttribute('data-csa-bulk-all');
                Array.prototype.forEach.call(rowsBox.querySelectorAll('[data-field="' + field + '"]'), function (el) {
                    el.value = select.value;
                });
            });
        });

        refresh();
    }

    function boot() {
        Array.prototype.forEach.call(document.querySelectorAll('form[data-csa-bulk]'), init);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
