<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Cupo horario del correo saliente: origen de cada aviso y cola de espera.
 *
 * - `notification_log.origin`: quién provocó el aviso (tarea programada o
 *   persona), para repartir el cupo por hora entre los dos. NOT NULL con
 *   defecto 'manual': las filas antiguas caducan enseguida de la ventana de
 *   una hora.
 * - `queued_mail`: correos que no cupieron en la hora y esperan turno.
 *
 * Solo ADD y tabla nueva: va ANTES del código y el código viejo no se entera.
 *
 * Recordatorio operativo: aplicar también a golden/staging/prod vía phpMyAdmin
 * al desplegar (NUNCA schema:update --force, por el drift de índices).
 */
final class Version20261219120000 extends AbstractMigration
{
    /**
     * {@inheritdoc}
     */
    public function getDescription(): string
    {
        return 'Correo saliente: origen en la bitácora y cola de espera por cupo horario';
    }

    /**
     * {@inheritdoc}
     */
    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE notification_log ADD origin VARCHAR(10) DEFAULT 'manual' NOT NULL");
        $this->addSql('CREATE TABLE queued_mail (id INT AUTO_INCREMENT NOT NULL, queued_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', origin VARCHAR(10) NOT NULL, kind VARCHAR(60) NOT NULL, recipients SMALLINT NOT NULL, payload LONGTEXT NOT NULL, attempts SMALLINT DEFAULT 0 NOT NULL, last_error VARCHAR(255) DEFAULT NULL, INDEX IDX_queued_mail_pending (attempts, origin, id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    }

    /**
     * {@inheritdoc}
     */
    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE queued_mail');
        $this->addSql('ALTER TABLE notification_log DROP origin');
    }
}
