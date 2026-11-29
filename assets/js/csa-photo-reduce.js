/*
 * csa-photo-reduce — reduce una foto en el navegador antes de subirla.
 *
 * Una foto de móvil pesa 4-10 MB; con mala conexión eso es lo que hace
 * inservible el alta de productos. Se dibuja en un canvas a un máximo de
 * MAX_SIDE px por el lado largo y se recodifica a JPEG.
 *
 * Expone window.CsaPhotos.reduce(file) → Promise<File>. Nunca rechaza: si algo
 * falla (formato que el navegador no decodifica, sin canvas) devuelve el
 * original, que el servidor acepta igualmente.
 *
 * Una imagen que ya cabe y pesa poco se deja tal cual: recomprimirla solo la
 * empeora (y un PNG con transparencia perdería el canal alfa).
 */
(function () {
    'use strict';

    var MAX_SIDE = 1600;
    var QUALITY = 0.85;
    /** Por debajo de esto y dentro de MAX_SIDE no se toca. */
    var KEEP_BELOW_BYTES = 600 * 1024;

    function decode(file) {
        if (window.createImageBitmap) {
            return createImageBitmap(file, { imageOrientation: 'from-image' }).catch(function () {
                return createImageBitmap(file);
            });
        }

        return new Promise(function (resolve, reject) {
            var url = URL.createObjectURL(file);
            var img = new Image();
            img.onload = function () { URL.revokeObjectURL(url); resolve(img); };
            img.onerror = function () { URL.revokeObjectURL(url); reject(new Error('decode')); };
            img.src = url;
        });
    }

    function toBlob(canvas) {
        return new Promise(function (resolve) { canvas.toBlob(resolve, 'image/jpeg', QUALITY); });
    }

    function jpegName(name) {
        return name.replace(/\.[^.]*$/, '') + '.jpg';
    }

    function reduce(file) {
        if (!file || !/^image\/(jpeg|png|webp)$/.test(file.type)) {
            return Promise.resolve(file);
        }

        return decode(file).then(function (bitmap) {
            var w = bitmap.width;
            var h = bitmap.height;
            if (Math.max(w, h) <= MAX_SIDE && file.size <= KEEP_BELOW_BYTES) {
                return file;
            }

            var scale = Math.min(1, MAX_SIDE / Math.max(w, h));
            var canvas = document.createElement('canvas');
            canvas.width = Math.round(w * scale);
            canvas.height = Math.round(h * scale);
            var ctx = canvas.getContext('2d');
            // JPEG no tiene transparencia: sin fondo, un PNG con alfa quedaría negro.
            ctx.fillStyle = '#fff';
            ctx.fillRect(0, 0, canvas.width, canvas.height);
            ctx.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
            if (bitmap.close) { bitmap.close(); }

            return toBlob(canvas).then(function (blob) {
                // Si recodificar no ayuda (raro), se queda el original.
                if (!blob || blob.size >= file.size) { return file; }

                return new File([blob], jpegName(file.name), { type: 'image/jpeg', lastModified: Date.now() });
            });
        }).catch(function () { return file; });
    }

    window.CsaPhotos = { reduce: reduce };
})();
