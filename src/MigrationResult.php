<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\StorageMigration;

/** A receipt for one committed snapshot, not a transaction across both stores. */
final readonly class MigrationResult
{
    public function __construct(
        public string $Key,
        public int $SourceRevision,
        public int $TargetRevision,
        public string $ContentSha256,
    ) {}
}
