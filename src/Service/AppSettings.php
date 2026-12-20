<?php

namespace App\Service;

use App\Entity\Setting;
use App\Repository\SettingRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Acceso tipado a los ajustes de configuración de la app ({@see Setting}).
 *
 * Aquí viven los catálogos de claves conocidas — {@see self::BOOLEANS} y
 * {@see self::INTEGERS} —: cada ajuste se declara con su etiqueta, su texto de
 * ayuda (lo que ve la administración en la pantalla /gestion/settings) y
 * su default (los enteros, además, con su rango min/max). Leer una clave fuera
 * del catálogo es un bug de programación y revienta en el acto, no devuelve un
 * default silencioso.
 *
 * Los valores se cargan en una sola query y se memoizan por request.
 */
class AppSettings
{
    /**
     * ¿Pueden crearse cuenta lxs socixs que aún no tienen User? Afecta a las
     * dos vías de autoprovisioning: el SSO de Google y el primer acceso del
     * magic-link. Con esto apagado, las cuentas YA creadas siguen entrando, y
     * la administración puede dar acceso individual desde la ficha del socix.
     */
    public const SELF_REGISTRATION = 'access.self_registration';

    /**
     * Interruptor general del correo saliente. Apagado, la app NO entrega NINGÚN
     * email, sea cual sea su toggle individual: lo corta {@see \App\Mailer\KillSwitchMailer}
     * antes de llegar al transporte. Pensado como apagado de emergencia y para
     * probar flujos que envían correo sin que salga nada. Encendido (default),
     * cada email sigue gobernado por su propio ajuste.
     */
    public const EMAIL_ENABLED = 'email.enabled';

    /** Envío del recordatorio de recogida (app:send-pickup-reminders). */
    public const EMAIL_PICKUP_REMINDER = 'email.pickup_reminder';

    /**
     * ¿Se incluyen enlaces de acción (botón "Ver mi calendario") en el
     * recordatorio? Aun encendido, sólo se pintan para socixs que ya pueden
     * entrar a la web ({@see PartnerAccessPolicy::canUseActionLinks()}); apagado,
     * el email es puramente informativo. Pensado para no ofrecer enlaces
     * mientras el acceso de socixs no esté listo en producción.
     */
    public const EMAIL_PICKUP_REMINDER_LINKS = 'email.pickup_reminder_links';

    /**
     * Envío por CORREO de los avisos de voluntariado que piden gente
     * (app:send-volunteer-calls). Independiente del push: el mismo aviso puede
     * salir sólo al móvil, sólo por correo o por los dos, y cada socix elige lo
     * suyo en su pantalla de avisos. Apagado por defecto porque el módulo nació
     * sólo con push y encenderlo empieza a mandar correos a gente que no los
     * esperaba.
     */
    public const EMAIL_VOLUNTEERING = 'email.volunteering';

    /** Envío del resumen de cambios a admin (app:send-admin-delivery-changes-summary). */
    public const EMAIL_ADMIN_DELIVERY_SUMMARY = 'email.admin_delivery_summary';

    /**
     * Destinatario(s) del resumen de cambios a administración: dirección(es) separadas por
     * comas a las que {@see \App\Command\SendAdminDeliveryChangesSummaryCommand} manda el digest.
     * Evita tener que tocar el crontab de cdmon (solo-FTP): el cron corre sin `--to` y el comando
     * cae en este ajuste. Vacío = no se envía. La opción `--to` de la línea de comandos, si se
     * pasa, tiene prioridad sobre este ajuste.
     */
    public const EMAIL_ADMIN_DELIVERY_SUMMARY_TO = 'email.admin_delivery_summary_to';

    /**
     * Aviso a administración cuando el recordatorio de recogida deja a alguien
     * sin avisar. No es un digest ni un informe: sólo sale cuando hay un hueco
     * de verdad, así que un correo suyo significa que hay algo que mirar.
     */
    public const EMAIL_COVERAGE_ALERT = 'email.coverage_alert';

    /**
     * Aviso de lo que está a punto de caducar: convenios de tierra, registros
     * oficiales, pólizas, el mandato de la junta
     * (app:send-obligation-notices). Nace ENCENDIDO: un registro de
     * vencimientos que no avisa es el Dropbox que ya existe.
     */
    public const EMAIL_OBLIGATION_NOTICE = 'email.obligation_notice';

    /** Envío del recordatorio de llegadas/salidas del albergue al equipo (app:send-albergue-arrivals-reminder). */
    public const EMAIL_ALBERGUE_REMINDER = 'email.albergue_reminder';

    /** Aviso a gestión laboral de que hay meses del registro de jornada sin aprobar (app:send-staff-month-close-reminder). */
    public const EMAIL_STAFF_MONTH_CLOSE = 'email.staff_month_close';

    /** Envío a cada trabajador a tiempo parcial del resumen de su mes aprobado (app:send-staff-monthly-summaries). */
    public const EMAIL_STAFF_MONTHLY_SUMMARY = 'email.staff_monthly_summary';

    /** Correo de los avisos del saldo de vacaciones: días arrastrados por caducar (app:send-vacation-carryover-notices). */
    public const EMAIL_VACATION_BALANCE = 'email.vacation_balance';

    /**
     * Correo de la vigilancia de la contabilidad (app:send-accounting-watch), además
     * del móvil y la bandeja. NO va en el `requires` de la tarea: apagado el correo,
     * el móvil y la bandeja tienen que seguir avisando.
     */
    public const EMAIL_ACCOUNTING_WATCH = 'email.accounting_watch';

    /**
     * Correo a quien gestiona el personal cuando un trabajador pide o registra una
     * ausencia, además de la bandeja y el móvil. Se lee al enviar, no en un `requires`:
     * apagado el correo, la bandeja y el móvil tienen que seguir avisando.
     */
    public const EMAIL_STAFF_ABSENCE_REQUESTED = 'email.staff_absence_requested';

    /** Envío del listado de reparto en PDF al cerrarse el plazo de cada nodo (app:send-delivery-sheets). */
    public const EMAIL_DELIVERY_SHEET = 'email.delivery_sheet';

    /** Confirmación a cada socix de su cesta al cerrarse el plazo de su nodo (app:send-delivery-confirmations). */
    public const EMAIL_DELIVERY_CONFIRMATION = 'email.delivery_confirmation';

    /**
     * Red de seguridad para entornos de prueba: si tiene valor, TODOS los emails
     * que envía la app se entregan SOLO a esa(s) dirección(es) — separadas por
     * comas —, sin importar el destinatario original (que sigue visible en la
     * cabecera To). La aplica {@see \App\Mailer\RedirectRecipientsListener}.
     * Vacío (default) = sin redirección, cada email va a su destinatario real:
     * así DEBE quedar en producción. Se edita desde la pantalla de diagnóstico
     * de envíos, no desde el form general de ajustes.
     */
    /**
     * Destinatario(s) del recordatorio del albergue. Su comando exige `--to`, y
     * sin este ajuste sólo se podía indicar en la línea del crontab del hosting
     * — que no vemos ni podemos editar. Por eso esa tarea nunca llegó a correr.
     */
    public const EMAIL_ALBERGUE_REMINDER_TO = 'email.albergue_reminder_to';

    /**
     * Destinatario(s) del listado de reparto que sale al cerrar el plazo de cada
     * nodo. Hoy es quien monta las cestas y abre el punto de recogida — la misma
     * gente que ya lo imprime—, y por eso es una lista de direcciones y no una
     * audiencia calculada: a quién debe llegar el listado es una decisión de la
     * asociación, no del código, y mientras no esté tomada se rellena a mano.
     */
    public const EMAIL_DELIVERY_SHEET_TO = 'email.delivery_sheet_to';

    public const EMAIL_REDIRECT_TO = 'email.redirect_to';

    /**
     * Dirección de Reply-To que se añade a TODOS los emails salientes que no
     * lleven ya uno propio (p.ej. el formulario de contacto pone el del
     * visitante y NO se pisa). El From es un buzón `noreply@`; este ajuste
     * permite que las respuestas de socixs lleguen a una cuenta humana leída
     * durante el rodaje, cuando aún no tienen acceso a la web. La aplica
     * {@see \App\Mailer\ReplyToListener}. Vacío (default) = sin Reply-To. Se
     * edita desde la pantalla de diagnóstico de envíos.
     */
    public const EMAIL_REPLY_TO = 'email.reply_to';

    /**
     * Antelación (en días sobre la fecha del reparto) con la que se envía el
     * recordatorio de recogida. La lee {@see \App\Command\SendPickupReminderCommand}.
     */
    public const PICKUP_REMINDER_DAYS_BEFORE = 'email.pickup_reminder_days_before';

    /**
     * Antelación (en días sobre el cierre de apuntes) del recordatorio del grupo de
     * consumo. La lee {@see \App\Command\SendConsumerGroupClosingRemindersCommand}.
     */
    public const CONSUMER_GROUP_CLOSING_DAYS_BEFORE = 'consumer_group.closing_days_before';

    /**
     * Mes del primer semestre (enero a junio) en que se avisa de pasar la cuota de socix.
     * Sólo avisa: se puede cobrar en otro mes. La lee {@see \App\Service\Accounting\Remittance\MembershipFeeSemester}.
     */
    public const MEMBERSHIP_FEE_FIRST_MONTH = 'membership_fee.first_month';

    /** Lo mismo para el segundo semestre (julio a diciembre). */
    public const MEMBERSHIP_FEE_SECOND_MONTH = 'membership_fee.second_month';

    /**
     * Aforo FÍSICO de referencia del albergue: número de camas disponibles en la
     * casa. NO es el límite que aplica el guard de ocupación —ese es el aforo
     * OPERATIVO por mes ({@see \App\Entity\HostingCapacity})—, sino el valor que
     * se usa como aforo por defecto de un mes que aún no tiene fila configurada.
     * Lo lee {@see \App\Service\Hosting\HostingCapacityResolver}.
     */
    public const HOSTING_PHYSICAL_CAPACITY = 'hosting.physical_capacity';

    /**
     * Antelación (en días sobre la fecha física del reparto) con la que se
     * cierra el plazo del cambio puntual de un socix. La lee {@see \App\Service\Delivery\Rule\DeadlineRule}.
     */
    public const DEADLINE_DAYS_BEFORE = 'delivery.deadline_days_before';

    /**
     * Hora exacta del día de cierre del plazo de cambios, en formato "HH:MM"
     * (24h). La lee {@see \App\Service\Delivery\Rule\DeadlineRule}.
     */
    public const DEADLINE_TIME = 'delivery.deadline_time';

    /**
     * Hora ("HH:MM") a la que salen el listado del reparto y la confirmación a
     * lxs socixs, el día siguiente al cierre del plazo. Va tarde a propósito:
     * administración mete por la mañana los cambios que lxs socixs avisan por
     * otras vías antes del cierre, y lo que sale tiene que llevarlos. Cuando
     * esos cambios los hagan lxs socixs desde su panel, se puede adelantar sin
     * desplegar. La leen vía `hour_setting` del manifiesto el listado, la
     * confirmación y el recordatorio de recogida (éste, para comprobar la
     * cobertura detrás de la confirmación).
     */
    public const DELIVERY_SHEET_SEND_TIME = 'delivery.sheet_send_time';

    /**
     * Umbral de la regla de equilibrio: máxima diferencia de cestas permitida
     * entre dos viernes consecutivos tras aplicar un cambio puntual. La lee
     * {@see \App\Service\Delivery\Rule\BalanceWithinThresholdRule}. Sólo entra
     * en juego cuando lxs socixs piden cambios desde el panel (autoservicio);
     * admin siempre puede forzar el cambio aunque rompa el equilibrio.
     */
    public const BALANCE_THRESHOLD = 'delivery.balance_threshold';

    /**
     * ¿Pueden lxs socixs entrar a la web? Gobierna las tres vías de acceso no-admin
     * (formulario, magic-link y Google) desde un único punto, {@see \App\Security\UserChecker}.
     * Apagado, sólo entra quien tenga un rol de gestión/admin; lxs socixs reciben
     * un aviso de que el acceso aún no está abierto. Pensado para el rodaje en
     * producción: primero se abre el acceso (sólo lectura) y, más tarde, el
     * autoservicio ({@see self::FEATURE_PARTNER_SELFSERVICE}).
     */
    public const FEATURE_PARTNER_LOGIN = 'feature.partner_login';

    /**
     * ¿Pueden lxs socixs hacer cambios desde su panel (saltar cesta, mover,
     * cambiar de viernes o de nodo)? Apagado, el panel y el calendario quedan en
     * solo-lectura y las acciones de escritura responden 403. Lo resuelve
     * {@see \App\Security\FeatureVoter} vía {@see is_granted('FEATURE_PARTNER_SELFSERVICE')}.
     */
    public const FEATURE_PARTNER_SELFSERVICE = 'feature.partner_selfservice';

    /**
     * ¿Está abierto el módulo de encuestas (gestión y respuesta de socixs)?
     * Apagado, se ocultan del menú y sus rutas responden 403. Lo resuelve
     * {@see \App\Security\FeatureVoter} vía {@see is_granted('FEATURE_SURVEYS')}.
     */
    public const FEATURE_SURVEYS = 'feature.surveys';

    /**
     * ¿Está abierto el módulo laboral (registro de jornada y vacaciones de los
     * trabajadores)? Apagado, se oculta del menú y sus rutas (/gestion/staff y
     * /work) responden 403. Lo resuelve {@see \App\Security\FeatureVoter} vía
     * {@see is_granted('FEATURE_LABORAL')}.
     */
    public const FEATURE_LABORAL = 'feature.laboral';

    /**
     * ¿Está abierto el módulo de voluntariado (ofertas de trabajo, inscripción
     * de socixs y el bloque del panel)? Apagado, se oculta del menú, sus rutas
     * responden 403 y no sale ningún aviso. Lo resuelve
     * {@see \App\Security\FeatureVoter} vía {@see is_granted('FEATURE_VOLUNTEERING')}.
     */
    public const FEATURE_VOLUNTEERING = 'feature.volunteering';

    /**
     * Horas que espera el escalado antes de abrir un aviso de voluntariado a
     * más gente ({@see \App\Service\Volunteering\VolunteerCallEscalator}).
     */
    public const VOLUNTEERING_ESCALATION_HOURS = 'volunteering.escalation_hours';

    /**
     * Con cuánta antelación se le recuerda a quien se apuntó que le toca.
     */
    public const VOLUNTEERING_REMINDER_HOURS = 'volunteering.reminder_hours';

    /**
     * ¿Está abierto el módulo del grupo de consumo (productores, rondas de pedido
     * colectivo y apuntes de socixs)? Apagado, se oculta del menú (gestión y panel)
     * y sus rutas responden 403. Lo resuelve {@see \App\Security\FeatureVoter} vía
     * {@see is_granted('FEATURE_GRUPO_CONSUMO')}. Arranca OFF (rodaje).
     */
    public const FEATURE_GRUPO_CONSUMO = 'feature.grupo_consumo';

    /**
     * ¿Se cobran los pedidos del grupo de consumo por recibo de remesa? Apagado, un
     * pedido sin pagar está «pendiente de pago» aunque su socia tenga mandato (paga por
     * transferencia o en metálico y lo marca la comisión) y no se ofrece preparar la
     * remesa del grupo de consumo.
     * Lo resuelve {@see \App\Security\FeatureVoter} vía
     * {@see is_granted('FEATURE_GRUPO_CONSUMO_REMESA')}. Arranca OFF (rodaje).
     */
    public const FEATURE_GRUPO_CONSUMO_REMESA = 'feature.grupo_consumo_remesa';

    /**
     * ¿Está abierto el módulo de contabilidad y presupuestos (libro de caja,
     * partidas, presupuesto anual y su seguimiento)? Apagado, se oculta del menú y
     * sus rutas responden 403. Lo resuelve {@see \App\Security\FeatureVoter} vía
     * {@see is_granted('FEATURE_CONTABILIDAD')}. Arranca OFF (rodaje).
     */
    public const FEATURE_CONTABILIDAD = 'feature.contabilidad';

    /**
     * Cómo se paga un pedido del grupo de consumo: el texto que ve la socia
     * cuando su pedido se confirma (número de cuenta y a nombre de quién).
     *
     * VIVE AQUÍ Y NO EN EL CÓDIGO porque es un dato bancario de la asociación y
     * el repositorio es público. Vacío = no se pinta nada: mejor no decir nada
     * que dar una cuenta equivocada.
     */
    public const CONSUMER_GROUP_PAYMENT_INFO = 'consumer_group.payment_info';

    /**
     * Quién emite las facturas: razón social, CIF y dirección, una cosa por línea,
     * tal como va en la cabecera de cada factura emitida.
     *
     * VIVE AQUÍ Y NO EN EL CÓDIGO por lo mismo que el número de cuenta: son datos
     * de la asociación y el repositorio es público. Vacío = no se puede emitir.
     */
    public const ISSUED_INVOICE_ISSUER = 'issued_invoice.issuer';

    /**
     * Cómo se paga una factura emitida: el texto con el número de cuenta que va
     * en cada factura. Vacío = no se imprime.
     */
    public const ISSUED_INVOICE_PAYMENT = 'issued_invoice.payment';

    /**
     * El texto legal que se propone al hacer una factura con líneas exentas de
     * IVA. Se puede cambiar en cada factura.
     */
    public const ISSUED_INVOICE_EXEMPTION = 'issued_invoice.exemption';

    /**
     * Registro de vencimientos (convenios, registros oficiales, pólizas,
     * cargos). Gatea la sección de gestión y, a través del `requires` de su
     * tarea, también los avisos: con el módulo apagado nadie recibe correos de
     * algo que no puede ni abrir. Se consulta como permiso mediante
     * {@see \App\Security\FeatureVoter} vía {@see is_granted('FEATURE_VENCIMIENTOS')}.
     * Arranca OFF (rodaje).
     */
    public const FEATURE_VENCIMIENTOS = 'feature.vencimientos';

    /**
     * Interruptores de las tareas programadas (crons). Apagado, el comando
     * correspondiente sale sin hacer nada en cuanto arranca: como el hosting es
     * solo-FTP y no podemos tocar el crontab desde la app, el cron sigue
     * disparando pero se auto-inhibe leyendo este flag. Son independientes de los
     * toggles de email: para los dos crons que envían correo, apagar el cron
     * impide incluso calcular destinatarios; apagar solo el email deja correr la
     * tarea pero no entrega nada.
     */
    public const CRON_PICKUP_REMINDER = 'cron.pickup_reminder';
    public const CRON_ADMIN_DELIVERY_SUMMARY = 'cron.admin_delivery_summary';
    public const CRON_PURGE_USAGE_HITS = 'cron.purge_usage_hits';

    /** Tarea que entrega los correos aplazados por el cupo horario del servidor (app:drain-mail-queue). */
    public const CRON_DRAIN_MAIL_QUEUE = 'cron.drain_mail_queue';

    /** Tarea que pone las fichas en pausa o activas según las fechas de sus pausas (app:sync-partner-pauses). */
    public const CRON_SYNC_PARTNER_PAUSES = 'cron.sync_partner_pauses';

    /** Tarea que avisa de convenios, registros y seguros próximos a caducar (app:send-obligation-notices). */
    public const CRON_OBLIGATION_NOTICE = 'cron.obligation_notice';

    /**
     * Aviso semanal de las fichas de socix a las que les faltan datos: a cada
     * socix lo que puede rellenar elle, y a quien coordina socixs cuántas fichas
     * están a medias (app:notify-incomplete-profiles). SÓLO por la bandeja de
     * avisos.
     */
    public const CRON_INCOMPLETE_PROFILES = 'cron.incomplete_profiles';
    public const CRON_GENERATE_WEEKLY_DELIVERY = 'cron.generate_weekly_delivery';
    public const CRON_ALBERGUE_REMINDER = 'cron.albergue_reminder';

    /** Tarea del digest SEMANAL de huecos del registro de jornada (app:send-staff-gaps-digest). */
    public const CRON_STAFF_GAPS_DIGEST = 'cron.staff_gaps_digest';

    /** Tarea del aviso de salida abierta del registro de jornada (app:send-staff-open-shift-alert). */
    public const CRON_STAFF_OPEN_SHIFT_ALERT = 'cron.staff_open_shift_alert';

    /** Tarea del aviso de cierre de mes del registro de jornada (app:send-staff-month-close-reminder). */
    public const CRON_STAFF_MONTH_CLOSE_REMINDER = 'cron.staff_month_close_reminder';

    /** Tarea del envío del resumen mensual a quien trabaja a tiempo parcial (app:send-staff-monthly-summaries). */
    public const CRON_STAFF_MONTHLY_SUMMARY = 'cron.staff_monthly_summary';

    /** Tarea del aviso de días de vacaciones arrastrados que caducan el 31 de marzo (app:send-vacation-carryover-notices). */
    public const CRON_VACATION_CARRYOVER = 'cron.vacation_carryover';

    /**
     * Envío del listado de reparto en cuanto se cierra el plazo de cambios de
     * cada nodo (app:send-delivery-sheets). Cadencia diaria y no semanal porque
     * cada nodo cierra su propio día: Madrid el martes por la noche y la Sierra
     * el jueves, así que un disparo semanal sólo podría servir a uno de los dos.
     */
    public const CRON_DELIVERY_SHEET = 'cron.delivery_sheet';

    /**
     * Confirmación a lxs socixs de su cesta en cuanto cierra el plazo de su nodo
     * (app:send-delivery-confirmations). Comparte disparador con el listado pero
     * es tarea aparte: van a destinatarios distintos, y apagar el listado interno
     * no debe callar el aviso a lxs socixs ni al revés.
     */
    public const CRON_DELIVERY_CONFIRMATION = 'cron.delivery_confirmation';

    /**
     * Aviso a cada familia de que tiene un pedido del grupo de consumo por recoger
     * (app:send-consumer-group-pickup-notices). Aparte del recordatorio de la cesta:
     * ése no llega a quien recoge cada semana ni calla por las mismas razones.
     */
    public const CRON_CONSUMER_GROUP_PICKUP = 'cron.consumer_group_pickup';

    /**
     * Recordatorio previo al cierre de un pedido del grupo de consumo, sólo a las
     * familias que aún no se han apuntado (app:send-consumer-group-closing-reminders).
     */
    public const CRON_CONSUMER_GROUP_CLOSING = 'cron.consumer_group_closing';

    /**
     * Avisos de voluntariado: la tarea que abre por pasos las llamadas pidiendo
     * gente. Es la única de cadencia fina (por intervalo) porque un "falta gente
     * para mañana" no admite esperar al día siguiente.
     */
    public const CRON_VOLUNTEER_CALLS = 'cron.volunteer_calls';

    /**
     * Recordatorio a quien ya se apuntó a una tarea de voluntariado, poco antes
     * de que le toque. Separado del de las llamadas porque son avisos
     * distintos: aquél pide gente, éste recuerda a quien ya dijo que sí, y se
     * puede querer uno sin el otro.
     */
    public const CRON_VOLUNTEER_REMINDERS = 'cron.volunteer_reminders';

    /**
     * Abre los turnos de las tareas de voluntariado que se repiten.
     *
     * Es la única de las tres del módulo que NO manda nada: sólo mantiene el
     * calendario. Y es la que no se puede olvidar, porque los turnos se
     * materializan por tramos —hasta unos meses vista— y sin esta tarea una
     * tarea repetitiva se queda sin turnos a los cuatro meses en silencio.
     */
    public const CRON_VOLUNTEER_SHIFTS = 'cron.volunteer_shifts';

    /**
     * Lee las facturas recibidas que siguen en cola.
     *
     * Casi todas se leen solas en el momento de subirlas; esta tarea recoge las
     * que fallaron porque el servicio de lectura estaba saturado o sin cupo. No
     * manda nada a nadie.
     */
    public const CRON_READ_INVOICES = 'cron.read_invoices';

    /**
     * Recoge las facturas que los proveedores mandan al buzón de facturas y las
     * deja en cola en la bandeja. No manda nada a nadie.
     */
    public const CRON_INVOICE_MAIL = 'cron.invoice_mail';

    /** Pide por el bot de Telegram el arqueo de las cajas sin contar este mes (app:send-cash-count-reminder). */
    public const CRON_CASH_COUNT_REMINDER = 'cron.cash_count_reminder';

    /**
     * Vigila la portada de contabilidad y avisa a quien la lleva: lo urgente al
     * momento y el resto una vez por semana (app:send-accounting-watch).
     */
    public const CRON_ACCOUNTING_WATCH = 'cron.accounting_watch';

    /**
     * Copia de seguridad fuera del hosting: cifrada y bloqueada contra el borrado
     * en Backblaze B2: un volcado de la base y los documentos de var/documentos.
     */
    public const CRON_OFFSITE_BACKUP = 'cron.offsite_backup';

    /**
     * Borra las cachés que el despliegue dejó apartadas al renombrarlas
     * (app:purge-old-cache). La borra PHP y no el despliegue porque PHP es el
     * dueño de esos ficheros y el FTP no puede con ellos.
     */
    public const CRON_PURGE_OLD_CACHE = 'cron.purge_old_cache';

    /**
     * Manda las novedades de la web que administración ha pedido contar.
     *
     * A diferencia del resto, no vigila una fecha ni un estado del dominio:
     * vigila una DECISIÓN humana. Casi siempre no hay nada pedido y sale en
     * verde sin hacer nada; cuando alguien pulsa el botón, el siguiente tick lo
     * manda. Existe porque un envío a ~130 direcciones no cabe en una petición
     * web ({@see \App\Command\AnnounceNewsCommand} lo explica).
     */
    public const CRON_NEWS = 'cron.news';

    /**
     * MANIFIESTO DE TAREAS PROGRAMADAS: la fuente única de verdad sobre qué
     * debería ejecutarse, cuándo, y qué la inhibe. Clave del toggle =>
     * metadatos. Lo lee {@see \App\Service\Cron\CronTaskRegistry}.
     *
     * Antes esta información vivía repartida en tres sitios que no se hablaban:
     * dos `if` copiados dentro de cada comando (el gate), las líneas del crontab
     * de un hosting sin SSH (la cadencia) y el texto de ayuda de la pantalla
     * (las dependencias). El resultado fue que ninguna tarea corrió en
     * producción entre el 20 de julio y el 4 de agosto de 2026 sin que nada
     * avisara. Con el manifiesto, el sistema puede responder qué debería estar
     * pasando y compararlo con lo que pasó ({@see \App\Entity\CronRun}).
     *
     * Campos:
     *
     * - `command`: comando de consola asociado. Es también la lista blanca:
     *   sólo se puede lanzar a mano lo declarado aquí.
     * - `confirm`: ENTREGA ALGO REAL A PERSONAS, así que la UI pide
     *   confirmación. Significaba "envía correo" cuando el correo era el único
     *   canal; desde que hay avisos push la confirmación la pide el efecto, no
     *   el medio. Para saber POR DÓNDE entrega, está `channels`.
     * - `channels`: por qué canales entrega ('email', 'push', 'inbox'). Vacío en
     *   las tareas que no avisan a nadie. Existe porque `confirm` dejó de servir
     *   para distinguirlo: las reglas de los toggles de correo sólo pueden
     *   exigirse a quien manda correo, y un aviso push no tiene interruptor
     *   general de email que declarar ni un correo que reenviar.
     *   `inbox` es la copia en la bandeja de avisos, y se declara aunque no tenga
     *   interruptor ninguno —es el suelo, siempre activa— porque es justo lo que
     *   hay que saber antes de meter algo en `requires`: una tarea que entrega
     *   también por la bandeja NUNCA puede llevar ahí el ajuste de un canal
     *   suelto, o apagar el correo dejaría sin escribir la copia.
     * - `dry`: ofrece botón de previsualización (--dry-run).
     * - `schedule`: CADENCIA, y es la que MANDA. `freq` es
     *   daily|weekly|monthly|interval, con `dow` (1 = lunes) en las semanales,
     *   `dom` en las mensuales y `minutes` en las de intervalo. Ya no es una
     *   declaración a la espera de nada: {@see \App\Service\Cron\CronTick} cruza
     *   esto con el registro de ejecuciones y decide él qué toca. El reloj
     *   externo sólo llama a `/cron/tick` y no sabe qué tareas existen.
     * - `max_delay_hours`: PLAZO MÁXIMO DE RETRASO. Pasado ese tiempo sin
     *   ejecutarse, la tarea se considera caída. Se da margen sobre la cadencia
     *   (un reloj puntual no existe): día y medio para las diarias, ocho días
     *   para las semanales, 33 para las mensuales.
     * - `requires`: ajustes que la habilitan APARTE de su propio interruptor.
     *   Son los toggles de entrega (email): a diferencia del interruptor propio
     *   de la tarea, éstos NO los salta una ejecución manual con --force —
     *   apagar el envío tiene que apagarlo también a mano. Toda tarea que manda
     *   correo declara aquí el interruptor GENERAL ({@see self::EMAIL_ENABLED})
     *   además del suyo, por dos razones: con el general apagado
     *   {@see \App\Mailer\KillSwitchMailer} descarta los mensajes en silencio, y
     *   una tarea que corre entera para no entregar nada (a) se registraría como
     *   "hizo su trabajo" mintiendo en la pantalla y (b) dejaría sus efectos
     *   apuntados en el guardián de idempotencia, de modo que al reencender el
     *   envío esos avisos ya constarían emitidos y no saldrían nunca.
     * - `depends_on`: tareas de las que depende. Sirve para detectar
     *   incoherencias que de otro modo son invisibles: el recordatorio de
     *   recogida sólo lee cestas ya congeladas, así que con el congelado apagado
     *   corre en verde sin avisar a nadie.
     *
     * AÑADIR UNA TAREA AQUÍ BASTA PARA QUE SE EJECUTE. No hay que dar de alta
     * nada en ningún hosting: el reloj —hoy el workflow `cron-tick.yml`— llama
     * cada hora a `/cron/tick` sin decir qué ejecutar, y
     * {@see \App\Service\Cron\CronTick::run()} recorre este manifiesto entero.
     * Y nace ENCENDIDA sin crear ninguna fila, porque {@see self::getBool()} cae
     * al `default` del catálogo cuando el ajuste no está en `setting`.
     *
     * Este comentario decía lo contrario —«sólo las cuatro primeras están en el
     * crontab de producción, las demás se pidieron a cdmon y están sin montar»—
     * y era cierto antes del planificador propio, en junio de 2026. Caducó sin
     * que nadie lo tocara, y de aquí salieron dos notas de despliegue falsas en
     * septiembre: quien añade una tarea lee esto, así que mantenerlo al día no
     * es cosmético.
     *
     * Lo que SÍ puede dejar una tarea sin correr es que el reloj externo deje de
     * llamar al tick. Pasó del 20-jul al 4-ago de 2026 y nadie lo notó en dos
     * semanas; de ahí que el workflow avise ahora por correo y que
     * `/cron/health` responda 503 cuando una tarea encendida pasa de su
     * `max_delay_hours`. El puente mientras tanto es el botón de ejecución
     * manual de `/gestion/settings`, que pasa `--force`.
     */
    public const CRONS = [
        self::CRON_GENERATE_WEEKLY_DELIVERY => [
            'command' => 'app:generate-weekly-delivery',
            'channels' => [],
            'needs_recipient' => false,
            'confirm' => false,
            'dry' => false,
            'schedule' => ['freq' => 'weekly', 'dow' => 1, 'hour' => 6],
            'max_delay_hours' => 192,
            'requires' => [],
            'depends_on' => [],
        ],
        self::CRON_DELIVERY_SHEET => [
            'command' => 'app:send-delivery-sheets',
            'channels' => ['email'],
            // FALSE, y no es un descuido. `needs_recipient` significa "esta tarea
            // va a UNA persona concreta", y entonces {@see \App\Service\Cron\CronRunner}
            // le pasa --to con el correo de quien pulsa "Ejecutar ahora" para no
            // escribir a terceros desde una prueba. Aquí eso hacía daño: --to pisa
            // los destinatarios de cada punto, así que el listado le llegaba a
            // quien pulsó y —lo grave— el apunte de idempotencia quedaba puesto,
            // de modo que el envío de verdad de esa mañana ya no salía a nadie.
            // Esta tarea no tiene un destinatario, tiene los suyos por nodo.
            'needs_recipient' => false,
            'confirm' => true,
            'dry' => true,
            // A diario: cada nodo cierra su plazo la noche anterior a su reparto,
            // así que la tarea mira cada día quién cerró y manda sólo ese listado.
            // Un disparo semanal serviría a un nodo y no al otro. La hora la pone
            // el ajuste `hour_setting`; la de `schedule` es sólo su default.
            'schedule' => ['freq' => 'daily', 'hour' => 12],
            'hour_setting' => self::DELIVERY_SHEET_SEND_TIME,
            'max_delay_hours' => 36,
            // El canal es UNO (correo con el PDF adjunto), así que sus ajustes sí
            // pueden inhibir la tarea entera sin dejar a nadie a medias. En cuanto
            // este listado salga también por otra vía, esto tiene que vaciarse y
            // comprobarse dentro del comando.
            'requires' => [self::EMAIL_ENABLED, self::EMAIL_DELIVERY_SHEET],
            // El listado que se manda tras el cierre tiene que ser el CONGELADO: si
            // la semana no se materializó, el documento se dibujaría al vuelo y
            // podría no coincidir con lo que quien reparte se encuentre el día del
            // reparto.
            'depends_on' => [self::CRON_GENERATE_WEEKLY_DELIVERY],
        ],
        self::CRON_DELIVERY_CONFIRMATION => [
            'command' => 'app:send-delivery-confirmations',
            'channels' => ['email', 'push', 'inbox'],
            // Cada socix recibe la suya: no hay destinatario que configurar.
            'needs_recipient' => false,
            'confirm' => true,
            'dry' => true,
            // A la misma hora que el listado y por lo mismo: cada nodo cierra su
            // propio día, y la socix tiene que recibir lo mismo que lleva el
            // listado, cambios de administración incluidos. Va después en el
            // manifiesto para que el listado interno salga primero si ambos
            // corren en la misma pasada.
            'schedule' => ['freq' => 'daily', 'hour' => 12],
            'hour_setting' => self::DELIVERY_SHEET_SEND_TIME,
            'max_delay_hours' => 36,
            // SIN `requires` DE EMAIL: avisa también al móvil y en la bandeja, y
            // `requires` inhibe la tarea entera —ni --force lo salta—, así que
            // apagar el correo dejaría sin aviso a quien lo tiene en el móvil. Los
            // dos toggles del correo los comprueba el comando antes del mailer.
            'requires' => [],
            // Confirma lo que hay en el listado congelado; sin congelar, confirmaría
            // un dibujo que todavía puede moverse.
            'depends_on' => [self::CRON_GENERATE_WEEKLY_DELIVERY],
        ],
        self::CRON_PICKUP_REMINDER => [
            'command' => 'app:send-pickup-reminders',
            'channels' => ['email', 'push', 'inbox'],
            'needs_recipient' => false,
            'confirm' => true,
            'dry' => true,
            // A la hora del listado y DETRÁS de la confirmación en el manifiesto,
            // que es el orden en que corren en una misma pasada. Con el plazo
            // cerrado el recordatorio no manda nada (lo dice la confirmación),
            // pero sigue comprobando que nadie se quedó sin aviso, y eso sólo
            // tiene sentido cuando la confirmación ya ha salido.
            'schedule' => ['freq' => 'daily', 'hour' => 12],
            'hour_setting' => self::DELIVERY_SHEET_SEND_TIME,
            'max_delay_hours' => 36,
            // SIN `requires` DE EMAIL, y no es un olvido. Esta tarea avisa por
            // DOS canales (correo y push), y `requires` inhibe la tarea entera
            // —ni siquiera --force lo salta—, así que apagar el correo del
            // recordatorio dejaría también sin aviso a quien lo tiene activado
            // en el móvil, que no ha pedido nada de eso.
            //
            // Lo que cada canal entrega se decide DENTRO, en su canal:
            //   - el interruptor general (email.enabled) lo corta el
            //     {@see \App\Mailer\KillSwitchMailer}, a nivel de transporte, así
            //     que ningún correo sale aunque la tarea se ejecute;
            //   - el ajuste propio del recordatorio lo comprueba el comando
            //     antes de llamar al mailer.
            // El contrato "apagado el envío, no se entrega" se mantiene entero;
            // lo que deja de arrastrar es el otro canal.
            'requires' => [],
            // Sin congelado no hay destinatarios: el recordatorio lee sólo
            // cestas ya materializadas (WeeklyBasketRepository::findPickedByDeliveryDateAndShares).
            'depends_on' => [self::CRON_GENERATE_WEEKLY_DELIVERY],
        ],
        self::CRON_CONSUMER_GROUP_PICKUP => [
            'command' => 'app:send-consumer-group-pickup-notices',
            'channels' => ['email', 'push', 'inbox'],
            'needs_recipient' => false,
            'confirm' => true,
            'dry' => true,
            // A la hora del listado, como el recordatorio de la cesta: la socia
            // recibe los dos avisos a la vez y con la misma antelación.
            'schedule' => ['freq' => 'daily', 'hour' => 12],
            'hour_setting' => self::DELIVERY_SHEET_SEND_TIME,
            'max_delay_hours' => 36,
            // Con el módulo apagado no hay pedidos que avisar. El correo NO va aquí,
            // por lo mismo que en el recordatorio: `requires` inhibe la tarea entera
            // y dejaría sin la bandeja y el móvil. El correo lo mira el servicio.
            'requires' => [self::FEATURE_GRUPO_CONSUMO],
            // Los pedidos no dependen del congelado: la fecha la pone la ronda.
            'depends_on' => [],
        ],
        self::CRON_CONSUMER_GROUP_CLOSING => [
            'command' => 'app:send-consumer-group-closing-reminders',
            'channels' => ['email', 'push', 'inbox'],
            'needs_recipient' => false,
            'confirm' => true,
            'dry' => true,
            'schedule' => ['freq' => 'daily', 'hour' => 12],
            'hour_setting' => self::DELIVERY_SHEET_SEND_TIME,
            'max_delay_hours' => 36,
            // Como el aviso de recogida: el correo NO va en `requires`, que
            // inhibiría también la bandeja y el móvil. Lo mira el servicio.
            'requires' => [self::FEATURE_GRUPO_CONSUMO],
            'depends_on' => [],
        ],
        self::CRON_ADMIN_DELIVERY_SUMMARY => [
            'command' => 'app:send-admin-delivery-changes-summary',
            'channels' => ['email'],
            'needs_recipient' => true,
            'confirm' => true,
            'dry' => true,
            'schedule' => ['freq' => 'daily', 'hour' => 20],
            'max_delay_hours' => 36,
            'requires' => [self::EMAIL_ENABLED, self::EMAIL_ADMIN_DELIVERY_SUMMARY],
            'depends_on' => [],
        ],
        // Temprano y a diario. A diario aunque los vencimientos se muevan en
        // meses: los escalones se cruzan un día concreto, y con una cadencia
        // semanal un aviso puede llegar seis días tarde — que en el de 7 días
        // significa llegar cuando ya no da tiempo a nada.
        self::CRON_OBLIGATION_NOTICE => [
            'command' => 'app:send-obligation-notices',
            'channels' => ['email'],
            'needs_recipient' => false,
            'confirm' => true,
            'dry' => true,
            'schedule' => ['freq' => 'daily', 'hour' => 7],
            'max_delay_hours' => 36,
            // El flag del módulo va aquí dentro: con la sección apagada, un
            // correo avisando de algo que no se puede ni abrir no es un aviso,
            // es un susto. Cabe en `requires` —que inhibe la tarea entera—
            // porque el único canal es el correo.
            'requires' => [self::FEATURE_VENCIMIENTOS, self::EMAIL_ENABLED, self::EMAIL_OBLIGATION_NOTICE],
            'depends_on' => [],
        ],
        // De madrugada, antes de que nadie mire las fichas. Sin canales: no avisa a
        // nadie, sólo cambia el estado. El reparto y las cuotas no la esperan (leen
        // las pausas directamente), así que no es dependencia de ninguna otra.
        self::CRON_SYNC_PARTNER_PAUSES => [
            'command' => 'app:sync-partner-pauses',
            'channels' => [],
            'needs_recipient' => false,
            'confirm' => false,
            'dry' => true,
            'schedule' => ['freq' => 'daily', 'hour' => 1],
            'max_delay_hours' => 36,
            'requires' => [],
            'depends_on' => [],
        ],
        // Por intervalo, justo por debajo de la hora: el tick llega cada 60
        // minutos y un intervalo exacto de 60 saltaría una pasada entera
        // cuando una llegara unos segundos antes de tiempo. `channels` vacío
        // y sin `requires`: reparte lo que otras tareas ya decidieron enviar, y
        // si el correo está apagado el interruptor general lo descarta.
        self::CRON_DRAIN_MAIL_QUEUE => [
            'command' => 'app:drain-mail-queue',
            'channels' => [],
            'needs_recipient' => false,
            'confirm' => false,
            'dry' => true,
            'schedule' => ['freq' => 'interval', 'minutes' => 50],
            'max_delay_hours' => 6,
            'requires' => [],
            'depends_on' => [],
        ],
        self::CRON_PURGE_USAGE_HITS => [
            'command' => 'app:purge-usage-hits',
            'channels' => [],
            'needs_recipient' => false,
            'confirm' => false,
            'dry' => false,
            'schedule' => ['freq' => 'monthly', 'dom' => 1, 'hour' => 4],
            'max_delay_hours' => 792,
            'requires' => [],
            'depends_on' => [],
        ],
        // Los lunes temprano y sólo a la bandeja. `confirm` en false aunque
        // entregue algo a personas: la confirmación de la pantalla existe para lo
        // que SALE de la asociación —un correo no se puede des-enviar, un push
        // tampoco—, y una fila en una bandeja se borra. Y `channels` sólo 'inbox':
        // es lo que impide que alguien meta aquí un `requires` de correo, que
        // inhibiría la tarea entera sin que --force lo salte.
        self::CRON_INCOMPLETE_PROFILES => [
            'command' => 'app:notify-incomplete-profiles',
            'channels' => ['inbox'],
            'needs_recipient' => false,
            'confirm' => false,
            'dry' => true,
            'schedule' => ['freq' => 'weekly', 'dow' => 1, 'hour' => 7],
            'max_delay_hours' => 192,
            // Sin `requires`: no depende de ningún canal apagable. La bandeja es
            // el suelo y no tiene interruptor.
            'requires' => [],
            'depends_on' => [],
        ],
        self::CRON_ALBERGUE_REMINDER => [
            'command' => 'app:send-albergue-arrivals-reminder',
            'channels' => ['email'],
            'needs_recipient' => true,
            'confirm' => true,
            'dry' => true,
            'schedule' => ['freq' => 'daily', 'hour' => 7],
            'max_delay_hours' => 36,
            'requires' => [self::EMAIL_ENABLED, self::EMAIL_ALBERGUE_REMINDER],
            'depends_on' => [],
        ],
        self::CRON_STAFF_GAPS_DIGEST => [
            'command' => 'app:send-staff-gaps-digest',
            'channels' => ['push', 'inbox'],
            'needs_recipient' => false,
            'confirm' => true,
            'dry' => true,
            'schedule' => ['freq' => 'weekly', 'dow' => 1, 'hour' => 8],
            'max_delay_hours' => 192,
            // Va a la bandeja y al móvil de cada trabajador: no depende del correo,
            // sólo de que el módulo laboral esté encendido.
            'requires' => [self::FEATURE_LABORAL],
            'depends_on' => [],
        ],
        self::CRON_STAFF_OPEN_SHIFT_ALERT => [
            'command' => 'app:send-staff-open-shift-alert',
            'channels' => ['push', 'inbox'],
            'needs_recipient' => false,
            'confirm' => true,
            'dry' => true,
            'schedule' => ['freq' => 'daily', 'hour' => 10],
            'max_delay_hours' => 36,
            // Va a la bandeja y al móvil de cada trabajador: no depende del correo,
            // sólo de que el módulo laboral esté encendido.
            'requires' => [self::FEATURE_LABORAL],
            'depends_on' => [],
        ],
        // A diario aunque el aviso sea de principio de mes: la tarea decide sola
        // qué día toca (el 1, el 5 y el 10 mientras quede algo sin aprobar), y
        // con una cadencia más larga un reloj caído se comería el aviso entero.
        // El flag del módulo va en `requires` igual que en vencimientos: avisar de
        // una pantalla que no se puede abrir es un susto, no un aviso.
        self::CRON_STAFF_MONTH_CLOSE_REMINDER => [
            'command' => 'app:send-staff-month-close-reminder',
            'channels' => ['email'],
            // Va a quien tenga permiso de escritura de personal, no a una persona.
            'needs_recipient' => false,
            'confirm' => true,
            'dry' => true,
            'schedule' => ['freq' => 'daily', 'hour' => 9],
            'max_delay_hours' => 36,
            'requires' => [self::FEATURE_LABORAL, self::EMAIL_ENABLED, self::EMAIL_STAFF_MONTH_CLOSE],
            'depends_on' => [],
        ],
        // A diario: la tarea decide sola qué escalón toca (2 de enero, 15 de
        // febrero y 15 de marzo) y manda el más alto alcanzado si aún no salió,
        // así un reloj caído no se come el aviso. Va a la bandeja, al móvil y al
        // correo: el correo tiene su interruptor y, apagado, no la detiene.
        self::CRON_VACATION_CARRYOVER => [
            'command' => 'app:send-vacation-carryover-notices',
            'channels' => ['push', 'inbox', 'email'],
            'needs_recipient' => false,
            'confirm' => true,
            'dry' => true,
            'schedule' => ['freq' => 'daily', 'hour' => 9],
            'max_delay_hours' => 36,
            'requires' => [self::FEATURE_LABORAL],
            'depends_on' => [],
        ],
        // A diario: manda el resumen de cada mes aprobado una sola vez, y que lo
        // pille la pasada siguiente a la aprobación. Sale a los trabajadores, no
        // al equipo: por eso `confirm`, y sin `needs_recipient` (cada uno tiene
        // el suyo; un --to lo desviaría todo a quien pulsa).
        self::CRON_STAFF_MONTHLY_SUMMARY => [
            'command' => 'app:send-staff-monthly-summaries',
            'channels' => ['email'],
            'needs_recipient' => false,
            'confirm' => true,
            'dry' => true,
            'schedule' => ['freq' => 'daily', 'hour' => 9],
            'max_delay_hours' => 36,
            'requires' => [self::FEATURE_LABORAL, self::EMAIL_ENABLED, self::EMAIL_STAFF_MONTHLY_SUMMARY],
            'depends_on' => [],
        ],
        // La única por intervalo. Las demás tienen su hora del día porque
        // mandan correo y da igual media hora arriba o abajo; ésta abre avisos
        // push por pasos, y con cadencia diaria el segundo paso de una tarea que
        // es pasado mañana llegaría cuando ya no sirve de nada.
        //
        // OJO AL DESPLIEGUE: el intervalo sólo vale si el reloj externo dispara
        // /cron/tick con esa frecuencia. Con el cron del hosting a diario, esto
        // corre una vez al día por mucho que aquí ponga 60 minutos.
        // Antes que los avisos en el manifiesto porque va antes en el tiempo: sin
        // turnos abiertos no hay nada de lo que avisar. La dependencia está
        // declarada en las otras dos (`depends_on`), no aquí.
        self::CRON_VOLUNTEER_SHIFTS => [
            'command' => 'app:sync-volunteer-shifts',
            // NINGÚN CANAL: esta tarea no entrega nada a nadie, sólo mantiene el
            // calendario al día. Por eso tampoco pide confirmación.
            'channels' => [],
            'needs_recipient' => false,
            'confirm' => false,
            'dry' => true,
            // De madrugada y a diario. El horizonte es de meses, así que la
            // cadencia exacta da igual; lo que no da igual es que corra todos los
            // días, porque el día que deje de correr nadie se entera hasta que
            // una tarea se queda muda.
            'schedule' => ['freq' => 'daily', 'hour' => 5],
            'max_delay_hours' => 48,
            'requires' => [self::FEATURE_VOLUNTEERING],
            'depends_on' => [],
        ],
        // Por intervalo: es el reintento de las facturas que no se pudieron leer al
        // subirlas, y una factura que espera un día entero a ser leída es la que
        // acaba tecleándose a mano.
        self::CRON_READ_INVOICES => [
            'command' => 'app:read-received-invoices',
            // Ningún canal: no entrega nada a nadie, deja las facturas leídas en la
            // bandeja de contabilidad.
            'channels' => [],
            'needs_recipient' => false,
            'confirm' => false,
            'dry' => true,
            'schedule' => ['freq' => 'interval', 'minutes' => 60],
            'max_delay_hours' => 6,
            'requires' => [self::FEATURE_CONTABILIDAD],
            'depends_on' => [],
        ],
        // A diario: la tarea decide sola si toca (cajas sin contar este mes) y pide una
        // vez al mes a cada persona. Diario para que un reloj caído el día 1 no se coma
        // el mes entero.
        self::CRON_CASH_COUNT_REMINDER => [
            'command' => 'app:send-cash-count-reminder',
            'channels' => ['telegram'],
            'needs_recipient' => false,
            'confirm' => true,
            'dry' => true,
            'schedule' => ['freq' => 'daily', 'hour' => 9],
            'max_delay_hours' => 36,
            'requires' => [self::FEATURE_CONTABILIDAD],
            'depends_on' => [],
        ],
        // A diario, después de recoger el buzón (a las 6) para que una notificación
        // oficial recién llegada ya esté en la lista. `confirm` porque lo que sale
        // va al móvil y no se puede des-enviar.
        self::CRON_ACCOUNTING_WATCH => [
            'command' => 'app:send-accounting-watch',
            // El correo es un canal más, con su interruptor propio
            // (EMAIL_ACCOUNTING_WATCH) leído dentro de la tarea y no en `requires`:
            // si se apagara la tarea con el correo, se irían también el móvil y la
            // bandeja.
            'channels' => ['push', 'inbox', 'email'],
            'needs_recipient' => false,
            'confirm' => true,
            'dry' => true,
            'schedule' => ['freq' => 'daily', 'hour' => 8],
            'max_delay_hours' => 36,
            'requires' => [self::FEATURE_CONTABILIDAD],
            'depends_on' => [],
        ],
        // Una vez al día basta: una factura no corre prisa por horas. A las 6, para
        // que la lectura horaria las tenga leídas cuando alguien abra la bandeja.
        self::CRON_INVOICE_MAIL => [
            'command' => 'app:fetch-invoice-mail',
            // Las facturas no avisan a nadie (se quedan en la bandeja de
            // contabilidad), pero el aviso de una notificación oficial va al móvil
            // de quien lleva la contabilidad y a su bandeja de avisos. Sin
            // `confirm`: volver a pasarla no repite ningún aviso.
            'channels' => ['push', 'inbox'],
            'needs_recipient' => false,
            'confirm' => false,
            'dry' => true,
            'schedule' => ['freq' => 'daily', 'hour' => 6],
            'max_delay_hours' => 36,
            'requires' => [self::FEATURE_CONTABILIDAD],
            'depends_on' => [],
        ],
        // De madrugada, cuando nadie toca las facturas ni el libro. NACE APAGADA:
        // sin las claves en el .env.local no hace nada, y se enciende cuando la
        // primera copia esté subida a mano con el botón (la ejecución manual
        // salta el interruptor propio).
        self::CRON_OFFSITE_BACKUP => [
            'command' => 'app:offsite-backup',
            // Ningún canal: no entrega nada a nadie.
            'channels' => [],
            'needs_recipient' => false,
            'confirm' => false,
            'dry' => true,
            'schedule' => ['freq' => 'daily', 'hour' => 3],
            'max_delay_hours' => 36,
            'requires' => [],
            'depends_on' => [],
        ],
        // De madrugada para no competir con nadie. Diaria aunque se despliega
        // pocas veces: casi siempre sale en verde sin hacer nada.
        self::CRON_PURGE_OLD_CACHE => [
            'command' => 'app:purge-old-cache',
            // Ningún canal: no entrega nada a nadie.
            'channels' => [],
            'needs_recipient' => false,
            'confirm' => false,
            'dry' => true,
            'schedule' => ['freq' => 'daily', 'hour' => 4],
            'max_delay_hours' => 48,
            'requires' => [],
            'depends_on' => [],
        ],
        self::CRON_VOLUNTEER_CALLS => [
            'command' => 'app:send-volunteer-calls',
            // Multicanal desde que el aviso también sale por correo. Por eso NO
            // lleva el interruptor de email en `requires`: allí inhibiría la
            // tarea entera y dejaría sin aviso a quien lo quiere en el móvil.
            // `inbox` es la copia de la bandeja, que sale siempre y sin toggle.
            'channels' => ['email', 'push', 'inbox'],
            'needs_recipient' => false,
            'confirm' => true,
            'dry' => true,
            'schedule' => ['freq' => 'interval', 'minutes' => 60],
            'max_delay_hours' => 6,
            'requires' => [self::FEATURE_VOLUNTEERING],
            'depends_on' => [],
        ],
        self::CRON_NEWS => [
            'command' => 'app:announce-news',
            // Las tres vías. NO lleva el interruptor del correo en `requires`:
            // allí inhibiría la tarea entera y dejaría sin novedades a quien las
            // quiere en el móvil o las lee en la bandeja. El corte del correo se
            // comprueba dentro, donde sólo afecta al correo.
            'channels' => ['email', 'push', 'inbox'],
            // Cada socix recibe la suya: no hay destinatario que configurar.
            'needs_recipient' => false,
            'confirm' => true,
            'dry' => true,
            // Por intervalo y no a una hora fija: lo que dispara esto es que
            // alguien pulse un botón, y esperar al día siguiente convertiría
            // "contarlo" en algo que no se sabe cuándo pasa.
            'schedule' => ['freq' => 'interval', 'minutes' => 60],
            'max_delay_hours' => 6,
            'requires' => [],
            'depends_on' => [],
        ],
        // También por intervalo: un recordatorio que llega tarde es peor que no
        // mandarlo, porque gasta el canal sin traer a nadie.
        self::CRON_VOLUNTEER_REMINDERS => [
            'command' => 'app:send-volunteer-reminders',
            // El push respeta la preferencia del socix; la copia de la bandeja
            // sale siempre, que es lo que hace que apagar el móvil no signifique
            // no enterarse de una tarea a la que uno mismo se apuntó.
            'channels' => ['push', 'inbox'],
            'needs_recipient' => false,
            'confirm' => true,
            'dry' => true,
            'schedule' => ['freq' => 'interval', 'minutes' => 60],
            'max_delay_hours' => 6,
            'requires' => [self::FEATURE_VOLUNTEERING],
            'depends_on' => [],
        ],
    ];

    /**
     * Catálogo de ajustes booleanos: clave => [grupo, etiqueta, ayuda, default].
     * La pantalla de configuración se construye desde aquí; añadir un ajuste
     * nuevo es añadir una entrada (y leerla donde toque).
     *
     * Estas claves valen también para INTEGERS, TIMES y STRINGS:
     * - `group`: el {@see SettingsTopic} en cuya tarjeta sale el ajuste.
     * - `task` (opcional): la tarea de {@see self::CRONS} que el ajuste gobierna
     *   o parametriza. Se pinta DENTRO de la fila de esa tarea, y no suelto,
     *   porque un interruptor de email y el de su tarea separados en dos
     *   secciones se leen como dos cosas sin relación. Debe compartir `group`
     *   con su tarea; lo vigila SettingsCatalogTest.
     */
    public const BOOLEANS = [
        self::EMAIL_ENABLED => [
            'group' => SettingsTopic::General,
            'label' => 'Enviar emails',
            'help' => 'Interruptor general. Apagado, la app no envía NINGÚN email (recordatorios, enlaces de acceso, resúmenes…), pase lo que pase con los interruptores de email de cada tema. Úsalo como apagado de emergencia o para probar sin que salga nada. En funcionamiento normal, déjalo encendido.',
            'default' => true,
        ],
        self::SELF_REGISTRATION => [
            'group' => SettingsTopic::Partners,
            'label' => 'Alta abierta de usuarixs nuevxs',
            'help' => 'Si está apagado, quien no tenga cuenta no puede creársela (ni con Google ni con el primer acceso por email). Las cuentas ya creadas siguen entrando, y se puede dar acceso a alguien concreto desde su ficha.',
            'default' => false,
        ],
        self::EMAIL_PICKUP_REMINDER => [
            'group' => SettingsTopic::Delivery,
            'task' => self::CRON_PICKUP_REMINDER,
            'label' => 'Recordatorio de recogida',
            'help' => 'Email a quincenales y mensuales unos días antes de su reparto, con la fecha y el punto de recogida de cada quien (Madrid el miércoles en Cascorro/Midori, la Sierra el viernes en Torremocha). Sólo sale mientras el plazo de cambios sigue abierto: después, el aviso es la confirmación de la cesta.',
            'default' => false,
        ],
        self::EMAIL_PICKUP_REMINDER_LINKS => [
            'group' => SettingsTopic::Delivery,
            'task' => self::CRON_PICKUP_REMINDER,
            'label' => 'Incluir enlaces de acción en el recordatorio',
            'help' => 'Añade el botón “Ver mi calendario” al email, sólo para socixs que ya pueden entrar a la web. Mantenlo apagado mientras el acceso de socixs no esté abierto.',
            'default' => false,
        ],
        self::EMAIL_ADMIN_DELIVERY_SUMMARY => [
            'group' => SettingsTopic::Delivery,
            'task' => self::CRON_ADMIN_DELIVERY_SUMMARY,
            'label' => 'Resumen de cambios a administración',
            'help' => 'Digest periódico con los cambios autoservicio de lxs socixs (saltar cesta, mover, cambiar de nodo, huevos…). Configura la dirección de destino en el campo "Destinatario(s)" de abajo; si lo dejas vacío, no se envía.',
            'default' => true,
        ],
        self::EMAIL_COVERAGE_ALERT => [
            'group' => SettingsTopic::Delivery,
            'task' => self::CRON_PICKUP_REMINDER,
            'label' => 'Avisar si alguien se queda sin su recordatorio',
            'help' => 'Cuando el recordatorio de recogida termina y detecta que alguien que recogía, y que podía recibir el aviso, se ha quedado sin él, avisa por correo. Va a las cuentas que administran la web (las que pueden arreglarlo), no a un buzón configurado: así no depende de que nadie rellene un campo. Sólo escribe cuando hay un hueco: si no llega nada, es que no lo hay.',
            'default' => true,
        ],
        self::EMAIL_OBLIGATION_NOTICE => [
            'group' => SettingsTopic::Obligations,
            'task' => self::CRON_OBLIGATION_NOTICE,
            'label' => 'Avisar de lo que caduca',
            'help' => 'Escribe cuando un convenio, un registro, una póliza o el mandato de la junta se acerca a su fecha: 90, 60, 30 y 7 días antes, y el día que vence. Va a quien tenga permiso de Vencimientos y a la persona responsable de cada uno, si está puesta. Apagado, los vencimientos siguen viéndose en su pantalla pero nadie recibe nada.',
            'default' => true,
        ],
        self::EMAIL_VOLUNTEERING => [
            'group' => SettingsTopic::Volunteering,
            'task' => self::CRON_VOLUNTEER_CALLS,
            'label' => 'Avisos de voluntariado por email',
            'help' => 'Manda también por correo los avisos que piden gente para una tarea (además del aviso al móvil). Quien no tenga cuenta de acceso sólo puede enterarse por aquí. Cada socix decide en su panel si lo quiere por correo, por móvil o por los dos; esto es el interruptor general.',
            'default' => false,
        ],
        self::EMAIL_ALBERGUE_REMINDER => [
            'group' => SettingsTopic::Hostel,
            'task' => self::CRON_ALBERGUE_REMINDER,
            'label' => 'Recordatorio de llegadas/salidas del albergue',
            'help' => 'Aviso al equipo con las llegadas y salidas confirmadas de los próximos días en el albergue (preparar camas, etc.). Se envía a la dirección configurada en el cron.',
            'default' => false,
        ],
        self::EMAIL_STAFF_MONTH_CLOSE => [
            'group' => SettingsTopic::Staff,
            'task' => self::CRON_STAFF_MONTH_CLOSE_REMINDER,
            'label' => 'Avisar de que hay que aprobar el registro de jornada',
            'help' => 'A principio de mes avisa a quien tenga permiso de escritura de personal de que hay trabajadores con el mes anterior sin aprobar: el día 1, y otra vez el 5 y el 10 si sigue pendiente. Apagado, la pantalla de cierre sigue funcionando pero nadie recibe el recordatorio.',
            'default' => true,
        ],
        self::EMAIL_VACATION_BALANCE => [
            'group' => SettingsTopic::Staff,
            'task' => self::CRON_VACATION_CARRYOVER,
            'label' => 'Avisar por correo de los días de vacaciones por caducar',
            'help' => 'Los días de vacaciones que sobran de un año pasan al siguiente y caducan el 31 de marzo. Este correo avisa de ello a cada trabajador con días por gastar y, en un resumen, a quien tenga permiso de escritura de personal. Apagado, los avisos siguen llegando a la bandeja y al móvil.',
            'default' => true,
        ],
        self::EMAIL_STAFF_MONTHLY_SUMMARY => [
            'group' => SettingsTopic::Staff,
            'task' => self::CRON_STAFF_MONTHLY_SUMMARY,
            'label' => 'Mandar el resumen del mes a quien trabaja a tiempo parcial',
            'help' => 'Cuando se aprueba el mes de un trabajador a tiempo parcial, le manda por correo el PDF con el resumen de sus horas. La ley obliga a entregárselo cada mes (art. 12.4.c del Estatuto); si no se hace, se presume que el contrato es a jornada completa. Apagado, habría que entregárselo a mano.',
            'default' => true,
        ],
        self::EMAIL_ACCOUNTING_WATCH => [
            'group' => SettingsTopic::Accounting,
            'task' => self::CRON_ACCOUNTING_WATCH,
            'label' => 'Avisos de la contabilidad por correo',
            'help' => 'La vigilancia de la contabilidad manda también por correo lo que avisa al móvil: lo urgente (notificación oficial, plazo de la gestoría, remesa que no ha entrado) y el resumen semanal. Va a quien tenga el permiso de escribir en contabilidad. Apagado, los avisos siguen llegando al móvil y a la bandeja.',
            'default' => true,
        ],
        self::EMAIL_STAFF_ABSENCE_REQUESTED => [
            'group' => SettingsTopic::Staff,
            'label' => 'Avisar por correo de las ausencias que pide el personal',
            'help' => 'Cuando un trabajador pide vacaciones, o registra un permiso o una baja, escribe a todas las cuentas con permiso de escritura de personal (administración incluida), menos al propio trabajador. Apagado, el aviso sigue llegando a la bandeja y, a quien lleva el personal, al móvil.',
            'default' => true,
        ],
        self::EMAIL_DELIVERY_SHEET => [
            'group' => SettingsTopic::Delivery,
            'task' => self::CRON_DELIVERY_SHEET,
            'label' => 'Listado de reparto al cerrarse el plazo',
            'help' => 'Manda el listado del reparto en PDF en cuanto se cierra el plazo de cambios de cada nodo, a la dirección configurada más abajo. Es el mismo documento que se descarga desde Reparto, generado solo. Apagado, hay que seguir generándolo a mano.',
            'default' => false,
        ],
        self::EMAIL_DELIVERY_CONFIRMATION => [
            'group' => SettingsTopic::Delivery,
            'task' => self::CRON_DELIVERY_CONFIRMATION,
            'label' => 'Confirmación de la cesta al cerrarse el plazo',
            'help' => 'Cuando cierra el plazo de cambios de cada nodo, escribe a cada socix diciéndole si esta semana recoge y qué día, o si no recoge porque pidió un cambio. Sirve para que quien creyó haber cambiado algo se entere a tiempo. Apagarlo calla sólo el correo: el aviso al móvil y la bandeja siguen.',
            'default' => false,
        ],
        self::FEATURE_PARTNER_LOGIN => [
            'group' => SettingsTopic::Partners,
            'label' => 'Acceso de socixs a la web',
            'help' => 'Permite que lxs socixs entren (formulario, enlace por email o Google). Apagado, sólo entra el equipo de gestión. Enciéndelo cuando quieras que empiecen a entrar a consultar sus datos.',
            'default' => false,
        ],
        self::FEATURE_PARTNER_SELFSERVICE => [
            'group' => SettingsTopic::Partners,
            'label' => 'Autoservicio de socixs',
            'help' => 'Permite que lxs socixs hagan cambios desde su panel (saltar cesta, mover, cambiar de viernes o de nodo). Apagado, su panel queda en solo-lectura. Requiere tener abierto el acceso de socixs.',
            'default' => false,
        ],
        self::FEATURE_SURVEYS => [
            'group' => SettingsTopic::Partners,
            'label' => 'Encuestas',
            'help' => 'Abre el módulo de encuestas, tanto la gestión interna como la respuesta de lxs socixs. Apagado, se oculta del menú y no es accesible.',
            'default' => false,
        ],
        self::FEATURE_LABORAL => [
            'group' => SettingsTopic::Staff,
            'label' => 'Control horario y vacaciones',
            'help' => 'Abre el módulo laboral: el fichaje de los trabajadores, su calendario y vacaciones, y la gestión del personal (incluidos festivos). Apagado, se oculta del menú y no es accesible.',
            'default' => false,
        ],
        self::FEATURE_GRUPO_CONSUMO => [
            'group' => SettingsTopic::ConsumerGroup,
            'label' => 'Grupo de consumo',
            'help' => 'Abre el módulo del grupo de consumo: productores, rondas de pedido colectivo y los apuntes de lxs socixs. Apagado, se oculta del menú (gestión y panel) y no es accesible.',
            'default' => false,
        ],
        self::FEATURE_GRUPO_CONSUMO_REMESA => [
            'group' => SettingsTopic::ConsumerGroup,
            'label' => 'Grupo de consumo: cobro por remesa',
            'help' => 'Cobra los pedidos del grupo de consumo con un recibo en la remesa mensual. Apagado, se pagan por transferencia o en metálico, el pedido sin pagar no sale como «va en el recibo» y no se puede preparar la remesa del grupo de consumo.',
            'default' => false,
        ],
        self::FEATURE_CONTABILIDAD => [
            'group' => SettingsTopic::Accounting,
            'label' => 'Contabilidad y presupuestos',
            'help' => 'Abre el libro de caja de la asociación (cuentas, apuntes y partidas) y el presupuesto del año con su seguimiento. Apagado, se oculta del menú y no es accesible.',
            'default' => false,
        ],
        self::FEATURE_VENCIMIENTOS => [
            'group' => SettingsTopic::Obligations,
            'label' => 'Vencimientos',
            'help' => 'Abre el registro de lo que hay que mantener vigente: convenios de tierra, registros oficiales, pólizas, concesiones y cargos. Apagado, se oculta del menú, no es accesible y no sale ningún aviso de caducidad.',
            'default' => false,
        ],
        self::FEATURE_CONTABILIDAD => [
            'group' => SettingsTopic::Accounting,
            'label' => 'Contabilidad y presupuestos',
            'help' => 'Abre el libro de caja de la asociación (cuentas, apuntes y partidas) y el presupuesto del año con su seguimiento. Apagado, se oculta del menú y no es accesible.',
            'default' => false,
        ],
        self::FEATURE_VOLUNTEERING => [
            'group' => SettingsTopic::Volunteering,
            'label' => 'Voluntariado',
            'help' => 'Abre el módulo de voluntariado: publicar trabajos, que lxs socixs se apunten y el bloque de su panel con lo que hace falta. Apagado, se oculta del menú, no es accesible y no se envía ningún aviso pidiendo gente.',
            'default' => false,
        ],
        self::CRON_VOLUNTEER_REMINDERS => [
            'group' => SettingsTopic::Volunteering,
            'label' => 'Recordar el voluntariado a quien se apuntó',
            'help' => 'Avisa a quien se apuntó a una tarea poco antes de que le toque, con la antelación configurada. Sin esto, alguien se apunta con dos semanas y el día que es no se acuerda. Requiere el módulo de voluntariado encendido.',
            'default' => false,
        ],
        self::CRON_NEWS => [
            'group' => SettingsTopic::Partners,
            'label' => 'Contar las novedades de la web',
            'help' => 'Manda las novedades que hayas pedido contar desde la pantalla de Novedades: correo a cada socix con dirección, aviso en la bandeja de quien tenga cuenta y notificación a quien tenga el móvil activado. Mientras no pidas nada, no manda nada. APAGADA, el botón de “contárselo a lxs socixs” deja de tener efecto y lo pedido se queda esperando.',
            'default' => true,
        ],
        self::CRON_VOLUNTEER_SHIFTS => [
            'group' => SettingsTopic::Volunteering,
            'label' => 'Abrir turnos de voluntariado',
            'help' => 'Cada madrugada abre los turnos que les toca a las tareas que se repiten, y retira los que su repetición ya no dicta (app:sync-volunteer-shifts). No manda nada a nadie. APAGADA, las tareas repetitivas se quedan sin turnos a los cuatro meses y no hay a qué apuntarse: déjala encendida.',
            'default' => true,
        ],
        self::CRON_READ_INVOICES => [
            'group' => SettingsTopic::Accounting,
            'label' => 'Leer las facturas en cola',
            'help' => 'Cada hora vuelve a intentar leer las facturas recibidas que no se pudieron leer al subirlas, porque el servicio de lectura estaba saturado o sin cupo (app:read-received-invoices). No manda nada a nadie. Apagada, esas facturas se quedan en cola hasta que alguien suba otra. Requiere la contabilidad encendida.',
            'default' => true,
        ],
        self::CRON_CASH_COUNT_REMINDER => [
            'group' => SettingsTopic::Accounting,
            'label' => 'Pedir el arqueo de caja',
            'help' => 'Si alguna caja de efectivo está sin contar desde la última semana del mes anterior, pide el arqueo por el bot de Telegram a quien tiene el permiso de arqueo y el bot vinculado, una vez al mes (app:send-cash-count-reminder). Requiere la contabilidad encendida y el bot configurado.',
            'default' => true,
        ],
        self::CRON_ACCOUNTING_WATCH => [
            'group' => SettingsTopic::Accounting,
            'label' => 'Vigilar la contabilidad',
            'help' => 'Cada mañana repasa la lista de «Por hacer» de la portada de contabilidad (app:send-accounting-watch). Lo urgente (una notificación oficial sin mirar, el plazo de la gestoría, una remesa que no ha entrado en el banco) avisa al móvil, al correo y a la bandeja de quien lleva la contabilidad el día que aparece y otra vez cada 3 días mientras siga sin resolver. El resto llega una vez por semana, en un resumen. Quien lleva la contabilidad es quien tiene el permiso de escribir en ella (a un admin hay que dárselo aparte); si no lo tiene nadie, la tarea sale en rojo y no avisa. Requiere la contabilidad encendida.',
            'default' => true,
        ],
        self::CRON_INVOICE_MAIL => [
            'group' => SettingsTopic::Accounting,
            'label' => 'Recoger las facturas del buzón',
            'help' => 'Cada mañana recoge los adjuntos de los correos que han llegado al buzón de facturas y los deja en la bandeja de facturas recibidas, en cola para leerlos (app:fetch-invoice-mail). Los correos no se borran: se archivan en la carpeta «Archivadas» del buzón, o en «Revisar» si no traían nada que valga como factura (sin adjunto, o con un enlace para descargarla). Si llega el aviso de una notificación oficial (DEHú, Agencia Tributaria, Seguridad Social) firmado por su organismo, avisa al momento al móvil y a la bandeja de quien lleva la contabilidad y lo deja en la portada de contabilidad hasta que alguien lo marque como revisado en la sede. Requiere la contabilidad encendida y el buzón configurado en el servidor.',
            'default' => true,
        ],
        self::CRON_OFFSITE_BACKUP => [
            'group' => SettingsTopic::General,
            'label' => 'Copia de seguridad fuera del hosting',
            'help' => 'Sube a Backblaze B2, cifrados y sin que el servidor pueda borrarlos, un volcado de la base (se guarda 90 días) y los documentos de facturas y vencimientos que aún no estén fuera (6 años) (app:offsite-backup). Cada ejecución dedica a los documentos unos dos minutos: si la primera no los sube todos, pulsa el botón otra vez.',
            'default' => false,
        ],
        self::CRON_PURGE_OLD_CACHE => [
            'group' => SettingsTopic::General,
            'label' => 'Borrar las cachés de despliegues anteriores',
            'help' => 'Cada madrugada borra las cachés que cada despliegue deja apartadas en el servidor (app:purge-old-cache). No manda nada a nadie. Apagada, se acumulan y ocupan disco. Si sale en rojo, hay ficheros que ni la web puede borrar: hay que pedírselo al soporte del hosting.',
            'default' => true,
        ],
        self::CRON_VOLUNTEER_CALLS => [
            'group' => SettingsTopic::Volunteering,
            'label' => 'Avisar de tareas de voluntariado sin cubrir',
            'help' => 'Abre por pasos los avisos que piden gente: primero a quien ha marcado esa categoría en su ficha y, si sigue faltando gente pasadas unas horas, a quien no ha marcado ninguna (sólo en tareas aptas para cualquiera). Nunca llega solo a todo el mundo: eso se lanza a mano. Requiere el módulo de voluntariado encendido.',
            'default' => false,
        ],
        self::CRON_GENERATE_WEEKLY_DELIVERY => [
            'group' => SettingsTopic::Delivery,
            'label' => 'Congelar el listado semanal',
            'help' => 'Cada lunes blinda el listado del reparto de la semana que entra, para que no se mueva bajo quien reparte (app:generate-weekly-delivery).',
            'warn' => 'Es la tarea más delicada: apagada, el listado de la semana no se congela. Déjala encendida salvo que sepas lo que haces.',
            'default' => true,
        ],
        self::CRON_PICKUP_REMINDER => [
            'group' => SettingsTopic::Delivery,
            'label' => 'Avisar a socixs de su recogida',
            'help' => 'Avisa a quincenales y mensuales del próximo reparto (app:send-pickup-reminders), a la «Hora de envío del listado». Con el plazo de cambios ya cerrado no manda nada —el aviso es la confirmación de la cesta— y sólo comprueba que nadie se quedó sin aviso; si la confirmación está apagada, avisa igualmente. Independiente del email del recordatorio: apagada aquí, la tarea ni se ejecuta.',
            'default' => true,
        ],
        self::CRON_CONSUMER_GROUP_PICKUP => [
            'group' => SettingsTopic::ConsumerGroup,
            'label' => 'Avisar de la recogida del grupo de consumo',
            'help' => 'Avisa a cada familia con un pedido del grupo de consumo por recoger: qué, en qué nodo, qué día y cuánto (app:send-consumer-group-pickup-notices). Sale con la misma antelación que el recordatorio de la cesta, por correo, al móvil y en su bandeja. Sólo corre con el grupo de consumo encendido.',
            'default' => true,
        ],
        self::CRON_CONSUMER_GROUP_CLOSING => [
            'group' => SettingsTopic::ConsumerGroup,
            'label' => 'Recordar el cierre del pedido del grupo de consumo',
            'help' => 'Unos días antes de que cierre un pedido del grupo de consumo, avisa a las familias que todavía no se han apuntado: por correo, al móvil y en su bandeja (app:send-consumer-group-closing-reminders). Los días de antelación se eligen más abajo. Sólo corre con el grupo de consumo encendido.',
            'default' => true,
        ],
        self::CRON_DELIVERY_SHEET => [
            'group' => SettingsTopic::Delivery,
            'label' => 'Enviar el listado al cerrar el reparto',
            'help' => 'Cada día, a la «Hora de envío del listado», comprueba qué nodos cerraron su plazo de cambios la noche anterior y manda su listado en PDF (app:send-delivery-sheets). Independiente del email del listado: apagada aquí, la tarea ni se ejecuta.',
            'default' => false,
        ],
        self::CRON_DELIVERY_CONFIRMATION => [
            'group' => SettingsTopic::Delivery,
            'label' => 'Confirmar la cesta a lxs socixs',
            'help' => 'Cada día, a la «Hora de envío del listado», para los nodos que cerraron su plazo la noche anterior, escribe a cada socix con lo que le queda registrado (app:send-delivery-confirmations), por correo, al móvil y en su bandeja. Es el único aviso de ese reparto: el recordatorio ya no sale con el plazo cerrado. Independiente del email de la confirmación: apagada aquí, la tarea ni se ejecuta y el recordatorio vuelve a avisar.',
            'default' => false,
        ],
        self::CRON_ADMIN_DELIVERY_SUMMARY => [
            'group' => SettingsTopic::Delivery,
            'label' => 'Enviar el resumen a administración',
            'help' => 'Manda a administración el resumen periódico de cambios en el reparto (app:send-admin-delivery-changes-summary). Independiente del email del resumen.',
            'default' => true,
        ],
        self::CRON_SYNC_PARTNER_PAUSES => [
            'group' => SettingsTopic::Partners,
            'label' => 'Aplicar las pausas programadas',
            'help' => 'Cada madrugada pone en pausa a quien empieza una pausa ese día y reactiva a quien vuelve (app:sync-partner-pauses). El reparto y las cuotas ya respetan las fechas de la pausa aunque esté apagada; lo que se retrasa es el estado de la ficha y los filtros por estado.',
            'default' => true,
        ],
        self::CRON_DRAIN_MAIL_QUEUE => [
            'group' => SettingsTopic::General,
            'label' => 'Entregar los correos aplazados',
            'help' => 'El servidor de correo no admite más de 200 destinatarios por hora. Lo que no cabe en la hora se aplaza, y esta tarea lo entrega en cuanto hay cupo (app:drain-mail-queue). Apagada, los correos aplazados se quedan esperando y no llegan.',
            'default' => true,
        ],
        self::CRON_PURGE_USAGE_HITS => [
            'group' => SettingsTopic::General,
            'label' => 'Purgar los rastros caducados',
            'help' => 'Borra periódicamente lo que ya no se va a consultar (app:purge-usage-hits): la telemetría de uso a los 90 días, por minimización de datos, y el registro de avisos y de ejecuciones al año, que es material de diagnóstico y conviene conservar más. Apagada, esas tablas crecen sin límite.',
            'default' => true,
        ],
        self::CRON_OBLIGATION_NOTICE => [
            'group' => SettingsTopic::Obligations,
            'label' => 'Vigilar lo que caduca',
            'help' => 'Cada mañana comprueba qué convenios, registros, pólizas o cargos se acercan a su fecha y avisa por correo (app:send-obligation-notices). Independiente del email de vencimientos: apagada aquí, la tarea ni se ejecuta y nadie vigila nada.',
            'default' => true,
        ],
        self::CRON_INCOMPLETE_PROFILES => [
            'group' => SettingsTopic::Partners,
            'label' => 'Avisar de las fichas con datos sin rellenar',
            'help' => 'Cada lunes deja en la bandeja de cada socix los datos que le faltan y puede rellenar elle, y a quien coordina socixs cuántas fichas están a medias. No manda correo ni avisos al móvil: un dato que falta no es urgente. El aviso se renueva sólo si el anterior se leyó y sigue sin arreglarse.',
            'default' => true,
        ],
        self::CRON_ALBERGUE_REMINDER => [
            'group' => SettingsTopic::Hostel,
            'label' => 'Avisar de llegadas y salidas del albergue',
            'help' => 'Avisa al equipo de las llegadas y salidas próximas del albergue, para preparar camas (app:send-albergue-arrivals-reminder). Independiente del email del albergue.',
            'default' => true,
        ],
        self::CRON_STAFF_GAPS_DIGEST => [
            'group' => SettingsTopic::Staff,
            'label' => 'Enviar el resumen de huecos de jornada',
            'help' => 'Avisa a cada trabajador, en su bandeja y en el móvil, de sus días laborables de la última semana sin fichar ni ausencia (app:send-staff-gaps-digest). Semanal a propósito, para no saturar.',
            'default' => false,
        ],
        self::CRON_STAFF_MONTH_CLOSE_REMINDER => [
            'group' => SettingsTopic::Staff,
            'label' => 'Avisar de que hay que aprobar el mes',
            'help' => 'Cada mañana mira si queda algún trabajador con el mes anterior sin aprobar y, los días 1, 5 y 10, avisa por correo a quien tenga permiso de escritura de personal (app:send-staff-month-close-reminder). Independiente del email: apagada aquí, la tarea ni se ejecuta.',
            'default' => true,
        ],
        self::CRON_VACATION_CARRYOVER => [
            'group' => SettingsTopic::Staff,
            'label' => 'Avisar de las vacaciones arrastradas que caducan',
            'help' => 'El 2 de enero, el 15 de febrero y el 15 de marzo avisa a cada trabajador con días de vacaciones del año pasado sin gastar, por bandeja, móvil y correo, y a quien gestiona el personal con un resumen (app:send-vacation-carryover-notices). Cada aviso sale una sola vez por persona.',
            'default' => true,
        ],
        self::CRON_STAFF_MONTHLY_SUMMARY => [
            'group' => SettingsTopic::Staff,
            'label' => 'Mandar el resumen del mes a quien trabaja a tiempo parcial',
            'help' => 'Cada mañana manda, a cada trabajador a tiempo parcial con un mes recién aprobado, el PDF del resumen de sus horas (app:send-staff-monthly-summaries). Cada mes aprobado sale una sola vez; si se reabre y se vuelve a aprobar, sale el nuevo.',
            'default' => true,
        ],
        self::CRON_STAFF_OPEN_SHIFT_ALERT => [
            'group' => SettingsTopic::Staff,
            'label' => 'Avisar de salidas abiertas',
            'help' => 'Avisa al trabajador, en su bandeja y en el móvil, si se dejó una entrada sin cerrar de un día anterior (app:send-staff-open-shift-alert). Solo avisa a quien tiene alguna.',
            'default' => false,
        ],
    ];

    /**
     * Catálogo de ajustes enteros: clave => [grupo, etiqueta, ayuda, default,
     * min, max]. Mismo contrato que {@see self::BOOLEANS} pero con rango: al
     * guardar se recorta a [min, max] para que la pantalla no pueda meter un
     * valor absurdo.
     */
    public const INTEGERS = [
        // Cada entrada lleva además 'unit' (sufijo que se pinta junto al campo:
        // "días", "h"…), aparte de min/max.
        self::CONSUMER_GROUP_CLOSING_DAYS_BEFORE => [
            'group' => SettingsTopic::ConsumerGroup,
            'task' => self::CRON_CONSUMER_GROUP_CLOSING,
            'label' => 'Antelación del recordatorio de cierre del grupo de consumo',
            'help' => 'Cuántos días antes de que cierre un pedido del grupo de consumo se avisa a quien aún no se ha apuntado. 2 = dos días antes del último día para apuntarse; 0 = el mismo día del cierre. Requiere que el cron corra a diario.',
            'default' => 2,
            'min' => 0,
            'max' => 14,
            'unit' => 'días',
        ],
        self::PICKUP_REMINDER_DAYS_BEFORE => [
            'group' => SettingsTopic::Delivery,
            'task' => self::CRON_PICKUP_REMINDER,
            'label' => 'Antelación del recordatorio',
            'help' => 'Cuántos días antes del reparto se envía el recordatorio. 2 = se manda dos días antes (miércoles para un reparto del viernes). Si para entonces el plazo de cambios ya cerró, no se manda: avisa la confirmación de la cesta. Requiere que el cron corra a diario.',
            'default' => 2,
            'min' => 0,
            'max' => 14,
            'unit' => 'días',
            'example' => 'days_before',
        ],
        self::DEADLINE_DAYS_BEFORE => [
            'group' => SettingsTopic::Delivery,
            'label' => 'Cierre del plazo de cambios',
            'help' => 'Cuántos días antes del reparto, y a qué hora de ese día, se cierra el plazo para que un socix pida un cambio puntual (saltar, cambiar de viernes o de nodo). 1 = el día anterior al reparto. La administración siempre puede forzar un cambio fuera de plazo.',
            'example' => 'deadline',
            'default' => 1,
            'min' => 0,
            'max' => 7,
            'unit' => 'días',
        ],
        self::VOLUNTEERING_REMINDER_HOURS => [
            'group' => SettingsTopic::Volunteering,
            'task' => self::CRON_VOLUNTEER_REMINDERS,
            'label' => 'Antelación del recordatorio de voluntariado',
            'help' => 'Cuántas horas antes se le recuerda a quien se apuntó que le toca. 24 = el día anterior. Requiere que la tarea programada de avisos corra al menos con esa frecuencia.',
            'default' => 24,
            'min' => 1,
            'max' => 168,
            'unit' => 'h',
        ],
        self::VOLUNTEERING_ESCALATION_HOURS => [
            'group' => SettingsTopic::Volunteering,
            'task' => self::CRON_VOLUNTEER_CALLS,
            'label' => 'Espera antes de ampliar un aviso de voluntariado',
            'help' => 'Cuántas horas se espera, desde el primer aviso, antes de pedir la misma tarea a socixs que no han declarado preferencias. Sólo se amplía si la tarea está marcada como apta para cualquiera y sigue faltando gente. 24 = al día siguiente.',
            'default' => 24,
            'min' => 1,
            'max' => 168,
            'unit' => 'h',
        ],
        self::BALANCE_THRESHOLD => [
            'group' => SettingsTopic::Delivery,
            'label' => 'Umbral de equilibrio entre viernes',
            'help' => 'Máxima diferencia de cestas permitida entre dos viernes consecutivos cuando un socix pide un cambio puntual desde el panel. 3 = no se permite que un viernes acabe con más de 3 cestas de diferencia respecto al anterior o al siguiente. La administración siempre puede forzar el cambio aunque rompa el equilibrio.',
            'default' => 3,
            'min' => 1,
            'max' => 20,
            'unit' => 'cestas',
        ],
        self::HOSTING_PHYSICAL_CAPACITY => [
            'group' => SettingsTopic::Hostel,
            'label' => 'Aforo físico del albergue',
            'help' => 'Número de camas de la casa. Se usa como aforo por defecto de los meses que aún no tengas configurados a mano. Para abrir o cerrar meses concretos o cambiar el aforo de un mes, usa el calendario de aforo del albergue.',
            'default' => 0,
            'min' => 0,
            'max' => 50,
            'unit' => 'camas',
        ],
        self::MEMBERSHIP_FEE_FIRST_MONTH => [
            'group' => SettingsTopic::Accounting,
            'label' => 'Mes del aviso de la cuota de socix (1er semestre)',
            'help' => 'Mes de enero a junio en que la contabilidad avisa de pasar la cuota de socix del primer semestre. 6 = junio. Es sólo el aviso: la cuota se puede cobrar en otro mes, y el aviso se quita cuando hay una remesa de cuota de socix en el semestre, sea de la app o importada.',
            'default' => 6,
            'min' => 1,
            'max' => 6,
            'unit' => 'mes',
        ],
        self::MEMBERSHIP_FEE_SECOND_MONTH => [
            'group' => SettingsTopic::Accounting,
            'label' => 'Mes del aviso de la cuota de socix (2º semestre)',
            'help' => 'Mes de julio a diciembre en que la contabilidad avisa de pasar la cuota de socix del segundo semestre. 12 = diciembre. Es sólo el aviso: la cuota se puede cobrar en otro mes, y el aviso se quita cuando hay una remesa de cuota de socix en el semestre, sea de la app o importada.',
            'default' => 12,
            'min' => 7,
            'max' => 12,
            'unit' => 'mes',
        ],
    ];

    /**
     * Catálogo de ajustes de hora ("HH:MM", 24h): clave => [grupo, etiqueta,
     * ayuda, default]. Se editan con un selector de hora nativo y se validan
     * con {@see self::TIME_PATTERN} al guardar.
     */
    public const TIMES = [
        self::DEADLINE_TIME => [
            'group' => SettingsTopic::Delivery,
            'label' => 'Hora del cierre',
            'help' => 'A qué hora del día de cierre termina el plazo para pedir un cambio puntual.',
            'merged_into' => self::DEADLINE_DAYS_BEFORE,
            'default' => '23:59',
        ],
        self::DELIVERY_SHEET_SEND_TIME => [
            'group' => SettingsTopic::Delivery,
            'task' => self::CRON_DELIVERY_SHEET,
            'label' => 'Hora de envío del listado',
            'help' => 'A qué hora del día siguiente al cierre salen el listado del reparto a cada punto y la confirmación de su cesta a cada socix (el único aviso de ese reparto). Tiene que ser después de que administración termine de meter los cambios avisados antes del cierre: lo que se haga más tarde ya no sale en el correo.',
            'default' => '12:00',
        ],
    ];

    /** Valida una hora "HH:MM" en 24h (00:00–23:59). */
    private const TIME_PATTERN = '/^([01]\d|2[0-3]):[0-5]\d$/';

    /**
     * Catálogo de ajustes de texto libre: clave => [grupo, etiqueta, ayuda,
     * default]. A diferencia de {@see self::BOOLEANS}/{@see self::INTEGERS}/
     * {@see self::TIMES}, estos NO se pintan en el form general de ajustes: son
     * ajustes que viven en pantallas específicas (p.ej. la redirección de
     * pruebas, en el diagnóstico de envíos).
     */
    public const STRINGS = [
        self::EMAIL_ADMIN_DELIVERY_SUMMARY_TO => [
            'group' => SettingsTopic::Delivery,
            'task' => self::CRON_ADMIN_DELIVERY_SUMMARY,
            'label' => 'Destinatario(s) del resumen a administración',
            'help' => 'Dirección(es) de correo (separadas por comas) a las que llega el resumen de cambios de socixs. Vacío = no se envía. Ejemplo: csa@csavegadejarama.org. Así no hace falta tocar el cron del servidor.',
            'default' => '',
            // A diferencia del resto de STRINGS (que viven en pantallas concretas), este SÍ se
            // pinta en el form general de ajustes, junto a su toggle "Resumen de cambios a admin".
            'general' => true,
        ],
        self::EMAIL_ALBERGUE_REMINDER_TO => [
            'group' => SettingsTopic::Hostel,
            'task' => self::CRON_ALBERGUE_REMINDER,
            'label' => 'Destinatario(s) del recordatorio del albergue',
            'help' => 'Dirección(es) de correo (separadas por comas) que reciben el aviso de llegadas y salidas próximas. Vacío = la tarea no envía nada aunque esté encendida.',
            'default' => '',
            'general' => true,
        ],
        self::EMAIL_DELIVERY_SHEET_TO => [
            'group' => SettingsTopic::Delivery,
            'task' => self::CRON_DELIVERY_SHEET,
            'label' => 'Destinatario(s) del listado de reparto',
            'help' => 'Dirección(es) de correo (separadas por comas) que reciben el listado del reparto en PDF al cerrarse el plazo de cada nodo. Vacío = la tarea no envía nada aunque esté encendida.',
            'default' => '',
            'general' => true,
        ],
        self::EMAIL_REDIRECT_TO => [
            'group' => SettingsTopic::General,
            'label' => 'Redirigir todos los emails a',
            'help' => 'Direcciones (separadas por comas) que recibirán TODOS los emails de la app, en lugar de sus destinatarios reales. Pensado para staging: te llegan a tu bandeja sin escribir a socixs. DÉJALO VACÍO EN PRODUCCIÓN.',
            'default' => '',
        ],
        self::EMAIL_REPLY_TO => [
            'group' => SettingsTopic::General,
            'label' => 'Responder-a (Reply-To) de los emails',
            'help' => 'Si rellenas una dirección, las respuestas a los correos de la app irán ahí (el remitente sigue siendo noreply@). Útil en el rodaje, mientras lxs socixs aún no gestionan desde la web. Vacío = sin Reply-To.',
            'default' => '',
        ],
        self::CONSUMER_GROUP_PAYMENT_INFO => [
            'group' => SettingsTopic::ConsumerGroup,
            'label' => 'Cómo se paga un pedido',
            'help' => 'Número de cuenta y a nombre de quién, tal cual lo verá la socia cuando su pedido se confirme. La app no cobra: esto es lo que le dice dónde transferir. Vacío = no se le enseña nada (mejor eso que una cuenta equivocada).',
            'default' => '',
            'general' => true,
        ],
        self::ISSUED_INVOICE_ISSUER => [
            'group' => SettingsTopic::Accounting,
            'label' => 'Quién emite las facturas',
            'help' => 'Razón social, CIF y dirección de la asociación, una cosa por línea, tal como van en la cabecera de cada factura. Vacío = no se puede emitir ninguna.',
            'default' => '',
            'general' => true,
            'multiline' => true,
        ],
        self::ISSUED_INVOICE_PAYMENT => [
            'group' => SettingsTopic::Accounting,
            'label' => 'Cómo se paga una factura',
            'help' => 'El texto con el número de cuenta que va en cada factura emitida. Vacío = no se imprime.',
            'default' => '',
            'general' => true,
            'multiline' => true,
        ],
        self::ISSUED_INVOICE_EXEMPTION => [
            'group' => SettingsTopic::Accounting,
            'label' => 'Texto de la exención de IVA',
            'help' => 'Se propone en las facturas con líneas exentas (formación). Se puede cambiar en cada factura.',
            'default' => 'Esta formación está exenta de IVA en virtud del artículo 20.Uno.9º de la Ley 37/1992 del Impuesto sobre el Valor Añadido.',
            'general' => true,
            'multiline' => true,
        ],
    ];

    /**
     * Overrides cargados de BBDD, clave => valor crudo. Null hasta la primera
     * lectura (memo por request).
     *
     * @var array<string, string|null>|null
     */
    private ?array $stored = null;

    public function __construct(
        private readonly SettingRepository $repository,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /**
     * Lee un ajuste booleano del catálogo: el override de BBDD si existe, el
     * default si no.
     *
     * @param string $name Clave declarada en {@see self::BOOLEANS}.
     * @throws \InvalidArgumentException Si la clave no está en el catálogo.
     */
    public function getBool(string $name): bool
    {
        $definition = self::BOOLEANS[$name]
            ?? throw new \InvalidArgumentException(sprintf('Ajuste desconocido "%s"; decláralo en AppSettings::BOOLEANS.', $name));

        $stored = $this->loadStored()[$name] ?? null;

        return $stored === null ? $definition['default'] : $stored === '1';
    }

    /**
     * Persiste un ajuste booleano (crea la fila si no existía) y refresca la
     * memo para que la misma request lea el valor nuevo.
     *
     * @param string $name  Clave declarada en {@see self::BOOLEANS}.
     * @param bool   $value Valor a guardar.
     * @throws \InvalidArgumentException Si la clave no está en el catálogo.
     */
    public function setBool(string $name, bool $value): void
    {
        if (!isset(self::BOOLEANS[$name])) {
            throw new \InvalidArgumentException(sprintf('Ajuste desconocido "%s"; decláralo en AppSettings::BOOLEANS.', $name));
        }

        $setting = $this->repository->findOneBy(['name' => $name]) ?? (new Setting())->setName($name);
        $setting->setValue($value ? '1' : '0');

        $this->em->persist($setting);
        $this->em->flush();

        $this->stored = null;
    }

    /**
     * Lee un ajuste entero del catálogo: el override de BBDD si existe, el
     * default si no.
     *
     * @param string $name Clave declarada en {@see self::INTEGERS}.
     * @throws \InvalidArgumentException Si la clave no está en el catálogo.
     */
    public function getInt(string $name): int
    {
        $definition = self::INTEGERS[$name]
            ?? throw new \InvalidArgumentException(sprintf('Ajuste desconocido "%s"; decláralo en AppSettings::INTEGERS.', $name));

        $stored = $this->loadStored()[$name] ?? null;

        return $stored === null ? $definition['default'] : (int) $stored;
    }

    /**
     * Persiste un ajuste entero (crea la fila si no existía), recortándolo al
     * rango [min, max] del catálogo, y refresca la memo.
     *
     * @param string $name  Clave declarada en {@see self::INTEGERS}.
     * @param int    $value Valor a guardar (se recorta al rango permitido).
     * @throws \InvalidArgumentException Si la clave no está en el catálogo.
     */
    public function setInt(string $name, int $value): void
    {
        $definition = self::INTEGERS[$name]
            ?? throw new \InvalidArgumentException(sprintf('Ajuste desconocido "%s"; decláralo en AppSettings::INTEGERS.', $name));

        $value = max($definition['min'], min($definition['max'], $value));

        $setting = $this->repository->findOneBy(['name' => $name]) ?? (new Setting())->setName($name);
        $setting->setValue((string) $value);

        $this->em->persist($setting);
        $this->em->flush();

        $this->stored = null;
    }

    /**
     * Lee un ajuste de texto del catálogo: el override de BBDD si existe, el
     * default si no.
     *
     * @param string $name Clave declarada en {@see self::STRINGS}.
     * @throws \InvalidArgumentException Si la clave no está en el catálogo.
     */
    public function getString(string $name): string
    {
        $definition = self::STRINGS[$name]
            ?? throw new \InvalidArgumentException(sprintf('Ajuste desconocido "%s"; decláralo en AppSettings::STRINGS.', $name));

        $stored = $this->loadStored()[$name] ?? null;

        return $stored ?? $definition['default'];
    }

    /**
     * Persiste un ajuste de texto (crea la fila si no existía), recortando
     * espacios sobrantes, y refresca la memo.
     *
     * @param string $name  Clave declarada en {@see self::STRINGS}.
     * @param string $value Valor a guardar.
     * @throws \InvalidArgumentException Si la clave no está en el catálogo.
     */
    public function setString(string $name, string $value): void
    {
        if (!isset(self::STRINGS[$name])) {
            throw new \InvalidArgumentException(sprintf('Ajuste desconocido "%s"; decláralo en AppSettings::STRINGS.', $name));
        }

        $setting = $this->repository->findOneBy(['name' => $name]) ?? (new Setting())->setName($name);
        $setting->setValue(trim($value));

        $this->em->persist($setting);
        $this->em->flush();

        $this->stored = null;
    }

    /**
     * Lee un ajuste de hora del catálogo en formato "HH:MM": el override de
     * BBDD si existe y es válido, el default si no.
     *
     * @param string $name Clave declarada en {@see self::TIMES}.
     * @throws \InvalidArgumentException Si la clave no está en el catálogo.
     */
    public function getTime(string $name): string
    {
        $definition = self::TIMES[$name]
            ?? throw new \InvalidArgumentException(sprintf('Ajuste desconocido "%s"; decláralo en AppSettings::TIMES.', $name));

        $stored = $this->loadStored()[$name] ?? null;

        return ($stored !== null && preg_match(self::TIME_PATTERN, $stored)) ? $stored : $definition['default'];
    }

    /**
     * Persiste un ajuste de hora "HH:MM" (crea la fila si no existía). Un valor
     * con formato inválido se ignora y se cae al default del catálogo, para que
     * la pantalla nunca deje una hora corrupta en BBDD.
     *
     * @param string $name  Clave declarada en {@see self::TIMES}.
     * @param string $value Hora a guardar ("HH:MM").
     * @throws \InvalidArgumentException Si la clave no está en el catálogo.
     */
    public function setTime(string $name, string $value): void
    {
        $definition = self::TIMES[$name]
            ?? throw new \InvalidArgumentException(sprintf('Ajuste desconocido "%s"; decláralo en AppSettings::TIMES.', $name));

        if (!preg_match(self::TIME_PATTERN, $value)) {
            $value = $definition['default'];
        }

        $setting = $this->repository->findOneBy(['name' => $name]) ?? (new Setting())->setName($name);
        $setting->setValue($value);

        $this->em->persist($setting);
        $this->em->flush();

        $this->stored = null;
    }

    /**
     * Carga todos los overrides en una query y los memoiza.
     *
     * @return array<string, string|null> clave => valor crudo.
     */
    private function loadStored(): array
    {
        if ($this->stored === null) {
            $this->stored = [];
            foreach ($this->repository->findAll() as $setting) {
                $this->stored[$setting->getName()] = $setting->getValue();
            }
        }

        return $this->stored;
    }
}
