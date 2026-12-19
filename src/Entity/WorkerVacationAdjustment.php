<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Días de vacaciones que se suman (o restan) a los de convenio de un trabajador
 * en un año concreto: los de libre disposición, un día regalado, una corrección.
 *
 * Cuentan como un día de vacaciones más a todos los efectos: entran en el saldo
 * del año y, si sobran, se arrastran al siguiente. Cada fila es un apunte con su
 * motivo y su autor, para que el saldo se pueda explicar.
 *
 * @ORM\Table(name="worker_vacation_adjustment", indexes={
 *     @ORM\Index(name="idx_worker_vacation_adjustment_worker_year", columns={"worker_id", "year"})
 * })
 * @ORM\Entity(repositoryClass="App\Repository\WorkerVacationAdjustmentRepository")
 */
class WorkerVacationAdjustment
{
    /**
     * @ORM\Id
     * @ORM\GeneratedValue
     * @ORM\Column(type="integer")
     */
    private ?int $id = null;

    /**
     * @ORM\ManyToOne(targetEntity="Worker")
     * @ORM\JoinColumn(name="worker_id", nullable=false, onDelete="CASCADE")
     */
    private Worker $worker;

    /** @ORM\Column(type="smallint") */
    private int $year;

    /** @ORM\Column(type="integer") */
    private int $days;

    /** @ORM\Column(type="string", length=255) */
    private string $reason;

    /**
     * @ORM\ManyToOne(targetEntity="User")
     * @ORM\JoinColumn(name="created_by_id", nullable=true, onDelete="SET NULL")
     */
    private ?User $createdBy;

    /** @ORM\Column(name="created", type="datetime_immutable") */
    private \DateTimeImmutable $created;

    /**
     * @param Worker    $worker    A quién se le da.
     * @param int       $year      Año natural al que se suman.
     * @param int       $days      Días laborables; negativo para restar.
     * @param string    $reason    Motivo, visible para el trabajador.
     * @param User|null $createdBy Quién lo apunta.
     */
    public function __construct(Worker $worker, int $year, int $days, string $reason, ?User $createdBy = null)
    {
        $this->worker = $worker;
        $this->year = $year;
        $this->days = $days;
        $this->reason = $reason;
        $this->createdBy = $createdBy;
        $this->created = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getWorker(): Worker
    {
        return $this->worker;
    }

    public function getYear(): int
    {
        return $this->year;
    }

    public function getDays(): int
    {
        return $this->days;
    }

    public function getReason(): string
    {
        return $this->reason;
    }

    public function getCreatedBy(): ?User
    {
        return $this->createdBy;
    }

    public function getCreated(): \DateTimeImmutable
    {
        return $this->created;
    }
}
