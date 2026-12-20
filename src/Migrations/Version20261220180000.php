<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Varias remesas del grupo de consumo en el mismo mes.
 *
 * La remesa del grupo de consumo se prepara por pedido, así que puede haber más de una
 * en un mes. `remittance.sequence_no` las numera (0 en los demás tipos, que siguen
 * siendo una por tipo y mes) y la restricción única pasa de (tipo, mes) a
 * (tipo, mes, orden).
 *
 * Va ANTES del código: el código viejo no usa la columna nueva y le sirve la
 * restricción nueva, que es más laxa.
 *
 * Recordatorio operativo: aplicar también a golden/staging/prod vía phpMyAdmin
 * al desplegar (NUNCA schema:update --force, por el drift de índices).
 */
final class Version20261220180000 extends AbstractMigration
{
    /**
     * {@inheritdoc}
     */
    public function getDescription(): string
    {
        return 'Remesas del grupo de consumo: varias por mes con número de orden';
    }

    /**
     * {@inheritdoc}
     */
    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE remittance ADD sequence_no SMALLINT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE remittance DROP INDEX uniq_remittance_kind_period');
        $this->addSql('CREATE UNIQUE INDEX uniq_remittance_kind_period_sequence ON remittance (kind, period, sequence_no)');
    }

    /**
     * Sólo vuelve atrás mientras no haya dos remesas del grupo de consumo en el mismo
     * mes: el índice único antiguo no las admite y el número de orden se pierde.
     *
     * {@inheritdoc}
     */
    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE remittance DROP INDEX uniq_remittance_kind_period_sequence');
        $this->addSql('CREATE UNIQUE INDEX uniq_remittance_kind_period ON remittance (kind, period)');
        $this->addSql('ALTER TABLE remittance DROP sequence_no');
    }
}
