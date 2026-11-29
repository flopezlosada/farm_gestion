/*
 * csa-photo-picker — selector de fotos con vista previa (opt-in por
 * <input type="file" multiple data-csa-photo-picker>).
 *
 *  · Cada foto elegida se reduce (csa-photo-reduce.js) antes de subirse.
 *  · Las elegidas se ACUMULAN: el móvil devuelve una foto por disparo, y volver
 *    a pulsar no debe borrar las anteriores.
 *  · Cada miniatura tiene una ✕ para quitarla antes de guardar.
 *  · El contenedor de miniaturas es [data-csa-photo-previews] dentro del mismo
 *    formulario.
 *
 * Sin JS el input funciona como un file múltiple normal y sube los originales.
 */
(function () {
    'use strict';

    var MAX_FILES = 10;

    function init(input) {
        var form = input.form;
        var box = form && form.querySelector('[data-csa-photo-previews]');
        if (!box || !window.CsaPhotos || !window.DataTransfer) { return; }

        var files = [];

        function sync() {
            var dt = new DataTransfer();
            files.forEach(function (f) { dt.items.add(f); });
            input.files = dt.files;
        }

        function render() {
            box.textContent = '';
            files.forEach(function (file, i) {
                var item = document.createElement('figure');
                item.className = 'csa-photo-preview';

                var img = document.createElement('img');
                img.alt = '';
                img.src = URL.createObjectURL(file);
                img.onload = function () { URL.revokeObjectURL(img.src); };

                var remove = document.createElement('button');
                remove.type = 'button';
                remove.className = 'csa-photo-preview__remove';
                remove.setAttribute('aria-label', 'Quitar foto');
                remove.textContent = '✕';
                remove.addEventListener('click', function () {
                    files.splice(i, 1);
                    sync();
                    render();
                });

                item.appendChild(img);
                item.appendChild(remove);
                box.appendChild(item);
            });
        }

        input.addEventListener('change', function () {
            var chosen = Array.prototype.slice.call(input.files).slice(0, Math.max(0, MAX_FILES - files.length));
            if (chosen.length === 0) { return; }
            box.setAttribute('aria-busy', 'true');
            Promise.all(chosen.map(window.CsaPhotos.reduce)).then(function (reduced) {
                files = files.concat(reduced);
                sync();
                render();
                box.removeAttribute('aria-busy');
            });
        });
    }

    function boot() {
        Array.prototype.forEach.call(document.querySelectorAll('input[type="file"][data-csa-photo-picker]'), init);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
