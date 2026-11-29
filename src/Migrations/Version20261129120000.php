<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Grupo de consumo: variantes de un producto (color, talla…).
 *
 * Crea `consumer_group_product_family` (nombre, descripción y, por Image
 * polimórfica, fotos) y añade a `consumer_group_product` la familia opcional y la
 * etiqueta de la variante. Solo AÑADE: el código anterior ignora las columnas
 * nuevas, así que se puede aplicar antes de desplegar y volver atrás sin perder datos.
 *
 * Recordatorio operativo: aplicar también a golden/staging/prod vía phpMyAdmin
 * al desplegar (NUNCA schema:update --force, por el drift de índices).
 */
final class Version20261129120000 extends AbstractMigration
{
    /**
     * {@inheritdoc}
     */
    public function getDescription(): string
    {
        return 'Grupo de consumo: familias de productos y variantes';
    }

    /**
     * {@inheritdoc}
     */
    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE consumer_group_product_family (id INT AUTO_INCREMENT NOT NULL, producer_id INT NOT NULL, name VARCHAR(150) NOT NULL, description LONGTEXT DEFAULT NULL, INDEX IDX_CGPF_PRODUCER (producer_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE consumer_group_product_family ADD CONSTRAINT FK_CGPF_PRODUCER FOREIGN KEY (producer_id) REFERENCES consumer_group_producer (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE consumer_group_product ADD family_id INT DEFAULT NULL, ADD variant_label VARCHAR(120) DEFAULT NULL');
        $this->addSql('ALTER TABLE consumer_group_product ADD CONSTRAINT FK_CGP_FAMILY FOREIGN KEY (family_id) REFERENCES consumer_group_product_family (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_CGP_FAMILY ON consumer_group_product (family_id)');
    }

    /**
     * {@inheritdoc}
     */
    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE consumer_group_product DROP FOREIGN KEY FK_CGP_FAMILY');
        $this->addSql('DROP INDEX IDX_CGP_FAMILY ON consumer_group_product');
        $this->addSql('ALTER TABLE consumer_group_product DROP family_id, DROP variant_label');
        $this->addSql('DROP TABLE consumer_group_product_family');
    }
}
