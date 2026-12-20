<?php

namespace App\Service\Accounting\Remittance;

use App\Service\AppSettings;

/**
 * El semestre cuya cuota de socix toca avisar: el que contiene el día dado, desde el
 * mes de aviso configurado de ese semestre ({@see AppSettings::MEMBERSHIP_FEE_FIRST_MONTH}
 * y {@see AppSettings::MEMBERSHIP_FEE_SECOND_MONTH}) hasta que acaba.
 *
 * El mes de aviso no obliga a cobrar entonces: sólo decide desde cuándo avisa la agenda.
 * El semestre se da por cobrado cuando tiene una remesa de cuota de socix, de la app o
 * importada; eso lo decide quien llama.
 */
class MembershipFeeSemester
{
    public function __construct(private readonly AppSettings $settings)
    {
    }

    /**
     * El primer y el último día del semestre de `$today`, si ya ha llegado su mes de aviso.
     *
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable}|null
     */
    public function dueOn(\DateTimeImmutable $today): ?array
    {
        $month = (int) $today->format('n');
        $first = $month <= 6;
        $notifyFrom = $this->settings->getInt($first ? AppSettings::MEMBERSHIP_FEE_FIRST_MONTH : AppSettings::MEMBERSHIP_FEE_SECOND_MONTH);
        if ($month < $notifyFrom) {
            return null;
        }
        $year = (int) $today->format('Y');

        return [
            new \DateTimeImmutable(sprintf('%d-%02d-01', $year, $first ? 1 : 7)),
            new \DateTimeImmutable(sprintf('%d-%02d-01', $year, $first ? 6 : 12)),
        ];
    }

    /** «1.er» o «2.º» semestre de un día, para los textos. */
    public static function label(\DateTimeImmutable $day): string
    {
        return (int) $day->format('n') <= 6 ? '1.er semestre' : '2.º semestre';
    }
}
