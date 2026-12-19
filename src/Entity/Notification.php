<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Un aviso guardado para que quien lo recibe lo encuentre al entrar en la web.
 *
 * ES EL SUELO DE TODOS LOS AVISOS, y de ahí sale todo lo demás de esta clase. El
 * correo y el push son empujones: llegan al sitio donde estás y se pierden si no
 * los ves. Esta fila no se pierde. Por eso NO es un tercer canal configurable y
 * NO tiene casilla en la pantalla de preferencias: es lo que queda cuando alguien
 * apaga los otros dos, y es justo lo que permite que apagarlos sea aceptable.
 * Si algún día se le pone un interruptor, apagar los tres deja a un socix sin
 * enterarse de su recogida por ningún sitio.
 *
 * EL DESTINATARIO ES UN {@see User} Y NO UN {@see Partner}, aunque los cuatro
 * envíos de la asociación decidan a quién avisar en términos de socixs. Dos
 * motivos:
 *  - esto se ve entrando en la web, y quien entra es una cuenta; un socix sin
 *    cuenta no tiene dónde leerlo;
 *  - hay avisos que no son de socixs. El de «a esta gente le faltan datos» va a
 *    quien coordina socixs, que puede ser una cuenta de gestión sin Partner
 *    detrás.
 * Los envíos resuelven socix → cuenta(s) con {@see \App\Repository\UserRepository::findByPartners()}.
 *
 * NO GUARDA A QUÉ APUNTA, y no es un olvido. El destino sale del `kind` en un
 * único sitio ({@see \App\Service\Notification\NotificationLink}), el mismo que
 * usa la notificación push, para que la fila de la bandeja y el aviso del móvil
 * no puedan llevar a pantallas distintas. Una columna por módulo (la cesta, la
 * tarea, el socix…) sería una columna nueva por cada aviso que se añada.
 *
 * @ORM\Table(name="notification", indexes={
 *     @ORM\Index(name="idx_notification_recipient", columns={"recipient_id", "read_at", "created_at"})
 * })
 * @ORM\Entity(repositoryClass="App\Repository\NotificationRepository")
 */
class Notification
{
    /** Recordatorio de recogida de la cesta. */
    public const KIND_PICKUP_REMINDER = 'pickup.reminder';

    /** Hace falta gente para una tarea de voluntariado. */
    public const KIND_VOLUNTEERING_CALL = 'volunteering.call';

    /** Te toca la tarea de voluntariado a la que te apuntaste. */
    public const KIND_VOLUNTEERING_REMINDER = 'volunteering.reminder';

    /**
     * La tarea a la que te apuntaste se ha anulado, movido o cambiado de sitio.
     *
     * El aviso que menos se puede perder de todo el módulo: sin él, alguien se
     * planta allí para nada, y quien sí colabora no vuelve.
     */
    public const KIND_VOLUNTEERING_CHANGE = 'volunteering.change';

    /** Te quedas sin los huevos de este reparto, o cambian de semana. */
    public const KIND_EGGS_RESCHEDULED = 'pickup.eggs';

    /** Tu cesta cambia (de modalidad, de huevos o de turno) desde el mes siguiente. */
    public const KIND_BASKET_CHANGE = 'pickup.basket_change';

    /** Tu cambio puntual de reparto se ha anulado al cerrarse la semana. */
    public const KIND_SHIFT_CANCELLED = 'pickup.shift_cancelled';

    /** Se ha abierto un pedido del grupo de consumo al que puedes apuntarte. */
    public const KIND_CONSUMER_GROUP_OPEN = 'consumer_group.open';

    /** Han cambiado los productos de un pedido del grupo de consumo al que ya estabas apuntada. */
    public const KIND_CONSUMER_GROUP_ITEMS_CHANGED = 'consumer_group.items_changed';

    /** Un pedido del grupo de consumo al que tu familia aún no se ha apuntado cierra pronto. */
    public const KIND_CONSUMER_GROUP_CLOSING = 'consumer_group.closing';

    /** Tu familia tiene un pedido del grupo de consumo por recoger: qué, dónde, cuándo y cuánto. */
    public const KIND_CONSUMER_GROUP_PICKUP = 'consumer_group.pickup';

    /** Se ha abierto una encuesta de la asociación que puedes responder. */
    public const KIND_SURVEY_OPEN = 'survey.open';

    /**
     * La cesta que compartes con otro hogar ha cambiado de día o de punto.
     *
     * Va a los DOS hogares, también al que pidió el cambio: la cesta es una y el
     * cambio los mueve a los dos, así que los dos tienen que poder mirar en algún
     * sitio qué quedó acordado. Quien no se entera es quien se planta el viernes
     * viejo en el punto de recogida.
     */
    public const KIND_SHARED_CHANGE = 'pickup.shared_change';

    /** El otro hogar de tu cesta compartida pide un cambio y espera tu respuesta. */
    public const KIND_SHARED_REQUEST = 'pickup.shared_request';

    /**
     * El otro hogar ha contestado a un cambio que pediste.
     *
     * Kind propio, y no el genérico de la cesta, por el destino: éste tiene que abrir la
     * pantalla de la cesta compartida, donde está la respuesta y desde donde se puede
     * volver a intentar. Con el de la cesta caía en la portada del panel, que no dice
     * nada de esto.
     */
    public const KIND_SHARED_ANSWERED = 'pickup.shared_answered';

    /**
     * Dos hogares han acordado un cambio de modalidad y falta aplicarlo (va a quien
     * coordina socixs).
     *
     * Familia 'partners.' y no 'pickup.' aunque hable de una cesta: el destino de un
     * aviso sale de su clase, y los de 'pickup.' abren el panel del socix, que exige
     * ROLE_PARTNER. Quien coordina socixs no lo tiene —sólo lo alcanza ROLE_ADMIN—, así
     * que ese aviso le habría llevado a un 403. Mismo reparto que en las fichas
     * incompletas, que tienen un kind para el socix y otro para el equipo.
     */
    public const KIND_PARTNERS_SHARED_CHANGE = 'partners.shared_change';

    /** A tu ficha le faltan datos que puedes rellenar tú (va al socix). */
    public const KIND_PROFILE_INCOMPLETE = 'profile.incomplete';

    /** Días laborables recientes sin fichar ni ausencia (va al trabajador). */
    public const KIND_WORK_GAPS = 'work.gaps';

    /** Se dejó una entrada sin cerrar de un día anterior (va al trabajador). */
    public const KIND_WORK_OPEN_SHIFT = 'work.open_shift';

    /**
     * Hay cosas nuevas en la web que se han contado a lxs socixs.
     *
     * Es el único aviso que no responde a nada que haya pasado en la cuenta de
     * quien lo recibe: lo lanza a mano quien administra, cuando decide que hay
     * algo que contar. Por eso no lo emite ninguna tarea programada.
     */
    public const KIND_NEWS = 'news.release';

    /**
     * Hay fichas de socix con datos que faltan (va a quien coordina socixs).
     *
     * Uno resumen para toda la lista y no uno por socix: con cuarenta fichas
     * incompletas, una bandeja de cuarenta avisos que vuelven cada semana no se
     * lee, se ignora. El aviso dice cuántas son y lleva al listado.
     */
    public const KIND_PARTNERS_INCOMPLETE = 'partners.incomplete';

    /**
     * Un trabajador ha pedido vacaciones o ha registrado una baja o un permiso
     * (va a quien gestiona el personal). Las vacaciones esperan respuesta; la
     * baja y el permiso ya constan, pero quien organiza el trabajo tiene que
     * saber que esa persona no estará.
     */
    public const KIND_STAFF_ABSENCE_REQUESTED = 'staff.absence_requested';

    /** Se ha aprobado o rechazado tu solicitud de vacaciones (va al trabajador). */
    public const KIND_WORK_ABSENCE_DECIDED = 'work.absence_decided';

    /** Te quedan días de vacaciones del año pasado que caducan el 31 de marzo, o te han dado días extra (va al trabajador). */
    public const KIND_WORK_VACATION_BALANCE = 'work.vacation_balance';

    /** Hay trabajadores con días de vacaciones arrastrados sin gastar a punto de caducar (va a quien gestiona el personal). */
    public const KIND_STAFF_VACATION_CARRYOVER = 'staff.vacation_carryover';

    /**
     * Ha llegado al buzón el aviso de una notificación electrónica oficial (va a
     * quien lleva la contabilidad). Si nadie la abre en la sede en 10 días
     * naturales, cuenta como notificada.
     */
    public const KIND_ACCOUNTING_OFFICIAL_NOTICE = 'accounting.official_notice';

    /**
     * Tarea pendiente de la portada de contabilidad que alguien tiene que mirar: la
     * urgente en cuanto aparece (y cada pocos días mientras siga) y el resto en un
     * resumen semanal (va a quien lleva la contabilidad).
     */
    public const KIND_ACCOUNTING_AGENDA = 'accounting.agenda';

    /**
     * @ORM\Id
     * @ORM\GeneratedValue
     * @ORM\Column(type="integer")
     */
    private ?int $id = null;

    /**
     * @ORM\ManyToOne(targetEntity="App\Entity\User")
     * @ORM\JoinColumn(name="recipient_id", nullable=false, onDelete="CASCADE")
     */
    private User $recipient;

    /**
     * Clase de aviso, de las declaradas en KIND_*. Decide el icono de la bandeja
     * y, sobre todo, a dónde lleva.
     *
     * @ORM\Column(type="string", length=40)
     */
    private string $kind;

    /**
     * @ORM\Column(type="string", length=200)
     */
    private string $title;

    /**
     * @ORM\Column(type="text", nullable=true)
     */
    private ?string $body = null;

    /**
     * @ORM\Column(name="created_at", type="datetime_immutable")
     */
    private \DateTimeImmutable $createdAt;

    /**
     * Cuándo lo abrió quien lo recibió, o null si aún no lo ha abierto. Es lo que
     * cuenta la campanita.
     *
     * @ORM\Column(name="read_at", type="datetime_immutable", nullable=true)
     */
    private ?\DateTimeImmutable $readAt = null;

    /**
     * @param User        $recipient a quién va
     * @param string      $kind      una de las constantes KIND_*
     * @param string      $title     lo que se lee de un vistazo
     * @param string|null $body      el detalle, si hay algo más que decir
     */
    public function __construct(User $recipient, string $kind, string $title, ?string $body = null)
    {
        $this->recipient = $recipient;
        $this->kind = $kind;
        $this->title = $title;
        $this->body = $body;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getRecipient(): User
    {
        return $this->recipient;
    }

    public function getKind(): string
    {
        return $this->kind;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getBody(): ?string
    {
        return $this->body;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getReadAt(): ?\DateTimeImmutable
    {
        return $this->readAt;
    }

    public function isRead(): bool
    {
        return null !== $this->readAt;
    }

    /**
     * Lo marca leído, y sólo la primera vez: la fecha de lectura es cuándo se
     * abrió, no la última vez que se pasó por delante.
     */
    public function markRead(): self
    {
        $this->readAt ??= new \DateTimeImmutable();

        return $this;
    }
}
