<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\StorageMigration;

/** Read-only metadata. Inspecting a document never copies its payload into this report. */
final readonly class MigrationPreview
{
    public function __construct(
        public string $Key,
        public int $SourceRevision,
        public int $TargetRevision,
        public bool $IdenticalData,
    ) {}
}
