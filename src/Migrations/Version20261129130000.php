<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Grupo de consumo: foto de portada del aviso de «pedido abierto».
 *
 * Añade `consumer_group_round.cover_image_id` → `image.id`, NULLABLE y con
 * ON DELETE SET NULL: sin portada elegida (o si se borra la foto) el aviso usa
 * la primera foto de los productos del pedido.
 *
 * Solo ADD, y nullable: va ANTES del código y el código viejo no se entera.
 *
 * Recordatorio operativo: aplicar también a golden/staging/prod vía phpMyAdmin
 * al desplegar (NUNCA schema:update --force, por el drift de índices).
 */
final class Version20261129130000 extends AbstractMigration
{
    /**
     * {@inheritdoc}
     */
    public function getDescription(): string
    {
        return 'Grupo de consumo: portada elegible del aviso de pedido abierto';
    }

    /**
     * {@inheritdoc}
     */
    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE consumer_group_round ADD cover_image_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE consumer_group_round ADD CONSTRAINT FK_17D0A12FE5A0E336 FOREIGN KEY (cover_image_id) REFERENCES image (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_17D0A12FE5A0E336 ON consumer_group_round (cover_image_id)');
    }

    /**
     * {@inheritdoc}
     */
    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE consumer_group_round DROP FOREIGN KEY FK_17D0A12FE5A0E336');
        $this->addSql('DROP INDEX IDX_17D0A12FE5A0E336 ON consumer_group_round');
        $this->addSql('ALTER TABLE consumer_group_round DROP cover_image_id');
    }
}
