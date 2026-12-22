<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Create contract_template and contract tables
 */
final class Version20261222000000_CreateContractTables extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create contract_template and contract tables';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE SEQUENCE contract_template_id_seq INCREMENT BY 1 MINVALUE 1 START 1');
        $this->addSql('CREATE TABLE contract_template (
            id INT NOT NULL DEFAULT nextval(\'contract_template_id_seq\'),
            tenant_id INT NOT NULL,
            name VARCHAR(255) NOT NULL,
            description TEXT DEFAULT NULL,
            content TEXT NOT NULL,
            is_active BOOLEAN NOT NULL,
            created_by_id INT NOT NULL,
            created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
            updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
            PRIMARY KEY(id)
        )');
        $this->addSql('CREATE INDEX idx_contract_template_tenant ON contract_template (tenant_id)');
        $this->addSql('CREATE INDEX idx_contract_template_created_by ON contract_template (created_by_id)');
        $this->addSql('ALTER TABLE contract_template ADD CONSTRAINT FK_contract_template_tenant FOREIGN KEY (tenant_id) REFERENCES tenant (id) NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE contract_template ADD CONSTRAINT FK_contract_template_created_by FOREIGN KEY (created_by_id) REFERENCES "user" (id) NOT DEFERRABLE INITIALLY IMMEDIATE');

        $this->addSql('CREATE SEQUENCE contract_id_seq INCREMENT BY 1 MINVALUE 1 START 1');
        $this->addSql('CREATE TABLE contract (
            id INT NOT NULL DEFAULT nextval(\'contract_id_seq\'),
            template_id INT NOT NULL,
            business_id INT NOT NULL,
            tenant_id INT NOT NULL,
            title VARCHAR(255) NOT NULL,
            variables JSON NOT NULL,
            status VARCHAR(50) NOT NULL,
            pdf_path VARCHAR(255) DEFAULT NULL,
            created_by_id INT NOT NULL,
            created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
            updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
            PRIMARY KEY(id)
        )');
        $this->addSql('CREATE INDEX idx_contract_template_id ON contract (template_id)');
        $this->addSql('CREATE INDEX idx_contract_business ON contract (business_id)');
        $this->addSql('CREATE INDEX idx_contract_tenant ON contract (tenant_id)');
        $this->addSql('CREATE INDEX idx_contract_created_by ON contract (created_by_id)');
        $this->addSql('ALTER TABLE contract ADD CONSTRAINT FK_contract_template FOREIGN KEY (template_id) REFERENCES contract_template (id) NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE contract ADD CONSTRAINT FK_contract_business FOREIGN KEY (business_id) REFERENCES business (id) NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE contract ADD CONSTRAINT FK_contract_tenant FOREIGN KEY (tenant_id) REFERENCES tenant (id) NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE contract ADD CONSTRAINT FK_contract_created_by FOREIGN KEY (created_by_id) REFERENCES "user" (id) NOT DEFERRABLE INITIALLY IMMEDIATE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE contract');
        $this->addSql('DROP SEQUENCE contract_id_seq CASCADE');
        $this->addSql('DROP TABLE contract_template');
        $this->addSql('DROP SEQUENCE contract_template_id_seq CASCADE');
    }
}
