<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Vacaciones: apuntes de días extra por trabajador y año (libre disposición y
 * correcciones), base del saldo y del arrastre al año siguiente.
 *
 * Tabla nueva: va ANTES del código y el código viejo no se entera.
 *
 * Recordatorio operativo: aplicar también a golden/staging/prod vía phpMyAdmin
 * al desplegar (NUNCA schema:update --force, por el drift de índices).
 */
final class Version20261219100000 extends AbstractMigration
{
    /**
     * {@inheritdoc}
     */
    public function getDescription(): string
    {
        return 'Vacaciones: días extra (libre disposición) por trabajador y año';
    }

    /**
     * {@inheritdoc}
     */
    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE worker_vacation_adjustment (id INT AUTO_INCREMENT NOT NULL, worker_id INT NOT NULL, created_by_id INT DEFAULT NULL, year SMALLINT NOT NULL, days INT NOT NULL, reason VARCHAR(255) NOT NULL, created DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', INDEX IDX_8150EFB56B20BA36 (worker_id), INDEX IDX_8150EFB5B03A8386 (created_by_id), INDEX idx_worker_vacation_adjustment_worker_year (worker_id, year), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE worker_vacation_adjustment ADD CONSTRAINT FK_8150EFB56B20BA36 FOREIGN KEY (worker_id) REFERENCES worker (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE worker_vacation_adjustment ADD CONSTRAINT FK_8150EFB5B03A8386 FOREIGN KEY (created_by_id) REFERENCES fos_user (id) ON DELETE SET NULL');
    }

    /**
     * {@inheritdoc}
     */
    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE worker_vacation_adjustment');
    }
}
