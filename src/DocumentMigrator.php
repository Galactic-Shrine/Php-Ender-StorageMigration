<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\StorageMigration;

use GalacticShrine\Translation\Contracts\ExceptionMessages;
use GalacticShrine\Ender\Storage\DocumentCodec;
use GalacticShrine\Ender\Storage\Exception\StorageConflictException;
use GalacticShrine\Ender\Storage\VersionedStoreInterface;

/** Explicit, one-document migration. No deletion, schema initialization or implicit overwriting. */
final class DocumentMigrator
{
    public function __construct(
        private readonly VersionedStoreInterface $Source,
        private readonly VersionedStoreInterface $Target,
    ) {
        if ($Source === $Target) {
            throw ExceptionMessages::Attach(
                new \InvalidArgumentException('Source and target must be different stores.'),
                'ender.storage.migration_stores_identical',
            );
        }
    }

    public function Preview(string $Key): MigrationPreview
    {
        $Source = $this->Snapshot($Key);
        $Target = $this->Target->Load($Key);
        return new MigrationPreview($Key, $Source['revision'], $Target['revision'], $Source['data'] === $Target['data']);
    }

    /** Copies the snapshot read at ExpectedSourceRevision. Target defaults to creation only.
     * A source change after the read is not locked: suspend writers for an application cutover.
     */
    public function Copy(string $Key, int $ExpectedSourceRevision, int $ExpectedTargetRevision = 0): MigrationResult
    {
        if ($ExpectedSourceRevision < 1) {
            throw ExceptionMessages::Attach(
                new \InvalidArgumentException('Expected source revision must be positive.'),
                'ender.storage.migration_revision_invalid',
            );
        }
        DocumentCodec::CheckRevision($ExpectedTargetRevision);
        $Source = $this->Snapshot($Key);
        if ($Source['revision'] !== $ExpectedSourceRevision) {
            throw StorageConflictException::ForPublicMessage('ender.storage.source_changed', 'The source document changed since inspection.', 'Source document changed since inspection.');
        }
        $Hash = hash('sha256', DocumentCodec::Encode($Source['data']));
        $Revision = $this->Target->Save($Key, $ExpectedTargetRevision, $Source['data']);
        return new MigrationResult($Key, $Source['revision'], $Revision, $Hash);
    }

    /** Verifies the target still contains the committed revision and exact typed payload.
     * False means the target differs; I/O and decoding errors are propagated.
     */
    public function Verify(MigrationResult $Result): bool
    {
        $Target = $this->Target->Load($Result->Key);
        return $Target['revision'] === $Result->TargetRevision
            && hash_equals($Result->ContentSha256, hash('sha256', DocumentCodec::Encode($Target['data'])));
    }

    /** @return array{revision:int,data:array<string|int,mixed>} */
    private function Snapshot(string $Key): array
    {
        DocumentCodec::CheckKey($Key);
        $Document = $this->Source->Load($Key);
        if ($Document['revision'] === 0) {
            throw ExceptionMessages::Attach(
                new \OutOfBoundsException('Source document does not exist.'),
                'ender.storage.migration_source_missing',
            );
        }
        return $Document;
    }
}
