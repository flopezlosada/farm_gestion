<?php

namespace App\Service;

/**
 * Tema de la pantalla de configuración al que pertenece cada ajuste del
 * catálogo ({@see AppSettings}).
 *
 * Se agrupa por TEMA y no por tipo de ajuste: cuando los grupos eran
 * "Funcionalidades", "Emails internos" o "Tareas programadas", un mismo módulo
 * quedaba repartido en tres o cuatro pestañas y había que saber de qué tipo era
 * un ajuste para encontrarlo. Es un enum, y no una cadena libre, para que un
 * tema mal escrito no cree en silencio una sección nueva con un solo ajuste.
 *
 * El orden de los casos es el orden del menú; el valor es el ancla de la URL.
 */
enum SettingsTopic: string
{
    case General = 'general';
    case Partners = 'socixs';
    case Delivery = 'reparto';
    case Volunteering = 'voluntariado';
    case Accounting = 'contabilidad';
    case Staff = 'personal';
    case ConsumerGroup = 'grupo-de-consumo';
    case Hostel = 'albergue';
    case Obligations = 'vencimientos';

    /**
     * Nombre visible del tema en el menú y en la cabecera de su tarjeta.
     */
    public function label(): string
    {
        return match ($this) {
            self::General => 'General',
            self::Partners => 'Socixs',
            self::Delivery => 'Reparto',
            self::Volunteering => 'Voluntariado',
            self::Accounting => 'Contabilidad',
            self::Staff => 'Personal',
            self::ConsumerGroup => 'Grupo de consumo',
            self::Hostel => 'Albergue',
            self::Obligations => 'Vencimientos',
        };
    }

    /**
     * Icono (Font Awesome 4) del tema en el menú lateral.
     */
    public function icon(): string
    {
        return match ($this) {
            self::General => 'fa-cog',
            self::Partners => 'fa-address-card-o',
            self::Delivery => 'fa-truck',
            self::Volunteering => 'fa-handshake-o',
            self::Accounting => 'fa-book',
            self::Staff => 'fa-clock-o',
            self::ConsumerGroup => 'fa-shopping-basket',
            self::Hostel => 'fa-bed',
            self::Obligations => 'fa-calendar-check-o',
        };
    }

    /**
     * Una línea bajo el título del tema: de qué va, para quien llega sin saber
     * en qué tema buscar.
     */
    public function description(): string
    {
        return match ($this) {
            self::General => 'El interruptor general del correo y el mantenimiento de la web.',
            self::Partners => 'Qué pueden hacer lxs socixs en la web y los avisos sobre sus fichas.',
            self::Delivery => 'Cierre del plazo de cambios, listado semanal y avisos de recogida.',
            self::Volunteering => 'Publicar trabajos, que lxs socixs se apunten y los avisos que piden gente.',
            self::Accounting => 'Libro de caja, presupuestos, facturas y su vigilancia.',
            self::Staff => 'Control horario, vacaciones y avisos del registro de jornada.',
            self::ConsumerGroup => 'Pedidos colectivos a productores y cómo se pagan.',
            self::Hostel => 'Aforo y aviso de llegadas y salidas.',
            self::Obligations => 'Convenios, registros, pólizas y cargos que hay que renovar.',
        };
    }
}
