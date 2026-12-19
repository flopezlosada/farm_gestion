/*
 * Welcome to your app's main JavaScript file!
 *
 * We recommend including the built version of this JavaScript file
 * (and its CSS file) in your base layout (base.html.twig).
 */

// any CSS you require will output into a single css file (app.css in this case)
require('../css/app.css');
require('../css/csa/index.css');

// Enhancer de <select> nativos → dropdown con estética csa (opt-in por
// [data-csa-dropdowns]). Ver assets/js/csa-dropdown.js.
require('./csa-dropdown.js');

// Buscador para listas largas de casillas (opt-in por [data-csa-check-filter]).
// Sin JS se ven todas, que es el estado correcto. Ver assets/js/csa-check-filter.js.
require('./csa-check-filter.js');

// Pestañas para partir una ficha larga (opt-in por [data-csa-tabs]). Sin JS
// los paneles se ven todos. Ver assets/js/csa-tabs.js.
require('./csa-tabs.js');

// Buscar, filtrar y ordenar una tabla entera ya pintada (opt-in por
// [data-csa-table-filter]). Sin JS se ve la tabla entera. Ver assets/js/csa-table-filter.js.
require('./csa-table-filter.js');
// Menús de acciones con <details> (ficha de área): uno abierto a la vez y
// cierre al pinchar fuera. Ver assets/js/csa-kebab.js.
require('./csa-kebab.js');

// Un formulario POST sólo se envía una vez: un doble clic en «Guardar» creaba
// dos registros. GLOBAL, no opt-in. Ver assets/js/csa-submit-once.js.
require('./csa-submit-once.js');

// Avisos de "falta esto" en castellano y dentro del diseño, en lugar del globo
// del navegador (opt-in por [data-csa-validate]). Ver assets/js/csa-validate.js.
require('./csa-validate.js');

// Campos que sólo se enseñan cuando el valor de otro lo pide (opt-in por
// [data-csa-show-when]). Sin JS se ven todos. Ver assets/js/csa-reveal.js.
require('./csa-reveal.js');

// Pantalla de Configuración: temas, buscador, filas desplegables, −/+ y ejemplos
// (opt-in por [data-cfg-form]). Ver assets/js/csa-settings.js.
require('./csa-settings.js');

// Añadir y quitar filas de una colección de formulario (opt-in por
// [data-csa-collection]). Sin JS se ven las filas que pintó el servidor.
// Ver assets/js/csa-collection.js.
require('./csa-collection.js');

// Suma en vivo de las horas que se van a imputar al cerrar una tarea de
// voluntariado (opt-in por [data-vol-total]). Ver assets/js/vol-close-total.js.
require('./vol-close-total.js');

// Menú de la cuenta en la topbar (opt-in por [data-account-menu]). Sin JS el
// menú abre y cierra igual; esto sólo añade cerrarlo al pulsar fuera.
// Ver assets/js/csa-account-menu.js.
require('./csa-account-menu.js');

// Alta y baja de los avisos push (opt-in por [data-push-toggle]). No pide
// permiso hasta que alguien pulsa: un permiso denegado no se puede volver a
// pedir. Ver assets/js/push.js.
require('./push.js');

// Arrastrar un turno de voluntariado a otro día del calendario (opt-in por
// [data-vcal]). Sin JS los turnos son enlaces y se mueven desde su ficha.
// Ver assets/js/vol-calendar-dnd.js.
require('./vol-calendar-dnd.js');

// El calendario de turnos en modo socix: recuento de lo marcado y panel «Me
// apunto» (opt-in por [data-scal-socix]). Sin JS la casilla y el botón siguen
// funcionando. Ver assets/js/vol-calendar-socix.js.
require('./vol-calendar-socix.js');

// Need jQuery? Install it with "yarn add jquery", then uncomment to require it.
// const $ = require('jquery');

// Reducción de fotos en el navegador antes de subirlas, y el selector con vista
// previa que la usa (opt-in por [data-csa-photo-picker]). Sin JS se suben los
// originales. Ver assets/js/csa-photo-reduce.js y csa-photo-picker.js.
require('./csa-photo-reduce.js');
require('./csa-photo-picker.js');
require('./csa-photo-bulk.js');
