<?php

declare(strict_types=1);

namespace App\Migrations;

use App\Database\TableOptions;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Facts that only some media types have (runtime, pages, ISBN…), one optional row per title, and the
 * ids of a title on other sites. The episode/chapter total used for tracking stays in
 * media.progress_total, and the main provider link stays in media.external_source / external_id.
 */
final class Version20261214000002 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add media_details and media_external_ids';
    }

    public function up(Schema $schema): void
    {
        $options = TableOptions::sql($this->connection);

        $this->addSql('CREATE TABLE media_details (
            media_id          INT               NOT NULL,
            original_language CHAR(2)           NULL,
            country           CHAR(2)           NULL,
            runtime_min       SMALLINT UNSIGNED NULL,
            page_count        INT UNSIGNED      NULL,
            chapter_count     INT UNSIGNED      NULL,
            volume_count      SMALLINT UNSIGNED NULL,
            isbn13            CHAR(13)          NULL,
            PRIMARY KEY (media_id),
            KEY idx_media_details_isbn (isbn13),
            CONSTRAINT fk_media_details_media FOREIGN KEY (media_id) REFERENCES media (id) ON DELETE CASCADE
        ) ' . $options);

        $this->addSql('CREATE TABLE media_external_ids (
            media_id    INT         NOT NULL,
            source      VARCHAR(16) NOT NULL,
            external_id VARCHAR(32) NOT NULL,
            PRIMARY KEY (media_id, source),
            KEY idx_media_external_ids_lookup (source, external_id),
            CONSTRAINT fk_media_external_ids_media FOREIGN KEY (media_id) REFERENCES media (id) ON DELETE CASCADE
        ) ' . $options);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE media_external_ids');
        $this->addSql('DROP TABLE media_details');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
