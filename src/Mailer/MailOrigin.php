<?php

namespace App\Mailer;

/**
 * Quién provoca un correo: una persona o el reloj.
 *
 * Importa porque el servidor de salida limita los destinatarios por hora y el
 * reparto de ese cupo no es igual para los dos: lo que pide una persona con un
 * botón tiene prioridad sobre lo que dispara una tarea programada.
 */
enum MailOrigin: string
{
    /** Disparado por una tarea programada (reloj del hosting o tick horario). */
    case Automatic = 'automatic';

    /** Disparado por una persona: un botón, un formulario o una tarea lanzada a mano. */
    case Manual = 'manual';
}
